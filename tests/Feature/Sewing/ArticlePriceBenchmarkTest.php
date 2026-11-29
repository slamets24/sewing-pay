<?php

namespace Tests\Feature\Sewing;

use App\Models\Article;
use App\Models\ArticlePriceSuggestion;
use App\Models\ArticleSewingSample;
use App\Models\TailorAttendance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ArticlePriceBenchmarkTest extends TestCase
{
    use RefreshDatabase, SewingTestHelpers;

    public function test_owner_records_samples_and_the_official_rate_stays_until_adopted(): void
    {
        $owner = $this->owner();
        $article = $this->article('Gavita', 0);
        $siti = $this->tailor(name: 'Bu Siti');
        $rini = $this->tailor(name: 'Bu Rini');
        $wati = $this->tailor(name: 'Bu Wati');

        $this->record($owner, $article, $siti->id, 'Hitam', 40);
        $this->record($owner, $article, $rini->id, 'Merah', 55);
        $this->assertSame(0, $article->refresh()->sewing_rate);
        $this->assertNull(ArticlePriceSuggestion::query()->where('article_id', $article->id)->value('suggested_rate'));

        $this->record($owner, $article, $wati->id, 'Navy', 120);

        $suggestion = ArticlePriceSuggestion::query()->where('article_id', $article->id)->first();
        $this->assertSame(26_000, $suggestion->hourly_rate);
        $this->assertSame(32_037, $suggestion->suggested_rate);
        $this->assertSame(0, $article->refresh()->sewing_rate);

        $this->actingAs($owner)
            ->patch(route('articles.update', $article), ['sewing_rate' => $suggestion->suggested_rate])
            ->assertSessionHasNoErrors();
        $this->assertSame(32_037, $article->refresh()->sewing_rate);

        $this->actingAs($owner)
            ->delete(route('articles.samples.destroy', [$article, ArticleSewingSample::query()->where('color', 'Navy')->first()]))
            ->assertRedirect();

        $this->assertNull(ArticlePriceSuggestion::query()->where('article_id', $article->id)->value('suggested_rate'));
        $this->assertSame(32_037, $article->refresh()->sewing_rate);

        $this->actingAs($this->warehouseAdmin())
            ->post(route('articles.samples.store', $article), [
                'tailor_id' => $siti->id,
                'color' => 'Hijau',
                'started_at' => '2026-10-01 08:00:00',
                'finished_at' => '2026-10-01 09:00:00',
            ])
            ->assertForbidden();
    }

    public function test_article_page_shows_the_saved_benchmark(): void
    {
        $owner = $this->owner();
        $article = $this->article('Gavita', 0);
        $tailor = $this->tailor();

        foreach (['Hitam' => 40, 'Merah' => 55, 'Navy' => 120] as $color => $minutes) {
            $this->record($owner, $article, $tailor->id, $color, $minutes);
        }

        $this->actingAs($owner)
            ->get(route('articles.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('articles.0.benchmark.suggested_rate', 32_037)
                ->where('articles.0.benchmark.points.1.color', 'Merah')
                ->where('articles.0.sewing_rate', 0)
                ->where('benchmarkHourlyRate', 26_000));
    }

    public function test_sample_shorter_than_a_minute_is_rejected(): void
    {
        $article = $this->article('Gavita', 0);

        $this->actingAs($this->owner())
            ->post(route('articles.samples.store', $article), [
                'tailor_id' => $this->tailor()->id,
                'color' => 'Hitam',
                'started_at' => '2026-10-01 08:00:00',
                'finished_at' => '2026-10-01 08:00:30',
            ])
            ->assertSessionHasErrors('finished_at');

        $this->assertSame(0, ArticleSewingSample::query()->count());
    }

    public function test_sample_can_be_recorded_with_quick_duration_minutes_and_shift(): void
    {
        $owner = $this->owner();
        $article = $this->article('Seruni', 0);
        $tailor = $this->tailor(name: 'Pak Darto');

        $this->actingAs($owner)
            ->post(route('articles.samples.store', $article), [
                'tailor_id' => $tailor->id,
                'color' => 'Navy',
                'working_hours' => 10,
                'duration_minutes' => 60,
            ])
            ->assertSessionHasNoErrors();

        $sample = ArticleSewingSample::query()->where('article_id', $article->id)->first();
        $this->assertNotNull($sample);
        $this->assertSame(10, $sample->working_hours);
        $this->assertSame(265_000, $sample->meal_allowance);
        $this->assertSame(3600, $sample->duration_seconds);
    }

    public function test_sample_price_waits_for_the_attendance_and_uses_actual_working_hours(): void
    {
        $owner = $this->owner();
        $article = $this->article('Kanaya', 0);
        $siti = $this->tailor(name: 'Bu Siti');
        $rini = $this->tailor(name: 'Bu Rini');
        $today = today()->toDateString();

        // Siang: sample dicatat, jam kerja belum diketahui.
        $this->actingAs($owner)->post(route('articles.samples.store', $article), ['tailor_id' => $siti->id, 'color' => 'Hitam', 'duration_minutes' => 90])->assertSessionHasNoErrors();
        $this->actingAs($owner)->post(route('articles.samples.store', $article), ['tailor_id' => $rini->id, 'color' => 'Navy', 'duration_minutes' => 120])->assertSessionHasNoErrors();

        $this->assertSame(2, ArticleSewingSample::query()->where('awaiting_attendance', true)->count());
        $payload = ArticlePriceSuggestion::query()->where('article_id', $article->id)->sole()->payload;
        $this->assertSame(0, $payload['color_count']);
        $this->assertTrue(collect($payload['samples'])->every(fn (array $sample) => $sample['awaiting']));

        // Masuk tanpa jam pulang: belum selesai.
        TailorAttendance::query()->create(['tailor_id' => $siti->id, 'date' => $today, 'status' => 'present', 'clock_in' => '07:00', 'working_hours' => 12, 'meal_allowance' => 25_000]);
        $this->assertTrue(ArticleSewingSample::query()->where('tailor_id', $siti->id)->value('awaiting_attendance'));

        // Pulang tercatat: Bu Siti 12 jam, Bu Rini hanya 9 jam.
        TailorAttendance::query()->where('tailor_id', $siti->id)->first()->update(['clock_out' => '19:00']);
        TailorAttendance::query()->create(['tailor_id' => $rini->id, 'date' => $today, 'status' => 'present', 'clock_in' => '07:00', 'clock_out' => '16:00', 'working_hours' => 9, 'meal_allowance' => 18_750]);

        $payload = ArticlePriceSuggestion::query()->where('article_id', $article->id)->sole()->payload;
        $prices = collect($payload['samples'])->pluck('price', 'color');
        // 321.800 ÷ 12 × 1,5 jam dan 241.400 ÷ 9 × 2 jam.
        $this->assertSame(40_225, $prices['Hitam']);
        $this->assertSame(53_644, $prices['Navy']);
        $this->assertSame(0, ArticleSewingSample::query()->where('awaiting_attendance', true)->count());
        $this->assertSame(12, ArticleSewingSample::query()->where('tailor_id', $siti->id)->value('working_hours'));

        // Absensi dikoreksi jadi 10 jam: harga sample ikut berubah.
        TailorAttendance::query()->where('tailor_id', $siti->id)->first()->update(['clock_out' => '17:00', 'working_hours' => 10]);
        $payload = ArticlePriceSuggestion::query()->where('article_id', $article->id)->sole()->payload;
        $this->assertSame(39_750, collect($payload['samples'])->firstWhere('color', 'Hitam')['price']);
    }

    public function test_sample_from_a_past_day_is_priced_once_the_day_is_over(): void
    {
        $owner = $this->owner();
        $article = $this->article('Kanaya', 0);
        $siti = $this->tailor(name: 'Bu Siti');
        $yesterday = today()->subDay()->toDateString();

        TailorAttendance::query()->create(['tailor_id' => $siti->id, 'date' => $yesterday, 'status' => 'present', 'working_hours' => 10, 'meal_allowance' => 25_000]);

        $this->actingAs($owner)->post(route('articles.samples.store', $article), ['tailor_id' => $siti->id, 'sample_date' => $yesterday, 'duration_minutes' => 60])->assertSessionHasNoErrors();

        $sample = ArticleSewingSample::query()->sole();
        $this->assertFalse($sample->awaiting_attendance);
        $this->assertSame(10, $sample->working_hours);
        $this->assertSame($yesterday, $sample->worked_on->toDateString());
        $this->assertSame(26_500, ArticlePriceSuggestion::query()->sole()->payload['samples'][0]['price']);
    }

    private function record(User $owner, Article $article, int $tailorId, string $color, int $minutes): void
    {
        $this->actingAs($owner)->post(route('articles.samples.store', $article), [
            'tailor_id' => $tailorId,
            'color' => $color,
            'started_at' => '2026-10-01 08:00:00',
            'finished_at' => Carbon::parse('2026-10-01 08:00:00')->addMinutes($minutes)->format('Y-m-d H:i:s'),
        ])->assertSessionHasNoErrors();
    }
}

<?php

namespace Tests\Feature\Sewing;

use App\Enums\ArticleSource;
use App\Models\Article;
use App\Models\ArticleAlias;
use App\Models\ArticlePriceSuggestion;
use App\Models\ArticleSewingSample;
use App\Models\WorkOrder;
use App\Services\Sewing\ArticleCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SampleArticleTest extends TestCase
{
    use RefreshDatabase, SewingTestHelpers;

    private function recordSample(Article $article, int $tailorId, ?string $color, int $minutes): void
    {
        $this->actingAs($this->owner())->post(route('articles.samples.store', $article), [
            'tailor_id' => $tailorId,
            'color' => $color,
            'working_hours' => 9,
            'duration_minutes' => $minutes,
        ])->assertSessionHasNoErrors();
    }

    public function test_sample_article_is_recorded_before_packing_releases_names(): void
    {
        $owner = $this->owner();

        $this->actingAs($owner)
            ->post(route('articles.sample-articles.store'), ['name' => 'Gamis kerah V', 'brand_name' => 'Azzahra'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('created_article_id');

        $sample = Article::query()->sole();
        $this->assertSame(ArticleSource::Sample, $sample->source);

        $tailor = $this->tailor();
        $this->recordSample($sample, $tailor->id, null, 40);
        $this->recordSample($sample, $tailor->id, '', 55);
        $this->recordSample($sample, $tailor->id, 'Hitam', 120);

        $this->assertSame(['Sample 1', 'Sample 2', 'Hitam'], ArticleSewingSample::query()->orderBy('id')->pluck('color')->all());
        $this->assertNotNull(ArticlePriceSuggestion::query()->where('article_id', $sample->id)->value('suggested_rate'));

        // Sama nama dua kali ditolak.
        $this->actingAs($owner)->post(route('articles.sample-articles.store'), ['name' => 'gamis kerah v'])->assertSessionHasErrors('name');

        // Tidak bisa dipakai di WO.
        $this->assertSame([], app(ArticleCatalog::class)->forPicker()['articles']);
        $this->actingAs($this->warehouseAdmin())
            ->post(route('work-orders.store'), [
                'number' => 'LOKA 1',
                'items' => [['article_id' => $sample->id, 'color' => 'Hitam', 'size' => 'M', 'planned_qty' => 1]],
            ])
            ->assertSessionHasErrors('items');
        $this->assertSame(0, WorkOrder::query()->count());

        // Admin gudang tanpa articles.samples tidak bisa membuat artikel sample.
        $this->actingAs($this->warehouseAdmin())->post(route('articles.sample-articles.store'), ['name' => 'Lain'])->assertForbidden();
    }

    public function test_linking_moves_samples_to_the_official_article_and_removes_the_temporary_one(): void
    {
        $owner = $this->owner();
        $tailor = $this->tailor();
        $official = $this->article('Gamis Kanaya', 18_000);
        $this->recordSample($official, $tailor->id, null, 50);

        $sample = Article::query()->create(['source' => ArticleSource::Sample, 'name' => 'Gamis kerah V', 'sewing_rate' => 0, 'is_active' => true]);
        $this->recordSample($sample, $tailor->id, null, 40);
        $this->recordSample($sample, $tailor->id, 'Hitam', 60);

        $this->actingAs($owner)
            ->post(route('articles.sample-articles.link', $sample), ['target_article_id' => $official->id])
            ->assertSessionHasNoErrors();

        $this->assertModelMissing($sample);
        $this->assertSame(3, ArticleSewingSample::query()->where('article_id', $official->id)->count());
        // "Sample 1" bentrok dengan sample lama di artikel resmi, jadi diberi nomor berikutnya.
        $this->assertEqualsCanonicalizing(['Sample 1', 'Sample 2', 'Hitam'], ArticleSewingSample::query()->pluck('color')->all());
        $this->assertSame($official->id, ArticleAlias::query()->where('alias', 'gamis kerah v')->value('article_id'));
        $this->assertSame(18_000, $official->refresh()->sewing_rate);
        $this->assertSame(3, ArticlePriceSuggestion::query()->where('article_id', $official->id)->first()->payload['color_count']);
    }

    public function test_only_sample_articles_can_be_linked_and_only_to_official_ones(): void
    {
        $owner = $this->owner();
        $official = $this->article('Gamis Kanaya');
        $other = $this->article('Gamis Lain');
        $sample = Article::query()->create(['source' => ArticleSource::Sample, 'name' => 'Sample A', 'sewing_rate' => 0, 'is_active' => true]);
        $sampleB = Article::query()->create(['source' => ArticleSource::Sample, 'name' => 'Sample B', 'sewing_rate' => 0, 'is_active' => true]);

        $this->actingAs($owner)->post(route('articles.sample-articles.link', $official), ['target_article_id' => $other->id])->assertSessionHasErrors('target_article_id');
        $this->actingAs($owner)->post(route('articles.sample-articles.link', $sample), ['target_article_id' => $sampleB->id])->assertSessionHasErrors('target_article_id');
        $this->assertModelExists($sample);
    }
}

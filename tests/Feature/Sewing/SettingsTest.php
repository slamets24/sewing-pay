<?php

namespace Tests\Feature\Sewing;

use App\Enums\Ability;
use App\Models\ArticlePriceSuggestion;
use App\Models\Role;
use App\Models\User;
use App\Services\Sewing\OpsewSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class SettingsTest extends TestCase
{
    use RefreshDatabase, SewingTestHelpers;

    private function settings(): OpsewSettings
    {
        app()->forgetScopedInstances();

        return app(OpsewSettings::class);
    }

    public function test_owner_opens_settings_and_others_need_the_ability(): void
    {
        $this->actingAs($this->owner())
            ->get(route('settings.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Settings/Index')
                ->has('meal.tiers')
                ->where('workHours.default_hours', 9)
                ->has('workHours.options', 4)
                ->where('benchmark.method', 'three_points')
                ->has('benchmarkMethods', 3)
                ->where('slipMessage.text', OpsewSettings::DEFAULT_SLIP_MESSAGE));

        $this->actingAs($this->warehouseAdmin())->get(route('settings.index'))->assertForbidden();

        $role = Role::create(['slug' => 'pengatur', 'name' => 'Pengatur', 'can_login' => true, 'abilities' => [Ability::SettingsManage->value]]);
        $this->actingAs(User::factory()->create(['role' => $role->slug]))->get(route('settings.index'))->assertOk();
    }

    public function test_work_hours_are_saved_sorted_and_the_default_must_be_listed(): void
    {
        $owner = $this->owner();

        $this->actingAs($owner)
            ->put(route('settings.work-hours'), [
                'options' => [['hours' => 10, 'daily_rate' => 270_000], ['hours' => 8, 'daily_rate' => 220_000]],
                'default_hours' => 9,
            ])
            ->assertSessionHasErrors('default_hours');

        $this->actingAs($owner)
            ->put(route('settings.work-hours'), [
                'options' => [['hours' => 10, 'daily_rate' => 270_000], ['hours' => 8, 'daily_rate' => 220_000]],
                'default_hours' => 8,
            ])
            ->assertSessionHasNoErrors();

        $settings = $this->settings();
        $this->assertSame([8, 10], $settings->workHourValues());
        $this->assertSame(8, $settings->defaultWorkingHours());
        $this->assertSame(270_000, $settings->dailyRateFor(10));
    }

    public function test_benchmark_rules_change_the_suggestion_but_not_the_official_rate(): void
    {
        $owner = $this->owner();
        $article = $this->article('Gavita', 15_000);
        $tailor = $this->tailor();

        foreach (['Hitam' => 40, 'Merah' => 55, 'Navy' => 120] as $color => $minutes) {
            $this->actingAs($owner)->post(route('articles.samples.store', $article), [
                'tailor_id' => $tailor->id,
                'color' => $color,
                'started_at' => '2026-10-01 08:00:00',
                'finished_at' => Carbon::parse('2026-10-01 08:00:00')->addMinutes($minutes)->format('Y-m-d H:i:s'),
            ])->assertSessionHasNoErrors();
        }

        $before = ArticlePriceSuggestion::query()->where('article_id', $article->id)->value('suggested_rate');
        $this->assertNotNull($before);

        $this->actingAs($owner)
            ->put(route('settings.benchmark'), [
                'min_samples' => 3,
                'method' => 'median',
                'rounding' => 0,
                'adjustment_percent' => 10,
                'fallback_hourly_rate' => 26_000,
            ])
            ->assertSessionHasNoErrors();

        $suggestion = ArticlePriceSuggestion::query()->where('article_id', $article->id)->first();
        $this->assertSame('median', $suggestion->payload['method']);
        $this->assertSame(0, $suggestion->payload['rounding']);
        $this->assertSame((int) round($suggestion->payload['raw_average'] * 1.1), $suggestion->suggested_rate);
        $this->assertSame(15_000, $article->refresh()->sewing_rate);

        $this->actingAs($owner)
            ->put(route('settings.benchmark'), ['min_samples' => 3, 'method' => 'acak', 'rounding' => 7, 'adjustment_percent' => 0, 'fallback_hourly_rate' => 26_000])
            ->assertSessionHasErrors(['method', 'rounding']);
    }

    public function test_recalculate_applies_new_daily_rates_to_old_samples(): void
    {
        $owner = $this->owner();
        $article = $this->article('Seruni', 0);

        $this->actingAs($owner)->post(route('articles.samples.store', $article), [
            'tailor_id' => $this->tailor()->id,
            'color' => 'Navy',
            'working_hours' => 9,
            'duration_minutes' => 60,
        ])->assertSessionHasNoErrors();

        $this->assertSame(241_400, $article->sewingSamples()->value('meal_allowance'));

        $this->settings()->saveWorkHours(['options' => [['hours' => 9, 'daily_rate' => 270_000]], 'default_hours' => 9], $owner->id);

        $this->actingAs($owner)->post(route('settings.benchmark.recalculate'))->assertSessionHasNoErrors();

        $this->assertSame(270_000, $article->sewingSamples()->value('meal_allowance'));
    }

    public function test_slip_message_template_needs_the_link_and_is_used_for_the_message(): void
    {
        $owner = $this->owner();

        $this->actingAs($owner)->put(route('settings.slip-message'), ['text' => 'Halo {nama}'])->assertSessionHasErrors('text');

        $this->actingAs($owner)
            ->put(route('settings.slip-message'), ['text' => 'Assalamualaikum {nama}, gaji {total} bisa dicek di {link}'])
            ->assertSessionHasNoErrors();

        $this->assertSame(
            'Assalamualaikum Bu Siti, gaji 100.000 bisa dicek di https://x.test/s/1',
            $this->settings()->renderSlipMessage(['nama' => 'Bu Siti', 'total' => '100.000', 'link' => 'https://x.test/s/1']),
        );
    }

    public function test_meal_rules_are_saved_from_the_settings_page(): void
    {
        $this->actingAs($this->owner())
            ->put(route('settings.meal'), [
                'tiers' => [['min_years' => 0, 'amount' => 27_000, 'target_deduction' => 5_000]],
                'target_start' => '07:30',
                'target_end' => '16:00',
            ])
            ->assertSessionHasNoErrors();

        $this->actingAs($this->owner())
            ->get(route('settings.index'))
            ->assertInertia(fn ($page) => $page->where('meal.tiers.0.amount', 27_000)->where('meal.target_start', '07:30'));

        $this->actingAs($this->warehouseAdmin())
            ->put(route('settings.meal'), ['tiers' => [['min_years' => 0, 'amount' => 1, 'target_deduction' => 0]], 'target_start' => '07:00', 'target_end' => '16:00'])
            ->assertForbidden();
    }

    public function test_role_matrix_saves_several_roles_and_skips_locked_ones(): void
    {
        $owner = $this->owner();
        $gudang = Role::create(['slug' => 'gudang', 'name' => 'Gudang', 'can_login' => true, 'abilities' => [Ability::DeskUse->value]]);
        $keuangan = Role::create(['slug' => 'keuangan', 'name' => 'Keuangan', 'can_login' => true, 'abilities' => []]);
        $ownerRole = Role::query()->where('slug', 'superadmin')->first();

        $this->actingAs($owner)
            ->put(route('roles.matrix'), [
                'roles' => [
                    $gudang->id => [Ability::DeliveriesManage->value],
                    $keuangan->id => [Ability::SettingsManage->value, Ability::PayoutsView->value],
                    $ownerRole->id => [],
                ],
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame([Ability::DeliveriesManage->value], $gudang->refresh()->abilities);
        $this->assertEqualsCanonicalizing([Ability::SettingsManage->value, Ability::PayoutsView->value], $keuangan->refresh()->abilities);
        $this->assertSame(Ability::values(), User::query()->whereKey($owner->id)->first()->abilities());

        $this->actingAs($owner)
            ->put(route('roles.matrix'), ['roles' => [$gudang->id => ['tidak.ada']]])
            ->assertSessionHasErrors();

        $this->actingAs($this->warehouseAdmin())
            ->put(route('roles.matrix'), ['roles' => [$gudang->id => []]])
            ->assertForbidden();
    }

    public function test_payout_period_length_is_saved(): void
    {
        $owner = $this->owner();

        $this->actingAs($owner)->put(route('settings.payout-period'), ['days' => 0])->assertSessionHasErrors('days');
        $this->actingAs($owner)->put(route('settings.payout-period'), ['days' => 15])->assertSessionHasNoErrors();

        $this->assertSame(15, $this->settings()->payoutPeriodDays());
        $this->actingAs($owner)->get(route('settings.index'))->assertInertia(fn ($page) => $page->where('payoutPeriodDays', 15));
    }
}

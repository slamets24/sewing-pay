<?php

namespace Tests\Feature\Sewing;

use App\Enums\PayoutLineType;
use App\Models\Payout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MealAllowanceDetailToHrTest extends TestCase
{
    use RefreshDatabase, SewingTestHelpers;

    public function test_slip_and_hr_payload_show_how_the_meal_allowance_was_calculated(): void
    {
        $owner = $this->owner();
        $tailor = $this->tailor(name: 'Bu Rini');

        // Hari target 12 jam; Bu Rini hanya 10 jam. Hari lain hadir biasa.
        $this->actingAs($owner)->post(route('attendances.target-day.save'), ['date' => '2026-10-08', 'start_time' => '07:00', 'end_time' => '19:00'])->assertSessionHasNoErrors();
        $this->actingAs($owner)->post(route('attendances.store'), [
            'tailor_id' => $tailor->id, 'date' => '2026-10-08', 'status' => 'present', 'working_hours' => 12, 'clock_in' => '07:00', 'clock_out' => '17:00',
        ])->assertSessionHasNoErrors();
        $this->actingAs($owner)->post(route('attendances.store'), [
            'tailor_id' => $tailor->id, 'date' => '2026-10-09', 'status' => 'present', 'working_hours' => 9,
        ])->assertSessionHasNoErrors();

        $this->actingAs($owner)->post(route('payouts.store'), ['cutoff_date' => '2026-10-10'])->assertSessionHasNoErrors();
        $slip = Payout::query()->sole()->slips()->sole();

        $descriptions = $slip->lines()->where('type', PayoutLineType::MealAllowance)->orderBy('occurred_at')->pluck('description')->all();
        $this->assertStringEndsWith(': 25.000 − (25.000 ÷ 12 jam × 2 jam) = 20.833', $descriptions[0]);
        $this->assertStringEndsWith(': 25.000 (uang makan masa kerja)', $descriptions[1]);

        config(['services.hr_azzahra.url' => 'https://hr.test', 'services.hr_azzahra.key' => 'rahasia']);
        Http::fake(['hr.test/*' => Http::response(['success' => true])]);

        $this->actingAs($owner)->post(route('payouts.submit-hr', $slip->payout))->assertSessionHasNoErrors();

        Http::assertSent(function (Request $request): bool {
            $details = $request['slips'][0]['meal_allowance_details'] ?? [];

            return str_ends_with($request->url(), '/api/v1/internal/sewing-payouts')
                && count($details) === 2
                && $details[0]['date'] === '2026-10-08'
                && $details[0]['base_amount'] === 25_000
                && $details[0]['target']['hours_label'] === '12 jam'
                && $details[0]['short_label'] === '2 jam'
                && $details[0]['deduction'] === 4_167
                && $details[0]['amount'] === 20_833
                && $details[0]['calculation'] === '25.000 − (25.000 ÷ 12 jam × 2 jam) = 20.833'
                && $details[1]['amount'] === 25_000
                && $request['slips'][0]['meal_allowance_amount'] === 45_833;
        });
    }
}

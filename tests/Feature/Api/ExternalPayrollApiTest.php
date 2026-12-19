<?php

namespace Tests\Feature\Api;

use App\Enums\PayoutLineType;
use App\Enums\PayoutStatus;
use App\Models\Payout;
use App\Models\PayoutSlip;
use App\Models\Tailor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExternalPayrollApiTest extends TestCase
{
    use RefreshDatabase;

    private const INTERNAL_KEY = 'secret-test-internal-key-1234567890';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.internal_api.key' => self::INTERNAL_KEY]);
    }

    public function test_rejects_unauthorized_request(): void
    {
        $response = $this->getJson('/api/v1/external/payroll-slips?employee_number=AZZ0109');
        $response->assertStatus(401);
    }

    public function test_returns_payroll_slips_for_employee(): void
    {
        $tailor = Tailor::create([
            'code' => 'SITI',
            'name' => 'Siti Aminah',
            'type' => 'internal',
            'hr_employee_id' => 109,
            'hr_employee_number' => 'AZZ0109',
            'joined_at' => now()->subYears(2),
        ]);

        $payout = Payout::create([
            'code' => 'PAY-2611-001',
            'cutoff_date' => now()->toDateString(),
            'notes' => 'Gajian periode 1',
        ]);

        $slip = PayoutSlip::create([
            'payout_id' => $payout->id,
            'tailor_id' => $tailor->id,
            'invoice_number' => 'SLIP-2611-001',
            'public_token' => 'slip-token-xyz-12345',
            'status' => PayoutStatus::Paid,
            'qty' => 50,
            'gross_amount' => 1500000,
            'bonus_amount' => 0,
            'deduction_amount' => 200000,
            'net_amount' => 1300000,
            'paid_at' => now(),
        ]);

        $response = $this->withHeaders(['X-Internal-Key' => self::INTERNAL_KEY])
            ->getJson('/api/v1/external/payroll-slips?employee_number=AZZ0109');

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.tailor.name', 'Siti Aminah')
            ->assertJsonPath('data.tailor.hr_employee_number', 'AZZ0109')
            ->assertJsonCount(1, 'data.slips')
            ->assertJsonPath('data.slips.0.invoice_number', 'SLIP-2611-001')
            ->assertJsonPath('data.slips.0.net_amount', 1300000);
    }

    public function test_orders_slips_by_cutoff_date_then_id_and_exposes_line_details(): void
    {
        $tailor = Tailor::create(['code' => 'SITI', 'name' => 'Siti', 'type' => 'internal', 'hr_employee_number' => 'AZZ0109', 'joined_at' => now()->subYear()]);
        $newer = $this->paidSlip($tailor, 'SLIP-NEW', now()->toDateString());
        $older = $this->paidSlip($tailor, 'SLIP-OLD', now()->subWeeks(2)->toDateString());
        $older->lines()->create([
            'type' => PayoutLineType::MealAllowance, 'description' => 'Uang makan', 'qty' => 1, 'rate' => 30000,
            'subtotal' => 30000, 'occurred_at' => '2026-12-05 17:00:00',
        ]);

        $json = $this->withHeaders(['X-Internal-Key' => self::INTERNAL_KEY])
            ->getJson('/api/v1/external/payroll-slips?employee_number=AZZ0109')
            ->assertOk()
            ->assertJsonPath('data.slips.0.invoice_number', 'SLIP-NEW')
            ->assertJsonPath('data.slips.1.invoice_number', 'SLIP-OLD')
            ->assertJsonPath('data.slips.1.lines.0.wo_number', null)
            ->assertJsonPath('data.slips.1.lines.0.color', null)
            ->assertJsonPath('data.slips.1.lines.0.size', null)
            ->assertJsonPath('data.slips.1.lines.0.description', 'Uang makan');

        $this->assertNotNull($json->json('data.slips.1.lines.0.occurred_at'));
        $this->assertGreaterThan($newer->id, $older->id);
    }

    public function test_throttles_a_single_employee_but_not_other_employees(): void
    {
        $headers = ['X-Internal-Key' => self::INTERNAL_KEY];

        foreach (range(1, 30) as $ignored) {
            $this->withHeaders($headers)->getJson('/api/v1/external/payroll-slips?employee_number=AZZ0001');
        }

        $this->withHeaders($headers)->getJson('/api/v1/external/payroll-slips?employee_number=AZZ0001')->assertStatus(429);
        $this->withHeaders($headers)->getJson('/api/v1/external/payroll-slips?employee_number=AZZ0002')->assertStatus(404);
    }

    private function paidSlip(Tailor $tailor, string $invoice, string $cutoff): PayoutSlip
    {
        $payout = Payout::create(['code' => 'PAY-'.$invoice, 'cutoff_date' => $cutoff]);

        return PayoutSlip::create([
            'payout_id' => $payout->id, 'tailor_id' => $tailor->id, 'invoice_number' => $invoice,
            'public_token' => 'tok-'.$invoice, 'status' => PayoutStatus::Paid, 'qty' => 1,
            'gross_amount' => 1000, 'bonus_amount' => 0, 'deduction_amount' => 0, 'net_amount' => 1000, 'paid_at' => now(),
        ]);
    }
}

<?php

namespace Tests\Feature\Api;

use App\Enums\PayoutLineType;
use App\Enums\PayoutStatus;
use App\Enums\PickupItemStatus;
use App\Enums\RevisionFoundAt;
use App\Enums\RevisionStatus;
use App\Enums\RevisionType;
use App\Enums\TailorType;
use App\Models\Payout;
use App\Models\PayoutSlip;
use App\Models\Pickup;
use App\Models\PickupItem;
use App\Models\Revision;
use App\Models\SewingDelivery;
use App\Models\Tailor;
use App\Models\TailorAttendance;
use App\Models\WorkOrderItem;
use App\Services\Sewing\TailorWork\TailorWorkHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Sewing\SewingTestHelpers;
use Tests\TestCase;

class ExternalTailorWorkApiTest extends TestCase
{
    use RefreshDatabase, SewingTestHelpers;

    private const INTERNAL_KEY = 'secret-test-internal-key-1234567890';

    private const URL = '/api/v1/external/tailor-work';

    private const FORBIDDEN_KEYS = ['rate', 'subtotal', 'amount', 'total_subtotal'];

    private Tailor $tailor;

    private WorkOrderItem $item;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.internal_api.key' => self::INTERNAL_KEY]);
        $this->travelTo('2026-12-18 09:00:00');

        $this->tailor = $this->internalTailor('EMP-0123');
        $this->item = $this->readyItem(100, $this->article('Daster Kanaya'));
    }

    // ---- access & validation ----

    public function test_rejects_missing_or_wrong_key_and_unconfigured_server(): void
    {
        $this->getJson(self::URL.'?employee_number=EMP-0123')->assertStatus(401);
        $this->withHeaders(['X-Internal-Key' => 'salah'])->getJson(self::URL.'?employee_number=EMP-0123')->assertStatus(401);

        config(['services.internal_api.key' => '']);
        $this->withHeaders(['X-Internal-Key' => self::INTERNAL_KEY])->getJson(self::URL.'?employee_number=EMP-0123')->assertStatus(503);
    }

    public function test_unknown_employee_is_404_and_makloon_is_403(): void
    {
        $this->work('employee_number=NOPE')->assertStatus(404)->assertJsonPath('success', false);

        $makloon = $this->tailor(TailorType::Makloon, 'Makloon');
        $makloon->update(['hr_employee_number' => 'EMP-MAK']);

        $this->work('employee_number=EMP-MAK')->assertStatus(403)->assertJsonPath('code', 'tailor_not_internal');
    }

    public function test_employee_number_must_match_exactly(): void
    {
        $this->work('employee_number=EMP-01')->assertStatus(404);
        $this->work('employee_number=EMP-0123x')->assertStatus(404);
    }

    #[DataProvider('invalidQueries')]
    public function test_rejects_invalid_parameters(string $query, string $field): void
    {
        $this->work($query)->assertStatus(422)->assertJsonValidationErrors($field);
    }

    /** @return array<string, array{string, string}> */
    public static function invalidQueries(): array
    {
        return [
            'missing employee number' => ['from=2026-12-01', 'employee_number'],
            'bad date format' => ['employee_number=EMP-0123&from=01-12-2026', 'from'],
            'from after to' => ['employee_number=EMP-0123&from=2026-12-10&to=2026-12-01', 'to'],
            'range over 366 days' => ['employee_number=EMP-0123&from=2025-12-01&to=2026-12-18', 'from'],
            'per_page over 12' => ['employee_number=EMP-0123&per_page=13', 'per_page'],
            'page zero' => ['employee_number=EMP-0123&page=0', 'page'],
            'q too short' => ['employee_number=EMP-0123&q=a', 'q'],
            'q too long' => ['employee_number=EMP-0123&q='.str_repeat('a', 51), 'q'],
        ];
    }

    public function test_accepts_a_range_of_exactly_366_days(): void
    {
        $this->work('employee_number=EMP-0123&from=2025-12-17&to=2026-12-18')->assertOk();
    }

    // ---- row types, granularity, exclusions ----

    public function test_returns_the_three_types_with_article_id_and_units(): void
    {
        $delivery = $this->delivery('2026-12-17 10:00', 25);
        $revision = $this->revision('2026-12-17 11:00', 3, 'Kancing');
        $attendance = $this->attendance('2026-12-18');

        $rows = collect($this->work()->assertOk()->json('data.pending.rows'))->keyBy('id');

        $this->assertEqualsCanonicalizing(
            ['sewing:'.$delivery->id, 'revision:'.$revision->id, 'meal:'.$attendance->id],
            $rows->keys()->all()
        );
        $this->assertSame(
            ['date' => '2026-12-17', 'type' => 'sewing', 'wo_number' => $this->item->workOrder->number, 'article_id' => $this->item->article_id, 'article' => 'Daster Kanaya', 'color' => 'Black', 'size' => 'M', 'qty' => 25, 'unit' => 'pcs', 'detail' => null, 'status' => 'belum_masuk_slip', 'invoice_number' => null],
            collect($rows['sewing:'.$delivery->id])->except('id')->all()
        );
        $this->assertSame('Kancing', $rows['revision:'.$revision->id]['detail']);
        $meal = $rows['meal:'.$attendance->id];
        $this->assertSame(['hari', 1, null, null], [$meal['unit'], $meal['qty'], $meal['article_id'], $meal['wo_number']]);
    }

    public function test_three_deliveries_same_day_and_item_are_three_rows(): void
    {
        $this->delivery('2026-12-17 08:00', 10);
        $this->delivery('2026-12-17 09:00', 15);
        $this->delivery('2026-12-17 10:00', 25);

        $this->work()->assertOk()
            ->assertJsonCount(3, 'data.pending.rows')
            ->assertJsonPath('data.pending.rows_total', 3)
            ->assertJsonPath('data.pending.rows.0.qty', 25);
    }

    public function test_work_that_does_not_count_for_payroll_is_hidden(): void
    {
        $this->delivery('2026-12-17 10:00', 5, payable: false);
        $this->revision('2026-12-17 10:00', 1, 'Lengan', status: RevisionStatus::InProgress);
        $this->revision('2026-12-17 10:00', 1, 'Lengan', subtotal: 0);
        $this->revision('2026-12-17 10:00', 1, 'Lengan', type: RevisionType::Sewing);
        $this->attendance('2026-12-17', status: 'sick');
        $this->attendance('2026-12-16', mealAllowance: 0);

        $this->work()->assertOk()->assertJsonCount(0, 'data.pending.rows')->assertJsonPath('data.periods', []);
    }

    public function test_other_tailors_never_appear_and_tailor_id_is_ignored(): void
    {
        $other = $this->internalTailor('EMP-9999');
        $this->delivery('2026-12-17 10:00', 7, tailor: $other);
        $this->attendance('2026-12-17', tailor: $other);
        $mine = $this->delivery('2026-12-17 11:00', 3);

        $rows = $this->work()->assertOk()->json('data.pending.rows');

        $this->assertSame(['sewing:'.$mine->id], array_column($rows, 'id'));
        $this->work('employee_number=EMP-0123&tailor_id='.$other->id)->assertOk()->assertJsonPath('data.tailor.id', $this->tailor->id);
    }

    public function test_empty_tailor_gets_an_empty_but_valid_response(): void
    {
        $this->work()->assertOk()
            ->assertJsonPath('data.periods', [])
            ->assertJsonPath('data.pending.rows', [])
            ->assertJsonPath('data.pending.truncated', false)
            ->assertJsonPath('data.summary.total_qty', 0)
            ->assertJsonPath('data.pickups_open', [])
            ->assertJsonPath('data.pagination.last_page', 1);
    }

    public function test_times_are_kept_in_wib_without_shifting_the_day(): void
    {
        $this->delivery('2026-12-17 23:30', 4);

        $this->work()->assertOk()->assertJsonPath('data.pending.rows.0.date', '2026-12-17');
        $this->work('employee_number=EMP-0123&to=2026-12-17')->assertOk()->assertJsonCount(1, 'data.pending.rows');
        $this->work('employee_number=EMP-0123&to=2026-12-16')->assertOk()->assertJsonCount(0, 'data.pending.rows');
    }

    // ---- status mapping ----

    #[DataProvider('slipStates')]
    public function test_status_follows_the_slip_and_hr_state(PayoutStatus $slipStatus, ?string $hrStatus, string $expected): void
    {
        $delivery = $this->delivery('2026-12-10 10:00', 6);
        $this->slip('PO-1', '2026-12-14', $slipStatus, $hrStatus, [$delivery]);

        $json = $this->work('employee_number=EMP-0123&from=2026-12-01')->assertOk();

        $this->assertSame($expected, $this->statusOfSingleRow($json->json('data')));
        $this->assertStringNotContainsString('sudah_acc_belum_dibayar', $json->getContent());
    }

    /** @return array<string, array{PayoutStatus, ?string, string}> */
    public static function slipStates(): array
    {
        return [
            'paid' => [PayoutStatus::Paid, 'approved', 'dibayar'],
            'paid without hr' => [PayoutStatus::Paid, null, 'dibayar'],
            'draft submitted' => [PayoutStatus::Draft, 'submitted', 'menunggu_acc_hr'],
            'draft approved not paid' => [PayoutStatus::Draft, 'approved', 'menunggu_acc_hr'],
            'draft returned' => [PayoutStatus::Draft, 'returned', 'belum_masuk_slip'],
            'draft not sent to hr' => [PayoutStatus::Draft, null, 'belum_masuk_slip'],
        ];
    }

    public function test_period_groups_totals_and_reconciles_with_the_slip(): void
    {
        $first = $this->delivery('2026-12-10 10:00', 20);
        $second = $this->delivery('2026-12-11 10:00', 40);
        $revision = $this->revision('2026-12-12 10:00', 3, 'Kancing');
        $meal = $this->attendance('2026-12-13');
        $slip = $this->slip('PO-20261215', '2026-12-14', PayoutStatus::Draft, 'submitted', [$first, $second, $revision, $meal]);

        $period = $this->work()->assertOk()->json('data.periods.0');

        $this->assertSame('PO-20261215', $period['payout_code']);
        $this->assertSame($slip->invoice_number, $period['invoice_number']);
        $this->assertSame('2026-12-14', $period['period_end']);
        $this->assertSame('menunggu_acc_hr', $period['status']);
        $this->assertSame(['sewing_qty' => 60, 'revision_qty' => 3, 'meal_days' => 1], $period['totals']);
        $this->assertSame((int) $slip->lines()->where('type', PayoutLineType::Sewing)->sum('qty'), $period['totals']['sewing_qty']);
        $this->assertCount($slip->lines()->count(), $period['rows']);
        $this->assertSame(4, $period['rows_total']);
        $this->assertFalse($period['truncated']);
    }

    // ---- default mode / period_from / pending ----

    public function test_last_paid_payout_is_hidden_by_default_and_shown_with_from(): void
    {
        $paid = $this->delivery('2026-12-02 10:00', 36);
        $waiting = $this->delivery('2026-12-09 10:00', 60);
        $old = $this->delivery('2026-11-20 10:00', 5);
        $this->slip('PO-PAID', '2026-12-05', PayoutStatus::Paid, 'approved', [$paid], paidAt: '2026-12-05 15:00:00');
        $this->slip('PO-WAIT', '2026-12-14', PayoutStatus::Draft, 'submitted', [$waiting]);

        $default = $this->work()->assertOk();
        $this->assertSame(['PO-WAIT'], array_column($default->json('data.periods'), 'payout_code'));
        $this->assertSame('2026-12-06', $default->json('data.summary.period_from'));
        $this->assertSame(['qty' => 0, 'meal_days' => 0], $default->json('data.summary.by_status.dibayar'));
        $this->assertSame(['qty' => 5, 'meal_days' => 0], $default->json('data.summary.by_status.belum_masuk_slip'));
        $this->assertSame(65, $default->json('data.summary.total_qty'));
        $this->assertSame('sewing:'.$old->id, $default->json('data.pending.rows.0.id'));

        $explicit = $this->work('employee_number=EMP-0123&from=2026-12-01')->assertOk();
        $this->assertSame(['PO-WAIT', 'PO-PAID'], array_column($explicit->json('data.periods'), 'payout_code'));
        $this->assertSame(36, $explicit->json('data.summary.by_status.dibayar.qty'));
        $this->assertSame('2026-12-05', $explicit->json('data.periods.1.paid_at'));
    }

    public function test_period_from_uses_the_latest_cutoff_not_the_latest_slip_id(): void
    {
        $newerCutoff = $this->delivery('2026-12-01 10:00', 1);
        $olderCutoff = $this->delivery('2026-11-01 10:00', 1);
        $this->slip('PO-NEWER-CUTOFF', '2026-12-05', PayoutStatus::Paid, 'approved', [$newerCutoff]);
        $this->slip('PO-OLDER-CUTOFF', '2026-11-05', PayoutStatus::Paid, 'approved', [$olderCutoff]);

        $this->work()->assertOk()->assertJsonPath('data.summary.period_from', '2026-12-06');
    }

    public function test_period_from_is_null_when_never_paid(): void
    {
        $this->work()->assertOk()->assertJsonPath('data.summary.period_from', null)->assertJsonPath('data.summary.period_to', '2026-12-18');
    }

    public function test_old_unslipped_work_stays_in_pending_even_before_period_from(): void
    {
        $paid = $this->delivery('2026-12-02 10:00', 9);
        $this->slip('PO-PAID', '2026-12-05', PayoutStatus::Paid, 'approved', [$paid]);
        $this->delivery('2026-08-01 10:00', 11);

        $this->work()->assertOk()
            ->assertJsonPath('data.pending.rows.0.date', '2026-08-01')
            ->assertJsonPath('data.summary.by_status.belum_masuk_slip.qty', 11);
    }

    public function test_summary_counts_displayed_rows_across_pages_and_ignores_page(): void
    {
        $this->slip('PO-A', '2026-12-07', PayoutStatus::Draft, 'submitted', [$this->delivery('2026-12-03 10:00', 10), $this->attendance('2026-12-04')]);
        $this->slip('PO-B', '2026-12-14', PayoutStatus::Draft, 'submitted', [$this->delivery('2026-12-10 10:00', 20)]);
        $this->delivery('2026-12-17 10:00', 5);

        $pageOne = $this->work('employee_number=EMP-0123&per_page=1&page=1')->assertOk();
        $pageTwo = $this->work('employee_number=EMP-0123&per_page=1&page=2')->assertOk();

        $this->assertSame($pageOne->json('data.summary'), $pageTwo->json('data.summary'));
        $this->assertSame(35, $pageOne->json('data.summary.total_qty'));
        $this->assertSame(1, $pageOne->json('data.summary.total_meal_days'));
        $this->assertSame(['PO-B'], array_column($pageOne->json('data.periods'), 'payout_code'));
        $this->assertSame(['PO-A'], array_column($pageTwo->json('data.periods'), 'payout_code'));
        $this->assertNull($pageTwo->json('data.pending'));
        $this->assertSame(['page' => 2, 'per_page' => 1, 'total' => 2, 'last_page' => 2], $pageTwo->json('data.pagination'));
    }

    // ---- rows_total / truncated ----

    public function test_pending_group_reports_truncation(): void
    {
        $this->bulkDeliveries(TailorWorkHistory::MAX_PENDING_ROWS + 3);

        $pending = $this->work()->assertOk()->json('data.pending');

        $this->assertTrue($pending['truncated']);
        $this->assertSame(TailorWorkHistory::MAX_PENDING_ROWS + 3, $pending['rows_total']);
        $this->assertCount(TailorWorkHistory::MAX_PENDING_ROWS, $pending['rows']);
    }

    public function test_period_group_reports_truncation(): void
    {
        $ids = $this->bulkDeliveries(TailorWorkHistory::MAX_PERIOD_ROWS + 2);
        $this->slip('PO-BIG', '2026-12-14', PayoutStatus::Draft, 'submitted', SewingDelivery::query()->whereKey($ids)->get()->all());

        $period = $this->work()->assertOk()->json('data.periods.0');

        $this->assertTrue($period['truncated']);
        $this->assertSame(TailorWorkHistory::MAX_PERIOD_ROWS + 2, $period['rows_total']);
        $this->assertCount(TailorWorkHistory::MAX_PERIOD_ROWS, $period['rows']);
        $this->assertSame(TailorWorkHistory::MAX_PERIOD_ROWS + 2, $period['totals']['sewing_qty']);
    }

    // ---- q and article_id ----

    public function test_q_matches_article_name_or_wo_number_case_insensitively_and_skips_meals(): void
    {
        $other = $this->readyItem(10, $this->article('Gamis Alma'));
        $this->delivery('2026-12-17 10:00', 5);
        $this->delivery('2026-12-17 11:00', 8, item: $other);
        $this->attendance('2026-12-17');

        $byArticle = $this->work('employee_number=EMP-0123&q=daSTER')->assertOk();
        $this->assertSame([5], array_column($byArticle->json('data.pending.rows'), 'qty'));
        $this->assertSame(5, $byArticle->json('data.summary.total_qty'));
        $this->assertSame(0, $byArticle->json('data.summary.total_meal_days'));

        $byWorkOrder = $this->work('employee_number=EMP-0123&q='.strtolower($other->workOrder->number))->assertOk();
        $this->assertSame([8], array_column($byWorkOrder->json('data.pending.rows'), 'qty'));
    }

    public function test_q_covers_the_whole_range_in_periods_and_treats_wildcards_literally(): void
    {
        $oldDelivery = $this->delivery('2026-06-10 10:00', 12);
        $this->slip('PO-OLD', '2026-06-14', PayoutStatus::Paid, 'approved', [$oldDelivery]);
        $this->delivery('2026-12-17 10:00', 5);

        $hit = $this->work('employee_number=EMP-0123&from=2025-12-20&q=kanaya')->assertOk();
        $this->assertSame(['PO-OLD'], array_column($hit->json('data.periods'), 'payout_code'));
        $this->assertSame(12, $hit->json('data.periods.0.totals.sewing_qty'));
        $this->assertSame(17, $hit->json('data.summary.total_qty'));

        $this->work('employee_number=EMP-0123&q=%25%25')->assertOk()->assertJsonCount(0, 'data.pending.rows');
        $this->work('employee_number=EMP-0123&q=Dast_r')->assertOk()->assertJsonCount(0, 'data.pending.rows');
    }

    public function test_same_named_articles_have_different_article_ids(): void
    {
        $twin = $this->readyItem(10, $this->article('Daster Kanaya', 9000));
        $this->delivery('2026-12-17 10:00', 5);
        $this->delivery('2026-12-17 11:00', 6, item: $twin);

        $rows = $this->work()->assertOk()->json('data.pending.rows');

        $this->assertSame('Daster Kanaya', $rows[0]['article']);
        $this->assertSame($rows[0]['article'], $rows[1]['article']);
        $this->assertNotSame($rows[0]['article_id'], $rows[1]['article_id']);
    }

    // ---- pickups_open ----

    public function test_pickups_open_lists_only_goods_still_held_regardless_of_dates(): void
    {
        $open = $this->pickupItem(60, 20, picked: '2026-01-05 09:00');
        $this->pickupItem(10, 10);
        $this->pickupItem(10, 0, status: PickupItemStatus::Done);
        $this->pickupItem(10, 0, cancelled: true);
        $this->pickupItem(10, 0, tailor: $this->internalTailor('EMP-9999'));

        $json = $this->work('employee_number=EMP-0123&from=2026-12-01&to=2026-12-02')->assertOk();

        $this->assertSame(
            [['pickup_item_id' => $open->id, 'picked_at' => '2026-01-05', 'wo_number' => $this->item->workOrder->number, 'article' => 'Daster Kanaya', 'color' => 'Black', 'size' => 'M', 'qty' => 60, 'delivered_qty' => 20, 'remaining_qty' => 40]],
            $json->json('data.pickups_open')
        );
    }

    // ---- no money, constant queries ----

    public function test_response_never_contains_money_keys(): void
    {
        $this->slip('PO-1', '2026-12-14', PayoutStatus::Paid, 'approved', [
            $this->delivery('2026-12-10 10:00', 20), $this->revision('2026-12-11 10:00', 2, 'Kancing'), $this->attendance('2026-12-12'),
        ]);
        $this->delivery('2026-12-17 10:00', 3);
        $this->pickupItem(10, 2);

        $json = $this->work('employee_number=EMP-0123&from=2026-12-01')->assertOk()->json();

        $this->assertSame([], $this->forbiddenKeysIn($json));
    }

    public function test_query_count_is_constant_regardless_of_row_count(): void
    {
        $this->delivery('2026-12-17 10:00', 1);
        $small = $this->countQueries(fn () => $this->work()->assertOk());

        foreach (range(1, 12) as $day) {
            $delivery = $this->delivery('2026-12-0'.min($day, 9).' 10:00', $day);
            $this->revision('2026-12-0'.min($day, 9).' 12:00', 1, 'Kancing');
            $this->slip('PO-'.$day, '2026-12-1'.($day % 5), PayoutStatus::Draft, 'submitted', [$delivery]);
            $this->pickupItem(10, 1);
        }
        $large = $this->countQueries(fn () => $this->work('employee_number=EMP-0123&from=2026-12-01')->assertOk());

        $this->assertSame($small, $large);
    }

    // ---- helpers ----

    private function work(string $query = 'employee_number=EMP-0123'): TestResponse
    {
        return $this->withHeaders(['X-Internal-Key' => self::INTERNAL_KEY])->getJson(self::URL.'?'.$query);
    }

    /** @param  array<string, mixed>  $data */
    private function statusOfSingleRow(array $data): string
    {
        $rows = array_merge($data['pending']['rows'], ...array_column($data['periods'], 'rows'));
        $this->assertCount(1, $rows);

        return $rows[0]['status'];
    }

    private function internalTailor(string $employeeNumber): Tailor
    {
        $tailor = $this->tailor();
        $tailor->update(['hr_employee_number' => $employeeNumber]);

        return $tailor;
    }

    private function delivery(string $at, int $qty, bool $payable = true, ?Tailor $tailor = null, ?WorkOrderItem $item = null): SewingDelivery
    {
        $tailor ??= $this->tailor;
        $item ??= $this->item;
        $pickupItem = $this->pickupItem(max($qty, 1), $qty, tailor: $tailor, item: $item);

        return SewingDelivery::create([
            'pickup_item_id' => $pickupItem->id, 'tailor_id' => $tailor->id, 'work_order_item_id' => $item->id,
            'qty' => $qty, 'sewing_rate' => 7000, 'subtotal' => $qty * 7000, 'is_payable' => $payable, 'delivered_at' => $at,
        ]);
    }

    /** @return list<int> */
    private function bulkDeliveries(int $count): array
    {
        $pickupItem = $this->pickupItem($count, $count);
        $now = now()->toDateTimeString();
        $rows = array_map(fn (int $index) => [
            'pickup_item_id' => $pickupItem->id, 'tailor_id' => $this->tailor->id, 'work_order_item_id' => $this->item->id,
            'qty' => 1, 'sewing_rate' => 7000, 'subtotal' => 7000, 'is_payable' => true,
            'delivered_at' => '2026-12-10 08:00:00', 'created_at' => $now, 'updated_at' => $now,
        ], range(1, $count));
        DB::table('sewing_deliveries')->insert($rows);

        return SewingDelivery::query()->where('pickup_item_id', $pickupItem->id)->pluck('id')->all();
    }

    private function revision(string $completedAt, int $qty, string $part, RevisionStatus $status = RevisionStatus::Done, int $subtotal = 10000, RevisionType $type = RevisionType::Material): Revision
    {
        return Revision::create([
            'type' => $type, 'status' => $status, 'found_at' => RevisionFoundAt::Qc, 'work_order_item_id' => $this->item->id,
            'part_name' => $part, 'tailor_id' => $this->tailor->id, 'qty' => $qty, 'rate' => 5000, 'subtotal' => $subtotal,
            'reported_at' => $completedAt, 'completed_at' => $completedAt,
        ]);
    }

    private function attendance(string $date, string $status = 'present', int $mealAllowance = 30000, ?Tailor $tailor = null): TailorAttendance
    {
        return TailorAttendance::create([
            'tailor_id' => ($tailor ?? $this->tailor)->id, 'date' => $date, 'status' => $status, 'meal_allowance' => $mealAllowance, 'working_hours' => 9,
        ]);
    }

    private function pickupItem(int $qty, int $delivered, PickupItemStatus $status = PickupItemStatus::Open, bool $cancelled = false, ?Tailor $tailor = null, ?WorkOrderItem $item = null, string $picked = '2026-12-15 08:00'): PickupItem
    {
        $tailor ??= $this->tailor;
        $pickup = Pickup::create(['tailor_id' => $tailor->id, 'picked_at' => $picked]);

        return PickupItem::create([
            'pickup_id' => $pickup->id, 'tailor_id' => $tailor->id, 'work_order_item_id' => ($item ?? $this->item)->id,
            'qty' => $qty, 'delivered_qty' => $delivered, 'sewing_rate' => 7000, 'status' => $status,
            'cancelled_at' => $cancelled ? now() : null,
        ]);
    }

    /** @param  list<SewingDelivery|Revision|TailorAttendance>  $sources */
    private function slip(string $code, string $cutoff, PayoutStatus $status, ?string $hrStatus, array $sources, ?string $paidAt = null): PayoutSlip
    {
        $payout = Payout::create(['code' => $code, 'cutoff_date' => $cutoff, 'hr_status' => $hrStatus]);
        $slip = PayoutSlip::create([
            'payout_id' => $payout->id, 'tailor_id' => $this->tailor->id, 'invoice_number' => $code.'-0001', 'public_token' => 'tok-'.$code,
            'status' => $status, 'qty' => 0, 'gross_amount' => 0, 'bonus_amount' => 0, 'deduction_amount' => 0, 'net_amount' => 0,
            'paid_at' => $status === PayoutStatus::Paid ? ($paidAt ?? now()) : null,
        ]);

        foreach ($sources as $source) {
            $slip->lines()->create($this->lineFor($source));
        }

        return $slip;
    }

    /** @return array<string, mixed> */
    private function lineFor(SewingDelivery|Revision|TailorAttendance $source): array
    {
        $base = ['description' => 'x', 'rate' => 1000, 'subtotal' => 1000, 'occurred_at' => now()];

        return match (true) {
            $source instanceof SewingDelivery => $base + ['type' => PayoutLineType::Sewing, 'sewing_delivery_id' => $source->id, 'qty' => $source->qty],
            $source instanceof Revision => $base + ['type' => PayoutLineType::Revision, 'revision_id' => $source->id, 'qty' => $source->qty],
            default => $base + ['type' => PayoutLineType::MealAllowance, 'tailor_attendance_id' => $source->id, 'qty' => 1],
        };
    }

    private function countQueries(callable $action): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $action();

        return count(DB::getQueryLog());
    }

    /**
     * @param  array<mixed>  $data
     * @return list<string>
     */
    private function forbiddenKeysIn(array $data): array
    {
        $found = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array($key, self::FORBIDDEN_KEYS, true)) {
                $found[] = $key;
            }
            if (is_array($value)) {
                $found = array_merge($found, $this->forbiddenKeysIn($value));
            }
        }

        return $found;
    }
}

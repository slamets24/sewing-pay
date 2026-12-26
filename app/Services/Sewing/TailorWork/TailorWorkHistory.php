<?php

namespace App\Services\Sewing\TailorWork;

use App\Enums\PayoutStatus;
use App\Enums\TailorWorkRowType;
use App\Enums\TailorWorkStatus;
use App\Models\Tailor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Work history of one internal tailor: rows grouped per payout (gajian) plus a "belum masuk slip" group,
 * a summary over everything that is shown, and the goods still held. Never exposes money.
 */
class TailorWorkHistory
{
    public const DEFAULT_PER_PAGE = 6;

    public const MAX_PER_PAGE = 12;

    public const MAX_PENDING_ROWS = 500;

    public const MAX_PERIOD_ROWS = 1000;

    public function __construct(
        private readonly TailorWorkRowsQuery $rowsQuery,
        private readonly TailorWorkPickupsQuery $pickupsQuery,
    ) {}

    /**
     * @param  array{from?: ?string, to?: ?string, page?: ?int, per_page?: ?int, q?: ?string}  $input
     * @return array<string, mixed>
     */
    public function build(Tailor $tailor, array $input, CarbonImmutable $today): array
    {
        $lastPaidCutoff = $this->lastPaidCutoff($tailor);
        $filter = TailorWorkFilter::resolve($input, $lastPaidCutoff, $today);
        $rows = $this->rowsQuery->fetch($tailor, $filter);

        $pending = $rows->filter(fn (TailorWorkRow $row) => $row->status === TailorWorkStatus::NotOnSlip)->values();
        $periods = $rows->filter(fn (TailorWorkRow $row) => $row->status !== TailorWorkStatus::NotOnSlip)->groupBy('payoutId');
        $orderedPeriods = $periods->sortByDesc(fn (Collection $group) => [$group->first()->periodEnd, $group->first()->payoutId])->values();

        return [
            'tailor' => $this->tailorPayload($tailor),
            'summary' => $this->summary($rows, $lastPaidCutoff, $filter),
            'pending' => $filter->page === 1 ? $this->pendingPayload($pending) : null,
            'periods' => $orderedPeriods->forPage($filter->page, $filter->perPage)->map(fn (Collection $group) => $this->periodPayload($group))->values()->all(),
            'pickups_open' => $this->pickupsQuery->fetch($tailor),
            'pagination' => $this->pagination($orderedPeriods->count(), $filter),
        ];
    }

    private function lastPaidCutoff(Tailor $tailor): ?CarbonImmutable
    {
        $cutoff = DB::table('payout_slips as ps')
            ->join('payouts as p', 'p.id', '=', 'ps.payout_id')
            ->where('ps.tailor_id', $tailor->id)
            ->where('ps.status', PayoutStatus::Paid->value)
            ->max('p.cutoff_date');

        return $cutoff === null ? null : CarbonImmutable::parse($cutoff)->startOfDay();
    }

    /** @return array<string, mixed> */
    private function tailorPayload(Tailor $tailor): array
    {
        return [
            'id' => $tailor->id,
            'code' => $tailor->code,
            'name' => $tailor->name,
            'hr_employee_number' => $tailor->hr_employee_number,
        ];
    }

    /**
     * Counted over every row shown for this request (all pages, hidden last paid payout excluded).
     *
     * @param  Collection<int, TailorWorkRow>  $rows
     * @return array<string, mixed>
     */
    private function summary(Collection $rows, ?CarbonImmutable $lastPaidCutoff, TailorWorkFilter $filter): array
    {
        $byStatus = [];
        foreach (TailorWorkStatus::cases() as $status) {
            $byStatus[$status->value] = $this->quantities($rows->filter(fn (TailorWorkRow $row) => $row->status === $status));
        }

        $total = $this->quantities($rows);

        return [
            'period_from' => $lastPaidCutoff?->addDay()->toDateString(),
            'period_to' => $filter->to->toDateString(),
            'total_qty' => $total['qty'],
            'total_meal_days' => $total['meal_days'],
            'by_status' => $byStatus,
        ];
    }

    /**
     * @param  Collection<int, TailorWorkRow>  $rows
     * @return array{qty: int, meal_days: int}
     */
    private function quantities(Collection $rows): array
    {
        return [
            'qty' => (int) $rows->where('type', '!=', TailorWorkRowType::Meal)->sum('qty'),
            'meal_days' => $rows->where('type', TailorWorkRowType::Meal)->count(),
        ];
    }

    /**
     * @param  Collection<int, TailorWorkRow>  $pending
     * @return array<string, mixed>
     */
    private function pendingPayload(Collection $pending): array
    {
        return ['status' => TailorWorkStatus::NotOnSlip->value] + $this->rowsPayload($pending, self::MAX_PENDING_ROWS);
    }

    /**
     * @param  Collection<int, TailorWorkRow>  $group
     * @return array<string, mixed>
     */
    private function periodPayload(Collection $group): array
    {
        $first = $group->first();

        return [
            'payout_code' => $first->payoutCode,
            'period_start' => $first->periodStart,
            'period_end' => $first->periodEnd,
            'invoice_number' => $first->invoiceNumber,
            'status' => $first->status->value,
            'paid_at' => $first->paidAt,
            'totals' => [
                'sewing_qty' => (int) $group->where('type', TailorWorkRowType::Sewing)->sum('qty'),
                'revision_qty' => (int) $group->where('type', TailorWorkRowType::Revision)->sum('qty'),
                'meal_days' => $group->where('type', TailorWorkRowType::Meal)->count(),
            ],
        ] + $this->rowsPayload($group, self::MAX_PERIOD_ROWS);
    }

    /**
     * @param  Collection<int, TailorWorkRow>  $rows
     * @return array{rows_total: int, truncated: bool, rows: list<array<string, mixed>>}
     */
    private function rowsPayload(Collection $rows, int $limit): array
    {
        return [
            'rows_total' => $rows->count(),
            'truncated' => $rows->count() > $limit,
            'rows' => $rows->take($limit)->map(fn (TailorWorkRow $row) => $row->toArray())->values()->all(),
        ];
    }

    /** @return array{page: int, per_page: int, total: int, last_page: int} */
    private function pagination(int $total, TailorWorkFilter $filter): array
    {
        return [
            'page' => $filter->page,
            'per_page' => $filter->perPage,
            'total' => $total,
            'last_page' => max(1, (int) ceil($total / $filter->perPage)),
        ];
    }
}

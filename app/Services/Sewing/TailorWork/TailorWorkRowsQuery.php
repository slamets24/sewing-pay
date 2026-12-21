<?php

namespace App\Services\Sewing\TailorWork;

use App\Enums\PayoutStatus;
use App\Enums\RevisionStatus;
use App\Enums\RevisionType;
use App\Enums\TailorWorkRowType;
use App\Models\Payout;
use App\Models\Tailor;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reads the three work sources of one tailor (setoran, finished material revisions, meal days) in one query each.
 * Only the columns that are sent out are selected; rates and subtotals are used in WHERE at most, never selected.
 */
class TailorWorkRowsQuery
{
    private const SLIP_COLUMNS = [
        'ps.status as slip_status', 'ps.invoice_number', 'ps.paid_at',
        'p.id as payout_id', 'p.code as payout_code', 'p.period_start', 'p.cutoff_date', 'p.hr_status',
    ];

    private const ORDER_COLUMNS = [
        'wo.number as wo_number', 'a.id as article_id', 'a.name as article_name', 'woi.color', 'woi.size',
    ];

    /**
     * Rows that are shown: not-yet-on-slip work up to `to`, plus every row of a slip whose payout ends inside the window.
     *
     * @return Collection<int, TailorWorkRow>
     */
    public function fetch(Tailor $tailor, TailorWorkFilter $filter): Collection
    {
        $rows = $this->sewing($tailor, $filter)->get()->map(fn (object $record) => TailorWorkRow::fromRecord(TailorWorkRowType::Sewing, $record))
            ->concat($this->revisions($tailor, $filter)->get()->map(fn (object $record) => TailorWorkRow::fromRecord(TailorWorkRowType::Revision, $record)));

        if ($filter->search === null) {
            $rows = $rows->concat($this->meals($tailor, $filter)->get()->map(fn (object $record) => TailorWorkRow::fromRecord(TailorWorkRowType::Meal, $record)));
        }

        return $rows->sort(fn (TailorWorkRow $a, TailorWorkRow $b) => [$b->occurredAt, $b->sourceId] <=> [$a->occurredAt, $a->sourceId])->values();
    }

    private function sewing(Tailor $tailor, TailorWorkFilter $filter): Builder
    {
        $query = DB::table('sewing_deliveries as src')
            ->where('src.tailor_id', $tailor->id)
            ->where('src.is_payable', true)
            ->select(['src.id', 'src.delivered_at as occurred_at', 'src.qty', DB::raw('NULL as detail'), ...self::ORDER_COLUMNS, ...self::SLIP_COLUMNS]);

        return $this->scoped($this->joinOrder($this->joinSlip($query, 'sewing_delivery_id')), 'src.delivered_at', $filter);
    }

    private function revisions(Tailor $tailor, TailorWorkFilter $filter): Builder
    {
        $query = DB::table('revisions as src')
            ->where('src.tailor_id', $tailor->id)
            ->where('src.type', RevisionType::Material->value)
            ->where('src.status', RevisionStatus::Done->value)
            ->where('src.subtotal', '>', 0)
            ->select(['src.id', 'src.completed_at as occurred_at', 'src.qty', 'src.part_name as detail', ...self::ORDER_COLUMNS, ...self::SLIP_COLUMNS]);

        return $this->scoped($this->joinOrder($this->joinSlip($query, 'revision_id')), 'src.completed_at', $filter);
    }

    private function meals(Tailor $tailor, TailorWorkFilter $filter): Builder
    {
        $query = DB::table('tailor_attendances as src')
            ->where('src.tailor_id', $tailor->id)
            ->where('src.status', 'present')
            ->where('src.meal_allowance', '>', 0)
            ->select([
                'src.id', 'src.date as occurred_at', DB::raw('1 as qty'), DB::raw('NULL as detail'),
                DB::raw('NULL as wo_number'), DB::raw('NULL as article_id'), DB::raw('NULL as article_name'),
                DB::raw('NULL as color'), DB::raw('NULL as size'), ...self::SLIP_COLUMNS,
            ]);

        return $this->scoped($this->joinSlip($query, 'tailor_attendance_id'), 'src.date', $filter);
    }

    private function joinSlip(Builder $query, string $lineColumn): Builder
    {
        return $query
            ->leftJoin('payout_slip_lines as psl', 'psl.'.$lineColumn, '=', 'src.id')
            ->leftJoin('payout_slips as ps', 'ps.id', '=', 'psl.payout_slip_id')
            ->leftJoin('payouts as p', 'p.id', '=', 'ps.payout_id');
    }

    private function joinOrder(Builder $query): Builder
    {
        return $query
            ->leftJoin('work_order_items as woi', 'woi.id', '=', 'src.work_order_item_id')
            ->leftJoin('work_orders as wo', 'wo.id', '=', 'woi.work_order_id')
            ->leftJoin('articles as a', 'a.id', '=', 'woi.article_id');
    }

    private function scoped(Builder $query, string $dateColumn, TailorWorkFilter $filter): Builder
    {
        $query->where(function (Builder $window) use ($dateColumn, $filter): void {
            $window->where(fn (Builder $pending) => $this->notOnSlip($pending)->whereDate($dateColumn, '<=', $filter->to->toDateString()))
                ->orWhere(fn (Builder $period) => $this->onSlipEndingWithin($period, $filter));
        });

        return $filter->search === null ? $query : $this->matchingSearch($query, $filter->search);
    }

    /** Same rule as TailorWorkStatus::NotOnSlip. */
    private function notOnSlip(Builder $query): Builder
    {
        return $query->where(function (Builder $rule): void {
            $rule->whereNull('psl.id')->orWhere(function (Builder $draft): void {
                $draft->where('ps.status', '!=', PayoutStatus::Paid->value)
                    ->where(fn (Builder $hr) => $hr->whereNull('p.hr_status')->orWhere('p.hr_status', Payout::HR_RETURNED));
            });
        });
    }

    private function onSlipEndingWithin(Builder $query, TailorWorkFilter $filter): Builder
    {
        return $query->whereNotNull('p.id')
            ->where(fn (Builder $rule) => $rule->where('ps.status', PayoutStatus::Paid->value)->orWhereIn('p.hr_status', [Payout::HR_SUBMITTED, Payout::HR_APPROVED]))
            ->whereDate('p.cutoff_date', '>=', $filter->periodsFrom->toDateString())
            ->whereDate('p.cutoff_date', '<=', $filter->to->toDateString());
    }

    private function matchingSearch(Builder $query, string $search): Builder
    {
        $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search)).'%';

        return $query->where(fn (Builder $match) => $match
            ->whereRaw("LOWER(a.name) LIKE ? ESCAPE '!'", [$pattern])
            ->orWhereRaw("LOWER(wo.number) LIKE ? ESCAPE '!'", [$pattern]));
    }
}

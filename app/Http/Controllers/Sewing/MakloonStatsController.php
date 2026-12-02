<?php

namespace App\Http\Controllers\Sewing;

use App\Enums\PickupItemStatus;
use App\Enums\TailorType;
use App\Http\Controllers\Controller;
use App\Models\PickupItem;
use App\Models\Revision;
use App\Models\SewingDelivery;
use App\Models\Tailor;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Statistik khusus penjahit makloon: ambilan, setoran, nilai, sisa di tangan, revisi, dan lama pengerjaan
 * per makloon untuk rentang tanggal yang dipilih (sama dengan pilihan rentang di Rekap Produksi).
 */
class MakloonStatsController extends Controller
{
    public function index(Request $request): Response
    {
        $preset = $request->string('preset', '30_days')->value();

        [$start, $end] = match ($preset) {
            '7_days' => [now()->subDays(6)->startOfDay(), now()->endOfDay()],
            '14_days' => [now()->subDays(13)->startOfDay(), now()->endOfDay()],
            'this_month' => [now()->startOfMonth(), now()->endOfDay()],
            'custom' => [
                $request->date('from')?->startOfDay() ?? now()->subDays(29)->startOfDay(),
                $request->date('to')?->endOfDay() ?? now()->endOfDay(),
            ],
            default => [now()->subDays(29)->startOfDay(), now()->endOfDay()],
        };

        $tailors = Tailor::query()->where('type', TailorType::Makloon->value)->orderBy('name')->get();
        $ids = $tailors->pluck('id');

        $deliveries = SewingDelivery::query()
            ->with(['pickupItem.pickup', 'workOrderItem.article'])
            ->whereIn('tailor_id', $ids)
            ->whereBetween('delivered_at', [$start, $end])
            ->get();

        $picked = PickupItem::query()
            ->with('workOrderItem.article')
            ->whereIn('tailor_id', $ids)
            ->where('status', '!=', PickupItemStatus::Cancelled->value)
            ->whereHas('pickup', fn ($query) => $query->whereBetween('picked_at', [$start, $end]))
            ->get();

        $holding = PickupItem::query()
            ->with(['pickup', 'workOrderItem.article', 'workOrderItem.workOrder'])
            ->whereIn('tailor_id', $ids)
            ->where('status', PickupItemStatus::Open->value)
            ->get()
            ->filter(fn (PickupItem $item) => $item->remainingQty() > 0);

        $revisions = Revision::query()
            ->whereIn('tailor_id', $ids)
            ->whereBetween('reported_at', [$start, $end])
            ->get();

        $unpaid = SewingDelivery::query()
            ->whereIn('tailor_id', $ids)
            ->where('is_payable', true)
            ->whereDoesntHave('makloonPaymentLine')
            ->selectRaw('tailor_id, SUM(subtotal) as amount, SUM(qty) as qty')
            ->groupBy('tailor_id')
            ->get()
            ->keyBy('tailor_id');

        $rows = $tailors
            ->map(fn (Tailor $tailor) => $this->tailorRow(
                $tailor,
                $deliveries->where('tailor_id', $tailor->id),
                $picked->where('tailor_id', $tailor->id),
                $holding->where('tailor_id', $tailor->id),
                (int) $revisions->where('tailor_id', $tailor->id)->sum('qty'),
                (int) ($unpaid->get($tailor->id)?->amount ?? 0),
            ))
            ->filter(fn (array $row) => $row['is_active'] || $row['delivered_qty'] + $row['picked_qty'] + $row['holding_qty'] + $row['unpaid_amount'] > 0)
            ->sortByDesc('delivered_qty')
            ->values();

        $deliveredQty = (int) $deliveries->sum('qty');
        $revisionQty = (int) $revisions->sum('qty');

        return Inertia::render('MakloonStats/Index', [
            'stats' => [
                'delivered_qty' => $deliveredQty,
                'delivered_amount' => (int) $deliveries->sum('subtotal'),
                'picked_qty' => (int) $picked->sum('qty'),
                'holding_qty' => (int) $holding->sum(fn (PickupItem $item) => $item->remainingQty()),
                'active_tailors' => $rows->filter(fn (array $row) => $row['delivered_qty'] + $row['picked_qty'] > 0)->count(),
                'revision_qty' => $revisionQty,
                'quality_rate' => $deliveredQty + $revisionQty > 0 ? round($deliveredQty / ($deliveredQty + $revisionQty) * 100, 1) : 100.0,
                'avg_days' => $this->averageDays($deliveries),
                'unpaid_amount' => (int) $unpaid->sum('amount'),
            ],
            'trend' => $this->trend($start, $end, $picked, $deliveries),
            'tailors' => $rows,
            'topArticles' => $deliveries
                ->groupBy(fn (SewingDelivery $delivery) => $delivery->workOrderItem?->article?->name ?? 'Artikel')
                ->map(fn (Collection $group, string $name) => ['name' => $name, 'qty' => (int) $group->sum('qty'), 'amount' => (int) $group->sum('subtotal')])
                ->sortByDesc('qty')
                ->take(8)
                ->values(),
            'filters' => [
                'preset' => $preset,
                'from' => $start->toDateString(),
                'to' => $end->toDateString(),
            ],
        ]);
    }

    /**
     * @param  Collection<int, SewingDelivery>  $deliveries
     * @param  Collection<int, PickupItem>  $picked
     * @param  Collection<int, PickupItem>  $holding
     * @return array<string, mixed>
     */
    private function tailorRow(Tailor $tailor, Collection $deliveries, Collection $picked, Collection $holding, int $revisionQty, int $unpaidAmount): array
    {
        $deliveredQty = (int) $deliveries->sum('qty');
        $oldest = $holding->map(fn (PickupItem $item) => $item->pickup?->picked_at)->filter()->sortBy(fn ($date) => $date->timestamp)->first();

        return [
            'id' => $tailor->id,
            'name' => $tailor->name,
            'code' => $tailor->code,
            'is_active' => (bool) $tailor->is_active,
            'picked_qty' => (int) $picked->sum('qty'),
            'delivered_qty' => $deliveredQty,
            'delivered_amount' => (int) $deliveries->sum('subtotal'),
            'holding_qty' => (int) $holding->sum(fn (PickupItem $item) => $item->remainingQty()),
            'oldest_holding_days' => $oldest ? (int) $oldest->copy()->startOfDay()->diffInDays(today()) : null,
            'revision_qty' => $revisionQty,
            'quality_rate' => $deliveredQty + $revisionQty > 0 ? round($deliveredQty / ($deliveredQty + $revisionQty) * 100, 1) : null,
            'avg_days' => $this->averageDays($deliveries),
            'unpaid_amount' => $unpaidAmount,
            'holding' => $holding
                ->map(fn (PickupItem $item) => [
                    'wo_number' => $item->workOrderItem?->workOrder?->number,
                    'article' => $item->workOrderItem?->article?->name ?? 'Artikel',
                    'color' => $item->workOrderItem?->color,
                    'size' => $item->workOrderItem?->size,
                    'qty' => $item->remainingQty(),
                    'since' => $item->pickup?->picked_at?->toDateString(),
                ])
                ->sortBy('since')
                ->values(),
        ];
    }

    /** Rata-rata hari dari diambil sampai disetor, ditimbang per pcs. */
    private function averageDays(Collection $deliveries): ?float
    {
        $timed = $deliveries->filter(fn (SewingDelivery $delivery) => $delivery->pickupItem?->pickup?->picked_at !== null);
        $qty = (int) $timed->sum('qty');

        if ($qty === 0) {
            return null;
        }

        $days = $timed->sum(fn (SewingDelivery $delivery) => $delivery->qty
            * max(0, $delivery->pickupItem->pickup->picked_at->copy()->startOfDay()->diffInDays($delivery->delivered_at->copy()->startOfDay())));

        return round($days / $qty, 1);
    }

    /**
     * @param  Collection<int, PickupItem>  $picked
     * @param  Collection<int, SewingDelivery>  $deliveries
     * @return list<array<string, mixed>>
     */
    private function trend(Carbon $start, Carbon $end, Collection $picked, Collection $deliveries): array
    {
        $pickedByDate = $picked->load('pickup')->groupBy(fn (PickupItem $item) => $item->pickup->picked_at->toDateString());
        $deliveredByDate = $deliveries->groupBy(fn (SewingDelivery $delivery) => $delivery->delivered_at->toDateString());
        $days = [];

        for ($cursor = $start->copy()->startOfDay(); $cursor->lte($end); $cursor->addDay()) {
            $date = $cursor->toDateString();
            $delivered = $deliveredByDate->get($date, collect());
            // Bentuknya sama dengan tren Rekap Produksi (grafiknya dipakai bersama), plus pcs yang diambil.
            $days[] = [
                'date' => $date,
                'label' => $cursor->format('d/m'),
                'full_date' => $cursor->translatedFormat('d M Y'),
                'day_name' => $cursor->translatedFormat('D'),
                'qty' => (int) $delivered->sum('qty'),
                'earnings' => (int) $delivered->sum('subtotal'),
                'deliveries_count' => $delivered->count(),
                'picked_qty' => (int) ($pickedByDate->get($date)?->sum('qty') ?? 0),
            ];
        }

        return $days;
    }
}

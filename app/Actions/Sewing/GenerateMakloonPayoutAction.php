<?php

namespace App\Actions\Sewing;

use App\Enums\PickupItemStatus;
use App\Enums\TailorType;
use App\Models\MakloonPayment;
use App\Models\MakloonPayout;
use App\Models\PickupItem;
use App\Models\SewingDelivery;
use App\Models\Tailor;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * (Hitung ulang) draft pencairan makloon: satu slip per penjahit makloon berisi
 * - setoran periode itu yang belum dibayar (dasar bayaran, qty × tarif makloon),
 * - ambilan periode itu (apa saja yang dibawa),
 * - sisa di tangan saat dihitung (sudah diambil, belum disetor).
 * Penyesuaian dan catatan yang sudah diisi tetap dipakai. Slip yang sudah dibayar tidak diubah.
 */
class GenerateMakloonPayoutAction
{
    public function execute(MakloonPayout $payout): MakloonPayout
    {
        return DB::transaction(function () use ($payout) {
            $payout = MakloonPayout::query()->lockForUpdate()->findOrFail($payout->id);

            if (! $payout->isDraft()) {
                throw ValidationException::withMessages(['payout' => 'Pencairan yang sudah dibayar tidak bisa dihitung ulang.']);
            }

            $start = $payout->period_start?->copy()->startOfDay();
            $end = $payout->cutoff_date->copy()->endOfDay();

            $existing = $payout->slips()->get();
            $paidTailorIds = $existing->filter(fn (MakloonPayment $slip) => $slip->isPaid())->pluck('tailor_id')->all();
            $kept = $existing->reject(fn (MakloonPayment $slip) => $slip->isPaid())->keyBy('tailor_id');

            // Slip draft dibuat ulang; barisnya ikut terhapus dan setorannya bebas lagi.
            $payout->slips()->where('status', '!=', MakloonPayment::PAID)->get()->each(function (MakloonPayment $slip) {
                $slip->lines()->delete();
                $slip->delete();
            });

            $deliveries = $this->unpaidDeliveries($start, $end)->groupBy('tailor_id');
            $picked = $this->pickedItems($start, $end)->groupBy('tailor_id');
            $holding = $this->holdingItems()->groupBy('tailor_id');

            $tailorIds = collect([...$deliveries->keys(), ...$picked->keys(), ...$holding->keys()])
                ->unique()
                ->reject(fn ($id) => in_array($id, $paidTailorIds, true));

            $tailors = Tailor::query()->whereIn('id', $tailorIds)->orderBy('name')->get();

            foreach ($tailors as $tailor) {
                $this->createSlip(
                    $payout,
                    $tailor,
                    $deliveries->get($tailor->id, collect()),
                    $picked->get($tailor->id, collect()),
                    $holding->get($tailor->id, collect()),
                    $kept->get($tailor->id),
                );
            }

            return $this->refreshTotals($payout);
        });
    }

    public function refreshTotals(MakloonPayout $payout): MakloonPayout
    {
        $slips = $payout->slips()->get();

        $payout->forceFill([
            'total_tailors' => $slips->count(),
            'total_qty' => (int) $slips->sum('total_qty'),
            'total_amount' => (int) $slips->sum('net_amount'),
            'generated_at' => now(),
        ])->save();

        return $payout->fresh();
    }

    /** @return Collection<int, SewingDelivery> */
    private function unpaidDeliveries(?CarbonInterface $start, CarbonInterface $end): Collection
    {
        return SewingDelivery::query()
            ->with(['workOrderItem.article', 'workOrderItem.workOrder'])
            ->where('is_payable', true)
            ->whereDoesntHave('makloonPaymentLine')
            ->whereHas('tailor', fn ($query) => $query->where('type', TailorType::Makloon->value))
            ->where('delivered_at', '<=', $end)
            ->when($start, fn ($query) => $query->where('delivered_at', '>=', $start))
            ->orderBy('delivered_at')
            ->get();
    }

    /** Ambilan dalam periode (tidak termasuk yang dibatalkan). @return Collection<int, PickupItem> */
    private function pickedItems(?CarbonInterface $start, CarbonInterface $end): Collection
    {
        return PickupItem::query()
            ->with(['pickup', 'workOrderItem.article', 'workOrderItem.workOrder'])
            ->where('status', '!=', PickupItemStatus::Cancelled->value)
            ->whereHas('tailor', fn ($query) => $query->where('type', TailorType::Makloon->value))
            ->whereHas('pickup', fn ($query) => $query
                ->where('picked_at', '<=', $end)
                ->when($start, fn ($query) => $query->where('picked_at', '>=', $start)))
            ->get();
    }

    /** Masih di tangan makloon: sudah diambil, belum disetor. @return Collection<int, PickupItem> */
    private function holdingItems(): Collection
    {
        return PickupItem::query()
            ->with(['pickup', 'workOrderItem.article', 'workOrderItem.workOrder'])
            ->where('status', PickupItemStatus::Open->value)
            ->whereHas('tailor', fn ($query) => $query->where('type', TailorType::Makloon->value))
            ->get()
            ->filter(fn (PickupItem $item) => $item->remainingQty() > 0);
    }

    /**
     * @param  Collection<int, SewingDelivery>  $deliveries
     * @param  Collection<int, PickupItem>  $picked
     * @param  Collection<int, PickupItem>  $holding
     */
    private function createSlip(MakloonPayout $payout, Tailor $tailor, Collection $deliveries, Collection $picked, Collection $holding, ?MakloonPayment $kept): void
    {
        $gross = (int) $deliveries->sum('subtotal');
        $adjustment = (int) ($kept?->adjustment_amount ?? 0);
        $pickedRows = $this->rows($picked, fn (PickupItem $item) => $item->qty);
        $holdingRows = $this->rows($holding, fn (PickupItem $item) => $item->remainingQty());

        $slip = MakloonPayment::create([
            'makloon_payout_id' => $payout->id,
            'code' => MakloonPayment::nextCode($payout->cutoff_date),
            'tailor_id' => $tailor->id,
            'payment_date' => $payout->cutoff_date,
            'status' => MakloonPayment::DRAFT,
            'total_qty' => (int) $deliveries->sum('qty'),
            'picked_qty' => array_sum(array_column($pickedRows, 'qty')),
            'holding_qty' => array_sum(array_column($holdingRows, 'qty')),
            'gross_amount' => $gross,
            'adjustment_amount' => $adjustment,
            'net_amount' => max(0, $gross + $adjustment),
            'payment_method' => $kept?->payment_method ?? 'transfer',
            'notes' => $kept?->notes,
            'summary' => ['picked' => $pickedRows, 'holding' => $holdingRows],
            'created_by' => $payout->created_by,
        ]);

        foreach ($deliveries as $delivery) {
            $item = $delivery->workOrderItem;

            $slip->lines()->create([
                'sewing_delivery_id' => $delivery->id,
                'work_order_item_id' => $delivery->work_order_item_id,
                'description' => $item?->article?->name ?? 'Jahitan',
                'wo_number' => $item?->workOrder?->number,
                'color' => $item?->color,
                'size' => $item?->size,
                'qty' => $delivery->qty,
                'rate' => $delivery->sewing_rate,
                'subtotal' => $delivery->subtotal,
                'delivered_at' => $delivery->delivered_at,
            ]);
        }
    }

    /**
     * Ambilan / sisa di tangan per WO + artikel + warna/ukuran, paling lama dulu.
     *
     * @param  Collection<int, PickupItem>  $items
     * @param  callable(PickupItem): int  $qty
     * @return list<array{wo_number: ?string, article: string, color: ?string, size: ?string, qty: int, since: ?string}>
     */
    private function rows(Collection $items, callable $qty): array
    {
        return $items
            ->groupBy(fn (PickupItem $item) => $item->work_order_item_id)
            ->map(function (Collection $group) use ($qty) {
                $item = $group->first()->workOrderItem;
                $since = $group->map(fn (PickupItem $pickupItem) => $pickupItem->pickup?->picked_at?->toDateString())->filter()->min();

                return [
                    'wo_number' => $item?->workOrder?->number,
                    'article' => $item?->article?->name ?? 'Artikel',
                    'color' => $item?->color,
                    'size' => $item?->size,
                    'qty' => (int) $group->sum(fn (PickupItem $pickupItem) => $qty($pickupItem)),
                    'since' => $since,
                ];
            })
            ->filter(fn (array $row) => $row['qty'] > 0)
            ->sortBy([['since', 'asc'], ['article', 'asc']])
            ->values()
            ->all();
    }
}

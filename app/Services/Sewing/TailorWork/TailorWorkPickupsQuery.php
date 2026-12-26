<?php

namespace App\Services\Sewing\TailorWork;

use App\Enums\PickupItemStatus;
use App\Models\Tailor;
use Illuminate\Support\Facades\DB;

/** Goods the tailor took and has not handed back yet. Not affected by the from/to window; no rates. */
class TailorWorkPickupsQuery
{
    public const LIMIT = 200;

    /** @return list<array<string, mixed>> */
    public function fetch(Tailor $tailor): array
    {
        return DB::table('pickup_items as pi')
            ->join('pickups as pk', 'pk.id', '=', 'pi.pickup_id')
            ->leftJoin('work_order_items as woi', 'woi.id', '=', 'pi.work_order_item_id')
            ->leftJoin('work_orders as wo', 'wo.id', '=', 'woi.work_order_id')
            ->leftJoin('articles as a', 'a.id', '=', 'woi.article_id')
            ->where('pi.tailor_id', $tailor->id)
            ->where('pi.status', PickupItemStatus::Open->value)
            ->whereNull('pi.cancelled_at')
            ->whereColumn('pi.qty', '>', 'pi.delivered_qty')
            ->orderByDesc('pk.picked_at')
            ->orderByDesc('pi.id')
            ->limit(self::LIMIT)
            ->get(['pi.id', 'pk.picked_at', 'wo.number as wo_number', 'a.name as article_name', 'woi.color', 'woi.size', 'pi.qty', 'pi.delivered_qty'])
            ->map(fn (object $record): array => [
                'pickup_item_id' => (int) $record->id,
                'picked_at' => substr((string) $record->picked_at, 0, 10),
                'wo_number' => $record->wo_number,
                'article' => $record->article_name,
                'color' => $record->color,
                'size' => $record->size,
                'qty' => (int) $record->qty,
                'delivered_qty' => (int) $record->delivered_qty,
                'remaining_qty' => (int) $record->qty - (int) $record->delivered_qty,
            ])
            ->all();
    }
}

<?php

namespace App\Actions\Sewing;

use App\Models\WorkOrder;
use Illuminate\Support\Facades\DB;

/**
 * Tombol "Samakan ke OPSEW" di packingv2: packing mengirim status semua WO-nya (aktif / selesai / nonaktif),
 * OPSEW menyamakan tanda di WO yang sama. WO yang tidak ada di OPSEW dilewati; tidak ada WO yang dihapus.
 */
class SyncPackingWorkOrderStatesAction
{
    public function __construct(private readonly ApplyPackingWorkOrderStateAction $apply) {}

    /**
     * @param  list<array{id: int, state: string}>  $orders
     * @return array{matched: int, changed: array{active: list<string>, done: list<string>, hidden: list<string>}}
     */
    public function execute(array $orders): array
    {
        $states = collect($orders)->mapWithKeys(fn (array $order) => [(int) $order['id'] => (string) $order['state']]);
        $changed = [ApplyPackingWorkOrderStateAction::ACTIVE => [], ApplyPackingWorkOrderStateAction::DONE => [], ApplyPackingWorkOrderStateAction::HIDDEN => []];
        $matched = 0;

        DB::transaction(function () use ($states, &$changed, &$matched): void {
            WorkOrder::query()
                ->whereIn('packing_production_order_id', $states->keys()->all())
                ->orderBy('id')
                ->each(function (WorkOrder $workOrder) use ($states, &$changed, &$matched): void {
                    $matched++;
                    $state = $states[$workOrder->packing_production_order_id];

                    if ($this->apply->execute($workOrder, $state)) {
                        $changed[$state][] = $workOrder->number;
                    }
                });
        });

        return ['matched' => $matched, 'changed' => $changed];
    }
}

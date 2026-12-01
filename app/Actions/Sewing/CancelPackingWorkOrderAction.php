<?php

namespace App\Actions\Sewing;

use App\Models\WorkOrder;
use App\Models\WorkOrderItem;
use Illuminate\Support\Facades\DB;

/**
 * WO Produksi dinonaktifkan / dihapus di packingv2.
 * - Belum ada baris yang mulai dikerjakan (cutting, gudang, atau diambil penjahit): WO jahitnya ikut dihapus.
 * - Sudah mulai dikerjakan: tidak dihapus (barangnya nyata ada di gudang / penjahit), tapi ditandai
 *   "nonaktif di packing" supaya keluar dari tab Semua / brand — jumlahnya sama lagi dengan daftar WO packing.
 *   Kalau WO diaktifkan lagi di packing, packing mengirim ulang WO-nya dan tandanya hilang.
 */
class CancelPackingWorkOrderAction
{
    public const DELETED = 'deleted';

    public const HIDDEN = 'hidden';

    public const MISSING = 'missing';

    /**
     * @return self::DELETED|self::HIDDEN|self::MISSING
     */
    public function execute(int $packingId): string
    {
        return DB::transaction(function () use ($packingId): string {
            $workOrder = WorkOrder::query()
                ->with('items')
                ->where('packing_production_order_id', $packingId)
                ->lockForUpdate()
                ->first();

            if (! $workOrder) {
                return self::MISSING;
            }

            if ($workOrder->items->contains(fn (WorkOrderItem $item) => $item->hasStarted())) {
                $workOrder->forceFill(['packing_hidden_at' => $workOrder->packing_hidden_at ?? now()])->save();

                return self::HIDDEN;
            }

            $workOrder->delete();

            return self::DELETED;
        });
    }
}

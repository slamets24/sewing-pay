<?php

namespace App\Actions\Sewing;

use App\Models\WorkOrder;

/**
 * Status WO di packingv2, disimpan di WO OPSEW-nya:
 * - active: tampil di WO aktif packing (draft / pending / proses) → ikut tab Semua;
 * - done:   sudah "selesai" di packing → tab "Selesai di packing";
 * - hidden: dinonaktifkan / dihapus di packing → tab "Nonaktif di packing".
 * WO tidak pernah dihapus di sini: barang yang sudah dikerjakan tetap tercatat.
 */
class ApplyPackingWorkOrderStateAction
{
    public const ACTIVE = 'active';

    public const DONE = 'done';

    public const HIDDEN = 'hidden';

    public const STATES = [self::ACTIVE, self::DONE, self::HIDDEN];

    /** Status WO packing yang tampil di WO aktif packing. */
    public const PACKING_ACTIVE_STATUSES = ['draft', 'pending', 'proses'];

    /** Status mentah WO packing (draft / pending / proses / selesai) → state di atas. */
    public static function stateOfStatus(?string $status): string
    {
        return $status === 'selesai' ? self::DONE : self::ACTIVE;
    }

    /**
     * @return bool true kalau statusnya berubah
     */
    public function execute(WorkOrder $workOrder, string $state): bool
    {
        $hiddenAt = $state === self::HIDDEN ? ($workOrder->packing_hidden_at ?? now()) : null;
        $doneAt = $state === self::DONE ? ($workOrder->packing_done_at ?? now()) : null;

        $changed = ($hiddenAt === null) !== ($workOrder->packing_hidden_at === null)
            || ($doneAt === null) !== ($workOrder->packing_done_at === null);

        if ($changed) {
            $workOrder->forceFill(['packing_hidden_at' => $hiddenAt, 'packing_done_at' => $doneAt])->save();
        }

        return $changed;
    }

    public static function stateOf(WorkOrder $workOrder): string
    {
        return match (true) {
            $workOrder->packing_hidden_at !== null => self::HIDDEN,
            $workOrder->packing_done_at !== null => self::DONE,
            default => self::ACTIVE,
        };
    }
}

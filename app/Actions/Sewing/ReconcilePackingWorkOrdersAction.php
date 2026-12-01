<?php

namespace App\Actions\Sewing;

use App\Models\WorkOrder;
use App\Services\Sewing\PackingWorkOrderClient;

/**
 * Menyamakan tanda "nonaktif di packing" dengan daftar WO packing saat ini.
 *
 * WO dari packing yang tidak ada lagi di daftar packing (dinonaktifkan / dihapus di sana, termasuk yang dulu
 * ditolak dihapus karena sudah mulai dikerjakan di OPSEW) ditandai nonaktif — tidak dihapus. WO yang ditandai
 * tapi muncul lagi di daftar packing (diaktifkan lagi) tandanya dilepas.
 */
class ReconcilePackingWorkOrdersAction
{
    /** Packing hanya memberi WO yang dibuat setahun terakhir; WO OPSEW yang lebih tua tidak dinilai. */
    private const WINDOW_DAYS = 365;

    public function __construct(private readonly PackingWorkOrderClient $client) {}

    /**
     * @return array{hidden: list<string>, restored: list<string>}
     */
    public function execute(): array
    {
        $activeIds = [];

        foreach ($this->client->recent(self::WINDOW_DAYS, includeDone: true) as $order) {
            $activeIds[(int) ($order['packing_production_order_id'] ?? 0)] = true;
        }

        // Daftar kosong lebih mungkin gangguan di packing daripada semua WO dinonaktifkan: jangan menandai apa pun.
        if ($activeIds === []) {
            return ['hidden' => [], 'restored' => []];
        }

        $hidden = [];
        $restored = [];

        WorkOrder::query()
            ->whereNotNull('packing_production_order_id')
            // Sedikit lebih sempit dari jendela packing, supaya WO di tepi jendela tidak salah ditandai.
            ->where('created_at', '>=', now()->subDays(self::WINDOW_DAYS - 30))
            ->orderBy('id')
            ->each(function (WorkOrder $workOrder) use ($activeIds, &$hidden, &$restored): void {
                $active = isset($activeIds[$workOrder->packing_production_order_id]);

                if (! $active && $workOrder->packing_hidden_at === null) {
                    $workOrder->forceFill(['packing_hidden_at' => now()])->save();
                    $hidden[] = $workOrder->number;
                } elseif ($active && $workOrder->packing_hidden_at !== null) {
                    $workOrder->forceFill(['packing_hidden_at' => null])->save();
                    $restored[] = $workOrder->number;
                }
            });

        return ['hidden' => $hidden, 'restored' => $restored];
    }
}

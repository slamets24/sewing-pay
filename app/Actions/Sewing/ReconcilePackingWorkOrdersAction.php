<?php

namespace App\Actions\Sewing;

use App\Models\WorkOrder;
use App\Services\Sewing\PackingWorkOrderClient;

/**
 * Menyamakan tanda "nonaktif / selesai di packing" dengan daftar WO packing saat ini.
 *
 * WO dari packing yang tidak ada lagi di daftar packing (dinonaktifkan / dihapus di sana, termasuk yang dulu
 * ditolak dihapus karena sudah mulai dikerjakan di OPSEW) ditandai nonaktif, WO berstatus "selesai" di packing ditandai
 * selesai di packing — tidak ada yang dihapus. WO yang aktif lagi di packing tandanya dilepas.
 */
class ReconcilePackingWorkOrdersAction
{
    /** Packing hanya memberi WO yang dibuat setahun terakhir; WO OPSEW yang lebih tua tidak dinilai. */
    private const WINDOW_DAYS = 365;

    public function __construct(
        private readonly PackingWorkOrderClient $client,
        private readonly ApplyPackingWorkOrderStateAction $apply,
    ) {}

    /**
     * @return array{hidden: list<string>, done: list<string>, restored: list<string>}
     */
    public function execute(): array
    {
        $states = [];

        foreach ($this->client->recent(self::WINDOW_DAYS, includeDone: true) as $order) {
            $states[(int) ($order['packing_production_order_id'] ?? 0)] = ApplyPackingWorkOrderStateAction::stateOfStatus($order['status'] ?? null);
        }

        $result = ['hidden' => [], 'done' => [], 'restored' => []];

        // Daftar kosong lebih mungkin gangguan di packing daripada semua WO dinonaktifkan: jangan menandai apa pun.
        if ($states === []) {
            return $result;
        }

        WorkOrder::query()
            ->whereNotNull('packing_production_order_id')
            // Sedikit lebih sempit dari jendela packing, supaya WO di tepi jendela tidak salah ditandai.
            ->where('created_at', '>=', now()->subDays(self::WINDOW_DAYS - 30))
            ->orderBy('id')
            ->each(function (WorkOrder $workOrder) use ($states, &$result): void {
                // Tidak ada di daftar packing (yang sudah memuat WO selesai) = dinonaktifkan / dihapus di sana.
                $state = $states[$workOrder->packing_production_order_id] ?? ApplyPackingWorkOrderStateAction::HIDDEN;

                if ($this->apply->execute($workOrder, $state)) {
                    $result[match ($state) {
                        ApplyPackingWorkOrderStateAction::HIDDEN => 'hidden',
                        ApplyPackingWorkOrderStateAction::DONE => 'done',
                        default => 'restored',
                    }][] = $workOrder->number;
                }
            });

        return $result;
    }
}

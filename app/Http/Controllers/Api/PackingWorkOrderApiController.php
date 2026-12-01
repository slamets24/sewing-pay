<?php

namespace App\Http\Controllers\Api;

use App\Actions\Sewing\ApplyPackingWorkOrderStateAction;
use App\Actions\Sewing\CancelPackingWorkOrderAction;
use App\Actions\Sewing\ReceivePackingWorkOrderAction;
use App\Actions\Sewing\SyncPackingWorkOrderStatesAction;
use App\Actions\Sewing\UpsertPackingWorkOrderAction;
use App\Enums\PickupItemStatus;
use App\Http\Controllers\Controller;
use App\Models\WorkOrder;
use App\Models\WorkOrderItem;
use App\Presenters\PackingWorkOrderProgressPresenter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Endpoint server-to-server untuk packingv2:
 * - packingv2 mengirim WO Produksi setiap kali dibuat atau berubah (nomor, qty, baris); OPSEW ikut menyamakan.
 * - packingv2 menghapus WO yang dinonaktifkan / dihapus (kalau belum mulai dikerjakan).
 * - packingv2 membaca progres produksi per WO.
 */
class PackingWorkOrderApiController extends Controller
{
    public function __construct(
        private readonly UpsertPackingWorkOrderAction $upsert,
        private readonly CancelPackingWorkOrderAction $cancel,
        private readonly SyncPackingWorkOrderStatesAction $states,
        private readonly PackingWorkOrderProgressPresenter $progress,
    ) {}

    /**
     * PUT /api/v1/packing/work-orders/{packingId}
     * Membuat WO kalau belum ada, atau menyamakan WO yang sudah ada dengan isi terbaru dari packingv2.
     */
    public function store(Request $request, int $packingId): JsonResponse
    {
        $validated = $request->validate(ReceivePackingWorkOrderAction::rules());

        $result = $this->upsert->execute([...$validated, 'packing_production_order_id' => $packingId]);
        $workOrder = $result['work_order'];

        return response()->json([
            'message' => $result['created'] ? 'WO diterima OPSEW.' : 'WO di OPSEW diperbarui.',
            'warnings' => $result['warnings'],
            'data' => [
                'sweing_pay_work_order_id' => $workOrder->id,
                'number' => $workOrder->number,
                'packing_production_order_id' => $workOrder->packing_production_order_id,
                'items_count' => $workOrder->items->count(),
            ],
        ], $result['created'] ? 201 : 200);
    }

    /**
     * DELETE /api/v1/packing/work-orders/{packingId}
     * WO dinonaktifkan / dihapus di packingv2. Yang sudah mulai dikerjakan tidak dihapus, hanya ditandai nonaktif.
     */
    public function destroy(int $packingId): JsonResponse
    {
        $result = $this->cancel->execute($packingId);

        return response()->json([
            'message' => match ($result) {
                CancelPackingWorkOrderAction::DELETED => 'WO dihapus dari OPSEW.',
                CancelPackingWorkOrderAction::HIDDEN => 'WO sudah mulai dikerjakan di OPSEW, jadi tidak dihapus — ditandai nonaktif di packing.',
                default => 'WO tidak ada di OPSEW.',
            },
            'deleted' => $result === CancelPackingWorkOrderAction::DELETED,
            'hidden' => $result === CancelPackingWorkOrderAction::HIDDEN,
        ]);
    }

    /**
     * POST /api/v1/packing/work-orders/states
     * Tombol "Samakan ke OPSEW" di packing: status semua WO packing (active / done / hidden), dikirim per kelompok.
     */
    public function states(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'orders' => ['required', 'array', 'max:1000'],
            'orders.*.id' => ['required', 'integer', 'min:1'],
            'orders.*.state' => ['required', 'string', Rule::in(ApplyPackingWorkOrderStateAction::STATES)],
        ]);

        $result = $this->states->execute($validated['orders']);

        return response()->json([
            'message' => "{$result['matched']} WO ada di OPSEW.",
            'matched' => $result['matched'],
            'changed' => $result['changed'],
        ]);
    }

    /**
     * GET /api/v1/packing/work-orders/progress?ids=1,2,3
     * Ringkasan progres beberapa WO sekaligus (untuk Daftar WO di packingv2).
     */
    public function summaries(Request $request): JsonResponse
    {
        $ids = collect(explode(',', (string) $request->query('ids', '')))
            ->map(fn (string $id) => (int) trim($id))
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->take(100)
            ->values();

        if ($ids->isEmpty()) {
            return response()->json(['data' => (object) []]);
        }

        $data = $this->progressQuery()
            ->whereIn('packing_production_order_id', $ids)
            ->get()
            ->mapWithKeys(fn (WorkOrder $workOrder) => [
                (string) $workOrder->packing_production_order_id => $this->progress->summary($workOrder),
            ]);

        return response()->json(['data' => $data->isEmpty() ? (object) [] : $data]);
    }

    /**
     * GET /api/v1/packing/work-orders/{packingId}/progress
     * Progres per baris artikel × warna × size (untuk detail WO di packingv2).
     */
    public function show(int $packingId): JsonResponse
    {
        $workOrder = $this->progressQuery()
            ->with('items.article')
            ->where('packing_production_order_id', $packingId)
            ->first();

        if (! $workOrder) {
            return response()->json(['message' => 'WO belum ada di OPSEW.'], 404);
        }

        return response()->json(['data' => $this->progress->detail($workOrder)]);
    }

    /**
     * @return Builder<WorkOrder>
     */
    private function progressQuery(): Builder
    {
        return WorkOrder::query()->with([
            'items' => fn ($query) => WorkOrderItem::withQcShippedQty($query)->orderBy('id'),
            // Ambilan yang belum disetor, untuk tahu barang ada di penjahit internal atau vendor makloon.
            'items.pickupItems' => fn ($query) => $query->where('status', PickupItemStatus::Open->value)->with('tailor:id,name,type'),
            // Kiriman vendor proses (Bordir, Prisket, ...), untuk status "Di vendor".
            'items.vendorJobs',
        ]);
    }
}

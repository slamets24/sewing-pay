<?php

namespace App\Http\Controllers\Api;

use App\Enums\TailorType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\TailorWorkRequest;
use App\Models\Tailor;
use App\Services\Sewing\TailorWork\TailorWorkHistory;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;

class ExternalTailorWorkApiController extends Controller
{
    public function __construct(private readonly TailorWorkHistory $history) {}

    /**
     * GET /api/v1/external/tailor-work
     * Work history (setoran, material revisions, meal days) of one internal tailor, without any money amounts.
     */
    public function index(TailorWorkRequest $request): JsonResponse
    {
        $tailor = Tailor::where('hr_employee_number', $request->validated('employee_number'))->first();

        if (! $tailor) {
            return response()->json(['success' => false, 'message' => 'Penjahit tidak ditemukan di sweing-pay.', 'data' => []], 404);
        }

        if ($tailor->type !== TailorType::Internal) {
            return response()->json(['success' => false, 'code' => 'tailor_not_internal', 'message' => 'Penjahit bukan internal.'], 403);
        }

        return response()->json([
            'success' => true,
            'data' => $this->history->build($tailor, $request->filters(), CarbonImmutable::today()),
        ]);
    }
}

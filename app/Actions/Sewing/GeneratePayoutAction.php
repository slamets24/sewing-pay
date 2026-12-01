<?php

namespace App\Actions\Sewing;

use App\Enums\PayoutLineType;
use App\Enums\PayoutStatus;
use App\Enums\RevisionStatus;
use App\Enums\RevisionType;
use App\Enums\TailorType;
use App\Models\Payout;
use App\Models\PayoutSlip;
use App\Models\Revision;
use App\Models\SewingDelivery;
use App\Models\TailorAttendance;
use App\Services\Sewing\HrAzzahraClient;
use App\Services\Sewing\MealAllowancePolicy;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * (Re)builds a draft pay run: every payable setor, finished material revision, and attendance meal allowance
 * up to the cut-off date that is not on any slip yet. Bonus, deductions and notes typed earlier are kept per tailor.
 * Sebelum menghitung, absensi penjahit ditarik dari hr-azzahra. Kasbon warung/mingguan diinput admin per slip dan ikut disimpan.
 */
class GeneratePayoutAction
{
    /** Berapa hari ke belakang dari tanggal batas absensi HR ditarik ulang. */
    private const HR_ATTENDANCE_LOOKBACK_DAYS = 31;

    /**
     * Catatan untuk admin kalau HR tidak bisa dihubungi; slip tetap dihitung dari data OPSEW.
     *
     * @var list<string>
     */
    public array $warnings = [];

    public function __construct(
        private readonly HrAzzahraClient $hr,
        private readonly PullHrAttendancesAction $pullHrAttendances,
    ) {}

    /**
     * Tarik absensi penjahit dari HR sampai tanggal batas (dasar uang makan). Dipanggil di luar transaksi database.
     * Kalau HR tidak bisa dihubungi, slip tetap dihitung dari absensi yang ada di OPSEW.
     */
    public function pullHrAttendances(CarbonInterface $cutoff, ?CarbonInterface $periodStart = null): void
    {
        $this->warnings = [];

        if (! $this->hr->isConfigured()) {
            return;
        }

        try {
            $this->pullHrAttendances->execute(
                ($periodStart ?? $cutoff->copy()->subDays(self::HR_ATTENDANCE_LOOKBACK_DAYS))->toDateString(),
                $cutoff->toDateString(),
            );
        } catch (\Throwable $exception) {
            $this->warnings[] = 'Absensi HR tidak bisa ditarik, uang makan memakai absensi yang ada di OPSEW. ('.$exception->getMessage().')';
        }
    }

    /**
     * @param  bool  $pullHr  false kalau absensi HR sudah ditarik sebelumnya (CreatePayoutAction)
     */
    public function execute(Payout $payout, bool $pullHr = true): Payout
    {
        if ($pullHr) {
            $this->pullHrAttendances($payout->cutoff_date, $payout->period_start);
        }

        return DB::transaction(function () use ($payout) {
            $payout = Payout::query()->lockForUpdate()->findOrFail($payout->id);

            if (! $payout->isDraft()) {
                throw ValidationException::withMessages(['payout' => 'Pencairan yang sudah dibayar tidak bisa dihitung ulang.']);
            }

            if ($payout->isLockedByHr()) {
                throw ValidationException::withMessages(['payout' => 'Pencairan ini sedang/sudah di-acc HR, jadi tidak bisa dihitung ulang. Minta HR mengembalikannya dulu kalau perlu diubah.']);
            }

            if ($payout->slips()->where('status', PayoutStatus::Paid->value)->exists()) {
                throw ValidationException::withMessages(['payout' => 'Sudah ada slip yang dibayar, jadi pencairan ini tidak bisa dihitung ulang.']);
            }

            $adjustments = $payout->slips()->get()->keyBy('tailor_id');
            $payout->slips()->delete();

            $cutoff = $payout->cutoff_date->copy()->endOfDay();
            // Tanggal mulai kosong (pencairan lama) = semua yang belum dibayar sampai tanggal batas.
            $start = $payout->period_start?->copy()->startOfDay();
            $deliveries = $this->unpaidDeliveries($cutoff, $start)->groupBy('tailor_id');
            $revisions = $this->unpaidRevisions($cutoff, $start)->groupBy('tailor_id');
            $attendances = $this->unpaidAttendances($cutoff, $start)->groupBy('tailor_id');

            $totals = ['tailors' => 0, 'qty' => 0, 'amount' => 0];

            $allTailorIds = $deliveries->keys()
                ->merge($revisions->keys())
                ->merge($attendances->keys())
                ->unique();

            foreach ($allTailorIds as $tailorId) {
                $slip = $this->buildSlip(
                    $payout,
                    (int) $tailorId,
                    $deliveries->get($tailorId, collect()),
                    $revisions->get($tailorId, collect()),
                    $attendances->get($tailorId, collect()),
                    $adjustments->get($tailorId),
                );

                $totals['tailors']++;
                $totals['qty'] += $slip->qty;
                $totals['amount'] += $slip->net_amount;
            }

            $payout->forceFill([
                'total_tailors' => $totals['tailors'],
                'total_qty' => $totals['qty'],
                'total_amount' => $totals['amount'],
                'generated_at' => now(),
            ])->save();

            return $payout->load('slips');
        });
    }

    /**
     * @return Collection<int, SewingDelivery>
     */
    private function unpaidDeliveries(CarbonInterface $cutoff, ?CarbonInterface $start = null): Collection
    {
        return SewingDelivery::query()
            ->with('workOrderItem.article')
            ->where('is_payable', true)
            ->where('delivered_at', '<=', $cutoff)
            ->when($start, fn ($query) => $query->where('delivered_at', '>=', $start))
            ->whereDoesntHave('slipLine')
            ->whereHas('tailor', fn ($q) => $q->where('type', TailorType::Internal->value))
            ->orderBy('delivered_at')
            ->get();
    }

    /**
     * @return Collection<int, Revision>
     */
    private function unpaidRevisions(CarbonInterface $cutoff, ?CarbonInterface $start = null): Collection
    {
        return Revision::query()
            ->with('workOrderItem.article')
            ->where('type', RevisionType::Material->value)
            ->where('status', RevisionStatus::Done->value)
            ->where('subtotal', '>', 0)
            ->where('completed_at', '<=', $cutoff)
            ->when($start, fn ($query) => $query->where('completed_at', '>=', $start))
            ->whereDoesntHave('slipLine')
            ->whereHas('tailor', fn ($q) => $q->where('type', TailorType::Internal->value))
            ->orderBy('completed_at')
            ->get();
    }

    /**
     * @return Collection<int, TailorAttendance>
     */
    private function unpaidAttendances(CarbonInterface $cutoff, ?CarbonInterface $start = null): Collection
    {
        return TailorAttendance::query()
            ->where('status', 'present')
            ->where('meal_allowance', '>', 0)
            ->whereDate('date', '<=', $cutoff->toDateString())
            ->when($start, fn ($query) => $query->whereDate('date', '>=', $start->toDateString()))
            ->whereDoesntHave('slipLine')
            ->whereHas('tailor', fn ($q) => $q->where('type', TailorType::Internal->value))
            ->orderBy('date')
            ->get();
    }

    /**
     * @param  Collection<int, SewingDelivery>  $deliveries
     * @param  Collection<int, Revision>  $revisions
     * @param  Collection<int, TailorAttendance>  $attendances
     */
    private function buildSlip(
        Payout $payout,
        int $tailorId,
        Collection $deliveries,
        Collection $revisions,
        Collection $attendances,
        ?PayoutSlip $previous,
    ): PayoutSlip {
        $gross = (int) $deliveries->sum('subtotal') + (int) $revisions->sum('subtotal') + (int) $attendances->sum('meal_allowance');
        $bonus = $previous?->bonus_amount ?? 0;
        $available = $gross + $bonus;
        $kasbonWarung = min($previous?->kasbon_warung_amount ?? 0, $available);
        $kasbonMingguan = min($previous?->kasbon_mingguan_amount ?? 0, $available - $kasbonWarung);
        $deduction = min($previous?->deduction_amount ?? 0, $available - $kasbonWarung - $kasbonMingguan);

        $slip = $payout->slips()->create([
            'tailor_id' => $tailorId,
            'invoice_number' => $payout->code.'-'.Str::padLeft((string) $tailorId, 4, '0'),
            'public_token' => $previous?->public_token ?? Str::random(48),
            'status' => PayoutStatus::Draft,
            'qty' => (int) $deliveries->sum('qty'),
            'gross_amount' => $gross,
            'bonus_amount' => $bonus,
            'deduction_amount' => $deduction,
            'kasbon_warung_amount' => $kasbonWarung,
            'kasbon_mingguan_amount' => $kasbonMingguan,
            'net_amount' => $available - $deduction - $kasbonWarung - $kasbonMingguan,
            'notes' => $previous?->notes,
        ]);

        foreach ($deliveries as $delivery) {
            $slip->lines()->create([
                'type' => PayoutLineType::Sewing,
                'sewing_delivery_id' => $delivery->id,
                'description' => $delivery->workOrderItem->article->name,
                'color' => $delivery->workOrderItem->color,
                'size' => $delivery->workOrderItem->size,
                'qty' => $delivery->qty,
                'rate' => $delivery->sewing_rate,
                'subtotal' => $delivery->subtotal,
                'occurred_at' => $delivery->delivered_at,
            ]);
        }

        foreach ($revisions as $revision) {
            $slip->lines()->create([
                'type' => PayoutLineType::Revision,
                'revision_id' => $revision->id,
                'description' => "Revisi {$revision->part_name} — {$revision->workOrderItem->article->name}",
                'color' => $revision->workOrderItem->color,
                'size' => $revision->workOrderItem->size,
                'qty' => $revision->qty,
                'rate' => $revision->rate,
                'subtotal' => $revision->subtotal,
                'occurred_at' => $revision->completed_at,
            ]);
        }

        $targetDays = app(MealAllowancePolicy::class)->targetDaysFor($attendances->map(fn (TailorAttendance $attendance) => $attendance->date));

        foreach ($attendances as $attendance) {
            $dateLabel = $attendance->date->translatedFormat('d M Y');
            // Hitungan uang makan ikut tertulis di slip, mis. "30.000 − (30.000 ÷ 12 jam × 2 jam) = 25.000".
            $calculation = app(MealAllowancePolicy::class)->breakdown($attendance, $targetDays->get($attendance->date->toDateString()))['calculation'];

            $slip->lines()->create([
                'type' => PayoutLineType::MealAllowance,
                'tailor_attendance_id' => $attendance->id,
                'description' => "Uang makan {$dateLabel}: {$calculation}",
                'color' => null,
                'size' => null,
                'qty' => 1,
                'rate' => $attendance->meal_allowance,
                'subtotal' => $attendance->meal_allowance,
                'occurred_at' => $attendance->date->copy()->setTime(17, 0),
            ]);
        }

        return $slip;
    }
}

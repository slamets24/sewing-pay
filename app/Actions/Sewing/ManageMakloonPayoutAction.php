<?php

namespace App\Actions\Sewing;

use App\Enums\PayoutStatus;
use App\Models\MakloonPayment;
use App\Models\MakloonPayout;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pencairan makloon berkala: buat draft (satu draft sekaligus), atur penyesuaian per slip, tandai dibayar, hapus draft.
 */
class ManageMakloonPayoutAction
{
    public function __construct(private readonly GenerateMakloonPayoutAction $generate) {}

    public function create(string $cutoffDate, ?string $periodStart = null, ?string $notes = null, ?int $createdBy = null): MakloonPayout
    {
        $cutoff = Carbon::parse($cutoffDate)->startOfDay();
        $start = $periodStart ? Carbon::parse($periodStart)->startOfDay() : null;

        if ($start && $start->gt($cutoff)) {
            throw ValidationException::withMessages(['period_start' => 'Tanggal mulai harus sebelum atau sama dengan tanggal sampai.']);
        }

        return DB::transaction(function () use ($cutoff, $start, $notes, $createdBy) {
            if (MakloonPayout::query()->where('status', PayoutStatus::Draft->value)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['cutoff_date' => 'Masih ada draft pencairan makloon. Selesaikan atau hapus dulu.']);
            }

            $payout = MakloonPayout::create([
                'code' => $this->uniqueCode($cutoff),
                'period_start' => $start?->toDateString(),
                'cutoff_date' => $cutoff->toDateString(),
                'status' => PayoutStatus::Draft,
                'notes' => $notes,
                'created_by' => $createdBy,
            ]);

            return $this->generate->execute($payout);
        });
    }

    /**
     * Usulan periode berikutnya: mulai sehari setelah pencairan makloon terakhir, panjang sesuai Pengaturan (bawaan 7 hari).
     *
     * @return array{start: string, end: string, days: int}
     */
    public function nextPeriod(int $days): array
    {
        $lastEnd = MakloonPayout::query()->max('cutoff_date');

        if ($lastEnd !== null) {
            $start = Carbon::parse($lastEnd)->addDay();
            $end = $start->copy()->addDays($days - 1);
        } else {
            $end = today();
            $start = $end->copy()->subDays($days - 1);
        }

        return ['start' => $start->toDateString(), 'end' => $end->toDateString(), 'days' => $days];
    }

    /**
     * @param  array{adjustment_amount?: ?int, notes?: ?string, payment_method?: ?string}  $data
     */
    public function adjust(MakloonPayment $slip, array $data): void
    {
        DB::transaction(function () use ($slip, $data) {
            $slip = $this->unpaidSlip($slip);
            $adjustment = (int) ($data['adjustment_amount'] ?? 0);

            if ($slip->gross_amount + $adjustment < 0) {
                throw ValidationException::withMessages(['adjustment_amount' => 'Potongan tidak boleh lebih besar dari total setoran.']);
            }

            $slip->forceFill([
                'adjustment_amount' => $adjustment,
                'net_amount' => $slip->gross_amount + $adjustment,
                'notes' => $data['notes'] ?? null,
                'payment_method' => $data['payment_method'] ?? $slip->payment_method,
            ])->save();

            $this->generate->refreshTotals($slip->payout);
        });
    }

    public function markPaid(MakloonPayment $slip): void
    {
        DB::transaction(function () use ($slip) {
            $slip = $this->unpaidSlip($slip);
            $slip->forceFill(['status' => MakloonPayment::PAID, 'paid_at' => now(), 'payment_date' => today()])->save();

            $this->closeIfAllPaid($slip->payout);
        });
    }

    public function markAllPaid(MakloonPayout $payout): void
    {
        DB::transaction(function () use ($payout) {
            $payout->slips()->where('status', '!=', MakloonPayment::PAID)->get()
                ->each(fn (MakloonPayment $slip) => $slip->forceFill(['status' => MakloonPayment::PAID, 'paid_at' => now(), 'payment_date' => today()])->save());

            $this->closeIfAllPaid($payout);
        });
    }

    public function deleteDraft(MakloonPayout $payout): void
    {
        DB::transaction(function () use ($payout) {
            $payout = MakloonPayout::query()->lockForUpdate()->findOrFail($payout->id);

            if (! $payout->isDraft() || $payout->slips()->where('status', MakloonPayment::PAID)->exists()) {
                throw ValidationException::withMessages(['payout' => 'Pencairan yang sudah ada slip dibayar tidak bisa dihapus.']);
            }

            $payout->slips()->get()->each(function (MakloonPayment $slip) {
                $slip->lines()->delete();
                $slip->delete();
            });
            $payout->delete();
        });
    }

    private function unpaidSlip(MakloonPayment $slip): MakloonPayment
    {
        $slip = MakloonPayment::query()->with('payout')->lockForUpdate()->findOrFail($slip->id);

        if ($slip->isPaid() || $slip->payout === null) {
            throw ValidationException::withMessages(['slip' => 'Slip ini sudah dibayar.']);
        }

        return $slip;
    }

    private function closeIfAllPaid(MakloonPayout $payout): void
    {
        $payout = MakloonPayout::query()->lockForUpdate()->findOrFail($payout->id);

        if (! $payout->slips()->where('status', '!=', MakloonPayment::PAID)->exists()) {
            $payout->forceFill(['status' => PayoutStatus::Paid, 'paid_at' => now()])->save();
        }
    }

    private function uniqueCode(Carbon $cutoff): string
    {
        $base = 'MK-'.$cutoff->format('Ymd');
        $code = $base;
        $suffix = 2;

        while (MakloonPayout::query()->where('code', $code)->exists()) {
            $code = "{$base}-{$suffix}";
            $suffix++;
        }

        return $code;
    }
}

<?php

namespace App\Actions\Sewing;

use App\Enums\PayoutStatus;
use App\Models\Payout;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Starts a pay run for a date range (dari – sampai). Only one draft may exist so the same work is never on two drafts. */
class CreatePayoutAction
{
    /**
     * Catatan HR dari perhitungan terakhir (absensi tidak bisa ditarik).
     *
     * @return list<string>
     */
    public function warnings(): array
    {
        return $this->generate->warnings;
    }

    public function __construct(private readonly GeneratePayoutAction $generate) {}

    /**
     * @param  string|null  $periodStart  tanggal mulai periode; kosong = semua yang belum dibayar sampai tanggal batas
     */
    public function execute(string $cutoffDate, ?string $notes = null, ?int $createdBy = null, ?string $periodStart = null): Payout
    {
        $cutoff = Carbon::parse($cutoffDate)->startOfDay();
        $start = $periodStart ? Carbon::parse($periodStart)->startOfDay() : null;

        if ($start && $start->gt($cutoff)) {
            throw ValidationException::withMessages(['period_start' => 'Tanggal mulai harus sebelum atau sama dengan tanggal sampai.']);
        }

        $this->generate->pullHrAttendances($cutoff, $start);

        return DB::transaction(function () use ($cutoff, $start, $notes, $createdBy) {
            if (Payout::query()->where('status', PayoutStatus::Draft->value)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['cutoff_date' => 'Masih ada draft pencairan. Selesaikan atau hapus dulu.']);
            }

            $payout = Payout::create([
                'code' => $this->uniqueCode($cutoff),
                'period_start' => $start?->toDateString(),
                'cutoff_date' => $cutoff->toDateString(),
                'status' => PayoutStatus::Draft,
                'notes' => $notes,
                'created_by' => $createdBy,
            ]);

            return $this->generate->execute($payout, pullHr: false);
        });
    }

    /**
     * Usulan periode berikutnya: mulai sehari setelah pencairan terakhir, panjang sesuai Pengaturan (bawaan 14 hari).
     *
     * @return array{start: string, end: string, days: int}
     */
    public function nextPeriod(int $days): array
    {
        $lastEnd = Payout::query()->max('cutoff_date');

        if ($lastEnd !== null) {
            $start = Carbon::parse($lastEnd)->addDay();
            $end = $start->copy()->addDays($days - 1);
        } else {
            $end = today();
            $start = $end->copy()->subDays($days - 1);
        }

        return ['start' => $start->toDateString(), 'end' => $end->toDateString(), 'days' => $days];
    }

    private function uniqueCode(Carbon $cutoff): string
    {
        $base = 'GJ-'.$cutoff->format('Ymd');
        $code = $base;
        $suffix = 2;

        while (Payout::query()->where('code', $code)->exists()) {
            $code = "{$base}-{$suffix}";
            $suffix++;
        }

        return $code;
    }
}

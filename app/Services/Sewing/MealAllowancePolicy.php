<?php

namespace App\Services\Sewing;

use App\Enums\PayoutStatus;
use App\Enums\TailorType;
use App\Models\SewingSetting;
use App\Models\Tailor;
use App\Models\TailorAttendance;
use App\Models\TargetDay;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Aturan uang makan penjahit internal, bisa diubah admin dari halaman Absensi:
 * - nominal per hari hadir mengikuti masa kerja (tanggal masuk penjahit),
 * - di hari target, kekurangan jam kerja dipotong proporsional (uang makan ÷ jam target × jam yang kurang).
 */
class MealAllowancePolicy
{
    public const SETTING_KEY = 'meal_allowance';

    /**
     * Patokan awal sebelum admin menyimpan aturan sendiri. Potongan hari target belum ditentukan, jadi 0.
     *
     * @var array{tiers: list<array{min_years: float, amount: int, target_deduction: int}>, target_start: string, target_end: string}
     */
    public const DEFAULT_SETTINGS = [
        'tiers' => [
            ['min_years' => 0, 'amount' => 25_000, 'target_deduction' => 0],
            ['min_years' => 1, 'amount' => 30_000, 'target_deduction' => 0],
            ['min_years' => 2, 'amount' => 35_000, 'target_deduction' => 0],
        ],
        'target_start' => '06:00',
        'target_end' => '21:30',
    ];

    /** @var array{tiers: list<array{min_years: float, amount: int, target_deduction: int}>, target_start: string, target_end: string}|null */
    private ?array $settings = null;

    /**
     * @return array{tiers: list<array{min_years: float, amount: int, target_deduction: int}>, target_start: string, target_end: string}
     */
    public function settings(): array
    {
        if ($this->settings !== null) {
            return $this->settings;
        }

        $stored = SewingSetting::valueOf(self::SETTING_KEY) ?? [];
        $tiers = collect($stored['tiers'] ?? self::DEFAULT_SETTINGS['tiers'])
            ->map(fn (array $tier): array => [
                'min_years' => (float) ($tier['min_years'] ?? 0),
                'amount' => (int) ($tier['amount'] ?? 0),
                'target_deduction' => (int) ($tier['target_deduction'] ?? 0),
            ])
            ->sortBy('min_years')
            ->values()
            ->all();

        return $this->settings = [
            'tiers' => $tiers !== [] ? $tiers : self::DEFAULT_SETTINGS['tiers'],
            'target_start' => (string) ($stored['target_start'] ?? self::DEFAULT_SETTINGS['target_start']),
            'target_end' => (string) ($stored['target_end'] ?? self::DEFAULT_SETTINGS['target_end']),
        ];
    }

    /**
     * @param  array{tiers: list<array{min_years: float, amount: int, target_deduction: int}>, target_start: string, target_end: string}  $settings
     */
    public function save(array $settings, ?int $userId = null): void
    {
        SewingSetting::store(self::SETTING_KEY, $settings, $userId);
        $this->settings = null;
    }

    /**
     * Tingkat uang makan untuk masa kerja penjahit pada tanggal tertentu. Tanggal masuk kosong = tingkat paling rendah.
     *
     * @return array{min_years: float, amount: int, target_deduction: int, tenure_known: bool}
     */
    public function tierFor(Tailor $tailor, CarbonInterface|string $date): array
    {
        $tiers = $this->settings()['tiers'];
        $joinedAt = $tailor->joined_at;

        if ($joinedAt === null) {
            return [...$tiers[0], 'tenure_known' => false];
        }

        $tenureYears = $joinedAt->diffInMonths(Carbon::parse($date)) / 12;
        $tier = collect($tiers)->filter(fn (array $tier): bool => $tenureYears >= $tier['min_years'])->last() ?? $tiers[0];

        return [...$tier, 'tenure_known' => true];
    }

    /**
     * Uang makan satu hari. Hanya status "present" yang dapat uang makan.
     * Di hari target, kekurangan jam dipotong proporsional:
     * uang makan ÷ jam target = nilai per jam, × jam yang kurang = potongan.
     * Contoh: 30.000, target 12 jam, hadir 10 jam → 30.000 − (30.000 ÷ 12 × 2) = 25.000.
     * Jam masuk/pulang yang belum diisi tidak dianggap kurang. Tidak ada pembulatan selain ke rupiah utuh.
     */
    public function amountFor(Tailor $tailor, CarbonInterface|string $date, string $status, ?string $clockIn, ?string $clockOut, ?TargetDay $targetDay): int
    {
        if ($status !== 'present') {
            return 0;
        }

        $amount = (int) $this->tierFor($tailor, $date)['amount'];

        return $targetDay ? max(0, $amount - $this->targetDeduction($amount, $targetDay, $clockIn, $clockOut)) : $amount;
    }

    /** Potongan uang makan karena jam kerja kurang dari jam target. */
    public function targetDeduction(int $amount, TargetDay $targetDay, ?string $clockIn, ?string $clockOut): int
    {
        $targetMinutes = $this->minutesBetween($targetDay->startClock(), $targetDay->endClock());
        $short = $this->shortMinutes($targetDay, $clockIn, $clockOut);

        if ($targetMinutes <= 0 || $short <= 0) {
            return 0;
        }

        return (int) round($amount * min($short, $targetMinutes) / $targetMinutes);
    }

    /** Menit kerja yang kurang dari jam target (jam pulang − jam masuk dibanding jam selesai − jam mulai). */
    public function shortMinutes(TargetDay $targetDay, ?string $clockIn, ?string $clockOut): int
    {
        if (blank($clockIn) || blank($clockOut)) {
            return 0;
        }

        $target = $this->minutesBetween($targetDay->startClock(), $targetDay->endClock());
        $worked = $this->minutesBetween(substr($clockIn, 0, 5), substr($clockOut, 0, 5));

        return max(0, $target - $worked);
    }

    /**
     * Rincian hitungan uang makan satu absensi, untuk slip gaji dan pemeriksaan HR.
     *
     * @return array{date: string, date_label: string, clock_in: ?string, clock_out: ?string, worked_label: ?string, working_hours: ?int, tenure_label: ?string, base_amount: int, target: ?array{start: string, end: string, hours_label: string}, short_minutes: int, short_label: ?string, deduction: int, amount: int, is_manual: bool, calculation: string}
     */
    public function breakdown(TailorAttendance $attendance, ?TargetDay $targetDay = null): array
    {
        $tailor = $attendance->tailor;
        $base = (int) $this->tierFor($tailor, $attendance->date)['amount'];
        $clockIn = $attendance->clock_in ? substr($attendance->clock_in, 0, 5) : null;
        $clockOut = $attendance->clock_out ? substr($attendance->clock_out, 0, 5) : null;
        $short = $targetDay ? $this->shortMinutes($targetDay, $clockIn, $clockOut) : 0;
        $deduction = $targetDay ? $this->targetDeduction($base, $targetDay, $clockIn, $clockOut) : 0;
        $expected = $attendance->status === 'present' ? max(0, $base - $deduction) : 0;
        $amount = (int) $attendance->meal_allowance;
        $isManual = $amount !== $expected;
        $targetMinutes = $targetDay ? $this->minutesBetween($targetDay->startClock(), $targetDay->endClock()) : 0;

        $calculation = match (true) {
            $isManual => 'Diubah manual: '.$this->rupiah($amount).' (menurut aturan '.$this->rupiah($expected).')',
            $short > 0 => $this->rupiah($base).' − ('.$this->rupiah($base).' ÷ '.$this->hoursLabel($targetMinutes).' × '.$this->hoursLabel($short).') = '.$this->rupiah($amount),
            $targetDay !== null => $this->rupiah($base).' (hadir penuh hari target)',
            default => $this->rupiah($base).' (uang makan masa kerja)',
        };

        return [
            'date' => $attendance->date->toDateString(),
            'date_label' => $attendance->date->translatedFormat('D, d M Y'),
            'clock_in' => $clockIn,
            'clock_out' => $clockOut,
            'worked_label' => $clockIn && $clockOut ? $this->hoursLabel($this->minutesBetween($clockIn, $clockOut)) : null,
            'working_hours' => $attendance->working_hours,
            'tenure_label' => $tailor->joined_at ? $tailor->tenureLabel() : null,
            'base_amount' => $base,
            'target' => $targetDay ? ['start' => $targetDay->startClock(), 'end' => $targetDay->endClock(), 'hours_label' => $this->hoursLabel($targetMinutes)] : null,
            'short_minutes' => $short,
            'short_label' => $short > 0 ? $this->hoursLabel($short) : null,
            'deduction' => $isManual ? max(0, $base - $amount) : $deduction,
            'amount' => $amount,
            'is_manual' => $isManual,
            'calculation' => $calculation,
        ];
    }

    private function hoursLabel(int $minutes): string
    {
        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;

        return $rest === 0 ? "{$hours} jam" : "{$hours} jam {$rest} menit";
    }

    private function rupiah(int $amount): string
    {
        return number_format($amount, 0, ',', '.');
    }

    public function missesTarget(TargetDay $targetDay, ?string $clockIn, ?string $clockOut): bool
    {
        return $this->shortMinutes($targetDay, $clockIn, $clockOut) > 0;
    }

    private function minutesBetween(string $from, string $to): int
    {
        [$fh, $fm] = array_map('intval', explode(':', $from) + [0, 0]);
        [$th, $tm] = array_map('intval', explode(':', $to) + [0, 0]);
        $minutes = ($th * 60 + $tm) - ($fh * 60 + $fm);

        return $minutes < 0 ? $minutes + 24 * 60 : $minutes;
    }

    /**
     * Hari target untuk sekumpulan tanggal, dikunci "Y-m-d".
     *
     * @param  iterable<CarbonInterface>  $dates
     * @return Collection<string, TargetDay>
     */
    public function targetDaysFor(iterable $dates): Collection
    {
        $dates = collect($dates)->map(fn (CarbonInterface $date): string => $date->toDateString())->unique();

        if ($dates->isEmpty()) {
            return collect();
        }

        return TargetDay::query()
            ->whereDate('date', '>=', $dates->min())
            ->whereDate('date', '<=', $dates->max())
            ->get()
            ->toBase()
            ->keyBy(fn (TargetDay $day): string => $day->date->toDateString())
            ->only($dates->all());
    }

    public function targetDayOn(CarbonInterface|string $date): ?TargetDay
    {
        return TargetDay::query()->whereDate('date', Carbon::parse($date)->toDateString())->first();
    }

    /**
     * Hitung ulang uang makan absensi yang belum dibayar (setelah aturan atau hari target berubah).
     * Absensi yang ada di draft gaji ikut berubah; draft-nya perlu "Hitung ulang".
     *
     * @return array{updated: int, on_draft_slip: int}
     */
    public function recalculateUnpaid(?string $onlyDate = null): array
    {
        $result = ['updated' => 0, 'on_draft_slip' => 0];

        $attendances = TailorAttendance::query()
            ->with(['tailor', 'slipLine.slip'])
            ->when($onlyDate, fn ($query) => $query->whereDate('date', $onlyDate))
            ->whereDoesntHave('slipLine.slip', fn ($query) => $query->where('status', PayoutStatus::Paid->value))
            ->whereHas('tailor', fn ($query) => $query->where('type', TailorType::Internal->value))
            ->get();

        $targetDays = $this->targetDaysFor($attendances->map(fn (TailorAttendance $attendance) => $attendance->date));

        foreach ($attendances as $attendance) {
            $amount = $this->amountFor(
                $attendance->tailor,
                $attendance->date,
                $attendance->status,
                $attendance->clock_in,
                $attendance->clock_out,
                $targetDays->get($attendance->date->toDateString()),
            );

            if ($amount === (int) $attendance->meal_allowance) {
                continue;
            }

            $attendance->update(['meal_allowance' => $amount]);
            $result['updated']++;

            if ($attendance->slipLine) {
                $result['on_draft_slip']++;
            }
        }

        return $result;
    }
}

<?php

namespace App\Services\Sewing;

use App\Models\SewingSetting;

/**
 * Pengaturan OPSEW yang sering berubah dan diatur admin dari menu Pengaturan (bukan hardcode):
 * - jam kerja & standar nilai harian (absensi + patokan tarif sample),
 * - aturan patokan tarif sample,
 * - template pesan WA slip gaji.
 * Uang makan punya kelas sendiri (MealAllowancePolicy) tapi ikut diatur dari halaman yang sama.
 */
class OpsewSettings
{
    public const WORK_HOURS_KEY = 'work_hours';

    public const BENCHMARK_KEY = 'price_benchmark';

    public const SLIP_MESSAGE_KEY = 'slip_message';

    public const PAYOUT_PERIOD_KEY = 'payout_period';

    /** Lama satu periode gajian (hari), bawaan 2 minggu. */
    public const DEFAULT_PAYOUT_PERIOD_DAYS = 14;

    /** Lama satu periode pencairan makloon (hari), bawaan mingguan. */
    public const DEFAULT_MAKLOON_PERIOD_DAYS = 7;

    /** Metode hitung saran tarif dari rata-rata tiap sample (warna/pcs). */
    public const BENCHMARK_METHODS = [
        'three_points' => 'Rata-rata tercepat, sedang, dan terlambat',
        'average' => 'Rata-rata semua sample',
        'median' => 'Nilai tengah (median)',
    ];

    public const ROUNDING_OPTIONS = [0, 100, 500, 1000];

    public const SLIP_PLACEHOLDERS = [
        '{nama}' => 'Nama penjahit',
        '{kode}' => 'Kode pencairan',
        '{tanggal}' => 'Tanggal potong (s.d.)',
        '{periode}' => 'Periode gaji (dari – sampai)',
        '{qty}' => 'Total pcs dijahit',
        '{total}' => 'Total diterima (Rp)',
        '{link}' => 'Link slip gaji',
    ];

    /** Patokan awal: sama dengan aturan lama di config/sewing.php sebelum bisa diatur admin. */
    public const DEFAULT_WORK_HOURS = [
        'options' => [
            ['hours' => 9, 'daily_rate' => 241_400],
            ['hours' => 10, 'daily_rate' => 265_000],
            ['hours' => 11, 'daily_rate' => 295_000],
            ['hours' => 12, 'daily_rate' => 321_800],
        ],
        'default_hours' => 9,
    ];

    public const DEFAULT_BENCHMARK = [
        'min_samples' => 3,
        'method' => 'three_points',
        // Tanpa pembulatan: saran tarif = rata-rata apa adanya (rupiah utuh).
        'rounding' => 0,
        'adjustment_percent' => 0,
        'fallback_hourly_rate' => 26_000,
    ];

    public const DEFAULT_SLIP_MESSAGE = "Halo {nama}, berikut slip gaji jahit:\nPencairan: {kode} (s.d. {tanggal})\nTotal jahit: {qty} pcs\nTotal diterima: Rp {total}\nLink slip: {link}";

    /** @var array<string, array<string, mixed>|null> */
    private array $cache = [];

    /**
     * @return array{options: list<array{hours: int, daily_rate: int}>, default_hours: int}
     */
    public function workHours(): array
    {
        $stored = $this->stored(self::WORK_HOURS_KEY);
        $options = collect($stored['options'] ?? self::DEFAULT_WORK_HOURS['options'])
            ->map(fn (array $option): array => ['hours' => (int) ($option['hours'] ?? 0), 'daily_rate' => (int) ($option['daily_rate'] ?? 0)])
            ->filter(fn (array $option): bool => $option['hours'] > 0)
            ->unique('hours')
            ->sortBy('hours')
            ->values()
            ->all();

        if ($options === []) {
            $options = self::DEFAULT_WORK_HOURS['options'];
        }

        $hours = array_column($options, 'hours');
        $default = (int) ($stored['default_hours'] ?? self::DEFAULT_WORK_HOURS['default_hours']);

        return [
            'options' => $options,
            'default_hours' => in_array($default, $hours, true) ? $default : $hours[0],
        ];
    }

    /** @return list<int> */
    public function workHourValues(): array
    {
        return array_column($this->workHours()['options'], 'hours');
    }

    public function defaultWorkingHours(): int
    {
        return $this->workHours()['default_hours'];
    }

    /** Standar nilai harian untuk jam kerja itu; jam yang tidak terdaftar memakai jam terdekat. */
    public function dailyRateFor(int $hours): int
    {
        $options = $this->workHours()['options'];
        $match = collect($options)->firstWhere('hours', $hours);

        if ($match !== null) {
            return $match['daily_rate'];
        }

        return collect($options)->firstWhere('hours', $this->nearestWorkingHours($hours))['daily_rate'];
    }

    /** Jam kerja terdaftar yang paling dekat dengan durasi sebenarnya (pas di tengah = ambil yang lebih kecil, mis. 9,5 jam -> 9). */
    public function nearestWorkingHours(float $actualHours): int
    {
        $best = null;

        foreach ($this->workHourValues() as $hours) {
            if ($best === null || abs($hours - $actualHours) < abs($best - $actualHours)) {
                $best = $hours;
            }
        }

        return $best ?? self::DEFAULT_WORK_HOURS['default_hours'];
    }

    /**
     * @param  array{options: list<array{hours: int, daily_rate: int}>, default_hours: int}  $value
     */
    public function saveWorkHours(array $value, ?int $userId = null): void
    {
        $this->store(self::WORK_HOURS_KEY, $value, $userId);
    }

    /**
     * @return array{min_samples: int, method: string, rounding: int, adjustment_percent: float, fallback_hourly_rate: int}
     */
    public function benchmark(): array
    {
        $stored = $this->stored(self::BENCHMARK_KEY);
        $method = (string) ($stored['method'] ?? self::DEFAULT_BENCHMARK['method']);
        $rounding = (int) ($stored['rounding'] ?? self::DEFAULT_BENCHMARK['rounding']);

        return [
            'min_samples' => max(1, (int) ($stored['min_samples'] ?? self::DEFAULT_BENCHMARK['min_samples'])),
            'method' => array_key_exists($method, self::BENCHMARK_METHODS) ? $method : self::DEFAULT_BENCHMARK['method'],
            'rounding' => in_array($rounding, self::ROUNDING_OPTIONS, true) ? $rounding : self::DEFAULT_BENCHMARK['rounding'],
            'adjustment_percent' => (float) ($stored['adjustment_percent'] ?? self::DEFAULT_BENCHMARK['adjustment_percent']),
            'fallback_hourly_rate' => max(1, (int) ($stored['fallback_hourly_rate'] ?? self::DEFAULT_BENCHMARK['fallback_hourly_rate'])),
        ];
    }

    /**
     * @param  array{min_samples: int, method: string, rounding: int, adjustment_percent: float, fallback_hourly_rate: int}  $value
     */
    public function saveBenchmark(array $value, ?int $userId = null): void
    {
        $this->store(self::BENCHMARK_KEY, $value, $userId);
    }

    public function payoutPeriodDays(): int
    {
        $days = (int) ($this->stored(self::PAYOUT_PERIOD_KEY)['days'] ?? self::DEFAULT_PAYOUT_PERIOD_DAYS);

        return $days > 0 ? $days : self::DEFAULT_PAYOUT_PERIOD_DAYS;
    }

    public function savePayoutPeriodDays(int $days, ?int $userId = null): void
    {
        $this->store(self::PAYOUT_PERIOD_KEY, [...$this->stored(self::PAYOUT_PERIOD_KEY), 'days' => $days], $userId);
    }

    public function makloonPeriodDays(): int
    {
        $days = (int) ($this->stored(self::PAYOUT_PERIOD_KEY)['makloon_days'] ?? self::DEFAULT_MAKLOON_PERIOD_DAYS);

        return $days > 0 ? $days : self::DEFAULT_MAKLOON_PERIOD_DAYS;
    }

    public function saveMakloonPeriodDays(int $days, ?int $userId = null): void
    {
        $this->store(self::PAYOUT_PERIOD_KEY, [...$this->stored(self::PAYOUT_PERIOD_KEY), 'makloon_days' => $days], $userId);
    }

    public function slipMessageTemplate(): string
    {
        $text = trim((string) ($this->stored(self::SLIP_MESSAGE_KEY)['text'] ?? ''));

        return $text !== '' ? $text : self::DEFAULT_SLIP_MESSAGE;
    }

    public function saveSlipMessageTemplate(string $text, ?int $userId = null): void
    {
        $this->store(self::SLIP_MESSAGE_KEY, ['text' => trim($text)], $userId);
    }

    /**
     * @param  array<string, string|int>  $values  placeholder tanpa kurung kurawal => isi
     */
    public function renderSlipMessage(array $values): string
    {
        $replacements = [];

        foreach ($values as $key => $value) {
            $replacements['{'.$key.'}'] = (string) $value;
        }

        return strtr($this->slipMessageTemplate(), $replacements);
    }

    /** @return array<string, mixed> */
    private function stored(string $key): array
    {
        if (! array_key_exists($key, $this->cache)) {
            $this->cache[$key] = SewingSetting::valueOf($key);
        }

        return $this->cache[$key] ?? [];
    }

    /** @param  array<string, mixed>  $value */
    private function store(string $key, array $value, ?int $userId): void
    {
        SewingSetting::store($key, $value, $userId);
        unset($this->cache[$key]);
    }
}

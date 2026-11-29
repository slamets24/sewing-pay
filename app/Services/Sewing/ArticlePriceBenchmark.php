<?php

namespace App\Services\Sewing;

use App\Models\Article;
use App\Models\ArticlePriceSuggestion;
use App\Models\ArticleSewingSample;

/**
 * Turns sample sewing times into an accountable rate suggestion.
 *
 * Samples are grouped by their label (usually a color) and averaged first. The suggestion then follows the rule set
 * in Pengaturan › Patokan tarif sample (OpsewSettings): how many samples are needed, how they are combined
 * (fastest/middle/slowest, average of all, or median), an optional adjustment in percent, and the rounding.
 */
class ArticlePriceBenchmark
{
    private readonly OpsewSettings $settings;

    public function __construct(?OpsewSettings $settings = null)
    {
        $this->settings = $settings ?? new OpsewSettings;
    }

    /**
     * @param  list<array{id: int, color: string, tailor_name: string, duration_seconds: int, started_at: string, finished_at: string, tailor_id: int}>  $samples
     * @param  array{min_samples: int, method: string, rounding: int, adjustment_percent: float, fallback_hourly_rate: int}|int|null  $rules
     *                                                                                                                                        null = aturan dari Pengaturan; angka = aturan bawaan dengan tarif per jam itu.
     * @return array<string, mixed>
     */
    public function build(array $samples, array|int|null $rules = null): array
    {
        $rules = match (true) {
            is_int($rules) => ['fallback_hourly_rate' => $rules] + OpsewSettings::DEFAULT_BENCHMARK,
            $rules === null => $this->settings->benchmark(),
            default => $rules + OpsewSettings::DEFAULT_BENCHMARK,
        };
        $hourlyRate = $rules['fallback_hourly_rate'];
        // Sample yang jadwal kerja penjahitnya belum selesai belum punya harga pasti, jadi belum dihitung.
        $colors = $this->colors(array_values(array_filter($samples, fn (array $sample) => empty($sample['awaiting']))), $hourlyRate);
        $ready = count($colors) >= $rules['min_samples'];
        $picked = $ready ? $this->pick($colors, $rules['method']) : ['points' => [], 'others' => $colors];
        $prices = array_column($picked['points'], 'price');
        $raw = $prices === [] ? null : (int) round(array_sum($prices) / count($prices));
        $adjusted = $raw === null ? null : (int) round($raw * (1 + $rules['adjustment_percent'] / 100));

        return [
            'hourly_rate' => $hourlyRate,
            'ready' => $ready,
            'color_count' => count($colors),
            'needed' => $rules['min_samples'],
            'method' => $rules['method'],
            'method_label' => OpsewSettings::BENCHMARK_METHODS[$rules['method']] ?? $rules['method'],
            'rounding' => $rules['rounding'],
            'adjustment_percent' => $rules['adjustment_percent'],
            'raw_average' => $raw,
            'adjusted_average' => $adjusted,
            'suggested_rate' => $adjusted === null ? null : $this->round($adjusted, $rules['rounding']),
            'points' => $picked['points'],
            'others' => $picked['others'],
            'samples' => array_map(fn (array $sample) => [
                'id' => $sample['id'],
                'color' => $sample['color'],
                'tailor_id' => $sample['tailor_id'],
                'tailor_name' => $sample['tailor_name'],
                'working_hours' => $sample['working_hours'] ?? null,
                'meal_allowance' => $sample['meal_allowance'] ?? null,
                'started_at' => $sample['started_at'],
                'finished_at' => $sample['finished_at'],
                'pieces' => $sample['pieces'] ?? null,
                'awaiting' => ! empty($sample['awaiting']),
                'minutes_label' => $this->sampleLabel($sample),
                'price' => $this->samplePrice($sample, $hourlyRate),
            ], $samples),
        ];
    }

    /**
     * Hitung ulang saran tarif semua artikel yang punya sample (mis. setelah aturan patokan diubah).
     * Dengan $refreshDailyRates, standar harian tiap sample ikut diganti ke nilai Pengaturan saat ini.
     */
    public function resyncAll(bool $refreshDailyRates = false): int
    {
        $count = 0;

        Article::query()->whereHas('sewingSamples')->get()->each(function (Article $article) use ($refreshDailyRates, &$count): void {
            if ($refreshDailyRates) {
                $article->sewingSamples()->get()->each(function (ArticleSewingSample $sample): void {
                    $hours = $sample->working_hours ?: $this->settings->defaultWorkingHours();
                    $sample->update(['working_hours' => $hours, 'meal_allowance' => $this->settings->dailyRateFor($hours)]);
                });
            }

            $this->sync($article);
            $count++;
        });

        return $count;
    }

    private function round(int $value, int $step): int
    {
        return $step > 0 ? (int) (round($value / $step) * $step) : $value;
    }

    public function sync(Article $article): void
    {
        $samples = $article->sewingSamples()->with('tailor')->orderBy('started_at')->orderBy('id')->get();

        if ($samples->isEmpty()) {
            ArticlePriceSuggestion::query()->where('article_id', $article->id)->delete();

            return;
        }

        $payload = $this->build($samples->map(fn (ArticleSewingSample $sample) => [
            'id' => $sample->id,
            'color' => $sample->color,
            'tailor_id' => $sample->tailor_id,
            'tailor_name' => $sample->tailor->name,
            'working_hours' => $sample->working_hours,
            'meal_allowance' => $sample->meal_allowance,
            'duration_seconds' => $sample->duration_seconds,
            'pieces' => $sample->pieces,
            'awaiting' => $sample->awaiting_attendance,
            'started_at' => $sample->started_at?->format('Y-m-d H:i') ?? '',
            'finished_at' => $sample->finished_at?->format('Y-m-d H:i') ?? '',
        ])->all());

        $payload['calculated_at'] = now()->format('Y-m-d H:i');

        ArticlePriceSuggestion::query()->updateOrCreate(
            ['article_id' => $article->id],
            [
                'hourly_rate' => $payload['hourly_rate'],
                'suggested_rate' => $payload['suggested_rate'],
                'payload' => $payload,
                'calculated_at' => now(),
            ],
        );
    }

    /**
     * @param  list<array{id: int, color: string, tailor_name: string, duration_seconds: int}>  $samples
     * @return list<array{color: string, seconds: float, price: int, tailor_label: string, minutes_label: string}>
     */
    private function colors(array $samples, int $hourlyRate): array
    {
        $groups = [];

        foreach ($samples as $sample) {
            $key = mb_strtolower(preg_replace('/\s+/u', ' ', trim($sample['color'])) ?? '');
            $groups[$key] ??= ['color' => trim($sample['color']), 'pieces' => []];
            $groups[$key]['pieces'][] = $sample;
        }

        $colors = [];

        foreach ($groups as $group) {
            $seconds = array_sum(array_column($group['pieces'], 'duration_seconds')) / count($group['pieces']);
            $piecePrices = array_map(fn (array $piece) => $this->samplePrice($piece, $hourlyRate), $group['pieces']);
            $avgPrice = (int) round(array_sum($piecePrices) / count($piecePrices));

            $colors[] = [
                'color' => $group['color'],
                'seconds' => $seconds,
                'price' => $avgPrice,
                'minutes_label' => count($group['pieces']) === 1 ? $this->sampleLabel($group['pieces'][0]) : $this->minutesLabel($seconds),
                'tailor_label' => $this->tailorLabel($group['pieces']),
            ];
        }

        usort($colors, fn (array $a, array $b) => $a['seconds'] <=> $b['seconds'] ?: strcasecmp($a['color'], $b['color']));

        return $colors;
    }

    /**
     * Pilih sample yang masuk rata-rata sesuai metode. Sample diurutkan dari tercepat.
     *
     * @param  list<array{color: string, seconds: float, price: int, tailor_label: string, minutes_label: string}>  $colors
     * @return array{points: list<array<string, mixed>>, others: list<array<string, mixed>>}
     */
    private function pick(array $colors, string $method = 'three_points'): array
    {
        $count = count($colors);
        $last = $count - 1;

        $roles = match (true) {
            $method === 'average' => array_fill(0, $count, 'sampel'),
            $method === 'median' => $count % 2 === 1
                ? [intdiv($count, 2) => 'tengah']
                : [intdiv($count, 2) - 1 => 'tengah', intdiv($count, 2) => 'tengah'],
            // 3 titik butuh minimal 3 sample; kurang dari itu semua sample dirata-rata.
            $count < 3 => array_fill(0, $count, 'sampel'),
            default => [0 => 'tercepat', $this->middleIndex($colors) => 'sedang', $last => 'terlambat'],
        };

        $points = [];
        $others = [];

        foreach ($colors as $index => $color) {
            $row = [
                'color' => $color['color'],
                'minutes_label' => $color['minutes_label'],
                'price' => $color['price'],
                'tailor_label' => $color['tailor_label'],
            ];

            if (isset($roles[$index])) {
                $points[] = $row + ['role' => $roles[$index]];
            } else {
                $others[] = $row;
            }
        }

        return ['points' => $points, 'others' => $others];
    }

    /**
     * @param  list<array{seconds: float}>  $colors
     */
    private function middleIndex(array $colors): int
    {
        $count = count($colors);
        $last = $count - 1;
        $lower = intdiv($count, 2) - 1;
        $upper = intdiv($count, 2);
        $target = $count % 2 === 1 ? $colors[$upper]['seconds'] : ($colors[$lower]['seconds'] + $colors[$upper]['seconds']) / 2;
        $center = $last / 2;
        $best = 1;

        for ($index = 1; $index < $last; $index++) {
            $distance = abs($colors[$index]['seconds'] - $target);
            $bestDistance = abs($colors[$best]['seconds'] - $target);
            $closer = $distance + 0.001 < $bestDistance;
            $tied = abs($distance - $bestDistance) < 0.001 && abs($index - $center) < abs($best - $center);

            if ($closer || $tied) {
                $best = $index;
            }
        }

        return $best;
    }

    /**
     * @param  list<array{tailor_name: string, duration_seconds: int, working_hours?: int|null}>  $pieces
     */
    private function tailorLabel(array $pieces): string
    {
        if (count($pieces) === 1) {
            $p = $pieces[0];
            $hours = ! empty($p['working_hours']) ? ' ('.$p['working_hours'].'j)' : '';

            return $p['tailor_name'].$hours;
        }

        return implode(', ', array_map(
            fn (array $piece) => $piece['tailor_name'].' ('.$this->sampleLabel($piece).(empty($piece['pieces']) && ! empty($piece['working_hours']) ? ', '.$piece['working_hours'].'j' : '').')',
            $pieces,
        ));
    }

    public function samplePrice(array $sample, ?int $fallbackHourlyRate = null): int
    {
        $seconds = $sample['duration_seconds'] ?? 0;
        $workingHours = $sample['working_hours'] ?? null;
        $mealAllowance = $sample['meal_allowance'] ?? null;
        $pieces = $sample['pieces'] ?? null;

        // Sample per hari: standar harian ÷ jumlah pcs selesai hari itu.
        if ($pieces && $mealAllowance) {
            return (int) round($mealAllowance / $pieces);
        }

        if ($workingHours && $mealAllowance && $workingHours > 0) {
            return (int) round($seconds / ($workingHours * 3600) * $mealAllowance);
        }

        return (int) round($seconds / 3600 * ($fallbackHourlyRate ?? $this->settings->benchmark()['fallback_hourly_rate']));
    }

    /** "20 pcs / 9 jam" untuk sample per hari, "40 menit" untuk sample lama per pcs. */
    private function sampleLabel(array $sample): string
    {
        if (! empty($sample['pieces'])) {
            return $sample['pieces'].' pcs / '.($sample['working_hours'] ?? '?').' jam';
        }

        return $this->minutesLabel($sample['duration_seconds']);
    }

    private function price(int|float $seconds, int $hourlyRate): int
    {
        return (int) round($seconds / 3600 * $hourlyRate);
    }

    private function minutesLabel(int|float $seconds): string
    {
        $rounded = round($seconds / 60, 1);

        if (abs($rounded - round($rounded)) < 0.001) {
            return ((int) round($rounded)).' menit';
        }

        return number_format($rounded, 1, ',', '.').' menit';
    }
}

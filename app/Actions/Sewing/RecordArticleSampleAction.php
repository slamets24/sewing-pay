<?php

namespace App\Actions\Sewing;

use App\Models\Article;
use App\Models\ArticleSewingSample;
use App\Models\Tailor;
use App\Models\TailorAttendance;
use App\Models\User;
use App\Services\Sewing\ArticlePriceBenchmark;
use App\Services\Sewing\OpsewSettings;
use App\Services\Sewing\SampleAttendanceRates;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/** Stores one timed sample piece and refreshes the article's price benchmark. Does not change the official sewing rate. */
class RecordArticleSampleAction
{
    public function __construct(
        private ArticlePriceBenchmark $benchmark,
        private OpsewSettings $settings,
    ) {}

    /**
     * @param  array{tailor_id: int, color?: string|null, sample_date?: string|null, started_at?: string|null, finished_at?: string|null, duration_minutes?: float|int|null, working_hours?: int|null}  $data
     */
    public function execute(Article $article, array $data, ?User $actor = null): ArticleSewingSample
    {
        $tailor = Tailor::query()->whereKey($data['tailor_id'])->where('is_active', true)->first();

        if ($tailor === null) {
            throw ValidationException::withMessages(['tailor_id' => 'Pilih penjahit yang masih aktif.']);
        }

        if (! empty($data['duration_minutes'])) {
            $seconds = (int) round(((float) $data['duration_minutes']) * 60);
            $finished = ! empty($data['finished_at']) ? Carbon::parse($data['finished_at']) : now();
            $started = ! empty($data['started_at']) ? Carbon::parse($data['started_at']) : (clone $finished)->subSeconds($seconds);
        } else {
            $started = Carbon::parse($data['started_at']);
            $finished = Carbon::parse($data['finished_at']);
            $seconds = $finished->getTimestamp() - $started->getTimestamp();
        }

        $errorKey = ! empty($data['duration_minutes']) ? 'duration_minutes' : 'finished_at';

        if ($seconds < 60) {
            throw ValidationException::withMessages([$errorKey => 'Waktu pengerjaan minimal 1 menit setelah mulai.']);
        }

        if ($seconds > 24 * 3600) {
            throw ValidationException::withMessages([$errorKey => 'Satu pcs dicatat paling lama 24 jam.']);
        }

        // Jam kerja dipilih manual = harga langsung pasti (cara lama).
        // Tidak dipilih = ikut jam kerja aktual di absensi tanggal sample, harga dihitung setelah jam pulang tercatat.
        $manualHours = ! empty($data['working_hours']) ? (int) $data['working_hours'] : null;
        $fromAttendance = $manualHours === null && ! empty($data['duration_minutes']);
        $workedOn = Carbon::parse($data['sample_date'] ?? $started)->startOfDay();

        if ($fromAttendance && ! $workedOn->isToday()) {
            $finished = $workedOn->copy()->setTimeFrom(now());
            $started = (clone $finished)->subSeconds($seconds);
        }

        $workingHours = $manualHours
            ?? ($fromAttendance ? null : $tailor->attendances()->whereDate('date', today())->value('working_hours'))
            ?? $this->settings->defaultWorkingHours();

        $sample = $article->sewingSamples()->create([
            'tailor_id' => $tailor->id,
            'worked_on' => $workedOn->toDateString(),
            'working_hours' => $workingHours,
            'meal_allowance' => TailorAttendance::standardBenchmarkRate($workingHours),
            'hours_from_attendance' => $fromAttendance,
            'awaiting_attendance' => $fromAttendance,
            'color' => $this->label($article, $data['color'] ?? null),
            'started_at' => $started,
            'finished_at' => $finished,
            'duration_seconds' => $seconds,
            'created_by' => $actor?->id,
        ]);

        if ($fromAttendance) {
            app(SampleAttendanceRates::class)->apply($sample);
        }

        $this->benchmark->sync($article);

        return $sample;
    }

    /** Warna kalau diisi; kosong = "Sample N" supaya tiap pcs tetap terpisah di hitungan patokan. */
    private function label(Article $article, ?string $color): string
    {
        $color = trim((string) preg_replace('/\s+/u', ' ', (string) $color));

        if ($color !== '') {
            return $color;
        }

        $used = $article->sewingSamples()->pluck('color')->map(fn ($value) => mb_strtolower((string) $value))->all();
        $number = count($used) + 1;

        while (in_array(mb_strtolower("Sample {$number}"), $used, true)) {
            $number++;
        }

        return "Sample {$number}";
    }
}

<?php

namespace App\Services\Sewing;

use App\Models\Article;
use App\Models\ArticleSewingSample;
use App\Models\TailorAttendance;
use Illuminate\Support\Carbon;

/**
 * Harga sample memakai jam kerja aktual penjahit di hari sample (9/10/11/12 jam dari absensi).
 * Selama jadwal kerja orang itu belum selesai (jam pulang belum tercatat), sample "menunggu absensi"
 * dan belum masuk hitungan patokan.
 */
class SampleAttendanceRates
{
    public function __construct(
        private readonly OpsewSettings $settings,
        private readonly ArticlePriceBenchmark $benchmark,
    ) {}

    /** Isi jam kerja & standar harian sample dari absensinya. True kalau ada yang berubah. */
    public function apply(ArticleSewingSample $sample): bool
    {
        if (! $sample->hours_from_attendance || $sample->worked_on === null) {
            return false;
        }

        $attendance = TailorAttendance::query()
            ->where('tailor_id', $sample->tailor_id)
            ->whereDate('date', $sample->worked_on)
            ->first();

        if ($this->isFinished($attendance, $sample->worked_on)) {
            $hours = (int) $attendance->working_hours;
            $sample->fill([
                'working_hours' => $hours,
                'meal_allowance' => $this->settings->dailyRateFor($hours),
                'awaiting_attendance' => false,
            ]);
        } else {
            $sample->awaiting_attendance = true;
        }

        if (! $sample->isDirty()) {
            return false;
        }

        $sample->save();

        return true;
    }

    /** Absensi disimpan/diubah/dihapus: perbarui sample penjahit itu di tanggal itu. */
    public function refreshForAttendance(TailorAttendance $attendance): void
    {
        $samples = ArticleSewingSample::query()
            ->where('tailor_id', $attendance->tailor_id)
            ->whereDate('worked_on', $attendance->date)
            ->where('hours_from_attendance', true)
            ->get();

        $this->applyAndSync($samples);
    }

    /** Sample yang masih menunggu: dicek lagi (mis. harinya sudah lewat). */
    public function refreshAwaiting(): void
    {
        $this->applyAndSync(ArticleSewingSample::query()->where('awaiting_attendance', true)->get());
    }

    /** Jadwal selesai kalau penjahit hadir dan jam pulangnya tercatat, atau harinya sudah lewat. */
    private function isFinished(?TailorAttendance $attendance, Carbon $date): bool
    {
        return $attendance !== null
            && $attendance->status === 'present'
            && (filled($attendance->clock_out) || $date->copy()->startOfDay()->lt(today()));
    }

    /** @param  iterable<ArticleSewingSample>  $samples */
    private function applyAndSync(iterable $samples): void
    {
        $articleIds = [];

        foreach ($samples as $sample) {
            if ($this->apply($sample)) {
                $articleIds[$sample->article_id] = true;
            }
        }

        Article::query()->whereKey(array_keys($articleIds))->get()->each(fn (Article $article) => $this->benchmark->sync($article));
    }
}

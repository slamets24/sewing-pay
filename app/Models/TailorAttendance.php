<?php

namespace App\Models;

use App\Services\Sewing\OpsewSettings;
use App\Services\Sewing\SampleAttendanceRates;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class TailorAttendance extends Model
{
    use HasFactory;

    protected $fillable = [
        'tailor_id',
        'date',
        'clock_in',
        'clock_out',
        'working_hours',
        'meal_allowance',
        'status',
        'is_self_clocked',
        'note',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'working_hours' => 'integer',
            'meal_allowance' => 'integer',
            'is_self_clocked' => 'boolean',
        ];
    }

    /** Jam kerja aktual menentukan harga sample hari itu, jadi sample penjahit ini ikut diperbarui. */
    protected static function booted(): void
    {
        static::saved(fn (TailorAttendance $attendance) => app(SampleAttendanceRates::class)->refreshForAttendance($attendance));
        static::deleted(fn (TailorAttendance $attendance) => app(SampleAttendanceRates::class)->refreshForAttendance($attendance));
    }

    public function tailor(): BelongsTo
    {
        return $this->belongsTo(Tailor::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function slipLine(): HasOne
    {
        return $this->hasOne(PayoutSlipLine::class);
    }

    /**
     * Standar nilai harian KHUSUS perhitungan tarif sample artikel, per jam kerja.
     * Diatur admin di Pengaturan › Jam kerja & standar harian.
     */
    public static function standardBenchmarkRate(int $hours): int
    {
        return app(OpsewSettings::class)->dailyRateFor($hours);
    }

    public static function benchmarkRatePerMinute(int $hours): float
    {
        return self::standardBenchmarkRate($hours) / ($hours * 60);
    }

    /** Jam kerja dari jam masuk-pulang, dibulatkan ke pilihan jam kerja terdekat yang diatur admin. */
    public static function determineWorkingHours(?string $clockIn, ?string $clockOut): int
    {
        $settings = app(OpsewSettings::class);

        if (empty($clockIn) || empty($clockOut)) {
            return $settings->defaultWorkingHours();
        }

        try {
            $in = Carbon::parse($clockIn);
            $out = Carbon::parse($clockOut);

            if ($out->lessThan($in)) {
                $out->addDay();
            }

            return $settings->nearestWorkingHours($in->diffInMinutes($out) / 60);
        } catch (\Throwable) {
            return $settings->defaultWorkingHours();
        }
    }
}

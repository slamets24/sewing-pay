<?php

namespace App\Models;

use App\Enums\PayoutStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Pencairan makloon untuk satu periode (dari – sampai): satu slip per penjahit makloon berisi setoran periode itu.
 * Tidak dikirim ke hr-azzahra; makloon bukan karyawan.
 */
class MakloonPayout extends Model
{
    protected $fillable = [
        'code',
        'period_start',
        'cutoff_date',
        'status',
        'total_tailors',
        'total_qty',
        'total_amount',
        'generated_at',
        'paid_at',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'cutoff_date' => 'date',
            'status' => PayoutStatus::class,
            'total_tailors' => 'integer',
            'total_qty' => 'integer',
            'total_amount' => 'integer',
            'generated_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    /** "1 – 7 Des 2026", atau "s.d. 7 Des 2026" kalau tanpa tanggal mulai. */
    public function periodLabel(): string
    {
        $end = $this->cutoff_date;
        $start = $this->period_start;

        if ($start === null) {
            return 's.d. '.$end->translatedFormat('d M Y');
        }

        $startFormat = match (true) {
            $start->isSameMonth($end) => 'd',
            $start->isSameYear($end) => 'd M',
            default => 'd M Y',
        };

        return $start->translatedFormat($startFormat).' – '.$end->translatedFormat('d M Y');
    }

    public function slips(): HasMany
    {
        return $this->hasMany(MakloonPayment::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isDraft(): bool
    {
        return $this->status === PayoutStatus::Draft;
    }
}

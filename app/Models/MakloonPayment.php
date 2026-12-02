<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class MakloonPayment extends Model
{
    use HasFactory;

    public const DRAFT = 'draft';

    public const PAID = 'paid';

    protected $fillable = [
        'makloon_payout_id',
        'code',
        'tailor_id',
        'payment_date',
        'paid_at',
        'status',
        'total_qty',
        'picked_qty',
        'holding_qty',
        'gross_amount',
        'adjustment_amount',
        'net_amount',
        'payment_method',
        'notes',
        'summary',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'payment_date' => 'date',
            'paid_at' => 'datetime',
            'total_qty' => 'integer',
            'picked_qty' => 'integer',
            'holding_qty' => 'integer',
            'summary' => 'array',
            'gross_amount' => 'integer',
            'adjustment_amount' => 'integer',
            'net_amount' => 'integer',
        ];
    }

    /** Nomor slip berikutnya, mis. MKL-2612-0007 (urut per bulan). */
    public static function nextCode(Carbon $date): string
    {
        $prefix = 'MKL-'.$date->format('ym').'-';
        $latest = self::query()->where('code', 'like', $prefix.'%')->orderByDesc('code')->value('code');
        $next = $latest && preg_match('/-(\d+)$/', $latest, $matches) ? ((int) $matches[1]) + 1 : 1;

        return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    public function tailor(): BelongsTo
    {
        return $this->belongsTo(Tailor::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(MakloonPaymentLine::class);
    }

    public function payout(): BelongsTo
    {
        return $this->belongsTo(MakloonPayout::class, 'makloon_payout_id');
    }

    public function isPaid(): bool
    {
        return $this->status === self::PAID;
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

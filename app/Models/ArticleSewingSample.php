<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One timed sample piece, usually one color of a new article, used only to suggest a sewing rate. */
class ArticleSewingSample extends Model
{
    protected $fillable = [
        'article_id',
        'tailor_id',
        'worked_on',
        'working_hours',
        'meal_allowance',
        'hours_from_attendance',
        'awaiting_attendance',
        'color',
        'started_at',
        'finished_at',
        'duration_seconds',
        'pieces',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'duration_seconds' => 'integer',
            'working_hours' => 'integer',
            'meal_allowance' => 'integer',
            'pieces' => 'integer',
            'worked_on' => 'date',
            'hours_from_attendance' => 'boolean',
            'awaiting_attendance' => 'boolean',
        ];
    }

    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class);
    }

    public function tailor(): BelongsTo
    {
        return $this->belongsTo(Tailor::class);
    }
}

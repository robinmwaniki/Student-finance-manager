<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RecurringTransaction extends Model
{
    protected $fillable = [
        'user_id', 'category', 'amount', 'type', 'frequency', 'next_due',
        'status', 'label', 'day_of_month', 'active', 'base_currency',
    ];

    protected static function booted(): void
    {
        static::creating(function (RecurringTransaction $schedule): void {
            $schedule->base_currency ??= 'KES';

            if ($schedule->base_currency !== 'KES') {
                throw new DomainException('Non-KES recurring schedules are disabled until recurring processing and all reporting consumers support currency conversion.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'next_due' => 'date',
            'day_of_month' => 'integer',
            'active' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function logs(): HasMany
    {
        return $this->hasMany(RecurringLog::class, 'recurring_id');
    }
}

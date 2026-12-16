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
        'reporting_amount', 'reporting_exchange_rate', 'reporting_exchange_rate_date',
        'reporting_exchange_rate_updated_at', 'reporting_exchange_rate_retrieved_at',
        'reporting_exchange_rate_source',
    ];

    protected static function booted(): void
    {
        static::saving(function (RecurringTransaction $schedule): void {
            $schedule->base_currency = strtoupper((string) ($schedule->base_currency ?: 'KES'));

            $amount = (string) ($schedule->amount ?? '');

            if (preg_match('/^(?=.*[1-9])\\d+(?:\\.\\d{1,2})?$/D', $amount) !== 1) {
                throw new DomainException('A recurring wallet amount must be positive and have at most two decimal places.');
            }

            if ($schedule->base_currency === 'KES') {
                $schedule->reporting_amount = $schedule->amount;

                if (preg_match('/^(?=.*[1-9])\\d+(?:\\.\\d{1,2})?$/D', (string) $schedule->reporting_amount) !== 1) {
                    throw new DomainException('A recurring reporting amount must be positive.');
                }
                $schedule->reporting_exchange_rate = '1.0000000000';
                $schedule->reporting_exchange_rate_date = null;
                $schedule->reporting_exchange_rate_updated_at = null;
                $schedule->reporting_exchange_rate_retrieved_at = null;
                $schedule->reporting_exchange_rate_source = 'Same currency';

                return;
            }

            $rate = (string) ($schedule->reporting_exchange_rate ?? '');
            $complete = preg_match('/^(?=.*[1-9])\\d+(?:\\.\\d{1,2})?$/D', (string) ($schedule->reporting_amount ?? '')) === 1
                && preg_match('/^(?=.*[1-9])\\d+(?:\\.\\d+)?$/D', $rate) === 1
                && $schedule->reporting_exchange_rate_date !== null
                && $schedule->reporting_exchange_rate_updated_at !== null
                && $schedule->reporting_exchange_rate_retrieved_at !== null
                && is_string($schedule->reporting_exchange_rate_source)
                && trim($schedule->reporting_exchange_rate_source) !== '';

            if ($complete === false) {
                throw new DomainException('A non-KES recurring schedule requires a complete, positive and timestamped reporting-currency snapshot.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'reporting_amount' => 'decimal:2',
            'reporting_exchange_rate' => 'decimal:10',
            'reporting_exchange_rate_date' => 'date',
            'reporting_exchange_rate_updated_at' => 'datetime',
            'reporting_exchange_rate_retrieved_at' => 'datetime',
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

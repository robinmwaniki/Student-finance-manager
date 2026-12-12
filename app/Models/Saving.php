<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Saving extends Model
{
    protected $table = 'savings';

    protected $fillable = ['user_id', 'goal_id', 'goal', 'amount', 'transaction_date', 'savings_month', 'submission_token', 'original_amount', 'original_currency', 'exchange_rate', 'converted_amount', 'exchange_rate_date', 'exchange_rate_updated_at', 'exchange_rate_retrieved_at', 'exchange_rate_source', 'base_currency', 'reporting_amount', 'reporting_exchange_rate', 'reporting_exchange_rate_date', 'reporting_exchange_rate_updated_at', 'reporting_exchange_rate_retrieved_at', 'reporting_exchange_rate_source'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'transaction_date' => 'date',
            'lock_version' => 'integer',
            'original_amount' => 'decimal:2',
            'exchange_rate' => 'decimal:10',
            'converted_amount' => 'decimal:2',
            'exchange_rate_date' => 'date',
            'exchange_rate_updated_at' => 'datetime',
            'exchange_rate_retrieved_at' => 'datetime',
            'reporting_amount' => 'decimal:2',
            'reporting_exchange_rate' => 'decimal:10',
            'reporting_exchange_rate_date' => 'date',
            'reporting_exchange_rate_updated_at' => 'datetime',
            'reporting_exchange_rate_retrieved_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Saving $saving): void {
            $saving->base_currency ??= 'KES';

            if ($saving->base_currency !== 'KES') {
                throw new DomainException('Non-KES reporting is disabled until every financial consumer is currency-safe.');
            }

            $saving->reporting_amount ??= $saving->amount;
            $saving->reporting_exchange_rate ??= '1.0000000000';
            $saving->reporting_exchange_rate_source ??= 'Same currency';
        });

        static::updating(function (Saving $saving): void {
            if ($saving->isDirty('base_currency')) {
                throw new DomainException('A transaction reporting currency snapshot is immutable.');
            }

            if ($saving->isDirty('amount') === false) {
                return;
            }

            if (strtoupper((string) ($saving->original_currency ?: 'KES')) !== 'KES') {
                throw new DomainException('Foreign-currency transaction snapshots cannot be edited in place.');
            }

            $saving->reporting_amount = $saving->amount;
            $saving->reporting_exchange_rate = '1.0000000000';
            $saving->reporting_exchange_rate_date = null;
            $saving->reporting_exchange_rate_updated_at = null;
            $saving->reporting_exchange_rate_retrieved_at = null;
            $saving->reporting_exchange_rate_source = 'Same currency';
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function savingsGoal(): BelongsTo
    {
        return $this->belongsTo(SavingsGoal::class, 'goal_id');
    }
}

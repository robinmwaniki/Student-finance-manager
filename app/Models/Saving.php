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
            $saving->original_currency = strtoupper((string) ($saving->original_currency ?? 'KES'));
            if ($saving->original_currency === 'KES') {
                $saving->original_amount ??= $saving->amount;
                $saving->exchange_rate ??= '1.0000000000';
                $saving->converted_amount ??= $saving->amount;
                $saving->exchange_rate_date = null;
                $saving->exchange_rate_updated_at = null;
                $saving->exchange_rate_retrieved_at = null;
                $saving->exchange_rate_source = 'Same currency';
            } else {
                $originalRate = (string) ($saving->exchange_rate ?? '');
                $originalComplete = $saving->original_amount !== null
                    && preg_match('/^(?=.*[1-9])\\d+(?:\\.\\d+)?$/D', $originalRate) === 1
                    && $saving->converted_amount !== null
                    && $saving->exchange_rate_date !== null
                    && $saving->exchange_rate_updated_at !== null
                    && $saving->exchange_rate_retrieved_at !== null
                    && is_string($saving->exchange_rate_source)
                    && trim($saving->exchange_rate_source) !== '';

                if (! $originalComplete) {
                    throw new DomainException('A foreign-currency transaction requires a complete original-to-KES conversion snapshot.');
                }
            }

            $saving->base_currency ??= 'KES';

            if ($saving->base_currency === 'KES') {
                $saving->reporting_amount ??= $saving->amount;
                $saving->reporting_exchange_rate ??= '1.0000000000';
                $saving->reporting_exchange_rate_source ??= 'Same currency';
            } else {
                $rate = (string) ($saving->reporting_exchange_rate ?? '');
                $complete = $saving->reporting_amount !== null
                    && preg_match('/^(?=.*[1-9])\\d+(?:\\.\\d+)?$/D', $rate) === 1
                    && $saving->reporting_exchange_rate_date !== null
                    && $saving->reporting_exchange_rate_updated_at !== null
                    && $saving->reporting_exchange_rate_retrieved_at !== null
                    && is_string($saving->reporting_exchange_rate_source)
                    && trim($saving->reporting_exchange_rate_source) !== '';

                if (! $complete) {
                    throw new DomainException('A non-KES reporting transaction requires a complete, positive and timestamped exchange-rate snapshot.');
                }
            }
        });

        static::updating(function (Saving $saving): void {
            $snapshotFields = [
                'base_currency', 'reporting_amount', 'reporting_exchange_rate',
                'reporting_exchange_rate_date', 'reporting_exchange_rate_updated_at',
                'reporting_exchange_rate_retrieved_at', 'reporting_exchange_rate_source',
                'original_amount', 'original_currency', 'exchange_rate', 'converted_amount',
                'exchange_rate_date', 'exchange_rate_updated_at', 'exchange_rate_retrieved_at',
                'exchange_rate_source',
            ];

            foreach ($snapshotFields as $field) {
                if ($saving->isDirty($field)) {
                    throw new DomainException('A posted transaction currency snapshot is immutable.');
                }
            }

            if ($saving->isDirty('amount') === false) {
                return;
            }

            if (strtoupper((string) ($saving->original_currency ?: 'KES')) !== 'KES'
                || strtoupper((string) ($saving->base_currency ?: 'KES')) !== 'KES') {
                throw new DomainException('Foreign-currency transaction snapshots cannot be edited in place.');
            }

            $saving->original_amount = $saving->amount;
            $saving->original_currency = 'KES';
            $saving->exchange_rate = '1.0000000000';
            $saving->converted_amount = $saving->amount;
            $saving->exchange_rate_date = null;
            $saving->exchange_rate_updated_at = null;
            $saving->exchange_rate_retrieved_at = null;
            $saving->exchange_rate_source = 'Same currency';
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

<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Income extends Model
{
    protected $table = 'income';

    protected $fillable = [
        'user_id', 'wallet_id', 'category_id', 'category', 'amount', 'source',
        'transaction_date', 'tag', 'submission_token', 'original_amount',
        'original_currency', 'exchange_rate', 'converted_amount',
        'exchange_rate_date', 'exchange_rate_updated_at', 'exchange_rate_retrieved_at',
        'exchange_rate_source', 'base_currency', 'reporting_amount', 'reporting_exchange_rate', 'reporting_exchange_rate_date', 'reporting_exchange_rate_updated_at', 'reporting_exchange_rate_retrieved_at', 'reporting_exchange_rate_source',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'transaction_date' => 'date',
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
        static::creating(function (Income $income): void {
            if ($income->wallet_id === null) {
                $income->wallet_id = Wallet::query()->firstOrCreate(
                    ['user_id' => $income->user_id, 'name' => 'Main wallet'],
                    ['type' => 'cash', 'currency' => 'KES', 'opening_balance' => 0, 'is_default' => true],
                )->id;
            }

            $income->original_amount ??= $income->amount;
            $income->original_currency ??= 'KES';
            $income->exchange_rate ??= '1.0000000000';
            $income->converted_amount ??= $income->amount;
            $income->exchange_rate_source ??= 'Same currency';
            $income->original_currency = strtoupper((string) ($income->original_currency ?? 'KES'));
            if ($income->original_currency === 'KES') {
                $income->original_amount ??= $income->amount;
                $income->exchange_rate ??= '1.0000000000';
                $income->converted_amount ??= $income->amount;
                $income->exchange_rate_date = null;
                $income->exchange_rate_updated_at = null;
                $income->exchange_rate_retrieved_at = null;
                $income->exchange_rate_source = 'Same currency';
            } else {
                $originalRate = (string) ($income->exchange_rate ?? '');
                $originalComplete = $income->original_amount !== null
                    && preg_match('/^(?=.*[1-9])\\d+(?:\\.\\d+)?$/D', $originalRate) === 1
                    && $income->converted_amount !== null
                    && $income->exchange_rate_date !== null
                    && $income->exchange_rate_updated_at !== null
                    && $income->exchange_rate_retrieved_at !== null
                    && is_string($income->exchange_rate_source)
                    && trim($income->exchange_rate_source) !== '';

                if (! $originalComplete) {
                    throw new DomainException('A foreign-currency transaction requires a complete original-to-KES conversion snapshot.');
                }
            }

            $income->base_currency ??= 'KES';

            if ($income->base_currency === 'KES') {
                $income->reporting_amount ??= $income->amount;
                $income->reporting_exchange_rate ??= '1.0000000000';
                $income->reporting_exchange_rate_source ??= 'Same currency';
            } else {
                $rate = (string) ($income->reporting_exchange_rate ?? '');
                $complete = $income->reporting_amount !== null
                    && preg_match('/^(?=.*[1-9])\\d+(?:\\.\\d+)?$/D', $rate) === 1
                    && $income->reporting_exchange_rate_date !== null
                    && $income->reporting_exchange_rate_updated_at !== null
                    && $income->reporting_exchange_rate_retrieved_at !== null
                    && is_string($income->reporting_exchange_rate_source)
                    && trim($income->reporting_exchange_rate_source) !== '';

                if (! $complete) {
                    throw new DomainException('A non-KES reporting transaction requires a complete, positive and timestamped exchange-rate snapshot.');
                }
            }
        });

        static::updating(function (Income $income): void {
            $snapshotFields = [
                'base_currency', 'reporting_amount', 'reporting_exchange_rate',
                'reporting_exchange_rate_date', 'reporting_exchange_rate_updated_at',
                'reporting_exchange_rate_retrieved_at', 'reporting_exchange_rate_source',
                'original_amount', 'original_currency', 'exchange_rate', 'converted_amount',
                'exchange_rate_date', 'exchange_rate_updated_at', 'exchange_rate_retrieved_at',
                'exchange_rate_source',
            ];

            foreach ($snapshotFields as $field) {
                if ($income->isDirty($field)) {
                    throw new DomainException('A posted transaction currency snapshot is immutable.');
                }
            }

            if ($income->isDirty('amount') === false) {
                return;
            }

            if (strtoupper((string) ($income->original_currency ?: 'KES')) !== 'KES'
                || strtoupper((string) ($income->base_currency ?: 'KES')) !== 'KES') {
                throw new DomainException('Foreign-currency transaction snapshots cannot be edited in place.');
            }

            $income->original_amount = $income->amount;
            $income->original_currency = 'KES';
            $income->exchange_rate = '1.0000000000';
            $income->converted_amount = $income->amount;
            $income->exchange_rate_date = null;
            $income->exchange_rate_updated_at = null;
            $income->exchange_rate_retrieved_at = null;
            $income->exchange_rate_source = 'Same currency';
            $income->reporting_amount = $income->amount;
            $income->reporting_exchange_rate = '1.0000000000';
            $income->reporting_exchange_rate_date = null;
            $income->reporting_exchange_rate_updated_at = null;
            $income->reporting_exchange_rate_retrieved_at = null;
            $income->reporting_exchange_rate_source = 'Same currency';
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }

    public function transactionCategory(): BelongsTo
    {
        return $this->belongsTo(TransactionCategory::class, 'category_id');
    }
}

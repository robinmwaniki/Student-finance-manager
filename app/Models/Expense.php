<?php

namespace App\Models;

use App\Services\ReportingCurrencySnapshotService;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Expense extends Model
{
    protected $fillable = [
        'user_id', 'wallet_id', 'category_id', 'category', 'description', 'amount',
        'transaction_date', 'tag', 'submission_token', 'original_amount',
        'original_currency', 'exchange_rate', 'converted_amount',
        'exchange_rate_date', 'exchange_rate_updated_at', 'exchange_rate_retrieved_at', 'exchange_rate_source', 'base_currency', 'reporting_amount', 'reporting_exchange_rate', 'reporting_exchange_rate_date', 'reporting_exchange_rate_updated_at', 'reporting_exchange_rate_retrieved_at', 'reporting_exchange_rate_source',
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
        static::creating(function (Expense $expense): void {
            $expense->base_currency ??= strtoupper((string) (User::query()->whereKey($expense->user_id)->value('base_currency') ?: 'KES'));
            $expense->base_currency = strtoupper((string) $expense->base_currency);

            if ($expense->base_currency === 'KES') {
                $expense->reporting_amount ??= $expense->amount;
                $expense->reporting_exchange_rate ??= '1.0000000000';
                $expense->reporting_exchange_rate_date = null;
                $expense->reporting_exchange_rate_updated_at = null;
                $expense->reporting_exchange_rate_retrieved_at = null;
                $expense->reporting_exchange_rate_source = 'Same currency';
            }

            app(ReportingCurrencySnapshotService::class)->assertValidSnapshot(
                (string) $expense->amount,
                'KES',
                [
                    'base_currency' => $expense->base_currency,
                    'reporting_amount' => (string) $expense->reporting_amount,
                    'reporting_exchange_rate' => (string) $expense->reporting_exchange_rate,
                    'reporting_exchange_rate_date' => $expense->reporting_exchange_rate_date,
                    'reporting_exchange_rate_updated_at' => $expense->reporting_exchange_rate_updated_at,
                    'reporting_exchange_rate_retrieved_at' => $expense->reporting_exchange_rate_retrieved_at,
                    'reporting_exchange_rate_source' => $expense->reporting_exchange_rate_source,
                ],
            );
        });

        static::updating(function (Expense $expense): void {
            if ($expense->isDirty('base_currency')) {
                throw new DomainException('A transaction reporting currency snapshot is immutable.');
            }

            $reportingFields = [
                'reporting_amount',
                'reporting_exchange_rate',
                'reporting_exchange_rate_date',
                'reporting_exchange_rate_updated_at',
                'reporting_exchange_rate_retrieved_at',
                'reporting_exchange_rate_source',
            ];
            $reportingSnapshotChanged = collect($reportingFields)->contains(
                fn (string $field): bool => $expense->isDirty($field),
            );

            if (! $expense->isDirty('amount')) {
                if ($reportingSnapshotChanged) {
                    throw new DomainException('A transaction reporting-currency snapshot cannot be edited directly.');
                }

                return;
            }

            if (strtoupper((string) ($expense->original_currency ?: 'KES')) !== 'KES') {
                throw new DomainException('Foreign-currency transaction snapshots cannot be edited in place.');
            }

            $expense->original_amount = $expense->amount;
            $expense->original_currency = 'KES';
            $expense->exchange_rate = '1.0000000000';
            $expense->converted_amount = $expense->amount;
            $expense->exchange_rate_date = null;
            $expense->exchange_rate_updated_at = null;
            $expense->exchange_rate_retrieved_at = null;
            $expense->exchange_rate_source = 'Same currency';

            if (strtoupper((string) $expense->base_currency) === 'KES') {
                $expense->reporting_amount = $expense->amount;
                $expense->reporting_exchange_rate = '1.0000000000';
                $expense->reporting_exchange_rate_date = null;
                $expense->reporting_exchange_rate_updated_at = null;
                $expense->reporting_exchange_rate_retrieved_at = null;
                $expense->reporting_exchange_rate_source = 'Same currency';

                return;
            }

            app(ReportingCurrencySnapshotService::class)->assertValidSnapshot(
                (string) $expense->amount,
                'KES',
                [
                    'base_currency' => $expense->base_currency,
                    'reporting_amount' => (string) $expense->reporting_amount,
                    'reporting_exchange_rate' => (string) $expense->reporting_exchange_rate,
                    'reporting_exchange_rate_date' => $expense->reporting_exchange_rate_date,
                    'reporting_exchange_rate_updated_at' => $expense->reporting_exchange_rate_updated_at,
                    'reporting_exchange_rate_retrieved_at' => $expense->reporting_exchange_rate_retrieved_at,
                    'reporting_exchange_rate_source' => $expense->reporting_exchange_rate_source,
                ],
            );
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

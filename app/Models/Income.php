<?php

namespace App\Models;

use App\Services\ReportingCurrencySnapshotService;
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
            $income->base_currency ??= strtoupper((string) (User::query()->whereKey($income->user_id)->value('base_currency') ?: 'KES'));
            $income->base_currency = strtoupper((string) $income->base_currency);

            if ($income->base_currency === 'KES') {
                $income->reporting_amount ??= $income->amount;
                $income->reporting_exchange_rate ??= '1.0000000000';
                $income->reporting_exchange_rate_date = null;
                $income->reporting_exchange_rate_updated_at = null;
                $income->reporting_exchange_rate_retrieved_at = null;
                $income->reporting_exchange_rate_source = 'Same currency';
            }

            app(ReportingCurrencySnapshotService::class)->assertValidSnapshot(
                (string) $income->amount,
                'KES',
                [
                    'base_currency' => $income->base_currency,
                    'reporting_amount' => (string) $income->reporting_amount,
                    'reporting_exchange_rate' => (string) $income->reporting_exchange_rate,
                    'reporting_exchange_rate_date' => $income->reporting_exchange_rate_date,
                    'reporting_exchange_rate_updated_at' => $income->reporting_exchange_rate_updated_at,
                    'reporting_exchange_rate_retrieved_at' => $income->reporting_exchange_rate_retrieved_at,
                    'reporting_exchange_rate_source' => $income->reporting_exchange_rate_source,
                ],
            );
        });

        static::updating(function (Income $income): void {
            if ($income->isDirty('base_currency')) {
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
                fn (string $field): bool => $income->isDirty($field),
            );

            if (! $income->isDirty('amount')) {
                if ($reportingSnapshotChanged) {
                    throw new DomainException('A transaction reporting-currency snapshot cannot be edited directly.');
                }

                return;
            }

            if (strtoupper((string) ($income->original_currency ?: 'KES')) !== 'KES') {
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

            if (strtoupper((string) $income->base_currency) === 'KES') {
                $income->reporting_amount = $income->amount;
                $income->reporting_exchange_rate = '1.0000000000';
                $income->reporting_exchange_rate_date = null;
                $income->reporting_exchange_rate_updated_at = null;
                $income->reporting_exchange_rate_retrieved_at = null;
                $income->reporting_exchange_rate_source = 'Same currency';

                return;
            }

            app(ReportingCurrencySnapshotService::class)->assertValidSnapshot(
                (string) $income->amount,
                'KES',
                [
                    'base_currency' => $income->base_currency,
                    'reporting_amount' => (string) $income->reporting_amount,
                    'reporting_exchange_rate' => (string) $income->reporting_exchange_rate,
                    'reporting_exchange_rate_date' => $income->reporting_exchange_rate_date,
                    'reporting_exchange_rate_updated_at' => $income->reporting_exchange_rate_updated_at,
                    'reporting_exchange_rate_retrieved_at' => $income->reporting_exchange_rate_retrieved_at,
                    'reporting_exchange_rate_source' => $income->reporting_exchange_rate_source,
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

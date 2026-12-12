<?php

namespace App\Models;

use App\Services\ReportingCurrencySnapshotService;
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
            $saving->base_currency ??= strtoupper((string) (User::query()->whereKey($saving->user_id)->value('base_currency') ?: 'KES'));
            $saving->base_currency = strtoupper((string) $saving->base_currency);

            if ($saving->base_currency === 'KES') {
                $saving->reporting_amount ??= $saving->amount;
                $saving->reporting_exchange_rate ??= '1.0000000000';
                $saving->reporting_exchange_rate_date = null;
                $saving->reporting_exchange_rate_updated_at = null;
                $saving->reporting_exchange_rate_retrieved_at = null;
                $saving->reporting_exchange_rate_source = 'Same currency';
            }

            app(ReportingCurrencySnapshotService::class)->assertValidSnapshot(
                (string) $saving->amount,
                'KES',
                [
                    'base_currency' => $saving->base_currency,
                    'reporting_amount' => (string) $saving->reporting_amount,
                    'reporting_exchange_rate' => (string) $saving->reporting_exchange_rate,
                    'reporting_exchange_rate_date' => $saving->reporting_exchange_rate_date,
                    'reporting_exchange_rate_updated_at' => $saving->reporting_exchange_rate_updated_at,
                    'reporting_exchange_rate_retrieved_at' => $saving->reporting_exchange_rate_retrieved_at,
                    'reporting_exchange_rate_source' => $saving->reporting_exchange_rate_source,
                ],
            );
        });

        static::updating(function (Saving $saving): void {
            if ($saving->isDirty('base_currency')) {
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
                fn (string $field): bool => $saving->isDirty($field),
            );

            if (! $saving->isDirty('amount')) {
                if ($reportingSnapshotChanged) {
                    throw new DomainException('A transaction reporting-currency snapshot cannot be edited directly.');
                }

                return;
            }

            if (strtoupper((string) ($saving->original_currency ?: 'KES')) !== 'KES') {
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

            if (strtoupper((string) $saving->base_currency) === 'KES') {
                $saving->reporting_amount = $saving->amount;
                $saving->reporting_exchange_rate = '1.0000000000';
                $saving->reporting_exchange_rate_date = null;
                $saving->reporting_exchange_rate_updated_at = null;
                $saving->reporting_exchange_rate_retrieved_at = null;
                $saving->reporting_exchange_rate_source = 'Same currency';

                return;
            }

            app(ReportingCurrencySnapshotService::class)->assertValidSnapshot(
                (string) $saving->amount,
                'KES',
                [
                    'base_currency' => $saving->base_currency,
                    'reporting_amount' => (string) $saving->reporting_amount,
                    'reporting_exchange_rate' => (string) $saving->reporting_exchange_rate,
                    'reporting_exchange_rate_date' => $saving->reporting_exchange_rate_date,
                    'reporting_exchange_rate_updated_at' => $saving->reporting_exchange_rate_updated_at,
                    'reporting_exchange_rate_retrieved_at' => $saving->reporting_exchange_rate_retrieved_at,
                    'reporting_exchange_rate_source' => $saving->reporting_exchange_rate_source,
                ],
            );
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

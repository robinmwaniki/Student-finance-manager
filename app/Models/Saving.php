<?php

namespace App\Models;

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

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function savingsGoal(): BelongsTo
    {
        return $this->belongsTo(SavingsGoal::class, 'goal_id');
    }
}

<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Budget extends Model
{
    protected $fillable = ['user_id', 'category', 'amount', 'limit_amount', 'budget_month', 'date', 'submission_token', 'alert_thresholds', 'base_currency'];

    protected static function booted(): void
    {
        static::creating(function (Budget $budget): void {
            $budget->base_currency = strtoupper((string) ($budget->base_currency ?: 'KES'));

            if (preg_match('/^[A-Z]{3}$/D', $budget->base_currency) !== 1) {
                throw new DomainException('A budget must have a valid three-letter currency snapshot.');
            }
        });

        static::updating(function (Budget $budget): void {
            if ($budget->isDirty('base_currency')) {
                throw new DomainException('A budget currency snapshot is immutable. Create a new budget to use another currency.');
            }
        });
    }

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'limit_amount' => 'decimal:2', 'date' => 'date', 'lock_version' => 'integer', 'alert_thresholds' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

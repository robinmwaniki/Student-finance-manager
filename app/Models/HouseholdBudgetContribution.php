<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HouseholdBudgetContribution extends Model
{
    protected $fillable = ['household_budget_id', 'user_id', 'amount', 'contribution_date', 'note', 'idempotency_key'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'contribution_date' => 'date'];
    }

    public function budget(): BelongsTo
    {
        return $this->belongsTo(HouseholdBudget::class, 'household_budget_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

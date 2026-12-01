<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HouseholdBudget extends Model
{
    protected $fillable = ['household_id', 'created_by', 'category', 'budget_month', 'limit_amount'];

    protected function casts(): array
    {
        return ['limit_amount' => 'decimal:2'];
    }

    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    public function contributions(): HasMany
    {
        return $this->hasMany(HouseholdBudgetContribution::class);
    }
}

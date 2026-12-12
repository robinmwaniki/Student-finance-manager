<?php

namespace App\Services;

use App\Models\Budget;
use App\Models\Expense;
use App\Models\UserNotification;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

class BudgetThresholdAlertService
{
    public function reconcileBudget(int $budgetId): int
    {
        return DB::transaction(function () use ($budgetId): int {
            $budget = Budget::query()->whereKey($budgetId)->lockForUpdate()->first();

            if (! $budget) {
                return 0;
            }

            $start = $budget->budget_month.'-01';
            $end = now()->parse($start)->endOfMonth()->toDateString();
            $currency = strtoupper((string) ($budget->base_currency ?: 'KES'));
            $spent = (string) Expense::query()
                ->where('user_id', $budget->user_id)
                ->where('base_currency', $currency)
                ->where('category', $budget->category)
                ->whereBetween('transaction_date', [$start, $end])
                ->sum('reporting_amount');

            $budgetCents = $this->toCents((string) $budget->amount);
            $spentCents = $this->toCents($spent);
            $thresholds = $budget->alert_thresholds ?? [50, 80, 100];
            $activeKeys = [];
            $created = 0;

            foreach ($thresholds as $threshold) {
                $threshold = (int) $threshold;
                $requiredCents = intdiv(($budgetCents * $threshold) + 99, 100);

                if ($spentCents < $requiredCents) {
                    continue;
                }

                $key = "budget-threshold:{$budget->id}:{$budget->budget_month}:{$threshold}";
                $activeKeys[] = $key;
                $message = "{$budget->category} spending reached {$threshold}% of your {$budget->budget_month} budget. Spent: {$currency} ".Money::format(Money::fromMinorUnits($spentCents)).'; limit: '.$currency.' '.Money::format(Money::fromMinorUnits($budgetCents)).'.';
                $notification = UserNotification::query()->firstOrCreate(
                    ['user_id' => $budget->user_id, 'deduplication_key' => $key],
                    [
                        'message' => $message,
                        'status' => 'unread',
                        'type' => 'budget_threshold',
                        'created_at' => now(config('app.timezone')),
                    ],
                );

                if (! $notification->wasRecentlyCreated && $notification->message !== $message) {
                    $notification->forceFill(['message' => $message])->save();
                }

                $created += $notification->wasRecentlyCreated ? 1 : 0;
            }

            $stale = UserNotification::query()
                ->where('user_id', $budget->user_id)
                ->where('type', 'budget_threshold')
                ->where('deduplication_key', 'like', "budget-threshold:{$budget->id}:%");

            if ($activeKeys === []) {
                $stale->delete();
            } else {
                $stale->whereNotIn('deduplication_key', $activeKeys)->delete();
            }

            return $created;
        }, 3);
    }

    public function reconcileCategory(int $userId, string $category, string $month): int
    {
        $created = 0;

        Budget::query()
            ->where('user_id', $userId)
            ->where('category', $category)
            ->where('budget_month', $month)
            ->orderBy('id')
            ->pluck('id')
            ->each(function ($id) use (&$created): void {
                $created += $this->reconcileBudget((int) $id);
            });

        return $created;
    }

    public function removeForBudget(int $budgetId, int $userId): void
    {
        UserNotification::query()
            ->where('user_id', $userId)
            ->where('type', 'budget_threshold')
            ->where('deduplication_key', 'like', "budget-threshold:{$budgetId}:%")
            ->delete();
    }

    private function toCents(string $amount): int
    {
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '0');

        return ((int) $whole * 100) + (int) str_pad(substr($fraction, 0, 2), 2, '0');
    }
}

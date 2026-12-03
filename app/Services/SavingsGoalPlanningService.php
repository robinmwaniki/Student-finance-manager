<?php

namespace App\Services;

use App\Models\SavingsGoal;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class SavingsGoalPlanningService
{
    /**
     * @param  Collection<int, SavingsGoal>  $goals
     * @return array<int, array<string, int|string|null>>
     */
    public function forGoals(Collection $goals, ?CarbonImmutable $today = null): array
    {
        $today = ($today ?? CarbonImmutable::now(config('app.timezone')))->startOfDay();

        return $goals->mapWithKeys(fn (SavingsGoal $goal): array => [
            $goal->id => $this->forGoal($goal, $today),
        ])->all();
    }

    /**
     * @return array{status:string,remaining:string,days_remaining:int|null,daily:string|null,weekly:string|null,monthly:string|null}
     */
    public function forGoal(SavingsGoal $goal, CarbonImmutable $today): array
    {
        $targetCents = $goal->target_amount === null
            ? null
            : Money::toMinorUnits((string) $goal->target_amount);
        $currentCents = Money::toMinorUnits((string) ($goal->current_amount ?? '0.00'));

        if ($targetCents === null || $targetCents <= 0) {
            return $this->state('missing_target');
        }

        $remainingCents = max(0, $targetCents - $currentCents);
        if ($remainingCents === 0) {
            return $this->state('target_reached', '0.00');
        }

        if ($goal->due_date === null) {
            return $this->state('missing_due_date', Money::fromMinorUnits($remainingCents));
        }

        $timezone = config('app.timezone');
        $dueDate = CarbonImmutable::parse($goal->due_date->toDateString(), $timezone)->startOfDay();
        if ($dueDate->lessThan($today)) {
            return $this->state('overdue', Money::fromMinorUnits($remainingCents));
        }

        $daysRemaining = max(1, (int) $today->diffInDays($dueDate, false) + 1);
        $weeklyPeriods = intdiv($daysRemaining + 6, 7);
        $monthlyPeriods = intdiv($daysRemaining + 29, 30);

        return [
            'status' => 'active',
            'remaining' => Money::fromMinorUnits($remainingCents),
            'days_remaining' => $daysRemaining,
            'daily' => Money::fromMinorUnits($this->ceilDivide($remainingCents, $daysRemaining)),
            'weekly' => Money::fromMinorUnits($this->ceilDivide($remainingCents, $weeklyPeriods)),
            'monthly' => Money::fromMinorUnits($this->ceilDivide($remainingCents, $monthlyPeriods)),
        ];
    }

    /**
     * @return array{status:string,remaining:string,days_remaining:int|null,daily:string|null,weekly:string|null,monthly:string|null}
     */
    private function state(string $status, string $remaining = '0.00'): array
    {
        return [
            'status' => $status,
            'remaining' => $remaining,
            'days_remaining' => null,
            'daily' => null,
            'weekly' => null,
            'monthly' => null,
        ];
    }

    private function ceilDivide(int $numerator, int $denominator): int
    {
        return intdiv($numerator + $denominator - 1, $denominator);
    }
}

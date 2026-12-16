<?php

namespace App\Services;

use App\Models\RecurringTransaction;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;

class RecurringCashFlowProjectionService
{
    private const MAX_SCHEDULES = 500;

    /**
     * Project active schedules into one calendar month without processing or changing them.
     *
     * @return array{available:bool,month:string,income:string,expenses:string,net:string,net_is_non_negative:bool,schedule_count:int,occurrence_count:int,items:array<int,array{label:string,type:string,frequency:string,occurrences:int,first_due:string,last_due:string,amount_each:string,total:string}>,truncated:bool,note:string,currency:string}
     */
    public function forMonth(User $user, CarbonImmutable $targetMonthStart, ?CarbonImmutable $today = null): array
    {
        $timezone = config('app.timezone');
        $today = ($today ?? CarbonImmutable::now($timezone))->startOfDay();
        $currency = strtoupper((string) ($user->base_currency ?: 'KES'));
        $targetMonthStart = $targetMonthStart->startOfMonth();
        $targetMonthEnd = $targetMonthStart->endOfMonth();
        $projectionStart = $targetMonthStart->isSameMonth($today) && $today->greaterThan($targetMonthStart)
            ? $today
            : $targetMonthStart;

        if ($targetMonthStart->lessThan($today->startOfMonth())) {
            return $this->unavailable(
                $targetMonthStart,
                'The forecast month is in the past. Recurring projections are shown only for the current or a future month.',
                $currency,
            );
        }

        $schedules = RecurringTransaction::query()
            ->where('user_id', $user->id)
            ->where('base_currency', $currency)
            ->where('active', true)
            ->where('status', 'active')
            ->whereIn('type', ['income', 'expense'])
            ->whereNotNull('next_due')
            ->whereDate('next_due', '<=', $targetMonthEnd->toDateString())
            ->orderBy('next_due')
            ->orderBy('id')
            ->limit(self::MAX_SCHEDULES + 1)
            ->get();

        $truncated = $schedules->count() > self::MAX_SCHEDULES;
        $schedules = $schedules->take(self::MAX_SCHEDULES);
        $projectedIncomeCents = 0;
        $projectedExpenseCents = 0;
        $occurrenceCount = 0;
        $items = [];

        foreach ($schedules as $schedule) {
            $due = CarbonImmutable::parse($schedule->next_due->toDateString(), $timezone)->startOfDay();
            $dates = $this->occurrencesInMonth($schedule, $due, $targetMonthStart, $projectionStart, $targetMonthEnd);
            if ($dates === []) {
                continue;
            }

            $amountCents = Money::toMinorUnits((string) ($schedule->reporting_amount ?? $schedule->amount));
            $scheduleTotalCents = $amountCents * count($dates);
            if ($schedule->type === 'income') {
                $projectedIncomeCents += $scheduleTotalCents;
            } else {
                $projectedExpenseCents += $scheduleTotalCents;
            }

            $occurrenceCount += count($dates);
            $items[] = [
                'label' => trim((string) ($schedule->label ?: $schedule->category ?: 'Recurring '.$schedule->type)),
                'type' => (string) $schedule->type,
                'frequency' => (string) $schedule->frequency,
                'occurrences' => count($dates),
                'first_due' => $dates[0]->toDateString(),
                'last_due' => $dates[array_key_last($dates)]->toDateString(),
                'amount_each' => Money::fromMinorUnits($amountCents),
                'currency' => (string) ($schedule->base_currency ?: 'KES'),
                'total' => Money::fromMinorUnits($scheduleTotalCents),
            ];
        }

        usort($items, fn (array $left, array $right): int => $left['first_due'] <=> $right['first_due']);

        $note = 'Projection uses active recurring schedules only. It does not create or process transactions. Only occurrences on or after '.$projectionStart->format('j M Y').' are included; earlier overdue occurrences are excluded. The list shows at most six schedule summaries. Projected amounts are not confirmed cash movement.';
        if ($truncated) {
            $note .= ' More than '.self::MAX_SCHEDULES.' schedules exist; totals include only the first '.self::MAX_SCHEDULES.' schedules and are partial.';
        } elseif ($items === []) {
            $note .= ' No active recurring schedule has an upcoming occurrence in this month.';
        }

        return [
            'available' => true,
            'currency' => $currency,
            'month' => $targetMonthStart->format('F Y'),
            'income' => Money::fromMinorUnits($projectedIncomeCents),
            'expenses' => Money::fromMinorUnits($projectedExpenseCents),
            'net' => Money::fromMinorUnits($projectedIncomeCents - $projectedExpenseCents),
            'net_is_non_negative' => $projectedIncomeCents >= $projectedExpenseCents,
            'schedule_count' => $schedules->count(),
            'occurrence_count' => $occurrenceCount,
            'items' => array_slice($items, 0, 6),
            'truncated' => $truncated,
            'note' => $note,
        ];
    }

    /**
     * @return array<int, CarbonImmutable>
     */
    private function occurrencesInMonth(
        RecurringTransaction $schedule,
        CarbonImmutable $nextDue,
        CarbonImmutable $monthStart,
        CarbonImmutable $projectionStart,
        CarbonImmutable $monthEnd,
    ): array {
        if ($nextDue->greaterThan($monthEnd)) {
            return [];
        }

        if ($schedule->frequency === 'monthly') {
            if ($nextDue->greaterThanOrEqualTo($monthStart)) {
                return $nextDue->greaterThanOrEqualTo($projectionStart) ? [$nextDue] : [];
            }

            $dayOfMonth = max(1, (int) ($schedule->day_of_month ?: $nextDue->day));

            $occurrence = $monthStart->day(min($dayOfMonth, $monthStart->daysInMonth));

            return $occurrence->greaterThanOrEqualTo($projectionStart) ? [$occurrence] : [];
        }

        if ($schedule->frequency === 'daily') {
            $next = $nextDue->lessThan($projectionStart) ? $projectionStart : $nextDue;
            $step = 'daily';
        } elseif ($schedule->frequency === 'weekly') {
            $next = $nextDue;
            if ($next->lessThan($projectionStart)) {
                $daysUntilMonth = (int) $next->diffInDays($projectionStart, false);
                $next = $next->addWeeks(intdiv($daysUntilMonth + 6, 7));
            }
            $step = 'weekly';
        } else {
            return [];
        }

        $dates = [];
        while ($next->lessThanOrEqualTo($monthEnd)) {
            if ($next->greaterThanOrEqualTo($projectionStart)) {
                $dates[] = $next;
            }
            $next = $step === 'daily' ? $next->addDay() : $next->addWeek();
        }

        return $dates;
    }

    /**
     * @return array{available:bool,month:string,income:string,expenses:string,net:string,net_is_non_negative:bool,schedule_count:int,occurrence_count:int,items:array<int,array<string,mixed>>,truncated:bool,note:string}
     */
    private function unavailable(CarbonImmutable $month, string $note, string $currency): array
    {
        return [
            'available' => false,
            'currency' => $currency,
            'month' => $month->format('F Y'),
            'income' => '0.00',
            'expenses' => '0.00',
            'net' => '0.00',
            'net_is_non_negative' => true,
            'schedule_count' => 0,
            'occurrence_count' => 0,
            'items' => [],
            'truncated' => false,
            'note' => $note,
        ];
    }
}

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
     * Project active schedules by their own reporting currency. Different currencies
     * are returned as separate partitions and are never added together.
     *
     * @return array{available:bool,month:string,currency:string,income:string,expenses:string,net:string,net_is_non_negative:bool,schedule_count:int,occurrence_count:int,items:array<int,array<string,mixed>>,currency_partitions:array<int,array<string,mixed>>,truncated:bool,note:string}
     */
    public function forMonth(User $user, CarbonImmutable $targetMonthStart, ?CarbonImmutable $today = null): array
    {
        $timezone = config('app.timezone');
        $today = ($today ?? CarbonImmutable::now($timezone))->startOfDay();
        $preferredCurrency = strtoupper((string) ($user->base_currency ?: 'KES'));
        $targetMonthStart = $targetMonthStart->startOfMonth();
        $targetMonthEnd = $targetMonthStart->endOfMonth();
        $projectionStart = $targetMonthStart->isSameMonth($today) && $today->greaterThan($targetMonthStart)
            ? $today
            : $targetMonthStart;

        if ($targetMonthStart->lessThan($today->startOfMonth())) {
            return $this->unavailable(
                $targetMonthStart,
                'The forecast month is in the past. Recurring projections are shown only for the current or a future month.',
                $preferredCurrency,
            );
        }

        $schedules = RecurringTransaction::query()
            ->where('user_id', $user->id)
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
        $partitions = [];

        foreach ($schedules as $schedule) {
            $due = CarbonImmutable::parse($schedule->next_due->toDateString(), $timezone)->startOfDay();
            $dates = $this->occurrencesInMonth($schedule, $due, $targetMonthStart, $projectionStart, $targetMonthEnd);
            if ($dates === []) {
                continue;
            }

            $currency = strtoupper((string) ($schedule->base_currency ?: 'KES'));
            $partitions[$currency] ??= [
                'income_cents' => 0,
                'expense_cents' => 0,
                'schedule_count' => 0,
                'occurrence_count' => 0,
                'items' => [],
            ];

            $amountCents = Money::toMinorUnits((string) ($schedule->reporting_amount ?? $schedule->amount));
            $scheduleTotalCents = $amountCents * count($dates);
            if ($schedule->type === 'income') {
                $partitions[$currency]['income_cents'] += $scheduleTotalCents;
            } else {
                $partitions[$currency]['expense_cents'] += $scheduleTotalCents;
            }

            $partitions[$currency]['schedule_count']++;
            $partitions[$currency]['occurrence_count'] += count($dates);
            $partitions[$currency]['items'][] = [
                'label' => trim((string) ($schedule->label ?: $schedule->category ?: 'Recurring '.$schedule->type)),
                'type' => (string) $schedule->type,
                'frequency' => (string) $schedule->frequency,
                'occurrences' => count($dates),
                'first_due' => $dates[0]->toDateString(),
                'last_due' => $dates[array_key_last($dates)]->toDateString(),
                'amount_each' => Money::fromMinorUnits($amountCents),
                'total' => Money::fromMinorUnits($scheduleTotalCents),
                'currency' => $currency,
            ];
        }

        ksort($partitions);
        $currencyPartitions = [];
        foreach ($partitions as $currency => $partition) {
            usort($partition['items'], fn (array $left, array $right): int => $left['first_due'] <=> $right['first_due']);
            $currencyPartitions[] = [
                'currency' => $currency,
                'income' => Money::fromMinorUnits($partition['income_cents']),
                'expenses' => Money::fromMinorUnits($partition['expense_cents']),
                'net' => Money::fromMinorUnits($partition['income_cents'] - $partition['expense_cents']),
                'net_is_non_negative' => $partition['income_cents'] >= $partition['expense_cents'],
                'schedule_count' => $partition['schedule_count'],
                'occurrence_count' => $partition['occurrence_count'],
                'items' => array_slice($partition['items'], 0, 6),
            ];
        }

        $selected = $partitions[$preferredCurrency] ?? [
            'income_cents' => 0,
            'expense_cents' => 0,
            'schedule_count' => 0,
            'occurrence_count' => 0,
            'items' => [],
        ];
        $note = 'Projection uses active recurring schedules only. It does not create or process transactions. Only occurrences on or after '.$projectionStart->format('j M Y').' are included; earlier overdue occurrences are excluded. Each currency is calculated separately; unlike currencies are never combined. Projected amounts are not confirmed cash movement.';
        if (count($currencyPartitions) > 1) {
            $note .= ' Multiple reporting currencies are present and are shown in separate partitions.';
        }
        if ($truncated) {
            $note .= ' More than '.self::MAX_SCHEDULES.' schedules exist; totals include only the first '.self::MAX_SCHEDULES.' schedules and are partial.';
        } elseif ($currencyPartitions === []) {
            $note .= ' No active recurring schedule has an upcoming occurrence in this month.';
        }

        return [
            'available' => true,
            'currency' => $preferredCurrency,
            'month' => $targetMonthStart->format('F Y'),
            // Backward-compatible top-level values represent only the user's current preference.
            'income' => Money::fromMinorUnits($selected['income_cents']),
            'expenses' => Money::fromMinorUnits($selected['expense_cents']),
            'net' => Money::fromMinorUnits($selected['income_cents'] - $selected['expense_cents']),
            'net_is_non_negative' => $selected['income_cents'] >= $selected['expense_cents'],
            'schedule_count' => $selected['schedule_count'],
            'occurrence_count' => $selected['occurrence_count'],
            'items' => array_slice($selected['items'], 0, 6),
            'currency_partitions' => $currencyPartitions,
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
     * @return array<string, mixed>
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
            'currency_partitions' => [],
            'truncated' => false,
            'note' => $note,
        ];
    }
}

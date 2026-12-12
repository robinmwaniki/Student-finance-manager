<?php

namespace App\Services;

use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;

class FinancialInsightsService
{
    /**
     * Return explainable, provider-free recommendations for one user's selected period.
     *
     * @return array{available:bool,period:string,period_start:string,period_end:string,comparison_period_start:string,comparison_period_end:string,income:string,expenses:string,savings:string,net:string,top_categories:array<int,array{category:string,amount:string,share:float}>,recommendations:array<int,array{title:string,detail:string,level:string}>,coverage:array{income_records:int,expense_records:int,savings_records:int,previous_expense_records:int,budget_records:int},coverage_note:string,currency:string}
     */
    public function forUser(User $user, ?string $month = null): array
    {
        $timezone = config('app.timezone');
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $currency = strtoupper((string) ($user->base_currency ?: 'KES'));
        $monthStart = ($month === null
            ? $today
            : CarbonImmutable::parse($month.'-01', $timezone))->startOfMonth();

        if ($monthStart->greaterThan($today->startOfMonth())) {
            return $this->unavailable($monthStart, $currency);
        }

        $periodEnd = $monthStart->isSameMonth($today) ? $today : $monthStart->endOfMonth();
        $previousStart = $monthStart->subMonthNoOverflow()->startOfMonth();
        $previousEnd = $monthStart->isSameMonth($today)
            ? $previousStart->day(min($periodEnd->day, $previousStart->daysInMonth))
            : $previousStart->endOfMonth();

        $start = $monthStart->toDateString();
        $end = $periodEnd->toDateString();
        $previousStartDate = $previousStart->toDateString();
        $previousEndDate = $previousEnd->toDateString();
        $comparisonWindow = $previousStart->format('j M Y').'–'.$previousEnd->format('j M Y');

        $income = $this->aggregate($user->income(), $start, $end, $currency);
        $expenses = $this->aggregate($user->expenses(), $start, $end, $currency);
        $savings = $this->aggregate($user->savings(), $start, $end, $currency);
        $previousExpenses = $this->aggregate($user->expenses(), $previousStartDate, $previousEndDate, $currency);

        $incomeCents = $income['amount'];
        $expensesCents = $expenses['amount'];
        $savingsCents = $savings['amount'];
        $previousExpensesCents = $previousExpenses['amount'];

        $byCategory = $expenses['records'] > 0
            ? $user->expenses()
                ->where('base_currency', $currency)
                ->whereBetween('transaction_date', [$start, $end])
                ->selectRaw('category, SUM(reporting_amount) as total, COUNT(*) as records')
                ->groupBy('category')
                ->orderByDesc('total')
                ->get()
            : collect();

        $topCategories = $byCategory->map(function ($row) use ($expensesCents): array {
            $amountCents = $this->sumMinorUnits($row->total);

            return [
                'category' => (string) $row->category,
                'amount' => Money::fromMinorUnits($amountCents),
                'share' => $this->percentage($amountCents, $expensesCents),
            ];
        })->take(5)->all();

        $budgets = $user->budgets()
            ->where('base_currency', $currency)
            ->where('budget_month', $monthStart->format('Y-m'))
            ->get(['category', 'amount', 'limit_amount', 'base_currency']);

        $recommendations = [];
        if ($income['records'] === 0 && $expenses['records'] > 0) {
            $recommendations[] = [
                'title' => 'No income entries recorded',
                'detail' => 'Expenses are recorded for this period, but no income entries are present. Income-relative and savings-room suggestions are withheld until income records are added.',
                'level' => 'info',
            ];
        }

        if ($income['records'] > 0 && $expenses['records'] > 0) {
            if ($expensesCents > $incomeCents) {
                $recommendations[] = [
                    'title' => 'Recorded spending exceeds recorded income',
                    'detail' => 'Recorded expenses exceed recorded income by '.$currency.' '.Money::fromMinorUnits($expensesCents - $incomeCents).'. Review optional purchases and check whether all income has been entered.',
                    'level' => 'warning',
                ];
            } elseif ($incomeCents > 0 && $this->isAtLeastPercent($expensesCents, $incomeCents, 80)) {
                $recommendations[] = [
                    'title' => 'Protect room in your budget',
                    'detail' => 'Recorded expenses use '.$this->formatPercentage($expensesCents, $incomeCents).'% of recorded income, reaching the 80% review threshold. Review flexible spending before increasing any budget.',
                    'level' => 'warning',
                ];
            }
        }

        if ($expenses['records'] > 0 && $previousExpenses['records'] > 0 && $previousExpensesCents > 0) {
            if ($expensesCents > $previousExpensesCents && $this->isAtLeastPercent($expensesCents - $previousExpensesCents, $previousExpensesCents, 10)) {
                $increase = $this->formatPercentage($expensesCents - $previousExpensesCents, $previousExpensesCents);
                $recommendations[] = [
                    'title' => 'Expenses have increased',
                    'detail' => 'Recorded expenses are '.$increase.'% higher than the comparison window '.$comparisonWindow.' (the trigger is an increase of at least 10%). Check the category breakdown for the main driver.',
                    'level' => 'info',
                ];
            } elseif ($expensesCents < $previousExpensesCents && $this->isAtLeastPercent($previousExpensesCents - $expensesCents, $previousExpensesCents, 10)) {
                $recommendations[] = [
                    'title' => 'Spending is trending down',
                    'detail' => 'Recorded expenses are at least 10% lower than the comparison window '.$comparisonWindow.'. Keep changes that are working while protecting essential spending.',
                    'level' => 'success',
                ];
            }
        }

        if ($expenses['records'] > 0) {
            foreach ($budgets as $budget) {
                $limitCents = $this->sumMinorUnits($budget->amount ?: $budget->limit_amount);
                if ($limitCents <= 0) {
                    continue;
                }

                $spentCents = $this->sumMinorUnits($byCategory->firstWhere('category', $budget->category)?->total ?? '0.00');
                if ($spentCents >= $limitCents) {
                    $recommendations[] = [
                        'title' => 'Review the '.$budget->category.' budget',
                        'detail' => $budget->category.' has used '.$this->formatPercentage($spentCents, $limitCents).'% of its '.$currency.' '.Money::fromMinorUnits($limitCents).' limit, reaching or exceeding the 100% threshold. Consider reducing optional purchases; only raise the limit if your income and priorities support it.',
                        'level' => 'warning',
                    ];
                } elseif ($this->isAtLeastPercent($spentCents, $limitCents, 80)) {
                    $recommendations[] = [
                        'title' => $budget->category.' budget is nearly used',
                        'detail' => $budget->category.' has used '.$this->formatPercentage($spentCents, $limitCents).'% of its monthly '.$currency.' '.Money::fromMinorUnits($limitCents).' limit (the review band starts at 80% and remains below 100%). Check upcoming essentials before spending more.',
                        'level' => 'info',
                    ];
                }
            }
        }

        if ($income['records'] > 0 && $expenses['records'] > 0 && $savings['records'] > 0
            && $incomeCents > 0 && $expensesCents < $incomeCents && $savingsCents * 10 < $incomeCents) {
            $roomCents = $incomeCents - $expensesCents;
            $suggestionCents = min($roomCents, intdiv($incomeCents, 20));
            if ($suggestionCents > 0) {
                $recommendations[] = [
                    'title' => 'Consider a small savings target',
                    'detail' => 'Recorded savings contributions are '.$currency.' '.Money::fromMinorUnits($savingsCents).' ('.$this->formatPercentage($savingsCents, $incomeCents).'% of recorded income), below the 10% review trigger. An optional target of '.$currency.' '.Money::fromMinorUnits($suggestionCents).' is 5% of recorded income, capped by the '.$currency.' '.Money::fromMinorUnits($roomCents).' remaining after recorded expenses. Treat it as optional after essential bills and debt obligations.',
                    'level' => 'success',
                ];
            }
        }

        if ($recommendations === []) {
            $recommendations[] = [
                'title' => 'No rule-based recommendation triggered',
                'detail' => 'The available entries did not meet the thresholds for a specific suggestion. Review the coverage notes before drawing conclusions.',
                'level' => 'info',
            ];
        }

        $coverage = [
            'income_records' => $income['records'],
            'expense_records' => $expenses['records'],
            'savings_records' => $savings['records'],
            'previous_expense_records' => $previousExpenses['records'],
            'budget_records' => $budgets->count(),
        ];

        return [
            'available' => true,
            'currency' => $currency,
            'period' => $monthStart->format('F Y'),
            'period_start' => $start,
            'period_end' => $end,
            'comparison_period_start' => $previousStartDate,
            'comparison_period_end' => $previousEndDate,
            'income' => Money::fromMinorUnits($incomeCents),
            'expenses' => Money::fromMinorUnits($expensesCents),
            'savings' => Money::fromMinorUnits($savingsCents),
            'net' => Money::fromMinorUnits($incomeCents - $expensesCents - $savingsCents),
            'top_categories' => $topCategories,
            'recommendations' => array_slice($recommendations, 0, 6),
            'coverage' => $coverage,
            'coverage_note' => $this->coverageNote($monthStart, $periodEnd, $coverage),
        ];
    }

    private function aggregate(mixed $relation, string $start, string $end, string $currency): array
    {
        $row = $relation
            ->where('base_currency', $currency)
            ->whereBetween('transaction_date', [$start, $end])
            ->selectRaw('COALESCE(SUM(reporting_amount), 0) AS total, COUNT(*) AS records')
            ->first();

        return [
            'amount' => $this->sumMinorUnits($row?->total),
            'records' => (int) ($row?->records ?? 0),
        ];
    }

    private function coverageNote(CarbonImmutable $start, CarbonImmutable $end, array $coverage): string
    {
        $note = 'Coverage for '.$start->format('j M').'–'.$end->format('j M Y').': '
            .$coverage['income_records'].' income, '.$coverage['expense_records'].' expense, '
            .$coverage['savings_records'].' savings, '.$coverage['previous_expense_records']
            .' previous-period expense and '.$coverage['budget_records'].' budget entries. '
            .'Entry counts show recorded activity only; they cannot confirm that every real-world transaction was entered.';

        if ($coverage['income_records'] === 0) {
            $note .= ' Income-relative suggestions are withheld because no income entries were recorded.';
        }
        if ($coverage['expense_records'] === 0) {
            $note .= ' Spending and budget-usage suggestions are withheld because no expense entries were recorded.';
        }
        if ($coverage['previous_expense_records'] === 0) {
            $note .= ' Month-over-month expense trends are withheld because the previous period has no expense entries.';
        }
        if ($coverage['savings_records'] === 0) {
            $note .= ' Savings-rate suggestions are withheld because no savings contributions were recorded.';
        }
        if ($coverage['budget_records'] === 0) {
            $note .= ' No budget records were found for this month.';
        }

        return $note;
    }

    private function unavailable(CarbonImmutable $monthStart, string $currency): array
    {
        return [
            'available' => false,
            'currency' => $currency,
            'period' => $monthStart->format('F Y'),
            'period_start' => $monthStart->toDateString(),
            'period_end' => $monthStart->endOfMonth()->toDateString(),
            'comparison_period_start' => $monthStart->subMonthNoOverflow()->startOfMonth()->toDateString(),
            'comparison_period_end' => $monthStart->subMonthNoOverflow()->endOfMonth()->toDateString(),
            'income' => '0.00',
            'expenses' => '0.00',
            'savings' => '0.00',
            'net' => '0.00',
            'top_categories' => [],
            'recommendations' => [],
            'coverage' => [
                'income_records' => 0,
                'expense_records' => 0,
                'savings_records' => 0,
                'previous_expense_records' => 0,
                'budget_records' => 0,
            ],
            'coverage_note' => 'This period is in the future. Recommendations are shown only for the current or a completed month.',
        ];
    }

    private function sumMinorUnits(mixed $amount): int
    {
        return Money::toMinorUnits((string) ($amount ?? '0.00'));
    }

    private function isAtLeastPercent(int $part, int $whole, int $percent): bool
    {
        return $whole > 0 && $part * 100 >= $whole * $percent;
    }

    private function percentage(int $part, int $whole): float
    {
        return $whole > 0 ? $this->formatPercentageTenths($part, $whole) / 10 : 0.0;
    }

    private function formatPercentage(int $part, int $whole): string
    {
        return number_format($this->formatPercentageTenths($part, $whole) / 10, 1, '.', '');
    }

    private function formatPercentageTenths(int $part, int $whole): int
    {
        if ($whole <= 0) {
            return 0;
        }

        return intdiv(($part * 1000) + intdiv($whole, 2), $whole);
    }
}

<?php

namespace App\\Services;

use App\\Models\\User;
use App\\Support\\Money;
use Carbon\\CarbonImmutable;

class FinancialInsightsService
{
    /**
     * Return explainable, provider-free insights calculated only from this account.
     *
     * Monetary values are decimal strings; percentages are rounded to one decimal.
     *
     * @return array{period:string,income:string,expenses:string,savings:string,net:string,top_categories:array<int,array{category:string,amount:string,share:float}>,recommendations:array<int,array{title:string,detail:string,level:string}>}
     */
    public function forUser(User $user): array
    {
        $today = CarbonImmutable::now(config('app.timezone'));
        $start = $today->startOfMonth()->toDateString();
        $end = $today->toDateString();
        $previousStart = $today->subMonthNoOverflow()->startOfMonth()->toDateString();
        $previousEnd = $today->subMonthNoOverflow()->toDateString();

        $incomeCents = $this->sumMinorUnits($user->income()->whereBetween('transaction_date', [$start, $end])->sum('amount'));
        $expensesCents = $this->sumMinorUnits($user->expenses()->whereBetween('transaction_date', [$start, $end])->sum('amount'));
        $savingsCents = $this->sumMinorUnits($user->savings()->whereBetween('transaction_date', [$start, $end])->sum('amount'));
        $previousExpensesCents = $this->sumMinorUnits($user->expenses()->whereBetween('transaction_date', [$previousStart, $previousEnd])->sum('amount'));

        $byCategory = $user->expenses()
            ->whereBetween('transaction_date', [$start, $end])
            ->selectRaw('category, SUM(amount) as total')
            ->groupBy('category')
            ->orderByDesc('total')
            ->get();

        $topCategories = $byCategory->map(function ($row) use ($expensesCents): array {
            $amountCents = $this->sumMinorUnits($row->total);

            return [
                'category' => (string) $row->category,
                'amount' => Money::fromMinorUnits($amountCents),
                'share' => $this->percentage($amountCents, $expensesCents),
            ];
        })->take(5)->all();

        $recommendations = [];
        if ($incomeCents <= 0 && $expensesCents > 0) {
            $recommendations[] = [
                'title' => 'Record your income',
                'detail' => 'You have recorded expenses but no income this month. Add income to make the savings and affordability suggestions more reliable.',
                'level' => 'info',
            ];
        }

        if ($incomeCents > 0 && $expensesCents > $incomeCents) {
            $recommendations[] = [
                'title' => 'Spending is higher than income',
                'detail' => 'Recorded expenses exceed recorded income by KES '.number_format(Money::fromMinorUnits($expensesCents - $incomeCents), 2).'. Review optional purchases first and check whether all income has been recorded.',
                'level' => 'warning',
            ];
        } elseif ($incomeCents > 0 && $this->isAtLeastPercent($expensesCents, $incomeCents, 80)) {
            $recommendations[] = [
                'title' => 'Protect room in your budget',
                'detail' => 'Recorded expenses use '.$this->formatPercentage($expensesCents, $incomeCents).'% of this month’s recorded income. Review flexible spending before increasing any budget.',
                'level' => 'warning',
            ];
        }

        if ($previousExpensesCents > 0 && $this->isAtLeastPercent($expensesCents - $previousExpensesCents, $previousExpensesCents, 10) && $expensesCents > $previousExpensesCents) {
            $increase = $this->formatPercentage($expensesCents - $previousExpensesCents, $previousExpensesCents);
            $recommendations[] = [
                'title' => 'Expenses have increased',
                'detail' => 'This month’s expenses are '.$increase.'% higher than the previous month-to-date comparison. Check the category breakdown for the main driver.',
                'level' => 'info',
            ];
        } elseif ($previousExpensesCents > 0 && $expensesCents < $previousExpensesCents && $this->isAtLeastPercent($previousExpensesCents - $expensesCents, $previousExpensesCents, 10)) {
            $recommendations[] = [
                'title' => 'Spending is trending down',
                'detail' => 'Recorded expenses are lower than the previous month-to-date comparison. Keep the changes that are working while protecting essential spending.',
                'level' => 'success',
            ];
        }

        $budgets = $user->budgets()->where('budget_month', $today->format('Y-m'))->get(['category', 'amount', 'limit_amount']);
        foreach ($budgets as $budget) {
            $limitCents = $this->sumMinorUnits($budget->amount ?: $budget->limit_amount);
            if ($limitCents <= 0) {
                continue;
            }

            $spentCents = $this->sumMinorUnits($byCategory->firstWhere('category', $budget->category)?->total ?? '0.00');
            $usage = $this->percentage($spentCents, $limitCents);
            if ($spentCents >= $limitCents) {
                $recommendations[] = [
                    'title' => 'Review the '.$budget->category.' budget',
                    'detail' => $budget->category.' has used '.$this->formatPercentage($spentCents, $limitCents).'% of its KES '.number_format(Money::fromMinorUnits($limitCents), 2).' limit. Consider reducing optional purchases; only raise the limit if your income and priorities support it.',
                    'level' => 'warning',
                ];
            } elseif ($this->isAtLeastPercent($spentCents, $limitCents, 80)) {
                $recommendations[] = [
                    'title' => $budget->category.' budget is nearly used',
                    'detail' => $budget->category.' has used '.$this->formatPercentage($spentCents, $limitCents).'% of its monthly limit. Check upcoming essentials before spending more.',
                    'level' => 'info',
                ];
            }
        }

        if ($incomeCents > 0 && $savingsCents < intdiv($incomeCents, 10) && $expensesCents < $incomeCents) {
            $roomCents = $incomeCents - $expensesCents;
            $suggestionCents = min($roomCents, intdiv($incomeCents, 20));
            if ($suggestionCents > 0) {
                $recommendations[] = [
                    'title' => 'Consider a small savings target',
                    'detail' => 'Based on the records entered, you may have room to set aside about KES '.number_format(Money::fromMinorUnits($suggestionCents), 2).' this month. Treat this as an optional target after essential bills and debt obligations.',
                    'level' => 'success',
                ];
            }
        }

        if ($recommendations === []) {
            $recommendations[] = [
                'title' => 'Keep your financial records up to date',
                'detail' => 'Continue recording transactions and reviewing your category totals. More complete records make these suggestions more useful.',
                'level' => 'info',
            ];
        }

        return [
            'period' => $today->format('F Y'),
            'income' => Money::fromMinorUnits($incomeCents),
            'expenses' => Money::fromMinorUnits($expensesCents),
            'savings' => Money::fromMinorUnits($savingsCents),
            'net' => Money::fromMinorUnits($incomeCents - $expensesCents - $savingsCents),
            'top_categories' => $topCategories,
            'recommendations' => array_slice($recommendations, 0, 6),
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

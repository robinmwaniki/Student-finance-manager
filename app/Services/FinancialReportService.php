<?php

namespace App\\Services;

use App\\Models\\User;
use App\\Support\\Money;
use Carbon\\CarbonImmutable;
use Illuminate\\Support\\Collection;

class FinancialReportService
{
    /**
     * List reporting currencies represented by the selected user's records
     * inside the requested period and report type.
     *
     * @return array<int, string>
     */
    public function availableCurrencies(
        User $user,
        CarbonImmutable $start,
        CarbonImmutable $end,
        string $type = 'all',
        ?string $category = null,
    ): array {
        $from = $start->toDateString();
        $to = $end->toDateString();
        $include = fn (string $candidate): bool => $type === 'all' || $type === $candidate;
        $currencies = collect();

        if ($include('income')) {
            $currencies = $currencies->merge(
                $user->income()->whereBetween('transaction_date', [$from, $to])->distinct()->pluck('base_currency'),
            );
        }

        if ($include('expenses')) {
            $currencies = $currencies->merge(
                $user->expenses()
                    ->whereBetween('transaction_date', [$from, $to])
                    ->when($category !== null, fn ($query) => $query->where('category', $category))
                    ->distinct()
                    ->pluck('base_currency'),
            );
        }

        if ($include('savings')) {
            $currencies = $currencies->merge(
                $user->savings()->whereBetween('transaction_date', [$from, $to])->distinct()->pluck('base_currency'),
            );
        }

        if ($include('budgets')) {
            $currencies = $currencies->merge(
                $user->budgets()
                    ->whereBetween('budget_month', [$start->format('Y-m'), $end->format('Y-m')])
                    ->distinct()
                    ->pluck('base_currency'),
            );
        }

        return $currencies
            ->filter(fn ($currency): bool => is_string($currency) && $currency !== '')
            ->map(fn (string $currency): string => strtoupper($currency))
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Build a bounded report from one immutable reporting-currency partition.
     * Records in other currencies are deliberately excluded, never converted
     * with a current rate or silently combined.
     *
     * @return array<string, mixed>
     */
    public function build(
        User $user,
        CarbonImmutable $start,
        CarbonImmutable $end,
        string $type = 'all',
        ?string $category = null,
        string $currency = 'KES',
    ): array {
        $from = $start->toDateString();
        $to = $end->toDateString();
        $currency = strtoupper($currency);
        $include = fn (string $candidate): bool => $type === 'all' || $type === $candidate;

        $income = $include('income')
            ? $user->income()
                ->where('base_currency', $currency)
                ->whereBetween('transaction_date', [$from, $to])
                ->orderBy('transaction_date')
                ->orderBy('id')
                ->get()
            : collect();
        $expenses = $include('expenses')
            ? $user->expenses()
                ->where('base_currency', $currency)
                ->whereBetween('transaction_date', [$from, $to])
                ->when($category !== null, fn ($query) => $query->where('category', $category))
                ->orderBy('transaction_date')
                ->orderBy('id')
                ->get()
            : collect();
        $savings = $include('savings')
            ? $user->savings()
                ->where('base_currency', $currency)
                ->whereBetween('transaction_date', [$from, $to])
                ->orderBy('transaction_date')
                ->orderBy('id')
                ->get()
            : collect();
        $budgets = $include('budgets')
            ? $user->budgets()
                ->where('base_currency', $currency)
                ->whereBetween('budget_month', [$start->format('Y-m'), $end->format('Y-m')])
                ->orderBy('budget_month')
                ->orderBy('category')
                ->get()
            : collect();

        $incomeMinor = $this->sumMinorUnits($income, 'reporting_amount');
        $expenseMinor = $this->sumMinorUnits($expenses, 'reporting_amount');
        $savingsMinor = $this->sumMinorUnits($savings, 'reporting_amount');
        $budgetMinor = $this->sumMinorUnits($budgets, 'amount');

        return [
            'start' => $start,
            'end' => $end,
            'type' => $type,
            'currency' => $currency,
            'income' => $income,
            'expenses' => $expenses,
            'savings' => $savings,
            'budgets' => $budgets,
            'incomeTotal' => Money::fromMinorUnits($incomeMinor),
            'expenseTotal' => Money::fromMinorUnits($expenseMinor),
            'savingsTotal' => Money::fromMinorUnits($savingsMinor),
            'budgetTotal' => Money::fromMinorUnits($budgetMinor),
            'netBalance' => Money::fromMinorUnits($incomeMinor - $expenseMinor - $savingsMinor),
            'expenseByCategory' => $expenses->groupBy('category')->map(
                fn (Collection $rows): string => Money::fromMinorUnits($this->sumMinorUnits($rows, 'reporting_amount')),
            ),
        ];
    }

    /**
     * @param  Collection<int, object>  $rows
     */
    private function sumMinorUnits(Collection $rows, string $column): int
    {
        return $rows->reduce(
            fn (int $total, object $row): int => $total + Money::toMinorUnits((string) $row->{$column}),
            0,
        );
    }
}

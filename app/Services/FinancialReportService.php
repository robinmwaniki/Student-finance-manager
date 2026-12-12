<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use InvalidArgumentException;

class FinancialReportService
{
    /**
     * Build a bounded report using only the authenticated user's relationships.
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
                ->get()
            : collect();
        $expenses = $include('expenses')
            ? $user->expenses()
                ->where('base_currency', $currency)
                ->whereBetween('transaction_date', [$from, $to])
                ->when($category !== null, fn ($query) => $query->where('category', $category))
                ->orderBy('transaction_date')
                ->get()
            : collect();
        $savings = $include('savings')
            ? $user->savings()
                ->where('base_currency', $currency)
                ->whereBetween('transaction_date', [$from, $to])
                ->orderBy('transaction_date')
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

        $availableCurrencies = collect();
        foreach (['income' => 'income', 'expenses' => 'expenses', 'savings' => 'savings', 'budgets' => 'budgets'] as $table => $candidateType) {
            if ($include($candidateType) === false) {
                continue;
            }

            $availableCurrencies = $availableCurrencies->merge(
                $user->{$table}()
                    ->when($table === 'budgets', fn ($query) => $query->whereBetween('budget_month', [$start->format('Y-m'), $end->format('Y-m')]))
                    ->when($table !== 'budgets', fn ($query) => $query->whereBetween('transaction_date', [$from, $to]))
                    ->when($table === 'expenses' && $category !== null, fn ($query) => $query->where('category', $category))
                    ->distinct()
                    ->pluck('base_currency'),
            );
        }
        $availableCurrencies = $availableCurrencies->filter()->unique()->sort()->values();
        $excludedCurrencies = $availableCurrencies->reject(fn (string $available): bool => $available === $currency)->values();

        return [
            'start' => $start,
            'end' => $end,
            'type' => $type,
            'currency' => $currency,
            'availableCurrencies' => $availableCurrencies,
            'excludedCurrencies' => $excludedCurrencies,
            'income' => $income,
            'expenses' => $expenses,
            'savings' => $savings,
            'budgets' => $budgets,
            'incomeTotal' => $this->formatMinorUnits($incomeMinor),
            'expenseTotal' => $this->formatMinorUnits($expenseMinor),
            'savingsTotal' => $this->formatMinorUnits($savingsMinor),
            'budgetTotal' => $this->formatMinorUnits($budgetMinor),
            'netBalance' => $this->formatMinorUnits($incomeMinor - $expenseMinor - $savingsMinor),
            'expenseByCategory' => $expenses->groupBy('category')->map(
                fn (Collection $rows): string => $this->formatMinorUnits($this->sumMinorUnits($rows, 'reporting_amount')),
            ),
        ];
    }

    /**
     * Sum DECIMAL(14,2) values as integer minor units, never binary floats.
     *
     * @param  Collection<int, object>  $rows
     */
    private function sumMinorUnits(Collection $rows, string $column): int
    {
        return $rows->reduce(
            fn (int $total, object $row): int => $total + $this->toMinorUnits((string) $row->{$column}),
            0,
        );
    }

    private function toMinorUnits(string $amount): int
    {
        if (preg_match('/^(-?)(\d+)(?:\.(\d{1,2}))?$/D', $amount, $matches) !== 1) {
            throw new InvalidArgumentException('Financial report amounts must be valid decimal values with at most two fractional digits.');
        }

        $whole = (int) $matches[2];
        $fraction = (int) str_pad($matches[3] ?? '', 2, '0');
        $minorUnits = ($whole * 100) + $fraction;

        return ($matches[1] ?? '') === '-' ? -$minorUnits : $minorUnits;
    }

    private function formatMinorUnits(int $minorUnits): string
    {
        $sign = $minorUnits < 0 ? '-' : '';
        $absolute = abs($minorUnits);

        return $sign.intdiv($absolute, 100).'.'.str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
    }
}

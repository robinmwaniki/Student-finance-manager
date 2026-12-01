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
    ): array {
        $from = $start->toDateString();
        $to = $end->toDateString();
        $include = fn (string $candidate): bool => $type === 'all' || $type === $candidate;

        $income = $include('income')
            ? $user->income()
                ->whereBetween('transaction_date', [$from, $to])
                ->orderBy('transaction_date')
                ->get()
            : collect();
        $expenses = $include('expenses')
            ? $user->expenses()
                ->whereBetween('transaction_date', [$from, $to])
                ->when($category !== null, fn ($query) => $query->where('category', $category))
                ->orderBy('transaction_date')
                ->get()
            : collect();
        $savings = $include('savings')
            ? $user->savings()
                ->whereBetween('transaction_date', [$from, $to])
                ->orderBy('transaction_date')
                ->get()
            : collect();
        $budgets = $include('budgets')
            ? $user->budgets()
                ->whereBetween('budget_month', [$start->format('Y-m'), $end->format('Y-m')])
                ->orderBy('budget_month')
                ->orderBy('category')
                ->get()
            : collect();

        $incomeMinor = $this->sumMinorUnits($income);
        $expenseMinor = $this->sumMinorUnits($expenses);
        $savingsMinor = $this->sumMinorUnits($savings);
        $budgetMinor = $this->sumMinorUnits($budgets);

        return [
            'start' => $start,
            'end' => $end,
            'type' => $type,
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
                fn (Collection $rows): string => $this->formatMinorUnits($this->sumMinorUnits($rows)),
            ),
        ];
    }

    /**
     * Sum DECIMAL(14,2) values as integer minor units, never binary floats.
     *
     * @param  Collection<int, object>  $rows
     */
    private function sumMinorUnits(Collection $rows): int
    {
        return $rows->reduce(
            fn (int $total, object $row): int => $total + $this->toMinorUnits((string) $row->amount),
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

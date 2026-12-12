<?php

namespace App\Http\Controllers;

use App\Services\ExpenseAnomalyService;
use App\Services\FinancialInsightsService;
use App\Services\MarketInformationService;
use App\Services\RecurringCashFlowProjectionService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(Request $request, MarketInformationService $market, ExpenseAnomalyService $anomalies, RecurringCashFlowProjectionService $recurringProjections, FinancialInsightsService $financialInsights): View
    {
        $month = $request->query('month', now(config('app.timezone'))->format('Y-m'));
        abort_unless(is_string($month) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1, 404);

        $user = $request->user();
        $reportingCurrency = strtoupper((string) ($user->base_currency ?: 'KES'));
        $dashboardPreferences = array_merge([
            'show_daily_quote' => true,
            'show_weather' => true,
            'show_forecast' => true,
            'show_recommendations' => true,
        ], $user->dashboard_preferences ?? []);
        $monthStart = CarbonImmutable::parse($month.'-01')->startOfMonth();
        $monthEnd = $monthStart->endOfMonth();
        $previousStart = $monthStart->subMonth()->startOfMonth();
        $forecastMonthStart = $monthStart->addMonth()->startOfMonth();

        // Load current, previous and three forecast months with four grouped
        // aggregates instead of issuing four SUM queries for each month.
        $monthlyTotals = $this->monthlyTotals($user, $monthStart->subMonths(4)->startOfMonth(), $monthEnd, $reportingCurrency);
        $current = $monthlyTotals[$month] ?? $this->emptyTotals();
        $previous = $monthlyTotals[$previousStart->format('Y-m')] ?? $this->emptyTotals();

        $forecastMonths = [];
        for ($offset = 3; $offset >= 1; $offset--) {
            $period = $monthStart->subMonths($offset)->format('Y-m');
            $forecastMonths[] = $monthlyTotals[$period] ?? $this->emptyTotals();
        }
        $forecast = [];
        $forecastCoverage = [];
        foreach (['income', 'expenses', 'savings', 'budget', 'balance'] as $metric) {
            $recordCountKey = $metric === 'balance' ? 'balance_records' : $metric.'_records';
            $monthsWithRecords = count(array_filter(
                $forecastMonths,
                fn (array $monthTotals): bool => $monthTotals[$recordCountKey] > 0,
            ));
            $forecastCoverage[$metric] = [
                'months_with_records' => $monthsWithRecords,
                'months_considered' => 3,
                'level' => $monthsWithRecords >= 3 ? 'full' : ($monthsWithRecords >= 2 ? 'limited' : 'insufficient'),
            ];
            $forecast[$metric] = $monthsWithRecords >= 2
                ? Money::average(array_column($forecastMonths, $metric))
                : null;
        }

        $daysInMonth = $monthStart->daysInMonth;
        $dailySeries = $this->dailySeries($user, $monthStart, $monthEnd, $daysInMonth, $reportingCurrency);
        $dailyIncome = $dailySeries['income'];
        $dailyExpenses = $dailySeries['expenses'];
        $dailySavings = $dailySeries['savings'];

        $categoryBreakdown = $user->expenses()
            ->where('base_currency', $reportingCurrency)
            ->whereBetween('transaction_date', [$monthStart->toDateString(), $monthEnd->toDateString()])
            ->selectRaw('category, SUM(reporting_amount) as total')
            ->groupBy('category')
            ->orderByDesc('total')
            ->get()
            ->map(function ($item): object {
                $item->total = Money::fromMinorUnits(Money::toMinorUnits((string) $item->total));

                return $item;
            });

        $expenseByCategory = $categoryBreakdown->pluck('total', 'category');
        $budgetAlerts = $user->budgets()
            ->where('base_currency', $reportingCurrency)
            ->where('budget_month', $month)
            ->orderBy('category')
            ->get()
            ->map(function ($budget) use ($expenseByCategory): object {
                $spentCents = Money::toMinorUnits((string) ($expenseByCategory[$budget->category] ?? '0.00'));
                $limitCents = Money::toMinorUnits((string) $budget->amount);
                $usage = $limitCents > 0 ? ($spentCents / $limitCents) * 100 : 0;
                $level = $spentCents > $limitCents
                    ? 'exceeded'
                    : ($limitCents > 0 && $spentCents * 100 >= $limitCents * 80 ? 'warning' : 'normal');

                return (object) [
                    'category' => $budget->category,
                    'currency' => $budget->base_currency,
                    'budget' => Money::fromMinorUnits($limitCents),
                    'spent' => Money::fromMinorUnits($spentCents),
                    'remaining' => Money::fromMinorUnits($limitCents - $spentCents),
                    'usage' => $usage,
                    'level' => $level,
                ];
            })
            ->filter(fn ($item): bool => $item->level !== 'normal')
            ->values();

        $recentActivity = $this->recentActivity($user, $reportingCurrency);
        $recurringProjection = $dashboardPreferences['show_forecast']
            ? $recurringProjections->forMonth($user, $forecastMonthStart)
            : null;
        $financialRecommendations = $dashboardPreferences['show_recommendations']
            ? $financialInsights->forUser($user, $month)
            : null;
        $anomalyData = $anomalies->forMonth($user, $month);
        $dismissedSignals = $user->dashboard_preferences['dismissed_insight_signals'] ?? [];
        $insightSignals = array_values(array_filter(
            $anomalyData['signals'],
            fn (array $signal): bool => ! in_array($signal['fingerprint'], $dismissedSignals, true),
        ));

        return view('dashboard', [
            'month' => $month,
            'reportingCurrency' => $reportingCurrency,
            'dashboardPreferences' => $dashboardPreferences,
            'dailyQuote' => $market->dailyQuote(),
            'monthLabel' => $monthStart->format('F Y'),
            'previousMonthLabel' => $previousStart->format('F Y'),
            'nextMonthLabel' => $monthStart->addMonth()->format('F Y'),
            'totalIncome' => $current['income'],
            'totalExpenses' => $current['expenses'],
            'totalSavings' => $current['savings'],
            'totalBudget' => $current['budget'],
            'netBalance' => $current['balance'],
            'previous' => $previous,
            'comparison' => [
                'income' => $this->comparison($current['income'], $previous['income']),
                'expenses' => $this->comparison($current['expenses'], $previous['expenses']),
                'savings' => $this->comparison($current['savings'], $previous['savings']),
                'budget' => $this->comparison($current['budget'], $previous['budget']),
                'balance' => $this->comparison($current['balance'], $previous['balance']),
            ],
            'forecast' => $forecast,
            'forecastCoverage' => $forecastCoverage,
            'forecastBasis' => $monthStart->subMonths(3)->format('M Y').' – '.$monthStart->subMonth()->format('M Y'),
            'forecastMonthLabel' => $forecastMonthStart->format('F Y'),
            'recurringProjection' => $recurringProjection,
            'financialRecommendations' => $financialRecommendations,
            'dailyLabels' => range(1, $daysInMonth),
            'dailyIncome' => $dailyIncome,
            'dailyExpenses' => $dailyExpenses,
            'dailySavings' => $dailySavings,
            'categoryBreakdown' => $categoryBreakdown,
            'budgetAlerts' => $budgetAlerts,
            'recentActivity' => $recentActivity,
            'insightSignals' => $insightSignals,
            'insightCoverageNote' => $anomalyData['coverage_note'],
        ]);
    }

    public function dismissInsight(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'fingerprint' => ['required', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/'],
            'month' => ['required', 'date_format:Y-m'],
        ]);

        $user = $request->user();
        $preferences = $user->dashboard_preferences ?? [];
        $dismissed = array_values(array_filter(
            $preferences['dismissed_insight_signals'] ?? [],
            fn ($fingerprint): bool => is_string($fingerprint) && preg_match('/^[a-f0-9]{64}$/', $fingerprint) === 1,
        ));
        $dismissed[] = $validated['fingerprint'];
        $preferences['dismissed_insight_signals'] = array_slice(array_values(array_unique($dismissed)), -100);
        $user->update(['dashboard_preferences' => $preferences]);

        return redirect()->route('dashboard', ['month' => $validated['month']])
            ->with('success', 'Insight dismissed. Your financial records were not changed.');
    }

    /**
     * Aggregate all three chart streams in one bounded UNION ALL query. The
     * result contains at most one row per day and metric for the selected month.
     */
    private function dailySeries($user, CarbonImmutable $start, CarbonImmutable $end, int $daysInMonth, string $reportingCurrency): array
    {
        $series = [
            'income' => array_fill(0, $daysInMonth, '0.00'),
            'expenses' => array_fill(0, $daysInMonth, '0.00'),
            'savings' => array_fill(0, $daysInMonth, '0.00'),
        ];

        $from = $start->toDateString();
        $to = $end->toDateString();
        $income = $user->income()
            ->where('base_currency', $reportingCurrency)
            ->whereBetween('transaction_date', [$from, $to])
            ->selectRaw("EXTRACT(DAY FROM transaction_date)::integer AS day, SUM(reporting_amount) AS total, 'income' AS metric")
            ->groupByRaw('EXTRACT(DAY FROM transaction_date)');
        $expenses = $user->expenses()
            ->where('base_currency', $reportingCurrency)
            ->whereBetween('transaction_date', [$from, $to])
            ->selectRaw("EXTRACT(DAY FROM transaction_date)::integer AS day, SUM(reporting_amount) AS total, 'expenses' AS metric")
            ->groupByRaw('EXTRACT(DAY FROM transaction_date)');
        $savings = $user->savings()
            ->where('base_currency', $reportingCurrency)
            ->whereBetween('transaction_date', [$from, $to])
            ->selectRaw("EXTRACT(DAY FROM transaction_date)::integer AS day, SUM(reporting_amount) AS total, 'savings' AS metric")
            ->groupByRaw('EXTRACT(DAY FROM transaction_date)');

        $dailyTotals = DB::query()
            ->fromSub($income->unionAll($expenses)->unionAll($savings), 'daily_activity')
            ->get();

        foreach ($dailyTotals as $dailyTotal) {
            $series[$dailyTotal->metric][(int) $dailyTotal->day - 1] = Money::fromMinorUnits(
                Money::toMinorUnits((string) $dailyTotal->total)
            );
        }

        return $series;
    }

    /**
     * Return per-month financial totals for the requested range. The three
     * transaction tables and budgets are each scanned by one grouped query.
     */
    private function monthlyTotals($user, CarbonImmutable $start, CarbonImmutable $end, string $reportingCurrency): array
    {
        $totals = [];
        for ($month = $start->startOfMonth(); $month <= $end; $month = $month->addMonth()) {
            $totals[$month->format('Y-m')] = $this->emptyTotals();
        }

        $from = $start->toDateString();
        $to = $end->toDateString();

        foreach ([
            'income' => $user->income(),
            'expenses' => $user->expenses(),
            'savings' => $user->savings(),
        ] as $metric => $query) {
            $rows = $query
                ->where('base_currency', $reportingCurrency)
                ->whereBetween('transaction_date', [$from, $to])
                ->selectRaw("to_char(transaction_date, 'YYYY-MM') AS month, SUM(reporting_amount) AS total, COUNT(*) AS record_count")
                ->groupByRaw("to_char(transaction_date, 'YYYY-MM')")
                ->get();

            foreach ($rows as $row) {
                if (array_key_exists($row->month, $totals)) {
                    $totals[$row->month][$metric] = (string) $row->total;
                    $totals[$row->month][$metric.'_records'] = (int) $row->record_count;
                }
            }
        }

        $budgetRows = $user->budgets()
            ->where('base_currency', $reportingCurrency)
            ->whereBetween('budget_month', [array_key_first($totals), array_key_last($totals)])
            ->selectRaw('budget_month AS month, SUM(amount) AS total, COUNT(*) AS record_count')
            ->groupBy('budget_month')
            ->get();

        foreach ($budgetRows as $row) {
            if (array_key_exists($row->month, $totals)) {
                $totals[$row->month]['budget'] = (string) $row->total;
                $totals[$row->month]['budget_records'] = (int) $row->record_count;
            }
        }

        foreach ($totals as &$monthTotals) {
            $monthTotals['balance'] = Money::subtract(
                $monthTotals['income'],
                $monthTotals['expenses'],
                $monthTotals['savings'],
            );
            $monthTotals['balance_records'] = max(
                $monthTotals['income_records'],
                $monthTotals['expenses_records'],
                $monthTotals['savings_records'],
            ) > 0 ? 1 : 0;
        }
        unset($monthTotals);

        return $totals;
    }

    private function emptyTotals(): array
    {
        return [
            'income' => '0.00',
            'expenses' => '0.00',
            'savings' => '0.00',
            'budget' => '0.00',
            'balance' => '0.00',
            'income_records' => 0,
            'expenses_records' => 0,
            'savings_records' => 0,
            'budget_records' => 0,
            'balance_records' => 0,
        ];
    }

    private function comparison(string $current, string $previous): array
    {
        $currentCents = Money::toMinorUnits($current);
        $previousCents = Money::toMinorUnits($previous);
        $difference = $currentCents - $previousCents;

        return [
            'difference' => Money::fromMinorUnits($difference),
            'percentage' => $previousCents === 0
                ? ($currentCents === 0 ? 0.0 : null)
                : ($difference / abs($previousCents)) * 100,
            'hasBaseline' => $previousCents !== 0,
        ];
    }

    private function recentActivity($user, string $reportingCurrency): Collection
    {
        // Keep the recent-activity result bounded while combining the three
        // independently owned transaction streams into one database round trip.
        $income = $user->income()->where('base_currency', $reportingCurrency)->selectRaw(
            "id, 'Income' AS type, source AS label, reporting_amount AS amount, transaction_date AS activity_date, 0 AS priority"
        );
        $expenses = $user->expenses()->where('base_currency', $reportingCurrency)->selectRaw(
            "id, 'Expense' AS type, category AS label, reporting_amount AS amount, transaction_date AS activity_date, 1 AS priority"
        );
        $savings = $user->savings()->where('base_currency', $reportingCurrency)->selectRaw(
            "id, 'Savings' AS type, goal AS label, reporting_amount AS amount, transaction_date AS activity_date, 2 AS priority"
        );

        return DB::query()
            ->fromSub($income->unionAll($expenses)->unionAll($savings), 'recent_activity')
            ->orderByDesc('activity_date')
            ->orderBy('priority')
            ->orderByDesc('id')
            ->limit(8)
            ->get()
            ->map(fn ($item): array => [
                'type' => $item->type,
                'label' => $item->label,
                'amount' => Money::fromMinorUnits(Money::toMinorUnits((string) $item->amount)),
                'date' => CarbonImmutable::parse($item->activity_date),
            ])
            ->values();
    }
}

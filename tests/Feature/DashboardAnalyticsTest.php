<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DashboardAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_selected_month_summaries_include_income_expenses_savings_and_budget(): void
    {
        $user = $this->makeUser();
        $user->income()->create(['source' => 'Salary', 'amount' => '50000.00', 'transaction_date' => '2026-11-05']);
        $user->expenses()->create(['category' => 'Food', 'amount' => '12000.00', 'transaction_date' => '2026-11-10']);
        $user->savings()->create(['goal' => 'Emergency', 'amount' => '5000.00', 'transaction_date' => '2026-11-12', 'savings_month' => '2026-11']);
        $user->budgets()->create(['category' => 'Food', 'amount' => '15000.00', 'budget_month' => '2026-11', 'date' => '2026-11-01']);

        $this->actingAs($user)->get(route('dashboard', ['month' => '2026-11']))
            ->assertOk()
            ->assertViewHas('totalIncome', '50000.00')
            ->assertViewHas('totalExpenses', '12000.00')
            ->assertViewHas('totalSavings', '5000.00')
            ->assertViewHas('totalBudget', '15000.00')
            ->assertViewHas('netBalance', '33000.00')
            ->assertSee('November 2026');
    }

    public function test_month_boundaries_and_expense_categories_are_scoped_to_selected_month_and_owner(): void
    {
        $user = $this->makeUser();
        $other = $this->makeUser('other@example.test');
        $user->expenses()->create(['category' => 'Food', 'amount' => '100.00', 'transaction_date' => '2026-11-01']);
        $user->expenses()->create(['category' => 'Food', 'amount' => '200.00', 'transaction_date' => '2026-11-30']);
        $user->expenses()->create(['category' => 'Travel', 'amount' => '50.00', 'transaction_date' => '2026-10-31']);
        $other->expenses()->create(['category' => 'Food', 'amount' => '999.00', 'transaction_date' => '2026-11-15']);

        $this->actingAs($user)->get(route('dashboard', ['month' => '2026-11']))
            ->assertOk()
            ->assertViewHas('totalExpenses', '300.00')
            ->assertViewHas('categoryBreakdown', fn ($rows) => $rows->count() === 1 && $rows->first()->total === '300.00');
    }

    public function test_comparison_handles_a_zero_previous_month_baseline(): void
    {
        $user = $this->makeUser();
        $user->income()->create(['source' => 'First salary', 'amount' => '1000.00', 'transaction_date' => '2026-11-02']);

        $this->actingAs($user)->get(route('dashboard', ['month' => '2026-11']))
            ->assertOk()
            ->assertViewHas('comparison.income.percentage', null)
            ->assertViewHas('comparison.income.hasBaseline', false);
    }

    public function test_forecast_is_the_average_of_three_complete_preceding_months(): void
    {
        $user = $this->makeUser();
        $user->income()->create(['source' => 'August', 'amount' => '3000.00', 'transaction_date' => '2026-08-10']);
        $user->income()->create(['source' => 'September', 'amount' => '6000.00', 'transaction_date' => '2026-09-10']);
        $user->income()->create(['source' => 'October', 'amount' => '9000.00', 'transaction_date' => '2026-10-10']);
        $user->expenses()->create(['category' => 'Food', 'amount' => '300.00', 'transaction_date' => '2026-08-12']);
        $user->expenses()->create(['category' => 'Food', 'amount' => '600.00', 'transaction_date' => '2026-10-12']);

        $this->actingAs($user)->get(route('dashboard', ['month' => '2026-11']))
            ->assertOk()
            ->assertViewHas('forecast.income', '6000.00')
            ->assertViewHas('forecast.expenses', '300.00')
            ->assertViewHas('forecast.balance', '5700.00')
            ->assertViewHas('forecast.savings', null)
            ->assertViewHas('forecast.budget', null)
            ->assertViewHas('forecastCoverage.income.months_with_records', 3)
            ->assertViewHas('forecastCoverage.income.level', 'full')
            ->assertViewHas('forecastCoverage.expenses.months_with_records', 2)
            ->assertViewHas('forecastCoverage.expenses.level', 'limited')
            ->assertViewHas('forecastCoverage.savings.level', 'insufficient')
            ->assertViewHas('forecastBasis', 'Aug 2026 – Oct 2026');
    }

    public function test_forecast_is_withheld_when_only_one_comparison_month_has_records_and_is_user_scoped(): void
    {
        $user = $this->makeUser();
        $other = $this->makeUser('other-forecast@example.test');
        $user->income()->create(['source' => 'Only month', 'amount' => '1000.00', 'transaction_date' => '2026-08-10']);
        $other->income()->create(['source' => 'Other September', 'amount' => '5000.00', 'transaction_date' => '2026-09-10']);
        $other->income()->create(['source' => 'Other October', 'amount' => '7000.00', 'transaction_date' => '2026-10-10']);

        $this->actingAs($user)->get(route('dashboard', ['month' => '2026-11']))
            ->assertOk()
            ->assertViewHas('forecast.income', null)
            ->assertViewHas('forecast.balance', null)
            ->assertViewHas('forecastCoverage.income.months_with_records', 1)
            ->assertViewHas('forecastCoverage.income.level', 'insufficient')
            ->assertViewHas('forecastCoverage.balance.months_with_records', 1);
    }

    public function test_two_of_three_months_produce_limited_coverage_and_keep_zero_month_in_average(): void
    {
        $user = $this->makeUser();
        $user->income()->create(['source' => 'August', 'amount' => '1000.10', 'transaction_date' => '2026-08-10']);
        $user->income()->create(['source' => 'October', 'amount' => '2000.20', 'transaction_date' => '2026-10-10']);
        $user->expenses()->create(['category' => 'Food', 'amount' => '100.10', 'transaction_date' => '2026-08-12']);
        $user->expenses()->create(['category' => 'Food', 'amount' => '200.20', 'transaction_date' => '2026-10-12']);
        $user->budgets()->create(['category' => 'Food', 'amount' => '500.10', 'budget_month' => '2026-08', 'date' => '2026-08-01']);
        $user->budgets()->create(['category' => 'Food', 'amount' => '700.20', 'budget_month' => '2026-10', 'date' => '2026-10-01']);

        $this->actingAs($user)->get(route('dashboard', ['month' => '2026-11']))
            ->assertOk()
            ->assertViewHas('forecast.income', '1000.10')
            ->assertViewHas('forecast.expenses', '100.10')
            ->assertViewHas('forecast.budget', '400.10')
            ->assertViewHas('forecast.balance', '900.00')
            ->assertViewHas('forecastCoverage.income.level', 'limited')
            ->assertViewHas('forecastCoverage.expenses.months_with_records', 2)
            ->assertViewHas('forecastCoverage.budget.months_with_records', 2)
            ->assertViewHas('forecastCoverage.balance.months_with_records', 2);
    }

    public function test_monthly_summaries_use_four_grouped_queries_for_five_months(): void
    {
        $user = $this->makeUser();
        $groupedQueries = [];

        DB::listen(function ($query) use (&$groupedQueries): void {
            $sql = strtoupper($query->sql);

            if (str_contains($sql, "TO_CHAR(TRANSACTION_DATE, 'YYYY-MM')")
                || (str_contains($sql, 'BUDGET_MONTH') && str_contains($sql, 'GROUP BY'))) {
                $groupedQueries[] = $query->sql;
            }
        });

        $this->actingAs($user)->get(route('dashboard', ['month' => '2026-11']))->assertOk();

        $this->assertCount(4, $groupedQueries, 'The current, previous and forecast month totals should use four grouped aggregate queries.');
    }

    public function test_budget_alerts_include_near_limit_and_over_budget_categories(): void
    {
        $user = $this->makeUser();
        $user->budgets()->create(['category' => 'Food', 'amount' => '1000.00', 'budget_month' => '2026-11', 'date' => '2026-11-01']);
        $user->budgets()->create(['category' => 'Transport', 'amount' => '500.00', 'budget_month' => '2026-11', 'date' => '2026-11-01']);
        $user->budgets()->create(['category' => 'Rent', 'amount' => '10000.00', 'budget_month' => '2026-11', 'date' => '2026-11-01']);
        $user->expenses()->create(['category' => 'Food', 'amount' => '800.00', 'transaction_date' => '2026-11-10']);
        $user->expenses()->create(['category' => 'Transport', 'amount' => '600.00', 'transaction_date' => '2026-11-10']);

        $this->actingAs($user)->get(route('dashboard', ['month' => '2026-11']))
            ->assertOk()
            ->assertViewHas('budgetAlerts', fn ($alerts) => $alerts->count() === 2
                && $alerts->contains(fn ($item) => $item->category === 'Food' && $item->level === 'warning')
                && $alerts->contains(fn ($item) => $item->category === 'Transport' && $item->level === 'exceeded'));
    }

    public function test_empty_dashboard_has_zero_totals_and_a_complete_daily_series(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->get(route('dashboard', ['month' => '2026-02']))
            ->assertOk()
            ->assertViewHas('totalIncome', '0.00')
            ->assertViewHas('totalExpenses', '0.00')
            ->assertViewHas('categoryBreakdown', fn ($rows) => $rows->isEmpty())
            ->assertViewHas('dailyLabels', fn ($labels) => count($labels) === 28)
            ->assertViewHas('recentActivity', fn ($activity) => $activity->isEmpty());
    }

    public function test_daily_chart_series_are_aggregated_by_day_and_scoped_to_the_selected_month_and_owner(): void
    {
        $user = $this->makeUser();
        $other = $this->makeUser('other-daily@example.test');

        $user->income()->create(['source' => 'Salary', 'amount' => '100.25', 'transaction_date' => '2026-11-05']);
        $user->income()->create(['source' => 'Bonus', 'amount' => '50.75', 'transaction_date' => '2026-11-05']);
        $user->income()->create(['source' => 'Salary', 'amount' => '900.00', 'transaction_date' => '2026-10-05']);
        $other->income()->create(['source' => 'Salary', 'amount' => '999.00', 'transaction_date' => '2026-11-05']);

        $user->expenses()->create(['category' => 'Food', 'amount' => '25.50', 'transaction_date' => '2026-11-12']);
        $user->savings()->create(['goal' => 'Emergency', 'amount' => '10.00', 'transaction_date' => '2026-11-20', 'savings_month' => '2026-11']);

        $this->actingAs($user)->get(route('dashboard', ['month' => '2026-11']))
            ->assertOk()
            ->assertViewHas('dailyIncome', function (array $series): bool {
                return count($series) === 30 && $series[4] === '151.00' && $series[5] === '0.00';
            })
            ->assertViewHas('dailyExpenses', function (array $series): bool {
                return count($series) === 30 && $series[11] === '25.50';
            })
            ->assertViewHas('dailySavings', function (array $series): bool {
                return count($series) === 30 && $series[19] === '10.00';
            });
    }

    public function test_dashboard_monetary_totals_and_forecasts_preserve_minor_units(): void
    {
        $user = $this->makeUser();
        $user->income()->create(['source' => 'First part', 'amount' => '0.10', 'transaction_date' => '2026-08-10']);
        $user->income()->create(['source' => 'Second part', 'amount' => '0.20', 'transaction_date' => '2026-08-11']);
        $user->income()->create(['source' => 'September income', 'amount' => '0.15', 'transaction_date' => '2026-09-10']);
        $user->income()->create(['source' => 'October income', 'amount' => '0.15', 'transaction_date' => '2026-10-10']);
        $user->income()->create(['source' => 'November income', 'amount' => '0.15', 'transaction_date' => '2026-11-10']);
        $user->expenses()->create(['category' => 'Food', 'amount' => '0.10', 'transaction_date' => '2026-08-12']);
        $user->expenses()->create(['category' => 'Food', 'amount' => '0.02', 'transaction_date' => '2026-10-12']);
        $user->savings()->create(['goal' => 'Emergency', 'amount' => '0.05', 'transaction_date' => '2026-08-13', 'savings_month' => '2026-08']);
        $user->savings()->create(['goal' => 'Emergency', 'amount' => '0.01', 'transaction_date' => '2026-10-13', 'savings_month' => '2026-10']);

        $this->actingAs($user)->get(route('dashboard', ['month' => '2026-11']))
            ->assertOk()
            ->assertViewHas('forecast.income', '0.20')
            ->assertViewHas('forecast.expenses', '0.04')
            ->assertViewHas('forecast.savings', '0.02')
            ->assertViewHas('forecast.balance', '0.14')
            ->assertViewHas('forecastCoverage.expenses.months_with_records', 2)
            ->assertViewHas('forecastCoverage.savings.months_with_records', 2)
            ->assertViewHas('comparison.income.difference', '0.00')
            ->assertViewHas('comparison.income.percentage', 0.0);
    }

    public function test_daily_series_and_category_breakdown_use_bounded_grouped_queries(): void
    {
        $user = $this->makeUser();
        $groupedDailyQueries = [];
        $categoryQueries = [];

        DB::listen(function ($query) use (&$groupedDailyQueries, &$categoryQueries): void {
            $sql = strtoupper($query->sql);

            if (str_contains($sql, 'EXTRACT(DAY FROM TRANSACTION_DATE)')
                && str_contains($sql, 'GROUP BY')) {
                $groupedDailyQueries[] = $query->sql;
            }

            if (str_contains($sql, 'CATEGORY, SUM(REPORTING_AMOUNT) AS TOTAL')
                && str_contains($sql, 'GROUP BY')) {
                $categoryQueries[] = $query->sql;
            }
        });

        $this->actingAs($user)->get(route('dashboard', ['month' => '2026-11']))->assertOk();

        $this->assertCount(1, $groupedDailyQueries, 'Income, expense and savings charts should share one grouped UNION ALL aggregate query.');
        $this->assertCount(1, $categoryQueries, 'The selected-month expense category breakdown should use one grouped aggregate.');
    }

    public function test_recent_activity_uses_one_union_query_and_returns_the_latest_eight_owned_records(): void
    {
        $user = $this->makeUser();
        $other = $this->makeUser('other-activity@example.test');

        $user->income()->create(['source' => 'Salary', 'amount' => '1000.00', 'transaction_date' => '2026-11-01']);
        $user->expenses()->create(['category' => 'Food', 'amount' => '100.00', 'transaction_date' => '2026-11-02']);
        $user->savings()->create(['goal' => 'Emergency', 'amount' => '50.00', 'transaction_date' => '2026-11-03', 'savings_month' => '2026-11']);
        $other->income()->create(['source' => 'Private salary', 'amount' => '9999.00', 'transaction_date' => '2026-11-04']);

        for ($day = 4; $day <= 10; $day++) {
            $user->expenses()->create([
                'category' => 'Daily expense '.$day,
                'amount' => '10.00',
                'transaction_date' => sprintf('2026-11-%02d', $day),
            ]);
        }

        $activityQueries = [];
        DB::listen(function ($query) use (&$activityQueries): void {
            if (str_contains(strtoupper($query->sql), 'UNION ALL')
                && str_contains(strtoupper($query->sql), 'RECENT_ACTIVITY')) {
                $activityQueries[] = $query->sql;
            }
        });

        $this->actingAs($user)->get(route('dashboard', ['month' => '2026-11']))
            ->assertOk()
            ->assertViewHas('recentActivity', function ($activity): bool {
                return $activity->count() === 8
                    && $activity->first()['label'] === 'Daily expense 10'
                    && $activity->last()['label'] === 'Emergency'
                    && $activity->contains(fn (array $item): bool => $item['label'] === 'Private salary') === false
                    && $activity->every(fn (array $item): bool => $item['date'] instanceof CarbonImmutable);
            });

        $this->assertCount(1, $activityQueries, 'Recent activity should be fetched using one bounded UNION ALL query.');
        $this->assertStringNotContainsString('Private salary', $activityQueries[0]);
    }

    public function test_dashboard_budget_alerts_use_exact_minor_unit_boundaries(): void
    {
        $user = $this->makeUser();
        $user->budgets()->create([
            'category' => 'Food',
            'amount' => '100.00',
            'budget_month' => '2026-11',
            'date' => '2026-11-01',
        ]);
        $user->expenses()->create(['category' => 'Food', 'amount' => '79.99', 'transaction_date' => '2026-11-10']);

        $this->actingAs($user)->get(route('dashboard', ['month' => '2026-11']))
            ->assertOk()
            ->assertViewHas('budgetAlerts', fn ($alerts) => $alerts->isEmpty());

        $user->expenses()->create(['category' => 'Food', 'amount' => '0.01', 'transaction_date' => '2026-11-11']);
        $this->actingAs($user)->get(route('dashboard', ['month' => '2026-11']))
            ->assertOk()
            ->assertViewHas('budgetAlerts', fn ($alerts) => $alerts->count() === 1 && $alerts->first()->level === 'warning');

        $user->expenses()->create(['category' => 'Food', 'amount' => '20.00', 'transaction_date' => '2026-11-12']);
        $this->actingAs($user)->get(route('dashboard', ['month' => '2026-11']))
            ->assertOk()
            ->assertViewHas('budgetAlerts', fn ($alerts) => $alerts->count() === 1 && $alerts->first()->spent === '100.00' && $alerts->first()->level === 'warning');

        $user->expenses()->create(['category' => 'Food', 'amount' => '0.01', 'transaction_date' => '2026-11-13']);
        $this->actingAs($user)->get(route('dashboard', ['month' => '2026-11']))
            ->assertOk()
            ->assertViewHas('budgetAlerts', fn ($alerts) => $alerts->count() === 1 && $alerts->first()->spent === '100.01' && $alerts->first()->level === 'exceeded');
    }

    public function test_recent_activity_and_daily_and_category_aggregates_preserve_decimal_strings(): void
    {
        $user = $this->makeUser();
        $user->income()->create(['source' => 'Part one', 'amount' => '0.10', 'transaction_date' => '2026-11-05']);
        $user->income()->create(['source' => 'Part two', 'amount' => '0.20', 'transaction_date' => '2026-11-05']);
        $user->expenses()->create(['category' => 'Food', 'amount' => '0.10', 'transaction_date' => '2026-11-06']);
        $user->expenses()->create(['category' => 'Food', 'amount' => '0.20', 'transaction_date' => '2026-11-06']);

        $this->actingAs($user)->get(route('dashboard', ['month' => '2026-11']))
            ->assertOk()
            ->assertViewHas('dailyIncome', fn (array $series) => $series[4] === '0.30')
            ->assertViewHas('dailyExpenses', fn (array $series) => $series[5] === '0.30')
            ->assertViewHas('categoryBreakdown', fn ($rows) => $rows->first()->total === '0.30')
            ->assertViewHas('recentActivity', fn ($activity) => $activity->first()['amount'] === '0.20');
    }

    private function makeUser(string $email = 'dashboard@example.test'): User
    {
        static $counter = 0;
        $counter++;

        return User::create([
            'fullname' => 'Dashboard Owner',
            'email' => $counter === 1 ? $email : str_replace('@', $counter.'@', $email),
            'password' => 'StrongPassword123',
        ]);
    }
}

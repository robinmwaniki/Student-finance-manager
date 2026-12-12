<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ExpenseAnomalyService;
use App\Services\FinancialInsightsService;
use App\Services\RecurringCashFlowProjectionService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReportingCurrencyDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_dashboard_insights_and_anomaly_checks_ignore_rows_in_another_reporting_currency(): void
    {
        Carbon::setTestNow('2026-12-12 12:00:00');
        $user = $this->makeUser();

        $income = $user->income()->create([
            'source' => 'KES salary',
            'amount' => '1000.00',
            'transaction_date' => '2026-11-05',
        ]);
        $foreignIncome = $user->income()->create([
            'source' => 'Foreign income',
            'amount' => '9999.00',
            'transaction_date' => '2026-11-06',
        ]);
        DB::table('income')->where('id', $foreignIncome->id)->update([
            'base_currency' => 'USD',
            'reporting_amount' => '9999.00',
        ]);

        $expense = $user->expenses()->create([
            'category' => 'Food',
            'amount' => '100.00',
            'transaction_date' => '2026-11-10',
        ]);
        foreach ([
            ['2026-08-10', '1000.00'],
            ['2026-09-10', '1000.00'],
            ['2026-11-11', '2500.00'],
            ['2026-11-11', '2500.00'],
        ] as [$date, $amount]) {
            $foreignExpense = $user->expenses()->create([
                'category' => 'Travel',
                'amount' => $amount,
                'transaction_date' => $date,
                'tag' => 'Foreign duplicate candidate',
            ]);
            DB::table('expenses')->where('id', $foreignExpense->id)->update([
                'base_currency' => 'USD',
                'reporting_amount' => $amount,
            ]);
        }

        $saving = $user->savings()->create([
            'goal' => 'Emergency',
            'amount' => '50.00',
            'transaction_date' => '2026-11-12',
            'savings_month' => '2026-11',
        ]);
        $foreignSaving = $user->savings()->create([
            'goal' => 'Foreign goal',
            'amount' => '888.00',
            'transaction_date' => '2026-11-13',
            'savings_month' => '2026-11',
        ]);
        DB::table('savings')->where('id', $foreignSaving->id)->update([
            'base_currency' => 'USD',
            'reporting_amount' => '888.00',
        ]);

        $this->actingAs($user)->get(route('dashboard', ['month' => '2026-11']))
            ->assertOk()
            ->assertViewHas('reportingCurrency', 'KES')
            ->assertViewHas('totalIncome', '1000.00')
            ->assertViewHas('totalExpenses', '100.00')
            ->assertViewHas('totalSavings', '50.00')
            ->assertViewHas('categoryBreakdown', fn ($rows) => $rows->count() === 1
                && $rows->first()->category === 'Food'
                && $rows->first()->total === '100.00')
            ->assertViewHas('recentActivity', fn ($rows) => $rows->count() === 3
                && $rows->every(fn (array $row): bool => ! str_contains($row['label'], 'Foreign')));

        $insights = app(FinancialInsightsService::class)->forUser($user, '2026-11');
        $this->assertSame('KES', $insights['currency']);
        $this->assertSame('1000.00', $insights['income']);
        $this->assertSame('100.00', $insights['expenses']);
        $this->assertSame('50.00', $insights['savings']);
        $this->assertSame(['Food'], array_column($insights['top_categories'], 'category'));

        $anomalies = app(ExpenseAnomalyService::class)->forMonth($user, '2026-11');
        $this->assertSame([], $anomalies['signals']);
    }

    public function test_recurring_projection_only_includes_schedules_matching_the_reporting_currency(): void
    {
        Carbon::setTestNow('2026-12-12 12:00:00');
        $user = $this->makeUser();

        $kesSchedule = $user->recurringTransactions()->create([
            'label' => 'KES rent',
            'type' => 'expense',
            'category' => 'Housing',
            'amount' => '100.00',
            'frequency' => 'monthly',
            'next_due' => '2027-01-05',
            'day_of_month' => 5,
            'status' => 'active',
            'active' => true,
        ]);
        $foreignSchedule = $user->recurringTransactions()->create([
            'label' => 'Foreign rent',
            'type' => 'expense',
            'category' => 'Housing',
            'amount' => '999.00',
            'frequency' => 'monthly',
            'next_due' => '2027-01-05',
            'day_of_month' => 5,
            'status' => 'active',
            'active' => true,
        ]);
        DB::table('recurring_transactions')->where('id', $foreignSchedule->id)->update([
            'base_currency' => 'USD',
        ]);

        $projection = app(RecurringCashFlowProjectionService::class)->forMonth(
            $user,
            CarbonImmutable::parse('2027-01-01'),
        );

        $this->assertSame('KES', $projection['currency']);
        $this->assertSame(1, $projection['schedule_count']);
        $this->assertSame(1, $projection['occurrence_count']);
        $this->assertSame('100.00', $projection['expenses']);
        $this->assertSame('KES rent', $projection['items'][0]['label']);
        $this->assertSame('KES', $kesSchedule->fresh()->base_currency);
    }

    public function test_non_kes_recurring_schedule_creation_is_rejected_until_conversion_is_supported(): void
    {
        $user = $this->makeUser();

        $this->expectException(DomainException::class);
        $user->recurringTransactions()->create([
            'type' => 'expense',
            'category' => 'Housing',
            'amount' => '100.00',
            'frequency' => 'monthly',
            'next_due' => '2027-01-05',
            'base_currency' => 'USD',
            'status' => 'active',
            'active' => true,
        ]);
    }

    private function makeUser(): User
    {
        return User::create([
            'fullname' => 'Reporting Currency Owner',
            'email' => 'reporting-dashboard@example.test',
            'password' => 'StrongPassword123',
        ]);
    }
}

<?php

namespace Tests\Feature;

use App\Models\RecurringTransaction;
use App\Models\User;
use App\Services\RecurringCashFlowProjectionService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RecurringCashFlowProjectionTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_daily_weekly_and_monthly_schedules_project_into_the_target_month_without_cross_user_data(): void
    {
        $user = $this->makeUser();
        $other = $this->makeUser('other-recurring@example.test');

        $daily = $user->recurringTransactions()->create([
            'label' => 'Daily commute',
            'type' => 'expense',
            'category' => 'Transport',
            'amount' => '100.00',
            'frequency' => 'daily',
            'next_due' => '2026-10-31',
            'status' => 'active',
            'active' => true,
        ]);
        $weekly = $user->recurringTransactions()->create([
            'label' => 'Weekly allowance',
            'type' => 'income',
            'amount' => '200.00',
            'frequency' => 'weekly',
            'next_due' => '2026-10-29',
            'status' => 'active',
            'active' => true,
        ]);
        $monthly = $user->recurringTransactions()->create([
            'label' => 'Monthly rent',
            'type' => 'expense',
            'category' => 'Housing',
            'amount' => '500.00',
            'frequency' => 'monthly',
            'next_due' => '2026-10-31',
            'day_of_month' => 31,
            'status' => 'active',
            'active' => true,
        ]);
        $other->recurringTransactions()->create([
            'label' => "Other user's income",
            'type' => 'income',
            'amount' => '9999.00',
            'frequency' => 'daily',
            'next_due' => '2026-11-01',
            'status' => 'active',
            'active' => true,
        ]);

        $result = app(RecurringCashFlowProjectionService::class)->forMonth(
            $user,
            CarbonImmutable::parse('2026-11-01', 'Africa/Nairobi'),
            CarbonImmutable::parse('2026-10-15', 'Africa/Nairobi'),
        );

        $this->assertTrue($result['available']);
        $this->assertSame('800.00', $result['income']);
        $this->assertSame('3500.00', $result['expenses']);
        $this->assertSame('-2700.00', $result['net']);
        $this->assertFalse($result['net_is_non_negative']);
        $this->assertSame(3, $result['schedule_count']);
        $this->assertSame(35, $result['occurrence_count']);
        $this->assertSame('2026-11-30', collect($result['items'])->firstWhere('label', 'Monthly rent')['first_due']);
        $this->assertSame('2026-11-30', collect($result['items'])->firstWhere('label', 'Monthly rent')['last_due']);
        $this->assertDatabaseHas('recurring_transactions', ['id' => $daily->id, 'next_due' => '2026-10-31']);
        $this->assertDatabaseHas('recurring_transactions', ['id' => $weekly->id, 'next_due' => '2026-10-29']);
        $this->assertDatabaseHas('recurring_transactions', ['id' => $monthly->id, 'next_due' => '2026-10-31']);
        $this->assertDatabaseCount('income', 0);
        $this->assertDatabaseCount('expenses', 0);
        $this->assertDatabaseCount('recurring_log', 0);
    }

    public function test_current_month_projection_excludes_occurrences_before_today(): void
    {
        $user = $this->makeUser();
        $user->recurringTransactions()->create([
            'label' => 'Daily fare',
            'type' => 'expense',
            'category' => 'Transport',
            'amount' => '100.00',
            'frequency' => 'daily',
            'next_due' => '2026-11-01',
            'status' => 'active',
            'active' => true,
        ]);
        $user->recurringTransactions()->create([
            'label' => 'Weekly income',
            'type' => 'income',
            'amount' => '200.00',
            'frequency' => 'weekly',
            'next_due' => '2026-11-05',
            'status' => 'active',
            'active' => true,
        ]);
        $user->recurringTransactions()->create([
            'label' => 'Month end rent',
            'type' => 'expense',
            'category' => 'Housing',
            'amount' => '500.00',
            'frequency' => 'monthly',
            'next_due' => '2026-10-31',
            'day_of_month' => 31,
            'status' => 'active',
            'active' => true,
        ]);
        $user->recurringTransactions()->create([
            'label' => 'Past monthly payment',
            'type' => 'expense',
            'category' => 'Bills',
            'amount' => '999.00',
            'frequency' => 'monthly',
            'next_due' => '2026-11-10',
            'day_of_month' => 10,
            'status' => 'active',
            'active' => true,
        ]);

        $result = app(RecurringCashFlowProjectionService::class)->forMonth(
            $user,
            CarbonImmutable::parse('2026-11-01', 'Africa/Nairobi'),
            CarbonImmutable::parse('2026-11-15', 'Africa/Nairobi'),
        );

        $this->assertSame('400.00', $result['income']);
        $this->assertSame('2100.00', $result['expenses']);
        $this->assertSame(19, $result['occurrence_count']);
        $this->assertSame('2026-11-30', collect($result['items'])->firstWhere('label', 'Month end rent')['first_due']);
        $this->assertStringContainsString('15 Nov 2026', $result['note']);
    }

    public function test_monthly_day_31_clamps_to_february_leap_day(): void
    {
        $user = $this->makeUser();
        $user->recurringTransactions()->create([
            'label' => 'Month end',
            'type' => 'expense',
            'category' => 'Bills',
            'amount' => '250.00',
            'frequency' => 'monthly',
            'next_due' => '2026-01-31',
            'day_of_month' => 31,
            'status' => 'active',
            'active' => true,
        ]);

        $result = app(RecurringCashFlowProjectionService::class)->forMonth(
            $user,
            CarbonImmutable::parse('2028-02-01', 'Africa/Nairobi'),
            CarbonImmutable::parse('2028-01-10', 'Africa/Nairobi'),
        );

        $this->assertSame('250.00', $result['expenses']);
        $this->assertSame('2028-02-29', $result['items'][0]['first_due']);
    }

    public function test_paused_inactive_and_out_of_month_schedules_are_excluded(): void
    {
        $user = $this->makeUser();

        foreach ([
            ['label' => 'Paused', 'status' => 'paused', 'active' => true, 'next_due' => '2026-11-01'],
            ['label' => 'Inactive', 'status' => 'active', 'active' => false, 'next_due' => '2026-11-01'],
            ['label' => 'Future beyond month', 'status' => 'active', 'active' => true, 'next_due' => '2026-12-01'],
        ] as $schedule) {
            $user->recurringTransactions()->create([
                ...$schedule,
                'type' => 'expense',
                'category' => 'Bills',
                'amount' => '100.00',
                'frequency' => 'monthly',
                'day_of_month' => 1,
            ]);
        }

        $result = app(RecurringCashFlowProjectionService::class)->forMonth(
            $user,
            CarbonImmutable::parse('2026-11-01', 'Africa/Nairobi'),
            CarbonImmutable::parse('2026-10-15', 'Africa/Nairobi'),
        );

        $this->assertSame('0.00', $result['expenses']);
        $this->assertSame(0, $result['schedule_count']);
        $this->assertSame([], $result['items']);
    }

    public function test_historical_forecast_month_is_unavailable(): void
    {
        $user = $this->makeUser();

        $result = app(RecurringCashFlowProjectionService::class)->forMonth(
            $user,
            CarbonImmutable::parse('2026-11-01', 'Africa/Nairobi'),
            CarbonImmutable::parse('2026-12-03', 'Africa/Nairobi'),
        );

        $this->assertFalse($result['available']);
        $this->assertStringContainsString('past', $result['note']);
    }

    public function test_more_than_five_hundred_schedules_is_disclosed_as_partial(): void
    {
        $user = $this->makeUser();
        $rows = [];
        for ($index = 1; $index <= 501; $index++) {
            $rows[] = [
                'user_id' => $user->id,
                'label' => 'Daily schedule '.$index,
                'type' => 'expense',
                'category' => 'Transport',
                'amount' => '1.00',
                'frequency' => 'daily',
                'next_due' => '2026-11-01',
                'status' => 'active',
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }
        RecurringTransaction::insert($rows);

        $result = app(RecurringCashFlowProjectionService::class)->forMonth(
            $user,
            CarbonImmutable::parse('2026-11-01', 'Africa/Nairobi'),
            CarbonImmutable::parse('2026-10-15', 'Africa/Nairobi'),
        );

        $this->assertTrue($result['truncated']);
        $this->assertSame(500, $result['schedule_count']);
        $this->assertSame('15000.00', $result['expenses']);
        $this->assertStringContainsString('partial', $result['note']);
        $this->assertDatabaseCount('income', 0);
        $this->assertDatabaseCount('expenses', 0);
    }

    public function test_dashboard_shows_recurring_projection_separately_without_processing_schedules(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-03 12:00:00', 'Africa/Nairobi'));
        $user = $this->makeUser();
        $schedule = $user->recurringTransactions()->create([
            'label' => 'January rent',
            'type' => 'expense',
            'category' => 'Housing',
            'amount' => '12000.00',
            'frequency' => 'monthly',
            'next_due' => '2027-01-01',
            'day_of_month' => 1,
            'status' => 'active',
            'active' => true,
        ]);

        $this->actingAs($user)->get(route('dashboard', ['month' => '2026-12']))
            ->assertOk()
            ->assertSee('Recurring schedule projection · January 2027')
            ->assertSee('January rent')
            ->assertSee('KES 12000.00')
            ->assertViewHas('recurringProjection.available', true);

        $this->assertDatabaseHas('recurring_transactions', ['id' => $schedule->id, 'next_due' => '2027-01-01']);
        $this->assertDatabaseCount('income', 0);
        $this->assertDatabaseCount('expenses', 0);
        $this->assertDatabaseCount('recurring_log', 0);
    }

    private function makeUser(string $email = 'recurring-projection@example.test'): User
    {
        static $counter = 0;
        $counter++;

        return User::create([
            'fullname' => 'Recurring Projection Owner',
            'email' => $counter === 1 ? $email : str_replace('@', $counter.'@', $email),
            'password' => 'StrongPassword123',
        ]);
    }
}

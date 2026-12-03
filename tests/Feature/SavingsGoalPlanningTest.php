<?php

namespace Tests\Feature;

use App\Models\SavingsGoal;
use App\Models\User;
use App\Services\SavingsGoalPlanningService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SavingsGoalPlanningTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_daily_weekly_and_thirty_day_paces_cover_the_remaining_fractional_target(): void
    {
        $goal = new SavingsGoal([
            'target_amount' => '1000.00',
            'current_amount' => '250.25',
            'due_date' => '2026-12-10',
        ]);

        $plan = app(SavingsGoalPlanningService::class)->forGoal(
            $goal,
            CarbonImmutable::parse('2026-12-01', 'Africa/Nairobi'),
        );

        $this->assertSame('active', $plan['status']);
        $this->assertSame('749.75', $plan['remaining']);
        $this->assertSame(10, $plan['days_remaining']);
        $this->assertSame('74.98', $plan['daily']);
        $this->assertSame('374.88', $plan['weekly']);
        $this->assertSame('749.75', $plan['monthly']);

        $remaining = Money::toMinorUnits($plan['remaining']);
        $this->assertGreaterThanOrEqual($remaining, Money::toMinorUnits($plan['daily']) * $plan['days_remaining']);
        $this->assertGreaterThanOrEqual($remaining, Money::toMinorUnits($plan['weekly']) * 2);
        $this->assertGreaterThanOrEqual($remaining, Money::toMinorUnits($plan['monthly']));
    }

    public function test_due_today_uses_one_inclusive_day_without_dividing_by_zero(): void
    {
        $goal = new SavingsGoal([
            'target_amount' => '200.00',
            'current_amount' => '100.00',
            'due_date' => '2026-12-01',
        ]);

        $plan = app(SavingsGoalPlanningService::class)->forGoal(
            $goal,
            CarbonImmutable::parse('2026-12-01', 'Africa/Nairobi'),
        );

        $this->assertSame('active', $plan['status']);
        $this->assertSame(1, $plan['days_remaining']);
        $this->assertSame('100.00', $plan['daily']);
        $this->assertSame('100.00', $plan['weekly']);
        $this->assertSame('100.00', $plan['monthly']);
    }

    public function test_contribution_pace_handles_month_and_year_boundary(): void
    {
        $goal = new SavingsGoal([
            'target_amount' => '10.00',
            'current_amount' => '0.00',
            'due_date' => '2027-01-01',
        ]);

        $plan = app(SavingsGoalPlanningService::class)->forGoal(
            $goal,
            CarbonImmutable::parse('2026-12-31', 'Africa/Nairobi'),
        );

        $this->assertSame(2, $plan['days_remaining']);
        $this->assertSame('5.00', $plan['daily']);
        $this->assertSame('10.00', $plan['weekly']);
        $this->assertSame('10.00', $plan['monthly']);
    }

    public function test_completed_and_overdue_goals_have_explicit_non_pacing_states(): void
    {
        $service = app(SavingsGoalPlanningService::class);
        $today = CarbonImmutable::parse('2026-12-01', 'Africa/Nairobi');

        $completed = $service->forGoal(new SavingsGoal([
            'target_amount' => '100.00',
            'current_amount' => '125.00',
            'due_date' => '2026-11-30',
        ]), $today);

        $overdue = $service->forGoal(new SavingsGoal([
            'target_amount' => '100.00',
            'current_amount' => '50.00',
            'due_date' => '2026-11-30',
        ]), $today);

        $this->assertSame('target_reached', $completed['status']);
        $this->assertSame('0.00', $completed['remaining']);
        $this->assertNull($completed['daily']);
        $this->assertSame('overdue', $overdue['status']);
        $this->assertSame('50.00', $overdue['remaining']);
        $this->assertNull($overdue['weekly']);
    }

    public function test_missing_target_and_missing_due_date_are_not_given_a_fake_pace(): void
    {
        $service = app(SavingsGoalPlanningService::class);
        $today = CarbonImmutable::parse('2026-12-01', 'Africa/Nairobi');

        $missingTarget = $service->forGoal(new SavingsGoal([
            'current_amount' => '10.00',
            'due_date' => '2026-12-31',
        ]), $today);
        $missingDueDate = $service->forGoal(new SavingsGoal([
            'target_amount' => '100.00',
            'current_amount' => '25.00',
        ]), $today);

        $this->assertSame('missing_target', $missingTarget['status']);
        $this->assertSame('missing_due_date', $missingDueDate['status']);
        $this->assertSame('75.00', $missingDueDate['remaining']);
        $this->assertNull($missingDueDate['daily']);
    }

    public function test_savings_page_shows_only_the_signed_in_users_plans_without_mutating_the_ledger(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 12:00:00', 'Africa/Nairobi'));
        $owner = $this->makeUser('owner@example.test');
        $viewer = $this->makeUser('viewer@example.test');
        $ownerGoal = $owner->savingsGoals()->create([
            'title' => 'Owner private goal',
            'target_amount' => '1000.00',
            'current_amount' => '100.00',
            'due_date' => '2026-12-10',
        ]);
        $viewerGoal = $viewer->savingsGoals()->create([
            'title' => 'Viewer laptop',
            'target_amount' => '500.00',
            'current_amount' => '100.00',
            'due_date' => '2026-12-10',
        ]);

        $this->actingAs($viewer)->get(route('savings.index', ['month' => '2026-12']))
            ->assertOk()
            ->assertSee('Viewer laptop')
            ->assertSee('Contribution pace estimate')
            ->assertDontSee('Owner private goal')
            ->assertViewHas('goalPlans', fn (array $plans): bool => array_keys($plans) === [$viewerGoal->id]);

        $this->assertDatabaseCount('savings', 0);
        $this->assertDatabaseHas('savings_goals', ['id' => $ownerGoal->id, 'current_amount' => '100.00']);
        $this->assertDatabaseHas('savings_goals', ['id' => $viewerGoal->id, 'current_amount' => '100.00']);
    }

    private function makeUser(string $email): User
    {
        return User::create([
            'fullname' => 'Savings Planning Owner',
            'email' => $email,
            'password' => 'StrongPassword123',
        ]);
    }
}

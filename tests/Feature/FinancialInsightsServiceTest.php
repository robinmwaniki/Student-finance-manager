<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\FinancialInsightsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FinancialInsightsServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_insights_are_calculated_from_the_authenticated_users_records_only(): void
    {
        $user = $this->makeUser('insights@example.test');
        $other = $this->makeUser('other-insights@example.test');
        $today = now()->toDateString();

        $user->income()->create(['source' => 'Salary', 'amount' => '10000.00', 'transaction_date' => $today]);
        $user->expenses()->create(['category' => 'Transport', 'amount' => '2000.00', 'transaction_date' => $today]);
        $other->income()->create(['source' => 'Other', 'amount' => '90000.00', 'transaction_date' => $today]);
        $other->expenses()->create(['category' => 'Private', 'amount' => '80000.00', 'transaction_date' => $today]);

        $result = app(FinancialInsightsService::class)->forUser($user);

        $this->assertSame('10000.00', $result['income']);
        $this->assertSame('2000.00', $result['expenses']);
        $this->assertSame('8000.00', $result['net']);
        $this->assertSame('Transport', $result['top_categories'][0]['category']);
        $this->assertSame('2000.00', $result['top_categories'][0]['amount']);
        $this->assertNotContains('Private', array_column($result['top_categories'], 'category'));
    }

    public function test_insights_preserve_minor_units_for_fractional_transactions_and_category_shares(): void
    {
        $user = $this->makeUser('fractional-insights@example.test');
        $today = now()->toDateString();
        $user->income()->create(['source' => 'Part one', 'amount' => '0.10', 'transaction_date' => $today]);
        $user->income()->create(['source' => 'Part two', 'amount' => '0.20', 'transaction_date' => $today]);
        $user->expenses()->create(['category' => 'Food', 'amount' => '0.10', 'transaction_date' => $today]);
        $user->expenses()->create(['category' => 'Food', 'amount' => '0.20', 'transaction_date' => $today]);
        $user->savings()->create(['goal' => 'Emergency', 'amount' => '0.05', 'transaction_date' => $today, 'savings_month' => now()->format('Y-m')]);

        $result = app(FinancialInsightsService::class)->forUser($user);

        $this->assertSame('0.30', $result['income']);
        $this->assertSame('0.30', $result['expenses']);
        $this->assertSame('0.05', $result['savings']);
        $this->assertSame('-0.05', $result['net']);
        $this->assertSame('0.30', $result['top_categories'][0]['amount']);
        $this->assertSame(100.0, $result['top_categories'][0]['share']);
    }

    public function test_insights_offer_an_optional_savings_target_when_there_is_room(): void
    {
        $user = $this->makeUser('savings-insights@example.test');
        $today = now()->toDateString();
        $user->income()->create(['source' => 'Income', 'amount' => '10000.00', 'transaction_date' => $today]);
        $user->expenses()->create(['category' => 'Food', 'amount' => '3000.00', 'transaction_date' => $today]);
        $user->savings()->create(['goal' => 'Emergency', 'amount' => '100.00', 'transaction_date' => $today, 'savings_month' => now()->format('Y-m')]);

        $result = app(FinancialInsightsService::class)->forUser($user);

        $this->assertSame('10000.00', $result['income']);
        $this->assertSame('3000.00', $result['expenses']);
        $this->assertStringContainsString('optional target', implode(' ', array_column($result['recommendations'], 'detail')));
        $this->assertStringContainsString('KES 500.00', implode(' ', array_column($result['recommendations'], 'detail')));
    }

    public function test_zero_income_and_empty_history_do_not_divide_by_zero(): void
    {
        $user = $this->makeUser('empty-insights@example.test');
        $result = app(FinancialInsightsService::class)->forUser($user);

        $this->assertSame('0.00', $result['income']);
        $this->assertSame('0.00', $result['expenses']);
        $this->assertSame('0.00', $result['savings']);
        $this->assertSame('0.00', $result['net']);
        $this->assertSame([], $result['top_categories']);
        $this->assertNotEmpty($result['recommendations']);
    }

    public function test_budget_recommendations_use_exact_minor_unit_thresholds(): void
    {
        $user = $this->makeUser('budget-insights@example.test');
        $today = now()->toDateString();
        $user->budgets()->create([
            'category' => 'Food',
            'amount' => '100.00',
            'budget_month' => now()->format('Y-m'),
            'date' => now()->startOfMonth()->toDateString(),
        ]);
        $user->expenses()->create(['category' => 'Food', 'amount' => '79.99', 'transaction_date' => $today]);

        $below = app(FinancialInsightsService::class)->forUser($user);
        $this->assertNotContains('Food budget is nearly used', array_column($below['recommendations'], 'title'));

        $user->expenses()->create(['category' => 'Food', 'amount' => '0.01', 'transaction_date' => $today]);
        $atThreshold = app(FinancialInsightsService::class)->forUser($user);
        $this->assertContains('Food budget is nearly used', array_column($atThreshold['recommendations'], 'title'));
    }

    private function makeUser(string $email): User
    {
        return User::create([
            'fullname' => 'Finance Insights Test',
            'email' => $email,
            'password' => 'StrongPassword123',
        ]);
    }
}

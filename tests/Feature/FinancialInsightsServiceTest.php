<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\FinancialInsightsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

    public function test_insights_partition_mixed_currency_records_by_reporting_currency(): void
    {
        $user = $this->makeUser('mixed-currency-insights@example.test');
        $today = now()->toDateString();
        $timestamp = now();

        DB::table('income')->insert([
            [
                'user_id' => $user->id,
                'source' => 'USD contract',
                'amount' => '500.00',
                'reporting_amount' => '50.00',
                'base_currency' => 'USD',
                'transaction_date' => $today,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ],
            [
                'user_id' => $user->id,
                'source' => 'KES salary',
                'amount' => '1000.00',
                'reporting_amount' => '800.00',
                'base_currency' => 'KES',
                'transaction_date' => $today,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ],
        ]);
        DB::table('expenses')->insert([
            [
                'user_id' => $user->id,
                'category' => 'USD food',
                'amount' => '300.00',
                'reporting_amount' => '20.00',
                'base_currency' => 'USD',
                'transaction_date' => $today,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ],
            [
                'user_id' => $user->id,
                'category' => 'KES transport',
                'amount' => '100.00',
                'reporting_amount' => '30.00',
                'base_currency' => 'KES',
                'transaction_date' => $today,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ],
        ]);
        DB::table('savings')->insert([
            [
                'user_id' => $user->id,
                'goal' => 'USD reserve',
                'amount' => '100.00',
                'reporting_amount' => '10.00',
                'base_currency' => 'USD',
                'transaction_date' => $today,
                'savings_month' => now()->format('Y-m'),
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ],
            [
                'user_id' => $user->id,
                'goal' => 'KES reserve',
                'amount' => '200.00',
                'reporting_amount' => '40.00',
                'base_currency' => 'KES',
                'transaction_date' => $today,
                'savings_month' => now()->format('Y-m'),
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ],
        ]);
        DB::table('budgets')->insert([
            [
                'user_id' => $user->id,
                'category' => 'USD food',
                'amount' => '80.00',
                'base_currency' => 'USD',
                'budget_month' => now()->format('Y-m'),
                'date' => now()->startOfMonth()->toDateString(),
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ],
            [
                'user_id' => $user->id,
                'category' => 'KES transport',
                'amount' => '400.00',
                'base_currency' => 'KES',
                'budget_month' => now()->format('Y-m'),
                'date' => now()->startOfMonth()->toDateString(),
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ],
        ]);

        $user->forceFill(['base_currency' => 'USD'])->save();
        $result = app(FinancialInsightsService::class)->forUser($user);

        $this->assertSame('USD', $result['currency']);
        $this->assertSame('50.00', $result['income']);
        $this->assertSame('20.00', $result['expenses']);
        $this->assertSame('10.00', $result['savings']);
        $this->assertSame('20.00', $result['net']);
        $this->assertSame('USD food', $result['top_categories'][0]['category']);
        $this->assertSame('20.00', $result['top_categories'][0]['amount']);
        $this->assertSame(1, $result['coverage']['income_records']);
        $this->assertSame(1, $result['coverage']['expense_records']);
        $this->assertSame(1, $result['coverage']['savings_records']);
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

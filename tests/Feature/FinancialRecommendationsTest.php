<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\FinancialInsightsService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FinancialRecommendationsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_recommendations_use_selected_period_and_disclose_record_coverage(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 12:00:00', 'Africa/Nairobi'));
        $user = $this->makeUser();

        foreach (['2026-12-05', '2026-12-12'] as $date) {
            $user->income()->create(['source' => 'Salary', 'amount' => '1000.00', 'transaction_date' => $date]);
        }
        $user->expenses()->create(['category' => 'Food', 'amount' => '900.00', 'transaction_date' => '2026-12-06']);
        $user->expenses()->create(['category' => 'Food', 'amount' => '900.00', 'transaction_date' => '2026-12-12']);
        $user->savings()->create(['goal' => 'Emergency', 'amount' => '10.00', 'transaction_date' => '2026-12-08', 'savings_month' => '2026-12']);
        $user->expenses()->create(['category' => 'Food', 'amount' => '100.00', 'transaction_date' => '2026-11-05']);
        $user->expenses()->create(['category' => 'Food', 'amount' => '100.00', 'transaction_date' => '2026-11-12']);
        $user->budgets()->create(['category' => 'Food', 'amount' => '1000.00', 'budget_month' => '2026-12', 'date' => '2026-12-01']);

        $result = app(FinancialInsightsService::class)->forUser($user, '2026-12');

        $titles = collect($result['recommendations'])->pluck('title');
        $this->assertTrue($result['available']);
        $this->assertSame('2026-12-15', $result['period_end']);
        $this->assertSame('2026-11-01', $result['comparison_period_start']);
        $this->assertSame('2026-11-15', $result['comparison_period_end']);
        $this->assertSame('2000.00', $result['income']);
        $this->assertSame('1800.00', $result['expenses']);
        $this->assertSame(2, $result['coverage']['income_records']);
        $this->assertSame(2, $result['coverage']['expense_records']);
        $this->assertSame(1, $result['coverage']['savings_records']);
        $this->assertSame(2, $result['coverage']['previous_expense_records']);
        $this->assertSame(1, $result['coverage']['budget_records']);
        $this->assertTrue($titles->contains('Protect room in your budget'));
        $this->assertTrue($titles->contains('Expenses have increased'));
        $this->assertTrue($titles->contains('Review the Food budget'));
        $this->assertTrue($titles->contains('Consider a small savings target'));
        $recommendations = collect($result['recommendations'])->keyBy('title');
        $this->assertStringContainsString('80% review threshold', $recommendations['Protect room in your budget']['detail']);
        $this->assertStringContainsString('1 Nov 2026–15 Nov 2026', $recommendations['Expenses have increased']['detail']);
        $this->assertStringContainsString('at least 10%', $recommendations['Expenses have increased']['detail']);
        $this->assertStringContainsString('100% threshold', $recommendations['Review the Food budget']['detail']);
        $this->assertStringContainsString('KES 10.00 (0.5% of recorded income)', $recommendations['Consider a small savings target']['detail']);
        $this->assertStringContainsString('below the 10% review trigger', $recommendations['Consider a small savings target']['detail']);
        $this->assertStringContainsString('KES 100.00 is 5% of recorded income', $recommendations['Consider a small savings target']['detail']);
        $this->assertStringContainsString('Entry counts show recorded activity only', $result['coverage_note']);
    }

    public function test_missing_income_withholds_income_relative_suggestions_and_is_disclosed(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 12:00:00', 'Africa/Nairobi'));
        $user = $this->makeUser();
        $user->expenses()->create(['category' => 'Food', 'amount' => '500.00', 'transaction_date' => '2026-12-05']);

        $result = app(FinancialInsightsService::class)->forUser($user, '2026-12');
        $titles = collect($result['recommendations'])->pluck('title');

        $this->assertTrue($titles->contains('No income entries recorded'));
        $this->assertFalse($titles->contains('Protect room in your budget'));
        $this->assertFalse($titles->contains('Consider a small savings target'));
        $this->assertSame(0, $result['coverage']['income_records']);
        $this->assertStringContainsString('Income-relative suggestions are withheld', $result['coverage_note']);
        $this->assertStringContainsString('Savings-rate suggestions are withheld', $result['coverage_note']);
    }

    public function test_missing_previous_period_records_withholds_trend_comparison(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 12:00:00', 'Africa/Nairobi'));
        $user = $this->makeUser();
        $user->income()->create(['source' => 'Salary', 'amount' => '1000.00', 'transaction_date' => '2026-12-05']);
        $user->expenses()->create(['category' => 'Food', 'amount' => '850.00', 'transaction_date' => '2026-12-05']);

        $result = app(FinancialInsightsService::class)->forUser($user, '2026-12');
        $titles = collect($result['recommendations'])->pluck('title');

        $this->assertSame(0, $result['coverage']['previous_expense_records']);
        $this->assertFalse($titles->contains('Expenses have increased'));
        $this->assertFalse($titles->contains('Spending is trending down'));
        $this->assertStringContainsString('Month-over-month expense trends are withheld', $result['coverage_note']);
    }

    public function test_historical_month_uses_full_month_and_previous_full_month_windows(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 12:00:00', 'Africa/Nairobi'));
        $user = $this->makeUser();
        $user->income()->create(['source' => 'November salary', 'amount' => '2000.00', 'transaction_date' => '2026-11-30']);
        $user->expenses()->create(['category' => 'Food', 'amount' => '100.00', 'transaction_date' => '2026-11-30']);
        $user->expenses()->create(['category' => 'Food', 'amount' => '50.00', 'transaction_date' => '2026-10-31']);

        $result = app(FinancialInsightsService::class)->forUser($user, '2026-11');

        $this->assertTrue($result['available']);
        $this->assertSame('2026-11-30', $result['period_end']);
        $this->assertSame('2026-10-01', $result['comparison_period_start']);
        $this->assertSame('2026-10-31', $result['comparison_period_end']);
        $this->assertSame(1, $result['coverage']['previous_expense_records']);
        $this->assertSame('2000.00', $result['income']);
    }

    public function test_future_month_returns_unavailable_without_recommendations(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 12:00:00', 'Africa/Nairobi'));
        $user = $this->makeUser();

        $result = app(FinancialInsightsService::class)->forUser($user, '2027-01');

        $this->assertFalse($result['available']);
        $this->assertSame([], $result['recommendations']);
        $this->assertStringContainsString('future', $result['coverage_note']);
    }

    public function test_recommendation_service_is_user_scoped_and_does_not_change_financial_records(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 12:00:00', 'Africa/Nairobi'));
        $user = $this->makeUser();
        $other = $this->makeUser('other-recommendations@example.test');
        $other->income()->create(['source' => 'Other salary', 'amount' => '50000.00', 'transaction_date' => '2026-12-05']);
        $other->expenses()->create(['category' => 'Food', 'amount' => '100.00', 'transaction_date' => '2026-12-05']);

        $result = app(FinancialInsightsService::class)->forUser($user, '2026-12');

        $this->assertSame('0.00', $result['income']);
        $this->assertSame('0.00', $result['expenses']);
        $this->assertSame(0, $result['coverage']['income_records']);
        $this->assertSame(0, $result['coverage']['expense_records']);
        $this->assertDatabaseCount('income', 1);
        $this->assertDatabaseCount('expenses', 1);
    }

    public function test_dashboard_recommendations_can_be_hidden_independently(): void
    {
        $user = $this->makeUser();
        $user->forceFill(['dashboard_preferences' => ['show_recommendations' => false, 'show_forecast' => true]])->save();

        $this->actingAs($user)->get(route('dashboard', ['month' => '2026-12']))
            ->assertOk()
            ->assertViewHas('financialRecommendations', null)
            ->assertDontSee('Rule-based financial suggestions');
    }

    public function test_saving_dashboard_preferences_preserves_dismissed_signals_and_unknown_keys(): void
    {
        $fingerprint = str_repeat('a', 64);
        $user = $this->makeUser();
        $user->forceFill([
            'dashboard_preferences' => [
                'show_daily_quote' => true,
                'show_weather' => false,
                'show_forecast' => true,
                'show_recommendations' => true,
                'dismissed_insight_signals' => [$fingerprint],
                'future_setting' => ['enabled' => true],
            ],
        ])->save();

        $this->actingAs($user)->put(route('settings.preferences.update'), [
            'theme' => 'dark',
            'show_daily_quote' => '1',
            'show_forecast' => '1',
            'show_recommendations' => '0',
        ])->assertRedirect();

        $preferences = $user->fresh()->dashboard_preferences;
        $this->assertSame([$fingerprint], $preferences['dismissed_insight_signals']);
        $this->assertSame(['enabled' => true], $preferences['future_setting']);
        $this->assertFalse($preferences['show_recommendations']);
        $this->assertTrue($preferences['show_forecast']);
        $this->assertFalse($preferences['show_weather']);
    }

    public function test_dashboard_renders_recommendations_and_coverage_when_enabled(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 12:00:00', 'Africa/Nairobi'));
        $user = $this->makeUser();
        $user->income()->create(['source' => 'Salary', 'amount' => '1000.00', 'transaction_date' => '2026-12-05']);
        $user->expenses()->create(['category' => 'Food', 'amount' => '850.00', 'transaction_date' => '2026-12-05']);

        $this->actingAs($user)->get(route('dashboard', ['month' => '2026-12']))
            ->assertOk()
            ->assertSee('Rule-based financial suggestions')
            ->assertSee('1 income, 1 expense')
            ->assertSee('Protect room in your budget');
    }

    private function makeUser(string $email = 'financial-recommendations@example.test'): User
    {
        static $counter = 0;
        $counter++;

        return User::create([
            'fullname' => 'Financial Recommendations Owner',
            'email' => $counter === 1 ? $email : str_replace('@', $counter.'@', $email),
            'password' => 'StrongPassword123',
        ]);
    }
}

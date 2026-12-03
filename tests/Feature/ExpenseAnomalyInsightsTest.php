<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ExpenseAnomalyService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExpenseAnomalyInsightsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_unusual_category_spend_uses_comparable_month_to_date_periods_and_user_scoping(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 12:00:00', 'Africa/Nairobi'));
        $user = $this->makeUser();
        $other = $this->makeUser('other-anomaly@example.test');

        foreach (['2026-09-15', '2026-10-15', '2026-11-15'] as $date) {
            $user->expenses()->create(['category' => 'Food', 'amount' => '1000.00', 'transaction_date' => $date]);
        }
        $user->expenses()->create(['category' => 'Food', 'amount' => '2000.00', 'transaction_date' => '2026-12-10']);
        $other->expenses()->create(['category' => 'Food', 'amount' => '9000.00', 'transaction_date' => '2026-12-10']);

        $result = app(ExpenseAnomalyService::class)->forMonth($user, '2026-12');
        $signals = collect($result['signals']);

        $this->assertCount(1, $signals);
        $this->assertSame('unusual_spend', $signals->first()['type']);
        $this->assertStringContainsString('KES 2000.00', $signals->first()['detail']);
        $this->assertStringContainsString('3 of 3 comparison months', $signals->first()['detail']);
        $this->assertStringContainsString('same day range', $result['coverage_note']);
    }

    public function test_unusual_spend_uses_exact_fifty_percent_and_kes_five_hundred_boundaries(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 12:00:00', 'Africa/Nairobi'));
        $user = $this->makeUser();

        foreach (['2026-09-15', '2026-10-15', '2026-11-15'] as $date) {
            $user->expenses()->create(['category' => 'Food', 'amount' => '1000.00', 'transaction_date' => $date]);
        }
        $user->expenses()->create(['category' => 'Food', 'amount' => '1499.99', 'transaction_date' => '2026-12-10']);

        $this->assertSame([], app(ExpenseAnomalyService::class)->forMonth($user, '2026-12')['signals']);

        $user->expenses()->create(['category' => 'Food', 'amount' => '0.01', 'transaction_date' => '2026-12-11']);
        $signals = app(ExpenseAnomalyService::class)->forMonth($user, '2026-12')['signals'];

        $this->assertCount(1, $signals);
        $this->assertSame('unusual_spend', $signals[0]['type']);
    }

    public function test_unusual_spend_is_not_flagged_with_only_one_comparison_month(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 12:00:00', 'Africa/Nairobi'));
        $user = $this->makeUser();
        $user->expenses()->create(['category' => 'Food', 'amount' => '1000.00', 'transaction_date' => '2026-11-10']);
        $user->expenses()->create(['category' => 'Food', 'amount' => '5000.00', 'transaction_date' => '2026-12-10']);

        $result = app(ExpenseAnomalyService::class)->forMonth($user, '2026-12');

        $this->assertSame([], $result['signals']);
        $this->assertStringContainsString('1 of 3 months', $result['coverage_note']);
    }

    public function test_possible_duplicates_require_same_user_date_category_amount_and_normalized_non_empty_note(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 12:00:00', 'Africa/Nairobi'));
        $user = $this->makeUser();
        $other = $this->makeUser('other-duplicate@example.test');

        $user->expenses()->create(['category' => 'Food', 'amount' => '250.50', 'transaction_date' => '2026-12-10', 'tag' => 'Lunch at Cafe']);
        $user->expenses()->create(['category' => ' food  ', 'amount' => '250.50', 'transaction_date' => '2026-12-10', 'tag' => '  lunch   at cafe  ']);
        $user->expenses()->create(['category' => 'Food', 'amount' => '250.50', 'transaction_date' => '2026-12-11', 'tag' => 'Lunch at Cafe']);
        $user->expenses()->create(['category' => 'Transport', 'amount' => '250.50', 'transaction_date' => '2026-12-10', 'tag' => 'Lunch at Cafe']);
        $user->expenses()->create(['category' => 'Food', 'amount' => '250.51', 'transaction_date' => '2026-12-10', 'tag' => 'Lunch at Cafe']);
        $user->expenses()->create(['category' => 'Food', 'amount' => '250.50', 'transaction_date' => '2026-12-10', 'tag' => null]);
        $other->expenses()->create(['category' => 'Food', 'amount' => '250.50', 'transaction_date' => '2026-12-10', 'tag' => 'Lunch at Cafe']);

        $result = app(ExpenseAnomalyService::class)->forMonth($user, '2026-12');

        $this->assertCount(1, $result['signals']);
        $this->assertSame('possible_duplicate', $result['signals'][0]['type']);
        $this->assertStringContainsString('2 expenses share', $result['signals'][0]['detail']);
        $this->assertStringContainsString('KES 250.50', $result['signals'][0]['detail']);
    }

    public function test_dismissing_a_signal_is_user_scoped_and_does_not_change_expenses(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 12:00:00', 'Africa/Nairobi'));
        $user = $this->makeUser();
        $user->expenses()->create(['category' => 'Food', 'amount' => '250.50', 'transaction_date' => '2026-12-10', 'tag' => 'Lunch at Cafe']);
        $user->expenses()->create(['category' => 'Food', 'amount' => '250.50', 'transaction_date' => '2026-12-10', 'tag' => 'Lunch at Cafe']);

        $result = app(ExpenseAnomalyService::class)->forMonth($user, '2026-12');
        $fingerprint = $result['signals'][0]['fingerprint'];

        $this->actingAs($user)->post(route('dashboard.insights.dismiss'), [
            'fingerprint' => $fingerprint,
            'month' => '2026-12',
        ])->assertRedirect(route('dashboard', ['month' => '2026-12']));

        $this->assertContains($fingerprint, $user->fresh()->dashboard_preferences['dismissed_insight_signals']);
        $this->actingAs($user)->get(route('dashboard', ['month' => '2026-12']))
            ->assertOk()
            ->assertViewHas('insightSignals', fn (array $signals): bool => ! collect($signals)->contains('fingerprint', $fingerprint));
        $this->assertDatabaseCount('expenses', 2);
    }

    public function test_future_month_returns_no_signals(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 12:00:00', 'Africa/Nairobi'));
        $user = $this->makeUser();

        $result = app(ExpenseAnomalyService::class)->forMonth($user, '2027-01');

        $this->assertSame([], $result['signals']);
        $this->assertStringContainsString('future', $result['coverage_note']);
    }

    private function makeUser(string $email = 'expense-anomaly@example.test'): User
    {
        static $counter = 0;
        $counter++;

        return User::create([
            'fullname' => 'Expense Anomaly Owner',
            'email' => $counter === 1 ? $email : str_replace('@', $counter.'@', $email),
            'password' => 'StrongPassword123',
        ]);
    }
}

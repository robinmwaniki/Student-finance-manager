<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\BudgetThresholdAlertService;
use App\Services\FinancialInsightsService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class BudgetReportingCurrencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_budget_totals_and_spending_are_partitioned_by_currency(): void
    {
        $user = $this->makeUser();
        $kes = $user->budgets()->create(['category' => 'Food', 'amount' => '1000.00', 'budget_month' => '2026-11', 'date' => '2026-11-01']);
        $usd = $user->budgets()->create(['category' => 'Food', 'amount' => '2000.00', 'budget_month' => '2026-11', 'date' => '2026-11-01', 'base_currency' => 'USD']);
        $user->expenses()->create(['category' => 'Food', 'amount' => '400.00', 'transaction_date' => '2026-11-10']);
        $foreign = $user->expenses()->create(['category' => 'Food', 'amount' => '1500.00', 'transaction_date' => '2026-11-11']);
        DB::table('expenses')->where('id', $foreign->id)->update(['base_currency' => 'USD', 'reporting_amount' => '1500.00']);

        $this->actingAs($user)->get(route('budgets.index', ['month' => '2026-11']))
            ->assertOk()
            ->assertSee('KES 1,000.00')
            ->assertSee('USD 2,000.00')
            ->assertViewHas('budgetTotalsByCurrency', function ($totals): bool {
                $totals = $totals->keyBy('currency');

                return $totals['KES']['budget_total'] === '1000.00'
                    && $totals['KES']['spent_total'] === '400.00'
                    && $totals['USD']['budget_total'] === '2000.00'
                    && $totals['USD']['spent_total'] === '1500.00';
            })
            ->assertViewHas('budgets', function ($paginator): bool {
                $rows = $paginator->getCollection()->keyBy('base_currency');

                return $rows['KES']->spent === '400.00' && $rows['USD']->spent === '1500.00';
            });

        $this->assertSame('KES', $kes->fresh()->base_currency);
        $this->assertSame('USD', $usd->fresh()->base_currency);
    }

    public function test_budget_alerts_compare_only_expenses_in_the_budget_currency(): void
    {
        $user = $this->makeUser();
        $kes = $user->budgets()->create(['category' => 'Transport', 'amount' => '1000.00', 'budget_month' => '2026-11', 'date' => '2026-11-01', 'alert_thresholds' => [50]]);
        $usd = $user->budgets()->create(['category' => 'Transport', 'amount' => '1000.00', 'budget_month' => '2026-11', 'date' => '2026-11-01', 'alert_thresholds' => [50], 'base_currency' => 'USD']);
        $user->expenses()->create(['category' => 'Transport', 'amount' => '400.00', 'transaction_date' => '2026-11-10']);
        $foreign = $user->expenses()->create(['category' => 'Transport', 'amount' => '600.00', 'transaction_date' => '2026-11-11']);
        DB::table('expenses')->where('id', $foreign->id)->update(['base_currency' => 'USD', 'reporting_amount' => '600.00']);

        $alerts = app(BudgetThresholdAlertService::class);
        $alerts->reconcileBudget($kes->id);
        $alerts->reconcileBudget($usd->id);

        $this->assertDatabaseCount('user_notifications', 1);
        $notification = $user->userNotifications()->firstOrFail();
        $this->assertStringContainsString('Spent: USD 600.00', $notification->message);
        $this->assertStringContainsString('limit: USD 1,000.00', $notification->message);
        $this->assertStringContainsString("budget-threshold:{$usd->id}:2026-11:50", $notification->deduplication_key);
    }

    public function test_dashboard_and_insights_use_only_the_selected_budget_currency(): void
    {
        $user = $this->makeUser();
        DB::table('users')->where('id', $user->id)->update(['base_currency' => 'USD']);
        $user->refresh();
        $user->budgets()->create(['category' => 'Food', 'amount' => '1000.00', 'budget_month' => '2026-11', 'date' => '2026-11-01', 'base_currency' => 'KES']);
        $user->budgets()->create(['category' => 'Food', 'amount' => '1000.00', 'budget_month' => '2026-11', 'date' => '2026-11-01', 'base_currency' => 'USD']);
        $user->expenses()->create(['category' => 'Food', 'amount' => '900.00', 'transaction_date' => '2026-11-10']);
        $foreign = $user->expenses()->create(['category' => 'Food', 'amount' => '850.00', 'transaction_date' => '2026-11-11']);
        DB::table('expenses')->where('id', $foreign->id)->update(['base_currency' => 'USD', 'reporting_amount' => '850.00']);

        $this->actingAs($user)->get(route('dashboard', ['month' => '2026-11']))
            ->assertOk()
            ->assertViewHas('reportingCurrency', 'USD')
            ->assertViewHas('totalBudget', '1000.00')
            ->assertViewHas('budgetAlerts', fn ($alerts): bool => $alerts->count() === 1
                && $alerts->first()->spent === '850.00'
                && $alerts->first()->budget === '1000.00');

        $insights = app(FinancialInsightsService::class)->forUser($user, '2026-11');
        $this->assertSame('USD', $insights['currency']);
        $recommendations = array_filter($insights['recommendations'], fn (array $item): bool => str_contains($item['title'], 'Food budget'));
        $this->assertNotEmpty($recommendations);
        $this->assertStringContainsString('USD', reset($recommendations)['detail']);
    }

    public function test_budget_currency_is_immutable_and_copy_preserves_each_currency(): void
    {
        $user = $this->makeUser();
        $kes = $user->budgets()->create(['category' => 'Food', 'amount' => '500.00', 'budget_month' => '2026-10', 'date' => '2026-10-01']);
        $usd = $user->budgets()->create(['category' => 'Food', 'amount' => '700.00', 'budget_month' => '2026-10', 'date' => '2026-10-01', 'base_currency' => 'USD']);

        try {
            $usd->update(['base_currency' => 'KES']);
            $this->fail('A budget currency snapshot must be immutable.');
        } catch (DomainException) {
            $this->assertSame('USD', $usd->fresh()->base_currency);
        }

        $this->actingAs($user)->post(route('budgets.copy'), [
            'from_month' => '2026-10', 'to_month' => '2026-11', 'strategy' => 'skip',
        ])->assertRedirect();

        $this->assertDatabaseHas('budgets', ['user_id' => $user->id, 'category' => 'Food', 'budget_month' => '2026-11', 'base_currency' => 'KES', 'amount' => '500.00']);
        $this->assertDatabaseHas('budgets', ['user_id' => $user->id, 'category' => 'Food', 'budget_month' => '2026-11', 'base_currency' => 'USD', 'amount' => '700.00']);
        $this->assertSame('KES', $kes->fresh()->base_currency);
    }

    public function test_new_budget_snapshots_the_users_current_reporting_currency(): void
    {
        $user = $this->makeUser();
        DB::table('users')->where('id', $user->id)->update(['base_currency' => 'USD']);
        $user->refresh();

        $this->actingAs($user)->post(route('budgets.store'), [
            'submission_token' => (string) Str::uuid(),
            'category' => 'Education',
            'amount' => '250.00',
            'date' => '2026-11-01',
        ])->assertRedirect();

        $this->assertDatabaseHas('budgets', ['user_id' => $user->id, 'category' => 'Education', 'amount' => '250.00', 'base_currency' => 'USD']);
    }

    public function test_budget_page_and_alerts_use_reporting_amount_instead_of_wallet_amount(): void
    {
        $user = $this->makeUser();
        $budget = $user->budgets()->create([
            'category' => 'Food',
            'amount' => '100.00',
            'budget_month' => '2026-11',
            'date' => '2026-11-01',
            'alert_thresholds' => [50],
        ]);
        $expense = $user->expenses()->create([
            'category' => 'Food',
            'amount' => '1000.00',
            'reporting_amount' => '49.99',
            'base_currency' => 'KES',
            'transaction_date' => '2026-11-10',
        ]);

        $this->actingAs($user)->get(route('budgets.index', ['month' => '2026-11']))
            ->assertOk()
            ->assertSee('KES 49.99')
            ->assertSee('KES 50.01')
            ->assertSee('50.0%');

        $alerts = app(BudgetThresholdAlertService::class);
        $alerts->reconcileBudget($budget->id);
        $this->assertDatabaseCount('user_notifications', 0);

        DB::table('expenses')->where('id', $expense->id)->update(['reporting_amount' => '50.00']);
        $alerts->reconcileBudget($budget->id);

        $notification = $user->userNotifications()->firstOrFail();
        $this->assertStringContainsString('Spent: KES 50.00; limit: KES 100.00.', $notification->message);
    }

    private function makeUser(): User
    {
        return User::create([
            'fullname' => 'Budget Currency Owner',
            'email' => 'budget-currency-'.Str::uuid().'@example.test',
            'password' => 'StrongPassword123',
        ]);
    }
}

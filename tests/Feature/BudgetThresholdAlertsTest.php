<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\BudgetThresholdAlertService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\TestCase;

class BudgetThresholdAlertsTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_thresholds_create_one_notification_per_crossed_level_and_are_idempotent(): void
    {
        $user = $this->makeUser();
        $budget = $user->budgets()->create([
            'category' => 'Food',
            'amount' => '1000.00',
            'budget_month' => '2026-11',
            'date' => '2026-11-01',
        ]);
        $user->expenses()->create(['category' => 'Food', 'amount' => '500.00', 'transaction_date' => '2026-11-10']);

        Artisan::call('finance:check-budget-thresholds');
        Artisan::call('finance:check-budget-thresholds');

        $this->assertDatabaseCount('user_notifications', 1);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $user->id,
            'type' => 'budget_threshold',
            'deduplication_key' => "budget-threshold:{$budget->id}:2026-11:50",
        ]);

        $user->expenses()->create(['category' => 'Food', 'amount' => '300.00', 'transaction_date' => '2026-11-11']);
        Artisan::call('finance:check-budget-thresholds');
        $this->assertDatabaseCount('user_notifications', 2);

        $user->expenses()->create(['category' => 'Food', 'amount' => '200.00', 'transaction_date' => '2026-11-12']);
        Artisan::call('finance:check-budget-thresholds');
        $this->assertDatabaseCount('user_notifications', 3);
    }

    public function test_custom_thresholds_are_respected_and_unselected_defaults_are_not_emitted(): void
    {
        $user = $this->makeUser();
        $budget = $user->budgets()->create([
            'category' => 'Transport',
            'amount' => '1000.00',
            'budget_month' => '2026-11',
            'date' => '2026-11-01',
            'alert_thresholds' => [60, 90],
        ]);
        $user->expenses()->create(['category' => 'Transport', 'amount' => '600.00', 'transaction_date' => '2026-11-10']);

        app(BudgetThresholdAlertService::class)->reconcileBudget($budget->id);

        $this->assertDatabaseHas('user_notifications', ['deduplication_key' => "budget-threshold:{$budget->id}:2026-11:60"]);
        $this->assertDatabaseMissing('user_notifications', ['deduplication_key' => "budget-threshold:{$budget->id}:2026-11:50"]);
        $this->assertDatabaseMissing('user_notifications', ['deduplication_key' => "budget-threshold:{$budget->id}:2026-11:90"]);
    }

    public function test_reversal_removes_stale_alert_and_a_later_recrossing_can_notify_again(): void
    {
        $user = $this->makeUser();
        $budget = $user->budgets()->create([
            'category' => 'Rent',
            'amount' => '1000.00',
            'budget_month' => '2026-11',
            'date' => '2026-11-01',
            'alert_thresholds' => [50],
        ]);
        $expense = $user->expenses()->create(['category' => 'Rent', 'amount' => '600.00', 'transaction_date' => '2026-11-10']);
        $alerts = app(BudgetThresholdAlertService::class);

        $alerts->reconcileBudget($budget->id);
        $this->assertDatabaseCount('user_notifications', 1);

        $expense->update(['amount' => '400.00', 'reporting_amount' => '400.00']);
        $alerts->reconcileBudget($budget->id);
        $this->assertDatabaseCount('user_notifications', 0);

        $expense->update(['amount' => '600.00', 'reporting_amount' => '600.00']);
        $alerts->reconcileBudget($budget->id);
        $this->assertDatabaseCount('user_notifications', 1);
    }

    public function test_existing_alert_message_refreshes_when_budget_limit_changes_without_recrossing(): void
    {
        $user = $this->makeUser();
        $budget = $user->budgets()->create([
            'category' => 'Food',
            'amount' => '1000.00',
            'budget_month' => '2026-11',
            'date' => '2026-11-01',
            'alert_thresholds' => [50],
        ]);
        $user->expenses()->create(['category' => 'Food', 'amount' => '600.00', 'transaction_date' => '2026-11-10']);
        $alerts = app(BudgetThresholdAlertService::class);

        $alerts->reconcileBudget($budget->id);
        $notification = $user->userNotifications()->firstOrFail();
        $this->assertStringContainsString('limit: KES 1,000.00', $notification->message);

        $budget->update(['amount' => '800.00']);
        $alerts->reconcileBudget($budget->id);

        $this->assertDatabaseCount('user_notifications', 1);
        $this->assertStringContainsString('limit: KES 800.00', $notification->fresh()->message);
    }

    public function test_thresholds_use_exact_owner_category_and_calendar_month(): void
    {
        $owner = $this->makeUser('budget-owner@example.test');
        $other = $this->makeUser('budget-other@example.test');
        $budget = $owner->budgets()->create([
            'category' => 'Food',
            'amount' => '1000.00',
            'budget_month' => '2026-11',
            'date' => '2026-11-01',
            'alert_thresholds' => [50],
        ]);

        $owner->expenses()->create(['category' => 'Food', 'amount' => '500.00', 'transaction_date' => '2026-11-10']);
        $owner->expenses()->create(['category' => 'food', 'amount' => '500.00', 'transaction_date' => '2026-11-11']);
        $owner->expenses()->create(['category' => 'Food', 'amount' => '500.00', 'transaction_date' => '2026-10-31']);
        $other->expenses()->create(['category' => 'Food', 'amount' => '900.00', 'transaction_date' => '2026-11-12']);

        app(BudgetThresholdAlertService::class)->reconcileBudget($budget->id);

        $this->assertDatabaseCount('user_notifications', 1);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $owner->id,
            'deduplication_key' => "budget-threshold:{$budget->id}:2026-11:50",
        ]);
        $this->assertDatabaseMissing('user_notifications', ['user_id' => $other->id, 'type' => 'budget_threshold']);
    }

    public function test_budget_edits_and_deletion_reconcile_or_remove_related_alerts(): void
    {
        $user = $this->makeUser();
        $budget = $user->budgets()->create([
            'category' => 'Utilities',
            'amount' => '1000.00',
            'budget_month' => '2026-11',
            'date' => '2026-11-01',
            'alert_thresholds' => [50],
        ]);
        $user->expenses()->create(['category' => 'Utilities', 'amount' => '600.00', 'transaction_date' => '2026-11-10']);
        $this->actingAs($user)->get(route('budgets.index', ['month' => '2026-11']))->assertOk();
        app(BudgetThresholdAlertService::class)->reconcileBudget($budget->id);
        $this->assertDatabaseCount('user_notifications', 1);

        $this->actingAs($user)->put(route('budgets.update', $budget), [
            'lock_version' => 0,
            'category' => 'Utilities',
            'amount' => '2000.00',
            'date' => '2026-11-01',
            'alert_thresholds' => '80',
        ])->assertRedirect();
        $this->assertDatabaseCount('user_notifications', 0);

        $this->actingAs($user)->put(route('budgets.update', $budget), [
            'lock_version' => 1,
            'category' => 'Utilities',
            'amount' => '500.00',
            'date' => '2026-11-01',
            'alert_thresholds' => '100',
        ])->assertRedirect();
        $this->assertDatabaseCount('user_notifications', 1);

        $this->actingAs($user)->delete(route('budgets.destroy', $budget), ['lock_version' => 2])->assertRedirect();
        $this->assertDatabaseCount('user_notifications', 0);
    }

    public function test_budget_form_validates_custom_thresholds_and_persists_them(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user)->post(route('budgets.store'), [
            'submission_token' => (string) Str::uuid(),
            'category' => 'Education',
            'amount' => '5000.00',
            'date' => '2026-11-01',
            'alert_thresholds' => '40,75,95',
        ])->assertRedirect();

        $budget = $user->budgets()->firstOrFail();
        $this->assertSame([40, 75, 95], $budget->alert_thresholds);

        $this->actingAs($user)->post(route('budgets.store'), [
            'submission_token' => (string) Str::uuid(),
            'category' => 'Travel',
            'amount' => '5000.00',
            'date' => '2026-11-01',
            'alert_thresholds' => '0,80,80',
        ])->assertSessionHasErrors('alert_thresholds');

        $this->assertDatabaseCount('budgets', 1);
    }

    public function test_reconciliation_command_respects_a_small_batch_limit(): void
    {
        $user = $this->makeUser();
        foreach (['Food', 'Transport', 'Rent'] as $category) {
            $user->budgets()->create([
                'category' => $category,
                'amount' => '1000.00',
                'budget_month' => '2026-11',
                'date' => '2026-11-01',
                'alert_thresholds' => [50],
            ]);
            $user->expenses()->create(['category' => $category, 'amount' => '600.00', 'transaction_date' => '2026-11-10']);
        }

        Artisan::call('finance:check-budget-thresholds', ['--limit' => 2]);

        $this->assertDatabaseCount('user_notifications', 2);

        // The next bounded run must continue after the previous cursor rather
        // than repeatedly processing only the first page.
        Artisan::call('finance:check-budget-thresholds', ['--limit' => 2]);

        $this->assertDatabaseCount('user_notifications', 3);
    }

    private function makeUser(?string $email = null): User
    {
        return User::create([
            'fullname' => 'Budget Alert Test User',
            'email' => $email ?? 'budget-alert-'.Str::uuid().'@example.test',
            'password' => 'StrongPassword123',
        ]);
    }
}

<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Budget;
use App\Models\Debt;
use App\Models\DebtRepayment;
use App\Models\Expense;
use App\Models\RecurringTransaction;
use App\Models\Saving;
use App\Models\SavingsGoal;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransfer;
use App\Services\FinancialAuditRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class FinancialAuditTrailTest extends TestCase
{
    use RefreshDatabase;

    public function test_financial_record_creation_and_update_write_minimal_audit_events(): void
    {
        $user = $this->makeUser();
        $expense = $user->expenses()->create([
            'category' => 'Food',
            'amount' => '125.50',
            'transaction_date' => now()->toDateString(),
        ]);

        $this->assertDatabaseHas('audit_events', [
            'user_id' => $user->id,
            'actor_id' => null,
            'action' => 'created',
            'subject_type' => 'Expense',
            'subject_id' => (string) $expense->id,
        ]);

        $event = AuditEvent::query()->where('subject_id', (string) $expense->id)->firstOrFail();
        $this->assertContains('amount', $event->changed_fields);
        $this->assertContains('category', $event->changed_fields);
        $this->assertStringNotContainsString('125.50', json_encode($event->toArray()));

        $this->actingAs($user);
        $expense->update(['amount' => '200.00']);

        $updated = AuditEvent::query()
            ->where('subject_id', (string) $expense->id)
            ->where('action', 'updated')
            ->firstOrFail();

        $this->assertSame(['amount'], $updated->changed_fields);
        $this->assertStringNotContainsString('200.00', json_encode($updated->toArray()));
        $this->assertSame($user->id, $updated->actor_id);
    }

    public function test_audit_events_are_visible_only_to_their_owner(): void
    {
        $owner = $this->makeUser();
        $otherUser = $this->makeUser();

        $expense = $owner->expenses()->create([
            'category' => 'Transport',
            'amount' => '50.00',
            'transaction_date' => now()->toDateString(),
        ]);

        $this->actingAs($otherUser)
            ->get(route('activity.index'))
            ->assertOk()
            ->assertDontSee('Expense #'.$expense->id);

        $this->flushSession();
        $this->actingAs($owner)
            ->get(route('activity.index'))
            ->assertOk()
            ->assertSee('Expense #'.$expense->id);
    }

    public function test_audit_event_rolls_back_when_the_financial_write_rolls_back(): void
    {
        $user = $this->makeUser();

        try {
            DB::transaction(function () use ($user): void {
                $user->expenses()->create([
                    'category' => 'Test',
                    'amount' => '10.00',
                    'transaction_date' => now()->toDateString(),
                ]);

                throw new RuntimeException('Force rollback');
            });
        } catch (RuntimeException) {
            // Expected: both the expense and its audit event must roll back.
        }

        $this->assertDatabaseCount('expenses', 0);
        $this->assertDatabaseCount('audit_events', 0);
    }

    public function test_untracked_sensitive_field_changes_do_not_create_audit_payload_values(): void
    {
        $user = $this->makeUser();
        $expense = Expense::query()->create([
            'user_id' => $user->id,
            'category' => 'Food',
            'amount' => '20.00',
            'transaction_date' => now()->toDateString(),
            'tag' => 'private note',
        ]);

        $expense->update(['tag' => 'another private note']);

        $this->assertDatabaseCount('audit_events', 1);
    }


    public function test_observers_cover_the_main_financial_models_without_storing_money_values(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user);
        $walletA = $user->wallets()->create([
            'name' => 'Audit cash wallet',
            'type' => 'cash',
            'currency' => 'KES',
            'opening_balance' => '0.00',
            'is_default' => true,
        ]);
        $walletB = $user->wallets()->create([
            'name' => 'Audit savings wallet',
            'type' => 'cash',
            'currency' => 'KES',
            'opening_balance' => '0.00',
            'is_default' => false,
        ]);
        $budget = $user->budgets()->create([
            'category' => 'Groceries',
            'amount' => '1500.00',
            'limit_amount' => '1500.00',
            'budget_month' => now()->format('Y-m'),
            'date' => now()->startOfMonth()->toDateString(),
        ]);
        $debt = $user->debts()->create([
            'description' => 'Personal loan',
            'amount' => '2000.00',
            'type' => 'borrowed',
            'due_date' => now()->addMonth()->toDateString(),
            'status' => 'pending',
        ]);
        $repayment = DebtRepayment::query()->create([
            'debt_id' => $debt->id,
            'user_id' => $user->id,
            'amount' => '250.00',
            'repayment_date' => now()->toDateString(),
            'notes' => 'private repayment note',
            'submission_token' => (string) Str::uuid(),
        ]);
        $goal = $user->savingsGoals()->create([
            'title' => 'Emergency fund',
            'target_amount' => '5000.00',
            'current_amount' => '0.00',
            'status' => 'active',
        ]);
        $saving = $user->savings()->create([
            'goal_id' => $goal->id,
            'goal' => $goal->title,
            'amount' => '100.00',
            'transaction_date' => now()->toDateString(),
            'savings_month' => now()->format('Y-m'),
        ]);
        $recurring = $user->recurringTransactions()->create([
            'category' => 'Rent',
            'amount' => '8000.00',
            'type' => 'expense',
            'frequency' => 'monthly',
            'next_due' => now()->addMonth()->toDateString(),
            'status' => 'active',
            'active' => true,
            'base_currency' => 'KES',
        ]);
        $transfer = WalletTransfer::query()->create([
            'user_id' => $user->id,
            'from_wallet_id' => $walletA->id,
            'to_wallet_id' => $walletB->id,
            'amount' => '50.00',
            'transfer_date' => now()->toDateString(),
            'submission_token' => (string) Str::uuid(),
        ]);

        foreach ([
            'Wallet' => $walletA->id,
            'Budget' => $budget->id,
            'Debt' => $debt->id,
            'DebtRepayment' => $repayment->id,
            'SavingsGoal' => $goal->id,
            'Saving' => $saving->id,
            'RecurringTransaction' => $recurring->id,
            'WalletTransfer' => $transfer->id,
        ] as $type => $id) {
            $this->assertDatabaseHas('audit_events', [
                'user_id' => $user->id,
                'subject_type' => $type,
                'subject_id' => (string) $id,
                'action' => 'created',
            ]);
        }

        $events = AuditEvent::query()->where('user_id', $user->id)->get();
        $serialized = $events->toJson();
        foreach (['1500.00', '2000.00', '250.00', '5000.00', '100.00', '8000.00', '50.00', 'private repayment note'] as $privateValue) {
            $this->assertStringNotContainsString($privateValue, $serialized);
        }
    }

    public function test_bulk_audit_events_store_a_bounded_count_and_no_financial_values(): void
    {
        $user = $this->makeUser();

        app(FinancialAuditRecorder::class)->recordBulkDeletion(
            (int) $user->id,
            'Budget',
            'budget_month:'.now()->format('Y-m'),
            12,
            (int) $user->id,
            ['budget_month'],
        );

        $event = AuditEvent::query()->where('action', 'bulk_deleted')->firstOrFail();
        $this->assertSame(['budget_month'], $event->changed_fields);
        $this->assertSame(['record_count' => 12], $event->metadata);
        $this->assertSame('budget_month:'.now()->format('Y-m'), $event->subject_id);
    }

    private function makeUser(): User
    {
        return User::create([
            'fullname' => 'Audit Test User',
            'email' => 'audit-'.Str::uuid().'@example.test',
            'password' => 'StrongPassword123',
        ]);
    }
}

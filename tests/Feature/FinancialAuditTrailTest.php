<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Expense;
use App\Models\User;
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

    private function makeUser(): User
    {
        return User::create([
            'fullname' => 'Audit Test User',
            'email' => 'audit-'.Str::uuid().'@example.test',
            'password' => 'StrongPassword123',
        ]);
    }
}

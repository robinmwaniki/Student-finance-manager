<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\HouseholdInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class HouseholdCollaborationTest extends TestCase
{
    use RefreshDatabase;

    public function test_household_creation_creates_an_owner_membership_and_activity_event(): void
    {
        $owner = $this->makeUser();

        $this->actingAs($owner)->post(route('households.store'), ['name' => 'Family plan'])
            ->assertRedirect(route('households.index'));

        $household = Household::query()->where('name', 'Family plan')->firstOrFail();

        $this->assertSame($owner->id, $household->owner_id);
        $this->assertDatabaseHas('household_memberships', [
            'household_id' => $household->id,
            'user_id' => $owner->id,
            'role' => 'owner',
        ]);
        $this->assertDatabaseHas('household_activity_events', [
            'household_id' => $household->id,
            'actor_id' => $owner->id,
            'action' => 'household_created',
        ]);
    }

    public function test_invitation_token_is_hashed_single_use_and_bound_to_invited_email(): void
    {
        $owner = $this->makeUser();
        $invitee = $this->makeUser();
        $household = $this->createHousehold($owner);

        $this->actingAs($owner)->post(route('households.invite', $household), [
            'email' => $invitee->email,
            'role' => 'editor',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $invitation = HouseholdInvitation::query()->firstOrFail();
        $this->assertSame(64, strlen($invitation->token_hash));
        $this->assertNotSame($invitee->email, $invitation->token_hash);
        $this->assertNotNull($invitation->expires_at);

        $url = session('invitation_url');
        $this->assertNotEmpty($url);
        preg_match('~/households/invitations/(\d+)/([^/]+)$~', (string) parse_url($url, PHP_URL_PATH), $matches);
        $this->assertCount(3, $matches);

        $this->flushSession();
        $this->actingAs($this->makeUser())->get(route('households.invitations.show', ['invitation' => $invitation->id, 'token' => $matches[2]]))
            ->assertForbidden();
        $this->flushSession();

        $this->actingAs($invitee)->get(route('households.invitations.show', ['invitation' => $invitation->id, 'token' => $matches[2]]))
            ->assertOk()
            ->assertSee('Family plan');

        $this->post(route('households.invitations.accept', ['invitation' => $invitation->id, 'token' => $matches[2]]))
            ->assertRedirect(route('households.index'));

        $this->assertDatabaseHas('household_memberships', [
            'household_id' => $household->id,
            'user_id' => $invitee->id,
            'role' => 'editor',
        ]);
        $this->assertNotNull($invitation->fresh()->accepted_at);

        $this->post(route('households.invitations.accept', ['invitation' => $invitation->id, 'token' => $matches[2]]))
            ->assertGone();
    }

    public function test_expired_and_revoked_invitations_cannot_be_accepted(): void
    {
        $owner = $this->makeUser();
        $invitee = $this->makeUser();
        $household = $this->createHousehold($owner);

        $expiredToken = Str::random(64);
        $expired = $household->invitations()->create([
            'email' => $invitee->email,
            'role' => 'viewer',
            'token_hash' => hash('sha256', $expiredToken),
            'expires_at' => now()->subDays(2),
        ]);

        $this->actingAs($invitee)->get(route('households.invitations.show', ['invitation' => $expired->id, 'token' => $expiredToken]))
            ->assertGone();

        $revokedToken = Str::random(64);
        $revoked = $household->invitations()->create([
            'email' => $invitee->email,
            'role' => 'viewer',
            'token_hash' => hash('sha256', $revokedToken),
            'expires_at' => now()->addDay(),
            'revoked_at' => now(),
        ]);

        $this->get(route('households.invitations.show', ['invitation' => $revoked->id, 'token' => $revokedToken]))
            ->assertGone();
    }

    public function test_viewer_cannot_mutate_shared_budgets_or_membership_permissions(): void
    {
        $owner = $this->makeUser();
        $viewer = $this->makeUser();
        $household = $this->createHousehold($owner);
        $membership = $household->memberships()->create(['user_id' => $viewer->id, 'role' => 'viewer']);

        $this->actingAs($viewer)->post(route('households.budgets.store', $household), [
            'category' => 'Groceries',
            'budget_month' => now()->format('Y-m'),
            'limit_amount' => '1000.00',
        ])->assertForbidden();

        $this->patch(route('households.members.role', [$household, $membership]), [
            'role' => 'editor',
        ])->assertForbidden();

        $this->assertDatabaseCount('household_budgets', 0);
    }

    public function test_only_explicit_shared_contributions_are_aggregated_and_private_expenses_stay_private(): void
    {
        $owner = $this->makeUser();
        $editor = $this->makeUser();
        $household = $this->createHousehold($owner);
        $household->memberships()->create(['user_id' => $editor->id, 'role' => 'editor']);
        $budget = $household->budgets()->create([
            'created_by' => $owner->id,
            'category' => 'Groceries',
            'budget_month' => now()->format('Y-m'),
            'limit_amount' => '5000.00',
        ]);

        $owner->expenses()->create([
            'category' => 'Private purchase 98765',
            'amount' => '98765.43',
            'transaction_date' => now()->toDateString(),
        ]);

        $this->actingAs($editor)->post(route('households.budgets.contribute', [$household, $budget]), [
            'amount' => '250.00',
            'contribution_date' => now()->toDateString(),
            'note' => 'Shared groceries',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertRedirect();

        $this->get(route('households.index'))
            ->assertOk()
            ->assertSee('250.00')
            ->assertDontSee('98765.43')
            ->assertDontSee('Private purchase 98765');

        $this->assertDatabaseCount('household_budget_contributions', 1);
        $this->assertDatabaseHas('household_budget_contributions', [
            'household_budget_id' => $budget->id,
            'user_id' => $editor->id,
            'amount' => '250.00',
        ]);
    }

    public function test_owner_can_remove_members_and_transfer_ownership_without_orphaning_household(): void
    {
        $owner = $this->makeUser();
        $newOwner = $this->makeUser();
        $household = $this->createHousehold($owner);
        $membership = $household->memberships()->create(['user_id' => $newOwner->id, 'role' => 'editor']);

        $this->actingAs($owner)->post(route('households.members.transfer', [$household, $membership]))
            ->assertRedirect(route('households.index'));

        $this->assertDatabaseHas('households', ['id' => $household->id, 'owner_id' => $newOwner->id]);
        $this->assertDatabaseHas('household_memberships', [
            'household_id' => $household->id,
            'user_id' => $owner->id,
            'role' => 'editor',
        ]);
        $this->assertDatabaseHas('household_memberships', [
            'household_id' => $household->id,
            'user_id' => $newOwner->id,
            'role' => 'owner',
        ]);
        $this->assertDatabaseHas('household_activity_events', [
            'household_id' => $household->id,
            'action' => 'ownership_transferred',
            'subject_user_id' => $newOwner->id,
        ]);
    }

    public function test_owner_can_revoke_invitation_and_remove_a_member(): void
    {
        $owner = $this->makeUser();
        $invitee = $this->makeUser();
        $household = $this->createHousehold($owner);
        $token = Str::random(64);
        $invitation = $household->invitations()->create([
            'email' => $invitee->email,
            'role' => 'viewer',
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addDays(2),
        ]);

        $this->actingAs($owner)->delete(route('households.invitations.revoke', [$household, $invitation]))
            ->assertRedirect();
        $this->assertNotNull($invitation->fresh()->revoked_at);

        $membership = $household->memberships()->create(['user_id' => $invitee->id, 'role' => 'viewer']);
        $this->delete(route('households.members.remove', [$household, $membership]))
            ->assertRedirect();

        $this->assertDatabaseMissing('household_memberships', ['id' => $membership->id]);
        $this->assertDatabaseHas('household_activity_events', [
            'household_id' => $household->id,
            'action' => 'member_removed',
            'subject_user_id' => $invitee->id,
        ]);
    }

    public function test_members_cannot_access_a_household_they_do_not_belong_to(): void
    {
        $owner = $this->makeUser();
        $outsider = $this->makeUser();
        $household = $this->createHousehold($owner);

        $this->actingAs($outsider)->post(route('households.budgets.store', $household), [
            'category' => 'Private household budget',
            'budget_month' => now()->format('Y-m'),
            'limit_amount' => '500.00',
        ])->assertNotFound();

        $this->get(route('households.index'))
            ->assertOk()
            ->assertDontSee('Family plan');
        $this->assertDatabaseCount('household_budgets', 0);
    }

    public function test_role_demotion_revokes_editor_write_access(): void
    {
        $owner = $this->makeUser();
        $editor = $this->makeUser();
        $household = $this->createHousehold($owner);
        $membership = $household->memberships()->create(['user_id' => $editor->id, 'role' => 'editor']);
        $budget = $household->budgets()->create([
            'created_by' => $owner->id,
            'category' => 'Utilities',
            'budget_month' => now()->format('Y-m'),
            'limit_amount' => '1000.00',
        ]);

        $this->actingAs($owner)->patch(route('households.members.role', [$household, $membership]), [
            'role' => 'viewer',
        ])->assertRedirect();

        $this->flushSession();
        $this->actingAs($editor)->post(route('households.budgets.contribute', [$household, $budget]), [
            'amount' => '100.00',
            'contribution_date' => now()->toDateString(),
            'idempotency_key' => (string) Str::uuid(),
        ])->assertForbidden();

        $this->assertDatabaseCount('household_budget_contributions', 0);
    }

    public function test_non_members_cannot_probe_shared_budget_categories(): void
    {
        $owner = $this->makeUser();
        $outsider = $this->makeUser();
        $household = $this->createHousehold($owner);
        $household->budgets()->create([
            'created_by' => $owner->id,
            'category' => 'Groceries',
            'budget_month' => now()->format('Y-m'),
            'limit_amount' => '1000.00',
        ]);

        $this->actingAs($outsider)->post(route('households.budgets.store', $household), [
            'category' => 'Groceries',
            'budget_month' => now()->format('Y-m'),
            'limit_amount' => '2000.00',
        ])->assertNotFound();
    }

    public function test_shared_budget_survives_deletion_of_its_creator(): void
    {
        $owner = $this->makeUser();
        $editor = $this->makeUser();
        $household = $this->createHousehold($owner);
        $household->memberships()->create(['user_id' => $editor->id, 'role' => 'editor']);
        $budget = $household->budgets()->create([
            'created_by' => $editor->id,
            'category' => 'Utilities',
            'budget_month' => now()->format('Y-m'),
            'limit_amount' => '1500.00',
        ]);

        $editor->delete();

        $this->assertDatabaseHas('household_budgets', [
            'id' => $budget->id,
            'household_id' => $household->id,
            'created_by' => null,
        ]);
    }


    public function test_replayed_shared_contribution_submission_does_not_create_a_duplicate(): void
    {
        $owner = $this->makeUser();
        $editor = $this->makeUser();
        $household = $this->createHousehold($owner);
        $household->memberships()->create(['user_id' => $editor->id, 'role' => 'editor']);
        $budget = $household->budgets()->create([
            'created_by' => $owner->id,
            'category' => 'Transport',
            'budget_month' => now()->format('Y-m'),
            'limit_amount' => '3000.00',
        ]);
        $payload = [
            'amount' => '125.50',
            'contribution_date' => now()->toDateString(),
            'note' => 'Matatu fare',
            'idempotency_key' => (string) Str::uuid(),
        ];

        $this->actingAs($editor)->post(route('households.budgets.contribute', [$household, $budget]), $payload)
            ->assertRedirect();
        $this->post(route('households.budgets.contribute', [$household, $budget]), $payload)
            ->assertRedirect();

        $this->assertDatabaseCount('household_budget_contributions', 1);
        $this->assertDatabaseHas('household_budget_contributions', [
            'household_budget_id' => $budget->id,
            'user_id' => $editor->id,
            'amount' => '125.50',
            'idempotency_key' => $payload['idempotency_key'],
        ]);
    }

    public function test_reusing_contribution_token_with_a_different_payload_is_rejected(): void
    {
        $owner = $this->makeUser();
        $editor = $this->makeUser();
        $household = $this->createHousehold($owner);
        $household->memberships()->create(['user_id' => $editor->id, 'role' => 'editor']);
        $budget = $household->budgets()->create([
            'created_by' => $owner->id,
            'category' => 'Food',
            'budget_month' => now()->format('Y-m'),
            'limit_amount' => '4000.00',
        ]);
        $key = (string) Str::uuid();

        $this->actingAs($editor)->post(route('households.budgets.contribute', [$household, $budget]), [
            'amount' => '200.00',
            'contribution_date' => now()->toDateString(),
            'idempotency_key' => $key,
        ])->assertRedirect();

        $this->post(route('households.budgets.contribute', [$household, $budget]), [
            'amount' => '300.00',
            'contribution_date' => now()->toDateString(),
            'idempotency_key' => $key,
        ])->assertStatus(409);

        $this->assertDatabaseCount('household_budget_contributions', 1);
        $this->assertDatabaseHas('household_budget_contributions', ['amount' => '200.00', 'idempotency_key' => $key]);
    }

    public function test_same_contribution_token_is_scoped_to_each_user(): void
    {
        $owner = $this->makeUser();
        $firstEditor = $this->makeUser();
        $secondEditor = $this->makeUser();
        $household = $this->createHousehold($owner);
        $household->memberships()->create(['user_id' => $firstEditor->id, 'role' => 'editor']);
        $household->memberships()->create(['user_id' => $secondEditor->id, 'role' => 'editor']);
        $budget = $household->budgets()->create([
            'created_by' => $owner->id,
            'category' => 'Utilities',
            'budget_month' => now()->format('Y-m'),
            'limit_amount' => '5000.00',
        ]);
        $key = (string) Str::uuid();
        $payload = [
            'amount' => '75.00',
            'contribution_date' => now()->toDateString(),
            'idempotency_key' => $key,
        ];

        $this->actingAs($firstEditor)->post(route('households.budgets.contribute', [$household, $budget]), $payload)
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->flushSession();
        $this->actingAs($secondEditor)->post(route('households.budgets.contribute', [$household, $budget]), $payload)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('household_budget_contributions', 2);
        $this->assertDatabaseHas('household_budget_contributions', ['user_id' => $firstEditor->id, 'idempotency_key' => $key]);
        $this->assertDatabaseHas('household_budget_contributions', ['user_id' => $secondEditor->id, 'idempotency_key' => $key]);
    }

    private function createHousehold(User $owner): Household
    {
        $household = Household::query()->create(['owner_id' => $owner->id, 'name' => 'Family plan']);
        $household->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);

        return $household;
    }

    private function makeUser(): User
    {
        $user = User::create([
            'fullname' => 'Household Test User',
            'email' => 'household-'.Str::uuid().'@example.test',
            'password' => 'StrongPassword123',
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();

        return $user;
    }
}

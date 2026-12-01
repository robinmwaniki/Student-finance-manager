<?php

namespace App\Http\Controllers;

use App\Models\Household;
use App\Models\HouseholdActivityEvent;
use App\Models\HouseholdInvitation;
use App\Models\HouseholdMembership;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class HouseholdController extends Controller
{
    public function index(Request $request): View
    {
        $memberships = $request->user()->householdMemberships()
            ->with([
                'household.owner',
                'household.memberships.user',
                'household.budgets' => fn ($query) => $query->with(['contributions.user'])->withSum('contributions', 'amount'),
                'household.activityEvents' => fn ($query) => $query->latest()->limit(20),
            ])
            ->get();

        $ownedInvitations = HouseholdInvitation::query()
            ->whereHas('household', fn ($query) => $query->where('owner_id', $request->user()->id))
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->with('household')
            ->latest()
            ->get();

        return view('households.index', compact('memberships', 'ownedInvitations'));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'min:2', 'max:100']]);

        DB::transaction(function () use ($request, $data): void {
            $household = Household::query()->create([
                'owner_id' => $request->user()->id,
                'name' => trim($data['name']),
            ]);

            $household->memberships()->create([
                'user_id' => $request->user()->id,
                'role' => 'owner',
            ]);

            $this->recordActivity($household, $request, 'household_created', $request->user()->id);
        });

        return redirect()->route('households.index')->with('success', 'Household created.');
    }

    public function invite(Request $request, int $household): RedirectResponse
    {
        $membership = $this->membership($request, $household);
        abort_unless($membership->role === 'owner', 403);
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:254'],
            'role' => ['required', 'in:editor,viewer'],
        ]);

        $email = mb_strtolower(trim($data['email']));
        abort_if($email === mb_strtolower($request->user()->email), 422, 'You already own this household.');
        $householdModel = $membership->household;
        $existingUser = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();
        if ($existingUser && $householdModel->memberships()->where('user_id', $existingUser->id)->exists()) {
            return back()->withErrors(['email' => 'This user is already a household member.']);
        }

        $token = Str::random(64);
        $invitation = DB::transaction(function () use ($householdModel, $request, $email, $data, $token): HouseholdInvitation {
            $lockedHousehold = Household::query()->whereKey($householdModel->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $lockedHousehold->owner_id === (int) $request->user()->id, 403);
            HouseholdInvitation::query()
                ->where('household_id', $householdModel->id)
                ->where('email', $email)
                ->whereNull('accepted_at')
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);

            $invitation = $lockedHousehold->invitations()->create([
                'invited_by' => $request->user()->id,
                'email' => $email,
                'role' => $data['role'],
                'token_hash' => hash('sha256', $token),
                'expires_at' => now()->addDays(7),
            ]);

            $this->recordActivity($lockedHousehold, $request, 'invitation_created', null, ['role' => $data['role']]);

            return $invitation;
        });

        $url = route('households.invitations.show', ['invitation' => $invitation->id, 'token' => $token]);

        return back()->with('invitation_url', $url)->with('success', 'Invitation created. Copy the one-time link and share it with the invited person. It expires in seven days.');
    }

    public function showInvitation(Request $request, int $invitation, string $token): View
    {
        $record = HouseholdInvitation::query()->with('household')
            ->whereKey($invitation)
            ->where('token_hash', hash('sha256', $token))
            ->firstOrFail();

        abort_if($record->accepted_at || $record->revoked_at || $record->expires_at->lessThanOrEqualTo(now()), 410, 'This invitation is no longer valid.');
        abort_unless(mb_strtolower($request->user()->email) === mb_strtolower($record->email), 403, 'Sign in with the email address this invitation was sent to.');

        return view('households.invitation', ['invitation' => $record, 'token' => $token]);
    }

    public function accept(Request $request, int $invitation, string $token): RedirectResponse
    {
        DB::transaction(function () use ($request, $invitation, $token): void {
            $record = HouseholdInvitation::query()->whereKey($invitation)->lockForUpdate()->firstOrFail();
            abort_unless(hash_equals($record->token_hash, hash('sha256', $token)), 404);
            abort_if($record->accepted_at || $record->revoked_at || $record->expires_at->isPast(), 410);
            abort_unless(mb_strtolower($request->user()->email) === mb_strtolower($record->email), 403);

            $household = Household::query()->whereKey($record->household_id)->lockForUpdate()->firstOrFail();
            $household->memberships()->firstOrCreate(
                ['user_id' => $request->user()->id],
                ['role' => $record->role, 'joined_at' => now()],
            );
            $record->forceFill(['accepted_at' => now()])->save();
            $this->recordActivity($household, $request, 'invitation_accepted', $request->user()->id, ['role' => $record->role]);
        });

        return redirect()->route('households.index')->with('success', 'You joined the household. Your personal financial records remain private.');
    }

    public function revoke(Request $request, int $household, int $invitation): RedirectResponse
    {
        $membership = $this->membership($request, $household);
        abort_unless($membership->role === 'owner', 403);
        $record = $membership->household->invitations()->whereKey($invitation)->firstOrFail();
        abort_if($record->accepted_at, 409, 'An accepted invitation cannot be revoked.');

        DB::transaction(function () use ($record, $membership, $request): void {
            $householdRecord = Household::query()->whereKey($membership->household_id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $householdRecord->owner_id === (int) $request->user()->id, 403);
            $lockedInvitation = $householdRecord->invitations()->whereKey($record->id)->lockForUpdate()->firstOrFail();
            abort_if($lockedInvitation->accepted_at, 409, 'An accepted invitation cannot be revoked.');
            $lockedInvitation->forceFill(['revoked_at' => now()])->save();
            $this->recordActivity($householdRecord, $request, 'invitation_revoked');
        });

        return back()->with('success', 'Invitation revoked.');
    }

    public function removeMember(Request $request, int $household, int $member): RedirectResponse
    {
        $membership = $this->membership($request, $household);
        $target = $membership->household->memberships()->whereKey($member)->firstOrFail();
        abort_if($target->role === 'owner', 409, 'Transfer ownership before removing the owner.');
        abort_unless($membership->role === 'owner' || $target->user_id === $request->user()->id, 403);

        DB::transaction(function () use ($target, $membership, $request): void {
            $householdRecord = Household::query()->whereKey($membership->household_id)->lockForUpdate()->firstOrFail();
            $actorMembership = $householdRecord->memberships()->where('user_id', $request->user()->id)->lockForUpdate()->firstOrFail();
            $lockedTarget = $householdRecord->memberships()->whereKey($target->id)->lockForUpdate()->firstOrFail();
            abort_if($lockedTarget->role === 'owner', 409, 'Transfer ownership before removing the owner.');
            abort_unless($actorMembership->role === 'owner' || (int) $lockedTarget->user_id === (int) $request->user()->id, 403);
            $userId = (int) $lockedTarget->user_id;
            $lockedTarget->delete();
            $this->recordActivity($householdRecord, $request, 'member_removed', $userId);
        });

        return back()->with('success', 'Household membership removed.');
    }

    public function updateRole(Request $request, int $household, int $member): RedirectResponse
    {
        $membership = $this->membership($request, $household);
        abort_unless($membership->role === 'owner', 403);
        $target = $membership->household->memberships()->whereKey($member)->firstOrFail();
        abort_if($target->role === 'owner', 409, 'The owner role is managed through ownership transfer.');
        $data = $request->validate(['role' => ['required', 'in:editor,viewer']]);
        DB::transaction(function () use ($target, $data, $membership, $request): void {
            $householdRecord = Household::query()->whereKey($membership->household_id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $householdRecord->owner_id === (int) $request->user()->id, 403);
            $lockedTarget = $householdRecord->memberships()->whereKey($target->id)->lockForUpdate()->firstOrFail();
            abort_if($lockedTarget->role === 'owner', 409, 'The owner role is managed through ownership transfer.');
            $previousRole = $lockedTarget->role;
            $lockedTarget->update(['role' => $data['role']]);
            $this->recordActivity($householdRecord, $request, 'member_role_changed', (int) $lockedTarget->user_id, ['from' => $previousRole, 'to' => $data['role']]);
        });

        return back()->with('success', 'Member role updated.');
    }

    public function transferOwnership(Request $request, int $household, int $member): RedirectResponse
    {
        DB::transaction(function () use ($request, $household, $member): void {
            abort_unless(
                $request->user()->householdMemberships()->where('household_id', $household)->exists(),
                404,
            );
            $record = Household::query()->whereKey($household)->lockForUpdate()->firstOrFail();
            abort_unless((int) $record->owner_id === (int) $request->user()->id, 403);
            $target = $record->memberships()->whereKey($member)->lockForUpdate()->firstOrFail();
            abort_if($target->user_id === $request->user()->id, 422);

            $record->memberships()->where('user_id', $request->user()->id)->update(['role' => 'editor']);
            $target->update(['role' => 'owner']);
            $record->update(['owner_id' => $target->user_id]);
            $this->recordActivity($record, $request, 'ownership_transferred', (int) $target->user_id);
        });

        return redirect()->route('households.index')->with('success', 'Household ownership transferred. Your role is now editor.');
    }

    private function recordActivity(Household $household, Request $request, string $action, ?int $subjectUserId = null, array $metadata = []): void
    {
        HouseholdActivityEvent::query()->create([
            'household_id' => $household->id,
            'actor_id' => $request->user()?->id,
            'subject_user_id' => $subjectUserId,
            'action' => $action,
            'metadata' => $metadata,
        ]);
    }

    private function membership(Request $request, int $household): HouseholdMembership
    {
        return $request->user()->householdMemberships()
            ->with('household')
            ->where('household_id', $household)
            ->firstOrFail();
    }
}

@extends('layouts.app')
@section('title', 'Households')
@section('content')
<div class="topbar">
    <div><div class="eyebrow">Shared planning</div><h1 class="page-title">Households</h1><p class="muted">Plan shared budgets without sharing personal accounts or transactions.</p></div>
</div>

@if(session('invitation_url'))
    <div class="card" style="margin-bottom:16px">
        <strong>One-time invitation link</strong>
        <p class="muted">Share this link only with the invited email address. It expires in seven days and can be used once.</p>
        <input style="width:100%;padding:10px;border:1px solid #dfe5ee;border-radius:8px" readonly value="{{ session('invitation_url') }}" onclick="this.select()">
    </div>
@endif

<div class="card" style="margin-bottom:18px">
    <h2 class="section-heading">Create a household</h2>
    <form method="POST" action="{{ route('households.store') }}" class="form-grid">
        @csrf
        <div class="field"><label for="name">Household name</label><input id="name" name="name" maxlength="100" placeholder="e.g. Home budget" required></div>
        <div><button class="btn" type="submit">Create household</button></div>
    </form>
</div>

@forelse($memberships as $membership)
    @php($household = $membership->household)
    <section class="card" style="margin-bottom:18px">
        <div style="display:flex;justify-content:space-between;gap:12px;align-items:flex-start;flex-wrap:wrap">
            <div><h2 class="section-heading" style="margin-bottom:4px">{{ $household->name }}</h2><span class="muted" style="font-size:12px">Your role: {{ ucfirst($membership->role) }} · Owner: {{ $household->owner->fullname }}</span></div>
            @if($membership->role === 'owner')
                <form method="POST" action="{{ route('households.invite', $household) }}" style="display:flex;gap:8px;flex-wrap:wrap;align-items:end">
                    @csrf
                    <div class="field"><label for="invite-email-{{ $household->id }}">Invite email</label><input id="invite-email-{{ $household->id }}" name="email" type="email" required></div>
                    <div class="field"><label for="invite-role-{{ $household->id }}">Role</label><select id="invite-role-{{ $household->id }}" name="role"><option value="editor">Editor</option><option value="viewer">Viewer</option></select></div>
                    <button class="btn btn-small" type="submit">Create invite link</button>
                </form>
            @endif
        </div>

        <h3 class="section-heading" style="margin-top:22px">Members</h3>
        <div class="table-wrap"><table><thead><tr><th>Member</th><th>Role</th><th>Actions</th></tr></thead><tbody>
        @foreach($household->memberships as $member)
            <tr><td>{{ $member->user->fullname }} @if($member->user_id === auth()->id()) (you) @endif</td><td>{{ ucfirst($member->role) }}</td><td>
                @if($membership->role === 'owner' && $member->role !== 'owner')
                    <form method="POST" action="{{ route('households.members.role', [$household, $member]) }}" style="display:inline-flex;gap:5px">
                        @csrf @method('PATCH')
                        <select name="role" aria-label="Member role"><option value="editor" @selected($member->role === 'editor')>Editor</option><option value="viewer" @selected($member->role === 'viewer')>Viewer</option></select>
                        <button class="btn btn-light btn-small" type="submit">Save role</button>
                    </form>
                    <form method="POST" action="{{ route('households.members.transfer', [$household, $member]) }}" style="display:inline" onsubmit="return confirm('Transfer household ownership?')">
                        @csrf<button class="btn btn-light btn-small" type="submit">Make owner</button>
                    </form>
                    <form method="POST" action="{{ route('households.members.remove', [$household, $member]) }}" style="display:inline" onsubmit="return confirm('Remove this member?')">
                        @csrf @method('DELETE')<button class="btn btn-danger btn-small" type="submit">Remove</button>
                    </form>
                @elseif($member->user_id === auth()->id() && $member->role !== 'owner')
                    <form method="POST" action="{{ route('households.members.remove', [$household, $member]) }}" style="display:inline">@csrf @method('DELETE')<button class="btn btn-light btn-small" type="submit">Leave household</button></form>
                @else
                    <span class="muted">—</span>
                @endif
            </td></tr>
        @endforeach
        </tbody></table></div>

        <h3 class="section-heading" style="margin-top:22px">Shared monthly budgets</h3>
        @if(in_array($membership->role, ['owner', 'editor'], true))
            <form method="POST" action="{{ route('households.budgets.store', $household) }}" class="form-grid" style="margin-bottom:16px">
                @csrf
                <div class="field"><label>Category</label><input name="category" maxlength="50" required placeholder="Groceries"></div>
                <div class="field"><label>Month</label><input name="budget_month" type="month" value="{{ now()->format('Y-m') }}" required></div>
                <div class="field"><label>Limit (KES)</label><input name="limit_amount" type="number" min="0.01" step="0.01" required></div>
                <div><button class="btn btn-small" type="submit">Add shared budget</button></div>
            </form>
        @endif
        <div class="table-wrap"><table><thead><tr><th>Category</th><th>Month</th><th>Limit (KES)</th><th>Shared contributions (KES)</th><th>Actions</th></tr></thead><tbody>
        @forelse($household->budgets as $budget)
            <tr><td>{{ $budget->category }}</td><td>{{ $budget->budget_month }}</td><td>{{ number_format((float) $budget->limit_amount, 2) }}</td><td>{{ number_format((float) ($budget->contributions_sum_amount ?? 0), 2) }}
                @if($budget->contributions->isNotEmpty())
                    <details style="margin-top:5px"><summary class="muted" style="cursor:pointer;font-size:11px">Member breakdown</summary>
                        @foreach($budget->contributions as $contribution)
                            <div style="font-size:11px;padding:3px 0">{{ $contribution->user->fullname }} · KES {{ number_format((float) $contribution->amount, 2) }} · {{ $contribution->contribution_date->format('d M Y') }}</div>
                        @endforeach
                    </details>
                @endif
            </td><td>
                @if(in_array($membership->role, ['owner', 'editor'], true))
                    <form method="POST" action="{{ route('households.budgets.contribute', [$household, $budget]) }}" style="display:flex;gap:5px;flex-wrap:wrap;align-items:center">
                        @csrf
                        <input type="hidden" name="idempotency_key" value="{{ (string) \\Illuminate\\Support\\Str::uuid() }}">
                        <input aria-label="Contribution amount" name="amount" type="number" min="0.01" step="0.01" placeholder="Amount" required style="width:100px">
                        <input aria-label="Contribution date" name="contribution_date" type="date" value="{{ now()->toDateString() }}" max="{{ now()->toDateString() }}" required style="width:130px">
                        <input aria-label="Contribution note" name="note" maxlength="120" placeholder="Optional note" style="width:130px">
                        <button class="btn btn-light btn-small" type="submit">Contribute</button>
                    </form>
                @endif
                @if($membership->role === 'owner')
                    <form method="POST" action="{{ route('households.budgets.destroy', [$household, $budget]) }}" onsubmit="return confirm('Delete this shared budget and its contribution entries?')">@csrf @method('DELETE')<button class="btn btn-danger btn-small" type="submit">Delete</button></form>
                @endif
            </td></tr>
        @empty
            <tr><td colspan="5" class="muted">No shared budgets yet.</td></tr>
        @endforelse
        </tbody></table></div>
        <p class="muted" style="font-size:11px;margin-top:12px">Only amounts explicitly entered as shared contributions appear here. Personal income, expenses, wallets and transaction history are never included automatically.</p>

        <h3 class="section-heading" style="margin-top:22px">Recent membership activity</h3>
        <div class="table-wrap"><table><thead><tr><th>When</th><th>Event</th><th>Member reference</th></tr></thead><tbody>
        @forelse($household->activityEvents as $event)
            <tr><td>{{ $event->created_at?->timezone(config('app.timezone'))->format('d M Y, H:i') }}</td><td>{{ str_replace('_', ' ', ucfirst($event->action)) }}</td><td>{{ $event->subject_user_id ? 'User #'.$event->subject_user_id : '—' }}</td></tr>
        @empty
            <tr><td colspan="3" class="muted">No membership changes recorded yet.</td></tr>
        @endforelse
        </tbody></table></div>
    </section>
@empty
    <div class="card"><p class="muted">You have not joined any households yet. Create one or accept an invitation to get started.</p></div>
@endforelse

@if($ownedInvitations->isNotEmpty())
    <div class="card" style="margin-bottom:18px"><h2 class="section-heading">Pending invitations you created</h2>
        @foreach($ownedInvitations as $invitation)
            <div style="display:flex;justify-content:space-between;gap:10px;align-items:center;padding:8px 0;border-bottom:1px solid #edf0f5">
                <span>{{ $invitation->email }} · {{ ucfirst($invitation->role) }} · {{ $invitation->household->name }}</span>
                <form method="POST" action="{{ route('households.invitations.revoke', [$invitation->household_id, $invitation]) }}">@csrf @method('DELETE')<button class="btn btn-danger btn-small" type="submit">Revoke</button></form>
            </div>
        @endforeach
    </div>
@endif
@endsection

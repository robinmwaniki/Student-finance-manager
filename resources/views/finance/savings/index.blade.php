@extends('layouts.app')
@section('title','Savings')
@section('heading','Savings')
@section('content')
<div class="card" style="margin-bottom:18px"><div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap"><div><div class="eyebrow">Monthly contributions</div><div class="stat-value">@forelse($monthlyTotals as $total)<span style="display:inline-block;margin-right:12px">{{ $total->base_currency }} {{ number_format((float) $total->total, 2) }}</span>@empty<span class="muted">0.00</span>@endforelse</div></div><form method="GET" class="field" style="display:flex;align-items:end;gap:8px"><div><label for="month">Month</label><input id="month" type="month" name="month" value="{{ $month }}"></div><button class="btn" type="submit">Apply</button></form></div></div>
<div class="grid two-col">
<section class="card"><h2 class="section-heading">Create a savings goal</h2><form method="POST" action="{{ route('savings.goals.store') }}" class="grid" style="grid-template-columns:1fr 1fr;gap:12px">@csrf
<div class="field"><label for="goal-title">Goal name</label><input id="goal-title" name="title" maxlength="100" placeholder="e.g. Laptop" required></div>
<div class="field"><label for="goal-target">Target (KES)</label><input id="goal-target" name="target_amount" type="number" min="0.01" step="0.01" placeholder="Optional"></div>
<div class="field"><label for="goal-due">Target date</label><input id="goal-due" name="due_date" type="date" min="{{ now(config('app.timezone'))->toDateString() }}"></div>
<div class="field"><label for="goal-notes">Notes</label><input id="goal-notes" name="notes" maxlength="500" placeholder="Optional"></div><div><button class="btn" type="submit">+ Create goal</button></div></form></section>
<section class="card"><h2 class="section-heading">Record a contribution</h2><form method="POST" action="{{ route('savings.store') }}" class="grid" style="grid-template-columns:1fr 1fr;gap:12px">@csrf
<input type="hidden" name="submission_token" value="{{ $submissionToken }}">
<div class="field" style="grid-column:1/-1"><label for="contribution-goal">Savings goal</label><select id="contribution-goal" name="goal_id" onchange="document.getElementById('custom-goal').hidden=!!this.value"><option value="">General savings</option>@foreach($goals as $goal)<option value="{{ $goal->id }}">{{ $goal->title }}</option>@endforeach</select></div>
<div class="field" id="custom-goal"><label for="contribution-label">Description</label><input id="contribution-label" name="goal" maxlength="100" placeholder="e.g. Emergency fund"></div>
<div class="field"><label for="contribution-amount">Amount in selected currency</label><input id="contribution-amount" name="amount" type="number" min="0.01" step="0.01" value="{{ old('amount') }}" required></div>
<div class="field"><label for="contribution-currency">Currency</label><select id="contribution-currency" name="currency">@foreach($currencies as $currency)<option value="{{ $currency }}" @selected(old('currency', 'KES') === $currency)>{{ $currency }}</option>@endforeach</select></div>
@if(session('stale_savings_quote'))
<div class="field" style="grid-column:1/-1;border:1px solid #d6a84b;padding:10px;border-radius:8px">
<strong>Cached exchange rate requires confirmation</strong>
<p class="muted" style="font-size:12px">1 {{ session('stale_savings_quote.from') }} = {{ session('stale_savings_quote.rate_display_6') }} KES. Observation: {{ session('stale_savings_quote.updated_at') }}. Source: {{ session('stale_savings_quote.source') }}.</p>
<label><input type="checkbox" name="accept_stale_rate" value="1" required> I accept this cached rate for this contribution.</label>
</div>
@endif
<label style="grid-column:1/-1;font-size:11px;color:#9a5b0a"><input type="checkbox" name="accept_stale_rate" value="1" @checked(old('accept_stale_rate'))> Also accept a cached KES-to-reporting-currency rate if one is presented as stale.</label>
<div class="field"><label for="contribution-date">Date saved</label><input id="contribution-date" name="transaction_date" type="date" max="{{ now(config('app.timezone'))->toDateString() }}" value="{{ now(config('app.timezone'))->toDateString() }}" required></div>
<div><button class="btn" type="submit">+ Save contribution</button></div></form></section>
</div>
<section class="card" style="margin-top:18px"><h2 class="section-heading">Your goals</h2><div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(250px,1fr));gap:12px">
@forelse($goals as $goal) @php($progress = $goal->target_amount ? min(100, (float) $goal->current_amount / (float) $goal->target_amount * 100) : null)
<article style="border:1px solid #edf0f5;border-radius:10px;padding:15px"><div style="display:flex;justify-content:space-between;gap:10px"><strong>{{ $goal->title }}</strong><span class="muted" style="font-size:11px">{{ ucfirst($goal->status) }}</span></div>
<div style="font-size:12px;margin-top:9px">KES {{ number_format((float) $goal->current_amount, 2) }} @if($goal->target_amount)/ {{ number_format((float) $goal->target_amount, 2) }}@else saved @endif</div>
@if($progress !== null)<div style="height:7px;background:#edf0f5;border-radius:8px;margin:10px 0;overflow:hidden"><div style="height:100%;width:{{ $progress }}%;background:#526b9b;border-radius:8px"></div></div><div class="muted" style="font-size:11px">{{ number_format($progress, 1) }}% complete</div>@endif
@if($goal->due_date)<div class="muted" style="font-size:11px;margin-top:7px">Due {{ $goal->due_date->format('d M Y') }}</div>@endif
@php($plan = $goalPlans[$goal->id] ?? null)
@if($plan)
<div style="margin-top:12px;padding:10px;background:#f7f8fb;border-radius:8px">
    <strong style="font-size:12px">Contribution pace estimate</strong>
    @if($plan['status'] === 'target_reached')
        <p class="muted" style="font-size:11px;margin:6px 0 0">Target reached. No further contribution is required for this goal.</p>
    @elseif($plan['status'] === 'missing_target')
        <p class="muted" style="font-size:11px;margin:6px 0 0">Add a target amount to calculate a contribution pace.</p>
    @elseif($plan['status'] === 'missing_due_date')
        <p class="muted" style="font-size:11px;margin:6px 0 0">KES {{ $plan['remaining'] }} remains. Add a due date to calculate a contribution pace.</p>
    @elseif($plan['status'] === 'overdue')
        <p class="muted" style="font-size:11px;margin:6px 0 0">The due date has passed and KES {{ $plan['remaining'] }} remains. Update the due date if this goal is still active.</p>
    @else
        <p class="muted" style="font-size:11px;margin:6px 0 8px">KES {{ $plan['remaining'] }} remains across {{ $plan['days_remaining'] }} calendar days.</p>
        <div style="display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:6px">
            <div><span class="muted" style="font-size:10px">Daily</span><div style="font-size:12px;font-weight:700">KES {{ $plan['daily'] }}</div></div>
            <div><span class="muted" style="font-size:10px">Per 7 days</span><div style="font-size:12px;font-weight:700">KES {{ $plan['weekly'] }}</div></div>
            <div><span class="muted" style="font-size:10px">Per 30 days</span><div style="font-size:12px;font-weight:700">KES {{ $plan['monthly'] }}</div></div>
        </div>
    @endif
    <p class="muted" style="font-size:10px;line-height:1.5;margin:8px 0 0">Arithmetic estimates based on the remaining target and due date only. They are not an affordability assessment or guarantee, and no contribution is scheduled or recorded automatically.</p>
</div>
@endif
<details style="margin-top:12px"><summary style="cursor:pointer;color:#5365b5;font-size:12px;font-weight:700">Manage goal</summary>
<form method="POST" action="{{ route('savings.goals.update', $goal) }}" class="grid" style="gap:8px;padding:10px 0">@csrf @method('PUT')<input type="hidden" name="lock_version" value="{{ $goal->lock_version }}">
<div class="field"><label>Title</label><input name="title" value="{{ $goal->title }}" maxlength="100" required></div><div class="field"><label>Target amount</label><input name="target_amount" type="number" min="0.01" step="0.01" value="{{ $goal->target_amount }}"></div>
<div class="field"><label>Due date</label><input name="due_date" type="date" value="{{ $goal->due_date?->format('Y-m-d') }}"></div><div class="muted" style="font-size:11px;align-self:center">Status is calculated from contributions and the target amount.</div>
<div class="field"><label>Notes</label><input name="notes" value="{{ $goal->notes }}" maxlength="500"></div><button class="btn btn-small" type="submit">Update goal</button></form>
<form method="POST" action="{{ route('savings.goals.destroy', $goal) }}" onsubmit="return confirm('Delete this goal? Contributions will remain in your history.')">@csrf @method('DELETE')<input type="hidden" name="lock_version" value="{{ $goal->lock_version }}"><button class="btn btn-danger btn-small" type="submit">Delete goal</button></form></details></article>
@empty<p class="muted" style="font-size:12px">No savings goals yet. Create one above to track progress.</p>@endforelse</div></section>
<section class="card" style="margin-top:18px"><h2 class="section-heading">Contribution history</h2><div class="table-wrap"><table><thead><tr><th>Description / goal</th><th>Date</th><th>Amount</th><th>Manage</th></tr></thead><tbody>
@forelse($records as $record)<tr><td><strong>{{ $record->goal }}</strong>@if($record->savingsGoal)<div class="muted" style="font-size:10px">Linked goal</div>@endif</td><td>{{ $record->transaction_date->format('d M Y') }}</td><td class="amount">KES {{ number_format((float) $record->amount, 2) }}@if($record->original_currency && $record->original_currency !== 'KES')<div class="muted" style="font-size:10px">{{ $record->original_currency }} {{ number_format((float) $record->original_amount, 2) }} · rate {{ $record->exchange_rate }}<br>{{ $record->exchange_rate_source }} · {{ $record->exchange_rate_date?->format('d M Y') }}</div>@endif</td><td><details><summary style="cursor:pointer;color:#5365b5;font-weight:700">Edit</summary>
<form method="POST" action="{{ route('savings.update', $record) }}" class="grid" style="gap:8px;min-width:210px;padding:10px 0">@csrf @method('PUT')<input type="hidden" name="lock_version" value="{{ $record->lock_version }}">
<div class="field"><label>Goal</label><select name="goal_id"><option value="">General savings</option>@foreach($goals as $goal)<option value="{{ $goal->id }}" @selected($record->goal_id === $goal->id)>{{ $goal->title }}</option>@endforeach</select></div>
<div class="field"><label>Description (when not linked)</label><input name="goal" value="{{ $record->goal }}" maxlength="100"></div><div class="field"><label>Amount (KES)</label><input name="amount" type="number" min="0.01" step="0.01" value="{{ $record->amount }}" @readonly(($record->original_currency ?? 'KES') !== 'KES') required>@if(($record->original_currency ?? 'KES') !== 'KES')<small class="muted">Foreign-currency snapshot is locked to preserve its original rate.</small>@endif</div>
<div class="field"><label>Date</label><input name="transaction_date" type="date" value="{{ $record->transaction_date->format('Y-m-d') }}" required></div><label class="muted" style="font-size:11px"><input type="checkbox" name="accept_stale_rate" value="1"> Accept a cached reporting rate if the server identifies it as stale.</label><button class="btn btn-small" type="submit">Update</button></form>
<form method="POST" action="{{ route('savings.destroy', $record) }}" onsubmit="return confirm('Delete this contribution?')">@csrf @method('DELETE')<input type="hidden" name="lock_version" value="{{ $record->lock_version }}"><button class="btn btn-danger btn-small" type="submit">Delete</button></form>
</details></td></tr>
@empty<tr><td colspan="4" class="muted">No savings contributions for this month.</td></tr>@endforelse</tbody></table></div>{{ $records->links('pagination::simple-tailwind') }}</section>
@endsection

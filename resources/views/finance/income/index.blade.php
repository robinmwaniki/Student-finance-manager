@extends('layouts.app')
@section('title','Income')
@section('heading','Income')
@section('content')
<div class="card" style="margin-bottom:18px"><div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap"><div><div class="eyebrow">Monthly received</div><div class="stat-value">KES {{ number_format((float)$total,2) }}</div></div><form method="GET" class="field" style="display:flex;align-items:end;gap:8px"><div><label for="month">Month</label><input id="month" type="month" name="month" value="{{ $month }}"></div><button class="btn" type="submit">Apply</button></form></div></div>
<div class="card" style="margin-bottom:18px"><div style="display:flex;justify-content:space-between;align-items:center;gap:10px"><h2 class="section-heading">Add income</h2><a class="btn btn-light" href="{{ route('categories.index') }}">Manage categories & tags</a></div>
<form method="POST" action="{{ route('income.store') }}" class="form-grid" data-offline-queue="income">@csrf<input type="hidden" name="submission_token" value="{{ old('submission_token', $submissionToken) }}">
<div class="field"><label for="source">Income source</label><input id="source" name="source" maxlength="100" placeholder="e.g. Allowance, salary" value="{{ old('source') }}" required></div>
<div class="field"><label for="income-category">Category (optional)</label><input id="income-category" name="category" list="income-category-options" maxlength="50" placeholder="e.g. Salary"><datalist id="income-category-options">@foreach($categories as $category)<option value="{{ $category->name }}">@endforeach</datalist></div>
<div class="field"><label for="amount">Original amount</label><input id="amount" name="amount" type="number" min="0.01" step="0.01" placeholder="0.00" value="{{ old('amount') }}" required></div>
<div class="field"><label for="currency">Currency</label><select id="currency" name="currency">@foreach($currencies as $currency)<option value="{{ $currency }}" @selected(old('currency', 'KES') === $currency)>{{ $currency }}</option>@endforeach</select><small id="income-currency-rate-hint" class="muted">KES income is stored 1:1. Foreign currency is converted to KES using a dated reference rate.</small></div>
<div class="field"><label for="income-wallet">Deposit to wallet</label><select id="income-wallet" name="wallet_id" required>@foreach($wallets as $wallet)<option value="{{ $wallet->id }}" @selected(old('wallet_id', $wallet->is_default ? $wallet->id : null) == $wallet->id)>{{ $wallet->name }}</option>@endforeach</select></div>
<div class="field"><label for="transaction_date">Date received</label><input id="transaction_date" name="transaction_date" type="date" max="{{ now(config('app.timezone'))->toDateString() }}" value="{{ old('transaction_date',now(config('app.timezone'))->toDateString()) }}" required></div>
<div class="field"><label for="tag">Tag (optional)</label><input id="tag" name="tag" list="income-tag-options" maxlength="50" placeholder="e.g. Part-time"><datalist id="income-tag-options">@foreach($tags as $tag)<option value="{{ $tag->name }}">@endforeach</datalist></div>
<div><button class="btn" type="submit">+ Save income</button></div>
@if(session('stale_income_quote'))<label style="grid-column:1/-1;font-size:11px;color:#9a5b0a"><input type="checkbox" name="accept_stale_rate" value="1"> Accept cached rate: 1 {{ session('stale_income_quote.from') }} = {{ session('stale_income_quote.rate_display_6') }} KES (observed {{ session('stale_income_quote.updated_at') }}, retrieved {{ session('stale_income_quote.retrieved_at') }})</label>@endif
<label style="grid-column:1/-1;font-size:11px;color:#9a5b0a"><input type="checkbox" name="accept_stale_rate" value="1" @checked(old('accept_stale_rate'))> Also accept a cached KES-to-reporting-currency rate if one is presented above as stale.</label>
</form></div>
<div class="card"><h2 class="section-heading">Income records</h2><div class="table-wrap"><table><thead><tr><th>Source</th><th>Category</th><th>Date</th><th>Tag</th><th>Amount</th><th>Manage</th></tr></thead><tbody>
@forelse($records as $record)
<tr><td><strong>{{ $record->source }}</strong></td><td>{{ $record->category ?: '—' }}</td><td>{{ $record->transaction_date->format('d M Y') }}</td><td>{{ $record->tag ?: '—' }}</td><td class="amount">KES {{ $record->amount_display }}@if($record->original_currency && $record->original_currency !== 'KES')<small class="muted" style="display:block">{{ $record->original_amount_display }} {{ $record->original_currency }} × {{ $record->exchange_rate_display }} · Observed {{ $record->exchange_rate_date?->format('d M Y') ?? 'Not recorded' }} · Retrieved {{ $record->exchange_rate_retrieved_at?->format('d M Y H:i') ?? 'Not recorded' }} · {{ $record->exchange_rate_source }}</small>@endif</td><td><details><summary style="cursor:pointer;color:#5365b5;font-weight:700">Edit</summary>
<form method="POST" action="{{ route('income.update',$record) }}" style="min-width:210px;padding:12px 0">@csrf @method('PUT')<input type="hidden" name="lock_version" value="{{ $record->lock_version }}">
<div class="field" style="margin-bottom:8px"><label>Source</label><input name="source" value="{{ $record->source }}" maxlength="100" required></div>
<div class="field" style="margin-bottom:8px"><label>Category</label><input name="category" list="income-category-options" value="{{ $record->category }}" maxlength="50"></div>
<div class="field" style="margin-bottom:8px"><label>Amount (KES)</label><input name="amount" type="number" min="0.01" step="0.01" value="{{ $record->amount }}" required @readonly($record->original_currency !== 'KES')></div>
@if($record->original_currency !== 'KES')<small class="muted">Foreign-currency amount and its historical rate are locked to preserve the original snapshot.</small>@endif
<div class="field" style="margin-bottom:8px"><label>Date</label><input name="transaction_date" type="date" value="{{ $record->transaction_date->format('Y-m-d') }}" required></div>
<div class="field" style="margin-bottom:8px"><label>Tag</label><input name="tag" list="income-tag-options" value="{{ $record->tag }}"></div><label class="muted" style="font-size:11px"><input type="checkbox" name="accept_stale_rate" value="1"> Accept a cached reporting rate if the server identifies it as stale.</label><button class="btn btn-small" type="submit">Update</button></form>
<form method="POST" action="{{ route('income.destroy',$record) }}" onsubmit="return confirm('Delete this income record?')">@csrf @method('DELETE')<input type="hidden" name="lock_version" value="{{ $record->lock_version }}"><button class="btn btn-danger btn-small" type="submit">Delete</button></form>
</details></td></tr>
@empty<tr><td colspan="6" class="muted">No income records for this month.</td></tr>@endforelse
</tbody></table></div>{{ $records->links('pagination::simple-tailwind') }}</div>
@endsection

@push('scripts')
<script>
(() => {
    const select = document.getElementById('currency');
    const hint = document.getElementById('income-currency-rate-hint');
    if (!select || !hint) return;
    const endpoint = @json(route('tools.rate'));
    const refreshRate = async () => {
        if (select.value === 'KES') {
            hint.textContent = '1 KES = 1 KES. The amount is stored without conversion.';
            return;
        }
        hint.textContent = 'Loading reference rate…';
        try {
            const response = await fetch(endpoint + '?from=' + encodeURIComponent(select.value) + '&to=KES', { headers: { Accept: 'application/json' } });
            const quote = await response.json();
            if (!response.ok) throw new Error(quote.message || 'Rate unavailable');
            hint.textContent = '1 ' + quote.from + ' = ' + Number(quote.rate).toFixed(6) + ' KES · Updated ' + quote.updated_at + (quote.stale ? ' · CACHED / STALE' : ' · ' + quote.source);
        } catch (error) {
            hint.textContent = 'Exchange rate unavailable. You can still record this income in KES.';
        }
    };
    select.addEventListener('change', refreshRate);
    refreshRate();
})();
</script>
@endpush

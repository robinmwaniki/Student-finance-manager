@extends('layouts.app')
@section('title', 'Review transaction import')
@section('heading', 'Review transaction import')
@section('content')
<div class="grid stats" style="margin-bottom:18px">
    <div class="card"><div class="stat-label">Transactions to import</div><div class="stat-value">{{ count($rows) }}</div></div>
    <div class="card"><div class="stat-label">Income records</div><div class="stat-value">{{ $incomeCount }}</div></div>
    <div class="card"><div class="stat-label">Expense records</div><div class="stat-value">{{ $expenseCount }}</div></div>
    <div class="card"><div class="stat-label">Combined amount</div><div class="stat-value">KES {{ $totalDisplay }}</div></div>
</div>
<div class="card">
    <h2 class="section-heading">Review and categorise your transactions</h2>
    <p class="muted" style="font-size:12px">Nothing has been saved yet. Check the date, description, type and amount. Income and expense categories can be mapped to an existing category or kept as a new category.</p>
    @if($unmatchedCategories->isNotEmpty())
        <div class="alert alert-error" role="alert"><strong>Unmatched categories need review.</strong> These imported labels are not in your category list: {{ $unmatchedCategories->join(', ') }}. Choose an existing category or explicitly confirm that each unmatched label should become a new category.</div>
    @endif
    <form method="POST" action="{{ route('imports.confirm', $batch) }}">
        @csrf
        <div class="table-wrap"><table><thead><tr><th>Type</th><th>Date</th><th>Description</th><th>Category</th><th>Tag</th><th>Amount</th></tr></thead><tbody>
        @foreach($rows as $index => $row)
        <tr>
            <td><span class="badge">{{ ucfirst($row['type']) }}</span></td>
            <td>{{ $row['date'] }}</td>
            <td>{{ $row['description'] }}</td>
            <td>
                @php($rowCategories = $row['type'] === 'income' ? $incomeCategories : $expenseCategories)
                @php($suggestedCategory = $suggestions[$index]['category'] ?? null)
                <select name="categories[{{ $index }}]" aria-label="Category for {{ $row['description'] }}" style="min-width:145px;max-width:190px">
                    <option value="" @selected(trim($row['category'] ?? '') === '' && $suggestedCategory === null)>No category</option>
                    @if(trim($row['category'] ?? '') !== '' && !in_array($row['category'], $rowCategories, true))
                        <option value="{{ $row['category'] }}" selected>Keep imported label: {{ $row['category'] }}</option>
                    @endif
                    @foreach($rowCategories as $category)
                        <option value="{{ $category }}" @selected(($row['category'] ?? '') === $category || (trim($row['category'] ?? '') === '' && $suggestedCategory === $category))>{{ $category }}</option>
                    @endforeach
                </select>
                @if(isset($suggestions[$index]))
                    <small class="muted" style="display:block;margin-top:4px">Suggested · {{ $suggestions[$index]['reason'] }}. Review or change before importing.</small>
                @endif
            </td>
            <td>{{ $row['tag'] ?: '—' }}</td>
            <td class="amount">KES {{ number_format((int) explode('.', $row['amount'], 2)[0], 0) }}.{{ str_pad(explode('.', $row['amount'], 2)[1] ?? '', 2, '0') }}</td>
        </tr>
        @endforeach
        </tbody></table></div>
        @if($unmatchedCategories->isNotEmpty())
            <label style="display:block;margin-top:14px;font-size:12px;color:#9a5b0a"><input type="checkbox" name="confirm_unmatched_categories" value="1" required> I reviewed the unmatched categories and confirm the selected mappings (including creating new categories where selected).</label>
        @endif
        <label style="display:block;margin-top:14px;font-size:12px"><input type="checkbox" name="accept_stale_rate" value="1"> If a historical exchange rate is unavailable and a cached rate is offered, I explicitly accept using that cached rate for this import.</label>
        <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:20px">
            <button class="btn" type="submit">Confirm and import {{ count($rows) }} transactions</button>
        </div>
    </form>
    <form method="POST" action="{{ route('imports.cancel', $batch) }}" style="margin-top:10px">
        @csrf
        @method('DELETE')
        <button class="btn btn-light" type="submit">Discard preview</button>
    </form>
</div>
@endsection

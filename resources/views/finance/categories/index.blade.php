@extends('layouts.app')
@section('title', 'Categories and tags')
@section('heading', 'Categories and tags')
@section('content')
<div class="card" style="margin-bottom:18px">
    <h2 class="section-heading">Create category</h2>
    <p class="muted">Categories are private to your account. Archiving hides a category from new transactions but does not alter historical records.</p>
    <form method="POST" action="{{ route('categories.store') }}" class="form-grid">
        @csrf
        <div class="field"><label for="category-type">Applies to</label><select id="category-type" name="type" required><option value="expense">Expenses</option><option value="income">Income</option></select></div>
        <div class="field"><label for="category-name">Name</label><input id="category-name" name="name" maxlength="50" required placeholder="e.g. School fees"></div>
        <div class="field"><label for="category-color">Color</label><input id="category-color" name="color" type="color" value="#64748b" required></div>
        <div class="field"><label for="category-icon">Icon (optional)</label><input id="category-icon" name="icon" maxlength="32" placeholder="e.g. 🎓"></div>
        <div><button class="btn" type="submit">Add category</button></div>
    </form>
</div>
<div class="card" style="margin-bottom:18px">
    <h2 class="section-heading">Your categories</h2>
    <div class="table-wrap"><table><thead><tr><th>Category</th><th>Type</th><th>Status</th><th>Actions</th></tr></thead><tbody>
    @forelse($categories as $category)
        <tr>
            <td><span style="display:inline-flex;align-items:center;gap:8px"><span aria-hidden="true" style="width:12px;height:12px;border-radius:50%;background:{{ $category->color }}"></span><strong>{{ $category->icon }} {{ $category->name }}</strong></span>@if($category->is_default)<small class="muted"> · Built-in</small>@endif</td>
            <td>{{ ucfirst($category->type) }}</td>
            <td>{{ $category->archived_at ? 'Archived' : 'Active' }}</td>
            <td>
                @if(!$category->archived_at)
                    <details><summary style="cursor:pointer;color:#5365b5;font-weight:700">Edit</summary>
                        <form method="POST" action="{{ route('categories.update', $category) }}" style="min-width:190px;padding:10px 0">@csrf @method('PUT')<input type="hidden" name="lock_version" value="{{ $category->lock_version }}">
                            <div class="field"><label>Name</label><input name="name" maxlength="50" value="{{ $category->name }}" required></div>
                            <div class="field"><label>Color</label><input name="color" type="color" value="{{ $category->color }}" required></div>
                            <div class="field"><label>Icon</label><input name="icon" maxlength="32" value="{{ $category->icon }}"></div>
                            <button class="btn btn-small" type="submit">Save changes</button>
                        </form>
                    </details>
                    <form method="POST" action="{{ route('categories.archive', $category) }}" onsubmit="return confirm('Archive this category? Existing transactions will remain unchanged.')">@csrf @method('PATCH')<button class="btn btn-light btn-small" type="submit">Archive</button></form>
                @else
                    <span class="muted">Historical use only</span>
                @endif
            </td>
        </tr>
    @empty
        <tr><td colspan="4" class="muted">No categories yet.</td></tr>
    @endforelse
    </tbody></table></div>
</div>
<div class="card">
    <h2 class="section-heading">Reusable tags</h2>
    <p class="muted">Tags are normalized to prevent duplicates caused by differences in capitalization or extra spaces.</p>
    <form method="POST" action="{{ route('tags.store') }}" class="form-grid" style="margin-bottom:18px">@csrf
        <div class="field"><label for="tag-name">Tag name</label><input id="tag-name" name="name" maxlength="50" required placeholder="e.g. Campus"></div>
        <div><button class="btn" type="submit">Add tag</button></div>
    </form>
    <div class="table-wrap"><table><thead><tr><th>Tag</th><th>Status</th><th>Actions</th></tr></thead><tbody>
    @forelse($tags as $tag)
        <tr><td><strong>{{ $tag->name }}</strong></td><td>{{ $tag->archived_at ? 'Archived' : 'Active' }}</td><td>
            @if(!$tag->archived_at)
                <details><summary style="cursor:pointer;color:#5365b5;font-weight:700">Edit</summary><form method="POST" action="{{ route('tags.update', $tag) }}" style="padding:8px 0">@csrf @method('PUT')<input type="hidden" name="lock_version" value="{{ $tag->lock_version }}"><input name="name" maxlength="50" value="{{ $tag->name }}" required><button class="btn btn-small" type="submit">Save</button></form></details>
                <form method="POST" action="{{ route('tags.archive', $tag) }}" onsubmit="return confirm('Archive this tag? Existing transaction labels will remain unchanged.')">@csrf @method('PATCH')<button class="btn btn-light btn-small" type="submit">Archive</button></form>
            @else
                <span class="muted">Historical use only</span>
            @endif
        </td></tr>
    @empty
        <tr><td colspan="3" class="muted">No tags yet.</td></tr>
    @endforelse
    </tbody></table></div>
</div>
@endsection

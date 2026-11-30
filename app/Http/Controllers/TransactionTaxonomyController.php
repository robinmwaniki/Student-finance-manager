<?php

namespace App\Http\Controllers;

use App\Services\TransactionTaxonomyService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class TransactionTaxonomyController extends Controller
{
    public function index(Request $request, TransactionTaxonomyService $taxonomy): View
    {
        $taxonomy->ensureDefaults($request->user());

        return view('finance.categories.index', [
            'categories' => $request->user()->transactionCategories()->orderBy('type')->orderBy('name')->get(),
            'tags' => $request->user()->transactionTags()->orderBy('name')->get(),
        ]);
    }

    public function storeCategory(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:income,expense'],
            'name' => ['required', 'string', 'max:50', 'not_regex:/^\\s*$/'],
            'color' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'icon' => ['nullable', 'string', 'max:32'],
        ]);

        $name = Str::squish($data['name']);
        $normalized = Str::lower($name);
        if ($request->user()->transactionCategories()->where('type', $data['type'])->where('normalized_name', $normalized)->exists()) {
            return back()->withErrors(['name' => 'A category with this name already exists for this transaction type.'])->withInput();
        }

        $request->user()->transactionCategories()->create([
            'type' => $data['type'],
            'name' => $name,
            'normalized_name' => $normalized,
            'color' => $data['color'],
            'icon' => $data['icon'] ?? null,
        ]);

        return back()->with('success', 'Category created.');
    }

    public function updateCategory(Request $request, int $category): RedirectResponse
    {
        $record = $request->user()->transactionCategories()->whereKey($category)->firstOrFail();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:50', 'not_regex:/^\\s*$/'],
            'color' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'icon' => ['nullable', 'string', 'max:32'],
            'lock_version' => ['required', 'integer', 'min:0'],
        ]);

        $name = Str::squish($data['name']);
        $normalized = Str::lower($name);
        if ($request->user()->transactionCategories()->where('type', $record->type)->where('normalized_name', $normalized)->where('id', '!=', $record->id)->exists()) {
            return back()->withErrors(['name' => 'A category with this name already exists for this transaction type.'])->withInput();
        }

        $updated = $request->user()->transactionCategories()
            ->whereKey($record->id)
            ->where('lock_version', (int) $data['lock_version'])
            ->update([
                'name' => $name,
                'normalized_name' => $normalized,
                'color' => $data['color'],
                'icon' => $data['icon'] ?? null,
                'lock_version' => DB::raw('lock_version + 1'),
            ]);
        abort_unless($updated === 1, 409, 'This category changed after you opened it. Refresh the page and apply your changes again.');

        return back()->with('success', 'Category updated. Existing transaction labels are unchanged.');
    }

    public function archiveCategory(Request $request, int $category): RedirectResponse
    {
        $record = $request->user()->transactionCategories()->whereKey($category)->firstOrFail();
        if ($record->archived_at === null) {
            $record->update(['archived_at' => now()]);
        }

        return back()->with('success', 'Category archived. Existing transaction history was preserved.');
    }

    public function storeTag(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:50', 'not_regex:/^\\s*$/']]);
        $name = Str::squish($data['name']);
        $normalized = Str::lower($name);
        if ($request->user()->transactionTags()->where('normalized_name', $normalized)->exists()) {
            return back()->withErrors(['name' => 'A tag with this name already exists.'])->withInput();
        }

        $request->user()->transactionTags()->create([
            'name' => $name,
            'normalized_name' => $normalized,
        ]);

        return back()->with('success', 'Tag created.');
    }

    public function updateTag(Request $request, int $tag): RedirectResponse
    {
        $record = $request->user()->transactionTags()->whereKey($tag)->firstOrFail();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:50', 'not_regex:/^\\s*$/'],
            'lock_version' => ['required', 'integer', 'min:0'],
        ]);
        $name = Str::squish($data['name']);
        $normalized = Str::lower($name);
        if ($request->user()->transactionTags()->where('normalized_name', $normalized)->where('id', '!=', $record->id)->exists()) {
            return back()->withErrors(['name' => 'A tag with this name already exists.'])->withInput();
        }

        $updated = $request->user()->transactionTags()
            ->whereKey($record->id)
            ->where('lock_version', (int) $data['lock_version'])
            ->update([
                'name' => $name,
                'normalized_name' => $normalized,
                'lock_version' => DB::raw('lock_version + 1'),
            ]);
        abort_unless($updated === 1, 409, 'This tag changed after you opened it. Refresh the page and apply your changes again.');

        return back()->with('success', 'Tag updated. Existing transaction labels are unchanged.');
    }

    public function archiveTag(Request $request, int $tag): RedirectResponse
    {
        $record = $request->user()->transactionTags()->whereKey($tag)->firstOrFail();
        if ($record->archived_at === null) {
            $record->update(['archived_at' => now()]);
        }

        return back()->with('success', 'Tag archived. Existing transaction history was preserved.');
    }
}

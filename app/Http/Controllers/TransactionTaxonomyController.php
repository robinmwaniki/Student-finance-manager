<?php

namespace App\Http\Controllers;

use App\Models\TransactionCategory;
use App\Models\TransactionTag;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class TransactionTaxonomyController extends Controller
{
    private const DEFAULT_CATEGORIES = [
        'expense' => ['Food & Groceries', 'Transport', 'Housing', 'Utilities', 'Airtime & Data', 'Health', 'Education', 'Entertainment', 'Shopping', 'Debt & Loans', 'Other'],
        'income' => ['Salary', 'Business', 'Allowance', 'Gift', 'Investment', 'Other'],
    ];

    public function index(Request $request): View
    {
        $this->ensureDefaults($request);

        return view('finance.categories.index', [
            'categories' => $request->user()->transactionCategories()->orderBy('type')->orderBy('name')->get(),
            'tags' => $request->user()->transactionTags()->orderBy('name')->get(),
        ]);
    }

    public function storeCategory(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(['income', 'expense'])],
            'name' => ['required', 'string', 'max:50'],
            'color' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'icon' => ['nullable', 'string', 'max:32'],
        ]);

        $name = Str::squish($data['name']);
        $normalized = Str::lower($name);
        $request->user()->transactionCategories()->create([
            'type' => $data['type'],
            'name' => $name,
            'normalized_name' => $normalized,
            'color' => $data['color'],
            'icon' => $data['icon'] ?: null,
        ]);

        return back()->with('success', 'Category created.');
    }

    public function updateCategory(Request $request, int $category): RedirectResponse
    {
        $record = $request->user()->transactionCategories()->whereKey($category)->firstOrFail();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:50'],
            'color' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'icon' => ['nullable', 'string', 'max:32'],
        ]);

        $name = Str::squish($data['name']);
        $record->update([
            'name' => $name,
            'normalized_name' => Str::lower($name),
            'color' => $data['color'],
            'icon' => $data['icon'] ?: null,
        ]);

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
        $data = $request->validate(['name' => ['required', 'string', 'max:50']]);
        $name = Str::squish($data['name']);
        $request->user()->transactionTags()->create([
            'name' => $name,
            'normalized_name' => Str::lower($name),
        ]);

        return back()->with('success', 'Tag created.');
    }

    public function updateTag(Request $request, int $tag): RedirectResponse
    {
        $record = $request->user()->transactionTags()->whereKey($tag)->firstOrFail();
        $data = $request->validate(['name' => ['required', 'string', 'max:50']]);
        $name = Str::squish($data['name']);
        $record->update(['name' => $name, 'normalized_name' => Str::lower($name)]);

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

    private function ensureDefaults(Request $request): void
    {
        foreach (self::DEFAULT_CATEGORIES as $type => $names) {
            foreach ($names as $name) {
                $request->user()->transactionCategories()->firstOrCreate(
                    ['type' => $type, 'normalized_name' => Str::lower($name)],
                    ['name' => $name, 'color' => '#64748b', 'is_default' => true],
                );
            }
        }
    }
}

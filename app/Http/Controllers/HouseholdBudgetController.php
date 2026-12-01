<?php

namespace App\Http\Controllers;

use App\Models\Household;
use App\Models\HouseholdMembership;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class HouseholdBudgetController extends Controller
{
    public function store(Request $request, int $household): RedirectResponse
    {
        DB::transaction(function () use ($request, $household): void {
            $membership = $this->lockedMembership($request, $household);
            abort_unless(in_array($membership->role, ['owner', 'editor'], true), 403);

            $data = $request->validate([
                'category' => ['required', 'string', 'max:50', Rule::unique('household_budgets')->where(fn ($query) => $query->where('household_id', $household)->where('budget_month', $request->input('budget_month')))],
                'budget_month' => ['required', 'date_format:Y-m'],
                'limit_amount' => ['required', 'numeric', 'gt:0', 'max:999999999999.99'],
            ]);

            $membership->household->budgets()->create([
                ...$data,
                'created_by' => $request->user()->id,
            ]);
        });

        return back()->with('success', 'Shared household budget created.');
    }

    public function contribute(Request $request, int $household, int $budget): RedirectResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999999.99'],
            'contribution_date' => ['required', 'date', 'before_or_equal:today'],
            'note' => ['nullable', 'string', 'max:120'],
        ]);

        DB::transaction(function () use ($request, $household, $budget, $data): void {
            $membership = $this->lockedMembership($request, $household);
            abort_unless(in_array($membership->role, ['owner', 'editor'], true), 403);
            $record = $membership->household->budgets()->whereKey($budget)->lockForUpdate()->firstOrFail();
            $record->contributions()->create([
                ...$data,
                'user_id' => $request->user()->id,
            ]);
        });

        return back()->with('success', 'Shared contribution recorded.');
    }

    public function destroy(Request $request, int $household, int $budget): RedirectResponse
    {
        DB::transaction(function () use ($request, $household, $budget): void {
            $membership = $this->lockedMembership($request, $household);
            abort_unless($membership->role === 'owner', 403);
            $membership->household->budgets()->whereKey($budget)->lockForUpdate()->firstOrFail()->delete();
        });

        return back()->with('success', 'Shared budget removed.');
    }

    private function lockedMembership(Request $request, int $household): HouseholdMembership
    {
        Household::query()->whereKey($household)->lockForUpdate()->firstOrFail();

        return HouseholdMembership::query()
            ->where('household_id', $household)
            ->where('user_id', $request->user()->id)
            ->lockForUpdate()
            ->firstOrFail()
            ->load('household');
    }
}

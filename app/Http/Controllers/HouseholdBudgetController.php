<?php

namespace App\Http\Controllers;

use App\Models\Household;
use App\Models\HouseholdBudgetContribution;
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
            'amount' => ['required', 'numeric', 'regex:/^\\d{1,12}(?:\\.\\d{1,2})?$/', 'gt:0', 'max:999999999999.99'],
            'contribution_date' => ['required', 'date', 'before_or_equal:today'],
            'note' => ['nullable', 'string', 'max:120'],
            'idempotency_key' => ['required', 'uuid'],
        ]);

        DB::transaction(function () use ($request, $household, $budget, $data): void {
            $membership = $this->lockedMembership($request, $household);
            abort_unless(in_array($membership->role, ['owner', 'editor'], true), 403);

            // Serialize this user's submissions so a retry using the same key cannot race
            // another request for a different budget.
            $request->user()->newQuery()->whereKey($request->user()->id)->lockForUpdate()->firstOrFail();

            $existing = HouseholdBudgetContribution::query()
                ->where('user_id', $request->user()->id)
                ->where('idempotency_key', $data['idempotency_key'])
                ->first();

            $record = $membership->household->budgets()->whereKey($budget)->lockForUpdate()->firstOrFail();
            $amount = $this->normalizeAmount((string) $data['amount']);
            $note = $data['note'] ?? null;

            if ($existing) {
                $samePayload = (int) $existing->household_budget_id === (int) $record->id
                    && $this->normalizeAmount((string) $existing->amount) === $amount
                    && $existing->contribution_date->toDateString() === $data['contribution_date']
                    && $existing->note === $note;

                abort_unless($samePayload, 409, 'This submission token has already been used for a different contribution.');

                return;
            }

            $record->contributions()->create([
                'user_id' => $request->user()->id,
                'amount' => $amount,
                'contribution_date' => $data['contribution_date'],
                'note' => $note,
                'idempotency_key' => $data['idempotency_key'],
            ]);
        });

        return back()->with('success', 'Shared contribution recorded. Repeated submissions will not create duplicates.');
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

    private function normalizeAmount(string $amount): string
    {
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        $whole = ltrim($whole, '0') ?: '0';

        return $whole.'.'.str_pad($fraction, 2, '0');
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

<?php

namespace App\Http\Controllers;

use App\Services\TransactionTaxonomyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class IncomeController extends Controller
{
    public function index(Request $request, TransactionTaxonomyService $taxonomy): View
    {
        $month = $request->query('month', now(config('app.timezone'))->format('Y-m'));
        abort_unless(preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month), 404);

        $start = $month.'-01';
        $end = now()->parse($start)->endOfMonth()->toDateString();
        $query = $request->user()->income()
            ->whereBetween('transaction_date', [$start, $end]);

        $summary = (clone $query)
            ->selectRaw('COUNT(*) AS record_count, COALESCE(SUM(amount), 0) AS total')
            ->first();
        $page = LengthAwarePaginator::resolveCurrentPage();
        $perPage = 15;
        $records = new LengthAwarePaginator(
            (clone $query)->latest('transaction_date')->forPage($page, $perPage)->get(),
            (int) $summary->record_count,
            $perPage,
            $page,
            ['path' => LengthAwarePaginator::resolveCurrentPath(), 'query' => $request->query()],
        );

        return view('finance.income.index', [
            'records' => $records,
            'month' => $month,
            'total' => $summary->total,
            'submissionToken' => (string) Str::uuid(),
            'wallets' => $request->user()->wallets()->orderByDesc('is_default')->orderBy('name')->get(),
            'categories' => $taxonomy->activeCategories($request->user(), 'income'),
            'tags' => $taxonomy->activeTags($request->user()),
        ]);
    }

    public function store(Request $request, TransactionTaxonomyService $taxonomy): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'submission_token' => ['required', 'uuid'],
            'offline_owner_id' => ['sometimes', 'integer'],
            'wallet_id' => ['nullable', 'integer'],
            'source' => ['required', 'string', 'max:100'],
            'category' => ['nullable', 'string', 'max:50'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2', 'max:999999999999'],
            'transaction_date' => ['required', 'date', 'before_or_equal:today'],
            'tag' => ['nullable', 'string', 'max:50'],
        ]);

        if (isset($data['offline_owner_id']) && (string) $data['offline_owner_id'] !== (string) $request->user()->getAuthIdentifier()) {
            return response()->json(['message' => 'The signed-in account changed. Sign in to the original account before syncing this pending transaction.'], 409);
        }

        unset($data['offline_owner_id']);
        $token = $data['submission_token'];
        $wallet = isset($data['wallet_id'])
            ? $request->user()->wallets()->whereKey($data['wallet_id'])->first()
            : $request->user()->wallets()->where('is_default', true)->first();
        abort_unless($wallet, 404);

        $category = $taxonomy->resolveCategory($request->user(), 'income', $data['category'] ?? null);
        $data['category_id'] = $category?->id;
        $taxonomy->resolveTag($request->user(), $data['tag'] ?? null);
        unset($data['submission_token'], $data['wallet_id']);

        $record = $request->user()->income()->firstOrCreate(['submission_token' => $token], [...$data, 'wallet_id' => $wallet->id]);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Income record saved.', 'record_id' => $record->getKey(), 'sound_event' => $record->wasRecentlyCreated ? 'income_saved' : null], 201);
        }

        $response = back()->with('success', 'Income record saved.');

        return $record->wasRecentlyCreated ? $response->with('sound_event', 'income_saved') : $response;
    }

    public function update(Request $request, int $income, TransactionTaxonomyService $taxonomy): RedirectResponse
    {
        $data = $request->validate([
            'lock_version' => ['required', 'integer', 'min:0'],
            'source' => ['required', 'string', 'max:100'],
            'category' => ['nullable', 'string', 'max:50'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2', 'max:999999999999'],
            'transaction_date' => ['required', 'date', 'before_or_equal:today'],
            'tag' => ['nullable', 'string', 'max:50'],
        ]);

        $request->user()->income()->whereKey($income)->firstOrFail();
        if (array_key_exists('category', $data)) {
            $category = $taxonomy->resolveCategory($request->user(), 'income', $data['category']);
            $data['category_id'] = $category?->id;
        }
        $taxonomy->resolveTag($request->user(), $data['tag'] ?? null);

        $expectedVersion = (int) $data['lock_version'];
        unset($data['lock_version']);

        // Income capture remains KES-only. Keep its immutable currency snapshot
        // aligned when a user edits the KES amount or transaction details.
        $data['original_amount'] = $data['amount'];
        $data['original_currency'] = 'KES';
        $data['exchange_rate'] = '1.0000000000';
        $data['converted_amount'] = $data['amount'];
        $data['exchange_rate_updated_at'] = null;
        $data['exchange_rate_source'] = 'Same currency';
        $data['base_currency'] = 'KES';

        $updated = $request->user()->income()
            ->whereKey($income)
            ->where('lock_version', $expectedVersion)
            ->update([...$data, 'lock_version' => DB::raw('lock_version + 1')]);

        abort_unless($updated === 1, 409, 'This income record changed after you opened it. Refresh the page and apply your changes again.');

        return back()->with('success', 'Income record updated.');
    }

    public function destroy(Request $request, int $income): RedirectResponse
    {
        $data = $request->validate(['lock_version' => ['required', 'integer', 'min:0']]);
        $request->user()->income()->whereKey($income)->firstOrFail();

        $deleted = $request->user()->income()
            ->whereKey($income)
            ->where('lock_version', (int) $data['lock_version'])
            ->delete();

        abort_unless($deleted === 1, 409, 'This income record changed after you opened it. Refresh the page before deleting it.');

        return back()->with('success', 'Income record deleted.');
    }
}

<?php

namespace App\Http\Controllers;

use App\Services\BudgetThresholdAlertService;
use App\Services\CurrencyRateService;
use App\Services\FinancialAuditRecorder;
use App\Services\DecimalMathService;
use App\Services\ReportingCurrencySnapshotService;
use App\Services\TransactionTaxonomyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class ExpenseController extends Controller
{
    public function index(Request $request, CurrencyRateService $currencies, TransactionTaxonomyService $taxonomy, DecimalMathService $decimal): View
    {
        $month = $request->query('month', now(config('app.timezone'))->format('Y-m'));
        abort_unless(preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month), 404);
        $start = $month.'-01';
        $end = now()->parse($start)->endOfMonth()->toDateString();

        $query = $request->user()->expenses()
            ->whereBetween('transaction_date', [$start, $end]);

        // Fetch the exact paginator count and monthly total in one aggregate
        // query, then retrieve only the requested page of transaction rows.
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
        $total = (string) $summary->total;
        $totalDisplay = $decimal->formatThousands($total, 2);

        foreach ($records->getCollection() as $record) {
            $record->amount_display = $decimal->formatThousands((string) $record->amount, 2);
            $record->original_amount_display = $record->original_amount !== null
                ? $decimal->formatThousands((string) $record->original_amount, 2)
                : null;
            $record->exchange_rate_display = $record->exchange_rate !== null
                ? $decimal->formatThousands((string) $record->exchange_rate, 6)
                : null;
        }

        return view('finance.expenses.index', [
            'records' => $records,
            'month' => $month,
            'total' => $total,
            'totalDisplay' => $totalDisplay,
            'submissionToken' => (string) Str::uuid(),
            'currencies' => $currencies->currencies(),
            'wallets' => $request->user()->wallets()->orderByDesc('is_default')->orderBy('name')->get(),
            'categories' => $taxonomy->activeCategories($request->user(), 'expense'),
            'tags' => $taxonomy->activeTags($request->user()),
        ]);
    }

    public function store(Request $request, CurrencyRateService $currencies, DecimalMathService $decimal, BudgetThresholdAlertService $alerts, TransactionTaxonomyService $taxonomy, ReportingCurrencySnapshotService $reportingSnapshots): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'submission_token' => ['required', 'uuid'],
            'offline_owner_id' => ['sometimes', 'integer'],
            'wallet_id' => ['nullable', 'integer'],
            'category' => ['required', 'string', 'max:50'],
            'description' => ['nullable', 'string', 'max:150'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2', 'max:999999999999.99'],
            'currency' => ['nullable', 'string', 'size:3', 'in:'.implode(',', $currencies->currencies())],
            'accept_stale_rate' => ['sometimes', 'boolean'],
            'transaction_date' => ['required', 'date', 'before_or_equal:today'],
            'tag' => ['nullable', 'string', 'max:50'],
        ]);

        if (isset($data['offline_owner_id']) && (string) $data['offline_owner_id'] !== (string) $request->user()->getAuthIdentifier()) {
            return response()->json(['message' => 'The signed-in account changed. Sign in to the original account before syncing this pending transaction.'], 409);
        }

        unset($data['offline_owner_id']);
        $token = $data['submission_token'];
        $existing = $request->user()->expenses()->where('submission_token', $token)->first();
        if ($existing) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Expense record was already saved.',
                    'record_id' => $existing->getKey(),
                ], 200);
            }

            return back()->with('success', 'Expense record was already saved.');
        }

        $wallet = isset($data['wallet_id'])
            ? $request->user()->wallets()->whereKey($data['wallet_id'])->first()
            : $request->user()->wallets()->where('is_default', true)->first();
        abort_unless($wallet, 404);
        $originalAmount = $data['amount'];
        $originalCurrency = $data['currency'] ?? 'KES';
        unset($data['submission_token'], $data['wallet_id'], $data['currency'], $data['accept_stale_rate']);

        $quote = $currencies->quote($originalCurrency, 'KES', $data['transaction_date']);
        if ($quote === null) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'An exchange rate is not available. Choose KES or try again later.'], 422);
            }

            return back()->withErrors(['currency' => 'An exchange rate is not available. Choose KES or try again later.'])->withInput();
        }
        $quote['rate_display_6'] = $decimal->formatThousands($quote['rate'], 6);
        if ($quote['stale'] && $request->boolean('accept_stale_rate') === false) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'The provider is unavailable. Review and explicitly accept the cached rate before saving.'], 422);
            }

            return back()->withErrors(['currency' => 'The provider is unavailable. Review and explicitly accept the cached rate before saving.'])
                ->with('stale_expense_quote', $quote)
                ->withInput();
        }

        $convertedAmount = $decimal->multiply($originalAmount, $quote['rate'], 2);
        if ($decimal->compare($convertedAmount, '999999999999.99') > 0) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'The converted KES amount exceeds the maximum supported expense value.'], 422);
            }

            return back()->withErrors(['amount' => 'The converted KES amount exceeds the maximum supported expense value.'])->withInput();
        }
        $category = $taxonomy->resolveCategory($request->user(), 'expense', $data['category']);
        $data['category_id'] = $category?->id;
        $taxonomy->resolveTag($request->user(), $data['tag'] ?? null);
        $data['amount'] = $convertedAmount;
        $data['original_amount'] = $originalAmount;
        $data['original_currency'] = $originalCurrency;
        $data['exchange_rate'] = $decimal->toFixed($quote['rate'], 10);
        $data['converted_amount'] = $convertedAmount;
        $data['exchange_rate_date'] = $originalCurrency === 'KES' ? null : $quote['updated_at'];
        $data['exchange_rate_updated_at'] = $originalCurrency === 'KES' ? null : $quote['updated_at'];
        $data['exchange_rate_retrieved_at'] = $originalCurrency === 'KES' ? null : $quote['retrieved_at'];
        $data['exchange_rate_source'] = $originalCurrency === 'KES' ? 'Same currency' : $quote['source'];
        try {
            $data = [...$data, ...$reportingSnapshots->snapshot($convertedAmount, 'KES', (string) $request->user()->base_currency, $data['transaction_date'], $request->boolean('accept_stale_rate'))];
        } catch (\DomainException $exception) {
            return $request->expectsJson()
                ? response()->json(['message' => $exception->getMessage()], 422)
                : back()->withErrors(['currency' => $exception->getMessage()])->withInput();
        }

        $record = $request->user()->expenses()->firstOrCreate(['submission_token' => $token], [...$data, 'wallet_id' => $wallet->id]);
        $alerts->reconcileCategory((int) $record->user_id, $record->category, $record->transaction_date->format('Y-m'));

        $message = $quote['stale']
            ? 'Expense record saved using a cached exchange rate. Review the stored rate metadata.'
            : 'Expense record saved.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'record_id' => $record->getKey(), 'sound_event' => $record->wasRecentlyCreated ? 'expense_saved' : null], 201);
        }

        $response = back()->with('success', $message);

        return $record->wasRecentlyCreated ? $response->with('sound_event', 'expense_saved') : $response;
    }

    public function update(Request $request, int $expense, BudgetThresholdAlertService $alerts, TransactionTaxonomyService $taxonomy, ReportingCurrencySnapshotService $reportingSnapshots, DecimalMathService $decimal, FinancialAuditRecorder $audit): RedirectResponse
    {
        $data = $request->validate([
            'lock_version' => ['required', 'integer', 'min:0'],
            'category' => ['required', 'string', 'max:50'],
            'description' => ['nullable', 'string', 'max:150'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2', 'max:999999999999'],
            'accept_stale_rate' => ['sometimes', 'boolean'],
            'transaction_date' => ['required', 'date', 'before_or_equal:today'],
            'tag' => ['nullable', 'string', 'max:50'],
        ]);

        $record = $request->user()->expenses()->whereKey($expense)->firstOrFail();

        $category = $taxonomy->resolveCategory($request->user(), 'expense', $data['category']);
        $data['category_id'] = $category?->id;
        $taxonomy->resolveTag($request->user(), $data['tag'] ?? null);

        if (($record->original_currency ?? 'KES') !== 'KES'
            && $decimal->compare($data['amount'], (string) $record->amount) !== 0) {
            return back()->withErrors(['amount' => 'This expense has a foreign-currency snapshot. Its KES amount cannot be changed without an explicit conversion workflow.']);
        }

        $expectedVersion = (int) $data['lock_version'];
        unset($data['lock_version'], $data['accept_stale_rate']);

        if (($record->original_currency ?? 'KES') === 'KES') {
            $data['original_amount'] = $data['amount'];
            $data['original_currency'] = 'KES';
            $data['exchange_rate'] = '1.0000000000';
            $data['converted_amount'] = $data['amount'];
            $data['exchange_rate_date'] = null;
            $data['exchange_rate_updated_at'] = null;
            $data['exchange_rate_retrieved_at'] = null;
            $data['exchange_rate_source'] = 'Same currency';

            try {
                $data = [...$data, ...$reportingSnapshots->snapshot(
                    $data['amount'],
                    'KES',
                    (string) $record->base_currency,
                    $data['transaction_date'],
                    $request->boolean('accept_stale_rate'),
                )];
            } catch (\DomainException $exception) {
                return back()->withErrors(['currency' => $exception->getMessage()])->withInput();
            }
        } else {
            unset($data['amount']);
        }

        $updated = DB::transaction(function () use ($request, $expense, $expectedVersion, $data, $audit): int {
            $updated = $request->user()->expenses()
                ->whereKey($expense)
                ->where('lock_version', $expectedVersion)
                ->update([...$data, 'lock_version' => DB::raw('lock_version + 1')]);

            if ($updated === 1) {
                $audit->record((int) $request->user()->id, 'updated', 'Expense', (string) $expense, array_keys($data), (int) $request->user()->id);
            }

            return $updated;
        });

        abort_unless($updated === 1, 409, 'This expense record changed after you opened it. Refresh the page and apply your changes again.');
        $alerts->reconcileCategory((int) $record->user_id, $record->category, $record->transaction_date->format('Y-m'));
        $alerts->reconcileCategory((int) $record->user_id, $data['category'], substr($data['transaction_date'], 0, 7));

        return back()->with('success', 'Expense record updated.');
    }

    public function destroy(Request $request, int $expense, BudgetThresholdAlertService $alerts, FinancialAuditRecorder $audit): RedirectResponse
    {
        $data = $request->validate(['lock_version' => ['required', 'integer', 'min:0']]);
        $record = $request->user()->expenses()->whereKey($expense)->firstOrFail();

        $deleted = DB::transaction(function () use ($request, $expense, $data, $record, $audit): int {
            $deleted = $request->user()->expenses()
                ->whereKey($expense)
                ->where('lock_version', (int) $data['lock_version'])
                ->delete();

            if ($deleted === 1) {
                $audit->record((int) $record->user_id, 'deleted', 'Expense', (string) $record->id, [], (int) $request->user()->id);
            }

            return $deleted;
        });

        abort_unless($deleted === 1, 409, 'This expense record changed after you opened it. Refresh the page before deleting it.');
        $alerts->reconcileCategory((int) $record->user_id, $record->category, $record->transaction_date->format('Y-m'));

        return back()->with('success', 'Expense record deleted.');
    }
}

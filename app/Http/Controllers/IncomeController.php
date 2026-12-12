<?php

namespace App\Http\Controllers;

use App\Services\CurrencyRateService;
use App\Services\DecimalMathService;
use App\Services\ReportingCurrencySnapshotService;
use App\Services\StaleReportingRateException;
use DomainException;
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
    public function index(Request $request, CurrencyRateService $currencies, TransactionTaxonomyService $taxonomy, DecimalMathService $decimal): View
    {
        $month = $request->query('month', now(config('app.timezone'))->format('Y-m'));
        abort_unless(preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month), 404);

        $start = $month.'-01';
        $end = now()->parse($start)->endOfMonth()->toDateString();
        $query = $request->user()->income()->whereBetween('transaction_date', [$start, $end]);
        $summary = (clone $query)->selectRaw('COUNT(*) AS record_count, COALESCE(SUM(amount), 0) AS total')->first();
        $page = LengthAwarePaginator::resolveCurrentPage();
        $perPage = 15;
        $records = new LengthAwarePaginator(
            (clone $query)->latest('transaction_date')->forPage($page, $perPage)->get(),
            (int) $summary->record_count, $perPage, $page,
            ['path' => LengthAwarePaginator::resolveCurrentPath(), 'query' => $request->query()],
        );
        foreach ($records->getCollection() as $record) {
            $record->amount_display = $decimal->formatThousands((string) $record->amount, 2);
            $record->original_amount_display = $record->original_amount !== null
                ? $decimal->formatThousands((string) $record->original_amount, 2) : null;
            $record->exchange_rate_display = $record->exchange_rate !== null
                ? $decimal->formatThousands((string) $record->exchange_rate, 6) : null;
        }

        return view('finance.income.index', [
            'records' => $records, 'month' => $month, 'total' => $summary->total,
            'submissionToken' => (string) Str::uuid(), 'currencies' => $currencies->currencies(),
            'wallets' => $request->user()->wallets()->orderByDesc('is_default')->orderBy('name')->get(),
            'categories' => $taxonomy->activeCategories($request->user(), 'income'),
            'tags' => $taxonomy->activeTags($request->user()),
        ]);
    }

    public function store(Request $request, CurrencyRateService $currencies, DecimalMathService $decimal, TransactionTaxonomyService $taxonomy, ReportingCurrencySnapshotService $reportingSnapshots): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'submission_token' => ['required', 'uuid'],
            'offline_owner_id' => ['sometimes', 'integer'],
            'wallet_id' => ['nullable', 'integer'],
            'source' => ['required', 'string', 'max:100'],
            'category' => ['nullable', 'string', 'max:50'],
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

        // Idempotent replay must return before any external rate lookup.
        $existing = $request->user()->income()->where('submission_token', $token)->first();
        if ($existing) {
            $message = 'Income record was already saved.';

            return $request->expectsJson()
                ? response()->json(['message' => $message, 'record_id' => $existing->getKey(), 'sound_event' => null], 201)
                : back()->with('success', $message);
        }

        $wallet = isset($data['wallet_id'])
            ? $request->user()->wallets()->whereKey($data['wallet_id'])->first()
            : $request->user()->wallets()->where('is_default', true)->first();
        abort_unless($wallet && $wallet->currency === 'KES', 404);

        $originalAmount = $data['amount'];
        $originalCurrency = $data['currency'] ?? 'KES';
        $acceptStaleRate = $request->boolean('accept_stale_rate');
        unset($data['submission_token'], $data['wallet_id'], $data['currency'], $data['accept_stale_rate']);

        $quote = $currencies->quote($originalCurrency, 'KES', $data['transaction_date']);
        if ($quote === null || is_string($quote['rate'] ?? null) === false
            || preg_match('/^\d+(?:\.\d+)?$/D', $quote['rate']) !== 1
            || $decimal->compare($quote['rate'], '0') <= 0
            || empty($quote['updated_at']) === true || empty($quote['retrieved_at']) === true || empty($quote['source']) === true) {
            return $request->expectsJson()
                ? response()->json(['message' => 'A valid exchange rate is not available. Choose KES or try again later.'], 422)
                : back()->withErrors(['currency' => 'A valid exchange rate is not available. Choose KES or try again later.'])->withInput();
        }
        if ($quote['stale'] === true && $request->boolean('accept_stale_rate') === false) {
            $quote['rate_display_6'] = $decimal->formatThousands($quote['rate'], 6);

            return $request->expectsJson()
                ? response()->json(['message' => 'Review and explicitly accept the cached rate before saving.'], 422)
                : back()->withErrors(['currency' => 'Review and explicitly accept the cached rate before saving.'])
                    ->with('stale_income_quote', $quote)->withInput();
        }

        $convertedAmount = $decimal->multiply($originalAmount, $quote['rate'], 2);
        if ($decimal->compare($convertedAmount, '999999999999.99') > 0) {
            return $request->expectsJson()
                ? response()->json(['message' => 'The converted KES amount exceeds the maximum supported income value.'], 422)
                : back()->withErrors(['amount' => 'The converted KES amount exceeds the maximum supported income value.'])->withInput();
        }

        $category = $taxonomy->resolveCategory($request->user(), 'income', $data['category'] ?? null);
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
            $data = [...$data, ...$reportingSnapshots->snapshot(
                $convertedAmount,
                'KES',
                (string) $request->user()->base_currency,
                $data['transaction_date'],
                $acceptStaleRate,
            )];
        } catch (StaleReportingRateException $exception) {
            return $request->expectsJson()
                ? response()->json(['message' => 'Review and explicitly accept the cached reporting-currency rate before saving.', 'reporting_quote' => $exception->quote], 422)
                : back()->withErrors(['currency' => 'Review and explicitly accept the cached reporting-currency rate before saving.'])
                    ->with('stale_reporting_quote', $exception->quote)->withInput();
        } catch (DomainException $exception) {
            return $request->expectsJson()
                ? response()->json(['message' => $exception->getMessage()], 422)
                : back()->withErrors(['currency' => $exception->getMessage()])->withInput();
        }

        $record = $request->user()->income()->firstOrCreate(
            ['submission_token' => $token], [...$data, 'wallet_id' => $wallet->id],
        );
        $message = $quote['stale']
            ? 'Income saved using a cached exchange rate. Review the stored rate metadata.'
            : 'Income record saved.';

        return $request->expectsJson()
            ? response()->json(['message' => $message, 'record_id' => $record->getKey(), 'sound_event' => $record->wasRecentlyCreated ? 'income_saved' : null], 201)
            : ($record->wasRecentlyCreated ? back()->with('success', $message)->with('sound_event', 'income_saved') : back()->with('success', 'Income record was already saved.'));
    }

    public function update(Request $request, int $income, TransactionTaxonomyService $taxonomy, DecimalMathService $decimal, ReportingCurrencySnapshotService $reportingSnapshots): RedirectResponse
    {
        $data = $request->validate([
            'lock_version' => ['required', 'integer', 'min:0'],
            'source' => ['required', 'string', 'max:100'],
            'category' => ['nullable', 'string', 'max:50'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2', 'max:999999999999.99'],
            'transaction_date' => ['required', 'date', 'before_or_equal:today'],
            'tag' => ['nullable', 'string', 'max:50'],
            'accept_stale_rate' => ['sometimes', 'boolean'],
        ]);
        $record = $request->user()->income()->whereKey($income)->firstOrFail();
        if ($record->original_currency !== 'KES' && $decimal->compare($data['amount'], (string) $record->amount) !== 0) {
            return back()->withErrors(['amount' => 'This income has a foreign-currency snapshot. Its amount cannot be edited until an explicit conversion workflow is available.']);
        }
        $category = $taxonomy->resolveCategory($request->user(), 'income', $data['category'] ?? null);
        $data['category_id'] = $category?->id;
        $taxonomy->resolveTag($request->user(), $data['tag'] ?? null);
        $expectedVersion = (int) $data['lock_version'];
        $acceptStaleRate = $request->boolean('accept_stale_rate');
        unset($data['lock_version'], $data['accept_stale_rate']);

        // KES edits remain 1:1. Foreign-currency snapshots are never rewritten.
        if ($record->original_currency === 'KES') {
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
                    $acceptStaleRate,
                )];
            } catch (StaleReportingRateException $exception) {
                return back()->withErrors(['currency' => 'Review and explicitly accept the cached reporting-currency rate before updating.'])
                    ->with('stale_reporting_quote', [...$exception->quote, 'record_id' => $record->id])->withInput();
            } catch (DomainException $exception) {
                return back()->withErrors(['currency' => $exception->getMessage()])->withInput();
            }
        } else {
            unset($data['amount']);
        }

        $updated = $request->user()->income()->whereKey($income)->where('lock_version', $expectedVersion)
            ->update([...$data, 'lock_version' => DB::raw('lock_version + 1')]);
        abort_unless($updated === 1, 409, 'This income record changed after you opened it. Refresh the page and apply your changes again.');

        return back()->with('success', 'Income record updated.');
    }

    public function destroy(Request $request, int $income): RedirectResponse
    {
        $data = $request->validate(['lock_version' => ['required', 'integer', 'min:0']]);
        $request->user()->income()->whereKey($income)->firstOrFail();
        $deleted = $request->user()->income()->whereKey($income)->where('lock_version', (int) $data['lock_version'])->delete();
        abort_unless($deleted === 1, 409, 'This income record changed after you opened it. Refresh the page before deleting it.');

        return back()->with('success', 'Income record deleted.');
    }
}

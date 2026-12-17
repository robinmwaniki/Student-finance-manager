<?php

namespace App\Http\Controllers;

use App\Services\BankStatementCsvParser;
use App\Services\BankStatementXlsxParser;
use App\Services\MpesaSmsParser;
use App\Services\ReportingCurrencySnapshotService;
use App\Services\TransactionCategorySuggestionService;
use App\Services\TransactionTaxonomyService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class TransactionImportController extends Controller
{
    private const SESSION_PREFIX = 'finance_csv_import.';

    public function index(): View
    {
        return view('finance.import.index');
    }

    public function preview(Request $request, MpesaSmsParser $parser, BankStatementCsvParser $csvParser, BankStatementXlsxParser $xlsxParser): RedirectResponse
    {
        $request->validate([
            'file' => ['nullable', 'required_without:mpesa_sms', 'file', 'mimes:csv,txt,xlsx', 'max:2048'],
            'mpesa_sms' => ['nullable', 'required_without:file', 'string', 'max:100000'],
        ]);

        $rows = $request->filled('mpesa_sms')
            ? $parser->parseMany($request->string('mpesa_sms')->toString(), $request->user()->id)
            : (strtolower($request->file('file')->getClientOriginalExtension()) === 'xlsx'
                ? $xlsxParser->parse($request->file('file')->getRealPath())
                : $csvParser->parse($request->file('file')->getRealPath()));

        $batch = (string) Str::uuid();
        $request->session()->put(self::SESSION_PREFIX.$batch, [
            'user_id' => $request->user()->id,
            'rows' => $rows,
            'created_at' => now()->timestamp,
        ]);

        return redirect()->route('imports.preview', ['batch' => $batch]);
    }

    public function show(Request $request, string $batch, TransactionTaxonomyService $taxonomy, TransactionCategorySuggestionService $suggestionService): View
    {
        $data = $request->session()->get(self::SESSION_PREFIX.$batch);
        abort_unless(is_array($data) && (int) ($data['user_id'] ?? 0) === $request->user()->id, 404);
        abort_if(now()->timestamp - (int) ($data['created_at'] ?? 0) > 1800, 410, 'This import preview has expired. Upload the source again.');
        $rows = $data['rows'] ?? [];
        $expenseCategories = $taxonomy->activeCategories($request->user(), 'expense');
        $incomeCategories = $taxonomy->activeCategories($request->user(), 'income');
        $suggestions = [];
        foreach ($rows as $index => $row) {
            if ($row['type'] === 'expense' && trim($row['category'] ?? '') === '') {
                $suggestion = $suggestionService->suggest($row['description'], $expenseCategories);
                if ($suggestion !== null) {
                    $suggestions[$index] = $suggestion;
                }
            }
        }
        $knownCategories = [
            'expense' => $expenseCategories->map(fn ($category) => mb_strtolower(trim($category->name)))->all(),
            'income' => $incomeCategories->map(fn ($category) => mb_strtolower(trim($category->name)))->all(),
        ];
        $unmatchedCategories = collect($rows)
            ->filter(fn ($row) => trim($row['category'] ?? '') !== ''
                && ! in_array(mb_strtolower(trim($row['category'])), $knownCategories[$row['type']] ?? [], true))
            ->map(fn ($row) => ucfirst($row['type']).': '.trim($row['category']))
            ->unique()
            ->values();

        return view('finance.import.preview', [
            'batch' => $batch,
            'rows' => $rows,
            'incomeCount' => count(array_filter($rows, fn ($row) => $row['type'] === 'income')),
            'expenseCount' => count(array_filter($rows, fn ($row) => $row['type'] === 'expense')),
            'totalDisplay' => $this->formatMinorUnits($this->sumMinorUnits($rows)),
            'expenseCategories' => $expenseCategories->pluck('name')->all(),
            'incomeCategories' => $incomeCategories->pluck('name')->all(),
            'unmatchedCategories' => $unmatchedCategories,
            'suggestions' => $suggestions,
        ]);
    }

    /** @param array<int, array{amount: string}> $rows */
    private function sumMinorUnits(array $rows): int
    {
        $total = 0;

        foreach ($rows as $row) {
            [$whole, $fraction] = array_pad(explode('.', (string) $row['amount'], 2), 2, '');
            $minorUnits = ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
            $total += $minorUnits;
        }

        return $total;
    }

    private function formatMinorUnits(int $minorUnits): string
    {
        return number_format(intdiv($minorUnits, 100), 0, '.', ',').'.'.str_pad((string) ($minorUnits % 100), 2, '0', STR_PAD_LEFT);
    }

    public function confirm(Request $request, string $batch, TransactionTaxonomyService $taxonomy, ReportingCurrencySnapshotService $reportingSnapshots): RedirectResponse
    {
        $data = $request->session()->get(self::SESSION_PREFIX.$batch);
        abort_unless(is_array($data) && (int) ($data['user_id'] ?? 0) === $request->user()->id, 404);
        abort_if(now()->timestamp - (int) ($data['created_at'] ?? 0) > 1800, 410, 'This import preview has expired.');
        $rows = $data['rows'] ?? [];
        abort_if($rows === [], 422, 'There are no transactions to import.');

        $expenseCategories = $taxonomy->activeCategories($request->user(), 'expense');
        $incomeCategories = $taxonomy->activeCategories($request->user(), 'income');
        $knownCategories = [
            'expense' => $expenseCategories->map(fn ($category) => mb_strtolower(trim($category->name)))->all(),
            'income' => $incomeCategories->map(fn ($category) => mb_strtolower(trim($category->name)))->all(),
        ];
        $hasUnmatchedCategories = collect($rows)->contains(
            fn ($row) => trim($row['category'] ?? '') !== ''
                && ! in_array(mb_strtolower(trim($row['category'])), $knownCategories[$row['type']] ?? [], true),
        );

        $request->validate([
            'categories' => ['nullable', 'array'],
            'categories.*' => ['nullable', 'string', 'max:50'],
            'confirm_unmatched_categories' => $hasUnmatchedCategories ? ['accepted'] : ['nullable'],
            'accept_stale_rate' => ['sometimes', 'boolean'],
        ]);

        $categories = $request->input('categories', []);
        foreach ($rows as $index => &$row) {
            if (array_key_exists($index, $categories)) {
                $row['category'] = trim((string) $categories[$index]);
            }
        }
        unset($row);

        try {
            DB::transaction(function () use ($request, $rows, $taxonomy, $reportingSnapshots): void {
                foreach ($rows as $row) {
                    $existing = $row['type'] === 'income'
                        ? $request->user()->income()->where('submission_token', $row['submission_token'])->exists()
                        : $request->user()->expenses()->where('submission_token', $row['submission_token'])->exists();
    
                    if ($existing) {
                        continue;
                    }
    
                    $tag = $row['tag'] ?? null;
                    $taxonomy->resolveTag($request->user(), $tag);
    
                    if ($row['type'] === 'income') {
                        $incomeCategory = $taxonomy->resolveCategory($request->user(), 'income', $row['category'] ?? null);
                        $snapshot = $reportingSnapshots->snapshot(
                            (string) $row['amount'], 'KES', (string) $request->user()->base_currency,
                            (string) $row['date'], $request->boolean('accept_stale_rate'),
                        );
                        $request->user()->income()->firstOrCreate(['submission_token' => $row['submission_token']], [
                            'source' => $row['description'],
                            'category' => $row['category'] ?? null,
                            'category_id' => $incomeCategory?->id,
                            'amount' => $row['amount'],
                            'transaction_date' => $row['date'],
                            'tag' => $tag,
                            ...$snapshot,
                        ]);
                    } else {
                        $expenseCategory = $taxonomy->resolveCategory($request->user(), 'expense', $row['category']);
                        $snapshot = $reportingSnapshots->snapshot(
                            (string) $row['amount'], 'KES', (string) $request->user()->base_currency,
                            (string) $row['date'], $request->boolean('accept_stale_rate'),
                        );
                        $request->user()->expenses()->firstOrCreate(['submission_token' => $row['submission_token']], [
                            'category' => $row['category'],
                            'category_id' => $expenseCategory?->id,
                            'amount' => $row['amount'],
                            'transaction_date' => $row['date'],
                            'tag' => $tag,
                            'original_amount' => $row['amount'],
                            'original_currency' => 'KES',
                            'exchange_rate' => 1,
                            'converted_amount' => $row['amount'],
                            'exchange_rate_updated_at' => now(),
                            'exchange_rate_source' => 'Statement import (KES)',
                            ...$snapshot,
                        ]);
                    }
                }
                });
        } catch (\DomainException $exception) {
            return back()->withErrors(['currency' => $exception->getMessage()])->withInput();
        }

        $request->session()->forget(self::SESSION_PREFIX.$batch);

        return redirect()->route('dashboard')->with('success', count($rows).' transactions imported. Re-imported M-PESA messages are deduplicated by receipt code.');
    }

    public function cancel(Request $request, string $batch): RedirectResponse
    {
        $data = $request->session()->get(self::SESSION_PREFIX.$batch);
        abort_unless(is_array($data) && (int) ($data['user_id'] ?? 0) === $request->user()->id, 404);
        $request->session()->forget(self::SESSION_PREFIX.$batch);

        return redirect()->route('imports.index')->with('success', 'Import preview discarded. No transactions were added.');
    }
}

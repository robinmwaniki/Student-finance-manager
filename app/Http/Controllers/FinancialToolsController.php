<?php

namespace App\Http\Controllers;

use App\Services\BillSplitService;
use App\Services\CurrencyRateService;
use App\Services\DecimalMathService;
use App\Services\LoanCalculatorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class FinancialToolsController extends Controller
{
    public function index(CurrencyRateService $currencies): View
    {
        return view('finance.tools.index', ['currencies' => $currencies->currencies()]);
    }

    public function qr(): View
    {
        return view('finance.tools.qr');
    }

    public function loan(Request $request, LoanCalculatorService $calculator): RedirectResponse
    {
        $data = $request->validate([
            'principal' => ['required', 'numeric', 'gt:0', 'max:999999999999'],
            'annual_rate' => ['required', 'numeric', 'min:0', 'max:100'],
            'term_months' => ['required', 'integer', 'min:1', 'max:360'],
            'frequency' => ['required', 'in:monthly,weekly,biweekly'],
        ]);

        $result = $calculator->calculate((float) $data['principal'], (float) $data['annual_rate'], (int) $data['term_months'], $data['frequency']);

        return back()->with('loan_result', $result)->withInput();
    }

    public function split(Request $request, BillSplitService $splitter): RedirectResponse
    {
        $data = $request->validate([
            'subtotal' => ['required', 'numeric', 'gt:0', 'max:999999999999'],
            'participants' => ['required', 'integer', 'min:1', 'max:100'],
            'tip_percent' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);

        $result = $splitter->split((float) $data['subtotal'], (int) $data['participants'], (float) $data['tip_percent']);

        return back()->with('split_result', $result)->withInput();
    }

    public function currency(Request $request, CurrencyRateService $currencies, DecimalMathService $decimal): RedirectResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2', 'max:999999999999.99'],
            'from' => ['required', 'string', 'size:3', 'in:'.implode(',', $currencies->currencies())],
            'to' => ['required', 'string', 'size:3', 'in:'.implode(',', $currencies->currencies())],
            'date' => ['nullable', 'date', 'before_or_equal:today'],
            'manual_rate' => ['nullable', 'numeric', 'gt:0', 'decimal:0,10', 'regex:/^\d{1,12}(?:\.\d{1,10})?$/'],
            'accept_stale_rate' => ['sometimes', 'boolean'],
        ]);
        if (filled($data['manual_rate'] ?? null) && $data['from'] === $data['to']) {
            return back()->withErrors(['manual_rate' => 'A manual rate is unnecessary when both currencies are the same.'])->withInput();
        }

        $quote = null;
        if (filled($data['manual_rate'] ?? null)) {
            $quote = [
                'from' => $data['from'],
                'to' => $data['to'],
                'rate' => $decimal->toFixed($data['manual_rate'], 10),
                'updated_at' => $data['date'] ?? now(config('app.timezone'))->toDateString(),
                'retrieved_at' => now(config('app.timezone'))->toIso8601String(),
                'source' => 'Manual rate entered by user (not verified)',
                'stale' => false,
                'manual' => true,
            ];
        } else {
            $quote = $currencies->quote($data['from'], $data['to'], $data['date'] ?? null);
        }

        if ($quote === null) {
            return back()->withErrors(['currency' => 'A reference rate is not available for this exact currency pair and date. Choose another pair/date or enter a manual estimate.'])->withInput();
        }

        $quote['rate_display_6'] = $decimal->formatThousands($quote['rate'], 6);

        if ($quote['stale'] && ! $request->boolean('accept_stale_rate')) {
            return back()->withErrors(['currency' => 'The available observation is older than the requested date or uses a cached rate. Review its source and date, then explicitly accept it before converting.'])
                ->with('stale_quote', $quote)->withInput();
        }

        $amount = $data['amount'];
        $converted = $decimal->multiply($amount, $quote['rate'], 2);

        return back()->with('currency_result', [
            ...$quote,
            'amount' => $amount,
            'converted' => $converted,
            'amount_display' => $decimal->formatThousands($amount, 2),
            'converted_display' => $decimal->formatThousands($converted, 2),
            'rate_display' => $decimal->formatThousands($quote['rate'], 8),
            'manual' => $quote['manual'] ?? false,
        ])->withInput();
    }

    public function rate(Request $request, CurrencyRateService $currencies, DecimalMathService $decimal): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'string', 'size:3', 'in:'.implode(',', $currencies->currencies())],
            'to' => ['required', 'string', 'size:3', 'in:'.implode(',', $currencies->currencies())],
            'date' => ['nullable', 'date', 'before_or_equal:today'],
        ]);
        $quote = $currencies->quote($data['from'], $data['to'], $data['date'] ?? null);

        if ($quote === null) {
            return response()->json(['message' => 'Reference rate unavailable for this exact pair/date.'], 503);
        }

        $quote['rate_display'] = $decimal->formatThousands($quote['rate'], 8);

        return response()->json($quote);
    }
}

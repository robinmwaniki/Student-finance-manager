<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class CurrencyRateService
{
    private const CURRENCIES = [
        'KES', 'USD', 'EUR', 'GBP', 'TZS', 'UGX', 'ZAR', 'AED', 'INR', 'CAD', 'AUD', 'JPY', 'CHF', 'CNY', 'NGN',
    ];

    public function currencies(): array
    {
        return self::CURRENCIES;
    }

    /**
     * @return array{from: string, to: string, rate: float, updated_at: string, source: string, stale: bool}|null
     */
    public function quote(string $from, string $to): ?array
    {
        $from = strtoupper($from);
        $to = strtoupper($to);

        if (! in_array($from, self::CURRENCIES, true) || ! in_array($to, self::CURRENCIES, true)) {
            return null;
        }

        if ($from === $to) {
            return [
                'from' => $from,
                'to' => $to,
                'rate' => 1.0,
                'updated_at' => now(config('app.timezone'))->toIso8601String(),
                'source' => 'Same currency',
                'stale' => false,
            ];
        }

        $rates = $this->ratesFor($from, $to);
        $rate = $rates['rates'][$to] ?? null;

        if (! is_numeric($rate) || (float) $rate <= 0) {
            return null;
        }

        return [
            'from' => $from,
            'to' => $to,
            'rate' => (float) $rate,
            'updated_at' => $rates['updated_at'],
            'source' => $rates['source'],
            'stale' => $rates['stale'],
        ];
    }

    private function ratesFor(string $base, string $quote): ?array
    {
        $cacheKey = 'public-fx:'.$base;
        $fresh = Cache::get('public-fx:fresh:'.$base);
        if (is_array($fresh) && is_numeric($fresh['rates'][$quote] ?? null)) {
            return [...$fresh, 'stale' => false];
        }

        // Frankfurter is the preferred no-key reference-rate source where its
        // ECB-backed currency set supports the requested pair.
        try {
            $response = Http::acceptJson()
                ->timeout(5)
                ->connectTimeout(2)
                ->get('https://api.frankfurter.dev/v1/latest', [
                    'base' => $base,
                    'symbols' => $quote,
                ]);

            if ($response->successful()
                && is_numeric($response->json('rates.'.$quote))
                && (float) $response->json('rates.'.$quote) > 0
                && is_string($response->json('date'))) {
                $data = [
                    'rates' => [$quote => (float) $response->json('rates.'.$quote)],
                    'updated_at' => $response->json('date'),
                    'source' => 'Frankfurter (ECB reference rates)',
                ];
                Cache::put('public-fx:fresh:'.$base, $data, now()->addHour());
                Cache::put('public-fx:stale:'.$base, $data, now()->addDays(7));

                return [...$data, 'stale' => false];
            }
        } catch (Throwable) {
            // Try the second public provider below.
        }

        // open.er-api.com includes KES and other currencies outside Frankfurter.
        try {
            $response = Http::acceptJson()
                ->timeout(5)
                ->connectTimeout(2)
                ->get('https://open.er-api.com/v6/latest/'.rawurlencode($base));

            if ($response->successful()
                && $response->json('result') === 'success'
                && is_array($response->json('rates'))) {
                $data = [
                    'rates' => $response->json('rates'),
                    'updated_at' => (string) ($response->json('time_last_update_utc') ?? now('UTC')->toIso8601String()),
                    'source' => 'open.er-api.com (Open Access)',
                ];
                Cache::put('public-fx:fresh:'.$base, $data, now()->addHour());
                Cache::put('public-fx:stale:'.$base, $data, now()->addDays(7));

                return [...$data, 'stale' => false];
            }
        } catch (Throwable) {
            // Fall through to the last known public rate.
        }

        $stale = Cache::get('public-fx:stale:'.$base);
        if (is_array($stale) && is_numeric($stale['rates'][$quote] ?? null)) {
            return [...$stale, 'stale' => true];
        }

        return null;
    }
}

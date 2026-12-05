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
     * @return array{from: string, to: string, rate: float, rate_decimal: string, updated_at: string, retrieved_at: string, source: string, stale: bool}|null
     */
    public function quote(string $from, string $to, ?string $date = null): ?array
    {
        $from = strtoupper($from);
        $to = strtoupper($to);

        if (! in_array($from, self::CURRENCIES, true)
            || ! in_array($to, self::CURRENCIES, true)
            || ($date !== null && ! $this->isValidDate($date))) {
            return null;
        }

        if ($from === $to) {
            return [
                'from' => $from,
                'to' => $to,
                'rate' => 1.0,
                'rate_decimal' => '1',
                'updated_at' => $date ?? now('UTC')->toDateString(),
                'retrieved_at' => now('UTC')->toIso8601String(),
                'source' => 'Same currency',
                'stale' => false,
            ];
        }

        $pair = $from.':'.$to.':'.($date ?? 'latest');
        $freshKey = 'public-fx:v2:fresh:'.$pair;
        $staleKey = 'public-fx:v2:stale:'.$pair;
        $fresh = Cache::get($freshKey);

        if (is_array($fresh) && is_string($fresh['rate_decimal'] ?? null) && DecimalArithmetic::compare($fresh['rate_decimal'], '0') > 0) {
            return [...$fresh, 'stale' => false];
        }

        try {
            $url = 'https://api.frankfurter.dev/v2/rate/'.strtolower($from).'/'.strtolower($to);
            $query = [];
            if ($date !== null) {
                $query['date'] = $date;
            }
            if ($from === 'KES' || $to === 'KES') {
                $query['providers'] = 'cbk';
            }
            $response = Http::acceptJson()
                ->timeout(5)
                ->connectTimeout(2)
                ->get($url, $query);

            if ($response->successful()) {
                $payload = $response->json();
                $rateDecimal = $this->extractRateDecimal($response->body());

                if (is_array($payload)
                    && strtoupper((string) ($payload['base'] ?? '')) === $from
                    && strtoupper((string) ($payload['quote'] ?? '')) === $to
                    && is_string($payload['date'] ?? null)
                    && $this->isValidDate($payload['date'])
                    && $rateDecimal !== null
                    && DecimalArithmetic::compare($rateDecimal, '0') > 0) {
                    $data = [
                        'from' => $from,
                        'to' => $to,
                        'rate' => (float) $rateDecimal,
                        'rate_decimal' => $rateDecimal,
                        'updated_at' => $payload['date'],
                        'retrieved_at' => now('UTC')->toIso8601String(),
                        'source' => ($from === 'KES' || $to === 'KES')
                            ? 'Frankfurter v2 — Central Bank of Kenya indicative reference rates'
                            : 'Frankfurter v2 — blended official reference rates',
                    ];
                    Cache::put($freshKey, $data, $date === null ? now()->addHour() : now()->addDays(30));
                    Cache::put($staleKey, $data, now()->addDays(30));

                    return [...$data, 'stale' => false];
                }
            }
        } catch (Throwable) {
            // The exact-pair cached value below is the only permitted fallback.
        }

        $stale = Cache::get($staleKey);
        if (is_array($stale) && is_string($stale['rate_decimal'] ?? null) && DecimalArithmetic::compare($stale['rate_decimal'], '0') > 0) {
            return [...$stale, 'stale' => true];
        }

        return null;
    }

    private function isValidDate(string $date): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return $parsed !== false && $parsed->format('Y-m-d') === $date;
    }

    private function extractRateDecimal(string $body): ?string
    {
        if (preg_match('/"rate"\s*:\s*([0-9]+(?:\.[0-9]+)?)/', $body, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }
}

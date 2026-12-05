<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class CurrencyRateService
{
    private const CURRENCIES = [
        'KES', 'USD', 'EUR', 'GBP', 'TZS', 'UGX', 'ZAR', 'AED', 'INR', 'CAD', 'AUD', 'JPY', 'CHF', 'CNY', 'NGN',
    ];

    public function __construct(
        private readonly FrankfurterRateProvider $frankfurter,
        private readonly DecimalMathService $decimal,
    ) {
    }

    public function currencies(): array
    {
        return self::CURRENCIES;
    }

    /**
     * @return array{from: string, to: string, rate: string, updated_at: string, retrieved_at: string, source: string, stale: bool}|null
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

        $retrievedAt = now(config('app.timezone'))->toIso8601String();

        if ($from === $to) {
            return [
                'from' => $from,
                'to' => $to,
                'rate' => '1.0000000000',
                'updated_at' => $date ?? now(config('app.timezone'))->toDateString(),
                'retrieved_at' => $retrievedAt,
                'source' => 'Same currency',
                'stale' => false,
            ];
        }

        $cacheId = hash('sha256', implode('|', [$from, $to, $date ?? 'latest']));
        $freshKey = 'public-fx:v2:fresh:'.$cacheId;
        $staleKey = 'public-fx:v2:stale:'.$cacheId;

        $fresh = Cache::get($freshKey);
        if ($this->isCachedQuote($fresh)) {
            return [...$fresh, 'from' => $from, 'to' => $to, 'stale' => (bool) ($fresh['requires_acceptance'] ?? false)];
        }

        $providerResult = $this->frankfurter->quote($from, $to, $date);

        if ($providerResult['status'] === 'unsupported') {
            // A 404/422 means this exact pair/date is not available. Do not
            // substitute a different base currency or an unrelated stale pair.
            return null;
        }

        if ($providerResult['status'] === 'success') {
            $requiresAcceptance = $date !== null && $providerResult['date'] < $date;
            $data = [
                'rate' => $providerResult['rate'],
                'updated_at' => $providerResult['date'],
                'retrieved_at' => $retrievedAt,
                'source' => $providerResult['source'],
                'requires_acceptance' => $requiresAcceptance,
            ];

            $this->cacheQuote($freshKey, $staleKey, $data, $date);

            return [...$data, 'from' => $from, 'to' => $to, 'stale' => $requiresAcceptance];
        }

        // The fallback provider offers current rates only. Historical requests
        // remain tied to the exact Frankfurter observation date.
        if ($date === null || $date === now(config('app.timezone'))->toDateString()) {
            $fallback = $this->fallbackLatestQuote($from, $to);

            if ($fallback !== null) {
                $requiresAcceptance = $date !== null && $fallback['updated_at'] < $date;
                $data = [
                    ...$fallback,
                    'retrieved_at' => $retrievedAt,
                    'requires_acceptance' => $requiresAcceptance,
                ];
                $this->cacheQuote($freshKey, $staleKey, $data, $date);

                return [...$data, 'from' => $from, 'to' => $to, 'stale' => $requiresAcceptance];
            }
        }

        $stale = Cache::get($staleKey);
        if ($this->isCachedQuote($stale)) {
            return [...$stale, 'from' => $from, 'to' => $to, 'stale' => true];
        }

        return null;
    }

    private function fallbackLatestQuote(string $base, string $quote): ?array
    {
        try {
            $response = Http::acceptJson()
                ->timeout(5)
                ->connectTimeout(2)
                ->get('https://open.er-api.com/v6/latest/'.rawurlencode($base));
        } catch (Throwable) {
            return null;
        }

        if (! $response->successful()
            || $response->json('result') !== 'success'
            || strtoupper((string) $response->json('base_code')) !== $base) {
            return null;
        }

        $pattern = '/"rates"\s*:\s*\{[^}]*"'.preg_quote($quote, '/').'"\s*:\s*(\d+(?:\.\d+)?)/s';
        if (! preg_match($pattern, $response->body(), $matches)) {
            return null;
        }

        try {
            $rate = $this->decimal->toFixed($matches[1], 10);
            $updatedAt = Carbon::parse((string) $response->json('time_last_update_utc'))->toDateString();
        } catch (Throwable) {
            return null;
        }

        if ($this->decimal->compare($rate, '0') <= 0) {
            return null;
        }

        return [
            'rate' => $rate,
            'updated_at' => $updatedAt,
            'source' => 'open.er-api.com (fallback reference rate)',
        ];
    }

    private function cacheQuote(string $freshKey, string $staleKey, array $data, ?string $date): void
    {
        $isLatestObservation = $date === null || $date === now(config('app.timezone'))->toDateString();
        $freshMinutes = $isLatestObservation ? 60 : 43200;
        $staleDays = $isLatestObservation ? 7 : 365;

        Cache::put($freshKey, $data, now()->addMinutes($freshMinutes));
        Cache::put($staleKey, $data, now()->addDays($staleDays));
    }

    private function isCachedQuote(mixed $quote): bool
    {
        return is_array($quote)
            && is_string($quote['rate'] ?? null)
            && preg_match('/^\d+(?:\.\d+)?$/D', $quote['rate'])
            && is_string($quote['updated_at'] ?? null)
            && is_string($quote['retrieved_at'] ?? null)
            && is_string($quote['source'] ?? null);
    }

    private function isValidDate(string $date): bool
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) {
            return false;
        }

        [$year, $month, $day] = array_map('intval', explode('-', $date));

        return checkdate($month, $day, $year) && $date <= now(config('app.timezone'))->toDateString();
    }
}

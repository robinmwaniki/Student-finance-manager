<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Throwable;

class FrankfurterRateProvider
{
    public function __construct(private readonly DecimalMathService $decimal)
    {
    }

    /**
     * @return array{status: 'success', rate: string, date: string, source: string}|array{status: 'unsupported'|'unavailable'}
     */
    public function quote(string $base, string $quote, ?string $date = null): array
    {
        $url = 'https://api.frankfurter.dev/v2/rate/'.strtolower($base).'/'.strtolower($quote);
        $query = ['expand' => 'providers'];

        if ($date !== null) {
            $query['date'] = $date;
        }

        try {
            $response = Http::acceptJson()
                ->timeout(5)
                ->connectTimeout(2)
                ->get($url, $query);
        } catch (Throwable) {
            return ['status' => 'unavailable'];
        }

        if ($response->status() === 404 || $response->status() === 422 || $response->status() === 400) {
            return ['status' => 'unsupported'];
        }

        if ($response->status() === 429 || $response->serverError() || ! $response->successful()) {
            return ['status' => 'unavailable'];
        }

        try {
            $payload = json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return ['status' => 'unavailable'];
        }

        if (! is_array($payload)
            || strtoupper((string) ($payload['base'] ?? '')) !== $base
            || strtoupper((string) ($payload['quote'] ?? '')) !== $quote
            || ! is_string($payload['date'] ?? null)
            || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $payload['date'])) {
            return ['status' => 'unavailable'];
        }

        // Read the JSON number token directly from the response body. Decoding
        // a JSON decimal to a PHP float first would lose exact decimal digits.
        if (! preg_match('/^\s*\{\s*"date"\s*:\s*"[^"]+"\s*,\s*"base"\s*:\s*"[^"]+"\s*,\s*"quote"\s*:\s*"[^"]+"\s*,\s*"rate"\s*:\s*(\d+(?:\.\d+)?)/s', $response->body(), $matches)) {
            return ['status' => 'unavailable'];
        }

        try {
            $rate = $this->decimal->toFixed($matches[1], 10);
        } catch (InvalidArgumentException) {
            return ['status' => 'unavailable'];
        }

        if ($this->decimal->compare($rate, '0') <= 0) {
            return ['status' => 'unavailable'];
        }

        $providerNames = collect($payload['providers'] ?? [])
            ->filter(fn ($provider): bool => is_array($provider)
                && ! ($provider['excluded'] ?? false)
                && filled($provider['key'] ?? null))
            ->pluck('key')
            ->unique()
            ->map(fn (string $key): string => strtoupper($key) === 'CBK' ? 'Central Bank of Kenya (CBK)' : strtoupper($key))
            ->values()
            ->all();

        $source = $providerNames === []
            ? 'Frankfurter v2 blended reference rates'
            : 'Frankfurter v2 blend · '.implode(', ', $providerNames);
        $source = mb_substr($source, 0, 100);

        return [
            'status' => 'success',
            'rate' => $rate,
            'date' => $payload['date'],
            'source' => $source,
        ];
    }
}

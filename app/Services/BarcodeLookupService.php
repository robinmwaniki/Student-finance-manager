<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

class BarcodeLookupService
{
    private const SUCCESS_TTL_MINUTES = 1440;

    private const NEGATIVE_TTL_MINUTES = 5;

    private const RATE_LIMIT_KEY = 'open-food-facts:product-read-limit';

    /**
     * Return only editable product identity suggestions, never a purchase price.
     *
     * @return array{name: string, brand: string|null, category: string}|null
     */
    public function lookup(string $barcode): ?array
    {
        $cacheKey = 'open-food-facts:barcode:'.hash('sha256', $barcode);
        $cached = Cache::get($cacheKey);

        if (is_array($cached)) {
            return ($cached['found'] ?? false) ? $cached['product'] : null;
        }

        $response = null;

        // Count each outbound attempt, including retries, against the provider's
        // published 15 product-read requests/minute/IP limit.
        for ($attempt = 0; $attempt < 2; $attempt++) {
            if (! RateLimiter::attempt(self::RATE_LIMIT_KEY, 14, fn (): bool => true, 60)) {
                return null;
            }

            try {
                $response = Http::acceptJson()
                    ->withHeaders([
                        'User-Agent' => 'StudentFinanceManager/1.0 (https://github.com/robinmwaniki/Student-finance-manager)',
                    ])
                    ->timeout(5)
                    ->connectTimeout(2)
                    ->get('https://world.openfoodfacts.org/api/v3/product/'.rawurlencode($barcode), [
                        'fields' => 'product_name,brands,categories_tags',
                    ]);
            } catch (ConnectionException) {
                if ($attempt === 0) {
                    usleep(250_000);

                    continue;
                }

                $this->cacheNotFound($cacheKey);

                return null;
            }

            // Do not immediately retry HTTP 429: another request could worsen
            // the provider's per-IP limit. The short negative cache prevents
            // repeated scans from hammering the provider.
            if ($response->status() === 429) {
                $this->cacheNotFound($cacheKey);

                return null;
            }

            if ($response->serverError() && $attempt === 0) {
                usleep(250_000);

                continue;
            }

            break;
        }

        if ($response === null || ! $response->successful()
            || ! in_array($response->json('status'), ['success', 'success_with_warnings'], true)) {
            $this->cacheNotFound($cacheKey);

            return null;
        }

        $product = $response->json('product');
        $name = is_array($product) ? trim((string) ($product['product_name'] ?? '')) : '';

        if ($name === '') {
            $this->cacheNotFound($cacheKey);

            return null;
        }

        $suggestion = [
            'name' => mb_substr($name, 0, 150),
            'brand' => filled($product['brands'] ?? null) ? mb_substr(trim((string) $product['brands']), 0, 120) : null,
            // Community taxonomy tags are not a user's expense taxonomy.
            // Suggest only the broad grocery category and let the user edit it.
            'category' => 'Groceries',
        ];

        Cache::put($cacheKey, ['found' => true, 'product' => $suggestion], now()->addMinutes(self::SUCCESS_TTL_MINUTES));

        return $suggestion;
    }

    private function cacheNotFound(string $cacheKey): void
    {
        Cache::put($cacheKey, ['found' => false], now()->addMinutes(self::NEGATIVE_TTL_MINUTES));
    }
}

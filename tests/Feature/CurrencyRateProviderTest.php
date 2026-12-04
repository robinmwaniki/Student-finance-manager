<?php

namespace Tests\Feature;

use App\Services\CurrencyRateService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CurrencyRateProviderTest extends TestCase
{
    public function test_frankfurter_is_used_for_supported_reference_currency_pairs(): void
    {
        Http::fake([
            'api.frankfurter.dev/*' => Http::response([
                'amount' => 1,
                'base' => 'USD',
                'date' => '2026-12-03',
                'rates' => ['EUR' => 0.92],
            ], 200),
        ]);

        $quote = app(CurrencyRateService::class)->quote('USD', 'EUR');

        $this->assertNotNull($quote);
        $this->assertSame(0.92, $quote['rate']);
        $this->assertSame('Frankfurter (ECB reference rates)', $quote['source']);
        $this->assertSame('2026-12-03', $quote['updated_at']);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'api.frankfurter.dev'));
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'open.er-api.com'));
    }

    public function test_kes_pairs_continue_to_use_the_public_fallback_provider(): void
    {
        Http::fake([
            'open.er-api.com/*' => Http::response([
                'result' => 'success',
                'time_last_update_utc' => 'Thu, 03 Dec 2026 00:00:00 +0000',
                'rates' => ['KES' => 129.5, 'USD' => 1],
            ], 200),
        ]);

        $quote = app(CurrencyRateService::class)->quote('USD', 'KES');

        $this->assertNotNull($quote);
        $this->assertSame(129.5, $quote['rate']);
        $this->assertSame('open.er-api.com (Open Access)', $quote['source']);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'open.er-api.com'));
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'api.frankfurter.dev'));
    }

    public function test_frankfurter_unsupported_pair_falls_back_to_open_exchange_rates(): void
    {
        Http::fake([
            'api.frankfurter.dev/*' => Http::response(['message' => 'not found'], 404),
            'open.er-api.com/*' => Http::response([
                'result' => 'success',
                'time_last_update_utc' => 'Thu, 03 Dec 2026 00:00:00 +0000',
                'rates' => ['NGN' => 1500],
            ], 200),
        ]);

        $quote = app(CurrencyRateService::class)->quote('USD', 'NGN');

        $this->assertNotNull($quote);
        $this->assertSame(1500.0, $quote['rate']);
        $this->assertSame('open.er-api.com (Open Access)', $quote['source']);
    }

    public function test_invalid_currency_pair_is_rejected_without_external_requests(): void
    {
        Http::fake();

        $this->assertNull(app(CurrencyRateService::class)->quote('XXX', 'KES'));
        Http::assertNothingSent();
    }

    public function test_cached_rates_are_used_when_both_public_providers_fail(): void
    {
        Cache::put('public-fx:stale:USD', [
            'rates' => ['EUR' => 0.9],
            'updated_at' => '2026-11-30',
            'source' => 'Frankfurter (ECB reference rates)',
        ], now()->addDays(7));
        Http::fake([
            'api.frankfurter.dev/*' => Http::response([], 503),
            'open.er-api.com/*' => Http::response([], 503),
        ]);

        $quote = app(CurrencyRateService::class)->quote('USD', 'EUR');

        $this->assertNotNull($quote);
        $this->assertSame(0.9, $quote['rate']);
        $this->assertTrue($quote['stale']);
    }

    public function test_legacy_cached_rate_without_source_returns_a_safe_provenance_label(): void
    {
        Cache::put('public-fx:stale:USD', [
            'rates' => ['EUR' => 0.91],
            'updated_at' => '2026-11-30',
        ], now()->addDays(7));
        Http::fake([
            'api.frankfurter.dev/*' => Http::response([], 503),
            'open.er-api.com/*' => Http::response([], 503),
        ]);

        $quote = app(CurrencyRateService::class)->quote('USD', 'EUR');

        $this->assertNotNull($quote);
        $this->assertSame(0.91, $quote['rate']);
        $this->assertTrue($quote['stale']);
        $this->assertSame('Cached public exchange rate (legacy cache)', $quote['source']);
    }
}

<?php

namespace Tests\Feature;

use App\Services\CurrencyRateService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CurrencyRateProviderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_v2_blended_reference_rate_returns_observation_and_retrieval_provenance(): void
    {
        Http::fake([
            'api.frankfurter.dev/v2/rate/usd/eur' => Http::response([
                'date' => '2026-12-04', 'base' => 'USD', 'quote' => 'EUR', 'rate' => 0.92345678,
            ], 200),
        ]);

        $quote = app(CurrencyRateService::class)->quote('USD', 'EUR');

        $this->assertNotNull($quote);
        $this->assertSame('0.92345678', $quote['rate_decimal']);
        $this->assertSame(0.92345678, $quote['rate']);
        $this->assertSame('2026-12-04', $quote['updated_at']);
        $this->assertNotEmpty($quote['retrieved_at']);
        $this->assertSame('Frankfurter v2 — blended official reference rates', $quote['source']);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/v2/rate/usd/eur'));
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/v1/') || str_contains($request->url(), 'open.er-api.com'));
    }

    public function test_kes_pairs_use_the_central_bank_of_kenya_provider(): void
    {
        Http::fake([
            'api.frankfurter.dev/v2/rate/usd/kes*' => Http::response([
                'date' => '2026-12-03', 'base' => 'USD', 'quote' => 'KES', 'rate' => 129.4567,
            ], 200),
        ]);

        $quote = app(CurrencyRateService::class)->quote('USD', 'KES');

        $this->assertNotNull($quote);
        $this->assertSame('129.4567', $quote['rate_decimal']);
        $this->assertSame('Frankfurter v2 — Central Bank of Kenya indicative reference rates', $quote['source']);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/v2/rate/usd/kes')
            && str_contains($request->url(), 'providers=cbk'));
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'open.er-api.com'));
    }

    public function test_historical_rate_uses_requested_date_and_is_cached_per_date(): void
    {
        Http::fake([
            'api.frankfurter.dev/v2/rate/eur/usd*' => Http::response([
                'date' => '2025-01-15', 'base' => 'EUR', 'quote' => 'USD', 'rate' => 1.02987654,
            ], 200),
        ]);

        $service = app(CurrencyRateService::class);
        $first = $service->quote('EUR', 'USD', '2025-01-15');
        $second = $service->quote('EUR', 'USD', '2025-01-15');

        $this->assertSame('2025-01-15', $first['updated_at']);
        $this->assertSame($first, $second);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/v2/rate/eur/usd') && str_contains($request->url(), 'date=2025-01-15'));
    }

    public function test_unsupported_kes_pair_is_unavailable_without_substituting_another_provider(): void
    {
        Http::fake([
            'api.frankfurter.dev/*' => Http::response(['message' => 'No data for requested pair'], 404),
            'open.er-api.com/*' => Http::response(['result' => 'success', 'rates' => ['KES' => 130]], 200),
        ]);

        $this->assertNull(app(CurrencyRateService::class)->quote('NGN', 'KES'));
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'open.er-api.com'));
    }

    public function test_exact_pair_cached_rate_is_explicitly_stale_when_provider_is_unavailable(): void
    {
        Cache::put('public-fx:v2:stale:USD:EUR:latest', [
            'from' => 'USD', 'to' => 'EUR', 'rate' => 0.9, 'rate_decimal' => '0.900000',
            'updated_at' => '2026-11-30', 'retrieved_at' => '2026-11-30T10:00:00+00:00',
            'source' => 'Frankfurter v2 — blended official reference rates',
        ], now()->addDays(30));
        Http::fake(['api.frankfurter.dev/*' => Http::response([], 503)]);

        $quote = app(CurrencyRateService::class)->quote('USD', 'EUR');

        $this->assertNotNull($quote);
        $this->assertTrue($quote['stale']);
        $this->assertSame('0.900000', $quote['rate_decimal']);
    }


    public function test_malformed_provider_payload_and_connection_timeout_return_unavailable(): void
    {
        Http::fakeSequence()
            ->push(['date' => 'not-a-date', 'base' => 'USD', 'quote' => 'EUR', 'rate' => 'not-numeric'], 200)
            ->whenEmpty(fn () => throw new ConnectionException('Connection timed out'));

        $service = app(CurrencyRateService::class);

        $this->assertNull($service->quote('USD', 'EUR'));
        $this->assertNull($service->quote('USD', 'GBP'));
    }

    public function test_invalid_date_and_currency_are_rejected_without_requests(): void
    {
        Http::fake();

        $service = app(CurrencyRateService::class);
        $this->assertNull($service->quote('XXX', 'KES'));
        $this->assertNull($service->quote('USD', 'EUR', '2025-02-30'));

        Http::assertNothingSent();
    }
}

<?php

namespace Tests\Feature;

use App\Services\CurrencyRateService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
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

    public function test_frankfurter_v2_returns_decimal_rate_provider_date_and_retrieval_timestamp(): void
    {
        Http::fake([
            'api.frankfurter.dev/v2/rate/usd/eur*' => Http::response([
                'date' => '2026-12-03',
                'base' => 'USD',
                'quote' => 'EUR',
                'rate' => 0.92,
                'providers' => [
                    ['key' => 'ecb', 'date' => '2026-12-03', 'rate' => 0.92],
                ],
            ], 200),
        ]);

        $quote = app(CurrencyRateService::class)->quote('USD', 'EUR');

        $this->assertNotNull($quote);
        $this->assertSame('0.9200000000', $quote['rate']);
        $this->assertSame('Frankfurter v2 blend · ECB', $quote['source']);
        $this->assertSame('2026-12-03', $quote['updated_at']);
        $this->assertNotEmpty($quote['retrieved_at']);
        $this->assertFalse($quote['stale']);
        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/v2/rate/usd/eur')
            && str_contains($request->url(), 'expand=providers')
            && ! $request->hasHeader('Authorization'));
        Http::assertNotSent(fn (ClientRequest $request): bool => str_contains($request->url(), 'open.er-api.com'));
    }

    public function test_kes_is_supported_by_frankfurter_v2_and_cbk_is_attributed(): void
    {
        Http::fake([
            'api.frankfurter.dev/v2/rate/usd/kes*' => Http::response([
                'date' => '2026-12-04',
                'base' => 'USD',
                'quote' => 'KES',
                'rate' => 129.5,
                'providers' => [
                    ['key' => 'cbk', 'date' => '2026-12-04', 'rate' => 129.5],
                ],
            ], 200),
        ]);

        $quote = app(CurrencyRateService::class)->quote('USD', 'KES');

        $this->assertNotNull($quote);
        $this->assertContains('KES', app(CurrencyRateService::class)->currencies());
        $this->assertSame('129.5000000000', $quote['rate']);
        $this->assertSame('Frankfurter v2 blend · Central Bank of Kenya (CBK)', $quote['source']);
        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/v2/rate/usd/kes'));
        Http::assertNotSent(fn (ClientRequest $request): bool => str_contains($request->url(), 'open.er-api.com'));
    }

    public function test_historical_rates_are_requested_and_cached_by_exact_pair_and_date(): void
    {
        Http::fake(function (ClientRequest $request) {
            $date = str_contains($request->url(), 'date=2026-11-30') ? '2026-11-30' : '2026-12-01';
            $rate = $date === '2026-11-30' ? 0.91 : 0.93;

            return Http::response([
                'date' => $date,
                'base' => 'USD',
                'quote' => 'EUR',
                'rate' => $rate,
                'providers' => [['key' => 'ecb', 'date' => $date, 'rate' => $rate]],
            ], 200);
        });

        $service = app(CurrencyRateService::class);
        $first = $service->quote('USD', 'EUR', '2026-11-30');
        $cached = $service->quote('USD', 'EUR', '2026-11-30');
        $secondDate = $service->quote('USD', 'EUR', '2026-12-01');

        $this->assertSame('0.9100000000', $first['rate']);
        $this->assertSame('0.9100000000', $cached['rate']);
        $this->assertSame('2026-11-30', $cached['updated_at']);
        $this->assertSame('0.9300000000', $secondDate['rate']);
        Http::assertSentCount(2);
        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), 'date=2026-11-30'));
        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), 'date=2026-12-01'));
    }

    public function test_malformed_frankfurter_payload_does_not_use_a_nested_provider_rate_as_the_blended_rate(): void
    {
        Http::fake([
            'api.frankfurter.dev/*' => Http::response([
                'date' => '2026-12-03',
                'base' => 'USD',
                'quote' => 'EUR',
                'providers' => [['key' => 'ecb', 'date' => '2026-12-03', 'rate' => 0.91]],
            ], 200),
            'open.er-api.com/*' => Http::response([
                'result' => 'success',
                'base_code' => 'USD',
                'time_last_update_utc' => 'Thu, 03 Dec 2026 00:00:00 +0000',
                'rates' => ['EUR' => 0.90],
            ], 200),
        ]);

        $quote = app(CurrencyRateService::class)->quote('USD', 'EUR');

        $this->assertNotNull($quote);
        $this->assertSame('0.9000000000', $quote['rate']);
        $this->assertSame('open.er-api.com (fallback reference rate)', $quote['source']);
    }

    public function test_unsupported_pair_returns_unavailable_without_substituting_another_provider_or_base(): void
    {
        Http::fake([
            'api.frankfurter.dev/*' => Http::response(['status' => 404, 'message' => 'Rate not found'], 404),
            'open.er-api.com/*' => Http::response([
                'result' => 'success',
                'time_last_update_utc' => 'Thu, 03 Dec 2026 00:00:00 +0000',
                'rates' => ['NGN' => 1500],
            ], 200),
        ]);

        $this->assertNull(app(CurrencyRateService::class)->quote('KES', 'NGN'));
        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/v2/rate/kes/ngn'));
        Http::assertNotSent(fn (ClientRequest $request): bool => str_contains($request->url(), 'open.er-api.com'));
    }

    public function test_public_fallback_is_used_for_provider_outage_and_keeps_the_requested_pair(): void
    {
        Http::fake([
            'api.frankfurter.dev/*' => Http::response([], 503),
            'open.er-api.com/*' => Http::response([
                'result' => 'success',
                'base_code' => 'USD',
                'time_last_update_utc' => 'Thu, 03 Dec 2026 00:00:00 +0000',
                'rates' => ['KES' => 129.5, 'USD' => 1],
            ], 200),
        ]);

        $quote = app(CurrencyRateService::class)->quote('USD', 'KES');

        $this->assertNotNull($quote);
        $this->assertSame('129.5000000000', $quote['rate']);
        $this->assertSame('open.er-api.com (fallback reference rate)', $quote['source']);
        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), 'open.er-api.com/v6/latest/USD'));
    }

    public function test_stale_rate_is_scoped_to_the_exact_pair_and_requires_explicit_acceptance(): void
    {
        $cacheId = hash('sha256', implode('|', ['USD', 'EUR', 'latest']));
        Cache::put('public-fx:v2:stale:'.$cacheId, [
            'rate' => '0.9000000000',
            'updated_at' => '2026-11-30',
            'retrieved_at' => '2026-11-30T10:00:00+03:00',
            'source' => 'Frankfurter v2 blend · ECB',
        ], now()->addDays(7));

        Http::fake([
            'api.frankfurter.dev/*' => Http::response([], 503),
            'open.er-api.com/*' => Http::response([], 503),
        ]);

        $quote = app(CurrencyRateService::class)->quote('USD', 'EUR');

        $this->assertNotNull($quote);
        $this->assertSame('0.9000000000', $quote['rate']);
        $this->assertSame('2026-11-30T10:00:00+03:00', $quote['retrieved_at']);
        $this->assertTrue($quote['stale']);
        $this->assertNull(app(CurrencyRateService::class)->quote('EUR', 'USD'));
    }

    public function test_provider_connection_timeout_falls_back_safely_without_throwing(): void
    {
        Http::fake(function (ClientRequest $request) {
            if (str_contains($request->url(), 'api.frankfurter.dev')) {
                throw new ConnectionException('Connection timed out');
            }

            return Http::response([], 503);
        });

        $this->assertNull(app(CurrencyRateService::class)->quote('USD', 'EUR'));
    }

    public function test_provider_observation_older_than_requested_transaction_date_requires_acceptance(): void
    {
        $previousDate = now('UTC')->subDay()->toDateString();
        $today = now(config('app.timezone'))->toDateString();
        Http::fake([
            'api.frankfurter.dev/*' => Http::response([
                'date' => $previousDate,
                'base' => 'USD',
                'quote' => 'KES',
                'rate' => 129.5,
                'providers' => [['key' => 'cbk', 'date' => $previousDate, 'rate' => 129.5]],
            ], 200),
        ]);

        $service = app(CurrencyRateService::class);
        $first = $service->quote('USD', 'KES', $today);
        $cached = $service->quote('USD', 'KES', $today);

        $this->assertTrue($first['stale']);
        $this->assertTrue($cached['stale']);
        $this->assertSame($previousDate, $cached['updated_at']);
        Http::assertSentCount(1);
    }

    public function test_today_expense_fallback_with_an_older_observation_requires_acceptance_even_when_cached(): void
    {
        $previousObservation = now('UTC')->subDay()->startOfDay();
        $today = now(config('app.timezone'))->toDateString();
        Http::fake([
            'api.frankfurter.dev/*' => Http::response([], 503),
            'open.er-api.com/*' => Http::response([
                'result' => 'success',
                'base_code' => 'USD',
                'time_last_update_utc' => $previousObservation->toRfc7231String(),
                'rates' => ['KES' => 129.5],
            ], 200),
        ]);

        $service = app(CurrencyRateService::class);
        $first = $service->quote('USD', 'KES', $today);
        $cached = $service->quote('USD', 'KES', $today);

        $this->assertTrue($first['stale']);
        $this->assertTrue($cached['stale']);
        $this->assertSame($previousObservation->toDateString(), $cached['updated_at']);
        Http::assertSentCount(2);
    }

    public function test_historical_request_does_not_fall_back_to_a_latest_only_provider(): void
    {
        Http::fake([
            'api.frankfurter.dev/*' => Http::response([], 503),
            'open.er-api.com/*' => Http::response([
                'result' => 'success',
                'time_last_update_utc' => 'Thu, 03 Dec 2026 00:00:00 +0000',
                'rates' => ['EUR' => 0.9],
            ], 200),
        ]);

        $this->assertNull(app(CurrencyRateService::class)->quote('USD', 'EUR', '2026-11-30'));
        Http::assertNotSent(fn (ClientRequest $request): bool => str_contains($request->url(), 'open.er-api.com'));
    }

    public function test_invalid_pair_and_same_currency_are_handled_without_external_requests(): void
    {
        Http::fake();
        $service = app(CurrencyRateService::class);

        $this->assertNull($service->quote('XXX', 'KES'));
        $same = $service->quote('KES', 'KES');
        $this->assertSame('1.0000000000', $same['rate']);
        $this->assertSame('Same currency', $same['source']);
        Http::assertNothingSent();
    }
}

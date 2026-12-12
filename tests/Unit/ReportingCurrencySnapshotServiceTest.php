<?php

namespace Tests\Unit;

use App\Services\ReportingCurrencySnapshotService;
use DomainException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ReportingCurrencySnapshotServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_kes_reporting_snapshot_is_identity_and_uses_decimal_rounding(): void
    {
        $snapshot = app(ReportingCurrencySnapshotService::class)->snapshot('123.456', 'KES', 'KES', '2026-12-12');

        $this->assertSame([
            'base_currency' => 'KES',
            'reporting_amount' => '123.46',
            'reporting_exchange_rate' => '1.0000000000',
            'reporting_exchange_rate_date' => null,
            'reporting_exchange_rate_updated_at' => null,
            'reporting_exchange_rate_retrieved_at' => null,
            'reporting_exchange_rate_source' => 'Same currency',
        ], $snapshot);
        Http::assertNothingSent();
    }

    public function test_non_kes_reporting_snapshot_converts_the_kes_wallet_amount(): void
    {
        Http::fake([
            'api.frankfurter.dev/v2/rate/kes/usd*' => Http::response(
                '{"date":"2026-12-12","base":"KES","quote":"USD","rate":0.00765,"providers":[]}',
                200,
            ),
        ]);

        $snapshot = app(ReportingCurrencySnapshotService::class)->snapshot('123.45', 'KES', 'USD', '2026-12-12');

        $this->assertSame('USD', $snapshot['base_currency']);
        $this->assertSame('0.94', $snapshot['reporting_amount']);
        $this->assertSame('0.0076500000', $snapshot['reporting_exchange_rate']);
        $this->assertSame('2026-12-12', $snapshot['reporting_exchange_rate_date']);
        $this->assertSame('2026-12-12', $snapshot['reporting_exchange_rate_updated_at']);
        $this->assertNotEmpty($snapshot['reporting_exchange_rate_retrieved_at']);
        $this->assertSame('Frankfurter v2 blended reference rates', $snapshot['reporting_exchange_rate_source']);
    }

    public function test_stale_reporting_quote_requires_explicit_acceptance(): void
    {
        Http::fake([
            'api.frankfurter.dev/v2/rate/kes/usd*' => Http::response(
                '{"date":"2026-12-10","base":"KES","quote":"USD","rate":0.00760,"providers":[]}',
                200,
            ),
        ]);

        try {
            app(ReportingCurrencySnapshotService::class)->snapshot('100.00', 'KES', 'USD', '2026-12-12');
            $this->fail('A stale reporting quote must require explicit acceptance.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('stale', $exception->getMessage());
            $this->assertStringContainsString('0.0076000000', $exception->getMessage());
        }

        $snapshot = app(ReportingCurrencySnapshotService::class)->snapshot('100.00', 'KES', 'USD', '2026-12-12', true);
        $this->assertSame('USD', $snapshot['base_currency']);
        $this->assertSame('0.76', $snapshot['reporting_amount']);
        $this->assertSame('2026-12-10', $snapshot['reporting_exchange_rate_date']);
    }

    public function test_reporting_snapshot_fails_closed_when_provider_is_unavailable(): void
    {
        Http::fake(['api.frankfurter.dev/*' => Http::response([], 503)]);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('exchange rate is unavailable');

        app(ReportingCurrencySnapshotService::class)->snapshot('100.00', 'KES', 'USD', '2026-12-12');
    }

    public function test_non_kes_wallet_amount_cannot_be_used_as_a_reporting_source(): void
    {
        $this->expectException(DomainException::class);

        app(ReportingCurrencySnapshotService::class)->snapshot('123.45', 'USD', 'KES', '2026-12-12');
    }
}

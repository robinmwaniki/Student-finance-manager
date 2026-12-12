<?php

namespace Tests\Unit;

use App\Services\ReportingCurrencySnapshotService;
use App\Services\StaleReportingRateException;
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
        $snapshot = app(ReportingCurrencySnapshotService::class)->snapshot('123.456', 'KES', 'KES');

        $this->assertSame([
            'base_currency' => 'KES',
            'reporting_amount' => '123.46',
            'reporting_exchange_rate' => '1.0000000000',
            'reporting_exchange_rate_date' => null,
            'reporting_exchange_rate_updated_at' => null,
            'reporting_exchange_rate_retrieved_at' => null,
            'reporting_exchange_rate_source' => 'Same currency',
        ], $snapshot);
    }

    public function test_non_kes_reporting_snapshot_uses_the_quoted_historical_rate(): void
    {
        Http::fake([
            'api.frankfurter.dev/v2/rate/kes/usd*' => Http::response(
                '{"date":"2026-12-10","base":"KES","quote":"USD","rate":0.0075,"providers":[{"key":"CBK"}]}',
                200,
            ),
        ]);

        $snapshot = app(ReportingCurrencySnapshotService::class)->snapshot('100.00', 'KES', 'USD', '2026-12-10');

        $this->assertSame('USD', $snapshot['base_currency']);
        $this->assertSame('0.75', $snapshot['reporting_amount']);
        $this->assertSame('0.0075000000', $snapshot['reporting_exchange_rate']);
        $this->assertSame('2026-12-10', $snapshot['reporting_exchange_rate_date']);
        $this->assertSame('2026-12-10', $snapshot['reporting_exchange_rate_updated_at']);
        $this->assertNotEmpty($snapshot['reporting_exchange_rate_retrieved_at']);
        $this->assertStringContainsString('Central Bank of Kenya', $snapshot['reporting_exchange_rate_source']);
    }

    public function test_stale_reporting_rate_requires_explicit_acceptance(): void
    {
        Http::fake([
            'api.frankfurter.dev/v2/rate/kes/usd*' => Http::response(
                '{"date":"2026-12-09","base":"KES","quote":"USD","rate":0.0075,"providers":[{"key":"CBK"}]}',
                200,
            ),
        ]);

        try {
            app(ReportingCurrencySnapshotService::class)->snapshot('100.00', 'KES', 'USD', '2026-12-10');
            $this->fail('A stale reporting rate must require explicit acceptance.');
        } catch (StaleReportingRateException $exception) {
            $this->assertSame('KES', $exception->quote['from']);
            $this->assertSame('USD', $exception->quote['to']);
            $this->assertTrue($exception->quote['stale']);
            $this->assertSame('0.007500', $exception->quote['rate_display_6']);
        }

        $accepted = app(ReportingCurrencySnapshotService::class)->snapshot('100.00', 'KES', 'USD', '2026-12-10', true);
        $this->assertSame('0.75', $accepted['reporting_amount']);
        $this->assertSame('2026-12-09', $accepted['reporting_exchange_rate_date']);
    }

    public function test_non_kes_wallet_amount_cannot_be_used_as_a_reporting_source(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Reporting snapshots require a KES-denominated wallet posting.');

        app(ReportingCurrencySnapshotService::class)->snapshot('123.45', 'USD', 'KES');
    }

    public function test_unsupported_reporting_currency_is_rejected(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('The selected reporting currency is not supported.');

        app(ReportingCurrencySnapshotService::class)->snapshot('123.45', 'KES', 'XYZ');
    }

    public function test_snapshot_validation_rejects_an_amount_that_does_not_match_the_rate(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('The reporting amount does not match');

        app(ReportingCurrencySnapshotService::class)->assertValidSnapshot('100.00', 'KES', [
            'base_currency' => 'USD',
            'reporting_amount' => '0.80',
            'reporting_exchange_rate' => '0.0075000000',
            'reporting_exchange_rate_date' => '2026-12-10',
            'reporting_exchange_rate_updated_at' => '2026-12-10',
            'reporting_exchange_rate_retrieved_at' => '2026-12-10T10:00:00+03:00',
            'reporting_exchange_rate_source' => 'Frankfurter v2',
        ]);
    }
}

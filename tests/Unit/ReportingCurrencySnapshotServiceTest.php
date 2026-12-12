<?php

namespace Tests\Unit;

use App\Services\ReportingCurrencySnapshotService;
use DomainException;
use Tests\TestCase;

class ReportingCurrencySnapshotServiceTest extends TestCase
{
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

    public function test_non_kes_reporting_is_blocked_until_consumers_are_migrated(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Reporting currency conversion is not enabled');

        app(ReportingCurrencySnapshotService::class)->snapshot('123.45', 'KES', 'USD');
    }

    public function test_non_kes_wallet_amount_cannot_be_used_as_a_reporting_source(): void
    {
        $this->expectException(DomainException::class);

        app(ReportingCurrencySnapshotService::class)->snapshot('123.45', 'USD', 'KES');
    }
}

<?php

namespace App\\Services;

use DomainException;

class ReportingCurrencySnapshotService
{
    public function __construct(private readonly DecimalMathService $decimal) {}

    /**
     * Create the reporting leg from the amount already posted to the KES wallet.
     *
     * Non-KES reporting is deliberately blocked until the reporting consumers
     * and explicit FX-consent flow are migrated. This prevents a preference
     * change from silently changing the meaning of existing aggregates.
     *
     * @return array{base_currency: string, reporting_amount: string, reporting_exchange_rate: string, reporting_exchange_rate_date: null, reporting_exchange_rate_updated_at: null, reporting_exchange_rate_retrieved_at: null, reporting_exchange_rate_source: string}
     */
    public function snapshot(string $walletAmount, string $walletCurrency, string $reportingCurrency): array
    {
        $walletCurrency = strtoupper($walletCurrency);
        $reportingCurrency = strtoupper($reportingCurrency);

        if ($walletCurrency !== 'KES' || $reportingCurrency !== 'KES') {
            throw new DomainException('Reporting currency conversion is not enabled until all financial consumers are currency-safe.');
        }

        return [
            'base_currency' => 'KES',
            'reporting_amount' => $this->decimal->toFixed($walletAmount, 2),
            'reporting_exchange_rate' => '1.0000000000',
            'reporting_exchange_rate_date' => null,
            'reporting_exchange_rate_updated_at' => null,
            'reporting_exchange_rate_retrieved_at' => null,
            'reporting_exchange_rate_source' => 'Same currency',
        ];
    }
}

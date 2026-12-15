<?php

namespace App\Services;

use DomainException;

class ReportingCurrencySnapshotService
{
    public function __construct(
        private readonly DecimalMathService $decimal,
        private readonly CurrencyRateService $currencies,
    ) {}

    /**
     * Convert the KES wallet amount into the reporting currency captured at posting time.
     *
     * @return array{base_currency: string, reporting_amount: string, reporting_exchange_rate: string, reporting_exchange_rate_date: ?string, reporting_exchange_rate_updated_at: ?string, reporting_exchange_rate_retrieved_at: ?string, reporting_exchange_rate_source: string}
     */
    public function snapshot(
        string $walletAmount,
        string $walletCurrency,
        string $reportingCurrency,
        ?string $transactionDate = null,
        bool $acceptStale = false,
    ): array {
        $walletCurrency = strtoupper($walletCurrency);
        $reportingCurrency = strtoupper($reportingCurrency);

        if ($walletCurrency !== 'KES' || ! in_array($reportingCurrency, $this->currencies->currencies(), true)) {
            throw new DomainException('The selected reporting currency or wallet currency is not supported.');
        }

        if ($reportingCurrency === 'KES') {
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

        $quote = $this->currencies->quote('KES', $reportingCurrency, $transactionDate);
        if ($quote === null
            || ! is_string($quote['rate'] ?? null)
            || preg_match('/^\d+(?:\.\d+)?$/D', $quote['rate']) !== 1
            || $this->decimal->compare($quote['rate'], '0') <= 0
            || empty($quote['updated_at'])
            || empty($quote['retrieved_at'])
            || empty($quote['source'])) {
            throw new DomainException('A valid KES-to-reporting-currency exchange rate is unavailable. Keep KES selected or try again later.');
        }

        if (($quote['stale'] ?? false) === true && ! $acceptStale) {
            throw new DomainException('The KES-to-'.$reportingCurrency.' rate is stale ('.$quote['rate'].' from '.$quote['source'].', observed '.$quote['updated_at'].'). Review it and explicitly accept the cached rate before saving.');
        }

        $reportingAmount = $this->decimal->multiply($walletAmount, $quote['rate'], 2);
        if ($this->decimal->compare($reportingAmount, '999999999999.99') > 0) {
            throw new DomainException('The converted reporting amount exceeds the maximum supported transaction value.');
        }

        return [
            'base_currency' => $reportingCurrency,
            'reporting_amount' => $reportingAmount,
            'reporting_exchange_rate' => $this->decimal->toFixed($quote['rate'], 10),
            'reporting_exchange_rate_date' => $quote['updated_at'],
            'reporting_exchange_rate_updated_at' => $quote['updated_at'],
            'reporting_exchange_rate_retrieved_at' => $quote['retrieved_at'],
            'reporting_exchange_rate_source' => $quote['source'],
        ];
    }
}

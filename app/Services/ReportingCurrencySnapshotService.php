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
     * Convert a KES wallet posting into its immutable reporting-currency snapshot.
     *
     * @return array{base_currency:string,reporting_amount:string,reporting_exchange_rate:string,reporting_exchange_rate_date:?string,reporting_exchange_rate_updated_at:?string,reporting_exchange_rate_retrieved_at:?string,reporting_exchange_rate_source:string}
     */
    public function snapshot(
        string $walletAmount,
        string $walletCurrency,
        string $reportingCurrency,
        ?string $date = null,
        bool $acceptStale = false,
    ): array {
        $walletCurrency = strtoupper($walletCurrency);
        $reportingCurrency = strtoupper($reportingCurrency);

        if ($walletCurrency !== 'KES') {
            throw new DomainException('Reporting snapshots require a KES-denominated wallet posting.');
        }

        if (! in_array($reportingCurrency, $this->currencies->currencies(), true)) {
            throw new DomainException('The selected reporting currency is not supported.');
        }

        if ($reportingCurrency === 'KES') {
            $snapshot = [
                'base_currency' => 'KES',
                'reporting_amount' => $this->decimal->toFixed($walletAmount, 2),
                'reporting_exchange_rate' => '1.0000000000',
                'reporting_exchange_rate_date' => null,
                'reporting_exchange_rate_updated_at' => null,
                'reporting_exchange_rate_retrieved_at' => null,
                'reporting_exchange_rate_source' => 'Same currency',
            ];
            $this->assertValidSnapshot($walletAmount, $walletCurrency, $snapshot);

            return $snapshot;
        }

        $quote = $this->currencies->quote($walletCurrency, $reportingCurrency, $date);
        if ($quote === null
            || strtoupper((string) ($quote['from'] ?? '')) !== $walletCurrency
            || strtoupper((string) ($quote['to'] ?? '')) !== $reportingCurrency
            || ! is_string($quote['rate'] ?? null)
            || preg_match('/^\d+(?:\.\d+)?$/D', $quote['rate']) !== 1
            || $this->decimal->compare($quote['rate'], '0') <= 0
            || empty($quote['updated_at'])
            || empty($quote['retrieved_at'])
            || empty($quote['source'])) {
            throw new DomainException('A valid KES-to-'.$reportingCurrency.' reporting exchange rate is not available. Try again later.');
        }

        if (($quote['stale'] ?? false) === true && ! $acceptStale) {
            $quote['rate_display_6'] = $this->decimal->formatThousands($quote['rate'], 6);

            throw new StaleReportingRateException($quote);
        }

        $reportingAmount = $this->decimal->multiply($walletAmount, $quote['rate'], 2);
        if ($this->decimal->compare($reportingAmount, '999999999999.99') > 0) {
            throw new DomainException('The converted reporting amount exceeds the maximum supported transaction value.');
        }

        $snapshot = [
            'base_currency' => $reportingCurrency,
            'reporting_amount' => $reportingAmount,
            'reporting_exchange_rate' => $this->decimal->toFixed($quote['rate'], 10),
            'reporting_exchange_rate_date' => $quote['updated_at'],
            'reporting_exchange_rate_updated_at' => $quote['updated_at'],
            'reporting_exchange_rate_retrieved_at' => $quote['retrieved_at'],
            'reporting_exchange_rate_source' => mb_substr((string) $quote['source'], 0, 100),
        ];
        $this->assertValidSnapshot($walletAmount, $walletCurrency, $snapshot);

        return $snapshot;
    }

    /**
     * Validate a snapshot without making a provider request. Model guards use
     * this to prevent direct writes that omit or contradict conversion data.
     *
     * @param  array<string, mixed>  $snapshot
     */
    public function assertValidSnapshot(string $walletAmount, string $walletCurrency, array $snapshot): void
    {
        $walletCurrency = strtoupper($walletCurrency);
        $reportingCurrency = strtoupper((string) ($snapshot['base_currency'] ?? ''));
        $reportingAmount = $snapshot['reporting_amount'] ?? null;
        $rate = $snapshot['reporting_exchange_rate'] ?? null;
        $source = $snapshot['reporting_exchange_rate_source'] ?? null;

        if ($walletCurrency !== 'KES'
            || ! in_array($reportingCurrency, $this->currencies->currencies(), true)
            || ! is_string($reportingAmount)
            || preg_match('/^\d+(?:\.\d{1,2})?$/D', $reportingAmount) !== 1
            || ! is_string($rate)
            || preg_match('/^\d+(?:\.\d+)?$/D', $rate) !== 1
            || $this->decimal->compare($rate, '0') <= 0
            || ! is_string($source)
            || trim($source) === '') {
            throw new DomainException('The transaction reporting-currency snapshot is incomplete or invalid.');
        }

        if ($reportingCurrency === 'KES') {
            if ($this->decimal->compare($rate, '1') !== 0
                || $this->decimal->compare($reportingAmount, $walletAmount) !== 0
                || $source !== 'Same currency'
                || ($snapshot['reporting_exchange_rate_date'] ?? null) !== null
                || ($snapshot['reporting_exchange_rate_updated_at'] ?? null) !== null
                || ($snapshot['reporting_exchange_rate_retrieved_at'] ?? null) !== null) {
                throw new DomainException('KES reporting snapshots must be an exact 1:1 identity with no fabricated rate timestamps.');
            }

            return;
        }

        if (empty($snapshot['reporting_exchange_rate_date'])
            || empty($snapshot['reporting_exchange_rate_updated_at'])
            || empty($snapshot['reporting_exchange_rate_retrieved_at'])
            || $source === 'Same currency') {
            throw new DomainException('A non-KES reporting snapshot requires its rate observation, retrieval time and source.');
        }

        $expected = $this->decimal->multiply($walletAmount, $rate, 2);
        if ($this->decimal->compare($expected, $reportingAmount) !== 0) {
            throw new DomainException('The reporting amount does not match the KES wallet amount and stored exchange rate.');
        }
    }
}

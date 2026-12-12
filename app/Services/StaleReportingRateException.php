<?php

namespace App\Services;

use DomainException;

class StaleReportingRateException extends DomainException
{
    /**
     * @param array<string, mixed> $quote
     */
    public function __construct(public readonly array $quote)
    {
        parent::__construct('The KES-to-reporting-currency reference rate is stale and requires explicit acceptance.');
    }
}

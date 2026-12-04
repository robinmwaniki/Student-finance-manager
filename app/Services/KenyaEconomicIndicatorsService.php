<?php

namespace App\\Services;

use Illuminate\\Support\\Facades\\Cache;
use Illuminate\\Support\\Facades\\Http;
use Throwable;

class KenyaEconomicIndicatorsService
{
    private const INDICATORS = [
        'NY.GDP.MKTP.KD.ZG' => [
            'key' => 'gdp_growth',
            'name' => 'GDP growth',
            'description' => 'Annual change in real gross domestic product',
            'unit' => '%',
        ],
        'SL.UEM.TOTL.ZS' => [
            'key' => 'unemployment',
            'name' => 'Unemployment',
            'description' => 'Modeled ILO estimate of the total labour force',
            'unit' => '% of labour force',
        ],
        'FR.INR.LEND' => [
            'key' => 'lending_rate',
            'name' => 'Lending interest rate',
            'description' => 'Commercial bank lending rate',
            'unit' => '% per year',
        ],
        'BX.TRF.PWKR.CD.DT' => [
            'key' => 'remittances',
            'name' => 'Personal remittances received',
            'description' => 'Personal remittances received by Kenya',
            'unit' => 'current US$',
        ],
    ];

    public function indicators(): array
    {
        $items = [];

        foreach (self::INDICATORS as $code => $definition) {
            $items[] = $this->indicator($code, $definition);
        }

        return [
            'available' => collect($items)->contains(fn (array $item): bool => $item['available']),
            'country' => 'Kenya',
            'frequency' => 'Annual',
            'indicators' => $items,
            'source' => 'World Bank Indicators API',
            'fetched_at' => now('UTC')->toIso8601String(),
            'disclaimer' => 'Annual observations are published with a reporting lag and may be revised. These figures are economic context, not live market data or personal financial advice.',
        ];
    }

    private function indicator(string $code, array $definition): array
    {
        $freshKey = 'world-bank:kenya-economic:fresh:'.$code;
        $staleKey = 'world-bank:kenya-economic:stale:'.$code;
        $fresh = Cache::get($freshKey);

        if (is_array($fresh)) {
            return [...$fresh, 'stale' => false];
        }

        try {
            $response = Http::acceptJson()
                ->timeout(6)
                ->connectTimeout(3)
                ->get('https://api.worldbank.org/v2/country/KEN/indicator/'.rawurlencode($code), [
                    'format' => 'json',
                    'per_page' => 35,
                ]);

            $records = $response->successful() ? $response->json('1') : null;
            if (is_array($records)) {
                $values = collect($records)
                    ->filter(fn ($row): bool => is_array($row) && isset($row['date']) && is_numeric($row['value']))
                    ->map(fn ($row): array => [
                        'year' => (int) $row['date'],
                        'value' => (float) $row['value'],
                    ])
                    ->sortBy('year')
                    ->values()
                    ->all();

                if ($values !== []) {
                    $data = [
                        'available' => true,
                        ...$definition,
                        'code' => $code,
                        'values' => $values,
                        'latest' => $values[array_key_last($values)],
                        'source' => 'World Bank · '.$code,
                    ];
                    Cache::put($freshKey, $data, now()->addDay());
                    Cache::put($staleKey, $data, now()->addDays(7));

                    return [...$data, 'stale' => false];
                }
            }
        } catch (Throwable) {
            // Use the last validated observation when the provider is unavailable.
        }

        $stale = Cache::get($staleKey);
        if (is_array($stale)) {
            return [...$stale, 'stale' => true];
        }

        return [
            'available' => false,
            ...$definition,
            'code' => $code,
            'values' => [],
            'latest' => null,
            'source' => 'World Bank · '.$code,
            'stale' => false,
        ];
    }
}

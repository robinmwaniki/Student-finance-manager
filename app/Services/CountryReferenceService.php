<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class CountryReferenceService
{
    /**
     * @return array{available: bool, countries: array<int, array<string, mixed>>, source: string, fetched_at: string, stale: bool}
     */
    public function countries(): array
    {
        $freshKey = 'reference:countries:fresh';
        $staleKey = 'reference:countries:stale';
        $fresh = Cache::get($freshKey);

        if (is_array($fresh)) {
            return [...$fresh, 'stale' => false];
        }

        try {
            $response = Http::acceptJson()
                ->timeout(6)
                ->connectTimeout(3)
                ->get('https://countries.dev/countries', [
                    'fields' => 'name,alpha2Code,alpha3Code,flag,currencies,languages,callingCodes,timezones,capital,region',
                    'sort' => 'name',
                ]);
            $response->throw();
            $rows = $response->json();

            if (! is_array($rows) || ! array_is_list($rows)) {
                throw new \RuntimeException('Invalid country reference response.');
            }

            $countries = [];
            $seen = [];
            foreach ($rows as $row) {
                if (! is_array($row)
                    || ! is_string($row['name'] ?? null)
                    || ! preg_match('/^[A-Z]{2}$/', (string) ($row['alpha2Code'] ?? ''))) {
                    continue;
                }

                $code = $row['alpha2Code'];
                if (isset($seen[$code])) {
                    continue;
                }
                $seen[$code] = true;

                $currencies = array_values(array_filter(
                    is_array($row['currencies'] ?? null) ? $row['currencies'] : [],
                    fn ($currency): bool => is_array($currency)
                        && preg_match('/^[A-Z]{3}$/', (string) ($currency['code'] ?? ''))
                        && is_string($currency['name'] ?? null),
                ));

                $countries[] = [
                    'name' => mb_substr(trim(strip_tags($row['name'])), 0, 120),
                    'code' => $code,
                    'alpha3_code' => is_string($row['alpha3Code'] ?? null) ? $row['alpha3Code'] : null,
                    'flag' => is_string($row['flag'] ?? null) ? mb_substr($row['flag'], 0, 12) : null,
                    'capital' => is_string($row['capital'] ?? null) ? mb_substr(strip_tags($row['capital']), 0, 120) : null,
                    'region' => is_string($row['region'] ?? null) ? mb_substr(strip_tags($row['region']), 0, 80) : null,
                    'currencies' => $currencies,
                    'languages' => array_values(array_filter(is_array($row['languages'] ?? null) ? $row['languages'] : [], 'is_array')),
                    'calling_codes' => array_values(array_filter(is_array($row['callingCodes'] ?? null) ? $row['callingCodes'] : [], 'is_string')),
                    'timezones' => array_values(array_filter(is_array($row['timezones'] ?? null) ? $row['timezones'] : [], 'is_string')),
                ];
            }

            if ($countries === []) {
                throw new \RuntimeException('No valid country reference records returned.');
            }

            usort($countries, fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
            $data = [
                'available' => true,
                'countries' => $countries,
                'source' => 'countries.dev · GeoNames data (CC BY 4.0)',
                'fetched_at' => now('UTC')->toIso8601String(),
            ];
            Cache::put($freshKey, $data, now()->addDay());
            Cache::put($staleKey, $data, now()->addDays(30));

            return [...$data, 'stale' => false];
        } catch (Throwable) {
            $stale = Cache::get($staleKey);
            if (is_array($stale)) {
                return [...$stale, 'stale' => true];
            }

            return [
                'available' => false,
                'countries' => [],
                'countries' => config('country_reference_fallback', []),
                'source' => 'Bundled ISO reference fallback (Kenya remains the default)',
                'fetched_at' => now('UTC')->toIso8601String(),
                'stale' => false,
                'message' => 'Live country metadata is unavailable; showing the bundled reference subset.',
            ];
        }
    }
}

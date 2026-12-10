<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

class CheckExternalProviders extends Command
{
    protected $signature = 'finance:check-providers';

    protected $description = 'Run on-demand connectivity and response-shape checks for external data providers';

    public function handle(): int
    {
        $checks = [];
        $check = function (string $name, callable $request, callable $valid) use (&$checks): void {
            $startedAt = microtime(true);

            try {
                $response = $request();
                $latency = (int) round((microtime(true) - $startedAt) * 1000);

                if (! $response->successful()) {
                    $checks[] = [$name, 'unavailable', $latency.' ms', 'HTTP '.$response->status()];

                    return;
                }

                if (! $valid($response)) {
                    $checks[] = [$name, 'degraded', $latency.' ms', 'Unexpected response shape'];

                    return;
                }

                $checks[] = [$name, 'healthy', $latency.' ms', 'HTTP '.$response->status().' · schema valid'];
            } catch (Throwable) {
                $latency = (int) round((microtime(true) - $startedAt) * 1000);
                $checks[] = [$name, 'unavailable', $latency.' ms', 'Request or connection failure'];
            }
        };

        $headers = ['User-Agent' => 'StudentFinanceManager/1.0 (+https://github.com/robinmwaniki/Student-finance-manager)'];

        $check('Nominatim geocoding', fn () => Http::withHeaders($headers)->acceptJson()->timeout(8)->connectTimeout(3)
            ->get('https://nominatim.openstreetmap.org/search', ['q' => 'Nairobi, Kenya', 'format' => 'jsonv2', 'limit' => 1]),
            function ($response): bool {
                $firstResult = $response->json('0');

                return is_array($firstResult) && isset($firstResult['lat'], $firstResult['lon']);
            });

        $check('Open-Meteo weather', fn () => Http::acceptJson()->timeout(8)->connectTimeout(3)
            ->get('https://api.open-meteo.com/v1/forecast', [
                'latitude' => -1.286389,
                'longitude' => 36.817223,
                'current' => 'temperature_2m,weather_code',
                'timezone' => 'Africa/Nairobi',
            ]),
            fn ($response): bool => is_array($response->json('current'))
                && is_numeric($response->json('current.temperature_2m')));

        $check('Overpass nearby places', fn () => Http::withHeaders($headers)->asForm()->acceptJson()->timeout(18)->connectTimeout(4)
            ->post('https://overpass-api.de/api/interpreter', [
                'data' => '[out:json][timeout:10];node(around:1000,-1.286389,36.817223)[amenity~"^(bank|atm)$"];out 1;',
            ]),
            fn ($response): bool => is_array($response->json('elements')));

        $check('World Bank indicators', fn () => Http::acceptJson()->timeout(8)->connectTimeout(3)
            ->get('https://api.worldbank.org/v2/country/KEN/indicator/FP.CPI.TOTL.ZG', ['format' => 'json', 'per_page' => 1]),
            fn ($response): bool => is_array($response->json()) && array_key_exists(1, $response->json()));

        $year = now(config('app.timezone'))->format('Y');
        $check('Nager.Date holidays', fn () => Http::acceptJson()->timeout(8)->connectTimeout(3)
            ->get('https://date.nager.at/api/v3/PublicHolidays/'.$year.'/KE'),
            fn ($response): bool => is_array($response->json()));

        $check('CoinGecko prices', fn () => Http::acceptJson()->timeout(8)->connectTimeout(3)
            ->get('https://api.coingecko.com/api/v3/simple/price', ['ids' => 'bitcoin', 'vs_currencies' => 'usd']),
            fn ($response): bool => is_numeric($response->json('bitcoin.usd')));

        $check('Google News RSS', fn () => Http::withHeaders($headers)->timeout(8)->connectTimeout(3)
            ->get('https://news.google.com/rss/search', ['q' => 'Kenya finance economy', 'hl' => 'en-KE', 'gl' => 'KE', 'ceid' => 'KE:en']),
            function ($response): bool {
                $xml = @simplexml_load_string($response->body(), \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);

                return $xml !== false && isset($xml->channel);
            });

        $check('countries.dev metadata', fn () => Http::acceptJson()->timeout(8)->connectTimeout(3)
            ->get('https://countries.dev/countries', ['fields' => 'name,alpha2Code,currencies']),
            fn ($response): bool => is_array($response->json()) && array_is_list($response->json()));

        $check('Frankfurter KES reference rate', fn () => Http::acceptJson()->timeout(8)->connectTimeout(3)
            ->get('https://api.frankfurter.dev/v2/rate/kes/usd'),
            fn ($response): bool => is_array($response->json())
                && strtoupper((string) $response->json('base')) === 'KES'
                && strtoupper((string) $response->json('quote')) === 'USD'
                && is_numeric($response->json('rate'))
                && (float) $response->json('rate') > 0);

        $check('open.er-api current-rate fallback', fn () => Http::acceptJson()->timeout(8)->connectTimeout(3)
            ->get('https://open.er-api.com/v6/latest/KES'),
            fn ($response): bool => $response->json('result') === 'success'
                && strtoupper((string) $response->json('base_code')) === 'KES'
                && is_numeric($response->json('rates.USD'))
                && (float) $response->json('rates.USD') > 0);

        $check('Open Food Facts barcode lookup', fn () => Http::withHeaders($headers)->acceptJson()->timeout(8)->connectTimeout(3)
            ->get('https://world.openfoodfacts.org/api/v2/product/3017620422003.json'),
            fn ($response): bool => is_array($response->json()) && array_key_exists('status', $response->json()));

        $checks[] = [
            'Alpha Vantage (optional)',
            filled(config('services.alpha_vantage.key')) ? 'configured' : 'not configured',
            '—',
            'Credential presence only; no key value displayed and no request sent',
        ];

        $this->table(['Provider', 'Status', 'Latency', 'Diagnostic'], $checks);

        $unhealthy = collect($checks)->contains(fn (array $row): bool => in_array($row[1], ['unavailable', 'degraded'], true));
        $this->comment('On-demand diagnostic only. Checks use a generic Nairobi test location; no user coordinates, account data or financial records are sent.');
        $this->comment('A healthy response confirms connectivity and a basic schema contract at this moment, not a provider SLA or full user-interface verification.');

        return $unhealthy ? self::FAILURE : self::SUCCESS;
    }
}

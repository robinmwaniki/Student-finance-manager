<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CheckExternalProvidersTest extends TestCase
{
    public function test_provider_diagnostic_checks_keyless_endpoints_and_only_reports_alpha_vantage_key_presence(): void
    {
        config(['services.alpha_vantage.key' => 'never-print-this-secret']);
        Http::fake(function (Request $request) {
            $url = $request->url();

            if (str_contains($url, 'nominatim.openstreetmap.org')) {
                return Http::response([['lat' => '-1.28', 'lon' => '36.81']], 200);
            }

            if (str_contains($url, 'api.open-meteo.com')) {
                return Http::response(['current' => ['temperature_2m' => 23.5]], 200);
            }

            if (str_contains($url, 'overpass-api.de')) {
                return Http::response(['elements' => []], 200);
            }

            if (str_contains($url, 'api.worldbank.org')) {
                return Http::response([['page' => 1], []], 200);
            }

            if (str_contains($url, 'date.nager.at')) {
                return Http::response([], 200);
            }

            if (str_contains($url, 'api.coingecko.com')) {
                return Http::response(['bitcoin' => ['usd' => 65000]], 200);
            }

            if (str_contains($url, 'news.google.com')) {
                return Http::response('<rss><channel><item><title>Finance update</title></item></channel></rss>', 200);
            }

            if (str_contains($url, 'countries.dev')) {
                return Http::response([['name' => 'Kenya', 'alpha2Code' => 'KE']], 200);
            }

            if (str_contains($url, 'api.frankfurter.dev')) {
                return Http::response(['base' => 'KES', 'quote' => 'USD', 'rate' => 0.0077], 200);
            }

            if (str_contains($url, 'open.er-api.com')) {
                return Http::response(['result' => 'success', 'base_code' => 'KES', 'rates' => ['USD' => 0.0077]], 200);
            }

            if (str_contains($url, 'world.openfoodfacts.org')) {
                return Http::response(['status' => 1], 200);
            }

            return Http::response([], 404);
        });

        $this->assertSame(0, Artisan::call('finance:check-providers'));

        $output = Artisan::output();
        $this->assertStringContainsString('Open-Meteo weather', $output);
        $this->assertStringContainsString('Checked at', $output);
        $this->assertStringContainsString('Weather retrieval used coordinates returned by the Nominatim Nairobi test lookup.', $output);
        $this->assertStringContainsString('Overpass nearby places', $output);
        $this->assertStringContainsString('Alpha Vantage (optional)', $output);
        $this->assertStringContainsString('configured', $output);
        $this->assertStringNotContainsString('never-print-this-secret', $output);
        Http::assertSentCount(11);
        Http::assertSent(function (Request $request): bool {
            if (! str_contains($request->url(), 'api.open-meteo.com')) {
                return false;
            }

            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return ($query['latitude'] ?? null) === '-1.28'
                && ($query['longitude'] ?? null) === '36.81';
        });
    }

    public function test_provider_diagnostic_returns_failure_when_a_provider_is_unavailable(): void
    {
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'api.coingecko.com')) {
                return Http::response(['error' => 'rate limited'], 429);
            }

            if (str_contains($request->url(), 'nominatim.openstreetmap.org')) {
                return Http::response([['lat' => '-1.28', 'lon' => '36.81']], 200);
            }

            if (str_contains($request->url(), 'api.open-meteo.com')) {
                return Http::response(['current' => ['temperature_2m' => 23.5]], 200);
            }

            if (str_contains($request->url(), 'overpass-api.de')) {
                return Http::response(['elements' => []], 200);
            }

            if (str_contains($request->url(), 'api.worldbank.org')) {
                return Http::response([['page' => 1], []], 200);
            }

            if (str_contains($request->url(), 'date.nager.at')) {
                return Http::response([], 200);
            }

            if (str_contains($request->url(), 'news.google.com')) {
                return Http::response('<rss><channel /></rss>', 200);
            }

            if (str_contains($request->url(), 'countries.dev')) {
                return Http::response([['name' => 'Kenya']], 200);
            }

            if (str_contains($request->url(), 'api.frankfurter.dev')) {
                return Http::response(['base' => 'KES', 'quote' => 'USD', 'rate' => 0.0077], 200);
            }

            if (str_contains($request->url(), 'open.er-api.com')) {
                return Http::response(['result' => 'success', 'base_code' => 'KES', 'rates' => ['USD' => 0.0077]], 200);
            }

            if (str_contains($request->url(), 'world.openfoodfacts.org')) {
                return Http::response(['status' => 1], 200);
            }

            return Http::response([], 404);
        });

        $this->assertSame(1, Artisan::call('finance:check-providers'));
        $this->assertStringContainsString('unavailable', Artisan::output());
    }
}

<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\SkylineWeatherService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class SkylineWeatherTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_weather_uses_skyline_geocoding_forecast_and_air_quality_without_api_keys(): void
    {
        Http::fake([
            'geocoding-api.open-meteo.com/v1/search*' => Http::response([
                'results' => [['name' => 'Nairobi', 'admin1' => 'Nairobi County', 'country' => 'Kenya', 'latitude' => -1.2864, 'longitude' => 36.8172]],
            ]),
            'api.open-meteo.com/v1/forecast*' => Http::response([
                'timezone' => 'Africa/Nairobi',
                'current' => ['temperature_2m' => 24.5, 'apparent_temperature' => 25.0, 'relative_humidity_2m' => 55, 'weather_code' => 1],
                'hourly' => [
                    'time' => ['2026-12-16T12:00', '2026-12-16T13:00'],
                    'temperature_2m' => [24.5, 25.0],
                    'precipitation_probability' => [10, 20],
                    'precipitation' => [0.0, 0.1],
                    'uv_index' => [6.0, 7.0],
                    'weather_code' => [1, 2],
                ],
                'daily' => [
                    'time' => ['2026-12-16', '2026-12-17'],
                    'weather_code' => [1, 3],
                    'temperature_2m_max' => [27.0, 26.0],
                    'temperature_2m_min' => [18.0, 17.0],
                    'precipitation_probability_max' => [20, 35],
                    'uv_index_max' => [8.0, 7.0],
                    'sunrise' => ['2026-12-16T06:10', '2026-12-17T06:10'],
                    'sunset' => ['2026-12-16T18:35', '2026-12-17T18:35'],
                ],
            ]),
            'air-quality-api.open-meteo.com/v1/air-quality*' => Http::response([
                'hourly' => [
                    'time' => [now()->format('Y-m-d\TH:00')],
                    'us_aqi' => [42],
                    'pm2_5' => [8.2],
                    'pm10' => [12.4],
                ],
            ]),
        ]);

        $user = User::create([
            'fullname' => 'Skyline Weather Test',
            'email' => 'skyline-'.Str::uuid().'@example.test',
            'password' => 'StrongPassword123',
        ]);

        $this->actingAs($user)->postJson(route('market.weather'), ['location' => 'Nairobi', 'include_outlook' => true])
            ->assertOk()
            ->assertJsonPath('location', 'Nairobi, Nairobi County, Kenya')
            ->assertJsonPath('current.temperature_2m', 24.5)
            ->assertJsonPath('daily.0.temperature_max', 27)
            ->assertJsonPath('hourly.1.precipitation_probability', 20)
            ->assertJsonPath('air_quality.us_aqi', 42)
            ->assertJsonPath('air_quality.category', 'Good')
            ->assertJsonPath('air_quality.modelled', true);

        Http::assertSentCount(3);
    }

    public function test_skyline_geocoding_is_cached_and_rejects_malformed_results(): void
    {
        Http::fake([
            'geocoding-api.open-meteo.com/*' => Http::response(['results' => [
                ['name' => 'Nairobi', 'latitude' => -1.28, 'longitude' => 36.81, 'country' => 'Kenya'],
            ]]),
        ]);

        $service = app(\App\Services\SkylineWeatherService::class);
        $first = $service->geocode('  Nairobi  ');
        $second = $service->geocode('nairobi');

        $this->assertSame($first, $second);
        $this->assertSame('Nairobi, Kenya', $first['label']);
        Http::assertSentCount(1);
    }

    public function test_skyline_geocoding_rejects_malformed_provider_results(): void
    {
        Http::fake([
            '*geocoding-api.open-meteo.com*' => Http::response(['results' => [['name' => 'Broken']]]),
        ]);

        $this->assertNull(app(\App\Services\SkylineWeatherService::class)->geocode('Malformed place'));
        Http::assertSentCount(1);
    }

    public function test_forecast_provider_failure_returns_unavailable_without_affecting_ledger(): void
    {
        Http::fake(['api.open-meteo.com/*' => Http::response([], 503)]);

        $result = app(\App\Services\SkylineWeatherService::class)->forecast(-1.28, 36.81);

        $this->assertFalse($result['available']);
        $this->assertStringContainsString('temporarily unavailable', $result['message']);
        Http::assertSentCount(1);
    }
}

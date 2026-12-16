<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class MarketWeatherRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_weather_endpoint_accepts_browser_coordinates_and_returns_complete_current_conditions(): void
    {
        Http::fake([
            'api.open-meteo.com/*' => Http::response([
                'timezone' => 'Africa/Nairobi',
                'current' => [
                    'time' => '2026-12-09T14:00',
                    'temperature_2m' => 24.5,
                    'relative_humidity_2m' => 55,
                    'apparent_temperature' => 25.0,
                    'precipitation' => 0,
                    'weather_code' => 1,
                    'wind_speed_10m' => 12.0,
                ],
            ], 200),
        ]);

        $response = $this->actingAs($this->makeUser())
            ->postJson(route('market.weather'), [
                'latitude' => -1.286389,
                'longitude' => 36.817223,
            ]);

        $response->assertOk()
            ->assertJsonPath('available', true)
            ->assertJsonPath('current.temperature_2m', 24.5)
            ->assertJsonPath('current.relative_humidity_2m', 55)
            ->assertJsonPath('current.apparent_temperature', 25)
            ->assertJsonPath('current.wind_speed_10m', 12)
            ->assertJsonPath('timezone', 'Africa/Nairobi')
            ->assertJsonPath('source', 'Open-Meteo')
            ->assertJsonPath('location', 'Location selected in your browser')
            ->assertJsonPath('stale', false);

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), 'api.open-meteo.com')
            && (float) $request['latitude'] === -1.286389
            && (float) $request['longitude'] === 36.817223);
    }

    public function test_weather_endpoint_geocodes_manual_search_before_fetching_forecast(): void
    {
        Http::fake([
            'nominatim.openstreetmap.org/*' => Http::response([
                ['lat' => '-1.286389', 'lon' => '36.817223', 'display_name' => '<b>Nairobi</b>, Kenya'],
            ], 200),
            'api.open-meteo.com/*' => Http::response([
                'timezone' => 'Africa/Nairobi',
                'current' => [
                    'temperature_2m' => 23.0,
                    'relative_humidity_2m' => 60,
                    'apparent_temperature' => 23.5,
                    'precipitation' => 0,
                    'weather_code' => 2,
                    'wind_speed_10m' => 8.0,
                ],
            ], 200),
        ]);

        $this->actingAs($this->makeUser())
            ->postJson(route('market.weather'), ['location' => 'Nairobi'])
            ->assertOk()
            ->assertJsonPath('current.temperature_2m', 23)
            ->assertJsonPath('location', 'Nairobi, Kenya')
            ->assertJsonPath('source', 'Open-Meteo');

        Http::assertSentCount(2);
    }

    public function test_weather_endpoint_returns_unavailable_for_malformed_provider_payload(): void
    {
        // The cache is shared across feature tests; clear both tiers for this exact
        // coordinate key so this test exercises the malformed provider response.
        Cache::forget('market:fresh:weather:12.35:45.68');
        Cache::forget('market:stale:weather:12.35:45.68');

        Http::fake([
            'api.open-meteo.com/*' => Http::response([
                'timezone' => 'Africa/Nairobi',
                'current' => ['temperature_2m' => null],
            ], 200),
        ]);

        $this->actingAs($this->makeUser())
            ->postJson(route('market.weather'), [
                'latitude' => 12.3456,
                'longitude' => 45.6789,
            ])
            ->assertStatus(503)
            ->assertJsonPath('message', 'This information is temporarily unavailable. Please try again later.');

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), 'api.open-meteo.com/v1/forecast')
            && (float) $request['latitude'] === 12.3456
            && (float) $request['longitude'] === 45.6789);
    }

    public function test_weather_endpoint_serves_stale_cached_conditions_when_provider_is_unavailable(): void
    {
        Cache::put('market:stale:weather:-1.29:36.82', [
            'available' => true,
            'current' => [
                'temperature_2m' => 22.0,
                'relative_humidity_2m' => 65,
                'apparent_temperature' => 22.0,
                'precipitation' => 0,
                'weather_code' => 3,
                'wind_speed_10m' => 6.0,
            ],
            'timezone' => 'Africa/Nairobi',
            'source' => 'Open-Meteo',
            'fetched_at' => '2026-12-09T08:00:00+00:00',
            'delay_note' => 'Current conditions are model-based.',
        ], now()->addHours(3));

        Http::fake([
            'api.open-meteo.com/*' => Http::response([], 503),
        ]);

        $this->actingAs($this->makeUser())
            ->postJson(route('market.weather'), [
                'latitude' => -1.286389,
                'longitude' => 36.817223,
            ])
            ->assertOk()
            ->assertJsonPath('available', true)
            ->assertJsonPath('current.temperature_2m', 22)
            ->assertJsonPath('stale', true)
            ->assertJsonPath('source', 'Open-Meteo');
    }

    public function test_weather_endpoint_rejects_unresolved_manual_locations_without_calling_weather_provider(): void
    {
        Http::fake([
            'nominatim.openstreetmap.org/*' => Http::response([], 200),
            'api.open-meteo.com/*' => Http::response([], 200),
        ]);

        $this->actingAs($this->makeUser())
            ->postJson(route('market.weather'), ['location' => 'Unknown place'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'We could not find that location.');

        Http::assertSentCount(1);
    }

    public function test_weather_endpoint_validates_browser_coordinates(): void
    {
        Http::fake();

        $this->actingAs($this->makeUser())
            ->postJson(route('market.weather'), [
                'latitude' => 120,
                'longitude' => 36.8,
            ])
            ->assertUnprocessable();

        Http::assertNothingSent();
    }

    private function makeUser(): User
    {
        return User::create([
            'fullname' => 'Weather Regression User',
            'email' => 'weather-'.Str::uuid().'@example.test',
            'password' => 'StrongPassword123',
        ]);
    }
}

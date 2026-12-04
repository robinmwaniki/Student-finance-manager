<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class KenyaEconomicIndicatorsTest extends TestCase
{
    use RefreshDatabase;

    public function test_economic_endpoint_returns_four_sorted_annual_observations_and_caches_them(): void
    {
        Http::fake(function (ClientRequest $request) {
            return Http::response([
                ['page' => 1],
                [
                    ['date' => '2024', 'value' => 4.25],
                    ['date' => '2022', 'value' => 5.1],
                    ['date' => '2023', 'value' => 4.8],
                ],
            ], 200);
        });

        $user = $this->makeUser();

        $this->actingAs($user)->getJson(route('market.data', ['section' => 'economy']))
            ->assertOk()
            ->assertJsonPath('available', true)
            ->assertJsonPath('country', 'Kenya')
            ->assertJsonPath('frequency', 'Annual')
            ->assertJsonPath('indicators.0.key', 'gdp_growth')
            ->assertJsonPath('indicators.0.latest.year', 2024)
            ->assertJsonPath('indicators.0.values.0.year', 2022)
            ->assertJsonPath('indicators.0.stale', false)
            ->assertJsonPath('indicators.3.key', 'remittances');

        $this->actingAs($user)->getJson(route('market.data', ['section' => 'economy']))->assertOk();

        Http::assertSentCount(4);
    }

    public function test_one_unavailable_series_does_not_hide_the_other_economic_indicators(): void
    {
        Http::fake(function (ClientRequest $request) {
            if (str_contains($request->url(), 'SL.UEM.TOTL.ZS')) {
                return Http::response([], 503);
            }

            return Http::response([
                ['page' => 1],
                [['date' => '2024', 'value' => 3.5]],
            ], 200);
        });

        $this->actingAs($this->makeUser())
            ->getJson(route('market.data', ['section' => 'economy']))
            ->assertOk()
            ->assertJsonPath('available', true)
            ->assertJsonPath('indicators.0.available', true)
            ->assertJsonPath('indicators.1.available', false)
            ->assertJsonPath('indicators.1.latest', null)
            ->assertJsonPath('indicators.2.available', true);
    }

    public function test_all_world_bank_failures_return_a_graceful_unavailable_payload(): void
    {
        Http::fake(['api.worldbank.org/*' => Http::response([], 503)]);

        $this->actingAs($this->makeUser())
            ->getJson(route('market.data', ['section' => 'economy']))
            ->assertOk()
            ->assertJsonPath('available', false)
            ->assertJsonCount(4, 'indicators')
            ->assertJsonPath('indicators.0.available', false);
    }

    public function test_each_series_can_fall_back_to_its_own_stale_cache(): void
    {
        Cache::put('world-bank:kenya-economic:stale:NY.GDP.MKTP.KD.ZG', [
            'available' => true,
            'key' => 'gdp_growth',
            'name' => 'GDP growth',
            'description' => 'Annual change in real gross domestic product',
            'unit' => '%',
            'code' => 'NY.GDP.MKTP.KD.ZG',
            'values' => [['year' => 2023, 'value' => 5.2]],
            'latest' => ['year' => 2023, 'value' => 5.2],
            'source' => 'World Bank · NY.GDP.MKTP.KD.ZG',
        ], now()->addDays(3));

        Http::fake(['api.worldbank.org/*' => Http::response([], 503)]);

        $this->actingAs($this->makeUser())
            ->getJson(route('market.data', ['section' => 'economy']))
            ->assertOk()
            ->assertJsonPath('indicators.0.available', true)
            ->assertJsonPath('indicators.0.latest.year', 2023)
            ->assertJsonPath('indicators.0.stale', true)
            ->assertJsonPath('indicators.1.available', false);
    }

    public function test_malformed_world_bank_payload_is_treated_as_unavailable(): void
    {
        Http::fake(['api.worldbank.org/*' => Http::response(['unexpected' => 'shape'], 200)]);

        $this->actingAs($this->makeUser())
            ->getJson(route('market.data', ['section' => 'economy']))
            ->assertOk()
            ->assertJsonPath('available', false)
            ->assertJsonPath('indicators.0.available', false)
            ->assertJsonPath('indicators.3.latest', null);
    }

    private function makeUser(): User
    {
        return User::create([
            'fullname' => 'Economic Data Test User',
            'email' => 'economic-'.Str::uuid().'@example.test',
            'password' => 'StrongPassword123',
        ]);
    }
}

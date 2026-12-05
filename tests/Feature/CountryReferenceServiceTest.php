<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CountryReferenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class CountryReferenceServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_country_reference_data_is_normalized_deduplicated_and_cached(): void
    {
        Http::fake([
            'countries.dev/countries*' => Http::response([
                [
                    'name' => 'Kenya',
                    'alpha2Code' => 'KE',
                    'alpha3Code' => 'KEN',
                    'flag' => '🇰🇪',
                    'capital' => 'Nairobi',
                    'region' => 'Africa',
                    'currencies' => [['code' => 'KES', 'name' => 'Kenyan shilling', 'symbol' => 'KSh']],
                    'languages' => [['name' => 'English']],
                    'callingCodes' => ['254'],
                    'timezones' => ['UTC+03:00'],
                ],
                [
                    'name' => 'Kenya duplicate',
                    'alpha2Code' => 'KE',
                    'currencies' => [['code' => 'KES']],
                ],
                ['name' => '<script>invalid</script>', 'alpha2Code' => 'bad'],
            ], 200),
        ]);

        $service = app(CountryReferenceService::class);
        $first = $service->countries();
        $second = $service->countries();

        $this->assertTrue($first['available']);
        $this->assertCount(1, $first['countries']);
        $this->assertSame('KE', $first['countries'][0]['code']);
        $this->assertSame('KES', $first['countries'][0]['currencies'][0]['code']);
        $this->assertSame('countries.dev · GeoNames data (CC BY 4.0)', $first['source']);
        $this->assertFalse($second['stale']);
        Http::assertSentCount(1);
    }

    public function test_country_reference_service_uses_stale_cache_when_provider_fails(): void
    {
        Cache::put('reference:countries:stale', [
            'available' => true,
            'countries' => [['name' => 'Kenya', 'code' => 'KE', 'currencies' => [['code' => 'KES']]]],
            'source' => 'countries.dev',
            'fetched_at' => now('UTC')->toIso8601String(),
        ], now()->addDays(30));
        Http::fake(['countries.dev/*' => Http::response([], 503)]);

        $result = app(CountryReferenceService::class)->countries();

        $this->assertTrue($result['available']);
        $this->assertTrue($result['stale']);
        $this->assertSame('KE', $result['countries'][0]['code']);
    }


    public function test_country_reference_service_uses_bundled_catalog_when_provider_and_cache_are_unavailable(): void
    {
        Cache::forget('reference:countries:fresh');
        Cache::forget('reference:countries:stale');
        Http::fake(['countries.dev/*' => Http::response([], 503)]);

        $result = app(CountryReferenceService::class)->countries();

        $this->assertTrue($result['available']);
        $this->assertFalse($result['stale']);
        $this->assertSame('Bundled ISO reference fallback (Kenya remains the default)', $result['source']);
        $this->assertNotEmpty($result['countries']);
        $kenya = collect($result['countries'])->firstWhere('code', 'KE');
        $this->assertSame('KES', $kenya['currencies'][0]['code']);
        Http::assertSentCount(1);
    }

    public function test_country_reference_service_keeps_countries_with_missing_currency_metadata(): void
    {
        Http::fake([
            'countries.dev/countries*' => Http::response([
                ['name' => 'Kenya', 'alpha2Code' => 'KE', 'currencies' => [['code' => 'bad']]],
                ['name' => 'Uganda', 'alpha2Code' => 'UG'],
            ], 200),
        ]);

        $result = app(CountryReferenceService::class)->countries();

        $this->assertTrue($result['available']);
        $this->assertCount(2, $result['countries']);
        $this->assertSame([], $result['countries'][0]['currencies']);
        $this->assertSame([], $result['countries'][1]['currencies']);
    }

    public function test_country_reference_endpoint_requires_authentication(): void
    {
        $this->getJson(route('market.countries'))->assertUnauthorized();
    }

    public function test_country_reference_endpoint_returns_normalized_data_to_authenticated_user(): void
    {
        Http::fake([
            'countries.dev/countries*' => Http::response([
                ['name' => 'Kenya', 'alpha2Code' => 'KE', 'currencies' => [['code' => 'KES']]],
            ], 200),
        ]);
        $user = User::create([
            'fullname' => 'Country Test User',
            'email' => 'country-'.Str::uuid().'@example.test',
            'password' => 'StrongPassword123',
        ]);

        $this->actingAs($user)->getJson(route('market.countries'))
            ->assertOk()
            ->assertJsonPath('available', true)
            ->assertJsonPath('countries.0.code', 'KE');
    }
}

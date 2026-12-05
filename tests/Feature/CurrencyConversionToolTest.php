<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class CurrencyConversionToolTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_converter_supports_historical_frankfurter_rates_and_decimal_safe_results(): void
    {
        Http::fake([
            'api.frankfurter.dev/v2/rate/usd/kes*' => Http::response([
                'date' => '2026-12-04',
                'base' => 'USD',
                'quote' => 'KES',
                'rate' => 130.123456789,
                'providers' => [['key' => 'cbk', 'date' => '2026-12-04', 'rate' => 130.123456789]],
            ], 200),
        ]);

        $response = $this->actingAs($this->makeUser())->post(route('tools.currency'), [
            'amount' => '10.01',
            'from' => 'USD',
            'to' => 'KES',
            'date' => '2026-12-04',
        ]);

        $response->assertRedirect()->assertSessionHas('currency_result', function (array $result): bool {
            return $result['converted'] === '1302.54'
                && $result['rate'] === '130.1234567890'
                && $result['updated_at'] === '2026-12-04'
                && filled($result['retrieved_at'])
                && str_contains($result['source'], 'Central Bank of Kenya');
        });

        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'date=2026-12-04'));
    }

    public function test_manual_rate_is_an_explicit_unverified_fallback_and_does_not_call_a_provider(): void
    {
        Http::fake();

        $response = $this->actingAs($this->makeUser())->post(route('tools.currency'), [
            'amount' => '10.01',
            'from' => 'USD',
            'to' => 'KES',
            'date' => '2026-12-04',
            'manual_rate' => '129.5',
        ]);

        $response->assertRedirect()->assertSessionHas('currency_result', function (array $result): bool {
            return $result['converted'] === '1296.30'
                && $result['rate'] === '129.5000000000'
                && $result['manual'] === true
                && $result['source'] === 'Manual rate entered by user (not verified)';
        });

        Http::assertNothingSent();
    }

    public function test_unsupported_pair_is_reported_without_automatic_base_substitution(): void
    {
        Http::fake([
            'api.frankfurter.dev/*' => Http::response(['message' => 'Rate not found'], 404),
            'open.er-api.com/*' => Http::response([], 200),
        ]);

        $this->actingAs($this->makeUser())->post(route('tools.currency'), [
            'amount' => '5.00',
            'from' => 'USD',
            'to' => 'NGN',
        ])->assertSessionHasErrors('currency');

        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'open.er-api.com'));
    }

    private function makeUser(): User
    {
        return User::create([
            'fullname' => 'Currency Tool Test User',
            'email' => 'currency-tool-'.Str::uuid().'@example.test',
            'password' => 'StrongPassword123',
        ]);
    }
}

<?php

namespace Tests\Feature;

use App\Services\BarcodeLookupService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class BarcodeLookupServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        RateLimiter::clear('open-food-facts:product-read-limit');
    }

    public function test_v3_lookup_returns_only_editable_product_identity_and_caches_success(): void
    {
        Http::fake([
            'world.openfoodfacts.org/api/v3/product/1234567890123*' => Http::response([
                'status' => 'success',
                'product' => [
                    'product_name' => 'Maize Flour',
                    'brands' => 'Example Brand',
                    'categories_tags' => ['en:food', 'en:groceries'],
                    'price' => 999,
                ],
            ], 200),
        ]);

        $service = app(BarcodeLookupService::class);
        $first = $service->lookup('1234567890123');
        $second = $service->lookup('1234567890123');

        $this->assertSame([
            'name' => 'Maize Flour',
            'brand' => 'Example Brand',
            'category' => 'Groceries',
        ], $first);
        $this->assertSame($first, $second);
        $this->assertArrayNotHasKey('price', $first);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/api/v3/product/1234567890123')
            && str_contains($request->url(), 'fields=product_name')
            && $request->hasHeader('User-Agent', 'StudentFinanceManager/1.0 (https://github.com/robinmwaniki/Student-finance-manager)'));
    }

    public function test_not_found_and_malformed_products_are_negative_cached(): void
    {
        Http::fake([
            'world.openfoodfacts.org/api/v3/product/11111111*' => Http::response([
                'status' => 'failure',
                'product' => null,
            ], 200),
            'world.openfoodfacts.org/api/v3/product/22222222*' => Http::response([
                'status' => 'success',
                'product' => ['brands' => 'Missing product name'],
            ], 200),
        ]);

        $service = app(BarcodeLookupService::class);

        $this->assertNull($service->lookup('11111111'));
        $this->assertNull($service->lookup('11111111'));
        $this->assertNull($service->lookup('22222222'));
        $this->assertNull($service->lookup('22222222'));

        Http::assertSentCount(2);
    }

    public function test_rate_limited_and_unavailable_responses_fall_back_without_throwing(): void
    {
        Http::fake([
            'world.openfoodfacts.org/api/v3/product/33333333*' => Http::response(['message' => 'Too many requests'], 429),
            'world.openfoodfacts.org/api/v3/product/44444444*' => Http::response(['message' => 'Unavailable'], 503),
        ]);

        $service = app(BarcodeLookupService::class);

        $this->assertNull($service->lookup('33333333'));
        $this->assertNull($service->lookup('33333333'));
        $this->assertNull($service->lookup('44444444'));
        $this->assertNull($service->lookup('44444444'));

        Http::assertSentCount(3);
    }

    public function test_connection_timeout_is_retried_once_then_negative_cached(): void
    {
        Http::fake(function () {
            throw new ConnectionException('Connection timed out');
        });

        $service = app(BarcodeLookupService::class);

        $this->assertNull($service->lookup('55555555'));
        $this->assertNull($service->lookup('55555555'));

        $this->assertSame(2, RateLimiter::attempts('open-food-facts:product-read-limit'));
    }
}

<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class IncomeCurrencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_foreign_currency_income_is_converted_and_original_snapshot_is_persisted(): void
    {
        Http::fake([
            'api.frankfurter.dev/v2/rate/usd/kes*' => Http::response([
                'date' => '2026-12-10', 'base' => 'USD', 'quote' => 'KES', 'rate' => 130.125,
                'providers' => [['key' => 'cbk', 'date' => '2026-12-10', 'rate' => 130.125]],
            ], 200),
        ]);
        $user = $this->makeUser();

        $this->actingAs($user)->post(route('income.store'), $this->incomePayload([
            'amount' => '10.01', 'currency' => 'USD', 'transaction_date' => '2026-12-10',
        ]))->assertRedirect();

        $income = $user->income()->firstOrFail();
        $this->assertSame('1302.55', $income->amount);
        $this->assertSame('10.01', $income->original_amount);
        $this->assertSame('USD', $income->original_currency);
        $this->assertSame('130.1250000000', $income->exchange_rate);
        $this->assertSame('1302.55', $income->converted_amount);
        $this->assertSame('2026-12-10', $income->exchange_rate_date->toDateString());
        $this->assertNotNull($income->exchange_rate_updated_at);
        $this->assertNotNull($income->exchange_rate_retrieved_at);
        $this->assertSame('KES', $income->base_currency);
        $this->assertSame('KES', $income->wallet()->firstOrFail()->currency);
    }

    public function test_duplicate_submission_returns_existing_income_without_fetching_another_rate(): void
    {
        $user = $this->makeUser();
        $token = (string) Str::uuid();
        $this->actingAs($user)->post(route('income.store'), $this->incomePayload([
            'submission_token' => $token, 'amount' => '5.00', 'currency' => 'KES',
        ]))->assertRedirect();
        Http::fake();

        $this->actingAs($user)->post(route('income.store'), $this->incomePayload([
            'submission_token' => $token, 'amount' => '5.00', 'currency' => 'USD',
        ]))->assertRedirect()->assertSessionHas('success', 'Income record was already saved.');

        Http::assertNothingSent();
        $this->assertSame(1, $user->income()->count());
        $this->assertSame('KES', $user->income()->firstOrFail()->original_currency);
    }

    public function test_stale_income_rate_requires_explicit_acceptance(): void
    {
        $date = now(config('app.timezone'))->toDateString();
        $key = hash('sha256', implode('|', ['USD', 'KES', $date]));
        Cache::put('public-fx:v2:stale:'.$key, [
            'rate' => '128.5000000000', 'updated_at' => $date,
            'retrieved_at' => '2026-12-01T00:00:00+03:00', 'source' => 'Cached test provider',
        ], now()->addDays(7));
        Http::fake([
            'api.frankfurter.dev/*' => Http::response([], 503),
            'open.er-api.com/*' => Http::response([], 503),
        ]);
        $user = $this->makeUser();
        $payload = $this->incomePayload(['amount' => '2.00', 'currency' => 'USD']);

        $this->actingAs($user)->post(route('income.store'), $payload)
            ->assertSessionHasErrors('currency')->assertSessionHas('stale_income_quote');
        $this->assertSame(0, $user->income()->count());

        $payload['accept_stale_rate'] = '1';
        $this->actingAs($user)->post(route('income.store'), $payload)->assertRedirect();
        $this->assertSame('257.00', $user->income()->firstOrFail()->amount);
    }

    public function test_foreign_currency_snapshot_cannot_be_revalued_by_editing_the_record(): void
    {
        $user = $this->makeUser();
        $income = $user->income()->create([
            'source' => 'Overseas transfer', 'amount' => '1300.00',
            'original_amount' => '10.00', 'original_currency' => 'USD',
            'exchange_rate' => '130.0000000000', 'converted_amount' => '1300.00',
            'exchange_rate_date' => '2026-12-01', 'exchange_rate_updated_at' => '2026-12-01 10:00:00',
            'exchange_rate_retrieved_at' => '2026-12-01 10:01:00', 'exchange_rate_source' => 'Historical provider',
            'base_currency' => 'KES', 'transaction_date' => '2026-12-01',
            'submission_token' => (string) Str::uuid(),
        ]);

        $this->actingAs($user)->put(route('income.update', $income), [
            'lock_version' => 0, 'source' => 'Overseas transfer', 'amount' => '1400.00',
            'transaction_date' => '2026-12-01',
        ])->assertSessionHasErrors('amount');

        $income->refresh();
        $this->assertSame('1300.00', $income->amount);
        $this->assertSame('10.00', $income->original_amount);
        $this->assertSame('130.0000000000', $income->exchange_rate);
        $this->assertSame('Historical provider', $income->exchange_rate_source);
    }

    public function test_kes_income_still_uses_one_to_one_snapshot(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user)->post(route('income.store'), $this->incomePayload(['amount' => '250.00']))
            ->assertRedirect();
        $income = $user->income()->firstOrFail();
        $this->assertSame('250.00', $income->amount);
        $this->assertSame('250.00', $income->original_amount);
        $this->assertSame('KES', $income->original_currency);
        $this->assertSame('1.0000000000', $income->exchange_rate);
        $this->assertNull($income->exchange_rate_date);
        $this->assertNull($income->exchange_rate_updated_at);
        $this->assertNull($income->exchange_rate_retrieved_at);
        $this->assertSame('Same currency', $income->exchange_rate_source);
    }

    private function incomePayload(array $overrides = []): array
    {
        return array_merge([
            'submission_token' => (string) Str::uuid(),
            'source' => 'Allowance',
            'category' => 'Other',
            'amount' => '100.00',
            'currency' => 'KES',
            'transaction_date' => now(config('app.timezone'))->toDateString(),
            'tag' => 'Test',
        ], $overrides);
    }

    private function makeUser(): User
    {
        return User::create([
            'fullname' => 'Income Currency Test User',
            'email' => 'income-currency-'.Str::uuid().'@example.test',
            'password' => 'StrongPassword123',
        ]);
    }
}

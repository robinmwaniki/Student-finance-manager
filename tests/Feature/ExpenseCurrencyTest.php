<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class ExpenseCurrencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_foreign_currency_expense_uses_frankfurter_v2_and_preserves_decimal_snapshots(): void
    {
        Http::fake([
            'api.frankfurter.dev/v2/rate/usd/kes*' => Http::response([
                'date' => '2026-11-19',
                'base' => 'USD',
                'quote' => 'KES',
                'rate' => 130,
                'providers' => [['key' => 'cbk', 'date' => '2026-11-19', 'rate' => 130]],
            ], 200),
        ]);
        $user = $this->makeUser();

        $this->actingAs($user)->post(route('expenses.store'), $this->expensePayload([
            'amount' => '10.00',
            'currency' => 'USD',
            'transaction_date' => '2026-11-19',
        ]))->assertRedirect();

        $expense = $user->expenses()->firstOrFail();
        $this->assertSame('1300.00', $expense->amount);
        $this->assertSame('10.00', $expense->original_amount);
        $this->assertSame('USD', $expense->original_currency);
        $this->assertSame('130.0000000000', $expense->exchange_rate);
        $this->assertSame('1300.00', $expense->converted_amount);
        $wallet = $expense->wallet()->firstOrFail();
        $this->assertSame('KES', $wallet->currency);
        $this->assertSame('-1300.00', $wallet->balance);
        $this->assertSame('2026-11-19', $expense->exchange_rate_date->toDateString());
        $this->assertNotNull($expense->exchange_rate_updated_at);
        $this->assertNotNull($expense->exchange_rate_retrieved_at);
        $this->assertSame('Frankfurter v2 blend · Central Bank of Kenya (CBK)', $expense->exchange_rate_source);
        $this->assertEquals(1300, $user->expenses()->sum('amount'));
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'open.er-api.com'));
    }

    public function test_foreign_currency_conversion_rounds_decimal_strings_without_float_arithmetic(): void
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
        $user = $this->makeUser();

        $this->actingAs($user)->post(route('expenses.store'), $this->expensePayload([
            'amount' => '10.01',
            'currency' => 'USD',
            'transaction_date' => '2026-12-04',
        ]))->assertRedirect();

        $expense = $user->expenses()->firstOrFail();
        $this->assertSame('1302.54', $expense->amount);
        $this->assertSame('130.1234567890', $expense->exchange_rate);
        $this->assertSame('10.01', $expense->original_amount);
    }

    public function test_converted_amount_overflow_is_rejected_without_creating_an_expense(): void
    {
        Http::fake([
            'api.frankfurter.dev/v2/rate/usd/kes*' => Http::response([
                'date' => '2026-12-04',
                'base' => 'USD',
                'quote' => 'KES',
                'rate' => 130,
                'providers' => [['key' => 'cbk', 'date' => '2026-12-04', 'rate' => 130]],
            ], 200),
        ]);
        $user = $this->makeUser();

        $this->actingAs($user)->post(route('expenses.store'), $this->expensePayload([
            'amount' => '999999999999.99',
            'currency' => 'USD',
            'transaction_date' => '2026-12-04',
        ]))->assertSessionHasErrors('amount');

        $this->assertSame(0, $user->expenses()->count());
    }

    public function test_kes_expense_defaults_to_one_to_one_and_legacy_requests_remain_supported(): void
    {
        $user = $this->makeUser();
        $payload = $this->expensePayload(['amount' => '250.00']);
        unset($payload['currency']);

        $this->actingAs($user)->post(route('expenses.store'), $payload)->assertRedirect();

        $expense = $user->expenses()->firstOrFail();
        $this->assertSame('250.00', $expense->amount);
        $this->assertSame('KES', $expense->original_currency);
        $this->assertSame('1.0000000000', $expense->exchange_rate);
        $this->assertSame('Same currency', $expense->exchange_rate_source);
    }

    public function test_stale_rate_requires_explicit_confirmation_before_expense_is_saved(): void
    {
        $transactionDate = now(config('app.timezone'))->toDateString();
        $cacheId = hash('sha256', implode('|', ['USD', 'KES', $transactionDate]));
        Cache::put('public-fx:v2:stale:'.$cacheId, [
            'rate' => '128.5000000000',
            'updated_at' => $transactionDate,
            'retrieved_at' => '2026-11-12T00:00:01+03:00',
            'source' => 'Frankfurter v2 blend · Central Bank of Kenya (CBK)',
        ], now()->addDays(7));
        Http::fake([
            'api.frankfurter.dev/*' => Http::response([], 503),
            'open.er-api.com/*' => Http::response([], 503),
        ]);
        $user = $this->makeUser();
        $payload = $this->expensePayload(['amount' => '5.00', 'currency' => 'USD']);

        $this->actingAs($user)->post(route('expenses.store'), $payload)
            ->assertSessionHasErrors('currency')
            ->assertSessionHas('stale_expense_quote');
        $this->assertSame(0, $user->expenses()->count());

        $payload['accept_stale_rate'] = '1';
        $this->actingAs($user)->post(route('expenses.store'), $payload)->assertRedirect();

        $expense = $user->expenses()->firstOrFail();
        $this->assertSame('642.50', $expense->amount);
        $this->assertSame('USD', $expense->original_currency);
    }

    public function test_provider_failure_without_cached_rate_does_not_create_foreign_currency_expense(): void
    {
        Http::fake([
            'api.frankfurter.dev/*' => Http::response([], 503),
            'open.er-api.com/*' => Http::response([], 503),
        ]);
        $user = $this->makeUser();

        $this->actingAs($user)->post(route('expenses.store'), $this->expensePayload([
            'amount' => '20.00',
            'currency' => 'EUR',
        ]))->assertSessionHasErrors('currency');

        $this->assertSame(0, $user->expenses()->count());
    }

    public function test_foreign_currency_expense_amount_is_immutable_on_edit(): void
    {
        $user = $this->makeUser();
        $expense = $user->expenses()->create([
            'category' => 'Travel',
            'amount' => '1300.00',
            'original_amount' => '10.00',
            'original_currency' => 'USD',
            'exchange_rate' => '130.0000000000',
            'converted_amount' => '1300.00',
            'exchange_rate_updated_at' => '2026-11-19 00:00:01',
            'exchange_rate_retrieved_at' => '2026-11-19 00:01:00',
            'exchange_rate_source' => 'Historical test provider',
            'transaction_date' => now()->toDateString(),
            'submission_token' => (string) Str::uuid(),
        ]);

        $this->actingAs($user)->put(route('expenses.update', $expense), [
            'lock_version' => 0,
            'category' => 'Travel',
            'amount' => '1500.00',
            'transaction_date' => now()->toDateString(),
        ])->assertSessionHasErrors('amount');

        $expense->refresh();
        $this->assertSame('1300.00', $expense->amount);
        $this->assertSame('USD', $expense->original_currency);
        $this->assertSame('10.00', $expense->original_amount);
        $this->assertSame('130.0000000000', $expense->exchange_rate);
        $this->assertSame('Historical test provider', $expense->exchange_rate_source);
    }

    public function test_expense_create_update_and_delete_reconcile_budget_threshold_notifications(): void
    {
        $user = $this->makeUser();
        $user->budgets()->create([
            'category' => 'Food',
            'amount' => '1000.00',
            'budget_month' => now(config('app.timezone'))->format('Y-m'),
            'date' => now(config('app.timezone'))->startOfMonth()->toDateString(),
            'alert_thresholds' => [50],
        ]);

        $this->actingAs($user)->post(route('expenses.store'), $this->expensePayload([
            'category' => 'Food',
            'amount' => '600.00',
        ]))->assertRedirect();
        $this->assertDatabaseCount('user_notifications', 1);

        $expense = $user->expenses()->firstOrFail();
        $this->actingAs($user)->put(route('expenses.update', $expense), [
            'lock_version' => 0,
            'category' => 'Food',
            'amount' => '400.00',
            'transaction_date' => now(config('app.timezone'))->toDateString(),
        ])->assertRedirect();
        $this->assertDatabaseCount('user_notifications', 0);

        $this->actingAs($user)->put(route('expenses.update', $expense), [
            'lock_version' => 1,
            'category' => 'Food',
            'amount' => '600.00',
            'transaction_date' => now(config('app.timezone'))->toDateString(),
        ])->assertRedirect();
        $this->assertDatabaseCount('user_notifications', 1);

        $this->actingAs($user)->delete(route('expenses.destroy', $expense), ['lock_version' => 2])->assertRedirect();
        $this->assertDatabaseCount('user_notifications', 0);
    }

    private function expensePayload(array $overrides = []): array
    {
        return array_merge([
            'submission_token' => (string) Str::uuid(),
            'category' => 'Travel',
            'amount' => '100.00',
            'currency' => 'KES',
            'transaction_date' => now(config('app.timezone'))->toDateString(),
            'tag' => 'Test',
        ], $overrides);
    }

    private function makeUser(): User
    {
        return User::create([
            'fullname' => 'Currency Test User',
            'email' => 'currency-'.Str::uuid().'@example.test',
            'password' => 'StrongPassword123',
        ]);
    }
}

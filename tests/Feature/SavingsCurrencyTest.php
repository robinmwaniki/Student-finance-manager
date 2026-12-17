<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class SavingsCurrencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_foreign_currency_contribution_is_converted_to_kes_and_snapshotted_without_wallet_debit(): void
    {
        Http::fake([
            'api.frankfurter.dev/v2/rate/usd/kes*' => Http::response([
                'date' => '2026-12-10',
                'base' => 'USD',
                'quote' => 'KES',
                'rate' => 130.125,
                'providers' => [['key' => 'cbk', 'date' => '2026-12-10', 'rate' => 130.125]],
            ], 200),
        ]);
        $user = $this->makeUser();
        $goal = $user->savingsGoals()->create(['title' => 'Laptop', 'target_amount' => '5000.00']);
        $wallet = $user->wallets()->firstOrCreate(
            ['name' => 'Main wallet'],
            ['type' => 'cash', 'currency' => 'KES', 'opening_balance' => 0, 'is_default' => true],
        );

        $this->actingAs($user)->post(route('savings.store'), $this->payload([
            'goal_id' => $goal->id,
            'amount' => '10.01',
            'currency' => 'USD',
            'transaction_date' => '2026-12-10',
        ]))->assertRedirect();

        $saving = $user->savings()->firstOrFail();
        $this->assertSame('1302.55', $saving->amount);
        $this->assertSame('10.01', $saving->original_amount);
        $this->assertSame('USD', $saving->original_currency);
        $this->assertSame('130.1250000000', $saving->exchange_rate);
        $this->assertSame('1302.55', $saving->converted_amount);
        $this->assertSame('2026-12-10', $saving->exchange_rate_date->toDateString());
        $this->assertNotNull($saving->exchange_rate_updated_at);
        $this->assertNotNull($saving->exchange_rate_retrieved_at);
        $this->assertSame('KES', $saving->base_currency);
        $this->assertSame('1302.55', $goal->fresh()->current_amount);
        $this->assertSame('0.00', $wallet->fresh()->balance);
        $this->assertSame(1, $user->savings()->count());
    }

    public function test_kes_contribution_keeps_one_to_one_snapshot_without_synthetic_fx_timestamps(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->post(route('savings.store'), $this->payload([
            'amount' => '250.00',
        ]))->assertRedirect();

        $saving = $user->savings()->firstOrFail();
        $this->assertSame('250.00', $saving->amount);
        $this->assertSame('250.00', $saving->original_amount);
        $this->assertSame('KES', $saving->original_currency);
        $this->assertSame('1.0000000000', $saving->exchange_rate);
        $this->assertSame('250.00', $saving->converted_amount);
        $this->assertNull($saving->exchange_rate_date);
        $this->assertNull($saving->exchange_rate_updated_at);
        $this->assertNull($saving->exchange_rate_retrieved_at);
        $this->assertSame('Same currency', $saving->exchange_rate_source);
    }

    public function test_stale_rate_requires_explicit_acceptance_before_contribution_is_saved(): void
    {
        $date = now(config('app.timezone'))->toDateString();
        $key = hash('sha256', implode('|', ['USD', 'KES', $date]));
        Cache::put('public-fx:v2:stale:'.$key, [
            'rate' => '128.5000000000',
            'updated_at' => $date,
            'retrieved_at' => '2026-12-01T00:00:00+03:00',
            'source' => 'Cached savings test provider',
        ], now()->addDays(7));
        Http::fake([
            'api.frankfurter.dev/*' => Http::response([], 503),
            'open.er-api.com/*' => Http::response([], 503),
        ]);
        $user = $this->makeUser();
        $payload = $this->payload(['amount' => '2.00', 'currency' => 'USD']);

        $this->actingAs($user)->post(route('savings.store'), $payload)
            ->assertSessionHasErrors('currency')
            ->assertSessionHas('stale_savings_quote');
        $this->assertSame(0, $user->savings()->count());

        $payload['accept_stale_rate'] = '1';
        $this->actingAs($user)->post(route('savings.store'), $payload)->assertRedirect();
        $this->assertSame('257.00', $user->savings()->firstOrFail()->amount);
    }

    public function test_duplicate_submission_returns_before_another_fx_lookup(): void
    {
        Http::fake([
            'api.frankfurter.dev/v2/rate/usd/kes*' => Http::response([
                'date' => '2026-12-10', 'base' => 'USD', 'quote' => 'KES', 'rate' => 130,
                'providers' => [['key' => 'cbk', 'date' => '2026-12-10', 'rate' => 130]],
            ], 200),
        ]);
        $user = $this->makeUser();
        $payload = $this->payload(['amount' => '5.00', 'currency' => 'USD', 'transaction_date' => '2026-12-10']);

        $this->actingAs($user)->post(route('savings.store'), $payload)->assertRedirect();
        Http::fake();

        $this->actingAs($user)->post(route('savings.store'), $payload)
            ->assertRedirect()->assertSessionHas('success', 'Savings contribution was already saved.');

        Http::assertNothingSent();
        $this->assertSame(1, $user->savings()->count());
        $this->assertSame('650.00', $user->savings()->firstOrFail()->amount);
    }

    public function test_foreign_currency_snapshot_cannot_be_revalued_during_edit(): void
    {
        Http::fake([
            'api.frankfurter.dev/v2/rate/usd/kes*' => Http::response([
                'date' => '2026-12-10', 'base' => 'USD', 'quote' => 'KES', 'rate' => 130,
                'providers' => [['key' => 'cbk', 'date' => '2026-12-10', 'rate' => 130]],
            ], 200),
        ]);
        $user = $this->makeUser();
        $payload = $this->payload(['amount' => '10.00', 'currency' => 'USD', 'transaction_date' => '2026-12-10']);
        $this->actingAs($user)->post(route('savings.store'), $payload)->assertRedirect();
        $saving = $user->savings()->firstOrFail();

        $this->actingAs($user)->put(route('savings.update', $saving), [
            'lock_version' => 0,
            'goal' => 'General savings',
            'amount' => '1400.00',
            'transaction_date' => '2026-12-11',
        ])->assertSessionHasErrors('amount');

        $saving->refresh();
        $this->assertSame('1300.00', $saving->amount);
        $this->assertSame('10.00', $saving->original_amount);
        $this->assertSame('130.0000000000', $saving->exchange_rate);

        $this->actingAs($user)->put(route('savings.update', $saving), [
            'lock_version' => 0,
            'goal' => 'Updated description',
            'amount' => '1300.00',
            'transaction_date' => '2026-12-11',
        ])->assertRedirect();

        $saving->refresh();
        $this->assertSame('1300.00', $saving->amount);
        $this->assertSame('10.00', $saving->original_amount);
        $this->assertSame('130.0000000000', $saving->exchange_rate);
        $this->assertSame('Updated description', $saving->goal);
    }

    public function test_provider_failure_does_not_create_foreign_currency_contribution(): void
    {
        Http::fake([
            'api.frankfurter.dev/*' => Http::response([], 503),
            'open.er-api.com/*' => Http::response([], 503),
        ]);
        $user = $this->makeUser();

        $this->actingAs($user)->post(route('savings.store'), $this->payload([
            'amount' => '20.00',
            'currency' => 'EUR',
        ]))->assertSessionHasErrors('currency');

        $this->assertSame(0, $user->savings()->count());
    }

    public function test_monthly_summary_groups_reporting_amounts_by_currency_instead_of_mixing_them(): void
    {
        $user = $this->makeUser();
        $date = now(config('app.timezone'))->toDateString();

        $user->savings()->create([
            'goal' => 'KES contribution',
            'amount' => '100.00',
            'transaction_date' => $date,
            'savings_month' => substr($date, 0, 7),
        ]);
        $user->savings()->create([
            'goal' => 'USD reporting contribution',
            'amount' => '130.00',
            'transaction_date' => $date,
            'savings_month' => substr($date, 0, 7),
            'original_amount' => '1.00',
            'original_currency' => 'USD',
            'exchange_rate' => '130.0000000000',
            'converted_amount' => '130.00',
            'exchange_rate_date' => $date,
            'exchange_rate_updated_at' => now(),
            'exchange_rate_retrieved_at' => now(),
            'exchange_rate_source' => 'Savings currency test',
            'base_currency' => 'USD',
            'reporting_amount' => '0.75',
            'reporting_exchange_rate' => '0.0075000000',
            'reporting_exchange_rate_date' => $date,
            'reporting_exchange_rate_updated_at' => now(),
            'reporting_exchange_rate_retrieved_at' => now(),
            'reporting_exchange_rate_source' => 'Savings reporting test',
        ]);

        $this->actingAs($user)->get(route('savings.index'))
            ->assertOk()
            ->assertSee('KES 100.00')
            ->assertSee('USD 0.75')
            ->assertDontSee('KES 230.00');
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'submission_token' => (string) Str::uuid(),
            'goal' => 'General savings',
            'amount' => '100.00',
            'currency' => 'KES',
            'transaction_date' => now(config('app.timezone'))->toDateString(),
        ], $overrides);
    }

    private function makeUser(): User
    {
        return User::create([
            'fullname' => 'Savings Currency Test User',
            'email' => 'savings-currency-'.Str::uuid().'@example.test',
            'password' => 'StrongPassword123',
        ]);
    }
}

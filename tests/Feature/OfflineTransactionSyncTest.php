<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CurrencyRateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class OfflineTransactionSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_income_sync_is_idempotent_when_the_same_offline_item_is_delivered_twice(): void
    {
        $user = $this->makeUser();
        $token = (string) Str::uuid();
        $payload = [
            'submission_token' => $token,
            'source' => 'Allowance',
            'amount' => '1250.00',
            'transaction_date' => now(config('app.timezone'))->toDateString(),
            'tag' => 'Offline',
        ];

        $first = $this->actingAs($user)->withSession(['password_hash_web' => $user->getAuthPassword()])->postJson(route('income.store'), $payload)->assertCreated();
        $second = $this->actingAs($user)->postJson(route('income.store'), $payload)->assertCreated();

        $this->assertSame($first->json('record_id'), $second->json('record_id'));
        $this->assertSame(1, $user->income()->count());
    }

    public function test_expense_sync_is_idempotent_and_returns_json_for_offline_delivery(): void
    {
        $user = $this->makeUser();
        $payload = [
            'submission_token' => (string) Str::uuid(),
            'category' => 'Transport',
            'amount' => '180.00',
            'currency' => 'KES',
            'transaction_date' => now(config('app.timezone'))->toDateString(),
            'tag' => 'Offline',
        ];

        $first = $this->actingAs($user)->postJson(route('expenses.store'), $payload)->assertCreated();
        $second = $this->actingAs($user)->postJson(route('expenses.store'), $payload)->assertOk();

        $this->assertSame($first->json('record_id'), $second->json('record_id'));
        $this->assertSame(1, $user->expenses()->count());
        $this->assertSame('180.00', $user->expenses()->firstOrFail()->amount);
        $wallet = $user->wallets()->where('is_default', true)->firstOrFail();
        $this->assertSame('KES', $wallet->currency);
        $this->assertSame('-180.00', $wallet->fresh()->balance);
    }

    public function test_duplicate_expense_retry_succeeds_even_if_the_exchange_rate_provider_is_unavailable(): void
    {
        $user = $this->makeUser();
        $payload = [
            'submission_token' => (string) Str::uuid(),
            'category' => 'Transport',
            'amount' => '180.00',
            'currency' => 'KES',
            'transaction_date' => now(config('app.timezone'))->toDateString(),
            'tag' => 'Offline',
        ];

        $first = $this->actingAs($user)->postJson(route('expenses.store'), $payload)->assertCreated();

        $unavailableRates = new class extends CurrencyRateService
        {
            public function quote(string $from, string $to, ?string $date = null): ?array
            {
                return null;
            }
        };
        $this->app->instance(CurrencyRateService::class, $unavailableRates);

        $retry = $this->actingAs($user)->postJson(route('expenses.store'), $payload)->assertOk();

        $this->assertSame($first->json('record_id'), $retry->json('record_id'));
        $this->assertSame(1, $user->expenses()->count());
    }

    public function test_invalid_offline_expense_is_rejected_as_json_and_is_not_persisted(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->postJson(route('expenses.store'), [
            'submission_token' => (string) Str::uuid(),
            'category' => 'Transport',
            'amount' => '-1.00',
            'currency' => 'KES',
            'transaction_date' => now(config('app.timezone'))->toDateString(),
        ])->assertUnprocessable();

        $this->assertSame(0, $user->expenses()->count());
    }

    public function test_offline_income_sync_rejects_a_different_signed_in_account(): void
    {
        $originalOwner = $this->makeUser();
        $currentOwner = $this->makeUser();
        $token = (string) Str::uuid();

        $this->actingAs($currentOwner)
            ->postJson(route('income.store'), [
                'submission_token' => $token,
                'offline_owner_id' => $originalOwner->getKey(),
                'source' => 'Allowance',
                'amount' => '1250.00',
                'transaction_date' => now(config('app.timezone'))->toDateString(),
            ])
            ->assertConflict()
            ->assertJsonPath('message', 'The signed-in account changed. Sign in to the original account before syncing this pending transaction.');

        $this->assertSame(0, $currentOwner->income()->count());
        $this->assertSame(0, $originalOwner->income()->count());
    }

    public function test_offline_expense_sync_rejects_a_different_signed_in_account(): void
    {
        $originalOwner = $this->makeUser();
        $currentOwner = $this->makeUser();

        $this->actingAs($currentOwner)
            ->postJson(route('expenses.store'), [
                'submission_token' => (string) Str::uuid(),
                'offline_owner_id' => $originalOwner->getKey(),
                'category' => 'Transport',
                'amount' => '180.00',
                'currency' => 'KES',
                'transaction_date' => now(config('app.timezone'))->toDateString(),
            ])
            ->assertConflict();

        $this->assertSame(0, $currentOwner->expenses()->count());
        $this->assertSame(0, $originalOwner->expenses()->count());
    }

    public function test_offline_session_identity_endpoint_is_private_and_not_cacheable(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)
            ->withSession(['password_hash_web' => $user->getAuthPassword()])
            ->getJson(route('offline.session'))
            ->assertOk()
            ->assertJson(['user_id' => (string) $user->getKey()])
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Pragma', 'no-cache');
    }

    public function test_offline_outbox_amount_editor_accepts_plain_decimal_values(): void
    {
        $script = file_get_contents(public_path('offline-transactions.js'));

        $this->assertIsString($script);
        $this->assertStringContainsString('/^\\d+(?:\\.\\d{1,2})?$/', $script);
    }

    private function makeUser(): User
    {
        return User::create([
            'fullname' => 'Offline Sync User',
            'email' => 'offline-'.Str::uuid().'@example.test',
            'password' => 'StrongPassword123',
        ]);
    }
}

<?php

namespace Tests\Feature;

use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class WalletManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_user_receives_a_default_kes_wallet(): void
    {
        $user = $this->makeUser();

        $this->assertDatabaseHas('wallets', [
            'user_id' => $user->id,
            'name' => 'Main wallet',
            'type' => 'cash',
            'currency' => 'KES',
            'is_default' => true,
        ]);
    }

    public function test_income_and_expense_are_assigned_to_the_selected_wallet(): void
    {
        $user = $this->makeUser();
        $wallet = $user->wallets()->create([
            'name' => 'M-Pesa',
            'type' => 'mpesa',
            'currency' => 'KES',
            'opening_balance' => 0,
            'is_default' => false,
        ]);

        $this->actingAs($user)->post(route('income.store'), [
            'submission_token' => (string) Str::uuid(),
            'wallet_id' => $wallet->id,
            'source' => 'Allowance',
            'amount' => '500.00',
            'transaction_date' => now()->toDateString(),
        ])->assertRedirect();

        $this->actingAs($user)->post(route('expenses.store'), [
            'submission_token' => (string) Str::uuid(),
            'wallet_id' => $wallet->id,
            'category' => 'Transport',
            'amount' => '120.00',
            'currency' => 'KES',
            'transaction_date' => now()->toDateString(),
        ])->assertRedirect();

        $this->assertDatabaseHas('income', ['user_id' => $user->id, 'wallet_id' => $wallet->id, 'amount' => '500.00']);
        $this->assertDatabaseHas('expenses', ['user_id' => $user->id, 'wallet_id' => $wallet->id, 'amount' => '120.00']);
        $this->assertSame('380.00', $wallet->fresh()->balance);
    }

    public function test_transfer_moves_money_without_creating_income_or_expense(): void
    {
        $user = $this->makeUser();
        $from = $user->wallets()->where('is_default', true)->firstOrFail();
        $from->update(['opening_balance' => '1000.00']);
        $to = $user->wallets()->create([
            'name' => 'M-Pesa',
            'type' => 'mpesa',
            'currency' => 'KES',
            'opening_balance' => '100.00',
            'is_default' => false,
        ]);

        $this->actingAs($user)->post(route('wallets.transfers.store'), [
            'submission_token' => (string) Str::uuid(),
            'from_wallet_id' => $from->id,
            'to_wallet_id' => $to->id,
            'amount' => '300.00',
            'transfer_date' => now()->toDateString(),
            'note' => 'Move spending money',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('700.00', $from->fresh()->balance);
        $this->assertSame('400.00', $to->fresh()->balance);
        $this->assertDatabaseCount('wallet_transfers', 1);
        $this->assertDatabaseCount('income', 0);
        $this->assertDatabaseCount('expenses', 0);
    }

    public function test_replaying_the_same_transfer_submission_token_does_not_duplicate_the_transfer(): void
    {
        $user = $this->makeUser();
        $from = $user->wallets()->where('is_default', true)->firstOrFail();
        $from->update(['opening_balance' => '1000.00']);
        $to = $user->wallets()->create([
            'name' => 'M-Pesa',
            'type' => 'mpesa',
            'currency' => 'KES',
            'opening_balance' => '0.00',
            'is_default' => false,
        ]);
        $payload = [
            'submission_token' => (string) Str::uuid(),
            'from_wallet_id' => $from->id,
            'to_wallet_id' => $to->id,
            'amount' => '250.00',
            'transfer_date' => now()->toDateString(),
            'note' => 'Retry-safe transfer',
        ];

        $this->actingAs($user)->post(route('wallets.transfers.store'), $payload)
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('wallets.transfers.store'), $payload)
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseCount('wallet_transfers', 1);
        $this->assertSame('750.00', $from->fresh()->balance);
        $this->assertSame('250.00', $to->fresh()->balance);
    }

    public function test_transfer_is_rejected_when_source_wallet_has_insufficient_funds(): void
    {
        $user = $this->makeUser();
        $from = $user->wallets()->where('is_default', true)->firstOrFail();
        $to = $user->wallets()->create([
            'name' => 'Bank',
            'type' => 'bank',
            'currency' => 'KES',
            'opening_balance' => 0,
            'is_default' => false,
        ]);

        $this->actingAs($user)->post(route('wallets.transfers.store'), [
            'submission_token' => (string) Str::uuid(),
            'from_wallet_id' => $from->id,
            'to_wallet_id' => $to->id,
            'amount' => '1.00',
            'transfer_date' => now()->toDateString(),
        ])->assertRedirect()->assertSessionHasErrors('amount');

        $this->assertDatabaseCount('wallet_transfers', 0);
        $this->assertSame('0.00', $from->fresh()->balance);
    }

    public function test_user_cannot_transfer_to_another_users_wallet(): void
    {
        $owner = $this->makeUser('owner@example.test');
        $other = $this->makeUser('other@example.test');
        $from = $owner->wallets()->where('is_default', true)->firstOrFail();
        $foreignWallet = $other->wallets()->where('is_default', true)->firstOrFail();

        $this->actingAs($owner)->post(route('wallets.transfers.store'), [
            'submission_token' => (string) Str::uuid(),
            'from_wallet_id' => $from->id,
            'to_wallet_id' => $foreignWallet->id,
            'amount' => '1.00',
            'transfer_date' => now()->toDateString(),
        ])->assertRedirect()->assertSessionHasErrors('from_wallet_id');

        $this->assertDatabaseCount('wallet_transfers', 0);
    }

    public function test_wallet_index_aggregates_balances_in_the_wallet_query_instead_of_per_wallet_queries(): void
    {
        $user = $this->makeUser();
        $main = $user->wallets()->where('is_default', true)->firstOrFail();
        $main->update(['opening_balance' => '100.00']);
        $second = $user->wallets()->create([
            'name' => 'M-Pesa',
            'type' => 'mpesa',
            'currency' => 'KES',
            'opening_balance' => '50.00',
            'is_default' => false,
        ]);
        $main->income()->create(['user_id' => $user->id, 'source' => 'Salary', 'amount' => '25.50', 'transaction_date' => now()->toDateString()]);
        $main->expenses()->create(['user_id' => $user->id, 'category' => 'Food', 'amount' => '10.25', 'transaction_date' => now()->toDateString()]);
        $main->outgoingTransfers()->create([
            'user_id' => $user->id,
            'to_wallet_id' => $second->id,
            'amount' => '5.00',
            'transfer_date' => now()->toDateString(),
            'submission_token' => (string) Str::uuid(),
        ]);

        $aggregateQueries = [];
        DB::listen(function ($query) use (&$aggregateQueries): void {
            if (str_contains(strtolower($query->sql), 'sum(')) {
                $aggregateQueries[] = $query->sql;
            }
        });

        $this->actingAs($user)->get(route('wallets.index'))
            ->assertOk()
            ->assertSee('KES 110.25')
            ->assertSee('KES 55.00');

        $this->assertCount(1, $aggregateQueries, 'Wallet balances should be calculated by one aggregate query, not four queries per wallet.');
    }

    public function test_wallet_model_rejects_non_kes_currency_on_creation(): void
    {
        $user = $this->makeUser();

        $this->expectException(DomainException::class);
        $user->wallets()->create([
            'name' => 'Foreign wallet',
            'type' => 'bank',
            'currency' => 'USD',
            'opening_balance' => '100.00',
            'is_default' => false,
        ]);
    }

    public function test_wallet_model_rejects_changing_an_existing_wallet_currency(): void
    {
        $user = $this->makeUser();
        $wallet = $user->wallets()->where('is_default', true)->firstOrFail();

        try {
            $wallet->currency = 'USD';
            $wallet->save();
            $this->fail('A wallet currency change must be rejected.');
        } catch (DomainException $exception) {
            $this->assertSame(
                'Wallets must remain KES-denominated until multi-currency wallet accounting is enabled.',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'currency' => 'KES',
        ]);
    }

    public function test_wallet_creation_ignores_a_client_supplied_currency(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->post(route('wallets.store'), [
            'name' => 'Client currency attempt',
            'type' => 'bank',
            'currency' => 'USD',
            'opening_balance' => '25.00',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('wallets', [
            'user_id' => $user->id,
            'name' => 'Client currency attempt',
            'currency' => 'KES',
        ]);
    }

    public function test_wallet_transfer_model_rejects_a_wallet_owned_by_another_user(): void
    {
        $owner = $this->makeUser('transfer-owner@example.test');
        $other = $this->makeUser('transfer-other@example.test');
        $from = $owner->wallets()->where('is_default', true)->firstOrFail();
        $foreign = $other->wallets()->where('is_default', true)->firstOrFail();

        $this->expectException(DomainException::class);
        $owner->walletTransfers()->create([
            'from_wallet_id' => $from->id,
            'to_wallet_id' => $foreign->id,
            'amount' => '10.00',
            'transfer_date' => now()->toDateString(),
            'submission_token' => (string) Str::uuid(),
        ]);
    }

    public function test_wallet_transfer_model_rejects_different_wallet_currencies(): void
    {
        $user = $this->makeUser('currency-owner@example.test');
        $from = $user->wallets()->where('is_default', true)->firstOrFail();
        $to = $user->wallets()->create([
            'name' => 'Second wallet',
            'type' => 'bank',
            'currency' => 'KES',
            'opening_balance' => '0.00',
            'is_default' => false,
        ]);

        // Simulate inconsistent legacy/imported data without bypassing the model
        // in production code; normal wallet writes are KES-only.
        DB::table('wallets')->where('id', $to->id)->update(['currency' => 'USD']);

        $this->expectException(DomainException::class);
        $user->walletTransfers()->create([
            'from_wallet_id' => $from->id,
            'to_wallet_id' => $to->id,
            'amount' => '10.00',
            'transfer_date' => now()->toDateString(),
            'submission_token' => (string) Str::uuid(),
        ]);
    }

    public function test_wallet_transfer_model_accepts_two_distinct_wallets_owned_by_the_same_user(): void
    {
        $user = $this->makeUser('valid-transfer-owner@example.test');
        $from = $user->wallets()->where('is_default', true)->firstOrFail();
        $to = $user->wallets()->create([
            'name' => 'Savings wallet',
            'type' => 'bank',
            'currency' => 'KES',
            'opening_balance' => '0.00',
            'is_default' => false,
        ]);

        $transfer = $user->walletTransfers()->create([
            'from_wallet_id' => $from->id,
            'to_wallet_id' => $to->id,
            'amount' => '10.00',
            'transfer_date' => now()->toDateString(),
            'submission_token' => (string) Str::uuid(),
        ]);

        $this->assertDatabaseHas('wallet_transfers', [
            'id' => $transfer->id,
            'user_id' => $user->id,
            'from_wallet_id' => $from->id,
            'to_wallet_id' => $to->id,
        ]);
    }

    private function makeUser(string $email = 'wallet-owner@example.test'): User
    {
        static $counter = 0;
        $counter++;

        return User::create([
            'fullname' => 'Wallet Owner',
            'email' => $counter === 1 ? $email : str_replace('@', $counter.'@', $email),
            'password' => 'StrongPassword123',
        ]);
    }
}

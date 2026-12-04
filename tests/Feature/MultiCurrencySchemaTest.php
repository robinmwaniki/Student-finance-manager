<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class MultiCurrencySchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_users_default_to_kes_reporting_currency(): void
    {
        $user = $this->makeUser();

        $this->assertSame('KES', $user->fresh()->base_currency);
    }

    public function test_user_mass_assignment_cannot_change_reporting_currency(): void
    {
        $user = $this->makeUser();

        $user->fill(['base_currency' => 'USD', 'fullname' => 'Updated Profile']);
        $user->save();

        $this->assertSame('KES', $user->fresh()->base_currency);
        $this->assertSame('Updated Profile', $user->fresh()->fullname);
    }

    public function test_new_income_records_receive_a_legacy_compatible_kes_snapshot(): void
    {
        $user = $this->makeUser();

        $income = $user->income()->create([
            'source' => 'Salary',
            'amount' => '1234.56',
            'transaction_date' => now()->toDateString(),
            'submission_token' => (string) Str::uuid(),
        ]);

        $this->assertSame('1234.56', $income->amount);
        $this->assertSame('1234.56', $income->original_amount);
        $this->assertSame('KES', $income->original_currency);
        $this->assertSame('1.0000000000', $income->exchange_rate);
        $this->assertSame('1234.56', $income->converted_amount);
        $this->assertNull($income->exchange_rate_updated_at);
        $this->assertSame('Same currency', $income->exchange_rate_source);
        $this->assertSame('KES', $income->base_currency);
    }

    public function test_existing_foreign_currency_expense_snapshot_values_are_not_rewritten(): void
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
            'exchange_rate_source' => 'Historical test provider',
            'base_currency' => 'KES',
            'transaction_date' => now()->toDateString(),
            'submission_token' => (string) Str::uuid(),
        ]);

        $expense->refresh();

        $this->assertSame('1300.00', $expense->amount);
        $this->assertSame('10.00', $expense->original_amount);
        $this->assertSame('USD', $expense->original_currency);
        $this->assertSame('130.0000000000', $expense->exchange_rate);
        $this->assertSame('1300.00', $expense->converted_amount);
        $this->assertSame('Historical test provider', $expense->exchange_rate_source);
        $this->assertSame('KES', $expense->base_currency);
    }

    public function test_income_edits_keep_the_kes_snapshot_consistent_with_the_edited_amount(): void
    {
        $user = $this->makeUser();
        $income = $user->income()->create([
            'source' => 'Salary',
            'amount' => '1000.00',
            'transaction_date' => now()->toDateString(),
            'submission_token' => (string) Str::uuid(),
        ]);

        $this->actingAs($user)->put(route('income.update', $income), [
            'lock_version' => 0,
            'source' => 'Salary',
            'amount' => '1250.75',
            'transaction_date' => now()->toDateString(),
        ])->assertRedirect();

        $income->refresh();
        $this->assertSame('1250.75', $income->amount);
        $this->assertSame('1250.75', $income->original_amount);
        $this->assertSame('1250.75', $income->converted_amount);
        $this->assertSame('KES', $income->original_currency);
        $this->assertSame('1.0000000000', $income->exchange_rate);
        $this->assertSame('KES', $income->base_currency);
    }

    public function test_migration_backfills_legacy_income_without_touching_existing_expense_fx_metadata(): void
    {
        $user = $this->makeUser();
        $migration = require database_path('migrations/2026_12_04_000001_add_base_currency_and_income_fx_snapshots.php');

        // Recreate the pre-migration schema state within this isolated test transaction.
        $migration->down();

        $incomeId = DB::table('income')->insertGetId([
            'user_id' => $user->id,
            'amount' => '9876.54',
            'source' => 'Legacy salary',
            'transaction_date' => '2026-11-20',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $expenseId = DB::table('expenses')->insertGetId([
            'user_id' => $user->id,
            'category' => 'Travel',
            'amount' => '1300.00',
            'original_amount' => '10.00',
            'original_currency' => 'USD',
            'exchange_rate' => '130.0000000000',
            'converted_amount' => '1300.00',
            'exchange_rate_updated_at' => '2026-11-19 00:00:01',
            'exchange_rate_source' => 'Historical provider',
            'transaction_date' => '2026-11-20',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $migration->up();

        $legacyIncome = DB::table('income')->where('id', $incomeId)->first();
        $legacyExpense = DB::table('expenses')->where('id', $expenseId)->first();
        $legacyUser = DB::table('users')->where('id', $user->id)->first();

        $this->assertSame('9876.54', $legacyIncome->amount);
        $this->assertSame('9876.54', $legacyIncome->original_amount);
        $this->assertSame('KES', $legacyIncome->original_currency);
        $this->assertSame('1.0000000000', $legacyIncome->exchange_rate);
        $this->assertSame('9876.54', $legacyIncome->converted_amount);
        $this->assertSame('Legacy KES snapshot', $legacyIncome->exchange_rate_source);
        $this->assertNull($legacyIncome->exchange_rate_updated_at);
        $this->assertSame('KES', $legacyIncome->base_currency);

        $this->assertSame('1300.00', $legacyExpense->amount);
        $this->assertSame('10.00', $legacyExpense->original_amount);
        $this->assertSame('USD', $legacyExpense->original_currency);
        $this->assertSame('130.0000000000', $legacyExpense->exchange_rate);
        $this->assertSame('1300.00', $legacyExpense->converted_amount);
        $this->assertSame('Historical provider', $legacyExpense->exchange_rate_source);
        $this->assertSame('KES', $legacyExpense->base_currency);
        $this->assertSame('KES', $legacyUser->base_currency);
    }

    private function makeUser(): User
    {
        return User::create([
            'fullname' => 'Multi Currency Test User',
            'email' => 'multi-currency-'.Str::uuid().'@example.test',
            'password' => 'StrongPassword123',
        ]);
    }
}

<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReportingCurrencyPostingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_new_income_uses_the_users_reporting_currency_without_changing_the_kes_wallet_amount(): void
    {
        $this->fakeKesUsdRate();
        $user = $this->makeUser('USD');

        $this->actingAs($user)->post(route('income.store'), [
            'submission_token' => (string) Str::uuid(),
            'source' => 'Allowance',
            'category' => 'Other',
            'amount' => '100.00',
            'currency' => 'KES',
            'transaction_date' => now(config('app.timezone'))->toDateString(),
        ])->assertRedirect();

        $income = $user->income()->firstOrFail();
        $this->assertSame('100.00', $income->amount);
        $this->assertSame('USD', $income->base_currency);
        $this->assertSame('0.75', $income->reporting_amount);
        $this->assertSame('0.0075000000', $income->reporting_exchange_rate);
        $this->assertNotNull($income->reporting_exchange_rate_retrieved_at);
        $this->assertSame('KES', $income->wallet()->firstOrFail()->currency);
    }

    public function test_new_expense_uses_the_users_reporting_currency_without_changing_the_kes_wallet_amount(): void
    {
        $this->fakeKesUsdRate();
        $user = $this->makeUser('USD');

        $this->actingAs($user)->post(route('expenses.store'), [
            'submission_token' => (string) Str::uuid(),
            'category' => 'Food',
            'description' => 'Lunch',
            'amount' => '100.00',
            'currency' => 'KES',
            'transaction_date' => now(config('app.timezone'))->toDateString(),
        ])->assertRedirect();

        $expense = $user->expenses()->firstOrFail();
        $this->assertSame('100.00', $expense->amount);
        $this->assertSame('USD', $expense->base_currency);
        $this->assertSame('0.75', $expense->reporting_amount);
        $this->assertSame('0.0075000000', $expense->reporting_exchange_rate);
        $this->assertNotNull($expense->reporting_exchange_rate_retrieved_at);
        $this->assertSame('KES', $expense->wallet()->firstOrFail()->currency);
    }

    public function test_new_savings_contribution_uses_the_users_reporting_currency_without_changing_goal_accounting(): void
    {
        $this->fakeKesUsdRate();
        $user = $this->makeUser('USD');

        $this->actingAs($user)->post(route('savings.store'), [
            'submission_token' => (string) Str::uuid(),
            'goal' => 'Emergency fund',
            'amount' => '100.00',
            'currency' => 'KES',
            'transaction_date' => now(config('app.timezone'))->toDateString(),
        ])->assertRedirect();

        $saving = $user->savings()->firstOrFail();
        $this->assertSame('100.00', $saving->amount);
        $this->assertSame('USD', $saving->base_currency);
        $this->assertSame('0.75', $saving->reporting_amount);
        $this->assertSame('0.0075000000', $saving->reporting_exchange_rate);
        $this->assertNotNull($saving->reporting_exchange_rate_retrieved_at);
    }

    public function test_stale_reporting_rate_requires_acceptance_before_any_transaction_is_saved(): void
    {
        $user = $this->makeUser('USD');
        $date = now(config('app.timezone'))->toDateString();
        $key = hash('sha256', implode('|', ['KES', 'USD', $date]));
        Cache::put('public-fx:v2:stale:'.$key, [
            'rate' => '0.0075000000',
            'updated_at' => $date,
            'retrieved_at' => '2026-12-01T00:00:00+03:00',
            'source' => 'Cached reporting test provider',
        ], now()->addDays(7));
        Http::fake([
            'api.frankfurter.dev/*' => Http::response([], 503),
            'open.er-api.com/*' => Http::response([], 503),
        ]);

        $this->actingAs($user)->post(route('income.store'), [
            'submission_token' => (string) Str::uuid(),
            'source' => 'Allowance',
            'amount' => '100.00',
            'currency' => 'KES',
            'transaction_date' => $date,
        ])->assertSessionHasErrors('currency');

        $this->assertSame(0, $user->income()->count());
    }

    private function fakeKesUsdRate(): void
    {
        Http::fake([
            'api.frankfurter.dev/v2/rate/kes/usd*' => Http::response(
                '{"date":"'.now(config('app.timezone'))->toDateString().'","base":"KES","quote":"USD","rate":0.0075,"providers":[]}',
                200,
            ),
        ]);
    }

    private function makeUser(string $currency): User
    {
        $user = User::create([
            'fullname' => 'Reporting Currency Owner',
            'email' => 'reporting-currency-'.Str::uuid().'@example.test',
            'password' => 'StrongPassword123',
        ]);
        DB::table('users')->where('id', $user->id)->update(['base_currency' => $currency]);

        return $user->refresh();
    }
}

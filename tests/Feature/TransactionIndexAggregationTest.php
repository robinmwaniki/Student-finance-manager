<?php

namespace Tests\\Feature;

use App\\Models\\User;
use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Illuminate\\Support\\Facades\\DB;
use Tests\\TestCase;

class TransactionIndexAggregationTest extends TestCase
{
    use RefreshDatabase;

    public function test_expense_index_combines_monthly_total_and_pagination_count(): void
    {
        $user = $this->makeUser();
        foreach (range(1, 18) as $day) {
            $user->expenses()->create([
                'category' => 'Food',
                'amount' => '10.25',
                'transaction_date' => sprintf('2026-11-%02d', $day),
            ]);
        }

        $aggregateQueries = [];
        DB::listen(function ($query) use (&$aggregateQueries): void {
            $sql = strtoupper($query->sql);

            if (str_contains($sql, 'FROM "EXPENSES"')
                && str_contains($sql, 'COUNT(*)')
                && str_contains($sql, 'SUM(AMOUNT)')) {
                $aggregateQueries[] = $query->sql;
            }
        });

        $this->actingAs($user)->get(route('expenses.index', ['month' => '2026-11']))
            ->assertOk()
            ->assertViewHas('total', '184.50')
            ->assertViewHas('records', fn ($records) => $records->total() === 18
                && $records->perPage() === 15
                && $records->currentPage() === 1
                && $records->count() === 15);

        $this->assertCount(1, $aggregateQueries);
    }

    public function test_income_index_combines_monthly_total_and_pagination_count(): void
    {
        $user = $this->makeUser('income-index@example.test');
        foreach (range(1, 18) as $day) {
            $user->income()->create([
                'source' => 'Salary',
                'amount' => '20.10',
                'transaction_date' => sprintf('2026-11-%02d', $day),
            ]);
        }

        $aggregateQueries = [];
        DB::listen(function ($query) use (&$aggregateQueries): void {
            $sql = strtoupper($query->sql);

            if (str_contains($sql, 'FROM "INCOME"')
                && str_contains($sql, 'COUNT(*)')
                && str_contains($sql, 'SUM(AMOUNT)')) {
                $aggregateQueries[] = $query->sql;
            }
        });

        $this->actingAs($user)->get(route('income.index', ['month' => '2026-11']))
            ->assertOk()
            ->assertViewHas('total', '361.80')
            ->assertViewHas('records', fn ($records) => $records->total() === 18
                && $records->perPage() === 15
                && $records->currentPage() === 1
                && $records->count() === 15);

        $this->assertCount(1, $aggregateQueries);
    }

    private function makeUser(string $email = 'transaction-index@example.test'): User
    {
        return User::create([
            'fullname' => 'Transaction Index Owner',
            'email' => $email,
            'password' => 'StrongPassword123',
        ]);
    }
}

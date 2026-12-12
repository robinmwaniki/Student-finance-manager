<?php

namespace Tests\Feature;

use App\Mail\FinancialReportMail;
use App\Models\User;
use App\Services\SimplePdfReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class FinancialReportsTest extends TestCase
{
    use RefreshDatabase;

    public function test_report_totals_and_rows_are_owner_and_period_scoped(): void
    {
        $owner = $this->makeUser();
        $other = $this->makeUser('other-reports@example.test');
        $owner->income()->create(['source' => 'Salary', 'amount' => '50000.00', 'transaction_date' => '2026-11-05']);
        $owner->expenses()->create(['category' => 'Food', 'amount' => '12000.00', 'transaction_date' => '2026-11-10']);
        $owner->savings()->create(['goal' => 'Emergency', 'amount' => '5000.00', 'transaction_date' => '2026-11-12', 'savings_month' => '2026-11']);
        $owner->income()->create(['source' => 'Outside period', 'amount' => '900.00', 'transaction_date' => '2026-10-31']);
        $other->income()->create(['source' => 'Private salary', 'amount' => '999999.00', 'transaction_date' => '2026-11-05']);

        $this->actingAs($owner)->get(route('reports.index', ['start_date' => '2026-11-01', 'end_date' => '2026-11-19']))
            ->assertOk()
            ->assertViewHas('incomeTotal', '50000.00')
            ->assertViewHas('expenseTotal', '12000.00')
            ->assertViewHas('savingsTotal', '5000.00')
            ->assertViewHas('netBalance', '33000.00')
            ->assertSee('Salary')
            ->assertDontSee('Private salary')
            ->assertDontSee('Outside period');
    }

    public function test_category_filter_limits_expenses_without_changing_income_totals(): void
    {
        $user = $this->makeUser();
        $user->income()->create(['source' => 'Salary', 'amount' => '1000.00', 'transaction_date' => '2026-11-05']);
        $user->expenses()->create(['category' => 'Food', 'amount' => '200.00', 'transaction_date' => '2026-11-06']);
        $user->expenses()->create(['category' => 'Transport', 'amount' => '100.00', 'transaction_date' => '2026-11-07']);

        $this->actingAs($user)->get(route('reports.index', [
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-19',
            'category' => 'Food',
        ]))->assertOk()
            ->assertViewHas('incomeTotal', '1000.00')
            ->assertViewHas('expenseTotal', '200.00')
            ->assertViewHas('expenses', fn ($rows) => $rows->count() === 1 && $rows->first()->category === 'Food');
    }

    public function test_report_aggregates_repeated_fractional_amounts_exactly_in_minor_units(): void
    {
        $user = $this->makeUser();

        foreach (range(1, 10) as $index) {
            $user->income()->create([
                'source' => 'Fractional income '.$index,
                'amount' => '0.10',
                'transaction_date' => '2026-11-05',
            ]);
            $user->expenses()->create([
                'category' => 'Food',
                'amount' => '0.20',
                'transaction_date' => '2026-11-06',
            ]);
        }

        foreach (range(1, 3) as $index) {
            $user->savings()->create([
                'goal' => 'Fractional savings '.$index,
                'amount' => '0.30',
                'transaction_date' => '2026-11-07',
                'savings_month' => '2026-11',
            ]);
            $user->budgets()->create([
                'category' => 'Food '.$index,
                'amount' => '0.10',
                'budget_month' => '2026-11',
            ]);
        }

        $this->actingAs($user)->get(route('reports.index', [
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
        ]))->assertOk()
            ->assertViewHas('incomeTotal', '1.00')
            ->assertViewHas('expenseTotal', '2.00')
            ->assertViewHas('savingsTotal', '0.90')
            ->assertViewHas('budgetTotal', '0.30')
            ->assertViewHas('netBalance', '-1.90')
            ->assertViewHas('expenseByCategory', fn ($totals) => $totals->get('Food') === '2.00');
    }

    public function test_csv_export_escapes_formula_leading_cells(): void
    {
        $user = $this->makeUser();
        $user->income()->create(['source' => '=HYPERLINK("https://bad.test")', 'amount' => '10.00', 'transaction_date' => '2026-11-05']);
        $response = $this->actingAs($user)->get(route('reports.csv', ['start_date' => '2026-11-01', 'end_date' => '2026-11-19']));

        $response->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString("'=HYPERLINK", $response->streamedContent());
    }

    public function test_csv_export_escapes_formula_leading_expense_and_budget_categories(): void
    {
        $user = $this->makeUser();
        $user->expenses()->create([
            'category' => "\t=HYPERLINK(\"https://bad.test\")",
            'amount' => '10.00',
            'transaction_date' => '2026-11-05',
        ]);
        $user->budgets()->create([
            'category' => ' +SUM(1,1)',
            'amount' => '100.00',
            'budget_month' => '2026-11',
        ]);

        $response = $this->actingAs($user)->get(route('reports.csv', [
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-19',
        ]));

        $response->assertOk();
        $csv = $response->streamedContent();

        $this->assertStringContainsString("'\t=HYPERLINK", $csv);
        $this->assertStringContainsString("' +SUM", $csv);
    }

    public function test_pdf_export_returns_a_pdf_document(): void
    {
        $user = $this->makeUser();
        $user->income()->create(['source' => 'Salary', 'amount' => '1250.00', 'transaction_date' => '2026-11-05']);
        $response = $this->actingAs($user)->get(route('reports.pdf', ['start_date' => '2026-11-01', 'end_date' => '2026-11-19']));

        $response->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-1.4', $response->getContent());
        $this->assertStringContainsString('%%EOF', $response->getContent());
    }

    public function test_ranges_longer_than_366_days_and_future_dates_are_rejected(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->get(route('reports.index', ['start_date' => '2025-01-01', 'end_date' => '2026-11-01']))
            ->assertUnprocessable();
        $this->actingAs($user)->get(route('reports.index', ['start_date' => '2026-11-01', 'end_date' => '2099-01-01']))
            ->assertSessionHasErrors('end_date');
    }

    public function test_email_report_is_queued(): void
    {
        Mail::fake();
        $user = $this->makeUser();

        $this->actingAs($user)->post(route('reports.email'), [
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-19',
            'type' => 'all',
            'email' => 'recipient@example.test',
        ])->assertRedirect()->assertSessionHasNoErrors();

        Mail::assertQueued(FinancialReportMail::class);
    }

    public function test_report_routes_require_authentication(): void
    {
        $this->get(route('reports.index'))->assertRedirect(route('login'));
        $this->get(route('reports.csv'))->assertRedirect(route('login'));
        $this->get(route('reports.pdf'))->assertRedirect(route('login'));
    }

    public function test_pdf_renderer_splits_long_reports_into_pages(): void
    {
        $pdf = app(SimplePdfReport::class)->render(array_fill(0, 100, 'Financial row'));

        $this->assertStringContainsString('/Count 3', $pdf);
        $this->assertStringContainsString('Page 1 of 3', $pdf);
        $this->assertStringContainsString('%%EOF', $pdf);
    }

    public function test_mixed_currency_report_partitions_all_totals_by_selected_reporting_currency(): void
    {
        $user = $this->makeUser();
        $user->income()->create([
            'source' => 'KES salary',
            'amount' => '1000.00',
            'reporting_amount' => '800.00',
            'base_currency' => 'KES',
            'transaction_date' => '2026-11-05',
        ]);
        DB::table('income')->insert([
            'user_id' => $user->id,
            'source' => 'USD salary',
            'amount' => '2000.00',
            'reporting_amount' => '50.00',
            'base_currency' => 'USD',
            'transaction_date' => '2026-11-06',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $user->expenses()->create([
            'category' => 'Food',
            'amount' => '900.00',
            'reporting_amount' => '30.00',
            'base_currency' => 'KES',
            'transaction_date' => '2026-11-07',
        ]);
        DB::table('expenses')->insert([
            'user_id' => $user->id,
            'category' => 'Food',
            'amount' => '700.00',
            'reporting_amount' => '20.00',
            'base_currency' => 'USD',
            'transaction_date' => '2026-11-08',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $user->savings()->create([
            'goal' => 'KES reserve',
            'amount' => '50.00',
            'reporting_amount' => '40.00',
            'base_currency' => 'KES',
            'transaction_date' => '2026-11-09',
            'savings_month' => '2026-11',
        ]);
        DB::table('savings')->insert([
            'user_id' => $user->id,
            'goal' => 'USD reserve',
            'amount' => '100.00',
            'reporting_amount' => '10.00',
            'base_currency' => 'USD',
            'transaction_date' => '2026-11-10',
            'savings_month' => '2026-11',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $user->budgets()->create([
            'category' => 'Food',
            'amount' => '400.00',
            'base_currency' => 'KES',
            'budget_month' => '2026-11',
        ]);
        $user->budgets()->create([
            'category' => 'Food',
            'amount' => '80.00',
            'base_currency' => 'USD',
            'budget_month' => '2026-11',
        ]);

        $this->actingAs($user)->get(route('reports.index', [
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
            'currency' => 'USD',
        ]))->assertOk()
            ->assertViewHas('currency', 'USD')
            ->assertViewHas('availableCurrencies', ['KES', 'USD'])
            ->assertViewHas('incomeTotal', '50.00')
            ->assertViewHas('expenseTotal', '20.00')
            ->assertViewHas('savingsTotal', '10.00')
            ->assertViewHas('budgetTotal', '80.00')
            ->assertViewHas('netBalance', '20.00')
            ->assertSee('USD salary')
            ->assertDontSee('KES salary')
            ->assertSee('Amount (USD)')
            ->assertSee('USD 50.00')
            ->assertSee('USD 20.00')
            ->assertSee('USD 80.00');

        $this->actingAs($user)->get(route('reports.index', [
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
            'currency' => 'KES',
        ]))->assertOk()
            ->assertViewHas('incomeTotal', '800.00')
            ->assertViewHas('expenseTotal', '30.00')
            ->assertViewHas('savingsTotal', '40.00')
            ->assertViewHas('budgetTotal', '400.00')
            ->assertSee('KES salary')
            ->assertDontSee('USD salary');
    }

    public function test_csv_pdf_and_queued_email_use_the_same_reporting_currency_partition(): void
    {
        Mail::fake();
        $user = $this->makeUser();
        DB::table('income')->insert([
            'user_id' => $user->id,
            'source' => 'USD contract',
            'amount' => '500.00',
            'reporting_amount' => '45.67',
            'base_currency' => 'USD',
            'transaction_date' => '2026-11-05',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $user->income()->create([
            'source' => 'KES salary',
            'amount' => '1000.00',
            'transaction_date' => '2026-11-06',
        ]);

        $query = [
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
            'currency' => 'USD',
        ];
        $csv = $this->actingAs($user)->get(route('reports.csv', $query));
        $csv->assertOk();
        $this->assertStringContainsString('Amount (USD)', $csv->streamedContent());
        $this->assertStringContainsString('45.67', $csv->streamedContent());
        $this->assertStringNotContainsString('KES salary', $csv->streamedContent());

        $pdf = $this->actingAs($user)->get(route('reports.pdf', $query));
        $pdf->assertOk();
        $this->assertStringContainsString('SUMMARY \\(USD\\)', $pdf->getContent());
        $this->assertStringContainsString('USD 45.67', $pdf->getContent());
        $this->assertStringNotContainsString('KES salary', $pdf->getContent());

        $this->actingAs($user)->post(route('reports.email'), [
            ...$query,
            'type' => 'all',
            'email' => 'recipient@example.test',
        ])->assertRedirect()->assertSessionHasNoErrors();

        Mail::assertQueued(FinancialReportMail::class, function (FinancialReportMail $mail): bool {
            return $mail->currency === 'USD'
                && in_array('SUMMARY (USD)', $mail->lines, true)
                && collect($mail->lines)->contains(fn (string $line): bool => str_contains($line, 'USD 45.67'))
                && ! collect($mail->lines)->contains(fn (string $line): bool => str_contains($line, 'KES salary'));
        });
    }

    private function makeUser(string $email = 'reports@example.test'): User
    {
        static $counter = 0;
        $counter++;

        return User::create([
            'fullname' => 'Report Owner',
            'email' => $counter === 1 ? $email : str_replace('@', $counter.'@', $email),
            'password' => 'StrongPassword123',
        ]);
    }
}

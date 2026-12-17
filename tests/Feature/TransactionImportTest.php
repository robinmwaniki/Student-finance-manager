<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ReportingCurrencySnapshotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class TransactionImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_valid_csv_is_previewed_then_imported_only_after_confirmation(): void
    {
        $user = $this->makeUser();
        $csv = implode("\n", [
            'type,date,description,amount,category,tag',
            'income,2026-11-01,Part-time work,15000.00,Scholarship,Work',
            'expense,2026-11-02,Groceries,1250.50,Food,Home',
        ]);

        $response = $this->actingAs($user)->post(route('imports.preview.store'), [
            'file' => UploadedFile::fake()->createWithContent('transactions.csv', $csv),
        ]);

        $response->assertRedirect();
        $this->assertDatabaseCount('income', 0);
        $this->assertDatabaseCount('expenses', 0);

        $previewUrl = $response->headers->get('Location');
        $this->get($previewUrl)->assertOk()->assertSee('Part-time work')->assertSee('Groceries')->assertSee('Scholarship');

        $this->post($previewUrl.'/confirm', [
            'categories' => [0 => 'Scholarship', 1 => 'Food'],
            'confirm_unmatched_categories' => '1',
        ])->assertRedirect(route('dashboard'));
        $this->assertDatabaseHas('income', [
            'user_id' => $user->id,
            'source' => 'Part-time work',
            'category' => 'Scholarship',
            'amount' => '15000.00',
        ]);
        $this->assertDatabaseHas('expenses', [
            'user_id' => $user->id,
            'category' => 'Food',
            'amount' => '1250.50',
            'original_currency' => 'KES',
        ]);
        $wallet = $user->wallets()->where('is_default', true)->firstOrFail();
        $income = $user->income()->firstOrFail();
        $expense = $user->expenses()->firstOrFail();
        $this->assertSame('KES', $wallet->currency);
        $this->assertSame((int) $wallet->id, (int) $income->wallet_id);
        $this->assertSame((int) $wallet->id, (int) $expense->wallet_id);
        $this->assertSame('KES', $income->base_currency);
        $this->assertSame('15000.00', $income->reporting_amount);
        $this->assertSame('1.0000000000', $income->reporting_exchange_rate);
        $this->assertSame('KES', $expense->base_currency);
        $this->assertSame('1250.50', $expense->reporting_amount);
        $this->assertSame('1.0000000000', $expense->reporting_exchange_rate);
        $this->assertSame('13749.50', $wallet->fresh()->balance);
    }

    public function test_import_preview_totals_and_row_amounts_preserve_large_decimal_values(): void
    {
        $user = $this->makeUser();
        $csv = implode("\n", [
            'type,date,description,amount',
            'income,2026-11-01,Large receipt,999999999999.99',
            'expense,2026-11-02,Small purchase,0.01',
        ]);

        $response = $this->actingAs($user)->post(route('imports.preview.store'), [
            'file' => UploadedFile::fake()->createWithContent('large-transactions.csv', $csv),
        ]);

        $previewUrl = $response->headers->get('Location');
        $this->assertNotNull($previewUrl);
        $this->get($previewUrl)
            ->assertOk()
            ->assertSee('KES 1,000,000,000,000.00')
            ->assertSee('KES 999,999,999,999.99')
            ->assertSee('KES 0.01');

        $this->assertDatabaseCount('income', 0);
        $this->assertDatabaseCount('expenses', 0);
    }

    public function test_import_confirmation_records_reporting_currency_snapshots_for_income_and_expense(): void
    {
        $user = $this->makeUser();
        $user->forceFill(['base_currency' => 'USD'])->save();

        $snapshots = $this->mock(ReportingCurrencySnapshotService::class);
        $snapshots->shouldReceive('snapshot')
            ->once()
            ->with('15000.00', 'KES', 'USD', '2026-11-01', false)
            ->andReturn([
                'base_currency' => 'USD',
                'reporting_amount' => '115.50',
                'reporting_exchange_rate' => '0.0077000000',
                'reporting_exchange_rate_date' => '2026-10-30',
                'reporting_exchange_rate_updated_at' => '2026-10-30 00:00:00',
                'reporting_exchange_rate_retrieved_at' => '2026-11-01 08:00:00',
                'reporting_exchange_rate_source' => 'Test historical rate',
            ]);
        $snapshots->shouldReceive('snapshot')
            ->once()
            ->with('1250.50', 'KES', 'USD', '2026-11-02', false)
            ->andReturn([
                'base_currency' => 'USD',
                'reporting_amount' => '9.63',
                'reporting_exchange_rate' => '0.0077000000',
                'reporting_exchange_rate_date' => '2026-10-30',
                'reporting_exchange_rate_updated_at' => '2026-10-30 00:00:00',
                'reporting_exchange_rate_retrieved_at' => '2026-11-02 08:00:00',
                'reporting_exchange_rate_source' => 'Test historical rate',
            ]);

        $csv = implode("\n", [
            'type,date,description,amount,category',
            'income,2026-11-01,Part-time work,15000.00,Scholarship',
            'expense,2026-11-02,Groceries,1250.50,Food',
        ]);

        $response = $this->actingAs($user)->post(route('imports.preview.store'), [
            'file' => UploadedFile::fake()->createWithContent('transactions.csv', $csv),
        ]);
        $previewUrl = $response->headers->get('Location');
        $this->assertNotNull($previewUrl);

        $this->assertDatabaseCount('income', 0);
        $this->assertDatabaseCount('expenses', 0);

        $this->post($previewUrl.'/confirm', [
            'categories' => [0 => 'Scholarship', 1 => 'Food'],
            'confirm_unmatched_categories' => '1',
        ])
            ->assertRedirect(route('dashboard'));

        $income = $user->income()->firstOrFail();
        $expense = $user->expenses()->firstOrFail();
        $this->assertSame('USD', $income->base_currency);
        $this->assertSame('115.50', $income->reporting_amount);
        $this->assertSame('0.0077000000', $income->reporting_exchange_rate);
        $this->assertSame('2026-10-30', $income->reporting_exchange_rate_date->toDateString());
        $this->assertSame('USD', $expense->base_currency);
        $this->assertSame('9.63', $expense->reporting_amount);
        $this->assertSame('0.0077000000', $expense->reporting_exchange_rate);
        $this->assertSame('2026-10-30', $expense->reporting_exchange_rate_date->toDateString());

        $this->assertSame('KES', $user->wallets()->where('is_default', true)->firstOrFail()->currency);
    }

    public function test_import_accepts_a_stale_reporting_rate_only_after_explicit_confirmation(): void
    {
        $user = $this->makeUser();
        $user->forceFill(['base_currency' => 'USD'])->save();

        $this->mock(ReportingCurrencySnapshotService::class)
            ->shouldReceive('snapshot')
            ->once()
            ->with('1000.00', 'KES', 'USD', '2026-11-01', true)
            ->andReturn([
                'base_currency' => 'USD',
                'reporting_amount' => '7.70',
                'reporting_exchange_rate' => '0.0077000000',
                'reporting_exchange_rate_date' => '2026-10-30',
                'reporting_exchange_rate_updated_at' => '2026-10-30 00:00:00',
                'reporting_exchange_rate_retrieved_at' => '2026-11-02 08:00:00',
                'reporting_exchange_rate_source' => 'Test cached historical rate',
            ]);

        $csv = implode("\n", [
            'type,date,description,amount',
            'income,2026-11-01,Salary,1000.00',
        ]);

        $response = $this->actingAs($user)->post(route('imports.preview.store'), [
            'file' => UploadedFile::fake()->createWithContent('transactions.csv', $csv),
        ]);
        $previewUrl = $response->headers->get('Location');

        $this->post($previewUrl.'/confirm', ['accept_stale_rate' => '1'])
            ->assertRedirect(route('dashboard'));

        $this->assertDatabaseHas('income', [
            'user_id' => $user->id,
            'base_currency' => 'USD',
            'reporting_amount' => '7.70',
            'reporting_exchange_rate_source' => 'Test cached historical rate',
        ]);
    }

    public function test_import_with_unaccepted_stale_reporting_rate_writes_no_transactions(): void
    {
        $user = $this->makeUser();
        $user->forceFill(['base_currency' => 'USD'])->save();

        $this->mock(ReportingCurrencySnapshotService::class)
            ->shouldReceive('snapshot')
            ->once()
            ->with('1000.00', 'KES', 'USD', '2026-11-01', false)
            ->andThrow(new \DomainException('The reporting exchange rate is stale. Explicit acceptance is required.'));

        $csv = implode("\n", [
            'type,date,description,amount',
            'income,2026-11-01,Salary,1000.00',
        ]);

        $response = $this->actingAs($user)->post(route('imports.preview.store'), [
            'file' => UploadedFile::fake()->createWithContent('transactions.csv', $csv),
        ]);
        $previewUrl = $response->headers->get('Location');
        $this->post($previewUrl.'/confirm')
            ->assertSessionHasErrors('currency');

        $this->assertDatabaseCount('income', 0);
        $this->assertDatabaseCount('expenses', 0);
    }

    public function test_invalid_csv_row_rejects_the_entire_file_without_writing_records(): void
    {
        $user = $this->makeUser();
        $csv = implode("\n", [
            'type,date,description,amount',
            'income,2026-11-01,Salary,1000.00',
            'expense,not-a-date,Food,200.00',
        ]);

        $this->actingAs($user)->from(route('imports.index'))->post(route('imports.preview.store'), [
            'file' => UploadedFile::fake()->createWithContent('transactions.csv', $csv),
        ])->assertRedirect(route('imports.index'))->assertSessionHasErrors('file');

        $this->assertDatabaseCount('income', 0);
        $this->assertDatabaseCount('expenses', 0);
    }

    public function test_import_preview_cannot_be_opened_by_another_user(): void
    {
        $owner = $this->makeUser('owner@example.test');
        $other = $this->makeUser('other@example.test');
        $csv = implode("\n", [
            'type,date,description,amount',
            'income,2026-11-01,Salary,1000.00',
        ]);

        $response = $this->actingAs($owner)->post(route('imports.preview.store'), [
            'file' => UploadedFile::fake()->createWithContent('transactions.csv', $csv),
        ]);
        $previewUrl = $response->headers->get('Location');

        $this->flushSession();
        $this->actingAs($other)->get($previewUrl)->assertNotFound();
        $this->assertDatabaseCount('income', 0);
    }

    public function test_bank_style_headers_and_debit_credit_columns_are_mapped_automatically(): void
    {
        $user = $this->makeUser();
        $csv = implode("\n", [
            'Transaction Date,Details,Debit,Credit,Balance',
            '26/11/2026,Naivas Supermarket,1250.50,,8750.00',
            '2026-11-25,Salary payment,,25000.00,10000.00',
        ]);

        $response = $this->actingAs($user)->post(route('imports.preview.store'), [
            'file' => UploadedFile::fake()->createWithContent('bank-statement.csv', $csv),
        ]);

        $previewUrl = $response->headers->get('Location');
        $this->assertNotNull($previewUrl);
        $this->get($previewUrl)->assertOk()
            ->assertSee('Food & Groceries')
            ->assertSee('Naivas Supermarket')
            ->assertSee('Salary payment');

        $this->post($previewUrl.'/confirm', ['categories' => [0 => 'Shopping']])->assertRedirect(route('dashboard'));
        $this->assertDatabaseHas('expenses', [
            'user_id' => $user->id,
            'category' => 'Shopping',
            'amount' => '1250.50',
        ]);
        $this->assertDatabaseHas('income', [
            'user_id' => $user->id,
            'source' => 'Salary payment',
            'amount' => '25000.00',
        ]);
    }

    public function test_bank_csv_supports_signed_amounts_and_common_type_labels(): void
    {
        $user = $this->makeUser();
        $csv = implode("\n", [
            'Value Date,Narration,Transaction Type,Transaction Amount',
            '25-11-2026,Monthly salary,CR,"25,000.00"',
            '24/11/2026,Shop purchase,DR,(500.00)',
        ]);

        $response = $this->actingAs($user)->post(route('imports.preview.store'), [
            'file' => UploadedFile::fake()->createWithContent('bank-statement.csv', $csv),
        ]);

        $response->assertRedirect();
        $previewUrl = $response->headers->get('Location');
        $this->get($previewUrl)->assertOk()->assertSee('Monthly salary')->assertSee('Shop purchase');
        $this->post($previewUrl.'/confirm')->assertRedirect(route('dashboard'));
        $this->assertDatabaseHas('income', ['user_id' => $user->id, 'amount' => '25000.00']);
        $this->assertDatabaseHas('expenses', ['user_id' => $user->id, 'amount' => '500.00']);
    }

    public function test_unmatched_import_category_requires_explicit_confirmation_before_writing(): void
    {
        $user = $this->makeUser();
        $csv = implode("\n", [
            'type,date,description,amount,category',
            'expense,2026-11-02,School books,850.00,Learning materials',
        ]);

        $response = $this->actingAs($user)->post(route('imports.preview.store'), [
            'file' => UploadedFile::fake()->createWithContent('transactions.csv', $csv),
        ]);
        $previewUrl = $response->headers->get('Location');
        $this->get($previewUrl)->assertOk()->assertSee('Unmatched categories need review');

        $this->post($previewUrl.'/confirm')->assertSessionHasErrors('confirm_unmatched_categories');
        $this->assertDatabaseCount('expenses', 0);

        $this->post($previewUrl.'/confirm', [
            'categories' => [0 => 'Food & Groceries'],
            'confirm_unmatched_categories' => '1',
        ])->assertRedirect(route('dashboard'));

        $this->assertDatabaseHas('expenses', [
            'user_id' => $user->id,
            'category' => 'Food & Groceries',
            'amount' => '850.00',
        ]);
        $this->assertDatabaseHas('transaction_categories', [
            'user_id' => $user->id,
            'type' => 'expense',
            'normalized_name' => 'food & groceries',
        ]);
    }

    public function test_valid_xlsx_statement_is_previewed_and_only_imported_after_confirmation(): void
    {
        if (! class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('ZIP extension is required for XLSX imports.');
        }

        $user = $this->makeUser();
        $workbook = $this->makeXlsxWorkbook([
            ['Transaction Date', 'Details', 'Debit', 'Credit'],
            ['2026-11-26', 'Naivas Supermarket', '1250.50', ''],
            ['2026-11-25', 'Salary payment', '', '25000.00'],
        ]);

        $response = $this->actingAs($user)->post(route('imports.preview.store'), [
            'file' => UploadedFile::fake()->createWithContent('bank-statement.xlsx', $workbook),
        ]);

        $response->assertRedirect();
        $this->assertDatabaseCount('income', 0);
        $this->assertDatabaseCount('expenses', 0);
        $previewUrl = $response->headers->get('Location');
        $this->get($previewUrl)->assertOk()->assertSee('Naivas Supermarket')->assertSee('Salary payment');

        $this->post($previewUrl.'/confirm', ['categories' => [0 => 'Shopping']])
            ->assertRedirect(route('dashboard'));
        $this->assertDatabaseHas('expenses', ['user_id' => $user->id, 'amount' => '1250.50']);
        $this->assertDatabaseHas('income', ['user_id' => $user->id, 'amount' => '25000.00']);
    }

    public function test_xlsx_formula_cells_are_rejected_before_a_preview_is_created(): void
    {
        if (! class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('ZIP extension is required for XLSX imports.');
        }

        $user = $this->makeUser();
        $workbook = $this->makeXlsxWorkbook([
            ['type', 'date', 'description', 'amount'],
            ['income', '2026-11-01', 'Salary', '1000'],
        ], true);

        $this->actingAs($user)->from(route('imports.index'))->post(route('imports.preview.store'), [
            'file' => UploadedFile::fake()->createWithContent('formula.xlsx', $workbook),
        ])->assertRedirect(route('imports.index'))->assertSessionHasErrors('file');

        $this->assertDatabaseCount('income', 0);
        $this->assertDatabaseCount('expenses', 0);
    }

    /**
     * @param  array<int, array<int, string>>  $rows
     */
    private function makeXlsxWorkbook(array $rows, bool $includeFormula = false): string
    {
        $path = tempnam(sys_get_temp_dir(), 'sfm-test-xlsx-');
        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/></Types>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Statement" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');

        $column = static function (int $index): string {
            $letters = '';
            while ($index >= 0) {
                $letters = chr(($index % 26) + 65).$letters;
                $index = intdiv($index, 26) - 1;
            }

            return $letters;
        };
        $sheet = '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        foreach ($rows as $rowIndex => $values) {
            $number = $rowIndex + 1;
            $sheet .= '<row r="'.$number.'">';
            foreach ($values as $columnIndex => $value) {
                $reference = $column($columnIndex).$number;
                if ($includeFormula && $rowIndex === 1 && $columnIndex === 3) {
                    $sheet .= '<c r="'.$reference.'"><f>SUM(1,2)</f><v>3</v></c>';
                } else {
                    $sheet .= '<c r="'.$reference.'" t="inlineStr"><is><t>'.htmlspecialchars($value, ENT_XML1).'</t></is></c>';
                }
            }
            $sheet .= '</row>';
        }
        $sheet .= '</sheetData></worksheet>';
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
        $zip->close();
        $contents = file_get_contents($path);
        @unlink($path);

        return $contents === false ? '' : $contents;
    }

    private function makeUser(string $email = 'importer@example.test'): User
    {
        static $counter = 0;
        $counter++;

        return User::create([
            'fullname' => 'CSV Importer',
            'email' => $counter === 1 ? $email : str_replace('@', $counter.'@', $email),
            'password' => 'StrongPassword123',
        ]);
    }
}

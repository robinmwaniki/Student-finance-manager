<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\MpesaSmsParser;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class MpesaSmsImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_successful_mpesa_sms_are_previewed_then_imported_once(): void
    {
        $user = $this->makeUser();
        $messages = "QHX123ABC4 Confirmed. Ksh1,000.00 paid to SAMPLE MERCHANT on 26/11/26 at 10:15 AM. New M-PESA balance is Ksh2,000.00.\n".
            'QHY123ABC5 Confirmed. You have received Ksh5,000.00 from EMPLOYER LTD on 26/11/26 at 11:00 AM. New M-PESA balance is Ksh7,000.00.';

        $response = $this->actingAs($user)->post(route('imports.preview.store'), ['mpesa_sms' => $messages]);
        $preview = $response->headers->get('Location');
        $this->get($preview)->assertOk()->assertSee('M-PESA · QHX123ABC4')->assertSee('M-PESA received');
        $this->post($preview.'/confirm', [
            'categories' => [0 => 'M-Pesa'],
            'confirm_unmatched_categories' => '1',
        ])->assertRedirect(route('dashboard'));
        $this->assertDatabaseCount('expenses', 1);
        $this->assertDatabaseCount('income', 1);

        $response = $this->actingAs($user)->post(route('imports.preview.store'), ['mpesa_sms' => $messages]);
        $this->post($response->headers->get('Location').'/confirm')->assertRedirect(route('dashboard'));
        $this->assertDatabaseCount('expenses', 1);
        $this->assertDatabaseCount('income', 1);
    }

    public function test_duplicate_receipt_lines_are_ignored_and_unknown_messages_are_skipped(): void
    {
        $message = 'QHX123ABC4 Confirmed. Ksh100.00 paid to Merchant on 26/11/26 at 10:15 AM.';
        $rows = app(MpesaSmsParser::class)->parseMany($message."\n".$message."\nNot an M-PESA transaction.", 42);

        $this->assertCount(1, $rows);
        $this->assertSame('expense', $rows[0]['type']);
        $this->assertSame('100.00', $rows[0]['amount']);
        $this->assertSame('M-Pesa', $rows[0]['category']);
        $this->assertSame($rows[0]['submission_token'], app(MpesaSmsParser::class)->parseMany($message, 42)[0]['submission_token']);
    }

    public function test_unrecognised_sms_does_not_write_financial_records(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user)->from(route('imports.index'))->post(route('imports.preview.store'), [
            'mpesa_sms' => 'This is not a transaction confirmation.',
        ])->assertRedirect(route('imports.index'))->assertSessionHasErrors('mpesa_sms');
        $this->assertDatabaseCount('income', 0);
        $this->assertDatabaseCount('expenses', 0);
    }

    public function test_person_to_person_transfers_are_not_misclassified_as_expenses(): void
    {
        $message = 'QHZ123ABC6 Confirmed. Ksh250.00 sent to JOHN DOE 0712345678 on 26/11/26 at 12:00 PM.';

        try {
            app(MpesaSmsParser::class)->parseMany($message, 42);
            $this->fail('External person-to-person transfers must not be imported as expenses.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('mpesa_sms', $exception->errors());
        }
    }

    public function test_incoming_person_to_person_transfers_are_not_misclassified_as_income(): void
    {
        $message = 'QHZ123ABC8 Confirmed. You have received Ksh250.00 from JOHN DOE 0712345678 on 26/11/26 at 12:00 PM.';

        try {
            app(MpesaSmsParser::class)->parseMany($message, 42);
            $this->fail('External person-to-person transfers must not be imported as income.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('mpesa_sms', $exception->errors());
        }
    }

    public function test_malformed_grouped_amounts_are_rejected_instead_of_partially_parsed(): void
    {
        $message = 'QHZ123ABC7 Confirmed. Ksh1,23.00 paid to Merchant on 26/11/26 at 12:00 PM.';

        try {
            app(MpesaSmsParser::class)->parseMany($message, 42);
            $this->fail('Malformed grouped amounts must not be imported.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('mpesa_sms', $exception->errors());
        }
    }

    public function test_shared_android_parser_vectors_match_supported_laravel_import_types(): void
    {
        CarbonImmutable::setTestNow('2026-12-27 12:00:00');

        try {
            $vectors = file(base_path('tests/Fixtures/Mpesa/mpesa_parser_cases.tsv'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            array_shift($vectors);

            foreach ($vectors as $vector) {
                [$expectedType, $expectedAmount, , $message] = explode("\t", $vector, 4);

                if ($expectedType === 'TRANSFER' || $expectedType === '-') {
                    try {
                        app(MpesaSmsParser::class)->parseMany($message, 42);
                        $this->fail("Unsupported vector was imported: {$message}");
                    } catch (ValidationException $exception) {
                        $this->assertArrayHasKey('mpesa_sms', $exception->errors());
                    }

                    continue;
                }

                $rows = app(MpesaSmsParser::class)->parseMany($message, 42);
                $this->assertCount(1, $rows, $message);
                $this->assertSame(strtolower($expectedType), $rows[0]['type'], $message);
                $this->assertSame($expectedAmount, $rows[0]['amount'], $message);
            }
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    private function makeUser(): User
    {
        return User::create(['fullname' => 'M-PESA Importer', 'email' => 'mpesa-import@example.test', 'password' => 'StrongPassword123']);
    }
}

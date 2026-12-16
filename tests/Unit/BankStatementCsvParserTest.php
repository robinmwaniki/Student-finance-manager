<?php

namespace Tests\Unit;

use App\Services\BankStatementCsvParser;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class BankStatementCsvParserTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-16 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_statement_amounts_are_normalised_without_binary_floating_point(): void
    {
        $rows = $this->parse(implode("\n", [
            'Value Date,Narration,Transaction Type,Transaction Amount',
            '15-12-2026,Salary,CR,"25,000.10"',
            '14-12-2026,Shop purchase,DR,(0.30)',
            '13-12-2026,Large credit,CR,999999999999.99',
        ]));

        self::assertSame('25000.10', $rows[0]['amount']);
        self::assertSame('0.30', $rows[1]['amount']);
        self::assertSame('999999999999.99', $rows[2]['amount']);
        self::assertSame('income', $rows[0]['type']);
        self::assertSame('expense', $rows[1]['type']);
    }

    public function test_statement_amounts_above_supported_decimal_precision_are_rejected(): void
    {
        $this->expectException(ValidationException::class);

        $this->parse(implode("\n", [
            'date,description,amount',
            '2026-12-15,Invalid precision,10.123',
        ]));
    }

    public function test_statement_amounts_above_ledger_limit_are_rejected(): void
    {
        $this->expectException(ValidationException::class);

        $this->parse(implode("\n", [
            'date,description,amount',
            '2026-12-15,Too large,1000000000000.00',
        ]));
    }

    private function parse(string $contents): array
    {
        $path = tempnam(sys_get_temp_dir(), 'sfm-statement-test-');
        self::assertNotFalse($path);
        file_put_contents($path, $contents);

        try {
            return (new BankStatementCsvParser)->parse($path);
        } finally {
            @unlink($path);
        }
    }
}

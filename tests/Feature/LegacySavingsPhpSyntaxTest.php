<?php

namespace Tests\Feature;

use Tests\TestCase;

class LegacySavingsPhpSyntaxTest extends TestCase
{
    public function test_legacy_savings_page_and_service_have_valid_php_syntax(): void
    {
        foreach ([
            'student_finance/auth/add_savings.php',
            'student_finance/auth/SavingsLedgerService.php',
        ] as $path) {
            $source = file_get_contents(base_path($path));

            $this->assertNotFalse($source, "Could not read {$path}.");
            token_get_all($source, TOKEN_PARSE);
        }

        $this->assertTrue(true);
    }
}

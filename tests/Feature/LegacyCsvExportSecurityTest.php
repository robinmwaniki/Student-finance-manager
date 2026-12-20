<?php

namespace Tests\\Feature;

use Tests\\TestCase;

class LegacyCsvExportSecurityTest extends TestCase
{
    public function test_legacy_csv_exports_neutralize_all_user_controlled_text_columns(): void
    {
        $source = file_get_contents(base_path('student_finance/auth/export.php'));

        $this->assertNotFalse($source);
        token_get_all($source, TOKEN_PARSE);
        $this->assertStringContainsString('function safe_csv_cell', $source);
        $this->assertStringContainsString("safe_csv_cell((string) \\$r['source'])", $source);
        $this->assertStringContainsString("safe_csv_cell((string) \\$r['category'])", $source);
        $this->assertSame(2, substr_count($source, "safe_csv_cell((string) \\$r['category'])"));
        $this->assertStringContainsString("safe_csv_cell((string) \\$r['goal'])", $source);
        $this->assertStringContainsString('\\x{FEFF}', $source);
    }
}

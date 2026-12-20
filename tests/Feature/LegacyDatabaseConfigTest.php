<?php

namespace Tests\Feature;

use Tests\TestCase;

class LegacyDatabaseConfigTest extends TestCase
{
    public function test_legacy_database_config_has_valid_php_syntax_and_no_source_credentials(): void
    {
        $config = file_get_contents(base_path('student_finance/auth/config.php'));
        $example = file_get_contents(base_path('student_finance/.env.example'));

        $this->assertNotFalse($config);
        $this->assertNotFalse($example);
        token_get_all($config, TOKEN_PARSE);

        $this->assertStringContainsString('getenv($key)', $config);
        $this->assertStringContainsString('parse_ini_file', $config);
        $this->assertStringContainsString('$username === \'root\'', $config);
        $this->assertStringContainsString('$password === \'\'', $config);
        $this->assertStringNotContainsString('$username = "root"', $config);
        $this->assertStringNotContainsString('$password = ""', $config);
        $this->assertStringContainsString('FINANCE_APP_ENV=local', $example);
        $this->assertStringContainsString('FINANCE_DB_PASSWORD=', $example);
    }
}

<?php

namespace Tests\Feature;

use Tests\TestCase;

class LegacyAuthSecurityTest extends TestCase
{
    public function test_legacy_auth_security_files_have_valid_php_syntax(): void
    {
        $files = [
            'student_finance/auth/session_bootstrap.php',
            'student_finance/auth/add_budget.php',
            'student_finance/auth/add_expense.php',
            'student_finance/auth/add_income.php',
            'student_finance/auth/add_savings.php',
            'student_finance/auth/copy_budget.php',
            'student_finance/auth/recurring_transactions.php',
            'student_finance/auth/savings_goals.php',
            'student_finance/auth/rate_limit.php',
            'student_finance/auth/csrf.php',
            'student_finance/auth/password_reset_mailer.php',
            'student_finance/auth/password_reset_service.php',
            'student_finance/auth/forgot_password.php',
            'student_finance/auth/forgot_password_process.php',
            'student_finance/auth/reset_password.php',
            'student_finance/auth/login.php',
            'student_finance/auth/login_process.php',
            'student_finance/auth/signup.php',
            'student_finance/auth/signup_process.php',
            'student_finance/auth/profile.php',
            'student_finance/auth/logout.php',
            'student_finance/auth/mark_read.php',
            'student_finance/auth/delete_account.php',
            'student_finance/auth/sidebar.php',
            'student_finance/auth/dashboard.php',
            'student_finance/index.php',
        ];

        foreach ($files as $path) {
            $source = file_get_contents(base_path($path));

            $this->assertNotFalse($source, "Could not read {$path}.");
            token_get_all($source, TOKEN_PARSE);
        }
    }

    public function test_password_reset_flow_hashes_tokens_and_never_displays_the_link(): void
    {
        $requestHandler = file_get_contents(base_path('student_finance/auth/forgot_password_process.php'));
        $resetHandler = file_get_contents(base_path('student_finance/auth/reset_password.php'));
        $mailer = file_get_contents(base_path('student_finance/auth/password_reset_mailer.php'));
        $service = file_get_contents(base_path('student_finance/auth/password_reset_service.php'));

        $this->assertStringContainsString('finance_request_password_reset', $requestHandler);
        $this->assertStringContainsString('finance_consume_password_reset', $resetHandler);
        $this->assertStringContainsString('hash(\'sha256\', $token)', $service);
        $this->assertStringNotContainsString('$resetLink', $requestHandler);
        $this->assertStringContainsString('token_expiry>=UTC_TIMESTAMP()', $service);
        $this->assertStringContainsString('reset_token=NULL, token_expiry=NULL', $service);
        $this->assertStringContainsString('gmdate(\'Y-m-d H:i:s\', time() + 1800)', $service);
        $this->assertStringContainsString('UTC_TIMESTAMP()', $service);
        $this->assertStringContainsString('FINANCE_APP_URL', $mailer);
        $this->assertStringContainsString('FINANCE_MAIL_FROM', $mailer);
    }

    public function test_legacy_state_changing_auth_endpoints_require_csrf_and_post(): void
    {
        foreach ([
            'forgot_password_process.php',
            'login_process.php',
            'signup_process.php',
            'logout.php',
            'mark_read.php',
            'delete_account.php',
        ] as $name) {
            $source = file_get_contents(base_path('student_finance/auth/'.$name));
            $this->assertStringContainsString('finance_require_csrf()', $source, "{$name} must validate CSRF.");
        }

        $profile = file_get_contents(base_path('student_finance/auth/profile.php'));
        $sidebar = file_get_contents(base_path('student_finance/auth/sidebar.php'));
        $dashboard = file_get_contents(base_path('student_finance/auth/dashboard.php'));
        $this->assertStringContainsString('$_POST[\'action\'] === \'remove_avatar\'', $profile);
        $this->assertStringNotContainsString('$_GET[\'remove_avatar\']', $profile);
        $this->assertStringContainsString('action="logout.php"', $sidebar);
        $this->assertStringContainsString('action="mark_read.php"', $dashboard);
    }

    public function test_login_and_password_reset_use_persistent_rate_limits(): void
    {
        $rateLimiter = file_get_contents(base_path('student_finance/auth/rate_limit.php'));
        $login = file_get_contents(base_path('student_finance/auth/login_process.php'));
        $forgot = file_get_contents(base_path('student_finance/auth/forgot_password_process.php'));
        $schema = file_get_contents(base_path('student_finance/schema/legacy-finance-schema.sql'));
        $upgrade = file_get_contents(base_path('student_finance/schema/add-auth-rate-limits.sql'));

        $this->assertStringContainsString('INSERT INTO auth_rate_limits', $rateLimiter);
        $this->assertStringContainsString('ON DUPLICATE KEY UPDATE', $rateLimiter);
        $this->assertStringContainsString("hash('sha256'", $rateLimiter);
        $this->assertStringContainsString('finance_rate_limit_allow', $login);
        $this->assertStringContainsString('finance_rate_limit_allow', $forgot);
        $this->assertStringContainsString('auth_rate_limits', $schema);
        $this->assertStringContainsString('CREATE TABLE IF NOT EXISTS', $upgrade);
        $this->assertStringNotContainsString('REMOTE_ADDR', $schema);
    }

    public function test_rate_limit_bucket_keys_are_normalized_and_do_not_expose_identifiers(): void
    {
        require_once base_path('student_finance/auth/rate_limit.php');

        $originalAddress = $_SERVER['REMOTE_ADDR'] ?? null;
        $_SERVER['REMOTE_ADDR'] = '203.0.113.25';

        try {
            $first = finance_rate_limit_key('login-account', 'Robin@Example.test');
            $second = finance_rate_limit_key('login-account', 'robin@example.test');

            $this->assertSame($first, $second);
            $this->assertNotSame($first, finance_rate_limit_key('login-account', 'Robin@Example.test', false));
            $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $first);
            $this->assertStringNotContainsString('203.0.113.25', $first);
            $this->assertStringNotContainsString('robin@example.test', $first);
        } finally {
            if ($originalAddress === null) {
                unset($_SERVER['REMOTE_ADDR']);
            } else {
                $_SERVER['REMOTE_ADDR'] = $originalAddress;
            }
        }
    }

    public function test_persistent_rate_limiter_enforces_windows_and_normalizes_account_buckets(): void
    {
        if (! extension_loaded('mysqli')) {
            $this->markTestSkipped('The mysqli extension is required for the legacy authentication integration test.');
        }

        $connection = new \mysqli(
            (string) env('LEGACY_DB_HOST', '127.0.0.1'),
            (string) env('LEGACY_DB_USERNAME', 'legacy_finance'),
            (string) env('LEGACY_DB_PASSWORD', ''),
            (string) env('LEGACY_DB_DATABASE', 'legacy_finance_test'),
            (int) env('LEGACY_DB_PORT', 3306),
        );

        $connection->query(
            'CREATE TEMPORARY TABLE auth_rate_limits (
                bucket_key CHAR(64) PRIMARY KEY,
                attempts INT UNSIGNED NOT NULL,
                window_started_at DATETIME NOT NULL
            ) ENGINE=InnoDB'
        );

        require_once base_path('student_finance/auth/rate_limit.php');

        $originalAddress = $_SERVER['REMOTE_ADDR'] ?? null;
        $_SERVER['REMOTE_ADDR'] = '203.0.113.25';

        try {
            $this->assertTrue(finance_rate_limit_allow($connection, 'login-account', 'Robin@Example.test', 2, 15, false));
            $this->assertTrue(finance_rate_limit_allow($connection, 'login-account', 'robin@example.test', 2, 15, false));
            $this->assertFalse(finance_rate_limit_allow($connection, 'login-account', 'ROBIN@example.test', 2, 15, false));

            $row = $connection->query('SELECT bucket_key, attempts FROM auth_rate_limits LIMIT 1')->fetch_assoc();
            $this->assertSame(3, (int) $row['attempts']);
            $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $row['bucket_key']);
            $this->assertStringNotContainsString('robin@example.test', $row['bucket_key']);

            $connection->query('UPDATE auth_rate_limits SET window_started_at = DATE_SUB(NOW(), INTERVAL 16 MINUTE)');
            $this->assertTrue(finance_rate_limit_allow($connection, 'login-account', 'robin@example.test', 2, 15, false));
            $reset = $connection->query('SELECT attempts FROM auth_rate_limits LIMIT 1')->fetch_assoc();
            $this->assertSame(1, (int) $reset['attempts']);

            $this->assertTrue(finance_rate_limit_allow($connection, 'login-ip', '', 1, 15));
            $this->assertFalse(finance_rate_limit_allow($connection, 'login-ip', '', 1, 15));

            $connection->query('DROP TEMPORARY TABLE auth_rate_limits');
            $this->assertFalse(finance_rate_limit_allow($connection, 'login-ip', '', 1, 15), 'Authentication must fail closed when the rate-limit table is unavailable.');
        } finally {
            if ($originalAddress === null) {
                unset($_SERVER['REMOTE_ADDR']);
            } else {
                $_SERVER['REMOTE_ADDR'] = $originalAddress;
            }
            $connection->close();
        }
    }

    public function test_avatar_upload_uses_detected_mime_and_server_generated_extension(): void
    {
        $profile = file_get_contents(base_path('student_finance/auth/profile.php'));

        $this->assertStringContainsString('getimagesize($file[\'tmp_name\'])', $profile);
        $this->assertStringContainsString("'image/jpeg' => 'jpg'", $profile);
        $this->assertStringContainsString("'image/png' => 'png'", $profile);
        $this->assertStringContainsString("'image/gif' => 'gif'", $profile);
        $this->assertStringContainsString("'image/webp' => 'webp'", $profile);
        $this->assertStringContainsString('bin2hex(random_bytes(16))', $profile);
        $this->assertStringNotContainsString('PATHINFO_EXTENSION', $profile);
        $this->assertGreaterThan(strpos($profile, 'move_uploaded_file'), strpos($profile, 'unlink($oldAvatarPath)'));
    }

    public function test_legacy_finance_mutations_require_csrf_and_use_post(): void
    {
        $paths = [
            'add_budget.php',
            'add_expense.php',
            'add_income.php',
            'add_savings.php',
            'savings_goals.php',
            'recurring_transactions.php',
            'copy_budget.php',
        ];

        foreach ($paths as $name) {
            $source = file_get_contents(base_path('student_finance/auth/'.$name));
            $this->assertStringContainsString('finance_require_csrf()', $source, "{$name} must validate CSRF.");
            $this->assertStringNotContainsString("\$_GET['delete']", $source, "{$name} must not delete via GET.");
            $this->assertStringNotContainsString("\$_GET['toggle']", $source, "{$name} must not toggle via GET.");
            $this->assertStringNotContainsString("\$_GET['apply']", $source, "{$name} must not apply recurring entries via GET.");
        }

        $savings = file_get_contents(base_path('student_finance/auth/add_savings.php'));
        $this->assertStringContainsString('SavingsLedgerService', $savings);
        $this->assertStringContainsString('deleteContribution', $savings);
        $this->assertStringContainsString('updateContribution', $savings);

        $recurring = file_get_contents(base_path('student_finance/auth/recurring_transactions.php'));
        $this->assertStringContainsString('$conn->begin_transaction()', $recurring);
        $this->assertStringContainsString('FOR UPDATE', $recurring);
        $this->assertStringContainsString('recurring_log', $recurring);
        $this->assertStringContainsString('already been applied this month', $recurring);
        $this->assertStringContainsString('$conn->commit()', $recurring);
        $this->assertStringContainsString('$conn->rollback()', $recurring);

        $copy = file_get_contents(base_path('student_finance/auth/copy_budget.php'));
        $this->assertStringContainsString("\$_SERVER['REQUEST_METHOD'] !== 'POST'", $copy);
        $this->assertStringContainsString("\$_POST['force']", $copy);
        $this->assertStringContainsString('$conn->begin_transaction()', $copy);
        $this->assertStringContainsString('$conn->commit()', $copy);
        $this->assertStringContainsString('$conn->rollback()', $copy);

        $budget = file_get_contents(base_path('student_finance/auth/add_budget.php'));
        $this->assertStringContainsString('action="copy_budget.php"', $budget);
        $this->assertStringContainsString('name="csrf_token"', $budget);
    }

    public function test_account_deletion_uses_the_complete_csrf_protected_cleanup_endpoint(): void
    {
        $profile = file_get_contents(base_path('student_finance/auth/profile.php'));
        $delete = file_get_contents(base_path('student_finance/auth/delete_account.php'));

        $this->assertStringContainsString('action="delete_account.php"', $profile);
        $this->assertStringNotContainsString("\$_POST['action'] === 'delete_account'", $profile);
        $this->assertStringContainsString('finance_require_csrf()', $delete);
        $this->assertStringContainsString('information_schema.columns', $delete);
        $this->assertStringContainsString("'recurring_log'", $delete);
        $this->assertStringContainsString("'financial_notes'", $delete);
        $this->assertStringContainsString("'quiz_streaks'", $delete);
        $this->assertStringContainsString('basename((string) $user[\'avatar\'])', $delete);
    }

    public function test_login_regenerates_session_and_session_cookie_is_hardened(): void
    {
        $login = file_get_contents(base_path('student_finance/auth/login_process.php'));
        $session = file_get_contents(base_path('student_finance/auth/session_bootstrap.php'));
        $profile = file_get_contents(base_path('student_finance/auth/profile.php'));

        $this->assertStringContainsString('session_regenerate_id(true)', $login);
        $this->assertStringContainsString('\'httponly\' => true', $session);
        $this->assertStringContainsString('\'samesite\' => \'Lax\'', $session);
        $this->assertStringContainsString('\'secure\' => $isHttps', $session);
        $this->assertStringContainsString('session.use_strict_mode', $session);
        $this->assertStringContainsString('reset_token=NULL, token_expiry=NULL', $profile);
    }

    public function test_legacy_pdf_export_encodes_database_values_for_script_context(): void
    {
        require_once base_path('student_finance/auth/script_json.php');

        $source = file_get_contents(base_path('student_finance/auth/export_pdf.php'));
        foreach ([
            '$jsIncome       = finance_json_for_script($income);',
            '$jsExpenses     = finance_json_for_script($expenses);',
            '$jsSavings      = finance_json_for_script($savings);',
            '$jsBudget       = finance_json_for_script($budget);',
            '$jsCatMap       = finance_json_for_script($catMap);',
            '$jsSavGoalMap   = finance_json_for_script($savGoalMap);',
            '$jsSavingsGoals = finance_json_for_script($savingsGoals);',
            '$jsMonth        = finance_json_for_script($month);',
            '$jsMonthLabel   = finance_json_for_script($monthLabel);',
            '$jsUserName     = finance_json_for_script($userName);',
        ] as $encoding) {
            $this->assertStringContainsString($encoding, $source);
        }

        $payload = [
            'source' => '</script><script>alert("x")</script>&',
            'category' => "'quoted' and \"double quoted\"",
        ];
        $encoded = finance_json_for_script($payload);

        $this->assertStringNotContainsString('<', $encoded);
        $this->assertStringNotContainsString('>', $encoded);
        $this->assertSame($payload, json_decode($encoded, true, 512, JSON_THROW_ON_ERROR));
    }

    public function test_legacy_dashboard_and_reports_encode_embedded_data_for_script_context(): void
    {
        foreach (['dashboard.php', 'reports.php'] as $page) {
            $source = file_get_contents(base_path('student_finance/auth/'.$page));

            $this->assertStringContainsString("require_once __DIR__ . '/script_json.php';", $source, "{$page} must load the safe encoder.");
            $this->assertStringNotContainsString('json_encode(', $source, "{$page} must not embed unescaped JSON.");
            $this->assertStringNotContainsString('addslashes(', $source, "{$page} must not build JavaScript strings with addslashes().");
        }
    }

    public function test_password_reset_service_behaves_correctly_with_delivery_replay_expiry_and_failure(): void
    {
        if (! extension_loaded('mysqli')) {
            $this->markTestSkipped('The mysqli extension is required for the legacy password-reset integration test.');
        }

        $connection = new \mysqli(
            (string) env('LEGACY_DB_HOST', '127.0.0.1'),
            (string) env('LEGACY_DB_USERNAME', 'legacy_finance'),
            (string) env('LEGACY_DB_PASSWORD', ''),
            (string) env('LEGACY_DB_DATABASE', 'legacy_finance_test'),
            (int) env('LEGACY_DB_PORT', 3306),
        );

        try {
            $connection->query(
                'CREATE TEMPORARY TABLE users (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    email VARCHAR(255) NOT NULL UNIQUE,
                    fullname VARCHAR(255) NOT NULL,
                    password VARCHAR(255) NOT NULL,
                    reset_token CHAR(64) NULL,
                    token_expiry DATETIME NULL
                ) ENGINE=InnoDB'
            );

            require_once base_path('student_finance/auth/password_reset_service.php');

            $email = 'reset-owner@example.test';
            $name = 'Synthetic Reset Owner';
            $oldPassword = password_hash('OldPassword123!', PASSWORD_DEFAULT);
            $insert = $connection->prepare('INSERT INTO users (email, fullname, password) VALUES (?, ?, ?)');
            $insert->bind_param('sss', $email, $name, $oldPassword);
            $insert->execute();

            $delivered = null;
            $this->assertTrue(finance_request_password_reset(
                $connection,
                $email,
                static function (string $to, string $fullName, string $token) use (&$delivered): bool {
                    $delivered = compact('to', 'fullName', 'token');

                    return true;
                }
            ));

            $this->assertSame($email, $delivered['to']);
            $this->assertSame($name, $delivered['fullName']);
            $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $delivered['token']);

            $read = $connection->prepare('SELECT reset_token, token_expiry FROM users WHERE email=?');
            $read->bind_param('s', $email);
            $read->execute();
            $row = $read->get_result()->fetch_assoc();
            $this->assertSame(hash('sha256', $delivered['token']), $row['reset_token']);
            $this->assertNotSame($delivered['token'], $row['reset_token']);
            $this->assertNotNull($row['token_expiry']);

            $newPassword = 'NewSecurePassword123!';
            $this->assertTrue(finance_consume_password_reset($connection, $delivered['token'], $newPassword));

            $read = $connection->prepare('SELECT password, reset_token, token_expiry FROM users WHERE email=?');
            $read->bind_param('s', $email);
            $read->execute();
            $updated = $read->get_result()->fetch_assoc();
            $this->assertTrue(password_verify($newPassword, $updated['password']));
            $this->assertNull($updated['reset_token']);
            $this->assertNull($updated['token_expiry']);
            $this->assertFalse(finance_consume_password_reset($connection, $delivered['token'], 'AnotherSecurePassword123!'));

            $expiredToken = null;
            $this->assertTrue(finance_request_password_reset(
                $connection,
                $email,
                static function (string $to, string $fullName, string $token) use (&$expiredToken): bool {
                    $expiredToken = $token;

                    return true;
                }
            ));
            $expire = $connection->prepare('UPDATE users SET token_expiry=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE email=?');
            $expire->bind_param('s', $email);
            $expire->execute();
            $this->assertFalse(finance_consume_password_reset($connection, $expiredToken, 'ExpiredResetPassword123!'));

            $this->assertFalse(finance_request_password_reset(
                $connection,
                $email,
                static fn (string $to, string $fullName, string $token): bool => false
            ));
            $read = $connection->prepare('SELECT reset_token, token_expiry FROM users WHERE email=?');
            $read->bind_param('s', $email);
            $read->execute();
            $failedDelivery = $read->get_result()->fetch_assoc();
            $this->assertNull($failedDelivery['reset_token']);
            $this->assertNull($failedDelivery['token_expiry']);

            $deliveryCalled = false;
            $this->assertFalse(finance_request_password_reset(
                $connection,
                'missing-account@example.test',
                static function (string $to, string $fullName, string $token) use (&$deliveryCalled): bool {
                    $deliveryCalled = true;

                    return true;
                }
            ));
            $this->assertFalse($deliveryCalled);
        } finally {
            $connection->close();
        }
    }

    public function test_csrf_verifier_accepts_only_the_current_session_token(): void
    {
        require_once base_path('student_finance/auth/csrf.php');

        $originalSession = $_SESSION ?? [];
        $originalPost = $_POST ?? [];

        try {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            $_POST['csrf_token'] = $_SESSION['csrf_token'];
            $this->assertTrue(finance_verify_csrf());

            $_POST['csrf_token'] = str_repeat('0', 64);
            $this->assertFalse(finance_verify_csrf());

            unset($_POST['csrf_token']);
            $this->assertFalse(finance_verify_csrf());
        } finally {
            $_SESSION = $originalSession;
            $_POST = $originalPost;
        }
    }


}

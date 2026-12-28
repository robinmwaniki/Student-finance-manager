<?php

require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/password_reset_mailer.php';
require_once __DIR__ . '/rate_limit.php';
require_once __DIR__ . '/password_reset_service.php';
include 'config.php';

finance_require_csrf();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: forgot_password.php');
    exit();
}

$email = trim((string) ($_POST['email'] ?? ''));

$ipAllowed = finance_rate_limit_allow($conn, 'password-reset-ip', '', 10, 15);
$accountAllowed = finance_rate_limit_allow($conn, 'password-reset-account', $email, 3, 15, false);
$accountIpAllowed = finance_rate_limit_allow($conn, 'password-reset-account-ip', $email, 2, 15);

if ($ipAllowed && $accountAllowed && $accountIpAllowed && filter_var($email, FILTER_VALIDATE_EMAIL)) {
    try {
        finance_request_password_reset($conn, $email, 'finance_send_password_reset_email');
    } catch (Throwable $exception) {
        // Keep the response identical for existing and non-existing accounts.
    }
}

$_SESSION['auth_success'] = 'If an account matches that address, a reset email will be sent. The link expires after 30 minutes.';
header('Location: forgot_password.php');
exit();

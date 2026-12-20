<?php

require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/password_reset_mailer.php';
require_once __DIR__ . '/rate_limit.php';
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
        $stmt = $conn->prepare('SELECT id, fullname, email FROM users WHERE email = ? LIMIT 1');
        $stmt->bind_param('s', $email);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();

        if ($user) {
            $token = bin2hex(random_bytes(32));
            $tokenHash = hash('sha256', $token);
            $expiry = gmdate('Y-m-d H:i:s', time() + 1800);

            $update = $conn->prepare('UPDATE users SET reset_token=?, token_expiry=? WHERE id=?');
            $update->bind_param('ssi', $tokenHash, $expiry, $user['id']);
            $update->execute();

            if (! finance_send_password_reset_email($user['email'], $user['fullname'], $token)) {
                $clear = $conn->prepare(
                    'UPDATE users SET reset_token=NULL, token_expiry=NULL WHERE id=? AND reset_token=?'
                );
                $clear->bind_param('is', $user['id'], $tokenHash);
                $clear->execute();
            }
        }
    } catch (Throwable $exception) {
        // Keep the response identical for existing and non-existing accounts.
    }
}

$_SESSION['auth_success'] = 'If an account matches that address, a reset email will be sent. The link expires after 30 minutes.';
header('Location: forgot_password.php');
exit();

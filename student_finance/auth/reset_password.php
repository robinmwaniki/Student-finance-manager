<?php

require_once __DIR__ . '/csrf.php';
include 'config.php';

header('Cache-Control: no-store, max-age=0');
header('Referrer-Policy: no-referrer');

$token = (string) ($_POST['token'] ?? $_GET['token'] ?? '');
$tokenHash = preg_match('/^[a-f0-9]{64}$/i', $token) ? hash('sha256', $token) : '';
$error = '';
$success = false;
$validToken = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    finance_require_csrf();

    $password = (string) ($_POST['password'] ?? '');
    $confirm = (string) ($_POST['confirm_password'] ?? '');

    if ($tokenHash === '') {
        $error = 'This reset link is invalid. Request a new one.';
    } elseif (strlen($password) < 12) {
        $error = 'Password must be at least 12 characters.';
    } elseif ($password !== $confirm) {
        $error = 'Passwords do not match.';
    } else {
        try {
            $conn->begin_transaction();

            $lookup = $conn->prepare(
                'SELECT id FROM users WHERE reset_token=? AND token_expiry>=UTC_TIMESTAMP() FOR UPDATE'
            );
            $lookup->bind_param('s', $tokenHash);
            $lookup->execute();
            $user = $lookup->get_result()->fetch_assoc();

            if (! $user) {
                throw new RuntimeException('This reset link has expired or has already been used.');
            }

            $hashed = password_hash($password, PASSWORD_DEFAULT);
            $update = $conn->prepare(
                'UPDATE users
                 SET password=?, reset_token=NULL, token_expiry=NULL
                 WHERE id=? AND reset_token=? AND token_expiry>=UTC_TIMESTAMP()'
            );
            $update->bind_param('sis', $hashed, $user['id'], $tokenHash);
            $update->execute();

            if ($update->affected_rows !== 1) {
                throw new RuntimeException('This reset link has expired or has already been used.');
            }

            $conn->commit();
            session_regenerate_id(true);
            $success = true;
        } catch (Throwable $exception) {
            $conn->rollback();
            $error = 'This reset link is invalid, expired, or already used. Request a new one.';
        }
    }
}

if (! $success && $tokenHash !== '') {
    $check = $conn->prepare('SELECT id FROM users WHERE reset_token=? AND token_expiry>=UTC_TIMESTAMP() LIMIT 1');
    $check->bind_param('s', $tokenHash);
    $check->execute();
    $validToken = (bool) $check->get_result()->fetch_assoc();
}

if (! $success && ! $validToken && $error === '') {
    $error = 'This reset link is invalid or expired. Please request a new one.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reset Password - Finance Manager</title>
    <link rel="stylesheet" href="../assets/css/auth.css">
</head>
<body>
<div class="auth-container">
    <div class="overlay"></div>

    <?php if ($success): ?>
        <div class="auth-card" style="text-align:center;">
            <div class="auth-logo">✅</div>
            <h2>Password Updated</h2>
            <p class="auth-sub">Your password has been changed. You can now log in.</p>
            <a href="login.php" class="reset-link-btn">→ Go to Login</a>
        </div>
    <?php elseif ($validToken): ?>
        <form method="POST" action="reset_password.php" class="auth-card">
            <div class="auth-logo">🔐</div>
            <h2>Set New Password</h2>
            <p class="auth-sub">Choose a password with at least 12 characters.</p>

            <?php if ($error): ?>
                <div class="auth-msg error"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(finance_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="token" value="<?= htmlspecialchars($token, ENT_QUOTES, 'UTF-8') ?>">

            <div class="password-wrapper">
                <input type="password" id="newPassword" name="password" placeholder="New Password (min 12 characters)" minlength="12" required autocomplete="new-password">
            </div>

            <div class="password-wrapper">
                <input type="password" id="confirmPassword" name="confirm_password" placeholder="Confirm Password" minlength="12" required autocomplete="new-password">
            </div>

            <button type="submit">Update Password</button>
            <p><a href="login.php">← Back to Login</a></p>
        </form>
    <?php else: ?>
        <div class="auth-card">
            <div class="auth-logo">⚠️</div>
            <h2>Reset Link Unavailable</h2>
            <p class="auth-sub"><?= htmlspecialchars($error) ?></p>
            <a href="forgot_password.php" class="reset-link-btn">Request a New Link</a>
        </div>
    <?php endif; ?>
</div>
</body>
</html>

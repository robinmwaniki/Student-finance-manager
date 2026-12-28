<?php

require_once __DIR__ . '/csrf.php';
include 'config.php';

finance_require_csrf();

if (!isset($_SESSION['user_id'])) {
    header('Location: ../index.php');
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: profile.php');
    exit();
}

$userId = (int) $_SESSION['user_id'];
$email = trim((string) ($_POST['email'] ?? ''));
$password = (string) ($_POST['password'] ?? '');

$stmt = $conn->prepare('SELECT email, password, avatar FROM users WHERE id=?');
$stmt->bind_param('i', $userId);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();

if (! $user || $user['email'] !== $email || ! password_verify($password, $user['password'])) {
    $_SESSION['flash_message'] = 'Incorrect email or password.';
    $_SESSION['flash_type'] = 'error';
    header('Location: profile.php');
    exit();
}

$tables = [
    'budget',
    'debts',
    'expenses',
    'income',
    'notifications',
    'recurring_log',
    'recurring_transactions',
    'savings',
    'savings_goals',
    'achievements',
    'bill_reminders',
    'financial_notes',
    'quiz_attempts',
    'quiz_streaks',
];

try {
    $conn->begin_transaction();

    foreach ($tables as $table) {
        // Legacy installations may not have every optional module table.
        $columnCheck = $conn->prepare(
            "SELECT 1 FROM information_schema.columns
             WHERE table_schema=DATABASE() AND table_name=? AND column_name='user_id'
             LIMIT 1"
        );
        $columnCheck->bind_param('s', $table);
        $columnCheck->execute();

        if ($columnCheck->get_result()->fetch_assoc()) {
            $delete = $conn->prepare("DELETE FROM {$table} WHERE user_id=?");
            $delete->bind_param('i', $userId);
            $delete->execute();
        }
    }

    // Revoke Sanctum bearer tokens too when the API migration is installed.
    $tokenTableCheck = $conn->query(
        "SELECT 1 FROM information_schema.tables
         WHERE table_schema=DATABASE() AND table_name='personal_access_tokens'
         LIMIT 1"
    );

    if ($tokenTableCheck && $tokenTableCheck->fetch_assoc()) {
        $tokenableType = 'App\\Models\\User';
        $deleteTokens = $conn->prepare(
            'DELETE FROM personal_access_tokens WHERE tokenable_type=? AND tokenable_id=?'
        );
        $deleteTokens->bind_param('si', $tokenableType, $userId);
        $deleteTokens->execute();
    }

    $deleteUser = $conn->prepare('DELETE FROM users WHERE id=?');
    $deleteUser->bind_param('i', $userId);
    $deleteUser->execute();

    if ($deleteUser->affected_rows !== 1) {
        throw new RuntimeException('Account deletion did not complete.');
    }

    $conn->commit();
} catch (Throwable $exception) {
    $conn->rollback();
    $_SESSION['flash_message'] = 'Account deletion could not be completed.';
    $_SESSION['flash_type'] = 'error';
    header('Location: profile.php');
    exit();
}

$params = session_get_cookie_params();
session_unset();
session_destroy();
setcookie(session_name(), '', [
    'expires' => time() - 42000,
    'path' => $params['path'] ?: '/',
    'domain' => $params['domain'],
    'secure' => $params['secure'],
    'httponly' => true,
    'samesite' => 'Lax',
]);

if (!empty($user['avatar'])) {
    $avatarPath = __DIR__ . '/../assets/avatars/' . basename((string) $user['avatar']);
    if (is_file($avatarPath)) {
        unlink($avatarPath);
    }
}

header('Location: ../index.php');
exit();

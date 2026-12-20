<?php

require_once __DIR__ . '/csrf.php';
include 'config.php';

finance_require_csrf();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ! isset($_POST['login'])) {
    header('Location: login.php');
    exit();
}

$email = trim((string) ($_POST['email'] ?? ''));
$password = (string) ($_POST['password'] ?? '');

$stmt = $conn->prepare('SELECT id, fullname, password FROM users WHERE email = ? LIMIT 1');
$stmt->bind_param('s', $email);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();

if (! $user || ! password_verify($password, $user['password'])) {
    $_SESSION['auth_error'] = 'Invalid email or password.';
    header('Location: login.php');
    exit();
}

session_regenerate_id(true);
$_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$_SESSION['user_id'] = $user['id'];
$_SESSION['fullname'] = $user['fullname'];

header('Location: dashboard.php');
exit();

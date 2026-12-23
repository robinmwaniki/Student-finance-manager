<?php

require_once __DIR__ . '/csrf.php';

finance_require_csrf();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: login.php');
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

header('Location: login.php');
exit();

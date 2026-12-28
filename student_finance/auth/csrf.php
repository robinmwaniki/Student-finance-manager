<?php

require_once __DIR__.'/session_bootstrap.php';

function finance_csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function finance_verify_csrf(): bool
{
    $submitted = $_POST['csrf_token'] ?? '';

    return is_string($submitted)
        && isset($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $submitted);
}

function finance_require_csrf(): void
{
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !finance_verify_csrf()) {
        http_response_code(419);
        exit('This form expired. Reload the page and try again.');
    }
}

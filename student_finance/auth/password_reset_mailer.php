<?php

function finance_send_password_reset_email(string $email, string $fullName, string $token): bool
{
    $appUrl = rtrim((string) getenv('FINANCE_APP_URL'), '/');
    $from = trim((string) getenv('FINANCE_MAIL_FROM'));

    if (! filter_var($email, FILTER_VALIDATE_EMAIL) || ! filter_var($from, FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    if (! filter_var($appUrl, FILTER_VALIDATE_URL)) {
        return false;
    }

    $parts = parse_url($appUrl);
    $host = strtolower((string) ($parts['host'] ?? ''));
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));

    if (
        ($scheme !== 'https' && ! in_array($host, ['localhost', '127.0.0.1'], true))
        || isset($parts['user'])
        || isset($parts['pass'])
        || isset($parts['query'])
        || isset($parts['fragment'])
    ) {
        return false;
    }

    $resetLink = $appUrl.'/auth/reset_password.php?token='.rawurlencode($token);
    $safeName = trim(preg_replace('/[\r\n]+/', ' ', $fullName));
    $subject = 'Finance Manager password reset';
    $message = "Hello {$safeName},\n\n"
        ."A password reset was requested for your Finance Manager account.\n"
        ."Use the secure link below within 30 minutes:\n\n"
        ."{$resetLink}\n\n"
        ."If you did not request this change, you can ignore this message.\n";
    $headers = [
        'From' => $from,
        'Content-Type' => 'text/plain; charset=UTF-8',
        'X-Content-Type-Options' => 'nosniff',
    ];

    return mail($email, $subject, $message, $headers);
}

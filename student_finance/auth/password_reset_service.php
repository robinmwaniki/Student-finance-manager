<?php

/**
 * Issue a one-time reset token and deliver it only through the supplied
 * verified-account mail transport. The caller must always return a generic
 * response regardless of the result.
 */
function finance_request_password_reset(mysqli $conn, string $email, callable $deliver): bool
{
    if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    $lookup = $conn->prepare('SELECT id, fullname, email FROM users WHERE email=? LIMIT 1');
    $lookup->bind_param('s', $email);
    $lookup->execute();
    $user = $lookup->get_result()->fetch_assoc();

    if (! $user) {
        return false;
    }

    $token = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $token);
    $expiry = gmdate('Y-m-d H:i:s', time() + 1800);

    $update = $conn->prepare('UPDATE users SET reset_token=?, token_expiry=? WHERE id=?');
    $update->bind_param('ssi', $tokenHash, $expiry, $user['id']);
    $update->execute();

    $delivered = false;

    try {
        $delivered = (bool) $deliver($user['email'], $user['fullname'], $token);
    } catch (Throwable $exception) {
        $delivered = false;
    }

    if (! $delivered) {
        $clear = $conn->prepare(
            'UPDATE users SET reset_token=NULL, token_expiry=NULL WHERE id=? AND reset_token=?'
        );
        $clear->bind_param('is', $user['id'], $tokenHash);
        $clear->execute();

        return false;
    }

    return true;
}

/**
 * Atomically consume a reset token. A token can update at most one account
 * password and is invalidated in the same transaction as the password write.
 */
function finance_consume_password_reset(mysqli $conn, string $token, string $password): bool
{
    if (! preg_match('/^[a-f0-9]{64}$/i', $token) || strlen($password) < 12) {
        return false;
    }

    $tokenHash = hash('sha256', $token);
    $transactionStarted = false;

    try {
        $conn->begin_transaction();
        $transactionStarted = true;

        $lookup = $conn->prepare(
            'SELECT id FROM users WHERE reset_token=? AND token_expiry>=UTC_TIMESTAMP() FOR UPDATE'
        );
        $lookup->bind_param('s', $tokenHash);
        $lookup->execute();
        $user = $lookup->get_result()->fetch_assoc();

        if (! $user) {
            throw new RuntimeException('Reset token unavailable.');
        }

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);

        if (! is_string($passwordHash) || $passwordHash === '') {
            throw new RuntimeException('Password hashing failed.');
        }

        $update = $conn->prepare(
            'UPDATE users
             SET password=?, reset_token=NULL, token_expiry=NULL
             WHERE id=? AND reset_token=? AND token_expiry>=UTC_TIMESTAMP()'
        );
        $update->bind_param('sis', $passwordHash, $user['id'], $tokenHash);
        $update->execute();

        if ($update->affected_rows !== 1) {
            throw new RuntimeException('Reset token was already consumed.');
        }

        $conn->commit();

        return true;
    } catch (Throwable $exception) {
        if ($transactionStarted) {
            $conn->rollback();
        }

        return false;
    }
}

function finance_password_reset_token_is_valid(mysqli $conn, string $token): bool
{
    if (! preg_match('/^[a-f0-9]{64}$/i', $token)) {
        return false;
    }

    $tokenHash = hash('sha256', $token);
    $check = $conn->prepare(
        'SELECT id FROM users WHERE reset_token=? AND token_expiry>=UTC_TIMESTAMP() LIMIT 1'
    );
    $check->bind_param('s', $tokenHash);
    $check->execute();

    return (bool) $check->get_result()->fetch_assoc();
}

<?php

/**
 * Persistent rate limiting for the legacy PHP authentication endpoints.
 *
 * Only a SHA-256 bucket key is stored; raw IP addresses and email addresses
 * are not persisted in the rate-limit table.
 */
function finance_rate_limit_key(string $scope, string $identifier = '', bool $includeIp = true): string
{
    $ip = 'account-global';

    if ($includeIp) {
        $ip = filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP);

        if ($ip === false) {
            throw new RuntimeException('A valid client address is required for authentication rate limiting.');
        }
    }

    return hash('sha256', "finance-auth-v1\\0".$scope."\\0".$ip."\\0".strtolower(trim($identifier)));
}

function finance_rate_limit_allow(
    mysqli $conn,
    string $scope,
    string $identifier,
    int $maxAttempts,
    int $windowMinutes = 15,
    bool $includeIp = true,
): bool {
    if ($maxAttempts < 1 || $windowMinutes < 1 || $windowMinutes > 60) {
        return false;
    }

    try {
        $bucketKey = finance_rate_limit_key($scope, $identifier, $includeIp);
        $sql = 'INSERT INTO auth_rate_limits (bucket_key, attempts, window_started_at)
                VALUES (?, 1, NOW())
                ON DUPLICATE KEY UPDATE
                    attempts = IF(window_started_at <= DATE_SUB(NOW(), INTERVAL '.$windowMinutes.' MINUTE), 1, attempts + 1),
                    window_started_at = IF(window_started_at <= DATE_SUB(NOW(), INTERVAL '.$windowMinutes.' MINUTE), NOW(), window_started_at)';
        $write = $conn->prepare($sql);
        $write->bind_param('s', $bucketKey);
        $write->execute();

        $read = $conn->prepare('SELECT attempts FROM auth_rate_limits WHERE bucket_key = ? LIMIT 1');
        $read->bind_param('s', $bucketKey);
        $read->execute();
        $row = $read->get_result()->fetch_assoc();

        // Opportunistic cleanup keeps expired hashed buckets from accumulating.
        if (random_int(1, 100) === 1) {
            $conn->query('DELETE FROM auth_rate_limits WHERE window_started_at < DATE_SUB(NOW(), INTERVAL 1 DAY)');
        }

        return isset($row['attempts']) && (int) $row['attempts'] <= $maxAttempts;
    } catch (Throwable $exception) {
        // Fail closed if the rate-limit store is unavailable or not migrated.
        error_log('Legacy authentication rate limiter unavailable.');
        return false;
    }
}

function finance_rate_limit_clear(mysqli $conn, string $scope, string $identifier, bool $includeIp = true): void
{
    try {
        $bucketKey = finance_rate_limit_key($scope, $identifier, $includeIp);
        $delete = $conn->prepare('DELETE FROM auth_rate_limits WHERE bucket_key = ?');
        $delete->bind_param('s', $bucketKey);
        $delete->execute();
    } catch (Throwable $exception) {
        error_log('Legacy authentication rate-limit cleanup failed.');
    }
}

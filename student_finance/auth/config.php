<?php

$localEnvPath = dirname(__DIR__).DIRECTORY_SEPARATOR.'.env';
$localSettings = is_file($localEnvPath)
    ? (@parse_ini_file($localEnvPath, false, INI_SCANNER_RAW) ?: [])
    : [];

$setting = static function (string $key, ?string $default = null) use ($localSettings): ?string {
    $environmentValue = getenv($key);

    if ($environmentValue !== false) {
        return $environmentValue;
    }

    return isset($localSettings[$key]) ? (string) $localSettings[$key] : $default;
};

$environment = strtolower((string) $setting('FINANCE_APP_ENV', 'production'));
$isLocal = $environment === 'local';

$servername = trim((string) $setting('FINANCE_DB_HOST', $isLocal ? '127.0.0.1' : ''));
$username = trim((string) $setting('FINANCE_DB_USERNAME', $isLocal ? 'root' : ''));
$password = (string) $setting('FINANCE_DB_PASSWORD', $isLocal ? '' : '');
$dbname = trim((string) $setting('FINANCE_DB_DATABASE', $isLocal ? 'finance_manager' : ''));

$missingConfiguration = $servername === '' || $username === '' || $dbname === '';
$unsafeProductionCredentials = ! $isLocal && ($username === 'root' || $password === '');

if ($missingConfiguration || $unsafeProductionCredentials) {
    error_log('Legacy finance database configuration is missing or unsafe.');
    http_response_code(500);
    exit('The finance database is not configured. Contact the administrator.');
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $conn = new mysqli($servername, $username, $password, $dbname);
    $conn->set_charset('utf8mb4');
} catch (mysqli_sql_exception $exception) {
    error_log('Legacy finance database connection failed.');
    http_response_code(500);
    exit('The finance database is temporarily unavailable.');
}

<?php
// Legacy XAMPP/PHP application configuration.
// Environment variables override the local development defaults.
// Never use the root account with an empty password outside a disposable local database.
$servername = getenv("DB_HOST") ?: "localhost";
$username = getenv("DB_USERNAME") ?: "root";
$password = getenv("DB_PASSWORD") ?: "";
$dbname = getenv("DB_DATABASE") ?: "finance_manager";

$conn = new mysqli($servername, $username, $password, $dbname);

if ($conn->connect_error) {
    error_log("Legacy finance database connection failed: " . $conn->connect_error);
    die("Database connection failed. Check the local database configuration.");
}
?>

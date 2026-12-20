<?php
require_once __DIR__ . '/session_bootstrap.php';
include 'config.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

$user_id = $_SESSION['user_id'];
$id      = (int)($_GET['id'] ?? 0);

if ($id > 0) {
    $stmt = $conn->prepare(
        "UPDATE notifications SET status='read'
         WHERE id=? AND user_id=?"
    );
    $stmt->bind_param("ii", $id, $user_id);
    $stmt->execute();
}

header("Location: dashboard.php");
exit();
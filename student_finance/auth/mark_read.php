<?php

require_once __DIR__ . '/csrf.php';
include 'config.php';

finance_require_csrf();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: dashboard.php');
    exit();
}

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit();
}

$userId = (int) $_SESSION['user_id'];
$id = (int) ($_POST['id'] ?? 0);

if ($id > 0) {
    $stmt = $conn->prepare(
        "UPDATE notifications SET status='read' WHERE id=? AND user_id=?"
    );
    $stmt->bind_param('ii', $id, $userId);
    $stmt->execute();
}

header('Location: dashboard.php');
exit();

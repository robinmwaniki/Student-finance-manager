<?php
session_start();
include 'config.php';
require_once __DIR__ . '/SavingsLedgerService.php';


if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

$user_id = $_SESSION['user_id'];
$ledger = new SavingsLedgerService($conn, (int)$user_id);
$userName = $_SESSION['fullname'] ?? '';

include 'sidebar.php';

/* =========================
   MONTH HANDLING (validated)
========================= */
$selectedMonth = $_GET['month'] ?? date('Y-m');
if (!preg_match('/^\d{4}-\d{2}$/', $selectedMonth)) {
    $selectedMonth = date('Y-m');
}
$currentMonth = date('Y-m');
$prevMonth    = date('Y-m', strtotime("$selectedMonth-01 -1 month"));
$nextMonth    = date('Y-m', strtotime("$selectedMonth-01 +1 month"));

$flashMsg  = '';
$flashType = '';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && !hash_equals($csrfToken, (string)($_POST['csrf_token'] ?? ''))) {
    http_response_code(419);
    exit('This form expired. Reload the page and try again.');
}

/* =========================
   ADD SAVINGS
========================= */
if (isset($_POST['action']) && $_POST['action'] === 'add') {
    $goalId = (int)($_POST['goal_id'] ?? 0);
    $newGoal = trim((string)($_POST['new_goal'] ?? ''));
    $amount = trim((string)($_POST['amount'] ?? ''));
    $date = trim((string)($_POST['date'] ?? ''));

    try {
        $ledger->addContribution($goalId > 0 ? $goalId : null, $newGoal, $amount, $date);
        $savingsMonth = substr($date, 0, 7);
        $_SESSION['flash'] = ['msg' => 'Savings recorded!', 'type' => 'success'];
        header("Location: add_savings.php?month=$savingsMonth");
        exit();
    } catch (InvalidArgumentException $exception) {
        $flashMsg = $exception->getMessage();
        $flashType = 'error';
    } catch (Throwable $exception) {
        $flashMsg = 'Savings could not be saved. No changes were committed.';
        $flashType = 'error';
    }
}

/* =========================
   EDIT SAVINGS
========================= */
if (isset($_POST['action']) && $_POST['action'] === 'edit') {
    $id = (int)($_POST['edit_id'] ?? 0);
    $goalId = (int)($_POST['goal_id'] ?? 0);
    $amount = trim((string)($_POST['amount'] ?? ''));
    $date = trim((string)($_POST['date'] ?? ''));

    try {
        $ledger->updateContribution($id, $goalId, $amount, $date);
        $savingsMonth = substr($date, 0, 7);
        $_SESSION['flash'] = ['msg' => 'Savings updated!', 'type' => 'success'];
        header("Location: add_savings.php?month=$savingsMonth");
        exit();
    } catch (InvalidArgumentException $exception) {
        $flashMsg = $exception->getMessage();
        $flashType = 'error';
    } catch (Throwable $exception) {
        $flashMsg = 'Savings could not be updated. No changes were committed.';
        $flashType = 'error';
    }
}

/* =========================
   DELETE SAVINGS — also reconciles the linked goal
========================= */
if (isset($_POST['action']) && $_POST['action'] === 'delete') {
    $id = (int)($_POST['delete_id'] ?? 0);

    try {
        $ledger->deleteContribution($id);
        $_SESSION['flash'] = ['msg' => 'Savings entry deleted.', 'type' => 'success'];
    } catch (Throwable $exception) {
        $_SESSION['flash'] = ['msg' => 'Savings entry could not be deleted. No changes were committed.', 'type' => 'error'];
    }

    header("Location: add_savings.php?month=$selectedMonth");
    exit();
}

/* =========================
   FLASH MESSAGE
========================= */
if (empty($flashMsg) && isset($_SESSION['flash'])) {
    $flashMsg  = $_SESSION['flash']['msg'];
    $flashType = $_SESSION['flash']['type'];
    unset($_SESSION['flash']);
}

/* =========================
   EDIT MODE
========================= */
$editRow = null;
if (isset($_GET['edit'])) {
    $editId = (int)$_GET['edit'];
    $stmt   = $conn->prepare("SELECT * FROM savings WHERE id=? AND user_id=?");
    $stmt->bind_param("ii", $editId, $user_id);
    $stmt->execute();
    $editRow = $stmt->get_result()->fetch_assoc();
}

/* =========================
   FETCH ACTIVE GOALS
========================= */
$stmtGoals = $conn->prepare(
    "SELECT id, title, target_amount, current_amount, status
     FROM savings_goals
     WHERE user_id=?
     ORDER BY title ASC"
);
$stmtGoals->bind_param("i", $user_id);
$stmtGoals->execute();
$goalsResult = $stmtGoals->get_result();
$goals = $goalsResult->fetch_all(MYSQLI_ASSOC);

/* =========================
   FETCH MONTHLY SAVINGS
========================= */
$stmt = $conn->prepare(
    "SELECT id, savings_goal_id, goal, amount, date
     FROM savings
     WHERE user_id=? AND savings_month=?
     ORDER BY date DESC"
);
$stmt->bind_param("is", $user_id, $selectedMonth);
$stmt->execute();
$result = $stmt->get_result();

/* Monthly total */
$stmtTotal = $conn->prepare("SELECT COALESCE(SUM(amount),0) AS total FROM savings WHERE user_id=? AND savings_month=?");
$stmtTotal->bind_param("is", $user_id, $selectedMonth);
$stmtTotal->execute();
$monthTotal = (float)$stmtTotal->get_result()->fetch_assoc()['total'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Savings - Finance Manager</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
</head>
<body>
<div class="main-content">
<div class="page-wrapper">

    <div class="page-header">
        <h2>🏦 Savings — <?= date('F Y', strtotime("$selectedMonth-01")) ?></h2>
        <span class="month-total">This Month: KES <?= number_format($monthTotal, 2) ?></span>
    </div>

    <!-- FLASH MESSAGE -->
    <?php if ($flashMsg): ?>
        <div class="alert alert-<?= $flashType ?>"><?= htmlspecialchars($flashMsg) ?></div>
    <?php endif; ?>

    <!-- MONTH NAVIGATION -->
    <div class="month-nav">
        <a href="?month=<?= $prevMonth ?>" class="btn-nav">⬅ <?= date('M Y', strtotime("$prevMonth-01")) ?></a>
        <?php if ($selectedMonth < $currentMonth): ?>
            <a href="?month=<?= $nextMonth ?>" class="btn-nav"><?= date('M Y', strtotime("$nextMonth-01")) ?> ➡</a>
        <?php endif; ?>
    </div>

    <!-- SAVINGS GOALS OVERVIEW -->
    <?php if (!empty($goals)): ?>
    <div class="goals-overview">
        <h3>🎯 Savings Goals</h3>
        <div class="goals-grid">
        <?php foreach ($goals as $g):
            $target  = (float)$g['target_amount'];
            $current = (float)$g['current_amount'];
            $pct     = ($target > 0) ? min(100, round(($current / $target) * 100)) : 0;
            $barClass = $pct >= 100 ? 'bar-ok' : ($pct >= 60 ? 'bar-warning' : 'bar-low');
        ?>
            <div class="goal-card">
                <h4><?= htmlspecialchars($g['title']) ?></h4>
                <p>KES <?= number_format($current, 2) ?> / <?= $target > 0 ? 'KES ' . number_format($target, 2) : 'No target set' ?></p>
                <div class="progress-bar">
                    <div class="progress-fill <?= $barClass ?>" style="width:<?= $pct ?>%"></div>
                </div>
                <small><?= $pct ?>% <?= $pct >= 100 ? '🎉 Goal Reached!' : 'saved' ?></small>
            </div>
        <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- ADD / EDIT FORM -->
    <form class="finance-form" method="POST">
        <h3><?= $editRow ? '✏️ Edit Savings Entry' : '➕ Add Savings' ?></h3>
        <input type="hidden" name="action" value="<?= $editRow ? 'edit' : 'add' ?>">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
        <?php if ($editRow): ?>
            <input type="hidden" name="edit_id" value="<?= (int)$editRow['id'] ?>">
        <?php endif; ?>

        <?php if ($editRow): ?>
            <div class="form-row">
                <select name="goal_id" required>
                    <option value="">— Select Savings Goal —</option>
                    <?php foreach ($goals as $g): ?>
                        <option value="<?= (int)$g['id'] ?>" <?= (int)($editRow['savings_goal_id'] ?? 0) === (int)$g['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($g['title']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <input type="number" step="0.01" min="0.01" name="amount"
                       placeholder="Amount (KES)" required
                       value="<?= htmlspecialchars($editRow['amount']) ?>">
                <input type="date" name="date" required
                       value="<?= htmlspecialchars($editRow['date']) ?>">
                <button type="submit">💾 Update</button>
                <a href="add_savings.php?month=<?= $selectedMonth ?>" class="btn-cancel">✕ Cancel</a>
            </div>
        <?php else: ?>
            <div class="form-row">
                <select name="goal_id">
                    <option value="">— Select Existing Goal —</option>
                    <?php foreach ($goals as $g): ?>
                        <option value="<?= (int)$g['id'] ?>">
                            <?= htmlspecialchars($g['title']) ?>
                            (<?= number_format($g['current_amount'], 2) ?>
                            <?= $g['target_amount'] > 0 ? '/ ' . number_format($g['target_amount'], 2) : '' ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
                <input type="text" name="new_goal" placeholder="Or type new goal name">
                <input type="number" step="0.01" min="0.01" name="amount"
                       placeholder="Amount Saved (KES)" required>
                <input type="date" name="date" required>
                <button type="submit">➕ Add Savings</button>
            </div>
        <?php endif; ?>
    </form>

    <!-- SAVINGS TABLE -->
    <div class="table-wrapper">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Goal</th>
                    <th>Amount (KES)</th>
                    <th>Date</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php if ($result->num_rows > 0): ?>
                <?php while ($row = $result->fetch_assoc()): ?>
                    <tr>
                        <td><?= htmlspecialchars($row['goal']) ?></td>
                        <td><?= number_format($row['amount'], 2) ?></td>
                        <td><?= date('d M Y', strtotime($row['date'])) ?></td>
                        <td class="action-btns">
                            <?php if (!empty($row['savings_goal_id'])): ?>
                                <a href="?month=<?= $selectedMonth ?>&edit=<?= (int)$row['id'] ?>" class="btn-edit">✏️ Edit</a>
                                <form method="POST" style="display:inline;" onsubmit="return confirm('Delete this savings entry?')">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="delete_id" value="<?= (int)$row['id'] ?>">
                                    <button type="submit" class="btn-delete">🗑 Delete</button>
                                </form>
                            <?php else: ?>
                                <span class="text-muted">Historical entry — manual goal review required</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endwhile; ?>
            <?php else: ?>
                <tr><td colspan="4" class="empty-row">No savings recorded for this month.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>

    <!-- CSV EXPORT -->
    <div class="export-bar">
        <a href="export.php?type=savings&month=<?= $selectedMonth ?>" class="btn-export">⬇ Export CSV</a>
    <a href="export_pdf.php?month=<?= $selectedMonth ?>" class="btn-export" style="background:#2563eb;">📄 Export PDF</a>
</div>
    </div>

    
</div>
</div>
</body>
</html>
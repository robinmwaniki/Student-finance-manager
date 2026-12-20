<?php

namespace Tests\Feature;

use mysqli;
use RuntimeException;
use Tests\TestCase;

require_once __DIR__.'/../../student_finance/auth/SavingsLedgerService.php';

class LegacySavingsLedgerServiceTest extends TestCase
{
    private mysqli $legacyDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $host = getenv('LEGACY_DB_HOST');
        $database = getenv('LEGACY_DB_DATABASE');
        $username = getenv('LEGACY_DB_USERNAME');
        $password = getenv('LEGACY_DB_PASSWORD');
        $port = (int) (getenv('LEGACY_DB_PORT') ?: 3306);

        if (! $host || ! $database || ! $username) {
            $this->markTestSkipped('Legacy MariaDB test connection is not configured.');
        }

        $this->legacyDatabase = new mysqli($host, $username, $password ?: '', $database, $port);
        $this->legacyDatabase->set_charset('utf8mb4');

        $this->legacyDatabase->query('DROP TEMPORARY TABLE IF EXISTS savings');
        $this->legacyDatabase->query('DROP TEMPORARY TABLE IF EXISTS savings_goals');
        $this->legacyDatabase->query(
            "CREATE TEMPORARY TABLE savings_goals (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                title VARCHAR(100) NOT NULL,
                target_amount DECIMAL(10,2) NULL,
                current_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                status ENUM('active', 'completed') NOT NULL DEFAULT 'active'
            ) ENGINE=InnoDB"
        );
        $this->legacyDatabase->query(
            "CREATE TEMPORARY TABLE savings (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                savings_goal_id INT UNSIGNED NULL,
                goal VARCHAR(100) NOT NULL,
                amount DECIMAL(10,2) NOT NULL,
                date DATE NOT NULL,
                savings_month VARCHAR(7) NOT NULL,
                CHECK (amount > 0)
            ) ENGINE=InnoDB"
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->legacyDatabase)) {
            $this->legacyDatabase->close();
        }

        parent::tearDown();
    }

    public function test_duplicate_goal_titles_remain_separate_and_ledger_reconciles_by_goal_id(): void
    {
        $userId = 4101;
        $firstGoal = $this->createGoal($userId, 'Travel', '1000.00');
        $secondGoal = $this->createGoal($userId, 'Travel', '2000.00');
        $ledger = new \SavingsLedgerService($this->legacyDatabase, $userId);

        $firstEntry = $ledger->addContribution($firstGoal, '', '100.00', '2026-12-19');
        $secondEntry = $ledger->addContribution($secondGoal, '', '200.00', '2026-12-19');

        $this->assertSame('100.00', $this->goalBalance($firstGoal));
        $this->assertSame('200.00', $this->goalBalance($secondGoal));

        $ledger->updateContribution($firstEntry, $secondGoal, '150.00', '2026-12-18');

        $this->assertSame('0.00', $this->goalBalance($firstGoal));
        $this->assertSame('350.00', $this->goalBalance($secondGoal));

        $ledger->deleteContribution($secondEntry);

        $this->assertSame('0.00', $this->goalBalance($firstGoal));
        $this->assertSame('150.00', $this->goalBalance($secondGoal));
    }

    public function test_a_user_cannot_attach_a_contribution_to_another_users_goal(): void
    {
        $foreignGoal = $this->createGoal(4202, 'Private goal', '500.00');
        $ledger = new \SavingsLedgerService($this->legacyDatabase, 4201);

        try {
            $ledger->addContribution($foreignGoal, '', '25.00', '2026-12-19');
            $this->fail('A cross-user goal reference must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The selected savings goal is unavailable.', $exception->getMessage());
        }

        $this->assertSame(0, $this->countSavings(4201));
        $this->assertSame('0.00', $this->goalBalance($foreignGoal));
    }

    public function test_new_goal_with_a_duplicate_title_gets_its_own_stable_id(): void
    {
        $userId = 4301;
        $existingGoal = $this->createGoal($userId, 'Emergency', '1000.00');
        $ledger = new \SavingsLedgerService($this->legacyDatabase, $userId);

        $entryId = $ledger->addContribution(null, 'Emergency', '75.00', '2026-12-19');
        $entry = $this->savingsEntry($entryId);

        $this->assertNotSame($existingGoal, (int) $entry['savings_goal_id']);
        $this->assertSame('0.00', $this->goalBalance($existingGoal));
        $this->assertSame('75.00', $this->goalBalance((int) $entry['savings_goal_id']));
    }

    public function test_failed_cross_user_edit_leaves_the_original_entry_and_balances_unchanged(): void
    {
        $userId = 4401;
        $goal = $this->createGoal($userId, 'School fees', '2000.00');
        $foreignGoal = $this->createGoal(4402, 'Other account', '1000.00');
        $ledger = new \SavingsLedgerService($this->legacyDatabase, $userId);
        $entryId = $ledger->addContribution($goal, '', '300.00', '2026-12-19');

        try {
            $ledger->updateContribution($entryId, $foreignGoal, '250.00', '2026-12-18');
            $this->fail('A cross-user goal reference must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The selected savings goal is unavailable.', $exception->getMessage());
        }

        $entry = $this->savingsEntry($entryId);
        $this->assertSame($goal, (int) $entry['savings_goal_id']);
        $this->assertSame('300.00', $entry['amount']);
        $this->assertSame('300.00', $this->goalBalance($goal));
        $this->assertSame('0.00', $this->goalBalance($foreignGoal));
    }

    private function createGoal(int $userId, string $title, string $target): int
    {
        $statement = $this->legacyDatabase->prepare(
            'INSERT INTO savings_goals (user_id, title, target_amount) VALUES (?, ?, ?)'
        );
        $statement->bind_param('iss', $userId, $title, $target);
        $statement->execute();

        return (int) $this->legacyDatabase->insert_id;
    }

    private function goalBalance(int $goalId): string
    {
        $statement = $this->legacyDatabase->prepare('SELECT current_amount FROM savings_goals WHERE id=?');
        $statement->bind_param('i', $goalId);
        $statement->execute();

        return (string) $statement->get_result()->fetch_assoc()['current_amount'];
    }

    private function savingsEntry(int $entryId): array
    {
        $statement = $this->legacyDatabase->prepare('SELECT * FROM savings WHERE id=?');
        $statement->bind_param('i', $entryId);
        $statement->execute();

        return $statement->get_result()->fetch_assoc();
    }

    private function countSavings(int $userId): int
    {
        $statement = $this->legacyDatabase->prepare('SELECT COUNT(*) AS total FROM savings WHERE user_id=?');
        $statement->bind_param('i', $userId);
        $statement->execute();

        return (int) $statement->get_result()->fetch_assoc()['total'];
    }
}

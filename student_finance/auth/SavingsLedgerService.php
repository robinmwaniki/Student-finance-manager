<?php

final class SavingsLedgerService
{
    private mysqli $connection;
    private int $userId;

    public function __construct(mysqli $connection, int $userId)
    {
        if ($userId <= 0) {
            throw new InvalidArgumentException('A valid account is required.');
        }

        $this->connection = $connection;
        $this->userId = $userId;
    }

    public function addContribution(?int $goalId, string $newGoal, string $amount, string $date): int
    {
        $this->assertValidAmountAndDate($amount, $date);
        $newGoal = trim($newGoal);

        if ($newGoal === '' && ($goalId === null || $goalId <= 0)) {
            throw new InvalidArgumentException('Select a savings goal.');
        }

        if (mb_strlen($newGoal) > 100) {
            throw new InvalidArgumentException('Goal names must be 100 characters or fewer.');
        }

        return $this->transaction(function () use ($goalId, $newGoal, $amount, $date): int {
            $userId = $this->userId;

            if ($newGoal !== '') {
                $createGoal = $this->connection->prepare(
                    'INSERT INTO savings_goals (user_id, title, current_amount) VALUES (?, ?, 0.00)'
                );
                $createGoal->bind_param('is', $userId, $newGoal);
                $createGoal->execute();
                $goalId = (int) $this->connection->insert_id;
                $goalTitle = $newGoal;
            } else {
                $findGoal = $this->connection->prepare(
                    'SELECT id, title FROM savings_goals WHERE id=? AND user_id=? FOR UPDATE'
                );
                $findGoal->bind_param('ii', $goalId, $userId);
                $findGoal->execute();
                $goal = $findGoal->get_result()->fetch_assoc();

                if (! $goal) {
                    throw new RuntimeException('The selected savings goal is unavailable.');
                }

                $goalTitle = $goal['title'];
            }

            $savingsMonth = substr($date, 0, 7);
            $insert = $this->connection->prepare(
                'INSERT INTO savings (user_id, savings_goal_id, goal, amount, date, savings_month)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $insert->bind_param('iissss', $userId, $goalId, $goalTitle, $amount, $date, $savingsMonth);
            $insert->execute();
            $entryId = (int) $this->connection->insert_id;

            $this->reconcileGoal($goalId);

            return $entryId;
        });
    }

    public function updateContribution(int $entryId, int $goalId, string $amount, string $date): void
    {
        $this->assertValidAmountAndDate($amount, $date);

        if ($entryId <= 0 || $goalId <= 0) {
            throw new InvalidArgumentException('Select a valid savings entry and goal.');
        }

        $this->transaction(function () use ($entryId, $goalId, $amount, $date): void {
            $userId = $this->userId;
            $findEntry = $this->connection->prepare(
                'SELECT savings_goal_id FROM savings WHERE id=? AND user_id=? FOR UPDATE'
            );
            $findEntry->bind_param('ii', $entryId, $userId);
            $findEntry->execute();
            $oldEntry = $findEntry->get_result()->fetch_assoc();

            if (! $oldEntry) {
                throw new RuntimeException('The savings entry is unavailable.');
            }

            $findGoal = $this->connection->prepare(
                'SELECT id, title FROM savings_goals WHERE id=? AND user_id=? FOR UPDATE'
            );
            $findGoal->bind_param('ii', $goalId, $userId);
            $findGoal->execute();
            $goal = $findGoal->get_result()->fetch_assoc();

            if (! $goal) {
                throw new RuntimeException('The selected savings goal is unavailable.');
            }

            $goalTitle = $goal['title'];
            $savingsMonth = substr($date, 0, 7);
            $update = $this->connection->prepare(
                'UPDATE savings
                 SET savings_goal_id=?, goal=?, amount=?, date=?, savings_month=?
                 WHERE id=? AND user_id=?'
            );
            $update->bind_param('issssii', $goalId, $goalTitle, $amount, $date, $savingsMonth, $entryId, $userId);
            $update->execute();

            $oldGoalId = (int) ($oldEntry['savings_goal_id'] ?? 0);
            if ($oldGoalId <= 0) {
                throw new RuntimeException('This historical contribution has no unambiguous goal link and requires manual review.');
            }

            foreach (array_unique([$oldGoalId, $goalId]) as $affectedGoalId) {
                $this->reconcileGoal((int) $affectedGoalId);
            }
        });
    }

    public function deleteContribution(int $entryId): void
    {
        if ($entryId <= 0) {
            throw new InvalidArgumentException('Select a valid savings entry.');
        }

        $this->transaction(function () use ($entryId): void {
            $userId = $this->userId;
            $findEntry = $this->connection->prepare(
                'SELECT savings_goal_id FROM savings WHERE id=? AND user_id=? FOR UPDATE'
            );
            $findEntry->bind_param('ii', $entryId, $userId);
            $findEntry->execute();
            $entry = $findEntry->get_result()->fetch_assoc();

            if (! $entry) {
                throw new RuntimeException('The savings entry is unavailable.');
            }

            $delete = $this->connection->prepare('DELETE FROM savings WHERE id=? AND user_id=?');
            $delete->bind_param('ii', $entryId, $userId);
            $delete->execute();
            if ($delete->affected_rows !== 1) {
                throw new RuntimeException('The savings entry could not be deleted.');
            }

            $goalId = (int) ($entry['savings_goal_id'] ?? 0);
            if ($goalId <= 0) {
                throw new RuntimeException('This historical contribution has no unambiguous goal link and requires manual review.');
            }

            $this->reconcileGoal($goalId);
        });
    }

    private function reconcileGoal(int $goalId): void
    {
        $userId = $this->userId;
        $findGoal = $this->connection->prepare(
            'SELECT target_amount, legacy_unlinked_amount
             FROM savings_goals
             WHERE id=? AND user_id=?
             FOR UPDATE'
        );
        $findGoal->bind_param('ii', $goalId, $userId);
        $findGoal->execute();
        $goal = $findGoal->get_result()->fetch_assoc();

        if (! $goal) {
            throw new RuntimeException('The savings goal is unavailable.');
        }

        $sum = $this->connection->prepare(
            'SELECT COALESCE(SUM(amount), 0) AS total
             FROM savings
             WHERE savings_goal_id=? AND user_id=?'
        );
        $sum->bind_param('ii', $goalId, $userId);
        $sum->execute();
        $linkedCents = $this->decimalToCents((string) ($sum->get_result()->fetch_assoc()['total'] ?? '0.00'));
        $legacyCents = $this->decimalToCents((string) $goal['legacy_unlinked_amount']);
        $totalCents = $linkedCents + $legacyCents;

        if ($totalCents > 9999999999) {
            throw new RuntimeException('The reconciled savings balance exceeds the supported database range.');
        }

        $total = $this->formatCents($totalCents);
        $target = $goal['target_amount'];
        $status = $target !== null && $this->decimalToCents((string) $target) > 0
            && $totalCents >= $this->decimalToCents((string) $target)
            ? 'completed'
            : 'active';

        $update = $this->connection->prepare(
            'UPDATE savings_goals SET current_amount=?, status=? WHERE id=? AND user_id=?'
        );
        $update->bind_param('ssii', $total, $status, $goalId, $userId);
        $update->execute();
    }

    private function decimalToCents(string $amount): int
    {
        if (! preg_match('/^\\d{1,10}(?:\\.\\d{1,2})?$/D', $amount)) {
            throw new RuntimeException('A stored savings amount is outside the supported decimal format.');
        }

        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '0');

        return ((int) $whole * 100) + (int) str_pad(substr($fraction, 0, 2), 2, '0');
    }

    private function formatCents(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    private function assertValidAmountAndDate(string $amount, string $date): void
    {
        if (! preg_match('/^(?:0|[1-9][0-9]{0,7})(?:\\.[0-9]{1,2})?$/D', $amount)) {
            throw new InvalidArgumentException('Enter a valid amount.');
        }

        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '0');
        $cents = ((int) $whole * 100) + (int) str_pad(substr($fraction, 0, 2), 2, '0');

        $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($cents <= 0 || ! $parsedDate || $parsedDate->format('Y-m-d') !== $date || $date > date('Y-m-d')) {
            throw new InvalidArgumentException('Enter a positive amount and a valid date.');
        }
    }

    private function transaction(callable $callback)
    {
        $this->connection->begin_transaction();

        try {
            $result = $callback();
            $this->connection->commit();

            return $result;
        } catch (Throwable $exception) {
            $this->connection->rollback();
            throw $exception;
        }
    }
}

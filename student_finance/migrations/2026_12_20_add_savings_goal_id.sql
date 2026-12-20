-- Run once against the legacy finance_manager database after taking a verified backup.
-- Ambiguous duplicate goal titles are intentionally left unlinked for manual review.
-- The legacy savings and savings_goals tables must use InnoDB.

ALTER TABLE savings_goals
    ADD COLUMN legacy_unlinked_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER current_amount;

ALTER TABLE savings
    ADD COLUMN savings_goal_id INT(11) NULL AFTER user_id,
    ADD INDEX idx_savings_user_goal (user_id, savings_goal_id);

-- Backfill only when a user has exactly one goal with the saved title.
UPDATE savings AS s
INNER JOIN (
    SELECT user_id, title, MIN(id) AS goal_id
    FROM savings_goals
    GROUP BY user_id, title
    HAVING COUNT(*) = 1
) AS unique_goals
    ON unique_goals.user_id = s.user_id
   AND unique_goals.title = s.goal
SET s.savings_goal_id = unique_goals.goal_id;

ALTER TABLE savings
    ADD CONSTRAINT fk_savings_goal_id
    FOREIGN KEY (savings_goal_id)
    REFERENCES savings_goals (id)
    ON DELETE SET NULL;

-- Preserve the part of each old balance that cannot be attributed safely
-- to a unique linked contribution (including ambiguous duplicate-title rows).
UPDATE savings_goals AS g
LEFT JOIN (
    SELECT user_id, savings_goal_id, SUM(amount) AS total
    FROM savings
    WHERE savings_goal_id IS NOT NULL
    GROUP BY user_id, savings_goal_id
) AS linked_totals
    ON linked_totals.user_id = g.user_id
   AND linked_totals.savings_goal_id = g.id
SET g.legacy_unlinked_amount = GREATEST(0, g.current_amount - COALESCE(linked_totals.total, 0));

-- Reconcile balances without discarding historical amounts that remain unlinked.
UPDATE savings_goals AS g
LEFT JOIN (
    SELECT user_id, savings_goal_id, SUM(amount) AS total
    FROM savings
    WHERE savings_goal_id IS NOT NULL
    GROUP BY user_id, savings_goal_id
) AS linked_totals
    ON linked_totals.user_id = g.user_id
   AND linked_totals.savings_goal_id = g.id
SET g.current_amount = g.legacy_unlinked_amount + COALESCE(linked_totals.total, 0),
    g.status = CASE
        WHEN g.target_amount IS NOT NULL
         AND g.target_amount > 0
         AND g.legacy_unlinked_amount + COALESCE(linked_totals.total, 0) >= g.target_amount THEN 'completed'
        ELSE 'active'
    END;

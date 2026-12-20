-- Run once against the legacy finance_manager database after taking a verified backup.
-- Ambiguous duplicate goal titles are intentionally left unlinked for manual review.
-- The legacy savings and savings_goals tables must use InnoDB.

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

-- Reconcile only goals with at least one safely linked contribution.
UPDATE savings_goals AS g
INNER JOIN (
    SELECT user_id, savings_goal_id, SUM(amount) AS total
    FROM savings
    WHERE savings_goal_id IS NOT NULL
    GROUP BY user_id, savings_goal_id
) AS linked_totals
    ON linked_totals.user_id = g.user_id
   AND linked_totals.savings_goal_id = g.id
SET g.current_amount = linked_totals.total,
    g.status = CASE
        WHEN g.target_amount IS NOT NULL
         AND g.target_amount > 0
         AND linked_totals.total >= g.target_amount THEN 'completed'
        ELSE 'active'
    END;

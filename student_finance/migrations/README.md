# Legacy savings ledger migration

The PHP/MySQL application needs the additive migration in
`2026_12_20_add_savings_goal_id.sql` before the updated savings page is deployed.

## Apply safely

1. Take a verified backup of the legacy database and test restoring it.
2. Confirm both `savings` and `savings_goals` use InnoDB.
3. Review duplicate goal titles per user. The migration intentionally links only titles that identify exactly one goal for that user; ambiguous historical rows remain unlinked.
4. Run the SQL migration once against a staging copy first, then verify the resulting foreign key and balances.
5. Apply it to the intended local database only after the staging checks pass. This repository change does not run migrations against any live database.

## Post-migration checks

- Every non-null `savings.savings_goal_id` references an existing `savings_goals.id`.
- The linked goal and contribution have the same `user_id`.
- For goals with linked ledger rows, `current_amount` equals the sum of those rows.
- Historical rows with ambiguous duplicate titles remain present with a null goal ID; they are not assigned to an arbitrary goal.
- Their existing balance contribution is preserved in `savings_goals.legacy_unlinked_amount` so later ledger reconciliation does not silently erase historical balances.
- Ambiguous unlinked rows are read-only until manually reconciled; the UI must not edit or delete them by guessing a goal.
- Add, edit, and delete operations are atomic and use the stable goal ID.
- Deleting a contribution uses POST plus a session CSRF token.

The PHP page validates the selected goal against the signed-in user's ID on every write. The database foreign key protects referential integrity; application ownership checks protect cross-user assignment.

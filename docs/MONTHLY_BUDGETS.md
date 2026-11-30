# Monthly budget management

Budgets are owned by the authenticated user and unique by user, category and budget month. The legacy form treats `amount` as the category's spending limit; `limit_amount` remains nullable for compatibility and is not used as a second competing limit.

## Monthly calculations

- The selected month is derived from the budget's date and stored as `YYYY-MM`.
- Spending is calculated from the owner's expense ledger using `transaction_date` within that calendar month and an exact category match.
- Remaining amount is budget minus spent. Negative values indicate overspending.
- Utilization is spent divided by budget. The display may exceed 100% so over-budget use remains visible.
- A category with no expenses has zero spent and 100% remaining. Exact-budget use is 100%; any amount above the budget is over budget.
- Totals are calculated from the categories with budgets, not from unrelated expense categories.

## Copying a month

Copying is an authenticated POST action protected by CSRF and scoped to the current user. The target must be later than the source.

- **Skip existing:** copy only categories that do not already exist in the target month and report skipped categories.
- **Report duplicates:** if any source category already exists in the target month, copy nothing and report the conflicting categories. If there are no conflicts, all source categories are copied.
- **Replace target:** requires an explicit confirmation checkbox and replaces all budgets in the target month with the source month's categories and amounts.

The database uniqueness constraint is the final protection against concurrent duplicate category/month writes. Copy operations run in a transaction.

## Write integrity

- Create requests carry a per-form UUID token; replaying the same submission does not create another budget.
- Updates and deletes require the row's `lock_version`; successful updates increment it, and stale writes return HTTP 409.
- Amounts use PostgreSQL decimal storage and Laravel numeric/decimal validation.
- No financial aggregates are cached.

## Budget threshold alerts

Each budget stores up to five unique integer thresholds from 1% through 500%. The default thresholds are 50%, 80% and 100%. Enter values as a comma-separated list in the budget form (for example, `50,80,100`).

Thresholds are calculated from the owner's expenses with an exact category match and the budget's `YYYY-MM` period. The service uses integer cents for threshold comparisons. Crossing a threshold creates an owner-scoped in-app notification with a stable key based on budget, month and threshold. Repeated writes and scheduled runs do not create duplicate notifications.

Alerts represent the current threshold state. If an expense is edited or deleted and spending falls below a threshold, the corresponding budget alert is removed during reconciliation. If spending crosses it again later, a fresh alert can be created. Deleting a budget removes its related threshold notifications. Alerts are informational and do not block or alter transactions.

The expense create, update and delete workflows reconcile affected budget categories immediately. The scheduled `finance:check-budget-thresholds` command provides a bounded catch-up pass (500 budgets per scheduled run by default, configurable up to 5,000) for imports, recurring writes and other paths. It stores a rotating last-ID cursor so repeated runs progress through budgets beyond the first batch instead of starving later records. The scheduler runs every five minutes; deploys must run Laravel's scheduler as documented by the hosting environment.

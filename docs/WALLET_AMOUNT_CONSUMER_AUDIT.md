# Wallet and financial amount consumer audit

**Issue:** #239  
**Audited branch:** `develop` at the start of this audit  
**Purpose:** document current amount denomination and safety boundaries before enabling non-KES wallets. This is an inventory/characterization change only; it does not enable multi-currency wallets or change posted records.

## 1. Current denomination contract

| Record / field | Current meaning | Wallet effect |
|---|---|---|
| `income.amount` | KES amount credited to the selected/default wallet | Adds KES to that wallet |
| `expenses.amount` | KES-normalized amount debited from the selected/default wallet | Subtracts KES from that wallet |
| `expenses.original_amount` + `original_currency` | User-entered expense amount and ISO currency | Snapshot only; never use directly in wallet sums |
| `expenses.exchange_rate`, `converted_amount`, source/time | Immutable-at-posting conversion evidence; `converted_amount` currently matches KES `amount` | Snapshot only |
| `income.original_amount`, `original_currency`, rate and `converted_amount` | Current income capture is KES-only and stores a 1:1 snapshot | Snapshot only |
| `wallet_transfers.amount` | KES moved between two KES wallets | Debits source and credits destination; not income or expense |
| `budgets.amount` / `limit_amount` | KES monthly category limit | No wallet posting |
| `savings.amount` and savings-goal amounts | Separate KES savings-contribution/goal ledger | No wallet posting in current implementation |

The `Wallet` model rejects non-KES currency on save. The create endpoint assigns KES server-side. Ordinary transfers require two distinct wallets owned by the same user and matching currency codes. These guards are mandatory until Phase 2 is complete.

## 2. Wallet-affecting writers

| Path | File and method | Amount handling / safeguards |
|---|---|---|
| Manual income create | `app/Http/Controllers/IncomeController.php::store` | Validates positive two-decimal amount; resolves wallet through the authenticated user's relation; uses `submission_token` with `firstOrCreate`. Current input is KES. |
| Manual income edit | `IncomeController::update` | User-scoped lookup and optimistic `lock_version`; rewrites the KES 1:1 snapshot alongside edited `amount`. |
| Income model default | `app/Models/Income.php::booted` | If no wallet is supplied, creates/uses the user's KES Main wallet; fills a 1:1 KES snapshot. |
| Manual expense create | `app/Http/Controllers/ExpenseController.php::store` | Resolves a wallet through the authenticated user's relation. Converts supported input currency to KES, stores normalized KES in `amount` and `converted_amount`, and retains input amount/currency/rate/source/time. Uses a submission token for retry safety. |
| Manual expense edit | `ExpenseController::update` | User-scoped lookup and optimistic `lock_version`; edited value is treated as KES and the snapshot is reset to 1:1 KES. |
| Expense model default | `app/Models/Expense.php::booted` | If wallet is absent, creates/uses the user's KES Main wallet; defaults base currency to KES. |
| Receipt / voice / barcode / M-Pesa draft confirmation | `app/Services/ExpenseCaptureService.php::confirm` | Creates an expense only after user confirmation, inside a transaction, with a locked draft and unique draft submission token. The model supplies the default KES wallet; capture amount is currently KES. |
| Signed M-Pesa webhook | `ExpenseCaptureWebhookController::ingest` | Authenticates and deduplicates the event, then creates a draft only. It does not post to a wallet until the user confirms the draft. |
| CSV/XLSX/statement/SMS import | `app/Http/Controllers/TransactionImportController.php::confirm` | Posts confirmed income/expense rows inside a DB transaction with per-row submission tokens. Imported rows are currently interpreted as KES; model hooks assign the default KES wallet. |
| Recurring income/expense | `app/Services/RecurringTransactionProcessor.php::processNextOccurrence` | Locks the schedule, checks its unique period log, and creates the ledger row in the user's default KES wallet. The recurring log and schedule advance share the transaction; retries do not post the same period twice. |
| Legacy PHP/MySQL import | `app/Console/Commands/ImportLegacyFinanceData.php::mapRecord` and `defaultWalletId` | Maps historical income/expense `amount` values and assigns a target user's default KES wallet. Runs against explicitly configured isolated source/target connections; import references and reconciliation protect retries. |
| Offline queue | `public/offline-transactions.js` → `/income` and `/expenses` | IndexedDB stores a local pending payload and original submission token. Sync posts through the same authenticated controllers; server-side ownership check and idempotency are authoritative. No separate wallet write path exists. |
| Wallet transfer | `app/Http/Controllers/WalletController.php::transfer` and `app/Models/WalletTransfer.php::booted` | Transaction with ordered wallet row locks, balance check, same-user/same-currency model invariant and submission-token replay check. A transfer is not an income or expense. |

### Wallet balance formula

`app/Models/Wallet.php::balanceInCents` calculates:

`opening_balance + SUM(income.amount) - SUM(expenses.amount) - SUM(outgoingTransfers.amount) + SUM(incomingTransfers.amount)`

The method converts decimal values to integer minor units before arithmetic. `WalletController::index` loads the same four aggregates in one query and passes them to the model's balance accessor. This is safe only while all four streams are denominated in the wallet currency; currently that currency is always KES.

## 3. Amount readers and aggregates

| Consumer | File / method | Current denomination and classification |
|---|---|---|
| Income list/month total | `IncomeController::index` | `SUM(income.amount)`; KES reporting amount. |
| Expense list/month total | `ExpenseController::index` | `SUM(expenses.amount)`; KES-normalized amount. |
| Wallet overview | `WalletController::index`, `Wallet::balanceInCents` | Wallet-denominated; currently KES only. Includes opening balance, income, expenses and transfers. |
| Dashboard category breakdown / daily and monthly charts / recent activity | `DashboardController::__invoke`, `dailySeries`, `monthlyTotals`, `recentActivity` | Aggregates income, expenses and savings `amount`; currently all are displayed as KES. Budget comparison uses KES expense totals. |
| Budget utilization | `BudgetController::index` | Groups `expenses.amount` by category and compares with `budgets.amount`; both currently KES. |
| Budget threshold notifications | `BudgetThresholdAlertService::reconcileBudget` | Sums user/category/month expense amounts and compares against KES budget thresholds. |
| Spending anomalies | `ExpenseAnomalyService::forMonth` | Category/month expense aggregates and duplicate checks use normalized KES `expenses.amount`. |
| Rule-based recommendations | `FinancialInsightsService::forUser` | Aggregates income, expenses, savings and budgets; assumes a common KES reporting denomination. |
| Reports, CSV, PDF and queued email | `FinancialReportService::build`, `FinancialReportController::csv/pdf/email` | Reads income, expenses, savings and budgets; sums decimal amounts in minor units; output labels are explicitly KES. |
| Savings contribution list / goal balance | `SavingsController::index/store/update/destroy`, `SavingsController::syncGoal`, `SavingsGoalPlanningService` | Separate savings ledger and goal aggregates. Not included in wallet balance. Current UI/goal amounts are KES. |
| Debt principal / repayments | `DebtController::index/store/repay/update`, debt outstanding-balance calculation | Separate debt ledger; principal and repayments are summed independently of wallet income/expense/transfer streams. No wallet posting is created. |
| Household budget contributions | `HouseholdBudgetController::store/contribute`, `HouseholdController::index` | Separate shared-budget limit/contribution domain; contribution totals are not personal wallet postings. |
| Recurring cash-flow projection | `RecurringCashFlowProjectionService::forMonth` | Projects schedule amounts without creating transactions. Uses current KES assumptions and is not a wallet balance or confirmed cash movement. |
| Legacy import reconciliation | `ImportLegacyFinanceData::financialTotalsByUser`, `monthlyCategoryTotals`, `targetIntegritySummary` | Reconciles imported source/target amounts and references; imported legacy financial amounts are treated as KES under the current legacy contract. |

## 4. Separate amount domains (not wallet postings)

- Budgets and household budgets are limits/contributions, not wallet transactions.
- Savings contributions and savings goals are separate records. `SavingsController::syncGoal` derives `current_amount` from contribution rows; no income/expense or wallet row is created.
- Debt principal and repayment records are tracked in the debt domain and do not currently post to wallets. `DebtController::store/repay/update` and the `Debt::outstandingBalanceCents` calculation aggregate principal and repayment amounts independently of wallets; characterization coverage is in `DebtWorkflowTest.php` and `DebtRepaymentTest.php`.
- Household budget limits and contributions are tracked separately from personal wallets. `HouseholdBudgetController::store/contribute` writes the limit/contribution records; `HouseholdController::index` loads contribution sums. These values need an explicit currency model before being included in cross-currency household reporting; coverage is in `HouseholdCollaborationTest.php`.
- Recurring schedules and cash-flow projections are instructions/projections; only the recurring processor writes the eventual income/expense row.
- Expense capture webhooks create reviewable drafts, not financial ledger postings.

These domains still need explicit currency treatment before a future base-currency reporting migration; they must not be silently added to wallet aggregates.

## 5. Transaction, ownership and retry evidence

| Flow | Existing evidence |
|---|---|
| Income / expense create | Authenticated user relations, wallet lookup scoped to the user, submission-token uniqueness and model default-wallet behavior. |
| Income / expense update/delete | User-scoped record lookup and optimistic `lock_version`. |
| Offline sync | `tests/Feature/OfflineTransactionSyncTest.php`: repeated delivery resolves to one record; a duplicate expense retry succeeds even when the rate provider is unavailable; account mismatch is rejected. |
| Recurring | `tests/Feature/RecurringTransactionWorkflowTest.php`: period log uniqueness, schedule row lock, transaction rollback, multi-batch processing and default-wallet assignment. |
| Wallet transfer | `tests/Feature/WalletManagementTest.php`: insufficient-funds rejection, cross-user rejection, idempotent replay, same-currency guard and model invariants. |
| Expense FX snapshot | `tests/Feature/ExpenseCurrencyTest.php` and `MultiCurrencySchemaTest.php`: foreign input is converted to KES, original metadata is preserved, stale-rate acceptance is explicit, and schema backfill does not rewrite historical expense snapshots. |
| Imports | `tests/Feature/TransactionImportTest.php`, `LegacyImportIntegrationTest.php`, `LegacyImportSafetyTest.php`: preview-before-confirmation, validation, owner scoping, mapping, isolated connections and reconciliation. |
| Budgets / savings / reports / insights | `MonthlyBudgetWorkflowTest.php`, `SavingsWorkflowTest.php`, `FinancialReportsTest.php`, `FinancialInsightsServiceTest.php`, `FinancialRecommendationsTest.php`: owner/period scoping, exact decimal handling, idempotency and non-mutation of unrelated records. |

## 6. Gaps and phase-2 blockers

1. **No non-KES wallet support.** Do not remove the model guard or enable wallet currency selection. Existing wallet aggregates assume all postings share one currency.
2. **No explicit wallet-denominated posting field.** A future Phase 2 design must distinguish input amount, wallet amount/currency and reporting/base amount/currency for every income/expense row.
3. **Expense conversion precision — completed in PR #259.** `ExpenseController::store` now retains the submitted amount and provider rate as decimal strings, uses string-based multiplication with half-up cent rounding, and checks the maximum supported amount without converting through binary floats. Boundary tests cover fractional rates and large values. This changes only newly created expenses; posted rows are not revalued.
4. **Import preview uses float aggregation.** `TransactionImportController::show` calculates the preview total with `array_sum` over float-cast amounts. This is presentation-only today but should use integer minor units before extending import to multi-currency data.
5. **Imports and recurring schedules currently assume KES.** The source/import contract and recurring schedule model do not carry separate wallet/base conversion snapshots. Add those before accepting non-KES input on these paths.
6. **Reporting is explicitly KES.** CSV/PDF labels and dashboard/budget/insight aggregations use `amount`; migrate all consumers to a defined reporting/base amount in one coordinated release, not piecemeal.
7. **Savings, debt and household amount domains need a currency decision.** They are not wallet postings today, but cannot be mixed into non-KES reporting totals without a documented denomination and conversion snapshot.
8. **Legacy importer assumes the legacy amounts are KES.** A future source containing non-KES rows needs an explicit source currency mapping and reconciliation exception policy; do not infer currency from values or user location.

## 7. Exit criteria before Phase 2

- Every wallet-affecting writer produces a wallet-currency amount and immutable input-to-wallet snapshot.
- Every report, budget, dashboard, savings insight and export consumes one explicitly selected reporting/base currency amount.
- Same-currency transfers remain atomic; cross-currency transfers use a dedicated conversion-transfer model with two amounts, immutable rate/fee evidence and idempotency.
- Import, recurring, capture and offline paths share one normalized posting contract and one deduplication strategy.
- Characterization/integration tests prove exact wallet balances, retries, concurrency, rounding, user isolation and no mixed-currency aggregates.
- Existing KES totals and wallet balances reconcile exactly before and after rollout.
- Only then may the KES-only wallet guard be reconsidered under a separate reviewed issue/PR.

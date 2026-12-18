# Multi-currency ledger: data model and migration plan

## Status

Design plus additive schema preparation. The application remains KES-ledger-first. The first schema slice adds a KES-default user reporting currency and income FX snapshots while preserving existing KES amount semantics. It does not enable non-KES wallets, foreign-currency income capture, user-editable base currency, cross-currency transfers, or automatic revaluation.

## Current implementation correction (verified on 2026-12-17)

This section supersedes older phase notes below wherever they describe the current runtime as KES-reporting-only, the reporting currency as read-only, or foreign-currency input as unavailable. Those notes document earlier rollout stages and are retained as historical implementation context.

- Wallets remain KES-only. The amount posted to a wallet is the KES-normalized amount; ordinary transfers remain restricted to same-currency wallets.
- Income, expense and savings posting accept supported original/input currencies, convert the entered amount to KES for wallet accounting, and retain original amount/currency plus the input-to-KES rate provenance. This is foreign-currency input capture, not foreign-currency wallet accounting.
- The user can change users.base_currency through the account settings reporting-currency action. The preference change does not rewrite existing transaction snapshots, budget currency snapshots, or recurring schedule snapshots.
- ReportingCurrencySnapshotService accepts a KES wallet amount and a supported reporting currency. For non-KES reporting currencies it captures a KES-to-reporting rate and immutable reporting amount/provenance; it rejects unsupported currencies, missing/invalid rates, and stale rates without explicit acceptance.
- Reporting consumers must aggregate by currency. A numeric total across different base_currency values is invalid even if each row has a valid snapshot.
- Non-KES wallets, cross-currency wallet transfers, and automatic historical revaluation remain disabled.

The remaining issue #178 work is therefore a consumer-completeness and invariant audit: verify every dashboard, budget, savings, report, export, insight, notification, and recurring projection reads the stored reporting snapshot and groups by currency. Do not reopen wallet-currency support as part of this consumer audit.

## Current implementation verified on `develop`

- Wallet creation in `WalletController` assigns `KES`; the wallet migration also defaults `currency` to `KES`.
- Wallet balances are derived from opening balance, income, expenses and same-currency transfers. `Wallet::balanceInCents()` treats every amount assigned to a wallet as an amount in that wallet's currency.
- Wallet transfers reject wallets whose currency codes differ. There is no FX conversion transfer model.
- Income now has original-amount/currency, rate, normalized-amount, rate source/time and base-currency snapshot fields (PR #232). Existing and new KES income remains KES-denominated.
- Expenses accept a supported input currency, convert it to KES, and store the normalized KES value in `amount`, alongside `original_amount`, `original_currency`, `exchange_rate`, `converted_amount`, `exchange_rate_updated_at` and `exchange_rate_source`.
- Existing KES expense creation records a 1:1 snapshot. Existing foreign-currency expense snapshots must not be recalculated during any migration.
- The current FX service uses a public rate endpoint and caches rates; that rate source is not a historical pricing oracle and must not be used to revalue posted records.

The key constraint is that `amount` currently has KES semantics for both reporting and wallet balance calculations because wallets are KES-only. Simply allowing a USD wallet would make existing sums and balances ambiguous or incorrect.

## Target concepts

Keep three currency concepts distinct:

1. **Transaction/input currency** — the currency in which the user originally entered or received the amount.
2. **Wallet currency** — the denomination of the wallet whose balance is affected.
3. **User reporting/base currency** — the denomination used for budgets, dashboards, reports, exports, savings insights and cross-period comparisons.

These currencies may be equal, but the data model must not assume that they always are.

### Transaction FX snapshot

For every posted income or expense, retain an immutable snapshot sufficient to reproduce the posted values:

- original/input amount and ISO-4217 currency;
- amount credited to or debited from the wallet and wallet currency;
- normalized reporting/base amount and base currency;
- the exact conversion rate(s), direction, source and effective timestamp used;
- explicit rounding policy and any conversion fee where applicable.

A single rate field is insufficient when input, wallet and reporting currencies differ. The implementation should either persist each conversion leg or persist an auditable, deterministic conversion chain. Do not derive historical amounts from today's rate.

### Wallet and transfer invariants

- Wallet balance is calculated only from entries denominated in that wallet's currency.
- A user's base currency is independent of wallet currency.
- Same-currency transfers remain one transfer record and do not affect income/expense totals.
- Cross-currency transfers must be an explicit conversion operation recording source debit, destination credit, both currencies, rate, fees, timestamp and idempotency key. It must not be represented as an ordinary same-currency transfer or silently converted.
- Every wallet and transaction remains scoped to its owning user; foreign-key and service-level checks must reject cross-user references.
- No stored mutable balance should be introduced unless a separately reconciled ledger design justifies it.

## Phased implementation plan

### Phase 0 — design and inventory (this document)

- Agree the three currency concepts and the conversion chain.
- Inventory every reader/writer of `amount`: income/expense CRUD, imports, offline sync, recurring processing, wallets/transfers, budgets, savings, dashboard aggregates, reports/PDF/CSV, anomaly signals and recommendations.
- Identify which values are wallet-denominated and which are base-denominated before changing any schema or view.

### Phase 1 — additive schema and compatibility layer

**Initial schema slice (PR #232, merged):**
- Adds `users.base_currency`, defaulting to `KES`; it is not user-editable. PR #233 removes it from mass-assignable attributes so profile updates cannot change it.
- Adds income original amount/currency, rate, normalized amount, rate source/time and base-currency snapshot fields.
- Backfills existing income as a 1:1 KES snapshot while leaving the historical rate timestamp null.
- Adds `base_currency=KES` to income and expenses without modifying existing expense FX metadata.
- Keeps `amount` KES-denominated. Income edits refresh only the new KES snapshot fields.
- Does not enable foreign-currency income, non-KES wallets, or FX transfers.

- Follow-up hardening keeps the base-currency preference read-only until the reporting migration phase is complete.
- Keep the existing `amount` column as a compatibility field with one documented meaning during rollout; do not change its meaning in-place while old consumers remain.
- Add database constraints for valid ISO currency codes, positive conversion rates, required snapshot fields and coherent currency relationships where supported by PostgreSQL.
- Preserve all existing expense FX metadata. For legacy KES rows with no snapshot, backfill a 1:1 KES snapshot without a live FX request. Do not overwrite partially populated or foreign-currency snapshots; quarantine/report inconsistent rows for manual reconciliation.
- Backfill income as KES only where the existing wallet and transaction history prove it is KES. Record the migration provenance; do not fabricate a historical FX timestamp.

### Phase 2 — wallet-currency ledger semantics

- Introduce wallet currency selection only after all balance-affecting writes can produce wallet-denominated entries.
- Ensure transaction input amounts are converted to wallet currency before changing wallet balances.
- Keep reporting/base-currency amounts separate and use them for budgets, dashboards and reports.
- Update imports, recurring transactions and offline sync to preserve the same snapshot contract.

### Phase 3 — explicit FX transfers

- Add a dedicated conversion-transfer model/workflow with source and destination amounts, currency pair, immutable rate/fee snapshot, idempotency and atomic locking.
- Keep ordinary transfers restricted to matching wallet currencies.
- Test concurrent retries, insufficient funds, rounding, reversals and cross-user isolation.

### Phase 4 — reporting migration and release

- Migrate every report, export, insight and budget calculation to the selected base-currency amount.
- Add explicit currency labels and prevent aggregation of unlike currencies.
- Roll out behind a feature flag or staged account cohort; retain a rollback path that does not rewrite posted history.

## Backfill and reconciliation rules

1. Take and verify a database backup before any production migration.
2. Never call the FX provider while backfilling.
3. Never change the original amount, original currency, rate, source or timestamp of an existing populated expense snapshot.
4. Reconcile row counts and per-user totals before and after every backfill.
5. Compare each user's KES ledger totals and wallet balances exactly to the pre-migration values.
6. Treat missing, malformed or contradictory FX metadata as a reconciliation exception; do not guess a rate.
7. Keep migration batches bounded and restartable. Do not delete or rewrite source records.

## Required test matrix before enabling non-KES wallets

- KES-only legacy users and empty accounts;
- existing foreign-currency expenses with fresh and stale accepted rates;
- income and expenses where input, wallet and base currencies are all equal;
- input currency different from wallet currency;
- wallet currency different from user base currency;
- same-currency transfers and explicit FX conversion transfers;
- rounding at half-cent boundaries, large values and supported decimal precision;
- imports, duplicate submission tokens, offline retries and recurring schedules;
- budget thresholds, savings, dashboards, PDF/CSV exports and anomaly/recommendation calculations;
- user isolation, invalid currency codes, unavailable/stale rates and provider timeouts;
- backup/restore, partial migration failure and rollback.

## Release guardrails

- KES remains the default and existing KES totals must not change.
- Do not enable non-KES wallets until wallet balances, budgets and all reporting consumers are currency-safe.
- Do not silently revalue posted transactions when rates change.
- Do not allow mixed-currency sums without an explicit conversion into one reporting currency.
- Manual rates, if ever supported, must be visibly labelled and stored as immutable user-confirmed snapshots.
- This feature does not imply M-PESA or bank account synchronization.


### Currency assignment guardrail

The base-currency column is a schema-preparation field only. It remains KES by default and is deliberately excluded from `User::$fillable`; profile/account mass assignment must never change it. Enabling base-currency selection requires a separate, end-to-end reporting migration and explicit user-facing validation.


### KES-only wallet write guard (PR #235)

Until Phase 2 has converted every wallet-affecting write and balance/reporting consumer to explicit wallet-denominated amounts, the `Wallet` model rejects persistence of any currency other than KES. This guard applies to both creation and updates, including internal or force-filled writes; the wallet creation endpoint also continues to assign KES server-side and does not accept a client-selected currency.

This is intentionally stricter than the same-currency transfer check: a wallet in another currency cannot safely participate in current balance aggregates. Remove the guard only as part of the complete Phase 2 implementation, with conversion snapshots, wallet-denominated postings, reporting separation, and the required integration test matrix in place.


### Wallet-transfer model invariants (PR #238)

The `WalletTransfer` model now validates every persisted transfer: source and destination must be distinct existing wallets, both wallets must belong to the transfer's `user_id`, and their currency codes must match. This protects direct model writes and future internal jobs in addition to the authenticated controller's user-scoped wallet lookup.

The model guard complements—not replaces—the controller's database transaction, ordered wallet row locks, idempotency-token handling, and database foreign keys. Cross-currency transfers remain disabled until the explicit conversion-transfer workflow in Phase 3 is implemented.


## Phase 0 source-level amount audit (issue #239)

The source-level inventory, current KES denomination contract, wallet-affecting writer matrix, reporting consumer matrix, retry/ownership evidence, and blockers for Phase 2 are maintained in [`WALLET_AMOUNT_CONSUMER_AUDIT.md`](WALLET_AMOUNT_CONSUMER_AUDIT.md). The audit confirms that `income.amount`, normalized `expenses.amount`, and ordinary wallet transfers are KES-denominated today; non-KES wallets remain blocked. The audit also records two precision hardening tasks (expense FX conversion and import-preview aggregation) that must be completed before enabling multi-currency ledger writes. No schema or existing financial records are changed by the audit.


## Reference-rate adapter (issue #243)

The currency-conversion experience now uses Frankfurter v2 reference rates, including KES coverage from the Central Bank of Kenya provider. The current provider contract, observation/retrieval timestamps, cache policy, outage fallback, manual conversion boundary and decimal-string arithmetic are documented in CURRENCY_REFERENCE_RATES.md.

This remains a display/conversion capability only. Expenses continue to post normalized KES amounts with immutable original amount/currency and rate metadata. KES-only wallet creation and same-currency transfer guards remain enforced. No historical transaction is recalculated when a new reference rate arrives.

Issue #178 is complete for supported foreign-currency transaction input, immutable original/reporting snapshots, user-selected reporting currency, currency-partitioned consumers, and safe KES-only wallet/transfer invariants. Non-KES wallet balances and explicit FX transfers remain intentionally disabled; treat those as a separate future feature with its own scoped issue and migration plan. Do not remove the KES guards as part of the rate-provider work.


## Immutable reporting snapshot contract (issue #287)

The additive reporting snapshot columns are now prepared on income, expenses and savings:

- `reporting_amount` — the amount used by future reporting consumers.
- `base_currency` — the immutable ISO-4217 reporting currency for that transaction.
- `reporting_exchange_rate`, `reporting_exchange_rate_date`, `reporting_exchange_rate_updated_at`, `reporting_exchange_rate_retrieved_at` and `reporting_exchange_rate_source` — provenance for the wallet-to-reporting conversion leg.

The existing `amount` field remains the KES wallet-ledger amount. Existing original/input-currency FX metadata continues to describe the input-to-KES posting conversion and is not repurposed.

For this first rollout, the reporting snapshot service permits only KES wallet amounts and KES reporting currency. New KES-normalized postings receive a 1:1 reporting snapshot; existing rows are backfilled from their unchanged `amount` value. Legacy backfill timestamps remain null because no historical observation or retrieval event is known. Decimal string arithmetic is used for snapshot amounts.

Non-KES reporting is explicitly rejected by the service until dashboard, insight, budget, report and export consumers are migrated and a separate reporting-rate consent flow is implemented. The account preference remains read-only and KES-default. This prevents a partially enabled preference from silently producing mixed-currency aggregates. The subsequent consumer migrations must use `reporting_amount` and `base_currency`, not the wallet `amount` or original input amount.


## Dashboard and insight consumer migration (issue #288)

Dashboard monthly totals, daily chart series, category breakdowns, recent activity, financial insights and expense anomaly checks now read `reporting_amount` and filter by the transaction's `base_currency` matching the user's reporting currency. Unlike currencies are never included in the same aggregate.

Recurring schedules now have an immutable `base_currency` snapshot. Existing schedules are backfilled as KES, new schedules snapshot the user's current reporting currency, and updates cannot silently change the schedule currency. Projections include only schedules matching the user's reporting currency; processing copies the schedule currency onto generated ledger entries. Non-KES schedules remain blocked until wallet conversion and reporting consumers support them.

Budgets are still KES-only in this stage. Dashboard budget totals, alerts and budget-based recommendations are deliberately withheld for a non-KES reporting preference rather than comparing KES limits with another currency. Issue #289 adds budget currency snapshots and migrates those comparisons. The account preference remains read-only and KES-default.


## Budget currency snapshot migration (issue #289)

Budgets now store an immutable `base_currency` snapshot. Existing budgets remain KES with their original numeric limits unchanged. New budgets snapshot the user's current reporting currency; edits preserve the existing snapshot, and month-copy operations preserve each source budget's currency.

The monthly uniqueness key now includes currency, allowing the same category/month to have separate limits in different currencies. The rollback migration refuses to restore the older uniqueness key if doing so would collide across currencies.

Budget spending is aggregated from `expenses.reporting_amount` grouped by both `base_currency` and category. Budget totals are presented separately per currency; unlike currencies are never summed. Dashboard budget cards, alerts, insight recommendations and threshold notifications compare only matching currency snapshots. Notification messages display the budget's own currency. A preference change does not relabel an existing budget; new budgets use the new preference.

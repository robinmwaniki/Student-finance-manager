# Capacity engineering plan

## Status and claim boundary

This document is an initial architecture audit and a reproducible test plan for issue #71. It is **not** evidence that the application currently supports one million concurrent users. No production-scale load test has been run and no expensive infrastructure is provisioned by this plan.

The target must be treated as a capacity objective to validate progressively. A browser holding an authenticated session, a user actively making requests, and a request in flight are different quantities:

- **Connected session:** a client has a valid session but may be idle.
- **Active user:** a client generates application work during a defined time window.
- **In-flight request:** a request is currently consuming web, database or downstream resources.
- **Throughput:** completed requests per second (RPS), measured separately from sessions.

## Initial repository audit

The following observations are based on the current `develop` source and deployment configuration:

| Area | Current implementation | Capacity implication |
| --- | --- | --- |
| Runtime | One container runs Nginx and PHP-FPM under Supervisor. | Horizontal web replicas are possible, but each replica has a tightly bounded PHP worker pool. |
| PHP-FPM | `pm = ondemand`, `pm.max_children = 2`, `pm.max_requests = 500`. | A single container can execute at most two PHP requests concurrently. This is a safe small-staging setting, not a production capacity setting. Raising it requires memory/CPU measurements. |
| Sessions | Session driver defaults to `file`; encryption is enabled. | File sessions are local to one container and are not suitable for multiple independent web replicas without sticky routing or a shared session store. Prefer shared Redis or database sessions after measuring and testing. |
| Cache | Cache store defaults to `file`. Redis store is configured. | Local file cache does not provide shared cache/locks across replicas. Use shared Redis for distributed locks, rate limits and shared cache where justified. |
| Queue | Queue defaults to `database`; Redis connection is configured. | Database-backed jobs can add contention to the primary database. Any async workload requires independently sized workers, bounded concurrency and queue-lag monitoring. |
| Database | PostgreSQL is the application database; no pooler is configured in the repository. | Connection budgets must be explicit before adding web replicas and workers. Evaluate managed pooling/PgBouncer and verify transaction/session-mode compatibility. |
| Recurring processing | The default scheduled command scans due users in bounded keyset batches and processes inline. An explicit `--async` option dispatches one job per due user to the `recurring` queue. Each job has 3 attempts, a 60-second timeout and 30/120/300-second backoff; each schedule catches up at most 366 occurrences per invocation. | Async dispatch is not enabled by the scheduler. A dedicated worker must consume `recurring`; without one, keep inline mode. Row locks and unique period keys protect financial writes on retries, while queue depth/age and job failures need monitoring. |
| Staging | The documented free Render Blueprint has ephemeral local files, no persistent disk, no dedicated worker or cron, and an expiring free database. | It is useful for functional checks only, not representative capacity testing or durable migration rehearsal. |

These are source-level findings, not measured bottleneck claims. See `Dockerfile`, `docker/php/zz-pool.conf`, `config/session.php`, `config/cache.php`, `config/queue.php`, `routes/console.php`, `app/Console/Commands/ProcessRecurringTransactions.php` and `docs/RENDER-STAGING.md`.

## Recurring processing rollout status

The recurring command now has two execution modes:

- **Inline (default):** the scheduler invokes `finance:process-recurring` without extra flags. It scans due users in bounded keyset batches and calls the processor directly. This remains the safe default for deployments without a queue worker.
- **Queued (opt-in):** an operator may invoke `finance:process-recurring --async`. The command dispatches one `ProcessRecurringTransactionsForUser` job per due user to the `recurring` queue. The job is retryable (3 attempts, 60-second timeout, 30/120/300-second backoff). A worker must explicitly consume that queue (for example, `php artisan queue:work --queue=recurring`).

The processor retains per-schedule row locking, transaction boundaries and unique period keys. Repeated delivery is covered by an idempotency regression test. The command emits structured start/completion events and low-cardinality run metrics; the worker emits a permanent-failure event without user identifiers.

**Rollout gate:** do not pass `--async` until a dedicated worker is deployed, monitored and sized against the PostgreSQL connection budget. The current free staging Blueprint does not provision that worker. Before production use, add queue-depth/oldest-job-age, job throughput, retry/failure and worker saturation monitoring, then validate worker restarts and backlog recovery with synthetic staging accounts. No queue throughput or capacity claim has yet been measured.

## Workload model

Do not convert one million sessions directly into one million RPS. Define the workload before selecting infrastructure.

Use this model for the initial planning exercise:

```text
peak_RPS = concurrent_sessions
           * active_fraction
           * requests_per_active_user_per_minute
           / 60
```

Illustrative arithmetic only (not measured product behavior):

| Concurrent sessions | Active fraction | Requests / active user / minute | Implied average RPS |
| ---: | ---: | ---: | ---: |
| 1,000,000 | 1% | 1 | ~167 |
| 1,000,000 | 5% | 1 | ~833 |
| 1,000,000 | 10% | 1 | ~1,667 |

These averages do not account for bursts, retries, long-running reports, mobile reconnect storms, background jobs or geographic latency. The workload owner must confirm realistic activity rates and read/write mix before any capacity claim is made.

For each run, record:
- Connected sessions and active virtual users separately.
- RPS offered and completed, by route/workload.
- Read/write mix, transaction size, payload size and test data cardinality.
- p50/p95/p99 latency, timeout rate, HTTP 4xx/5xx rate and retry rate.
- PHP-FPM active/idle workers, CPU, memory and container restarts.
- PostgreSQL active/idle connections, pool wait time, query latency, locks, slow queries, CPU, memory and I/O.
- Cache hit/miss rate, Redis memory/CPU/latency and connection count.
- Queue depth, oldest-job age, job throughput, retries and failures.
- Regional latency and burst/reconnect behavior.

## Progressive validation strategy

Run tests only against isolated staging infrastructure with synthetic users and synthetic financial records. Start small and increase load only when the prior stage is stable.

1. **Baseline:** 10, 25 and 50 active users; validate functional correctness and collect a baseline profile.
2. **Service envelope:** 100, 250 and 500 active users; identify first saturation points and verify graceful overload behavior.
3. **Scale-out:** 1,000, 2,500 and 5,000 active users across multiple web replicas and independent queue workers.
4. **Large-scale progression:** increase in controlled steps (for example 10k, 25k, 50k and above) only after database, cache, worker and network budgets are validated.
5. **Session-heavy test:** separately test large numbers of mostly idle authenticated sessions; do not represent this as active-request capacity.
6. **Failure tests:** kill a web replica, restart Redis, pause workers, induce bounded database-pool exhaustion and introduce queue backlog. Verify recovery without duplicate financial writes.

The one-million-session objective may require a distributed load generator and infrastructure beyond free-tier budgets. If the largest safely affordable test is below the target, report the tested maximum and the evidence gap. Do not extrapolate linearly across database, network or queue saturation boundaries.

## Workload scenarios

The load suite should model realistic user journeys rather than repeatedly calling a single health endpoint:

- Login/session refresh and authenticated dashboard reads.
- Transaction creation with unique idempotency keys and retry injection.
- Wallet balance reads and transfers, including concurrent transfers.
- Budget, savings and debt reads/writes.
- Reports and exports with bounded date ranges and larger data sets.
- Recurring schedule processing and reminder generation under backlog.
- Offline-sync batch submission and duplicate/retry behavior.

Use deterministic synthetic accounts and data. Never use real user financial data, credentials, emails or production database snapshots in load tests.

## Multi-instance deployment preflight

Run `php artisan finance:deployment-readiness` before deploying more than one web instance. The command reports whether the configured session, cache/lock and queue drivers are shared-store candidates. Use `--strict` in a deployment gate to return a non-zero exit code when file/array sessions, file/array cache, or sync/null queues are configured.

The check is intentionally configuration-only. A `READY` result does **not** prove that Redis or the database is reachable, that session/cache tables exist, that queue workers are running, or that connection limits and failover are safe. Those require environment-specific integration and multi-instance tests. Keep local file/array stores for single-instance local development where appropriate; do not change production drivers without provisioning and validating the corresponding shared service.

## Database connection budget preflight

Before adding web replicas or queue workers, run the connection estimate with values verified for the target deployment:

```bash
php artisan finance:database-connection-budget \
  --web-replicas=3 \
  --php-workers=4 \
  --queue-workers=2 \
  --headroom=6 \
  --db-limit=25 \
  --strict
```

The estimate is:

```text
(web replicas × PHP-FPM workers per replica)
+ queue workers
+ operational headroom
```

Each PHP-FPM worker and queue worker is conservatively budgeted as one possible active database connection. The limit must be the verified connection budget available to this application, not an assumed provider-wide maximum. Reserve headroom for schedulers, migrations, administrative access and other known clients; account separately for any other services sharing the database.

Use `--strict` in a deployment gate. It fails when the database/pooler limit is omitted or the estimate exceeds that limit. The command is an arithmetic preflight only: it does not inspect the live database, discover the provider's actual limit, model persistent connections or PgBouncer transaction pooling, or prove that the configured PHP/queue worker counts match the deployed processes. Validate pooler mode and server-side pool limits with the hosting provider, then compare this estimate with observed peak connections under isolated synthetic staging load.

## Architecture changes to evaluate (not yet enabled)

1. **Shared session/cache/locks:** use a managed Redis deployment or compatible shared store; validate encryption, TTLs, failover, lock expiry and behavior during Redis outages.
2. **PHP-FPM sizing:** measure memory per worker and CPU saturation, then derive `pm.max_children` from the container memory budget. Do not choose a large value by guesswork.
3. **Database connection budget:** calculate maximum connections as (web replicas × workers per replica) + (queue workers × DB concurrency) + scheduler/admin headroom. Keep this below the database limit with reserved operational capacity. Evaluate PgBouncer/managed pooling.
4. **Queue isolation:** move expensive reports, notifications, imports and scheduled processing to bounded queues where appropriate. Use separate queues/priorities for latency-sensitive and batch work. Define retries, timeouts, backoff, dead-letter/failed-job handling and idempotency.
5. **Recurring work:** replace potentially long sequential catch-up with bounded, resumable batches or jobs. Preserve the unique period key and row-lock/database uniqueness invariants so retries cannot create duplicate financial records.
6. **Database performance:** inspect query plans using representative synthetic data. Add indexes only when supported by query plans and workload evidence; verify write overhead and migration safety.
7. **Observability:** expose low-cardinality metrics for request latency/status, DB pool wait, query duration, queue lag, worker saturation and Redis health. Keep user IDs, emails, transaction payloads and secrets out of metric labels and logs.
8. **Overload protection:** define request timeouts, rate limits, bounded queues, retry budgets and graceful 429/503 behavior. Avoid retry storms and unbounded work accumulation.

## Provisional acceptance gates

The following are proposed gates to agree before formal capacity sign-off; they are not current guarantees:

- No duplicate or lost financial writes under concurrent requests, retries and worker restarts.
- No cross-user data exposure under concurrent access and cache/session reuse.
- Stable p95/p99 latency and error rates at each declared test level, with numeric SLOs agreed before the run.
- Database connections and queue concurrency remain within documented budgets.
- A single web/worker/cache failure does not corrupt financial state; recovery time and any accepted degradation are recorded.
- Results include test scripts, generator configuration, synthetic dataset recipe, infrastructure sizing, cost estimate, raw metrics and limitations.

## Cost and safety controls

- Do not provision paid production infrastructure as part of issue #71 without a separate budget and explicit approval.
- Use disposable staging resources and synthetic data; apply spend limits and tear down test-only resources after the run.
- Do not run load tests against production or shared development databases.
- Do not claim one million concurrent active users until a repeatable test has demonstrated the agreed workload at that scale.
- Keep a rollback plan for each infrastructure/configuration change.

## Next engineering sequence

1. Agree the workload activity profile, read/write mix, latency SLOs, target region(s) and maximum test budget.
2. Add a reproducible load-test harness and synthetic data generator.
3. Add baseline metrics and capture a low-load profile.
4. Fix measured bottlenecks in isolated, issue-sized changes.
5. Repeat staged tests and publish evidence after each material change.


## Database query-plan audit (read-only)

The repository audit identifies the following high-traffic query families. This is a source-level inventory, not a measured query-plan result. Do not add indexes solely from this table; first capture plans and timings against representative synthetic staging data.

| Query family | Query shape in application | Existing index coverage from migrations | Evidence still required |
| --- | --- | --- | --- |
| Dashboard monthly income/expense/savings | Per-user date range, grouped by calendar month, summed by amount | `(user_id, transaction_date)` on each transaction table | Rows scanned vs returned, buffer reads, execution time at realistic history cardinality |
| Dashboard daily chart series | Per-user date range, grouped by day | `(user_id, transaction_date)` on each transaction table | Whether the date-range index is selected and whether aggregation dominates |
| Dashboard expense categories | Per-user expense date range, grouped by category | `(user_id, transaction_date)` and `(user_id, category)` | Whether either index helps the date-range/grouping shape; compare buffers and sort/hash aggregate cost |
| Dashboard monthly budgets | Per-user budget-month range, grouped by month | `(user_id, budget_month)` | Rows scanned, aggregate cost and realistic number of monthly categories |
| Expense/income history | Per-user transaction-date range, ordered newest first, paginated | `(user_id, transaction_date)` | Page query and paginator count query separately; inspect tie-break sorting and deep-page behavior |
| Wallet transaction history | Per-user wallet/date filters and transfer-date ordering | Wallet/date indexes and `(user_id, transfer_date)` | Verify actual relation queries and wallet-count subqueries under realistic wallet/ledger sizes |
| Recurring schedule scan | Active due schedules ordered and processed in bounded keyset batches | `(user_id, active, next_due)` plus recurring processing indexes/constraints | Inspect the exact due-schedule query, keyset continuation, lock wait and rows visited per batch |

### Capturing plans safely

Use a disposable or isolated staging database restored from schema plus generated synthetic records. Do not run load tests, write workloads, or destructive operations against production or a shared environment. Use the same PostgreSQL major version and materially similar schema/index definitions as the target deployment.

1. Record the application commit SHA, PostgreSQL version, migration status, table row counts, data-generation profile and relevant database settings.
2. Obtain the exact SQL and bound values from the application query log in staging. Redact credentials and all personal/financial values from captured artifacts.
3. Run plain `EXPLAIN (FORMAT JSON, COSTS, VERBOSE)` first. This plans the query without executing it.
4. Only run `EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)` on bounded, read-only SELECT statements in isolated staging after confirming the query cannot invoke side effects and the dataset is synthetic. Record warm-cache and cold-cache context; do not compare unlike runs.
5. Capture both the page query and paginator count query. For aggregate dashboards, capture each aggregate independently.
6. Repeat each plan at small, representative and larger synthetic cardinalities. Record planning time, execution time (when ANALYZE is used), estimated vs actual rows, node type, index conditions, rows removed by filter, shared buffer hits/reads, sort method and temporary I/O.
7. Change one index or query shape at a time in a feature branch. Compare before/after plans and timings, run the full Laravel/PostgreSQL test suite, and check write overhead and index storage before proposing the migration.

### Plan interpretation and acceptance

- A sequential scan is not automatically a defect. It can be optimal for small tables or queries returning a large fraction of rows.
- Investigate large estimate/actual row-count divergence, unexpectedly high rows removed by filter, repeated large sorts, temporary-file spills, excessive heap fetches, and high buffer reads relative to returned rows.
- Prefer indexes matching actual equality predicates, range predicates and ordering. Avoid speculative overlapping indexes; every index adds write amplification, storage and maintenance cost.
- Preserve tenant isolation: every user-facing financial query must remain scoped to the authenticated user's records. Any query rewrite must retain ownership constraints and financial transaction semantics.
- Do not claim a query is optimized until the before/after plans and representative measurements are attached to the PR or a sanitized capacity report.
- No production EXPLAIN ANALYZE, migration, index creation, or load test is authorized by this guide.

The first implementation audit found the dashboard already uses grouped database aggregates rather than hydrating every transaction, and the transaction tables have per-user/date indexes. The expense category breakdown and the pagination/count paths are candidates to measure, not proven bottlenecks. Actual query-plan evidence remains an open acceptance item for issue #71.

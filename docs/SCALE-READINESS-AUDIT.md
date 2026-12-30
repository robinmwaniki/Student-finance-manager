# Scale-readiness audit and capacity plan

## Status

This is a source-code and configuration audit, not a load-test result. The target in issue #71 is **up to 1,000,000 concurrently connected/active sessions**. The application has not demonstrated that capacity. Connected sessions, active users, requests per second (RPS), and concurrent in-flight requests are different measurements.

## Workload definition required

Before capacity claims, record:

- Concurrent authenticated sessions and session lifetime.
- Active request rate per user, peak RPS and in-flight request concurrency.
- Read/write and endpoint mix, payload sizes, request duration and burst patterns.
- Login bursts, scheduled jobs, queue throughput and external-provider traffic.
- Geographic distribution, availability target, and p50/p95/p99 latency and error objectives.

Publish the maximum tested values, test-generator capacity, topology and cost. Do not extrapolate a million-session result from a small test without explicit limits.

## Current source findings

### 1. Shared application state: Redis backends are configurable, not yet validated across instances

- `config/cache.php` exposes a Redis store; `config/session.php` supports the Redis session driver; `config/queue.php` exposes a Redis queue connection.
- `config/database.php` defines separate Redis connections for default, cache, session and queue logical databases. Cache/session/queue connections intentionally use host/port/credentials and their own DB numbers; `REDIS_URL` is applied only to the default connection so it cannot silently collapse the logical DB separation.
- The PHP Redis extension is installed in the application image.
- Local defaults remain file sessions, file cache and database queues; Redis is opt-in.
- The k6 script now refuses to run unless `CONFIRM_STAGING=true` is explicitly set.

**CI evidence:** the Redis integration suite runs against an ephemeral Redis 7 service in GitHub Actions. It verifies shared cache values, locks and rate-limit counters through independently resolved managers; session reads through separately created session managers; and shared queue transport keys. Separate PHP CLI processes verify Redis-backed session continuity, distributed-lock exclusion, shared rate-limit counters and queue transport-list visibility. The queue-worker lifecycle feature tests exercise independent `queue:work redis --once` processes, successful acknowledgement, transient retry, worker termination/recovery after `retry_after`, terminal failure persistence in PostgreSQL `failed_jobs`, finite backlog drain, and idempotent synthetic effects after redelivery. The Docker integration test then starts two independent PHP-FPM/Nginx containers with separate filesystems and a shared Redis session store. It verifies login on container A, authenticated session continuity through container B, private/no-store response headers, and anonymous rejection. The same integration harness concurrently submits income and expense writes through both containers using the same user-scoped UUID token; it verifies one persisted row, a consistent record ID, and protection against conflicting replays. These checks run with ephemeral PostgreSQL 18 and Redis 7 services and synthetic data only.

**Remaining risk:** these are correctness and process-isolation tests, not throughput or capacity measurements. Redis outage/failover recovery, production connection budgets, fleet-wide telemetry/alerts, sustained queue throughput, representative query plans and staged distributed load measurements remain unproven. Do not switch a shared environment solely because the configuration and integration tests exist.

### 2. Container and process topology remains a bottleneck

- `docker/php/zz-pool.conf` uses `pm = ondemand` and `pm.max_children = 2`.
- The Docker image runs PHP-FPM and Nginx in one container under Supervisor.

**Impact:** two PHP-FPM workers constrain a single container. Raising the limit without measuring per-worker memory, CPU and database connections can cause resource exhaustion. Prefer separately scalable stateless web instances, queue workers and scheduler processes behind a load balancer, with explicit connection budgets.

### 3. Dashboard aggregation has been partially optimised

- Daily income, expense and savings chart series are aggregated in SQL rather than hydrating every matching transaction row into PHP.
- PR #142 replaced the repeated per-month income, expense, savings and budget SUM queries for the current, previous and three forecast months with **four grouped aggregate queries**. A regression test asserts this bounded query count.
- This is a query-count improvement, not a measured throughput or latency result. It does not establish an optimal query plan under representative production-scale data.
- Monetary aggregation and presentation paths still require a broader decimal-safety review; do not assume SQL aggregation alone proves financial correctness.

**Next:** inspect representative query plans with `EXPLAIN (ANALYZE, BUFFERS)`, verify composite indexes against real query predicates, review unbounded lists and keep money calculations decimal-safe. Any derived dashboard cache must be user-scoped and have explicit invalidation or a short bounded TTL.

### 4. External data endpoints need bounded work

- `MarketInformationService` calls third-party APIs synchronously for market/news/weather/nearby data, with timeouts and cache/stale fallback in some methods.
- The dashboard's `dailyQuote()` is generated locally and does not call those providers.

**Impact:** external calls must not block critical financial writes. Refreshes should use scheduled or queued work with bounded concurrency, provider rate limits and stale-data behavior.

### 5. Request diagnostics exist; fleet-wide observability remains incomplete

- Middleware returns `X-Request-ID` and `X-Response-Time-Ms` response headers.
- Requests slower than `PERFORMANCE_SLOW_REQUEST_THRESHOLD_MS` (default 1,000 ms) emit structured warnings containing route name, method, status, elapsed time and peak memory. Request bodies, query strings, raw paths and financial payloads are excluded.
- Several authentication and API routes have Laravel throttles.

**Remaining risk:** slow-request warnings and correlation IDs are useful diagnostics, not fleet-wide metrics, distributed tracing or alerting. DB query timing, queue depth/age, worker saturation, cache hit/miss, CPU/memory and multi-instance limiter behavior still need measured staging coverage.

### 6. PostgreSQL connection topology is not production-sized

The application uses standard PostgreSQL host/port settings. No measured PgBouncer/managed-pooler topology, total connection budget, read/write split or representative query-plan baseline has been validated. See [PostgreSQL connection pooling and capacity budgets](POSTGRESQL-CONNECTION-POOLING.md) for the connection-budget formula, PgBouncer client/server limit distinctions, transaction-pooling compatibility checks and staging validation procedure.

**Impact:** web and worker concurrency must be bounded by PostgreSQL capacity. The guide is a planning artifact only; no pooler is provisioned and no staging/production connection limit is changed.

## Delivery sequence

1. Instrument fleet-wide request latency/errors, DB query timing, queue depth/age, worker saturation and cache hit/miss with privacy-safe retention; retain correlation IDs for diagnosis.
2. Establish repeatable synthetic workloads for login, dashboard, income/expense creation, wallet transfers, reports and recurring jobs.
3. Review high-cost queries, N+1 behavior, pagination, decimal-safe calculations and indexes using representative staging data.
4. Add Redis interruption/failover and recovery tests across the multi-container deployment; verify predictable failure behavior, session recovery and no duplicate financial writes after reconnection.
5. Separate web, queue workers and scheduler; set bounded concurrency and retry policies.
6. Introduce a PostgreSQL pooler and documented connection budgets; verify backup/restore.
7. Progressively test 100, 1,000, 10,000, 100,000 and the largest safely affordable session levels. Capture p50/p95/p99, RPS, error rate, CPU/memory, DB connections/query latency and queue lag.
8. Exercise overload, queue backlog, provider timeout, worker restart, Redis loss and recovery without duplicate writes.
9. Publish tested topology, instance sizes/counts, database/cache tiers, test-generator limits, cost and remaining gap to the one-million target.

## Guardrails

- Never claim one million concurrent users without reproducible evidence.
- Use synthetic accounts and data only; keep real financial data out of fixtures and telemetry.
- Never cache authenticated financial responses in a shared cache without user-scoped keys and a privacy review.
- Use idempotency keys and database constraints for retryable financial writes.
- Do not raise PHP-FPM or worker concurrency without memory and DB connection budgets.
- Do not provision paid infrastructure or run expensive load tests without explicit cost approval.
- Free-tier hosting is not evidence of million-session capacity.

## Remaining implementation slices

- Test Redis outage/failover and recovery across independent app containers.
- Add fleet-wide metrics/alerts and a repeatable staged baseline.
- Measure PostgreSQL query plans and validate the documented connection-pool budget with a real staging topology.
- Run progressively larger isolated-staging tests and publish results/costs.


## CI evidence update — 2026-12-29

The post-merge Laravel CI run for PR #404 (run `52316185857`, merge commit `e31685c39fc13e78e20efe9c368d6c82d7d71c49`) and the subsequent documentation PR #406 checks confirm the following bounded correctness results:

- Two independent PHP-FPM/Nginx containers can share authenticated Redis-backed sessions: login on container A remains authenticated when the same session is presented to container B.
- The multi-container integration test checks private/no-store response headers and rejects anonymous access.
- Concurrent synthetic income/expense requests submitted through both containers with the same user-scoped UUID token persist one row and return a consistent record ID; conflicting replays are rejected.
- An isolated Redis integration test exercises outage behavior and AOF-backed recovery.
- The broader Redis integration suite covers shared cache/locks/rate-limit counters/queue transport and worker retry, acknowledgement, recovery and idempotent synthetic effects.

These are CI correctness and recovery checks, not measured throughput. The Redis outage/AOF recovery test does not establish production Redis high availability or prove that the full application fleet remains available during a Redis outage. No real staging load test, production connection budget, fleet-wide telemetry, or capacity result is recorded here.

### Remaining scale-validation work

- Run the documented read-only smoke and progressive workload only on a separately confirmed, isolated staging deployment with a dedicated synthetic account; the existing Render service is not an approved load-test target.
- Measure Redis interruption/failover behavior across the complete multi-instance topology, including expected session behavior and recovery.
- Add or validate fleet-wide metrics and alerts for request latency/errors, DB query timing, PostgreSQL pool waits/connections, Redis health, queue depth/age and worker saturation.
- Capture representative PostgreSQL query plans and verify the connection budget against actual provider limits.
- Agree workload mix, SLOs, stop thresholds, topology and paid-resource budget before distributed tests.

No load test was run and no infrastructure was provisioned or changed by this documentation update.

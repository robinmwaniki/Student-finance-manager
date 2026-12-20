# Capacity Readiness Baseline

Related issue: #71

## Status and scope

This document records a configuration-level readiness review and a safe validation sequence. It does **not** claim that the application supports one million concurrent users. No load test against production, production traffic, or production data is authorized by this work.

## Observed application configuration on `develop`

The Laravel configuration currently exposes Redis-backed stores/connections for cache, sessions, and queues, but the defaults are not a multi-instance production topology:

| Concern | Configured default | Available alternative | Scaling implication |
|---|---|---|---|
| Cache | `file` | `database`, `redis` | File cache is local to an instance; use shared Redis for multi-instance cache and locks after staging validation. |
| Sessions | `file` | `database` via configured connection | File sessions are not shared between instances; configure a shared session store before horizontal scaling. |
| Queue | `database` | `redis` | Database queue is supported; measure database contention and worker throughput before selecting Redis. |
| Database | PostgreSQL | PostgreSQL connection pool external to Laravel | Establish a connection budget across web workers, queue workers, migrations and monitoring before increasing replicas. |

These observations come from `config/cache.php`, `config/session.php`, `config/queue.php` and `config/database.php`. They describe repository defaults, not the current live deployment environment.

## Required workload definition

Before a capacity target can be tested, record and approve:

- Whether "concurrent" means connected sessions, active users making requests, or open connections.
- Peak requests per second and burst duration.
- Read/write mix for dashboard, transaction creation, transfers, reports and recurring jobs.
- Typical and maximum payload sizes.
- Geographic distribution and expected client/network latency.
- SLOs for p50, p95 and p99 latency, error rate and recovery time.

Do not extrapolate a million-session result from a small request-rate test without documenting the model and its limitations.

## Safe staged validation sequence

1. Create an isolated staging environment and disposable PostgreSQL database. Use synthetic accounts and synthetic financial records only.
2. Capture a baseline with one application instance: throughput, p50/p95/p99 latency, HTTP error rate, CPU/memory, DB connections, slow queries and queue lag.
3. Test authentication and read-only dashboard/report paths before write workloads.
4. Add synthetic income/expense writes, transfers and recurring-job workloads. Verify idempotency and ledger invariants after retries and concurrent submissions.
5. Repeat with multiple application instances and shared session/cache/lock infrastructure. Confirm sessions and locks work across instances.
6. Increase load in controlled steps. Stop on sustained error growth, saturation, database connection exhaustion, queue backlog without recovery, or financial-integrity failures.
7. Publish reproducible scripts, environment sizing, results and cost estimates. Record the largest tested load and the gap to the target.

## Operational prerequisites

- Define a total PostgreSQL connection budget and reserve capacity for administration and migrations.
- Validate indexes and query plans using representative synthetic data before adding indexes.
- Bound queue worker concurrency and retry behavior; monitor queue age and failed jobs.
- Ensure rate limits and distributed locks use shared infrastructure where required.
- Add readiness/health checks and structured metrics before a multi-instance exercise.
- Exercise backup restore and rollback in staging before any production topology change.

## Explicit exclusions

- No paid infrastructure or load-testing service is provisioned by this change.
- No production environment variables, database, deployment topology or traffic routing are changed.
- No real financial data is copied into test environments.
- No claim of one million concurrent users is made.

## Completion evidence still required

- Approved staging host and budget.
- Agreed workload model and SLOs.
- Reproducible load-test run and raw results.
- Multi-instance session/cache/queue verification.
- Database and queue saturation/recovery results.
- Costed capacity recommendation and rollback plan.

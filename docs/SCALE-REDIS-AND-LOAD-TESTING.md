# Redis and staged load testing

## Redis configuration

The app exposes opt-in Redis cache, session and queue backends. Separate logical databases are configured by default: cache 1, sessions 2 and queues 3. The default Redis connection uses `REDIS_URL` when supplied; the dedicated cache/session/queue connections intentionally use `REDIS_HOST`, `REDIS_PORT`, `REDIS_USERNAME`, `REDIS_PASSWORD` and their respective DB variables so a shared URL cannot override their logical database selection.

The PHP Redis extension is enabled in the application image. Local defaults remain file sessions, file cache and database queues. For isolated multi-instance staging, provision a private Redis service and set:

- `SESSION_DRIVER=redis`
- `SESSION_CONNECTION=session`
- `CACHE_STORE=redis`
- `QUEUE_CONNECTION=redis`
- `REDIS_HOST`, `REDIS_PORT`, `REDIS_USERNAME` and `REDIS_PASSWORD`
- `REDIS_CACHE_DB=1`, `REDIS_SESSION_DB=2` and `REDIS_QUEUE_DB=3` (or deliberately selected non-overlapping databases)

Use TLS and authentication where supported. Never expose Redis publicly. Configure persistence and availability against the recovery objective. Run web, workers and scheduler as separately scalable processes; size workers only after measuring memory and PostgreSQL connection budgets.

Configuration availability is not proof of multi-instance correctness. Before changing any shared environment, test session continuity, cache locks, rate limiting, queue processing, duplicate-write behavior and Redis interruption/recovery across at least two app instances. Keep local defaults until these checks pass.

## Request timing and slow-request diagnostics

Every response includes `X-Request-ID` and `X-Response-Time-Ms`. Requests slower than `PERFORMANCE_SLOW_REQUEST_THRESHOLD_MS` (default 1,000 ms) emit a structured warning containing route name, HTTP method, response status, duration and peak memory. Request bodies, query strings, raw paths and financial payloads are deliberately excluded. This is diagnostic instrumentation, not fleet-wide metrics, distributed tracing or an agreed production SLO. Correlate slow-request warnings with the request ID while building out DB, queue and infrastructure metrics.

## Canonical k6 workload

Use `tests/load/k6-capacity.js` for all new capacity runs. The earlier `tests/load/k6-student-finance.js` is a legacy workload and is not the canonical runbook target; do not use it for new capacity evidence. Follow `docs/CAPACITY-TEST-WORKLOADS.md` and `docs/SCALE-LOAD-TEST-RUNBOOK.md` for the complete safety gate, modes, environment variables, progressive stages and measurements.

The canonical script requires:

- `CONFIRM_STAGING=true` and an exact match between `BASE_URL` hostname and `STAGING_HOST`.
- HTTPS for non-local targets, with credentials, query strings and fragments rejected.
- A dedicated synthetic staging account supplied through `TEST_EMAIL` and `TEST_PASSWORD`.
- `VUS` from 1 through 1,000 per generator.
- Explicit `ALLOW_SYNTHETIC_WRITES=true` for every write mode.

Start with a read-only smoke test (five VUs, two minutes). Write modes create synthetic ledger rows and require dedicated synthetic wallets; they must be run separately after verifying account ownership and cleanup. Never run any workload against production or real-user data.

## Measurement and claim boundary

Record the exact commit, staging topology, generator count/size/region, achieved VUs and RPS, in-flight requests, p50/p95/p99 latency, errors, DB connection/pool metrics, CPU/memory, Redis metrics and queue lag. One million connected sessions, one million active users and one million requests per second are different workloads. A one-million-user claim requires a distributed test plan, approved budget and measured evidence; the current scripts and small staging runs do not establish that capacity.

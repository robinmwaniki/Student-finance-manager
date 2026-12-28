# Android mobile API contract

Status: the first authentication slice was merged into `develop` by PR #394 (merge commit `0602c7c4d2dae6446db000cf0fb1ff3cb790b37e`). The Render service `student-finance-manager` is configured to auto-deploy from `develop`, and its latest deployment is live from commit `0e70b89abab227c4e6d20c341db4301d43ca7fd2`, which includes the authentication API. The service is publicly reachable, but its staging/production designation and authenticated API smoke-test acceptance have not been confirmed. Do not connect Android or treat this endpoint as an approved production API until those checks are completed. All non-auth resource endpoints below remain planned.

## Architecture
- Laravel remains the sole authority for financial records and business rules.
- The browser app keeps its existing session-based routes. Android uses a separately versioned JSON API under `/api/v1`, never browser cookies.
- Use HTTPS, JSON, stable error codes, bounded deterministic pagination, and per-user authorization on every resource.
- Reuse existing Eloquent relationships, domain services, validation, money conversion, reporting snapshots, and concurrency protections. Do not duplicate ledger calculations in API controllers.

## Authentication
Laravel Sanctum v4.5.0 is Composer-locked on `develop` following PR #394. The API is bearer-token-only and does not create or mutate a browser session.

| Method | Endpoint | Purpose |
| --- | --- | --- |
| POST | `/api/v1/auth/login` | Implemented and merged by PR #394: validate credentials, reject inactive accounts, rate-limit attempts and issue a named 30-day bearer token |
| POST | `/api/v1/auth/logout` | Implemented in PR #394: revoke only the presented bearer token |
| GET | `/api/v1/auth/me` | Implemented in PR #394: return a safe authenticated-user profile |

Inactive-account rejection, shared database-backed per-account/IP login throttling, generic 401 credential errors, 30-day token expiry, shared database-backed per-account/IP throttling, hashed limiter keys and no-store responses are covered by feature tests in PR #394. The migration creates the dedicated api_rate_limits cache table; it is separate from the legacy PHP MySQL auth_rate_limits table. An hourly scheduled command prunes expired rows in bounded batches. Never expose token hashes, password hashes, remember tokens, or webhook credentials. Android stores tokens using Android Keystore-backed secure storage.

## Initial read endpoints
- `GET /api/v1/dashboard?month=YYYY-MM`: totals, comparisons, recent activity and budget alerts.
- `GET /api/v1/income` and `GET /api/v1/expenses`: bounded, deterministically ordered pagination.
- `GET /api/v1/wallets`: authenticated user's wallets and balances.
- `GET /api/v1/budgets?month=YYYY-MM`: budgets and spending progress.
- `GET /api/v1/categories`: categories visible to the authenticated user.

Money is serialized as decimal strings with an explicit ISO currency code, never floating-point numbers. Date and currency semantics must match the existing web application.

## Mutation and offline contract
Start with single-record income and expense writes, then wallets/transfers, budgets, savings and debts. Reuse existing business rules and validate ownership server-side.

- Updates/deletes include the expected `lock_version` where supported. Stale versions return HTTP 409 and never overwrite newer data.
- Offline-created transactions carry a client-generated UUID idempotency key. Persist the key uniquely scoped to user and operation; commit the key and financial write atomically.
- A retry with the same key and same normalized payload returns the original result. Reusing a key with a different payload returns a conflict.
- Do not expose bulk sync until single-record idempotency and conflict behavior have integration coverage.

## Errors
Use a consistent success envelope with `data`. Return 401 for unauthenticated requests, 422 for validation errors, 429 for rate limits, and 409 with a machine-readable conflict code. Cross-user access must not disclose whether another user's record exists.

## Security and privacy
- Apply token authentication, active-account enforcement, ownership checks and endpoint-specific rate limits.
- Never trust client-supplied owner IDs, roles, calculated balances, reporting totals or authorization decisions.
- Do not expose the M-Pesa webhook as mobile login or a general user API.
- SMS and notification parsing stays local-first. Never upload raw message bodies or notification histories; imported candidates require explicit user review before ledger insertion.
- Log correlation IDs and security outcomes, not credentials, bearer tokens, raw SMS or full financial payloads.

## Delivery gates
1. Add Sanctum, commit the Composer lockfile and register API routes — complete in PR #394.
2. Implement/test login, logout, profile, inactive-account rejection, shared rate limits and token revocation — complete in PR #394.
3. Verify the Render service's environment classification and run authenticated API smoke tests against an approved non-production environment — pending.
4. Implement dashboard and read-only financial resources.
5. Add writes with ownership, validation, optimistic concurrency and idempotency.
6. Add offline sync only after retry, duplicate, conflict and account-isolation tests pass.
7. Connect Android only after the matching backend endpoints have merged, deployed to an approved test environment and passed end-to-end contract tests.

This document does not make any planned endpoint available to the Android client.

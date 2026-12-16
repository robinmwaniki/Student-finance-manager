# Android mobile API contract

Status: design baseline only. These endpoints are planned, not currently available.

## Architecture
- Laravel remains the sole authority for financial records and business rules.
- The browser app keeps its existing session-based routes. Android uses a separately versioned JSON API under `/api/v1`, never browser cookies.
- Use HTTPS, JSON, stable error codes, bounded deterministic pagination, and per-user authorization on every resource.
- Reuse existing Eloquent relationships, domain services, validation, money conversion, reporting snapshots, and concurrency protections. Do not duplicate ledger calculations in API controllers.

## Authentication
Add and lock Laravel Sanctum through Composer before implementation.

| Method | Endpoint | Purpose |
| --- | --- | --- |
| POST | `/api/v1/auth/login` | Validate credentials and issue a named revocable mobile token |
| POST | `/api/v1/auth/logout` | Revoke only the current token |
| GET | `/api/v1/auth/me` | Return the safe authenticated-user profile |

Reject inactive accounts, rate-limit login, use generic credential errors, and never expose token hashes, password hashes, remember tokens, or webhook credentials. Android stores tokens using Android Keystore-backed secure storage.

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
1. Add Sanctum and commit the Composer lockfile; register API routes.
2. Implement/test login, logout, profile, inactive-account rejection, rate limits and token revocation.
3. Implement dashboard and read-only financial resources.
4. Add writes with ownership, validation, optimistic concurrency and idempotency.
5. Add offline sync only after retry, duplicate, conflict and account-isolation tests pass.
6. Connect Android only after the matching backend endpoints have merged and deployed.

This document does not make any planned endpoint available to the Android client.

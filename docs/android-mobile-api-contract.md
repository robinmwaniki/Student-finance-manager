# Android mobile API contract

Status: design baseline. This document describes the contract to implement; it does not claim that these endpoints are available yet.

## Architecture

- The Laravel application remains the sole authority for financial records and business rules.
- The existing browser application continues to use its current session-based web routes.
- Android uses a separately versioned JSON API under `/api/v1`; mobile authentication must not depend on browser cookies or the web session.
- All API traffic is HTTPS. Responses use JSON and stable machine-readable error codes.
- Every financial query and mutation is scoped to the authenticated user. Client-supplied user IDs are never accepted as an authorization boundary.
- Reuse existing Eloquent relationships, domain services, validation rules, money conversion, reporting snapshots, and concurrency protections. Do not duplicate ledger calculations in API controllers.

## Authentication

Use Laravel Sanctum personal access tokens after adding and locking the dependency through Composer.

| Method | Endpoint | Purpose |
| --- | --- | --- |
| POST | `/api/v1/auth/login` | Validate email/password and issue a named, revocable mobile token |
| POST | `/api/v1/auth/logout` | Revoke only the token used by the current request |
| GET | `/api/v1/auth/me` | Return the authenticated user's safe profile and account state |

Login must reject inactive accounts, apply rate limiting, return a generic credential error, and never include password hashes or private token material in responses. Tokens must be stored by Android using Android Keystore-backed secure storage. Token abilities should be minimal and revocation must take effect immediately.

## Initial read contract

| Method | Endpoint | Purpose |
| --- | --- | --- |
| GET | `/api/v1/dashboard?month=YYYY-MM` | Monthly totals, comparisons, recent activity and budget alerts |
| GET | `/api/v1/income` | Paginated income records |
| GET | `/api/v1/expenses` | Paginated expense records |
| GET | `/api/v1/wallets` | User-owned wallets and balances |
| GET | `/api/v1/budgets?month=YYYY-MM` | Budgets and spending progress |
| GET | `/api/v1/categories` | User-visible transaction categories |

Pagination must be bounded, ordered deterministically, and expose a stable pagination shape. Date and currency semantics must match the existing web application. Monetary values are decimal strings with an explicit ISO currency code; do not serialize money as floating-point numbers.

## Mutation contract

The first write endpoints should cover income and expense creation, followed by updates and deletes, wallets/transfers, budgets, savings and debts. Each operation must reuse the existing domain behavior and validate ownership server-side.

- Updates and deletes must carry the record's expected `lock_version` where the underlying resource uses optimistic locking. A stale version returns HTTP 409 with a stable conflict code and does not overwrite newer data.
- Offline-created transactions must carry a client-generated UUID idempotency key. The server must persist and uniquely scope the key to the authenticated user and operation, returning the original result for a safe retry.
- Idempotency records and the financial write must commit atomically. Reusing a key with a different normalized payload must return a conflict, not silently replay a different operation.
- Do not expose bulk sync until the single-record idempotency and conflict behavior is covered by integration tests.

## Response and error conventions

Success responses use a consistent JSON envelope with a `data` member. Validation errors return HTTP 422 with field errors. Unauthenticated requests return 401; unauthorized or cross-user resource access must not disclose whether another user's record exists. Rate limiting returns 429 with retry guidance. Conflicts return 409 and a machine-readable code.

## Security and privacy requirements

- Apply token authentication, active-account enforcement, per-user authorization, and endpoint-specific rate limits to every protected route.
- Never trust an ID, owner ID, currency, calculated balance, reporting total, or role supplied by the Android client.
- Never return password hashes, remember tokens, raw API tokens, webhook credentials, or unrelated account secrets.
- Do not expose the M-Pesa webhook as a mobile login or general-purpose user API.
- SMS and notification capture remain local-first. Raw message bodies and notification histories must never be uploaded. Imported transaction candidates require user review and explicit confirmation before ledger insertion.
- Log correlation IDs and security-relevant outcomes, but do not log credentials, bearer tokens, raw SMS, or full financial payloads.

## Implementation sequence and acceptance gates

1. Add Sanctum and commit the Composer lockfile; add API route registration and token lifecycle.
2. Implement and test login, logout, profile, inactive-account rejection, rate limits, and token revocation.
3. Implement dashboard and read-only financial resources using existing domain logic.
4. Add single-record writes with ownership, validation, optimistic concurrency, and idempotency.
5. Add offline sync only after retries, duplicate submissions, conflict behavior, and account isolation are proven by tests.
6. Connect Android networking and secure token storage only after the API contract is implemented and documented.

No Android client should be pointed at these planned endpoints until the corresponding backend implementation has merged and deployed.

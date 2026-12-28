# Legacy PHP authentication security deployment notes

This document applies to the legacy PHP routes under student_finance/auth/. The code changes do not execute schema changes or alter a live database automatically.

## Required database preparation

Before deploying the rate-limited authentication handlers to an existing MySQL/MariaDB database:

1. Take and verify a database backup using the normal deployment process.
2. Review student_finance/schema/add-auth-rate-limits.sql.
3. Apply that SQL once to the intended legacy database. It is safe to re-run because it uses CREATE TABLE IF NOT EXISTS.
4. Verify the auth_rate_limits table and its primary key/index exist.
5. Confirm the application database account has only the required privileges for the application tables.

The limiter fails closed when the table or database is unavailable. Do not deploy the updated login/reset handlers before the schema step is complete, or legitimate authentication attempts will be rejected.

## Required runtime configuration

Configure these values in the host process environment or the untracked student_finance/.env file:

- FINANCE_APP_ENV=production
- FINANCE_DB_HOST, FINANCE_DB_USERNAME, FINANCE_DB_PASSWORD, and FINANCE_DB_DATABASE
- FINANCE_APP_URL set to the canonical HTTPS URL of the legacy application
- FINANCE_MAIL_FROM set to an address authorized by the host's mail transport

Never use the local XAMPP root account or an empty database password in production. Keep student_finance/.env outside version control and restrict its filesystem permissions.

## Authentication behavior

- Login, signup, forgot-password and reset-password POSTs require the session CSRF token.
- Login attempts and password-reset requests use persistent, hashed rate-limit buckets. Raw IP and email identifiers are not stored in the rate-limit table.
- Password-reset tokens are random, single-use, expire after 30 minutes, and are stored only as SHA-256 hashes.
- The raw reset token is sent only to the account email address. If delivery fails, the matching token hash and expiry are cleared.
- Password reset consumes the token and updates the password in one transaction with a row lock. Replays and expired tokens fail.
- Successful login regenerates the session ID. Session cookies use HttpOnly, SameSite=Lax, and Secure when HTTPS is active.
- User-facing reset responses must remain generic so account existence is not disclosed.

## Deployment verification

Use a synthetic test account and a non-production mail sink:

1. Verify a valid login succeeds and the session ID changes.
2. Verify repeated invalid login/reset requests are rate-limited.
3. Verify a reset email is delivered only to the synthetic account.
4. Verify the database stores a hash, not the raw reset token.
5. Verify failed delivery clears the token record.
6. Verify an expired token and a replayed token cannot change the password.
7. Verify missing/invalid CSRF tokens are rejected on every state-changing form.
8. Verify logout invalidates the session and no raw credentials/tokens appear in logs.

Do not run these checks against production accounts or send real reset messages during CI.

## Hosting dependency

The legacy app's current hosting/deployment owner and whether these PHP paths are still publicly served must be confirmed before scheduling production rollout. A merged repository change alone does not prove the deployed host received it.

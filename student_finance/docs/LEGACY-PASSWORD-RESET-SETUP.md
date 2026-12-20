# Legacy PHP password-reset mail configuration

The legacy PHP password-reset flow now fails closed: it stores only a SHA-256 hash of a random token, emails the raw link to the account address, and clears the stored token if the configured mail transport rejects the message. It never displays a reset link in the browser response.

Configure these environment variables in the PHP/Apache runtime:

- `FINANCE_APP_URL`: the application base URL, for example `https://finance.example/student_finance`. HTTPS is required except for localhost development. Do not include credentials, a query string, or a fragment.
- `FINANCE_MAIL_FROM`: a verified sender address, for example `noreply@finance.example`.

PHP's `mail()` function must also be connected to a working mail transport. On Windows/XAMPP, configure the SMTP relay in the local PHP/sendmail configuration; on Linux, configure the host's MTA or an approved relay. Keep SMTP credentials in the server's secret/environment configuration, never in Git.

If either environment variable is missing or PHP mail delivery returns failure, no usable reset token is left in the database. The user sees the same generic response whether or not the email exists; password reset will remain unavailable until mail delivery is configured.

## Verification checklist

1. Use a dedicated test account and a working mail sandbox/relay.
2. Request a reset link and verify it arrives only at the account's email address.
3. Confirm the database stores a 64-character token hash, not the raw token.
4. Confirm the link expires after 30 minutes.
5. Submit the same link twice; the second attempt must fail.
6. Try an invalid, expired, altered, and already-used token.
7. Request a reset for an unknown address and confirm the browser response is indistinguishable.
8. Disable mail delivery and confirm the reset token is cleared and no link is shown in the response.

This change does not configure or send mail from the developer's machine and does not add SMTP secrets to the repository.

## Authentication abuse limits

The legacy login and password-reset endpoints use the persistent `auth_rate_limits` table. Bucket identifiers are SHA-256 hashes derived from the request scope, client IP, and normalized account identifier; raw IP addresses and email addresses are not stored in this table.

- Login: 10 attempts per account across IPs, 5 per account/IP pair, and 40 per IP in a 15-minute window. A successful login clears the account and account/IP buckets.
- Password reset: 3 requests per account across IPs, 2 per account/IP pair, and 10 per IP in a 15-minute window. The response remains generic when a request is throttled.
- If the rate-limit table is unavailable, authentication and reset requests fail closed.

For an existing legacy database, apply `student_finance/schema/add-auth-rate-limits.sql` once before deploying the updated PHP files. Fresh local databases created from `student_finance/schema/legacy-finance-schema.sql` already include the table. The helper opportunistically removes expired hashed buckets; the table contains no raw account or network identifiers.

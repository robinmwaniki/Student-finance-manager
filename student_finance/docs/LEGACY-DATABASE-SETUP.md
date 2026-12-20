# Legacy PHP database configuration

The legacy PHP application reads database settings from the process environment first, then from `student_finance/.env`.

## Local XAMPP setup

1. Copy `student_finance/.env.example` to `student_finance/.env`.
2. Keep `FINANCE_APP_ENV=local` only for an isolated local machine.
3. Set the database name and credentials to match the local MySQL database.
4. Ensure `student_finance/.env` remains untracked; do not commit real credentials.

The local template permits the XAMPP `root` account with an empty password only when the environment is explicitly set to `local`. This is not an acceptable production configuration.

## Production setup

Set these values in the hosting platform's secret/environment configuration:

- `FINANCE_APP_ENV=production`
- `FINANCE_DB_HOST`
- `FINANCE_DB_USERNAME` (a dedicated least-privilege database user; never `root`)
- `FINANCE_DB_PASSWORD` (non-empty secret)
- `FINANCE_DB_DATABASE`

The application refuses to connect if production credentials are missing, use the root account, or have an empty password. Connection errors are logged generically and do not disclose hostnames, usernames, database names, or driver details to visitors.

Do not copy the local `.env.example` unchanged into production. Do not put credentials in PHP source, SQL exports, HTML, or GitHub Actions logs.

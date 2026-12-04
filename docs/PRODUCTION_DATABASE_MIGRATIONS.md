# Production database migration runbook

The production web container intentionally does not run migrations on every boot. Production schema changes must be applied as a controlled, reviewed operation.

## One-time GitHub configuration

1. In the repository, create a GitHub Actions environment named `production`.
2. Add an environment secret named `PRODUCTION_DB_URL` containing the Neon production PostgreSQL connection string. Use the connection string for the production `student_finance` database and retain its required TLS setting (normally `sslmode=require`). Do not commit or paste the connection string into workflow files or logs.
3. Configure required reviewers for the `production` environment where GitHub plan/settings permit it.

## Apply reviewed migrations

1. Merge the reviewed migration changes into `develop` only after CI passes.
2. Open **Actions → Production database migrations → Run workflow** and select the reviewed `develop` revision.
3. Check **Confirm production migration** only when the change has been reviewed and a production migration window is approved.
4. The workflow checks database connectivity and migration status, creates a PostgreSQL custom-format backup, stores the backup as a 14-day workflow artifact, applies pending Laravel migrations, and verifies the final migration status.
5. Download and retain the backup outside GitHub before its artifact retention expires. Confirm the workflow completed successfully before validating application pages.

## Safety requirements

- The workflow is manual and confirmation-gated; it does not run on deploy or on every container restart.
- It uses Laravel's forward-only `migrate --force`; it never runs `migrate:fresh`, `db:wipe`, seeders, or destructive reset commands.
- Do not proceed if the backup step fails, the database target is uncertain, or migration status indicates unexpected changes.
- A database backup is a recovery point, not proof that a restore will work. For high-risk schema changes, test restore procedures against a separate database before production.
- After migration, verify authentication, dashboard, income, expenses, categories, budgets, savings, wallets, reports, notifications, and household pages against production.

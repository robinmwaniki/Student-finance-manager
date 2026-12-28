# Release branch reconciliation: main and develop

**Audit date:** 2026-12-28  
**Decision:** do not merge, reset, rebase, or force-push either maintained branch as part of this audit.

## Current graph

GitHub's live compare reports:

- develop is **214 commits ahead** of main.
- main is **86 commits ahead** of develop.
- The branches are diverged; this is not a fast-forward release.
- The live compare response reports 300 changed-file entries, reaching the API response cap. Treat that file list as truncated; it is not a complete 300-file inventory.

During this audit, a documentation draft was briefly committed directly to main by mistake and immediately reverted in a follow-up commit. No application code, credentials, database content or deployment settings were changed. The two commits remain in history and account for the increase from the earlier 84-commit count to the current 86-commit count; the corrected document is in this feature-branch PR.

The 84 main-ahead commits include historical feature merges and maintenance commits. They are not 84 independent changes that should be cherry-picked automatically. Several feature areas have since been reimplemented or further hardened on develop.

## File-level differences reviewed

The compare API reports 11 paths changed relative to the common ancestor on the main side. Content comparison at the current branch tips shows:

| Path | Current branch-tip finding | Reconciliation decision |
|---|---|---|
| .github/workflows/agentrouter-daily-review.yml | Main has a longer workflow with PostgreSQL services and write permissions; develop has a shorter, more restricted workflow | Do not copy main workflow blindly. Review action permissions, token scope, allowed tools, secret exposure and whether the scheduled automation is still required. Prefer least privilege. |
| .github/workflows/agentrouter-test.yml | Present on main only; manual AgentRouter connectivity workflow | Keep separate from application release scope. Retain only if the repository owner still uses it and its secret/model settings are reviewed. |
| app/Console/Commands/ProcessRecurringTransactions.php | Main's version is dispatch-oriented; develop's version supports inline processing by default and explicit opt-in queued mode with retry/backoff semantics | Treat develop as the current implementation. Do not cherry-pick the older main version over it. |
| docs/CAPACITY-PLAN.md | Develop contains newer queue rollout, multi-instance and database-budget gates | Use the develop document as the current capacity plan. Neither branch has demonstrated one-million-user capacity. |
| .gitignore | Develop ignores legacy SQL exports/backups; main lacked those patterns | PR #393 ports the ignore rules to main and explicitly permits only reviewed schema SQL files. |
| student_finance/auth/export.php | Main used session_start(); develop uses the hardened session bootstrap | PR #393 ports the hardened session bootstrap to main. |
| student_finance/.env.example | Identical at branch tips | No cherry-pick needed. |
| student_finance/auth/config.php | Identical at branch tips | No cherry-pick needed. |
| student_finance/docs/LEGACY-DATABASE-SETUP.md | Identical at branch tips | No cherry-pick needed. |
| tests/Feature/LegacyCsvExportSecurityTest.php | Identical at branch tips | No cherry-pick needed. |
| tests/Feature/LegacyDatabaseConfigTest.php | Identical at branch tips | No cherry-pick needed. |

## Main-ahead feature history

Main-ahead commits include recurring transactions, monthly budgets, dashboard trends/forecast, reminders/journal/notifications, reports/exports, and legacy database security changes. The current develop tree already contains corresponding feature areas with newer migrations, controllers, models, tests and operational safeguards. This is why commit-count differences must not be treated as a cherry-pick list.

The current develop implementation should remain authoritative for those domains unless a code-level comparison identifies a specific missing behavior or migration. Validate the final database migration set and rollback behavior on an isolated staging database before any release candidate.

## Reconciliation already in progress

- PR #394 merged the Sanctum authentication API into develop; PR #395 merged behavioral legacy password-reset security coverage; PR #398 merged this reconciliation plan. These merges account for the updated develop-ahead count.
- PR #393 targets main for review and ports legacy PHP session/CSRF/authentication hardening, SQL-export ignore rules and account/notification mutation protections. Its latest CI, security scan, branch policy and automated review checks pass, but it is not merged or deployed.
- The current develop branch contains the newer inline-default recurring processor and more complete capacity/Redis/database rollout guidance.
- Provider research and M-Pesa parser contract work are being merged into develop independently of release promotion.

## Required release sequence

1. Complete and merge the open feature PRs to develop only after their CI, security scans, branch policy and code review pass.
2. Freeze a candidate develop commit and record its exact SHA.
3. Compare candidate develop against main again; do not reuse this audit's counts after more merges.
4. Review all migration additions, destructive operations, environment variables, secrets, scheduled commands, queue names, worker requirements and Render deployment settings.
5. Build and test a release candidate against an isolated copy of staging data; verify backup restore, migration rollback strategy, smoke tests and reconciliation.
6. Prepare a normal pull request from the reviewed candidate to main. Resolve conflicts explicitly and keep production data untouched.
7. Obtain explicit maintainer approval before merging or deploying main.

## Prohibited shortcuts

- No force-push, history rewrite, reset of main, blind merge, further direct pushes to main or production cutover.
- No use of populated SQL dumps as migration fixtures.
- No claim that a green develop build proves main is production-ready.
- No automatic enablement of queued recurring processing without the dedicated worker and monitoring.

## Remaining owner decisions

- Confirm whether the main-only AgentRouter workflows are still needed and who owns their secrets.
- Confirm whether the legacy PHP app is served by any host outside the documented Laravel Render staging topology.
- Approve a release window and staging budget for a candidate release validation.
- Explicitly approve the eventual develop-to-main release PR and deployment.

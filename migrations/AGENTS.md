# Migrations Documentation

## Purpose
Database schema definitions and SQL migration scripts.

## Ownership
Root AGENTS.md -> migrations/AGENTS.md

## Local Contracts

- 010_invoice_origin.sql adds invoices.auto_created. The retryable CLI handler recognizes only exact legacy automation notes matching the linked order ID.
- 011_payroll.sql creates payroll_periods and payroll_lines. Approval snapshots contain financial inputs and order IDs, without customer contact details.
- `includes/migration_runner.php` is the executable migration contract. Known legacy migrations have idempotent handlers; SQL files remain ordered, durable schema records.
- `001_bootstrap.sql` establishes the base schema; `002_*` legacy filenames are preserved for compatibility; `003_production_hardening.sql` supplies account-scoped login throttling, `technicians.engineer_rate`, `invoices.updated_at`, and `system_errors`.
- `004_search_sensitive_reporting.sql` adds indexed FULLTEXT/prefix search, report indexes, stable legacy status timestamps, and application-key encryption of existing device PINs.
- `005_public_status_token.sql` adds unique `orders.public_status_token` (CHAR(8)) for customer QR status links (`app.servis.expert/status.php?id=XXXXXXXX`); sequential order IDs must not appear in public status URLs.
- `006_telegram_bot_state.sql` adds `telegram_bot_states` table for Telegram bot dialog FSM states and adds optional `users.telegram_id`.
- `007_query_indexes.sql` adds read-path indexes (serial numbers, customer/technician, customer name, part name, invoice date, status log by order, rate-limit and login-throttle windows) through the idempotent `crmApplyQueryIndexesMigration()`.
- `008_order_item_cost_snapshot.sql` adds `order_items.cost_price` and backfills it from today's inventory cost (historical reports unchanged) through `crmApplyOrderItemCostSnapshotMigration()`.
- `009_waiting_for_parts.sql` appends the distinct waiting-for-parts status to the order enum while preserving existing assignments and status history.
- The runner executes only files named `NNN_name.sql`; legacy data dumps in this folder are never run.
- A migration is recorded only after its handler succeeds. Any error stops the CLI deployment run.
- Production migrations are CLI-only and use `DB_MIGRATION_USER`. GitHub Actions supplies the path to a private host-side migration environment file via `CRM_MIGRATION_ENV`. The web runtime account only reads the migration registry and must not have DDL privileges.

## Work Guidance
- Add new migrations with the next unique numeric prefix and an idempotent handler when raw SQL cannot safely tolerate partially upgraded installations.
- Never edit an already-deployed migration without also preserving compatibility in the shared runner.

## Verification
- Run `php -l includes/migration_runner.php run_migrations.php`.
- Run `php run_migrations.php` against a disposable database when database infrastructure is available; verify both fresh install and second-run idempotency. CI (`mysql-integration` job) does this on MySQL 8 with separate migration and least-privilege web accounts.

## Child DOX Index
None.

# Test Documentation

## Purpose

Provides offline PHP regressions and isolated database and browser checks.

## Ownership

Root AGENTS.md -> tests/AGENTS.md

## Local Contracts

- Check payroll previews on legacy schemas and approved snapshots after migration 011.

- integration_guard.php requires explicit loopback TCP, an isolated database suffix and a dedicated DML-only account. Verify DATABASE(), authenticated account, server port and grants before writes. Keep the web test directory free of production .env files.
- browser.cjs uses Playwright against the integration fixtures on 127.0.0.1:34973. Run after integration_mysql.php with the same test environment. Check Russian and Czech, admin and technician, phone through desktop sizes, and database values after saves. Check that confirmed copy replaces the New Order draft, declining preserves it, and status-only saves leave an unset final cost unset.

- `run.php` is the single PHP regression runner and must exit non-zero on the first failed assertion. Release checks cover the revision marker, shared numbered migration inventory and the local worker token and queue guards.
- Tests cover pure helpers and source-level guardrails for upload policy, admin/session separation, super-admin `settings.php` guard, locked status/inventory/media workflows, Issued Self Pickup vs delivery-expense rules, Status date sync into status history, the shared phone QR trigger, dial normalization, escaping, absence of hover tooltips, and use across CRM pages, migration failure handling, DOM-safe invoice rows, Telegram security, Telegram Bot router (admin callback guard, pagination clamping, `:all` workshop scope, boolean status commits) and scoping, financial formulas and print totals, `statistics.php` device sort safety, empty A4 invoice `Vystavil` issuer, encrypted PINs, trusted-template CSP nonces/no inline handlers/SRI, indexed search, batched transition-date reporting, signed credit notes, disabled web updates, Issued `shipping_date` stamping, numeric `changed_by` in status history, the closed-order edit lock, in-memory XML/CSV accounting exports (escaping, preserved `dat:`/`inv:` XML namespaces, formula neutralisation, invoice-level customer overrides), MyInvoice customer overrides, `SCRIPT_NAME` page guards, Select2 selection escaping, Telegram numeric-id binding/no runtime DDL/search and report contracts, numbered-only migrations, POST+CSRF logout, device-type validation, script-safe translations, closed-order attachment dates, the customer order sheet (no PIN / purchase price), workshop print escaping and dynamic `<html lang>`, VAT split when loading an order into an invoice, Telegram access re-checks / status actor, the kept New Order form input, `add_customer` validation, `edit_order.php` cancellation reason, `api_bootstrap` across `accounting_actions.php` and GET endpoints, fail-closed technician scoping in `get_orders_for_report`, `FILTER_VALIDATE_INT`/PIN-stripping in `get_invoice_data`, modal `.btn-close` `aria-label` coverage and Bootstrap focus-trap compliance, `parse_catalog`/`catalog_image` null-cost and local image caching, settings language validation/cookie clearing, customer card scoping/PIN-exclusion/`update_customer`/order prefill, and the pinned self-hosted jQuery hash.
- Offline tests in run.php must not read `.env`, connect to the database, or call external APIs. In-memory SQLite fixtures are allowed for code paths that use portable SQL; restore `$_SESSION` and `$GLOBALS['pdo']` afterwards.
- `run.php` refuses non-CLI execution.
- `integration_mysql.php` runs against a migrated disposable MySQL/MariaDB database (DB_NAME must end in `_test`, `_ci` or `_audit`; `CRM_INTEGRATION_DB=1`) with the least-privilege web account. It covers the binding finance formulas, cost snapshots, stock transitions, shipping_date stamping/clearing, numeric status-history actors, invoice numbering and VAT policy, auto-invoice behaviour, technician scoping and Orders directory counts. Workshop queue fixtures verify SLA agreement, deduplication, stage counts, pagination, and order and finance isolation for technicians with or without admin_access. Release queue checks cover duplicate requests and worker leases.

## Work Guidance

- Add regression coverage whenever a security, authorization, or financial rule changes.
- Prefer direct behavior assertions; use source-level checks only when an endpoint cannot be bootstrapped without infrastructure.

- MyInvoice integration checks use a local stub for failed issue retries and uncertain creation outcomes.
- Run the search SQL fixtures in integration_mysql.php before browser.cjs. Cover literal symbols, formatted phones, company names, role scoping and page bounds. Browser checks cover session revocation after a password change, early clicks in confirm dialogs, settings visibility, filtered searches, delayed responses, retry after network failure and compact layouts.

## Verification

- Run `php tests/run.php`.
- With a disposable database: `php run_migrations.php` (twice) and `CRM_INTEGRATION_DB=1 php tests/integration_mysql.php`.

## Child DOX Index

None.

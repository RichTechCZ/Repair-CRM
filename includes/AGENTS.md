# Includes Documentation

## Purpose
Contains shared configuration, language, common functions, header, and footer for the CRM web interface.

## Ownership
Root AGENTS.md -> includes/AGENTS.md

## Local Contracts

- `crmOrderListFilters()` validates the Orders filters and sort. The technician filter is ignored for scoped technicians. Handover method labels come only from `crmShippingMethods()`.
- Read settings only through `crmEnv()` in `env_loader.php`, never `getenv()` directly: hosting can disable `putenv()`, and `.env` values are then visible only to `crmEnv()`.
- `header.php` runs in the page's own scope: loop variables use the `$nav_` prefix and must never reuse page data names such as `$item` or `$order`.
- `partials/handover_modal.php` (Orders and the order card) submits to `api/update_order_status.php` with the order version and never promotes an estimate without the operator's explicit action.
- Before migration 011, payroll is preview-only. Approval requires both snapshot tables.

- crmFinanceRows() supplies summary and payroll from the same invoice and date. crmApprovePayroll() locks the technician, checks the preview hash, refuses overlapping periods and freezes the rate and per-order amounts. Only role=admin approves a past period. Exact approved statements read the frozen lines. Live revenue follows current handovers and invoices, using the approved rate and cost for existing lines.
- Orders uses filter=progress for the grouped active stages. Named statuses including Ready filter individual stages. Use crmBrandOptions() in all order editors.
- CLI integration fixtures define CRM_ISOLATED_TEST and CRM_STATELESS before config to bypass local .env and session writes.

- Customer card loading controls and financial error states use Russian and Czech translations.
- Reusable components and configuration.
- `api_bootstrap.php` — shared API guards (`api_bootstrap`, `api_json_exit`, `api_exception_exit`).
- `reports_stats.php` — batched `getDetailedStatsBatch()` / compatible `getDetailedStats()` financial/ops reporting, plus `crmGetTechnicianPayroll()` for per-employee 80 mm payroll lines. One request performs a constant number of queries; operational dates come from status transitions, not `orders.updated_at`. `crmFinanceRows()` picks the latest active invoice with derived tables ordered by `date_issue` then `id`. Do not use `WITH` or window functions; the production MySQL server rejects them. The finance derived table keeps a full-range `LIMIT` so the server materializes it and the outer `ORDER BY` can see `finance_date`.
- `statistics_dashboard.php` — read-only statistics service for `statistics.php`; resolves period ranges and technician scope from the authenticated session, derives lifecycle timing from `order_status_log`, and reuses the binding finance formulas without accepting a technician selector from the request.
- `content_security_policy.php` — enforced response CSP: trusted templates use an explicit per-response script nonce and inline event attributes are forbidden. `header.php` bootstraps this module if an older production `config.php` did not load it, so `crmCspNonce()` never fatals. Allowed image sources are `self`, `data:` and `blob:` only (language choosers use local text chips, never a third-party flag CDN). QR codes are generated locally by `qr_code.php` (`crmQrDataUri()` in documents, `api/qr.php` for the phone popover); never send customer data to a third-party QR service.
- `sensitive_data.php` — AES-256-GCM device-PIN encryption using the stable base64 `CRM_DATA_ENCRYPTION_KEY`. Must be loaded from `config.php` after `loadEnv()` so authorized order views can decrypt; never render `enc:v1:` ciphertext in the UI. `orders.pin_code` must be `TEXT` (not `VARCHAR(50)`): ciphertext for a short PIN is ~51+ chars.
- `header.php` / `footer.php` — page identity comes from `SCRIPT_NAME`, never `PHP_SELF` (PATH_INFO such as `/edit_inventory.php/x` would bypass the permission map); permission-restricted pages (`inventory.php`, `edit_inventory.php`, `customers.php`, `edit_customer.php`) also call `hasPermission()` themselves before including the header. Logout is a POST form with CSRF. Shared application shell (sidebar, top bar, search, skip link, modal/live-region scaffolding); local CSS and `assets/js/main.js` use a `filemtime` version query so deployed asset updates bypass stale browser caches. `header.php` resolves contextual page titles before `<title>` so browser tabs match the current page.
- Inline scripts must emit translations with `crmJsText()` (inside a JS string literal) or `json_encode(..., JSON_HEX_*)`; a raw `<?php echo __('x'); ?>` inside `<script>` is forbidden. The `header.php` CSRF `$.ajaxPrefilter` skips cross-origin requests (`options.crossDomain`). `config.php` sends `Cache-Control: private, no-store` and `X-Robots-Tag: noindex, nofollow` (media/QR endpoints override Cache-Control); `header.php` and `login.php` carry `noindex` meta. Local assets use a `filemtime` `?v=` query in every standalone document. jQuery is the self-hosted `assets/js/jquery-4.0.0.min.js` (SRI sha256 verified against releases.jquery.com); do not reintroduce `$.trim`/`$.isArray`/`$.camelCase`/`.bind()`-style APIs removed in jQuery 4, and keep `code.jquery.com` out of the CSP.
- `crmDeviceTypes()` / `crmValidatedDeviceType()` / `crmDeviceTypeOptionsHtml()` — the single device-type list for selects and write endpoints.
- `getStatusBadge()` — localized semantic status component; maps lifecycle values to `.status-pill--*` variants and must not return raw Bootstrap `badge bg-*` classes.
- `getInvoiceStatusBadge()` — invoice lifecycle pills (draft / issued / paid / overdue / cancelled) using the same `.status-pill` system; accounting UI must not use raw Bootstrap status badges.
- `getDeviceIcon()` / `crmDeviceIconClass()` — returns a consistent Font Awesome device icon / class for list rows and customer cards; do not restore emoji-based device icons.
- `crmCustomerDisplayName()` — canonical display name helper for customer lists and cards (company name for `company`, else `last_name first_name`).
- `sendTelegramNotification()` — best-effort HTML delivery helper. Dynamic values must pass through `telegramHtml()` before interpolation; missing cURL or transport errors are logged and return `false`, never interrupt an order workflow.
- `telegram_bot.php` — Telegram Bot API transport, interactive keyboards, FSM state management (`telegram_bot_states`), media attachment downloading with `upload_security.php` validation, and role/scoping resolution. `telegram_bot_states` is provisioned by migration 006 (no runtime DDL). Users are bound by the immutable numeric Telegram `from.id` only; `@username` matching is forbidden and settings reject non-numeric `telegram_id`.
- `telegram_webhook_security.php` — pure Telegram webhook secret and URL validation helpers; webhook requests fail closed when the secret is missing or invalid.
- `request_security.php` — pure HTTPS-request detection; proxy headers are considered only when `CRM_TRUST_PROXY_HTTPS=1` is explicitly configured.
- `upload_security.php` — the only order-attachment storage policy. It detects MIME server-side, assigns the extension, enforces 10-file and per-media size limits, writes random names, and protects `uploads/` from script execution.
- `migration_runner.php` owns numbered migration discovery, read-only registry queries and the CLI runner. `release_info.php` reads the installed commit marker and uses that registry for Settings and the health check.
- `release_queue.php` stores one release job in `system_settings` under a row lock. It verifies the worker token using the configured SHA-256 verifier, leases job claims and exposes state without lease data to Settings users.
- `qr_code.php` — self-hosted QR encoder (byte mode, versions 1–10; verified bit-exact against a reference encoder). Use `crmQrDataUri()` in documents. The shared footer contains one phone popover. PHP contact displays use `crmPhoneQrTrigger()` to retain display formatting while providing a dialable number. `api/qr.php` serves its image locally after authentication.
- `upload_security.php` also owns `crmOrderAttachmentUrl()` (browser URL `api/media.php?id=`) and `crmResolveStoredUploadPath()`; never output raw `uploads/` paths.
- `get_setting()` / `set_setting()` share a request cache loaded with one query (`crmSettingsCache()`); `set_setting()` updates it so a save is visible in the same request.
- `work_queue.php` resolves Dashboard scope from the session role for the paged queue, search, counters and monthly finance. A `technician` session always uses its own positive `tech_id`. Only `admin` sessions use all rows or receive SC income. Dashboard and Statistics share the stage clock and SLA rules. Issued devices leave the handover queue.
- `countOrdersByStatusGroups()` counts the Orders directory tiles with one `GROUP BY` query; `getActiveTechnicians()` is the request-cached technician list for selects.
- `config.php` supports optional `DB_PORT`, and `CRM_STATELESS` (defined before inclusion) skips the session for machine endpoints (`health.php`, `tg_webhook.php`). Public links/QR/notification links use `crmPublicBaseUrl()` (`CRM_PUBLIC_BASE_URL`), never the Host header.
- `footer.php` defines the preview/notice `window.LANG_*` globals in a nonce'd script and renders the global confirm dialog (default primary button; `showConfirm(..., 'danger')` for destructive actions).
- `config.php` — sends HSTS on HTTPS, forces `display_errors=0` in production, and when `CRM_TIMEZONE` is set pins PHP and the MySQL session to that zone (report periods compare PHP dates with MySQL `NOW()`).
- `rate_limit.php` — fails closed (503) on store errors; only a missing table/column (`42S02`/`42S22`) is allowed and logged.
- `logOrderStatusChange()` honours `$GLOBALS['crm_status_actor']` (`role`, `id`) for session-less callers such as the Telegram bot, so history keeps who changed the status; otherwise it stores `changed_by` as `technicians.id` for technician sessions and `users.id` for admins (a technician's session `user_id` is the string `t<id>`); a failed insert inside a transaction is rethrown so the status change rolls back.
- `partials/` — page-specific PHP-rendered scripts (`orders_scripts.php`, `view_order_scripts.php`). Issued + order type «Рекламация» (`Warranty`) or Self Pickup must not show «Для выдачи необходимо заполнить финальную стоимость». `effectiveShippingMethod()` must stay in script/global scope so `#confirmStatusBtn` can post the Issued update without hanging the confirm modal. `orders_scripts.php` relies on `main.js` `initPhoneQrPopover()` and supports `orders.php?new_order=1&customer_id=` customer prefill guarded by `currentUserCanCreateOrderForCustomer()`.
- `isTechnicianScoped()` / `currentTechnicianId()` — technician isolation helpers (admins and `admin_access` are not scoped).
- `publicExceptionMessage(Throwable $e)` — safe client-facing errors; logs PDO/system details.
- `crmBackupDirectory($create = false)` — absolute path to SQL dumps (`app/backup_db/` by default, optional `CRM_BACKUP_DIR`); when `$create` is true, ensures the directory and deny-web guards exist.
- Order/customer access helpers: `currentUserCanViewOrder`, `currentUserCanEditOrder`, `currentUserCanViewCustomer`; first-order onboarding additionally uses a single-session 15-minute customer grant. List pages normally use `isTechnicianScoped()` and `hasPermission('admin_access')`. Dashboard scope is the role-based exception resolved by `crmWorkQueueScope()`.
- `crmGetPublicOrderStatusByToken()` returns a minimal public payload (status, device, timestamps, public id/order number) without customer PII.

### Permission matrix (binding)
| Key | Who gets it | Effect |
|-----|-------------|--------|
| session `role=admin` | `users` table login | All permissions true |
| `admin_access` | tech_permissions | Workshop orders, customers, reports and accounting. Dashboard remains personal. No system-admin payroll approval or release queueing. |
| *(none for orders)* | every technician by default | View/edit **only** own orders via `technician_id` |
| `edit_customers` | tech_permissions | Customers UI/API; techs stay customer-scoped |

- Assignable keys: only `getAvailablePermissions()` / `getAllowedPermissionKeys()`.
- `setTechPermissions()` whitelist-filters input and calls `purgeObsoleteTechPermissions()`.
- **Never reintroduce** `view_all_orders` / `edit_orders` — they contradicted isolation and were never enforced.
- `footer.php` renders the phone bottom tab bar (`.ios-tabbar`: Dashboard, Orders, New order, one contextual section, Menu) from `$nav_items`, so it respects permissions; `header.php` carries the iOS web-app meta tags and loads `mobile.css`/`mobile.js`. The «New order» tab opens `#newOrderModal` or navigates to `orders.php?new_order=1`.

## Work Guidance
- New shared auth/scope/error helpers go here, not duplicated in endpoints.
- Runtime code must not execute DDL. Missing required tables/columns fail closed and are repaired only by CLI migrations. The login throttle may temporarily allow credential verification when the specific `login_attempts` table or column is unprovisioned, but it must log the schema gap; all other runtime/store failures remain fail-closed.
- Global order search covers customer name/company/email, device brand/model, both serial-number fields, order IDs, normalized phone digits, and `orders.created_at` date ranges. Dashboard topbar search and Orders page search both call `searchOrdersList()` to share scoring and the optional-index fallback. Each page passes its server-resolved technician scope. FULLTEXT/prefix indexes accelerate when present; when production schema lacks them the helper retries the baseline LIKE/date path. S/N/IMEI fields support infix identifier matching for pasted fragments and bare numeric IMEI values; never search encrypted `pin_code`.
- Search terms from web forms and pickers are UTF-8 strings up to 512 characters. Preserve literal punctuation, escape LIKE wildcards and derive phone digits only from phone-shaped terms. Match up to six unique tokens. Search rows include company identity and exclude device PINs. Directory pages may clamp offsets after the filtered count.
- Customer directory and pickers share `crmCustomerSearchCondition()`; stock page, part picker and Telegram share `crmInventorySearchCondition()`. Every word must match some field, in any order. `crmPhoneQueryDigits()` drops the `+420`/`00420` prefix of a full number, because phones are stored with and without it.
- Authenticated sessions expire after 2 hours idle or 12 hours absolute; successful login resets both clocks. `config.php` compares `credential_mark` with the stored password on every request, so a password change ends all other sessions of that account. Code that lets users change their own password must refresh the mark or log them out.
- Discard previous grants and form state on login. Reject inconsistent technician identities and fail closed if active status cannot be verified. Presence timestamps are best-effort.
- New permission keys must be added to `getAvailablePermissions()`, enforced with `hasPermission()`, and documented in this matrix.
- Keep shell-level accessibility in shared includes: page structure, skip-link targets, consistent navigation state, and global status/live regions belong here rather than in page files.
- Keep the shared top bar title-free when the page provides an `h1`. Orders renders search once in its overview, using the same fields and `searchOrdersList()` engine as the Dashboard top bar. Phone navigation lives in the bottom tabs, while Dashboard, Customers and Inventory retain their top-bar search.
- On compact screens the sidebar exposes its expanded state, provides its own close control and returns focus to the button that opened it. Detail and edit pages mark their parent section as the active navigation location.
- A confirmed order copy replaces the entire draft, including Select2 state. Never reuse a previous PIN, file or customer. Declining a copy keeps the draft intact. Customer links and failed saves use ordinary prefill, not replacement. Run `tests/order-copy.cjs` through `tests/browser.cjs` with the disposable database to check both roles.
- On phones the New Order form opens with all entry options visible. The customer field opens its search when the operator selects it; wider layouts retain search autofocus.

## Verification
- `php -l includes/header.php` after shared asset-link changes.
- `php -l includes/functions.php` after helper changes.
- `php -l includes/telegram_bot.php includes/telegram_webhook_security.php` after telegram changes.
- `php -l includes/request_security.php` after request-security-helper changes.
- `php -l includes/upload_security.php includes/migration_runner.php` after upload or migration changes.
- `php -l includes/content_security_policy.php includes/sensitive_data.php includes/reports_stats.php` after CSP, encrypted-data, or reporting changes.

## Child DOX Index
None.

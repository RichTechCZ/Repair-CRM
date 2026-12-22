# API Documentation

## Purpose
Manages API endpoints and integration scripts (PHP) for the CRM.

## Ownership
Root AGENTS.md -> api/AGENTS.md

## Local Contracts

- `add_customer.php` answers 409 with `duplicates` when the phone already exists; only an explicit `allow_duplicate=1` creates another customer. Scoped technicians are told only about customers they may view.
- `session_token.php` returns the CSRF token and account of the current session to a page that was open when the previous session expired.
- Compare the submitted order_version under the order lock for full edits, quick status, delivery and express invoices. Delivery method changes on Issued orders validate the stored final cost and order type.

- Customer active-repair lists and counts include the distinct waiting-for-parts stage.
- Customer card overview includes full-history KPIs and the first 20 repairs. Scoped repairs support search and paging. Detail, devices and admin-only invoice pages load separately. Unavailable financial totals are null.
- Endpoint logic is contained in independent PHP files.
- **Bootstrap:** mutating endpoints start with `require_once __DIR__ . '/../includes/api_bootstrap.php'` + `api_bootstrap([...])` (auth, POST, CSRF, optional permission/role, rate limit, JSON).
- Orders in terminal statuses (`Issued`, `Issued Without Repair`, `Repair Cancelled`) may be moved to another status only by users with `admin_access`.
- Closed-order lock: on a terminal order, only `admin_access` may change revenue/payout inputs — final cost, order type, parts (`add/update/delete_order_item`, Telegram part edits), media (`upload_media`, `delete_media`, `update_attachment_date`), dates (`update_order_dates`) and handover (`update_shipping`). Enforce with `OrderStatusService::assertClosedOrderEditable()` under the order row lock — in every API endpoint and in the full-page `edit_order.php`; notes/description stay editable. Handover requirements (`assertIssuedRequirements`) run only on a transition into Issued or when money/handover inputs change, so legacy issued orders stay editable. In `update_order_status.php`, an omitted or blank final amount preserves the stored `final_cost`, including NULL or zero. A status change must never promote an estimate to a final price; paid carrier handover requires an explicit positive final price or a previously saved one. Entering the first final price on a closed order is an admin-only change, even if it equals the estimate. The full edit compares revenue changes against the revenue base in use (`final_cost`, else `estimated_cost`). A full edit never turns a NULL `final_cost` into 0. `update_order_full.php` validates `order_type`, `priority`, and non-empty `device_model`, preserves `NULL` for unset `final_cost`, and validates the same amount that will be stored. A posted zero never falls back to an estimate.
- Inventory is consumed only for actually-repaired/handed-over statuses (`Ready`, `Issued`). `Issued Without Repair` and `Repair Cancelled` do NOT write off parts — moving to them returns previously consumed parts to stock.
- Parts added/edited/removed while an order is in a consuming status (`Ready`, `Issued`) adjust stock immediately; in other statuses stock is adjusted by the status transition only.
- Inventory mutations (`add_inventory`, `delete_inventory`, and page `edit_inventory`) require `admin_access`; write endpoints must be POST + CSRF.
- Deleting an order is admin-only (`admin_access`), blocked when active (non-cancelled) invoices exist, and returns consumed parts to stock before removal.
- Leaving a consuming status cancels unpaid, local automatic invoices in draft, issued or overdue state. Preserve manual, paid and externally claimed documents.
- Reassigning an order's technician sends a Telegram notification to the newly assigned technician (newly assigned orders).
- `test_tech_tg.php` is an admin-only diagnostic transport check (`admin_access`); it is not a technician notification workflow.
- Technician-scoped users (`isTechnicianScoped()`): `get_customer_orders` returns only their `technician_id` orders; `search_customers` only customers with at least one of their orders.
- Client-facing API errors must use `publicExceptionMessage($e)` / `api_json_exit` — never raw PDO/stack/path messages.
- Status transitions share `models/OrderStatusService.php` (`update_order_status.php`, `update_order_full.php`, page `edit_order.php`, and external `sync_from_site.php`). Issued + `Self Pickup` or order type `Warranty` / «Рекламация» must not demand a positive final cost.
- `update_order_dates.php` updates `orders.created_at` / `updated_at` under `SELECT ... FOR UPDATE`; it rewrites the current `order_status_log.changed_at` (plus Issued `shipping_date`) only when the posted status date differs (minute precision) from the current status-log date. The UI pre-fills that date from `order_status_log`, never from the auto-bumped `orders.updated_at`.
- `update_attachment_date.php` runs under `FOR UPDATE`, validates the date with `OrderStatusService::parseManualStatusDate()` and is closed-order locked (`assertClosedOrderEditable`). `update_order_full.php` and `edit_order.php` validate `device_type` with `crmValidatedDeviceType()` (Phone, Notebook, PC, Tablet, HDD, Other; a legacy stored value stays editable) and check that an admin-reassigned customer exists.
- `update_shipping.php` is POST + CSRF, transactional under `FOR UPDATE`, validates the date and field lengths, and refuses to clear the handover method or `shipping_date` of an Issued order. On closed orders technicians may still add/change the tracking number; changing the method or date is admin-only.
- Mutable order/item/inventory reads happen inside a transaction with `SELECT ... FOR UPDATE`; quantities are positive integers and financial values are finite and non-negative.
- `add_order.php` validates `device_type` and, on every failure path, keeps the typed form via `crmStashOrderFormInput()` (whitelisted, length-capped, never the PIN or files); `orders.php` reads it once and `orders_scripts.php` refills and reopens the New Order modal. `add_customer.php` and `update_customer.php` validate type, email, and the `customers` column lengths like `edit_customer.php`; `update_customer.php` also enforces `edit_customers`, `currentUserCanViewCustomer()`, and `phone_search` schema-tolerance.
- `add_order.php` / `upload_media.php` store attachments only through `crmStoreOrderUploads()`.
- `media.php` is the only way order attachments reach a browser: GET, authenticated, `currentUserCanViewOrder()`, 404 for both missing and forbidden, single Range support, `nosniff`.
- `parse_catalog.php` downloads catalog images through the same SSRF-guarded curl helper into `uploads/catalog/` and leaves unknown purchase costs (`cost_price`) as `NULL`; `catalog_image.php` serves those validated images under `admin_access` so inventory thumbnails stay compatible with strict `img-src 'self'` CSP.
- `qr.php` returns a same-origin SVG QR for authenticated UI (max 200 bytes of data).
- Invoice creators (`create_invoice.php`, `create_express_invoice.php`) validate input, run in one transaction, take VAT from `InvoicePolicy` and numbers from the locked shared counter; an empty or already used number gets the next reserved number. Re-saving a paid express invoice keeps its payment date.
- The express invoice form edits only the order's regular invoice (never a credit note; active preferred over cancelled) and locks its lines. Multiple lines or quantity other than one require the full Accounting editor. Creation and editing share payment status and method validation.
- Absolute links in notifications, QR codes and prints use `crmPublicBaseUrl()` (`CRM_PUBLIC_BASE_URL`), never `$_SERVER['HTTP_HOST']`.
- `get_customer_orders.php` returns the customer profile, repair summary, grouped devices, technician-scoped enriched orders (parts, `api/media.php` attachments, `status_label` and `status_variant` for `.status-pill` rendering, never `pin_code`), and admin-only invoices (`hasPermission('admin_access')`).
- `check_updates.php` reports the installed revision, newest GitHub commit, Quality readiness and migration status. The remote cache refreshes at most once a minute on demand. The release request state is read live.
- `run_update.php` queues only a current Quality-verified revision on system-admin POST with CSRF. It accepts an authenticated local worker token to read or update the state of an existing job. A worker lease is required to finish a claim. The endpoint cannot write application files or run migrations.
- Invoice mutations are POST + CSRF, invoice/order ownership is checked under lock, and linked order cost updates commit atomically with the invoice.
- `public_order_status.php` is unauthenticated JSON for the public status UI: rate-limited, accepts only the 8-char `public_status_token`, and returns non-sensitive fields only (no PIN, phone, notes, costs, or customer name). The customer-facing page is root `status.php` on app.servis.expert.
- `copy_order.php` / `get_order.php` are authenticated GET helpers for the new-order form. They must not return device PIN (encrypted or decrypted). Prefer `api_bootstrap()`.
- `download_backup.php` requires `admin_access` and a valid CSRF token (query/body) even for GET downloads.
- Backup creation owns only the file it opened exclusively. Reject a same-second collision with HTTP 409 and leave the existing dump intact.
- Customer and stock pickers build their conditions with the shared helpers in `includes/functions.php`, never with local LIKE lists.
- Search endpoints validate UTF-8 scalar parameters and safe page offsets. Select2 customer and stock pickers fetch one extra row for pagination. Malformed queries and storage errors use HTTP errors, separate from valid empty results.
- get_order_details.php limits the query to the authorized owner, returns 404 for absent or inaccessible orders and omits purchase costs and extra expenses for scoped technicians. Check date-edit ownership after locking the order.
- Inventory write validation: quantities are non-negative integers; money values finite and non-negative.

## Work Guidance
- Prefer `api_bootstrap()` for all new write endpoints; set `rate` action name uniquely.
- Form-redirect endpoints (e.g. `add_order`, `parse_catalog`) use `'json' => false` and optional custom `fail` callback. `add_order` starts an output buffer and redirects anonymous requests immediately after `config.php`, then applies `api_bootstrap()` to the authenticated POST; this avoids host-specific empty `500` responses without bypassing CSRF or rate limiting. It redirects with `created_order_id` on success; failures use a safe session flash rather than raw `die()` output.
- `add_customer` supports both browser form redirects and explicit JSON responses (`response_format=json` or an `Accept: application/json` request); clients must state the intended response format instead of relying only on `X-Requested-With`.
- JSON paths in `add_customer.php` must use `api_json_exit` (never bare `echo json_encode` + trailing `?>`) so the inline new-order UI does not show a false network error.
- Log system failures with `error_log`; return localized/safe messages to the browser.
- Telegram delivery happens after order commit and is best-effort: catch/log notification failures so a created order still redirects successfully.
- `add_customer.php` grants a scoped technician 15 minutes to create the first order for that exact new customer; the grant is consumed only after a successful order commit. When `customers.phone_search` is missing (pre-migration schema), insert without that column rather than failing closed.
- Invoice previews use `final_cost` (falling back to `estimated_cost`) as the customer charge and never add order-item prices to the invoice total.
- `add_order` has a shutdown fallback for otherwise uncatchable runtime failures. It writes only timestamp, execution stage, error type, and message to the access-denied `temp/add_order_runtime.log`; never write submitted order or customer data there.

## Verification
- `php -l` on changed API files after edits.

## Child DOX Index
None.

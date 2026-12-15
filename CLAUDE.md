# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Overview

Flowborn is a flower shop system: a back office (dashboard, orders, payments, products, inventory, customers, reports, accounts) and a public storefront (`shop/`). It is plain procedural PHP 8 with MySQL/MariaDB through mysqli. There is no framework, no Composer or npm, no build step, no linter and no tests. Chart.js is vendored at `assets/vendor/chart.umd.min.js`.

## Running locally

- XAMPP: put the folder under `htdocs`, then open `http://localhost/<folder>/log_in.php` (staff) or `/<folder>/shop/` (storefront). Or run `php -S localhost:8000` from the repo root.
- [db.php](db.php) hardcodes `localhost` / `root` / empty password / database `nicoledb`. The `FLOWBORN_DB` environment variable (web requests only) points the app at another local database for testing.
- Syntax check a file: `php -l <file>.php`.
- Headless Edge (`C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe --headless=new --screenshot`) works for visual checks. It enforces a minimum window width, so test phone widths with a fixed-width `<iframe>`.

## Database and migrations

- Schema lives in `database/migrations/` (001: roles, permissions, account columns, activity log, the three system accounts; 002: settings, catalogue, customers, orders, payments, inventory movements, notifications, login throttling). Run them only through `database/run_migrations.php`: `--trial` works on a copy, and `--apply` backs up first and prints temporary passwords in the terminal only. **Never run migrations, create accounts or change `nicoledb` without the owner's explicit approval.** A separate "Hidden Vietnam" database on the same server must never be touched.
- Every migration must pass `validate_migration_sql()` in `database/runner_helpers.php`, which rejects DROP, DELETE, TRUNCATE and similar statements and any line starting with an SQL client command word (rename such a column rather than start a line with it). Part A (structure) must be idempotent; Part B (data) runs in one transaction.
- Until `settings.schema_version` is at least `002`, `schema_ready()` is false: staff pages show "Database update required" and the shop shows "Opening soon". Login still works for the legacy accounts.
- `database/reset_password.php <email>` is the command-line break-glass reset; it prints the temporary password in the terminal only.

## Architecture

- [includes/bootstrap.php](includes/bootstrap.php) is required first by every page. It sets up the session and security headers, and provides `e()`, `url()` (relative prefix, so pages in `admin/` and `shop/` work under XAMPP and `php -S`), `redirect()`, CSRF (`csrf_field()` and `require_csrf()`), flash data and form helpers (`field_error()`, `password_input()`, `password_strength()`). It loads:
  - `app.php`: `db()` plus `db_all/db_one/db_value/db_exec` (prepared statements; params typed automatically); `db_transaction()` (nests safely); `schema_ready()`; `setting()` and `settings_save()`; money helpers; status labels and `status_badge()`; `log_activity()`; `notify()`; `paginate()` and `qs()`.
  - `auth.php`: staff (`user_info`, session `user_id`) and customer (`customers`, session `customer_id`) auth; `require_staff($permission)`, `can()`, `require_permission()`; password policy; temporary passwords; login throttling.
  - `uploads.php`: `store_image_upload()` checks content with finfo and getimagesize and saves under a random name. Public images go to `uploads/`; payment proofs go to `storage/payment_proofs/`, served only through `admin/payment_proof.php`.
  - `services.php`: business rules. `inventory_adjust()`, `order_create()`, `order_change_status()` and the `payment_*()` functions use transactions with `SELECT ... FOR UPDATE`. User-facing errors are thrown as `ServiceError`.
- Layouts: `includes/admin_layout.php` (`admin_header($title, $navKey)` / `admin_footer()`; the sidebar is filtered by permission) and `includes/shop_layout.php` (`shop_header()` / `shop_footer()`, cart helpers in the session, `product_card()`).
- Pages handle their own POST at the top: CSRF check, permission check, validate, then redirect with `flash('errors', …)` and `flash('old', …)` (never passwords). `login_process.php` is the one separate handler left. `register.php`, `register_process.php`, `user_process.php` and `role_process.php` are retired and only redirect.
- Front end: `assets/css/flowborn.css` (tokens and components), `admin.css`, `shop.css`, `auth.css`; `assets/js/flowborn.js` (hold-to-reveal password, `form[data-validate]`, strength meter), `admin.js` (drawer, dropdown, `data-confirm`, `data-dialog` + `data-fields`, image previews, chart; the shop loads it too), `shop.js`. Icons come from `icon('name')` in `includes/icons.php`; no emojis.

## Business rules

- Roles: `super_admin` holds every permission in code; `admin` and `staff` get theirs from `role_permissions`. Permissions marked super-admin-only (`users.manage`, `roles.manage`) can't be granted to other roles. Staff are view-only (dashboard, products, inventory, orders, customers).
- Order statuses and allowed transitions are in `ORDER_TRANSITIONS`. Stock is deducted once when an order becomes `confirmed` (`orders.stock_deducted_at`), and restored once when a deducted order is cancelled (`stock_restored_at`). The UNIQUE key `inventory_movements (order_id, product_id, movement_type)` backs this up. `products.stock_qty` has a `CHECK >= 0`.
- Money is DECIMAL in the database and integer centavos in PHP (`to_cents()`, `from_cents()`, `money()`). Never use floats.
- GCash and bank payments stay `pending` until someone with `payments.verify` verifies them. `orders.payment_status` is derived by `refresh_order_payment_status()`.
- Records are archived or disabled, never deleted. Legacy names in `user_info` are stored HTML-escaped: show them with `person_name()` and `e()`.
- A temporary password expires at `COALESCE(temp_password_expires_at, created_at + 24h)`. An account with `must_change_password` is sent to `admin/change_password.php`.

## Gotchas

- Rose `#D98FA3` is too light for text on white; use `--rose-700` for rose text and links.
- `.htaccess` files in `uploads/` and `storage/` only take effect under Apache (XAMPP). `php -S` ignores them.
- `what.php` is an unfinished legacy stub; `styles/`, the root `log_in.css` / `register.css` and `design*.png` are unused legacy files.

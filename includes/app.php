<?php
/**
 * Application helpers: database access, schema check, settings, money,
 * labels, activity log, notifications, pagination and formatting.
 * Loaded by includes/bootstrap.php.
 */

/* ---------- Database ---------- */

/** The shared mysqli connection (opens db.php on first use). */
function db(): mysqli
{
    global $conn;
    if (!isset($conn) || !($conn instanceof mysqli)) {
        require APP_ROOT . '/db.php';
    }
    return $conn;
}

/** Bind types for a parameter list: ints → i, floats → d, everything else (incl. money strings) → s. */
function db_types(array $params): string
{
    $types = '';
    foreach ($params as $p) {
        $types .= is_int($p) ? 'i' : (is_float($p) ? 'd' : 's');
    }
    return $types;
}

/** Run a prepared statement and return it (already executed). */
function db_run(string $sql, array $params = []): mysqli_stmt
{
    $stmt = db()->prepare($sql);
    if ($params) {
        $params = array_values($params);
        $stmt->bind_param(db_types($params), ...$params);
    }
    $stmt->execute();
    return $stmt;
}

function db_all(string $sql, array $params = []): array
{
    $stmt = db_run($sql, $params);
    $res = $stmt->get_result();
    $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    $stmt->close();
    return $rows;
}

function db_one(string $sql, array $params = []): ?array
{
    $stmt = db_run($sql, $params);
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();
    return $row ?: null;
}

function db_value(string $sql, array $params = [])
{
    $row = db_one($sql, $params);
    return $row ? reset($row) : null;
}

/** INSERT/UPDATE helper. Returns the insert id for inserts, otherwise affected rows. */
function db_exec(string $sql, array $params = []): int
{
    $stmt = db_run($sql, $params);
    $id = $stmt->insert_id;
    $affected = $stmt->affected_rows;
    $stmt->close();
    return $id > 0 ? $id : max(0, $affected);
}

/**
 * Run $fn inside a transaction; rolls back and rethrows on any exception.
 * Nested calls join the outer transaction (MySQL has no nested transactions).
 */
function db_transaction(callable $fn)
{
    static $depth = 0;
    $db = db();
    if ($depth > 0) {
        $depth++;
        try {
            return $fn($db);
        } finally {
            $depth--;
        }
    }
    $db->begin_transaction();
    $depth = 1;
    try {
        $result = $fn($db);
        $db->commit();
        return $result;
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    } finally {
        $depth = 0;
    }
}

/** Is a mysqli exception a duplicate-key error? */
function is_duplicate_key(Throwable $e): bool
{
    return $e instanceof mysqli_sql_exception && $e->getCode() === 1062;
}

/* ---------- Schema check (migrations 001 + 002) ---------- */

const REQUIRED_SCHEMA_VERSION = '002';

function schema_ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $version = db_value("SELECT setting_value FROM settings WHERE setting_key = 'schema_version'");
            $ready = $version !== null && strcmp((string) $version, REQUIRED_SCHEMA_VERSION) >= 0;
        } catch (mysqli_sql_exception $e) {
            $ready = false; // settings table does not exist yet
        }
    }
    return $ready;
}

/** Stop with a friendly page when the database has not been migrated yet. */
function render_schema_required(): never
{
    http_response_code(503);
    $page_title = 'Database update required';
    ?>
<!DOCTYPE html>
<html lang="en">
<head><?php include APP_ROOT . '/includes/head.php'; ?></head>
<body class="notice-page">
  <main class="notice-card card">
    <span class="brand"><?= brand_mark() ?><span class="brand__name">Flowborn</span></span>
    <h1 class="notice-card__title">Database update required</h1>
    <p>This part of Flowborn needs database tables that have not been created yet.</p>
    <p class="text-muted">The system owner can review and apply the prepared migrations with
      <code>php database/run_migrations.php --trial</code> and then <code>--apply</code>.
      Existing accounts and records are kept.</p>
    <a class="btn btn--outline" href="<?= e(url('log_out.php')) ?>">Sign out</a>
  </main>
</body>
</html>
    <?php
    exit();
}

/* ---------- Settings ---------- */

function settings_all(bool $refresh = false): array
{
    static $cache = null;
    if ($cache === null || $refresh) {
        $cache = [];
        try {
            foreach (db_all('SELECT setting_key, setting_value FROM settings') as $row) {
                $cache[$row['setting_key']] = (string) $row['setting_value'];
            }
        } catch (mysqli_sql_exception $e) {
            $cache = [];
        }
    }
    return $cache;
}

function setting(string $key, string $default = ''): string
{
    $all = settings_all();
    return array_key_exists($key, $all) && $all[$key] !== '' ? $all[$key] : $default;
}

function setting_on(string $key): bool
{
    return setting($key, '0') === '1';
}

function settings_save(array $values, ?int $userId): void
{
    foreach ($values as $key => $value) {
        db_exec(
            'INSERT INTO settings (setting_key, setting_value, updated_by) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)',
            [$key, (string) $value, $userId]
        );
    }
    settings_all(true);
}

function shop_name(): string
{
    return setting('shop_name', 'Flowborn');
}

/** Shop logo (uploaded in Settings) or the default flower mark. */
function shop_logo(string $class = 'brand-mark'): string
{
    $logo = schema_ready() ? setting('shop_logo') : '';
    if ($logo !== '' && is_file(APP_ROOT . '/' . $logo)) {
        return '<img class="' . e($class) . ' brand-logo" src="' . e(url($logo)) . '" alt="">';
    }
    return brand_mark($class);
}

/* ---------- Money (DECIMAL strings ↔ integer centavos; never floats) ---------- */

/** "1234.5" / "1,234.50" → 123450. Returns null for invalid input. */
function to_cents($value): ?int
{
    $value = str_replace([',', ' ', '₱'], '', trim((string) $value));
    if (!preg_match('/^(\d{1,10})(?:\.(\d{1,2}))?$/', $value, $m)) {
        return null;
    }
    return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '0', 2, '0');
}

/** 123450 → "1234.50" (for DECIMAL columns). */
function from_cents(int $cents): string
{
    $sign = $cents < 0 ? '-' : '';
    $cents = abs($cents);
    return $sign . intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
}

/** Display a DECIMAL string or cents int as ₱1,234.50. */
function money($amount, bool $isCents = false): string
{
    $cents = $isCents ? (int) $amount : (to_cents(ltrim((string) $amount, '-')) ?? 0) * (str_starts_with((string) $amount, '-') ? -1 : 1);
    $sign = $cents < 0 ? '-' : '';
    $cents = abs($cents);
    return $sign . '₱' . number_format(intdiv($cents, 100)) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
}

/* ---------- Labels and badges ---------- */

const ORDER_STATUSES = [
    'pending'          => 'Pending',
    'confirmed'        => 'Confirmed',
    'preparing'        => 'Preparing',
    'ready_for_pickup' => 'Ready for Pickup',
    'out_for_delivery' => 'Out for Delivery',
    'delivered'        => 'Delivered',
    'cancelled'        => 'Cancelled',
    'rejected'         => 'Rejected',
];

const ORDER_PAYMENT_STATUSES = [
    'unpaid'               => 'Unpaid',
    'pending_verification' => 'Awaiting verification',
    'paid'                 => 'Paid',
    'refunded'             => 'Refunded',
];

const PAYMENT_STATUSES = [
    'pending'  => 'Pending',
    'verified' => 'Verified',
    'rejected' => 'Rejected',
    'refunded' => 'Refunded',
];

const PAYMENT_METHODS = [
    'cash'          => 'Cash',
    'gcash'         => 'GCash',
    'bank_transfer' => 'Bank Transfer',
];

const MOVEMENT_TYPES = [
    'stock_in'          => 'Stock in',
    'stock_out'         => 'Stock out',
    'adjustment'        => 'Adjustment',
    'order_deduction'   => 'Order deduction',
    'order_restoration' => 'Order restoration',
];

function label_of(array $map, ?string $key): string
{
    return $map[$key ?? ''] ?? ucfirst(str_replace('_', ' ', (string) $key));
}

function status_badge(?string $status): string
{
    $tone = [
        'pending' => 'warning', 'confirmed' => 'info', 'preparing' => 'gold', 'ready_for_pickup' => 'rose',
        'out_for_delivery' => 'rose', 'delivered' => 'success', 'cancelled' => 'muted', 'rejected' => 'danger',
        'unpaid' => 'muted', 'pending_verification' => 'warning', 'paid' => 'success', 'refunded' => 'info',
        'verified' => 'success', 'active' => 'success', 'archived' => 'muted', 'disabled' => 'danger',
    ][$status] ?? 'muted';
    $label = ORDER_STATUSES[$status] ?? ORDER_PAYMENT_STATUSES[$status] ?? PAYMENT_STATUSES[$status] ?? ucfirst(str_replace('_', ' ', (string) $status));
    return '<span class="badge badge--' . $tone . '">' . e($label) . '</span>';
}

/** Payment methods currently enabled in Settings. */
function enabled_payment_methods(): array
{
    $methods = [];
    if (setting_on('payment_cash_enabled')) $methods['cash'] = 'Cash';
    if (setting_on('payment_gcash_enabled')) $methods['gcash'] = 'GCash';
    if (setting_on('payment_bank_enabled')) $methods['bank_transfer'] = 'Bank Transfer';
    return $methods;
}

/* ---------- Activity log and notifications ---------- */

function client_ip(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? 'cli'), 0, 45);
}

function log_activity(string $action, ?string $entityType = null, ?int $entityId = null, ?string $details = null, ?int $userId = null): void
{
    $userId ??= isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;
    db_exec(
        'INSERT INTO activity_log (user_id, action, entity_type, entity_id, details, ip_address) VALUES (?, ?, ?, ?, ?, ?)',
        [$userId, $action, $entityType, $entityId, $details !== null ? mb_substr($details, 0, 2000) : null, client_ip()]
    );
}

/** Staff notification, visible to users who hold $permission (null = all staff). */
function notify(string $type, string $title, ?string $body = null, ?string $link = null, ?string $permission = null): void
{
    db_exec(
        'INSERT INTO notifications (type, title, body, link, required_permission) VALUES (?, ?, ?, ?, ?)',
        [$type, mb_substr($title, 0, 150), $body !== null ? mb_substr($body, 0, 500) : null, $link, $permission]
    );
}

function activity_label(string $action): string
{
    return [
        'auth.login' => 'Signed in', 'auth.logout' => 'Signed out', 'auth.password_changed' => 'Changed password',
        'account.created' => 'Created account', 'account.updated' => 'Updated account', 'account.disabled' => 'Disabled account',
        'account.enabled' => 'Enabled account', 'account.password_reset' => 'Issued temporary password', 'account.role_changed' => 'Changed role',
        'profile.updated' => 'Updated profile', 'profile.avatar' => 'Changed profile picture',
        'role.permissions' => 'Changed role permissions', 'role.created' => 'Created role',
        'product.created' => 'Added product', 'product.updated' => 'Updated product', 'product.archived' => 'Archived product', 'product.restored' => 'Restored product',
        'category.created' => 'Added category', 'category.updated' => 'Updated category', 'category.archived' => 'Archived category', 'category.restored' => 'Restored category',
        'inventory.stock_in' => 'Stock in', 'inventory.stock_out' => 'Stock out', 'inventory.adjustment' => 'Stock count adjusted',
        'order.created' => 'Created order', 'order.status' => 'Changed order status',
        'payment.verified' => 'Verified payment', 'payment.rejected' => 'Rejected payment', 'payment.refunded' => 'Refunded payment', 'payment.cash_recorded' => 'Recorded cash payment',
        'customer.created' => 'Added customer', 'customer.updated' => 'Updated customer', 'customer.archived' => 'Archived customer', 'customer.restored' => 'Restored customer',
        'settings.updated' => 'Updated settings', 'report.exported' => 'Exported report',
    ][$action] ?? ucfirst(str_replace(['.', '_'], ' ', $action));
}

/* ---------- Requests, pagination, formatting ---------- */

function input(string $key, string $default = ''): string
{
    $v = $_POST[$key] ?? $_GET[$key] ?? $default;
    return is_string($v) ? trim($v) : $default;
}

function input_int(string $key, int $default = 0): int
{
    $v = $_POST[$key] ?? $_GET[$key] ?? null;
    return is_string($v) && preg_match('/^-?\d{1,9}$/', trim($v)) ? (int) trim($v) : $default;
}

/** Current query string with some keys replaced (null removes a key). */
function qs(array $overrides = []): string
{
    $params = array_merge($_GET, $overrides);
    $params = array_filter($params, fn($v) => $v !== null && $v !== '');
    return $params ? '?' . http_build_query($params) : '?';
}

/** [offset, limit, page, pages] for a list. */
function paginate(int $total, int $perPage = 20): array
{
    $pages = max(1, (int) ceil($total / $perPage));
    $page = min(max(1, input_int('page', 1)), $pages);
    return [($page - 1) * $perPage, $perPage, $page, $pages];
}

function pagination(int $page, int $pages, int $total, string $noun = 'records'): string
{
    if ($total === 0) {
        return '';
    }
    if ($total === 1) {   // "1 entry", "1 product"
        $noun = preg_match('/ies$/', $noun) ? substr($noun, 0, -3) . 'y' : preg_replace('/s$/', '', $noun);
    }
    $html = '<nav class="pager" aria-label="Pagination"><span class="pager__info">' . number_format($total) . ' ' . e($noun) . '</span>';
    if ($pages > 1) {
        $html .= '<span class="pager__links">';
        $html .= $page > 1
            ? '<a class="btn btn--outline btn--sm" href="' . e(qs(['page' => $page - 1])) . '">' . icon('chevron-left', 'icon icon--sm') . 'Previous</a>'
            : '';
        $html .= '<span class="pager__page">Page ' . $page . ' of ' . $pages . '</span>';
        $html .= $page < $pages
            ? '<a class="btn btn--outline btn--sm" href="' . e(qs(['page' => $page + 1])) . '">Next' . icon('chevron-right', 'icon icon--sm') . '</a>'
            : '';
        $html .= '</span>';
    }
    return $html . '</nav>';
}

function fmt_date(?string $dt, string $format = 'M j, Y'): string
{
    if (!$dt) return '—';
    $ts = strtotime($dt);
    return $ts ? date($format, $ts) : '—';
}

function fmt_datetime(?string $dt): string
{
    return fmt_date($dt, 'M j, Y g:i A');
}

function slugify(string $text): string
{
    $text = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', $text), '-'));
    return $text !== '' ? substr($text, 0, 150) : 'item';
}

/** Escape LIKE wildcards in user search input. */
function like(string $term): string
{
    return '%' . addcslashes($term, '%_\\') . '%';
}

/** Display name of a staff user row (names were stored HTML-escaped by the legacy form). */
function person_name(array $row): string
{
    return trim(html_entity_decode(($row['firstname'] ?? '') . ' ' . ($row['lastname'] ?? ''), ENT_QUOTES, 'UTF-8'));
}

function initials(string $name): string
{
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $out = '';
    foreach (array_slice($parts, 0, 2) as $p) {
        $out .= mb_strtoupper(mb_substr($p, 0, 1));
    }
    return $out !== '' ? $out : '?';
}

/** Profile avatar: the user's uploaded picture, or a default with their initials. */
function avatar_html(?string $path, string $name, string $size = ''): string
{
    $cls = 'avatar' . ($size ? ' avatar--' . $size : '');
    if ($path && is_file(APP_ROOT . '/' . $path)) {
        return '<span class="' . $cls . '"><img src="' . e(url($path)) . '" alt=""></span>';
    }
    return '<span class="' . $cls . ' avatar--initials" aria-hidden="true">' . e(initials($name)) . '</span>';
}

/** Render an empty state block. */
function empty_state(string $iconName, string $title, string $text = '', string $actionHtml = ''): string
{
    return '<div class="empty-state"><span class="empty-state__icon">' . icon($iconName, 'icon icon--lg') . '</span>'
        . '<p class="empty-state__title">' . e($title) . '</p>'
        . ($text !== '' ? '<p class="text-muted">' . e($text) . '</p>' : '')
        . $actionHtml . '</div>';
}

/** Flash alerts (success/error/info strings set with flash()). */
function render_flash_alerts(): string
{
    $html = '';
    foreach (['success' => 'check-circle', 'error' => 'alert-circle', 'warning' => 'alert-triangle', 'info' => 'info'] as $type => $ic) {
        $msg = take_flash($type);
        if ($msg) {
            $html .= '<div class="alert alert--' . $type . '" role="' . ($type === 'error' ? 'alert' : 'status') . '">'
                . icon($ic) . '<p>' . e($msg) . '</p></div>';
        }
    }
    return $html;
}

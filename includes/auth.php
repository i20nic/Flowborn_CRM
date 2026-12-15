<?php
/**
 * Authentication and authorization.
 *  - Staff accounts (user_info): session key user_id. Roles super_admin / admin / staff,
 *    permissions from role_permissions; super_admin holds every permission.
 *  - Customer accounts (customers): session key customer_id. Storefront only.
 */

const TEMP_PASSWORD_TTL_HOURS = 24;
const LOGIN_MAX_FAILURES = 5;      // per identifier
const LOGIN_MAX_IP_FAILURES = 20;  // per IP address
const LOGIN_WINDOW_MINUTES = 15;

function is_logged_in(): bool
{
    return !empty($_SESSION['user_id']) && !empty($_SESSION['user_info']);
}

/** The signed-in staff user's row (null when signed out or the account is gone). */
function current_user(bool $refresh = false): ?array
{
    static $user = false;
    if ($user === false || $refresh) {
        $user = null;
        if (!empty($_SESSION['user_id'])) {
            $user = db_one('SELECT * FROM user_info WHERE id = ?', [(int) $_SESSION['user_id']]);
        }
    }
    return $user;
}

/** Permission keys held by the current user. */
function user_permissions(): array
{
    static $perms = null;
    if ($perms !== null) {
        return $perms;
    }
    $user = current_user();
    if (!$user || !schema_ready() || ($user['status'] ?? 'active') !== 'active') {
        return $perms = [];
    }
    if ($user['role'] === 'super_admin') {
        $perms = array_column(db_all('SELECT perm_key FROM permissions'), 'perm_key');
    } else {
        $perms = array_column(db_all(
            'SELECT p.perm_key FROM roles r
             JOIN role_permissions rp ON rp.role_id = r.id
             JOIN permissions p ON p.id = rp.permission_id
             WHERE r.name = ? AND p.super_admin_only = 0',
            [(string) $user['role']]
        ), 'perm_key');
    }
    return $perms;
}

function can(string $permission): bool
{
    return in_array($permission, user_permissions(), true);
}

function is_super_admin(): bool
{
    return (current_user()['role'] ?? null) === 'super_admin';
}

function role_label(?string $role): string
{
    if ($role === null || $role === '') {
        return 'No role';
    }
    static $labels = null;
    if ($labels === null) {
        $labels = [];
        try {
            foreach (db_all('SELECT name, label FROM roles') as $r) {
                $labels[$r['name']] = $r['label'] ?: ucfirst($r['name']);
            }
        } catch (mysqli_sql_exception $e) {
        }
    }
    return $labels[$role] ?? ucfirst(str_replace('_', ' ', $role));
}

/** When a temporary password stops working (null when the user has a permanent password). */
function temp_password_expires_at(array $user): ?int
{
    if (empty($user['must_change_password'])) {
        return null;
    }
    $base = $user['temp_password_expires_at'] ?? null;
    if ($base) {
        return strtotime($base);
    }
    return strtotime($user['created_at']) + TEMP_PASSWORD_TTL_HOURS * 3600;
}

function sign_out_staff(): void
{
    unset($_SESSION['user_id'], $_SESSION['user_info']);
    session_regenerate_id(true);
}

/**
 * Gate for every admin page. Checks: migrated database, signed in, account active,
 * temporary password still valid and changed, and (optionally) a permission.
 */
function require_staff(?string $permission = null, bool $allowPasswordChange = false): array
{
    if (!is_logged_in()) {
        flash('notice', 'Please sign in to continue.');
        redirect(url('log_in.php'));
    }
    if (!schema_ready()) {
        render_schema_required();
    }
    $user = current_user();
    if (!$user || $user['status'] !== 'active') {
        sign_out_staff();
        flash('notice', 'Your account is not active. Please contact the shop owner.');
        redirect(url('log_in.php'));
    }
    $expires = temp_password_expires_at($user);
    if ($expires !== null && $expires < time()) {
        sign_out_staff();
        flash('notice', 'Your temporary password has expired. Ask the Super Admin to issue a new one.');
        redirect(url('log_in.php'));
    }
    if (!empty($user['must_change_password']) && !$allowPasswordChange) {
        redirect(url('admin/change_password.php'));
    }
    if (!$allowPasswordChange && !can('dashboard.view')) {
        render_forbidden('Your account does not have access to the back office yet. Ask the Super Admin to assign you a role.');
    }
    if ($permission !== null && !can($permission)) {
        render_forbidden();
    }
    return $user;
}

/** For POST actions: stop unless the user holds the permission. */
function require_permission(string $permission): void
{
    if (!can($permission)) {
        render_forbidden();
    }
}

function render_forbidden(string $message = 'You do not have permission to view this page or perform this action.'): never
{
    http_response_code(403);
    $page_title = 'No access';
    ?>
<!DOCTYPE html>
<html lang="en">
<head><?php include APP_ROOT . '/includes/head.php'; ?></head>
<body class="notice-page">
  <main class="notice-card card">
    <span class="empty-state__icon"><?= icon('lock', 'icon icon--lg') ?></span>
    <h1 class="notice-card__title">No access</h1>
    <p><?= e($message) ?></p>
    <div class="notice-card__actions">
      <?php if (can('dashboard.view')): ?>
        <a class="btn" href="<?= e(url('dashboard.php')) ?>">Back to dashboard</a>
      <?php endif; ?>
      <a class="btn btn--outline" href="<?= e(url('log_out.php')) ?>">Sign out</a>
    </div>
  </main>
</body>
</html>
    <?php
    exit();
}

/* ---------- Passwords ---------- */

/** Returns an error message, or null when the password meets the policy. */
function password_policy_error(string $password, array $avoid = []): ?string
{
    if (strlen($password) < 8) return 'Use at least 8 characters.';
    if (strlen($password) > 72) return 'Use 72 characters or fewer.';
    if (!preg_match('/[A-Z]/', $password)) return 'Add an uppercase letter.';
    if (!preg_match('/[a-z]/', $password)) return 'Add a lowercase letter.';
    if (!preg_match('/\d/', $password)) return 'Add a number.';
    if (!preg_match('/[^A-Za-z0-9]/', $password)) return 'Add a special character, such as ! # $ or %.';
    $words = [];
    foreach ($avoid as $word) {
        $word = strtolower(trim((string) $word));
        $words[] = str_contains($word, '@') ? strstr($word, '@', true) : $word; // email: its name part
        foreach (preg_split('/\s+/', $word) ?: [] as $part) $words[] = $part;    // each part of a name
    }
    foreach (array_unique($words) as $word) {
        if (strlen($word) >= 4 && str_contains(strtolower($password), $word)) {
            return 'Do not include your name or email address in the password.';
        }
    }
    return null;
}

/**
 * Change the signed-in staff user's password. Returns field errors (empty on success).
 * Clears the temporary-password flag and starts a fresh session id.
 */
function change_own_password(array $user, string $current, string $new, string $confirm): array
{
    $errors = [];
    if ($current === '' || !password_verify($current, $user['password'])) {
        $errors['current_password'] = 'That is not your current password.';
    }
    $policy = password_policy_error($new, [$user['email'], html_entity_decode((string) $user['firstname']), html_entity_decode((string) $user['lastname'])]);
    if ($new === '') $errors['new_password'] = 'Choose a new password.';
    elseif ($policy) $errors['new_password'] = $policy;
    elseif ($current !== '' && hash_equals($current, $new)) $errors['new_password'] = 'Choose a password different from the current one.';
    if ($confirm !== $new) $errors['confirm_password'] = 'The passwords do not match.';
    if ($errors) {
        return $errors;
    }
    db_exec(
        'UPDATE user_info SET password = ?, must_change_password = 0, temp_password_expires_at = NULL, password_changed_at = NOW() WHERE id = ?',
        [password_hash($new, PASSWORD_DEFAULT), (int) $user['id']]
    );
    session_regenerate_id(true);
    log_activity('auth.password_changed', 'user', (int) $user['id'], null, (int) $user['id']);
    current_user(true);
    return [];
}

/** 14-character random temporary password using all four character classes. */
function generate_temp_password(int $length = 14): string
{
    $sets = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnpqrstuvwxyz', '23456789', '!#$%&*+-=?@'];
    $all = implode('', $sets);
    $chars = [];
    foreach ($sets as $set) {
        $chars[] = $set[random_int(0, strlen($set) - 1)];
    }
    while (count($chars) < $length) {
        $chars[] = $all[random_int(0, strlen($all) - 1)];
    }
    for ($i = count($chars) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
    }
    return implode('', $chars);
}

/* ---------- Login throttling ---------- */

/** Minutes until another attempt is allowed, or 0. */
function login_locked_minutes(string $scope, string $identifier): int
{
    $since = date('Y-m-d H:i:s', time() - LOGIN_WINDOW_MINUTES * 60);
    $row = db_one(
        'SELECT COUNT(*) AS n, MAX(attempted_at) AS last FROM login_attempts
         WHERE scope = ? AND identifier = ? AND success = 0 AND attempted_at >= ?',
        [$scope, strtolower($identifier), $since]
    );
    $ipFails = (int) db_value(
        'SELECT COUNT(*) FROM login_attempts WHERE ip_address = ? AND success = 0 AND attempted_at >= ?',
        [client_ip(), $since]
    );
    if ((int) $row['n'] >= LOGIN_MAX_FAILURES || $ipFails >= LOGIN_MAX_IP_FAILURES) {
        $last = $row['last'] ? strtotime($row['last']) : time();
        return max(1, (int) ceil(($last + LOGIN_WINDOW_MINUTES * 60 - time()) / 60));
    }
    return 0;
}

function record_login_attempt(string $scope, string $identifier, bool $success): void
{
    db_exec(
        'INSERT INTO login_attempts (scope, identifier, ip_address, success) VALUES (?, ?, ?, ?)',
        [$scope, strtolower(mb_substr($identifier, 0, 255)), client_ip(), $success ? 1 : 0]
    );
}

/* ---------- Customers (storefront) ---------- */

function current_customer(): ?array
{
    static $customer = false;
    if ($customer === false) {
        $customer = null;
        if (!empty($_SESSION['customer_id']) && schema_ready()) {
            $customer = db_one(
                "SELECT * FROM customers WHERE id = ? AND status = 'active' AND password_hash IS NOT NULL",
                [(int) $_SESSION['customer_id']]
            );
            if (!$customer) {
                unset($_SESSION['customer_id']);
            }
        }
    }
    return $customer;
}

function require_customer(): array
{
    $customer = current_customer();
    if (!$customer) {
        flash('notice', 'Please sign in to your account.');
        redirect(url('shop/login.php?next=' . rawurlencode($_SERVER['REQUEST_URI'] ?? '')));
    }
    return $customer;
}

/** Only allow redirects to paths inside this site. */
function safe_next(string $next, string $fallback): string
{
    if ($next !== '' && str_starts_with($next, '/') && !str_starts_with($next, '//') && !str_contains($next, '\\')) {
        return $next;
    }
    return $fallback;
}

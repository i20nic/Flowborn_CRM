<?php
/**
 * Shared setup for every page: session, security headers, escaping, CSRF, flash
 * messages, URLs, and the app/auth/upload/business-rule libraries.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    session_start();
}

if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: same-origin');
}

date_default_timezone_set('Asia/Manila');

require_once __DIR__ . '/icons.php';

// Relative prefix from the running script back to the project root ('' or '../'),
// so links work under XAMPP (/Flowborn_CRM/...) and under `php -S` alike.
(function () {
    $root   = str_replace('\\', '/', realpath(dirname(__DIR__)));
    $script = str_replace('\\', '/', realpath(dirname($_SERVER['SCRIPT_FILENAME'] ?? __FILE__)));
    $depth  = 0;
    if ($script && $root && str_starts_with($script, $root)) {
        $rest  = trim(substr($script, strlen($root)), '/');
        $depth = $rest === '' ? 0 : substr_count($rest, '/') + 1;
    }
    define('APP_PREFIX', str_repeat('../', $depth));
    define('APP_ROOT', dirname(__DIR__));
})();

/** URL of a file relative to the project root, usable from any page. */
function url(string $path = ''): string
{
    return APP_PREFIX . ltrim($path, '/');
}

/** URL of a stylesheet or script, versioned by its modification time so browsers fetch it again after a change. */
function asset(string $path): string
{
    $file = APP_ROOT . '/' . ltrim($path, '/');
    return url($path) . (is_file($file) ? '?v=' . filemtime($file) : '');
}

/** Escape a value for HTML output. */
function e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/** Escape a value that may already be HTML-escaped (legacy names) without double-encoding. */
function e_once($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8', false);
}

function redirect(string $location): never
{
    header('Location: ' . $location);
    exit();
}

/** Redirect back to the current page (path + query string). */
function redirect_back(): never
{
    redirect($_SERVER['REQUEST_URI'] ?? url('dashboard.php'));
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

/* ---------- CSRF ---------- */

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

function csrf_is_valid(): bool
{
    $sent = $_POST['csrf_token'] ?? '';
    return is_string($sent)
        && !empty($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $sent);
}

/** Stop a POST without a valid CSRF token. */
function require_csrf(): void
{
    if (!csrf_is_valid()) {
        flash('error', 'Your session expired or the form was already submitted. Please try again.');
        redirect_back();
    }
}

/* ---------- Flash data (survives exactly one redirect) ---------- */

function flash(string $key, $value): void
{
    $_SESSION['_flash'][$key] = $value;
}

function take_flash(string $key, $default = null)
{
    $value = $_SESSION['_flash'][$key] ?? $default;
    unset($_SESSION['_flash'][$key]);
    return $value;
}

/* ---------- Form helpers ---------- */

/** Attributes marking a field invalid and linking it to its error message. */
function field_aria(array $errors, string $name): string
{
    $attrs = ' aria-describedby="' . e($name) . '-error"';
    if (isset($errors[$name])) {
        $attrs .= ' aria-invalid="true"';
    }
    return $attrs;
}

/**
 * Password input with a hold-to-reveal eye button (behaviour in assets/js/flowborn.js).
 * $extra is trusted attribute markup written by the developer, e.g. 'autocomplete="new-password"'.
 */
function password_input(string $name, array $errors, string $extra = ''): string
{
    $id = e($name);
    return '<div class="input-group input-group--action">'
        . '<span class="input-group__icon">' . icon('lock') . '</span>'
        . '<input class="input" id="' . $id . '" name="' . $id . '" type="password" required'
        . field_aria($errors, $name) . ($extra !== '' ? ' ' . $extra : '') . '>'
        . '<button type="button" class="input-group__action password-toggle" data-password-toggle="' . $id . '"'
        . ' aria-controls="' . $id . '" aria-pressed="false" aria-label="Show password"'
        . ' title="Press and hold to show the password">'
        . icon('eye', 'icon icon--show') . icon('eye-off', 'icon icon--hide')
        . '</button></div>';
}

/** Password strength meter + rule checklist, bound to a password input by id. */
function password_strength(string $forId): string
{
    $rules = [
        'length' => 'At least 8 characters',
        'upper'  => 'An uppercase letter',
        'lower'  => 'A lowercase letter',
        'digit'  => 'A number',
        'symbol' => 'A special character',
    ];
    $items = '';
    foreach ($rules as $key => $label) {
        $items .= '<li data-rule="' . $key . '">' . icon('check', 'icon icon--sm') . '<span>' . e($label) . '</span></li>';
    }
    return '<div class="strength" data-strength-for="' . e($forId) . '" aria-live="polite">'
        . '<div class="strength__bar"><span></span></div>'
        . '<p class="strength__label">Password strength: <strong>—</strong></p>'
        . '<ul class="strength__rules">' . $items . '</ul></div>';
}

/** Error message slot for a field; hidden when empty, filled by JS on the client. */
function field_error(array $errors, string $name): string
{
    $message = $errors[$name] ?? '';
    return '<p class="field__error" id="' . e($name) . '-error"' . ($message === '' ? ' hidden' : '') . '>'
        . icon('alert-circle') . '<span>' . e($message) . '</span></p>';
}

require_once __DIR__ . '/app.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/uploads.php';
require_once __DIR__ . '/services.php';

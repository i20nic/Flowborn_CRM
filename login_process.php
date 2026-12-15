<?php
require __DIR__ . '/includes/bootstrap.php';

if (!is_post()) {
    redirect('log_in.php');
}

$identifier = trim((string) ($_POST['identifier'] ?? ''));
$password   = (string) ($_POST['password'] ?? '');

function back_to_login(array $errors, string $identifier): never
{
    flash('errors', $errors);
    flash('old', ['identifier' => $identifier]);
    redirect('log_in.php');
}

if (!csrf_is_valid()) {
    back_to_login(['form' => 'Your session expired. Please try again.'], $identifier);
}

$errors = [];
if ($identifier === '') {
    $errors['identifier'] = 'Please enter your email or phone number.';
}
if ($password === '') {
    $errors['password'] = 'Please enter your password.';
}
if ($errors) {
    back_to_login($errors, $identifier);
}

$migrated = schema_ready();

if ($migrated && ($minutes = login_locked_minutes('staff', $identifier)) > 0) {
    back_to_login(['form' => 'Too many failed attempts. Please wait ' . $minutes . ' minute' . ($minutes === 1 ? '' : 's') . ' and try again.'], $identifier);
}

$user = db_one('SELECT * FROM user_info WHERE email = ? OR phone = ? LIMIT 1', [$identifier, $identifier]);
$valid = $user && password_verify($password, $user['password']);

if ($migrated) {
    record_login_attempt('staff', $identifier, $valid);
}

if (!$valid) {
    // Same message whether the account exists or not, so accounts can't be discovered.
    back_to_login(['form' => 'That email/phone and password don\'t match our records.'], $identifier);
}

if ($migrated) {
    if ($user['status'] !== 'active') {
        back_to_login(['form' => 'This account is disabled. Please contact the shop owner.'], $identifier);
    }
    $expires = temp_password_expires_at($user);
    if ($expires !== null && $expires < time()) {
        back_to_login(['form' => 'Your temporary password has expired. Ask the Super Admin to issue a new one.'], $identifier);
    }
    db_exec('UPDATE user_info SET last_login_at = NOW() WHERE id = ?', [(int) $user['id']]);
}

session_regenerate_id(true);
$_SESSION['user_info'] = $user['firstname'];
$_SESSION['user_id']   = (int) $user['id'];

if ($migrated) {
    log_activity('auth.login', 'user', (int) $user['id'], null, (int) $user['id']);
    if (!empty($user['must_change_password'])) {
        redirect('admin/change_password.php');
    }
}
redirect('dashboard.php');

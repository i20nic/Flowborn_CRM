<?php
/**
 * Break-glass password reset for a back-office account (for example, a locked-out
 * Super Admin). Command line only:
 *
 *   php database/reset_password.php user@example.com
 *
 * Issues a 14-character temporary password (valid 24 hours, must be changed at
 * the next sign-in), prints it in this terminal only, and records the reset in
 * the activity log. Nothing else is changed. Requires migrations 001 and 002.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit();
}
$_SERVER['SCRIPT_FILENAME'] = __FILE__;
require __DIR__ . '/../includes/bootstrap.php';

$email = strtolower(trim($argv[1] ?? ''));
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Usage: php database/reset_password.php user@example.com\n");
    exit(2);
}
if (!schema_ready()) {
    fwrite(STDERR, "The database has not been migrated yet (run database/run_migrations.php first).\n");
    exit(1);
}
$user = db_one('SELECT id, email, role, status FROM user_info WHERE email = ?', [$email]);
if (!$user) {
    fwrite(STDERR, "No back-office account with that email.\n");
    exit(1);
}
fwrite(STDOUT, "Reset the password for {$user['email']} (role: " . ($user['role'] ?? 'none') . ")? Type RESET to continue: ");
if (trim((string) fgets(STDIN)) !== 'RESET') {
    fwrite(STDOUT, "Cancelled. Nothing was changed.\n");
    exit(0);
}
$temp = generate_temp_password();
db_exec('UPDATE user_info SET password = ?, must_change_password = 1, temp_password_expires_at = ? WHERE id = ?',
    [password_hash($temp, PASSWORD_DEFAULT), date('Y-m-d H:i:s', time() + TEMP_PASSWORD_TTL_HOURS * 3600), (int) $user['id']]);
log_activity('account.password_reset', 'user', (int) $user['id'], $user['email'] . ' (command line)', null);
fwrite(STDOUT, "\nTemporary password (shown once, not stored): {$temp}\n");
fwrite(STDOUT, "It expires in 24 hours and must be changed at the next sign-in.\n");
if ($user['status'] !== 'active') {
    fwrite(STDOUT, "Note: this account is disabled; enable it in Accounts before it can sign in.\n");
}

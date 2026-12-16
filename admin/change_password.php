<?php
// Forced password change after signing in with a temporary password.
require __DIR__ . '/../includes/bootstrap.php';

$user = require_staff(null, true);
if (empty($user['must_change_password'])) {
    redirect(url('dashboard.php'));
}

if (is_post()) {
    require_csrf();
    $errors = change_own_password($user, (string) ($_POST['current_password'] ?? ''), (string) ($_POST['new_password'] ?? ''), (string) ($_POST['confirm_password'] ?? ''));
    if (!$errors) {
        flash('success', 'Password changed. Welcome to ' . shop_name() . '.');
        redirect(url('dashboard.php'));
    }
    flash('errors', $errors);
    redirect(url('admin/change_password.php'));
}

$errors = take_flash('errors', []);
$expires = temp_password_expires_at($user);
$page_title = 'Set your password';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <?php include APP_ROOT . '/includes/head.php'; ?>
  <link rel="stylesheet" href="<?= e(asset('assets/css/auth.css')) ?>">
</head>
<body>
  <div class="auth-layout">
    <?php include APP_ROOT . '/includes/auth_brand.php'; ?>
    <main class="auth-panel">
      <div class="auth-card">
        <div class="auth-card__brand"><span class="brand"><?= shop_logo() ?><span class="brand__name"><?= e(shop_name()) ?></span></span></div>
        <header class="auth-card__header">
          <h1>Set your password</h1>
          <p>You signed in with a temporary password. Choose your own to continue<?= $expires ? '; the temporary one expires ' . e(date('M j, g:i A', $expires)) : '' ?>.</p>
        </header>
        <?php if (isset($errors['form'])): ?><div class="alert alert--error" role="alert"><?= icon('alert-circle') ?><p><?= e($errors['form']) ?></p></div><?php endif; ?>
        <form method="post" class="form" data-validate novalidate>
          <?= csrf_field() ?>
          <div class="field"><label class="field__label" for="current_password">Temporary password</label>
            <?= password_input('current_password', $errors, 'autocomplete="current-password" data-msg-required="Enter the temporary password you signed in with."') ?>
            <?= field_error($errors, 'current_password') ?></div>
          <div class="field"><label class="field__label" for="new_password">New password</label>
            <?= password_input('new_password', $errors, 'autocomplete="new-password" maxlength="72" data-msg-required="Choose a new password."') ?>
            <?= field_error($errors, 'new_password') ?>
            <?= password_strength('new_password') ?></div>
          <div class="field"><label class="field__label" for="confirm_password">Confirm new password</label>
            <?= password_input('confirm_password', $errors, 'autocomplete="new-password" data-match="new_password" data-msg-required="Type the new password again."') ?>
            <?= field_error($errors, 'confirm_password') ?></div>
          <button class="btn btn--block" type="submit" data-loading-text="Saving…"><span class="btn__spinner" aria-hidden="true"></span><span class="btn__label">Save password</span></button>
        </form>
        <p class="auth-switch"><a href="<?= e(url('log_out.php')) ?>">Sign out</a></p>
      </div>
    </main>
  </div>
  <script src="<?= e(asset('assets/js/flowborn.js')) ?>" defer></script>
</body>
</html>

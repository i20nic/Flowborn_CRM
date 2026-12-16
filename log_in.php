<?php
require __DIR__ . '/includes/bootstrap.php';

if (is_logged_in()) {
    redirect('dashboard.php');
}

$errors = take_flash('errors', []);
$old    = take_flash('old', []);
$notice = take_flash('notice');
$page_title = 'Log in';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <?php include __DIR__ . '/includes/head.php'; ?>
  <link rel="stylesheet" href="<?= e(asset('assets/css/auth.css')) ?>">
</head>

<body>
  <div class="auth-layout">
    <?php include __DIR__ . '/includes/auth_brand.php'; ?>

    <main class="auth-panel">
      <div class="auth-card">
        <div class="auth-card__brand">
          <span class="brand"><?= schema_ready() ? shop_logo() : brand_mark() ?><span class="brand__name"><?= e(schema_ready() ? shop_name() : 'Flowborn') ?></span></span>
        </div>

        <header class="auth-card__header">
          <h1>Welcome back</h1>
          <p>Staff sign-in for the shop back office.</p>
        </header>

        <?php if ($notice): ?>
          <div class="alert alert--info" role="status"><?= icon('info') ?><p><?= e($notice) ?></p></div>
        <?php endif; ?>
        <?php if (isset($errors['form'])): ?>
          <div class="alert alert--error" role="alert"><?= icon('alert-circle') ?><p><?= e($errors['form']) ?></p></div>
        <?php endif; ?>

        <form action="login_process.php" method="POST" class="form" data-validate>
          <?= csrf_field() ?>

          <div class="field">
            <label class="field__label" for="identifier">Email or phone</label>
            <div class="input-group">
              <span class="input-group__icon"><?= icon('mail') ?></span>
              <input class="input" id="identifier" name="identifier" type="text" required
                     autocomplete="username" inputmode="email" autocapitalize="none" spellcheck="false"
                     placeholder="you@example.com" value="<?= e($old['identifier'] ?? '') ?>"
                     data-msg-required="Please enter your email or phone number."
                     <?= field_aria($errors, 'identifier') ?>>
            </div>
            <?= field_error($errors, 'identifier') ?>
          </div>

          <div class="field">
            <label class="field__label" for="password">Password</label>
            <?= password_input('password', $errors, 'autocomplete="current-password" data-msg-required="Please enter your password."') ?>
            <?= field_error($errors, 'password') ?>
          </div>

          <button type="submit" class="btn btn--block" data-loading-text="Logging in…">
            <span class="btn__spinner" aria-hidden="true"></span>
            <span class="btn__label">Log in</span>
            <?= icon('arrow-right', 'icon btn__icon') ?>
          </button>
        </form>

        <p class="auth-switch">Staff accounts are created by the shop owner. Shopping with us? <a href="shop/">Visit the shop</a></p>
      </div>
    </main>
  </div>

  <script src="<?= e(asset('assets/js/flowborn.js')) ?>" defer></script>
</body>
</html>

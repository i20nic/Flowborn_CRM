<?php
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/shop_layout.php';
shop_require_ready();

$next = safe_next(input('next'), url('shop/account.php'));
if (current_customer()) {
    redirect($next);
}

if (is_post()) {
    require_csrf();
    $email = strtolower(input('email'));
    $password = (string) ($_POST['password'] ?? '');
    $back = url('shop/login.php' . ($next !== url('shop/account.php') ? '?next=' . rawurlencode($next) : ''));
    if ($email === '' || $password === '') {
        flash('errors', ['form' => 'Enter your email and password.']);
        flash('old', ['email' => $email]);
        redirect($back);
    }
    if (($m = login_locked_minutes('customer', $email)) > 0) {
        flash('errors', ['form' => 'Too many failed attempts. Please wait ' . $m . ' minute' . ($m === 1 ? '' : 's') . '.']);
        flash('old', ['email' => $email]);
        redirect($back);
    }
    $c = db_one("SELECT * FROM customers WHERE email = ? AND password_hash IS NOT NULL", [$email]);
    $ok = $c && password_verify($password, $c['password_hash']) && $c['status'] === 'active';
    record_login_attempt('customer', $email, $ok);
    if (!$ok) {
        flash('errors', ['form' => 'That email and password don\'t match an active account.']);
        flash('old', ['email' => $email]);
        redirect($back);
    }
    session_regenerate_id(true);
    $_SESSION['customer_id'] = (int) $c['id'];
    db_exec('UPDATE customers SET last_login_at = NOW() WHERE id = ?', [(int) $c['id']]);
    redirect($next);
}

$errors = take_flash('errors', []);
$old = take_flash('old', []);
$notice = take_flash('notice');
shop_header('Sign in', 'account');
?>
<div class="container section narrow">
  <h1 class="page-title">Sign in</h1>
  <?php if ($notice): ?><div class="alert alert--info"><?= icon('info') ?><p><?= e($notice) ?></p></div><?php endif; ?>
  <?php if (isset($errors['form'])): ?><div class="alert alert--error" role="alert"><?= icon('alert-circle') ?><p><?= e($errors['form']) ?></p></div><?php endif; ?>
  <form method="post" class="card form" data-validate novalidate>
    <?= csrf_field() ?><input type="hidden" name="next" value="<?= e($next) ?>">
    <div class="field"><label class="field__label" for="email">Email</label>
      <input class="input" id="email" name="email" type="email" required autocomplete="email" value="<?= e($old['email'] ?? '') ?>"><?= field_error([], 'email') ?></div>
    <div class="field"><label class="field__label" for="password">Password</label>
      <?= password_input('password', [], 'autocomplete="current-password"') ?><?= field_error([], 'password') ?></div>
    <button class="btn btn--block" type="submit" data-loading-text="Signing in…"><span class="btn__spinner" aria-hidden="true"></span><span class="btn__label">Sign in</span></button>
    <p class="auth-switch">New here? <a href="<?= e(url('shop/register.php')) ?>">Create an account</a></p>
    <p class="field__hint">Forgot your password? Contact the shop<?= setting('contact_phone') !== '' ? ' at ' . e(setting('contact_phone')) : '' ?> and we will help you. You can still order as a guest.</p>
  </form>
</div>
<?php shop_footer(); ?>

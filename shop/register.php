<?php
// Customer (storefront) registration. Creates a row in `customers`, never a back-office account.
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/shop_layout.php';
shop_require_ready();

if (current_customer()) {
    redirect(url('shop/account.php'));
}

if (is_post()) {
    require_csrf();
    $in = ['full_name' => input('full_name'), 'email' => strtolower(input('email')), 'phone' => input('phone')];
    $password = (string) ($_POST['password'] ?? '');
    $confirm = (string) ($_POST['confirm_password'] ?? '');
    $errors = [];
    if ($in['full_name'] === '' || mb_strlen($in['full_name']) > 150) $errors['full_name'] = 'Enter your full name.';
    if (!filter_var($in['email'], FILTER_VALIDATE_EMAIL) || strlen($in['email']) > 255) $errors['email'] = 'Enter a valid email address.';
    if (!preg_match('/^[0-9+()\-\s]{7,30}$/', $in['phone'])) $errors['phone'] = 'Enter a valid mobile number.';
    if ($policy = password_policy_error($password, [$in['email'], $in['full_name']])) $errors['password'] = $policy;
    if ($confirm !== $password) $errors['confirm_password'] = 'The passwords do not match.';
    if (!isset($_POST['terms'])) $errors['terms'] = 'Please agree to continue.';

    if (!$errors) {
        $existing = db_one('SELECT id, password_hash FROM customers WHERE email = ?', [$in['email']]);
        if ($existing && $existing['password_hash'] !== null) {
            $errors['email'] = 'An account with this email already exists. Sign in instead.';
        } else {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $id = db_transaction(function () use ($existing, $in, $hash) {
                if ($existing) {
                    // The email was used for an earlier guest checkout. Email ownership is not verified,
                    // so the new account does not inherit those orders: the guest record keeps its
                    // orders and notes, and gives up the email (orders keep their own copy of it).
                    db_exec('UPDATE customers SET email = NULL, notes = CONCAT_WS(\'\n\', notes, ?) WHERE id = ? AND password_hash IS NULL',
                        ['Email ' . $in['email'] . ' moved to a new shop account on ' . date('Y-m-d') . '.', (int) $existing['id']]);
                }
                return db_exec('INSERT INTO customers (full_name, email, phone, password_hash) VALUES (?, ?, ?, ?)',
                    [$in['full_name'], $in['email'], $in['phone'], $hash]);
            });
            session_regenerate_id(true);
            $_SESSION['customer_id'] = $id;
            db_exec('UPDATE customers SET last_login_at = NOW() WHERE id = ?', [$id]);
            flash('success', 'Welcome to ' . shop_name() . '! Your account is ready.');
            redirect(url('shop/account.php'));
        }
    }
    flash('errors', $errors);
    flash('old', $in);
    redirect(url('shop/register.php'));
}

$errors = take_flash('errors', []);
$old = take_flash('old', []);
shop_header('Create an account', 'account');
?>
<div class="container section narrow">
  <h1 class="page-title">Create an account</h1>
  <p class="text-muted">Save your details for faster checkout and see all your orders in one place.</p>
  <form method="post" class="card form" data-validate novalidate>
    <?= csrf_field() ?>
    <div class="field"><label class="field__label" for="full_name">Full name</label>
      <input class="input" id="full_name" name="full_name" required maxlength="150" autocomplete="name" value="<?= e($old['full_name'] ?? '') ?>"<?= field_aria($errors, 'full_name') ?>><?= field_error($errors, 'full_name') ?></div>
    <div class="form-row">
      <div class="field"><label class="field__label" for="email">Email</label>
        <input class="input" id="email" name="email" type="email" required maxlength="255" autocomplete="email" value="<?= e($old['email'] ?? '') ?>"<?= field_aria($errors, 'email') ?>><?= field_error($errors, 'email') ?></div>
      <div class="field"><label class="field__label" for="phone">Mobile number</label>
        <input class="input" id="phone" name="phone" type="tel" required maxlength="30" autocomplete="tel" pattern="[0-9+\(\)\-\s]{7,30}" value="<?= e($old['phone'] ?? '') ?>" data-msg-pattern="Use digits, spaces, + or -."<?= field_aria($errors, 'phone') ?>><?= field_error($errors, 'phone') ?></div>
    </div>
    <div class="field"><label class="field__label" for="password">Password</label>
      <?= password_input('password', $errors, 'autocomplete="new-password" maxlength="72"') ?><?= field_error($errors, 'password') ?><?= password_strength('password') ?></div>
    <div class="field"><label class="field__label" for="confirm_password">Confirm password</label>
      <?= password_input('confirm_password', $errors, 'autocomplete="new-password" data-match="password"') ?><?= field_error($errors, 'confirm_password') ?></div>
    <div class="field"><label class="check"><input type="checkbox" id="terms" name="terms" value="1" required data-msg-required="Please agree to continue."<?= field_aria($errors, 'terms') ?>>
      <span>I agree that <?= e(shop_name()) ?> may use my details to process my orders.</span></label><?= field_error($errors, 'terms') ?></div>
    <button class="btn btn--block" type="submit" data-loading-text="Creating account…"><span class="btn__spinner" aria-hidden="true"></span><span class="btn__label">Create account</span></button>
    <p class="auth-switch">Already have an account? <a href="<?= e(url('shop/login.php')) ?>">Sign in</a></p>
  </form>
</div>
<?php shop_footer(); ?>

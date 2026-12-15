<?php
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/shop_layout.php';
shop_require_ready();

$customer = require_customer();
$cid = (int) $customer['id'];

if (is_post()) {
    require_csrf();
    $action = input('action');
    $errors = [];
    if ($action === 'profile') {
        $in = ['full_name' => input('full_name'), 'phone' => input('phone'), 'address' => input('address')];
        if ($in['full_name'] === '' || mb_strlen($in['full_name']) > 150) $errors['full_name'] = 'Enter your full name.';
        if (!preg_match('/^[0-9+()\-\s]{7,30}$/', $in['phone'])) $errors['phone'] = 'Enter a valid mobile number.';
        if (mb_strlen($in['address']) > 1000) $errors['address'] = 'Keep the address under 1,000 characters.';
        if (!$errors) {
            db_exec('UPDATE customers SET full_name = ?, phone = ?, address = ? WHERE id = ?', [$in['full_name'], $in['phone'], $in['address'] ?: null, $cid]);
            flash('success', 'Your details were saved.');
            redirect(url('shop/account.php'));
        }
        flash('old', $in);
    } elseif ($action === 'password') {
        $current = (string) ($_POST['current_password'] ?? '');
        $new = (string) ($_POST['new_password'] ?? '');
        if (!password_verify($current, $customer['password_hash'])) $errors['current_password'] = 'That is not your current password.';
        if ($p = password_policy_error($new, [$customer['email'], $customer['full_name']])) $errors['new_password'] = $p;
        if (($_POST['confirm_password'] ?? '') !== $new) $errors['confirm_password'] = 'The passwords do not match.';
        if (!$errors) {
            db_exec('UPDATE customers SET password_hash = ? WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), $cid]);
            session_regenerate_id(true);
            flash('success', 'Password changed.');
            redirect(url('shop/account.php'));
        }
    }
    flash('errors', $errors);
    redirect(url('shop/account.php#' . ($action === 'password' ? 'password' : 'details')));
}

$errors = take_flash('errors', []);
$old = take_flash('old', []);
$orders = db_all('SELECT order_number, access_token, status, payment_status, total, created_at FROM orders WHERE customer_id = ? ORDER BY created_at DESC LIMIT 50', [$cid]);

shop_header('My account', 'account');
?>
<div class="container section">
  <div class="section__head"><div><p class="eyebrow">My account</p><h1 class="page-title">Hello, <?= e(explode(' ', $customer['full_name'])[0]) ?></h1></div>
    <form method="post" action="<?= e(url('shop/logout.php')) ?>"><?= csrf_field() ?><button class="btn btn--outline btn--sm" type="submit"><?= icon('log-out', 'icon icon--sm') ?>Sign out</button></form></div>

  <section class="card card--flush">
    <div class="card__header card__header--pad"><h2 class="card__title">My orders</h2></div>
    <?php if (!$orders): ?>
      <?= empty_state('bag', 'No orders yet', 'Orders you place while signed in appear here.', '<a class="btn btn--sm" href="' . e(url('shop/products.php')) . '">Shop flowers</a>') ?>
    <?php else: ?>
      <div class="table-wrap"><table class="table table--stack">
        <thead><tr><th>Order</th><th>Date</th><th>Status</th><th>Payment</th><th class="num">Total</th></tr></thead>
        <tbody><?php foreach ($orders as $o): ?>
          <tr><td data-label="Order"><a href="<?= e(url('shop/order.php?no=' . rawurlencode($o['order_number']) . '&t=' . $o['access_token'])) ?>"><?= e($o['order_number']) ?></a></td>
            <td data-label="Date"><?= e(fmt_date($o['created_at'])) ?></td><td data-label="Status"><?= status_badge($o['status']) ?></td>
            <td data-label="Payment"><?= status_badge($o['payment_status']) ?></td><td data-label="Total" class="num"><?= money($o['total']) ?></td></tr>
        <?php endforeach; ?></tbody>
      </table></div>
    <?php endif; ?>
  </section>

  <div class="split-2 section">
    <form method="post" class="card form" id="details" data-validate novalidate>
      <h2 class="card__title">My details</h2>
      <?= csrf_field() ?><input type="hidden" name="action" value="profile">
      <div class="field"><label class="field__label" for="full_name">Full name</label>
        <input class="input" id="full_name" name="full_name" required maxlength="150" value="<?= e($old['full_name'] ?? $customer['full_name']) ?>"<?= field_aria($errors, 'full_name') ?>><?= field_error($errors, 'full_name') ?></div>
      <div class="field"><label class="field__label" for="acc_email">Email</label><input class="input" id="acc_email" type="email" value="<?= e($customer['email']) ?>" disabled></div>
      <div class="field"><label class="field__label" for="phone">Mobile number</label>
        <input class="input" id="phone" name="phone" type="tel" required maxlength="30" value="<?= e($old['phone'] ?? $customer['phone']) ?>"<?= field_aria($errors, 'phone') ?>><?= field_error($errors, 'phone') ?></div>
      <div class="field"><label class="field__label" for="address">Delivery address</label>
        <textarea class="textarea textarea--short" id="address" name="address" maxlength="1000"<?= field_aria($errors, 'address') ?>><?= e($old['address'] ?? $customer['address']) ?></textarea><?= field_error($errors, 'address') ?></div>
      <button class="btn" type="submit">Save details</button>
    </form>
    <form method="post" class="card form" id="password" data-validate novalidate>
      <h2 class="card__title">Change password</h2>
      <?= csrf_field() ?><input type="hidden" name="action" value="password">
      <div class="field"><label class="field__label" for="current_password">Current password</label><?= password_input('current_password', $errors, 'autocomplete="current-password"') ?><?= field_error($errors, 'current_password') ?></div>
      <div class="field"><label class="field__label" for="new_password">New password</label><?= password_input('new_password', $errors, 'autocomplete="new-password" maxlength="72"') ?><?= field_error($errors, 'new_password') ?><?= password_strength('new_password') ?></div>
      <div class="field"><label class="field__label" for="confirm_password">Confirm new password</label><?= password_input('confirm_password', $errors, 'autocomplete="new-password" data-match="new_password"') ?><?= field_error($errors, 'confirm_password') ?></div>
      <button class="btn" type="submit">Change password</button>
    </form>
  </div>
</div>
<?php shop_footer(); ?>

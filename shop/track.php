<?php
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/shop_layout.php';
shop_require_ready();

if (is_post()) {
    require_csrf();
    $number = strtoupper(input('order_number'));
    $contact = strtolower(input('contact'));
    $old = ['order_number' => $number, 'contact' => $contact];
    if ($number === '' || $contact === '') {
        flash('errors', ['form' => 'Enter your order number and the phone or email you used.']);
        flash('old', $old);
        redirect(url('shop/track.php'));
    }
    // Throttle guessing with the login-attempt table (customer scope).
    if (login_locked_minutes('customer', 'track:' . client_ip()) > 0) {
        flash('errors', ['form' => 'Too many attempts. Please wait a few minutes and try again.']);
        redirect(url('shop/track.php'));
    }
    $order = db_one('SELECT order_number, access_token, customer_phone, customer_email FROM orders WHERE order_number = ?', [$number]);
    $digits = fn($s) => preg_replace('/\D/', '', (string) $s);
    $match = $order && (
        ($order['customer_email'] && hash_equals(strtolower($order['customer_email']), $contact))
        || (strlen($digits($contact)) >= 7 && substr($digits($order['customer_phone']), -10) === substr($digits($contact), -10))
    );
    record_login_attempt('customer', 'track:' . client_ip(), (bool) $match);
    if ($match) {
        redirect(url('shop/order.php?no=' . rawurlencode($order['order_number']) . '&t=' . $order['access_token']));
    }
    flash('errors', ['form' => 'We could not find an order with those details. Check the order number and contact information.']);
    flash('old', $old);
    redirect(url('shop/track.php'));
}

$errors = take_flash('errors', []);
$old = take_flash('old', []);
$customer = current_customer();
$recent = [];
foreach (array_slice($_SESSION['my_orders'] ?? [], -5, 5, true) as $no => $tok) {
    $recent[] = ['no' => (string) $no, 't' => (string) $tok];
}

shop_header('Track your order', 'track');
?>
<div class="container section narrow">
  <h1 class="page-title">Track your order</h1>
  <p class="text-muted">Enter the order number from your confirmation and the mobile number or email you used at checkout.</p>
  <?php if (isset($errors['form'])): ?><div class="alert alert--error" role="alert"><?= icon('alert-circle') ?><p><?= e($errors['form']) ?></p></div><?php endif; ?>
  <form method="post" class="card form" data-validate novalidate>
    <?= csrf_field() ?>
    <div class="field"><label class="field__label" for="order_number">Order number</label>
      <input class="input" id="order_number" name="order_number" required maxlength="20" placeholder="FB<?= date('ymd') ?>-XXXXX" autocapitalize="characters" value="<?= e($old['order_number'] ?? '') ?>" data-msg-required="Enter your order number."><?= field_error([], 'order_number') ?></div>
    <div class="field"><label class="field__label" for="contact">Mobile number or email</label>
      <input class="input" id="contact" name="contact" required maxlength="255" value="<?= e($old['contact'] ?? '') ?>" data-msg-required="Enter your mobile number or email."><?= field_error([], 'contact') ?></div>
    <button class="btn" type="submit">Find my order<?= icon('arrow-right', 'icon btn__icon') ?></button>
  </form>
  <?php if ($recent): ?>
    <section class="section"><h2 class="h-sm">Orders from this device</h2>
      <ul class="link-list"><?php foreach (array_reverse($recent) as $r): ?>
        <li><a href="<?= e(url('shop/order.php?no=' . rawurlencode($r['no']) . '&t=' . rawurlencode($r['t']))) ?>"><?= e($r['no']) ?><?= icon('chevron-right', 'icon icon--sm') ?></a></li>
      <?php endforeach; ?></ul></section>
  <?php endif; ?>
  <?php if ($customer): ?><p class="small"><a href="<?= e(url('shop/account.php')) ?>">See all orders in your account</a></p><?php endif; ?>
</div>
<?php shop_footer(); ?>

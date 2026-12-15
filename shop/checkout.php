<?php
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/shop_layout.php';
shop_require_ready();

$customer = current_customer();
$methods = enabled_payment_methods();
$fulfilments = array_filter(['delivery' => setting_on('delivery_enabled'), 'pickup' => setting_on('pickup_enabled')]);
$feeCents = to_cents(setting('delivery_fee', '0.00')) ?? 0;

if (is_post()) {
    require_csrf();
    $lines = cart_lines($notices);
    if (!$lines) {
        flash('error', 'Your cart is empty.');
        redirect(url('shop/cart.php'));
    }
    if ($notices) {
        flash('warning', implode(' ', $notices) . ' Please review your cart.');
        redirect(url('shop/cart.php'));
    }
    $in = [
        'full_name' => input('full_name'), 'email' => strtolower(input('email')), 'phone' => input('phone'),
        'fulfillment' => input('fulfillment'), 'delivery_address' => input('delivery_address'),
        'preferred_date' => input('preferred_date'), 'notes' => input('notes'), 'payment_method' => input('payment_method'),
    ];
    $errors = [];
    if ($in['full_name'] === '' || mb_strlen($in['full_name']) > 150) $errors['full_name'] = 'Enter your full name.';
    if (!preg_match('/^[0-9+()\-\s]{7,30}$/', $in['phone'])) $errors['phone'] = 'Enter a mobile number we can call or text.';
    if ($in['email'] !== '' && (!filter_var($in['email'], FILTER_VALIDATE_EMAIL) || strlen($in['email']) > 255)) $errors['email'] = 'Enter a valid email address or leave it blank.';
    if (!isset($fulfilments[$in['fulfillment']])) $errors['fulfillment'] = 'Choose delivery or pickup.';
    if ($in['fulfillment'] === 'delivery' && mb_strlen($in['delivery_address']) < 10) $errors['delivery_address'] = 'Enter the complete delivery address.';
    if ($in['preferred_date'] !== '') {
        $d = DateTime::createFromFormat('Y-m-d', $in['preferred_date']);
        if (!$d || $d->format('Y-m-d') !== $in['preferred_date'] || $in['preferred_date'] < date('Y-m-d') || $in['preferred_date'] > date('Y-m-d', strtotime('+90 days'))) {
            $errors['preferred_date'] = 'Choose a date from today up to 90 days ahead.';
        }
    }
    if (mb_strlen($in['notes']) > 1000) $errors['notes'] = 'Keep notes under 1,000 characters.';
    if (!isset($methods[$in['payment_method']])) $errors['payment_method'] = 'Choose a payment method.';

    if (!$errors) {
        try {
            $created = db_transaction(function () use ($in, $customer, $lines) {
                $customerId = $customer ? (int) $customer['id'] : null;
                if (!$customerId) {
                    // Guest checkout: reuse a guest record with the same email, otherwise create one.
                    // Orders are never attached to a registered account by email alone.
                    $guest = $in['email'] !== '' ? db_one('SELECT id, password_hash FROM customers WHERE email = ?', [$in['email']]) : null;
                    if ($guest && $guest['password_hash'] === null) {
                        $customerId = (int) $guest['id'];
                    } elseif (!$guest) {
                        $customerId = db_exec('INSERT INTO customers (full_name, email, phone, address) VALUES (?, ?, ?, ?)',
                            [$in['full_name'], $in['email'] ?: null, $in['phone'], $in['fulfillment'] === 'delivery' ? $in['delivery_address'] : null]);
                    }
                }
                $items = [];
                foreach ($lines as $l) $items[(int) $l['product']['id']] = $l['qty'];
                return order_create([
                    'customer_id' => $customerId, 'customer_name' => $in['full_name'], 'customer_email' => $in['email'],
                    'customer_phone' => $in['phone'], 'fulfillment' => $in['fulfillment'], 'delivery_address' => $in['delivery_address'],
                    'preferred_date' => $in['preferred_date'], 'notes' => $in['notes'], 'payment_method' => $in['payment_method'],
                ], $items, 'storefront', null);
            });
            cart_set([]);
            $_SESSION['my_orders'][$created['order_number']] = $created['access_token'];
            flash('success', 'Thank you! Your order ' . $created['order_number'] . ' has been placed.');
            redirect(url('shop/order.php?no=' . rawurlencode($created['order_number']) . '&t=' . $created['access_token']));
        } catch (ServiceError $e) {
            flash('error', $e->getMessage());
        }
    }
    flash('errors', $errors);
    flash('old', $in);
    redirect(url('shop/checkout.php'));
}

$lines = cart_lines($notices);
if (!$lines) {
    redirect(url('shop/cart.php'));
}
$errors = take_flash('errors', []);
$old = take_flash('old', []);
$v = fn(string $k, string $d = '') => $old[$k] ?? $d;
$subtotal = array_sum(array_column($lines, 'total'));
$defaultFul = $v('fulfillment', array_key_first($fulfilments) ?? 'pickup');

shop_header('Checkout', 'cart');
?>
<div class="container section">
  <h1 class="page-title">Checkout</h1>
  <?php if (!$customer): ?><p class="text-muted">Have an account? <a href="<?= e(url('shop/login.php?next=' . rawurlencode(url('shop/checkout.php')))) ?>">Sign in</a> to save your details. You can also check out as a guest.</p><?php endif; ?>
  <?php if (!$methods || !$fulfilments): ?>
    <div class="alert alert--warning"><?= icon('alert-triangle') ?><p>Online ordering is temporarily unavailable. Please contact the shop.</p></div>
  <?php else: ?>
  <form method="post" class="checkout" data-validate novalidate>
    <?= csrf_field() ?>
    <div class="stack">
      <?php if ($errors): ?><div class="alert alert--error" role="alert"><?= icon('alert-circle') ?><p>Please check the highlighted fields.</p></div><?php endif; ?>
      <section class="card form">
        <h2 class="card__title">Your details</h2>
        <div class="field"><label class="field__label" for="full_name">Full name</label>
          <input class="input" id="full_name" name="full_name" required maxlength="150" autocomplete="name" value="<?= e($v('full_name', $customer['full_name'] ?? '')) ?>" data-msg-required="Enter your full name."<?= field_aria($errors, 'full_name') ?>><?= field_error($errors, 'full_name') ?></div>
        <div class="form-row">
          <div class="field"><label class="field__label" for="phone">Mobile number</label>
            <input class="input" id="phone" name="phone" type="tel" required maxlength="30" autocomplete="tel" pattern="[0-9+\(\)\-\s]{7,30}" placeholder="09XX XXX XXXX" value="<?= e($v('phone', $customer['phone'] ?? '')) ?>"
                   data-msg-required="Enter a mobile number." data-msg-pattern="Use digits, spaces, + or -."<?= field_aria($errors, 'phone') ?>><?= field_error($errors, 'phone') ?></div>
          <div class="field"><label class="field__label" for="email">Email <span class="text-muted">optional</span></label>
            <input class="input" id="email" name="email" type="email" maxlength="255" autocomplete="email" value="<?= e($v('email', $customer['email'] ?? '')) ?>"<?= field_aria($errors, 'email') ?>><?= field_error($errors, 'email') ?></div>
        </div>
      </section>

      <section class="card form">
        <h2 class="card__title">Delivery or pickup</h2>
        <fieldset class="field"><legend class="field__label">How would you like to receive your order?</legend>
          <div class="option-cards">
            <?php if (isset($fulfilments['delivery'])): ?>
              <label class="option-card"><input type="radio" name="fulfillment" value="delivery" required<?= $defaultFul === 'delivery' ? ' checked' : '' ?> data-show="delivery-fields">
                <span class="option-card__body"><?= icon('truck') ?><strong>Delivery</strong><span class="text-muted small"><?= $feeCents ? money($feeCents, true) : 'Free' ?><?= setting('delivery_area_note') !== '' ? ' · ' . e(setting('delivery_area_note')) : '' ?></span></span></label>
            <?php endif; ?>
            <?php if (isset($fulfilments['pickup'])): ?>
              <label class="option-card"><input type="radio" name="fulfillment" value="pickup" required<?= $defaultFul === 'pickup' ? ' checked' : '' ?>>
                <span class="option-card__body"><?= icon('store') ?><strong>Store pickup</strong><span class="text-muted small">Free<?= setting('shop_address') !== '' ? ' · ' . e(setting('shop_address')) : '' ?></span></span></label>
            <?php endif; ?>
          </div><?= field_error($errors, 'fulfillment') ?></fieldset>
        <div class="field" id="delivery-fields"<?= $defaultFul === 'delivery' ? '' : ' hidden' ?>><label class="field__label" for="delivery_address">Delivery address</label>
          <textarea class="textarea textarea--short" id="delivery_address" name="delivery_address" maxlength="1000" autocomplete="street-address" placeholder="House no., street, barangay, city, landmark"<?= field_aria($errors, 'delivery_address') ?>><?= e($v('delivery_address', $customer['address'] ?? '')) ?></textarea><?= field_error($errors, 'delivery_address') ?></div>
        <div class="field"><label class="field__label" for="preferred_date">Preferred date <span class="text-muted">optional</span></label>
          <input class="input input--narrow" id="preferred_date" name="preferred_date" type="date" min="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d', strtotime('+90 days')) ?>" value="<?= e($v('preferred_date')) ?>"<?= field_aria($errors, 'preferred_date') ?>><?= field_error($errors, 'preferred_date') ?></div>
        <?php if (setting('pickup_note') !== ''): ?><p class="field__hint"><?= e(setting('pickup_note')) ?></p><?php endif; ?>
        <div class="field"><label class="field__label" for="notes">Notes and card message <span class="text-muted">optional</span></label>
          <textarea class="textarea textarea--short" id="notes" name="notes" maxlength="1000" placeholder="e.g. Message for the card, preferred colours"<?= field_aria($errors, 'notes') ?>><?= e($v('notes')) ?></textarea><?= field_error($errors, 'notes') ?></div>
      </section>

      <section class="card form">
        <h2 class="card__title">Payment</h2>
        <fieldset class="field"><legend class="field__label">Payment method</legend>
          <div class="option-cards">
            <?php foreach ($methods as $k => $l): ?>
              <label class="option-card"><input type="radio" name="payment_method" value="<?= $k ?>" required<?= $v('payment_method', array_key_first($methods)) === $k ? ' checked' : '' ?>>
                <span class="option-card__body"><?= icon($k === 'cash' ? 'wallet' : ($k === 'gcash' ? 'phone' : 'credit-card')) ?><strong><?= e($l) ?></strong>
                  <span class="text-muted small"><?= $k === 'cash' ? 'Pay on pickup or delivery' : 'Send payment, then upload your receipt' ?></span></span></label>
            <?php endforeach; ?>
          </div><?= field_error($errors, 'payment_method') ?></fieldset>
        <p class="field__hint">For GCash and bank transfer, you will see the account details after placing your order. Your payment is confirmed once our staff verify it.</p>
      </section>
    </div>

    <aside class="card cart__summary">
      <h2 class="card__title">Order summary</h2>
      <ul class="summary-list">
        <?php foreach ($lines as $l): ?><li><span><?= e($l['product']['name']) ?> <span class="text-muted">× <?= (int) $l['qty'] ?></span></span><span><?= money($l['total'], true) ?></span></li><?php endforeach; ?>
      </ul>
      <dl class="totals totals--flush">
        <dt>Subtotal</dt><dd><?= money($subtotal, true) ?></dd>
        <dt>Delivery</dt><dd data-delivery-fee="<?= $feeCents ?>"><?= $defaultFul === 'delivery' ? money($feeCents, true) : money(0, true) ?></dd>
        <dt class="totals__grand">Total</dt><dd class="totals__grand" data-total data-subtotal="<?= $subtotal ?>"><?= money($subtotal + ($defaultFul === 'delivery' ? $feeCents : 0), true) ?></dd>
      </dl>
      <button class="btn btn--block" type="submit" data-loading-text="Placing order…"><span class="btn__spinner" aria-hidden="true"></span><span class="btn__label">Place order</span></button>
      <p class="field__hint">Stock is reserved for you once the shop confirms your order.</p>
    </aside>
  </form>
  <?php endif; ?>
</div>
<?php shop_footer(); ?>

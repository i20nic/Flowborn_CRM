<?php
// Order confirmation and tracking page. Access needs the order number and its secret token
// (from the confirmation link, the Track page, or the customer's account).
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/shop_layout.php';
shop_require_ready();

$number = input('no');
$token = input('t');
$order = $number !== '' ? db_one('SELECT * FROM orders WHERE order_number = ?', [$number]) : null;
$customer = current_customer();
$owns = $order && $customer && (int) $order['customer_id'] === (int) $customer['id'] && $customer['password_hash'] !== null;
if (!$order || (!$owns && ($token === '' || !hash_equals($order['access_token'], $token)))) {
    http_response_code(404);
    shop_header('Order not found', 'track');
    echo '<div class="container section"><div class="card">' . empty_state('search', 'We could not find that order', 'Check the link, or look it up with your order number and phone.',
        '<a class="btn btn--sm" href="' . e(url('shop/track.php')) . '">Track an order</a>') . '</div></div>';
    shop_footer();
    exit();
}
$self = url('shop/order.php?no=' . rawurlencode($order['order_number']) . '&t=' . $order['access_token']);
$id = (int) $order['id'];
$online = in_array($order['payment_method'], ['gcash', 'bank_transfer'], true);
$closed = in_array($order['status'], ['cancelled', 'rejected', 'delivered'], true);
$canPay = $online && !$closed && $order['payment_status'] === 'unpaid';
$canCancel = $order['status'] === 'pending' && $order['payment_status'] === 'unpaid';

if (is_post()) {
    require_csrf();
    if (input('action') === 'cancel' && $canCancel) {
        try {
            order_change_status($id, 'cancelled', 'Cancelled by customer' . (input('reason') !== '' ? ': ' . mb_substr(input('reason'), 0, 300) : ''), null);
            flash('success', 'Your order has been cancelled.');
        } catch (ServiceError $e) {
            flash('error', $e->getMessage());
        }
        redirect($self);
    }
    if (input('action') === 'pay' && $canPay) {
        $ref = strtoupper(preg_replace('/\s+/', '', input('reference_number')));
        $errors = [];
        if (!preg_match('/^[A-Z0-9\-]{6,40}$/', $ref)) $errors['reference_number'] = 'Enter the reference number from your receipt (6–40 letters or numbers).';
        if (!upload_present($_FILES['proof'] ?? null)) $errors['proof'] = 'Attach a screenshot or photo of your payment receipt.';
        $path = null;
        if (!$errors) {
            [$path, $err] = store_image_upload($_FILES['proof'], 'payment_proofs', true);
            if ($err) $errors['proof'] = $err;
        }
        if (!$errors) {
            try {
                payment_submit_proof($id, $ref, $path);
                flash('success', 'Thank you! We received your payment details and will verify them shortly.');
                redirect($self);
            } catch (ServiceError $e) {
                delete_upload($path);
                $errors['reference_number'] = $e->getMessage();
            }
        }
        flash('errors', $errors);
        flash('old', ['reference_number' => $ref]);
        redirect($self . '#pay');
    }
    redirect($self);
}

$errors = take_flash('errors', []);
$old = take_flash('old', []);
$items = db_all('SELECT * FROM order_items WHERE order_id = ? ORDER BY id', [$id]);
$history = db_all('SELECT to_status, note, created_at FROM order_status_history WHERE order_id = ? ORDER BY created_at, id', [$id]);
$payments = db_all('SELECT method, amount, reference_number, status, rejection_reason, submitted_at FROM payments WHERE order_id = ? ORDER BY id DESC', [$id]);
$lastRejected = $payments && $payments[0]['status'] === 'rejected' ? $payments[0] : null;

$steps = $order['fulfillment'] === 'pickup'
    ? ['pending', 'confirmed', 'preparing', 'ready_for_pickup', 'delivered']
    : ['pending', 'confirmed', 'preparing', 'out_for_delivery', 'delivered'];
$stepIndex = array_search($order['status'], $steps, true);

shop_header('Order ' . $order['order_number'], 'track');
?>
<div class="container section order-page">
  <div class="section__head"><div>
    <p class="eyebrow">Order <?= e($order['order_number']) ?></p>
    <h1 class="page-title"><?= in_array($order['status'], ['cancelled', 'rejected'], true) ? 'This order was ' . strtolower(label_of(ORDER_STATUSES, $order['status'])) : 'Thank you, ' . e(explode(' ', $order['customer_name'])[0]) ?></h1>
    <p class="text-muted">Placed <?= e(fmt_datetime($order['created_at'])) ?>. Bookmark this page to check your order status.</p>
  </div><div><?= status_badge($order['status']) ?> <?= status_badge($order['payment_status']) ?></div></div>

  <?php if ($stepIndex !== false): ?>
  <ol class="progress" aria-label="Order progress">
    <?php foreach ($steps as $i => $s): ?>
      <li class="progress__step<?= $i < $stepIndex ? ' is-done' : ($i === $stepIndex ? ' is-current' : '') ?>"<?= $i === $stepIndex ? ' aria-current="step"' : '' ?>>
        <span class="progress__dot"><?= $i < $stepIndex ? icon('check', 'icon icon--sm') : '' ?></span><span class="progress__label"><?= e($s === 'delivered' && $order['fulfillment'] === 'pickup' ? 'Picked up' : label_of(ORDER_STATUSES, $s)) ?></span></li>
    <?php endforeach; ?>
  </ol>
  <?php endif; ?>

  <div class="cart">
    <div class="stack">
      <?php if ($online && !$closed): ?>
      <section class="card" id="pay">
        <h2 class="card__title">Payment</h2>
        <?php if ($order['payment_status'] === 'paid'): ?>
          <div class="alert alert--success"><?= icon('check-circle') ?><p>Your payment has been verified. Thank you!</p></div>
        <?php elseif ($order['payment_status'] === 'pending_verification'): ?>
          <div class="alert alert--info"><?= icon('clock') ?><p>We received your payment details (ref <?= e($payments[0]['reference_number'] ?? '') ?>). Our staff will verify them shortly.</p></div>
        <?php elseif ($canPay): ?>
          <?php if ($lastRejected): ?><div class="alert alert--error"><?= icon('alert-circle') ?><p>Your previous payment could not be verified<?= $lastRejected['rejection_reason'] ? ': ' . e($lastRejected['rejection_reason']) : '' ?>. Please check and submit again.</p></div><?php endif; ?>
          <div class="pay-box">
            <p class="pay-box__amount">Amount to pay <strong><?= money($order['total']) ?></strong></p>
            <?php if ($order['payment_method'] === 'gcash'): ?>
              <dl class="details"><dt>Send via</dt><dd>GCash</dd><dt>Account name</dt><dd><?= e(setting('gcash_account_name', '—')) ?></dd><dt>GCash number</dt><dd><strong><?= e(setting('gcash_number', '—')) ?></strong></dd></dl>
            <?php else: ?>
              <dl class="details"><dt>Bank</dt><dd><?= e(setting('bank_name', '—')) ?></dd><dt>Account name</dt><dd><?= e(setting('bank_account_name', '—')) ?></dd><dt>Account number</dt><dd><strong><?= e(setting('bank_account_number', '—')) ?></strong></dd></dl>
            <?php endif; ?>
            <p class="small text-muted">Include <strong><?= e($order['order_number']) ?></strong> in the message if your app allows it.</p>
          </div>
          <form method="post" enctype="multipart/form-data" class="form" data-validate novalidate>
            <?= csrf_field() ?><input type="hidden" name="action" value="pay">
            <div class="field"><label class="field__label" for="reference_number">Reference number</label>
              <input class="input" id="reference_number" name="reference_number" required maxlength="40" autocomplete="off" value="<?= e($old['reference_number'] ?? '') ?>"
                     data-msg-required="Enter the reference number from your receipt."<?= field_aria($errors, 'reference_number') ?>><?= field_error($errors, 'reference_number') ?></div>
            <div class="field"><label class="field__label" for="proof">Receipt screenshot</label>
              <input class="input input--file" id="proof" name="proof" type="file" required <?= image_accept() ?> data-preview="proof-preview"
                     data-msg-required="Attach your receipt screenshot."<?= field_aria($errors, 'proof') ?>>
              <p class="field__hint">JPG, PNG or WebP, up to 5 MB. Only shop staff can see it.</p><?= field_error($errors, 'proof') ?>
              <div class="image-preview" id="proof-preview"></div></div>
            <button class="btn" type="submit" data-loading-text="Uploading…"><span class="btn__spinner" aria-hidden="true"></span><span class="btn__label">Submit payment</span></button>
          </form>
        <?php endif; ?>
      </section>
      <?php elseif ($order['payment_method'] === 'cash' && !$closed): ?>
      <section class="card"><h2 class="card__title">Payment</h2>
        <p>Please pay <strong><?= money($order['total']) ?></strong> in cash on <?= $order['fulfillment'] === 'pickup' ? 'pickup' : 'delivery' ?>.</p></section>
      <?php endif; ?>

      <section class="card card--flush">
        <div class="card__header card__header--pad"><h2 class="card__title">Items</h2></div>
        <ul class="summary-list summary-list--pad">
          <?php foreach ($items as $it): ?><li><span><?= e($it['product_name']) ?> <span class="text-muted">× <?= (int) $it['quantity'] ?></span></span><span><?= money($it['line_total']) ?></span></li><?php endforeach; ?>
        </ul>
        <dl class="totals">
          <dt>Subtotal</dt><dd><?= money($order['subtotal']) ?></dd>
          <?php if ($order['fulfillment'] === 'delivery'): ?><dt>Delivery</dt><dd><?= money($order['delivery_fee']) ?></dd><?php endif; ?>
          <?php if (to_cents($order['discount'])): ?><dt>Discount</dt><dd>-<?= money($order['discount']) ?></dd><?php endif; ?>
          <dt class="totals__grand">Total</dt><dd class="totals__grand"><?= money($order['total']) ?></dd>
        </dl>
      </section>
    </div>

    <aside class="stack">
      <section class="card">
        <h2 class="card__title"><?= $order['fulfillment'] === 'delivery' ? 'Delivery' : 'Pickup' ?></h2>
        <dl class="details">
          <dt>Name</dt><dd><?= e($order['customer_name']) ?></dd>
          <dt>Phone</dt><dd><?= e($order['customer_phone']) ?></dd>
          <?php if ($order['fulfillment'] === 'delivery'): ?><dt>Address</dt><dd><?= nl2br(e($order['delivery_address'] ?? '')) ?></dd>
          <?php elseif (setting('shop_address') !== ''): ?><dt>Pick up at</dt><dd><?= e(setting('shop_address')) ?></dd><?php endif; ?>
          <dt>Date</dt><dd><?= e($order['preferred_date'] ? fmt_date($order['preferred_date']) : 'As soon as possible') ?></dd>
          <dt>Payment</dt><dd><?= e(label_of(PAYMENT_METHODS, $order['payment_method'])) ?></dd>
        </dl>
      </section>
      <section class="card">
        <h2 class="card__title">Updates</h2>
        <ol class="timeline">
          <?php foreach (array_reverse($history) as $h): ?>
            <li class="timeline__item"><span class="timeline__dot"></span><div><strong><?= e(label_of(ORDER_STATUSES, $h['to_status'])) ?></strong><br>
              <small class="text-muted"><?= e(fmt_datetime($h['created_at'])) ?></small>
              <?php if ($h['note'] && in_array($h['to_status'], ['cancelled', 'rejected'], true)): ?><p class="small"><?= e($h['note']) ?></p><?php endif; ?></div></li>
          <?php endforeach; ?>
        </ol>
      </section>
      <?php if ($canCancel): ?>
      <section class="card">
        <h2 class="card__title">Need to cancel?</h2>
        <form method="post" class="form" data-confirm="Cancel order <?= e($order['order_number']) ?>?">
          <?= csrf_field() ?><input type="hidden" name="action" value="cancel">
          <div class="field"><label class="field__label" for="reason">Reason <span class="text-muted">optional</span></label><input class="input" id="reason" name="reason" maxlength="300"></div>
          <button class="btn btn--outline btn--sm" type="submit">Cancel order</button>
        </form>
      </section>
      <?php endif; ?>
      <?php if (setting('contact_phone') !== ''): ?><p class="small text-muted">Questions? Call or text <?= e(setting('contact_phone')) ?>.</p><?php endif; ?>
    </aside>
  </div>
</div>
<?php shop_footer(); ?>

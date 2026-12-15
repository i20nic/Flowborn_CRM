<?php
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/admin_layout.php';

$user = require_staff('orders.manage');
$uid = (int) $user['id'];

if (is_post()) {
    require_csrf();
    $in = [
        'customer_id' => input_int('customer_id'), 'full_name' => input('full_name'), 'email' => strtolower(input('email')),
        'phone' => input('phone'), 'fulfillment' => input('fulfillment'), 'delivery_address' => input('delivery_address'),
        'preferred_date' => input('preferred_date'), 'notes' => input('notes'), 'payment_method' => input('payment_method'),
        'discount' => input('discount', '0'),
    ];
    $qty = [];
    foreach ((array) ($_POST['qty'] ?? []) as $pid => $n) {
        if (is_string($n) && ctype_digit($n) && (int) $n > 0 && (int) $n <= 1000) $qty[(int) $pid] = (int) $n;
    }
    $errors = [];
    $customer = null;
    if ($in['customer_id'] > 0) {
        $customer = db_one("SELECT * FROM customers WHERE id = ? AND status = 'active'", [$in['customer_id']]);
        if (!$customer) $errors['customer_id'] = 'Choose a customer.';
    } else {
        if ($in['full_name'] === '' || mb_strlen($in['full_name']) > 150) $errors['full_name'] = 'Enter the customer\'s name.';
        if (!preg_match('/^[0-9+()\-\s]{7,30}$/', $in['phone'])) $errors['phone'] = 'Enter a valid phone number.';
        if ($in['email'] !== '' && !filter_var($in['email'], FILTER_VALIDATE_EMAIL)) $errors['email'] = 'Enter a valid email or leave it blank.';
    }
    if (!in_array($in['fulfillment'], ['delivery', 'pickup'], true)) $errors['fulfillment'] = 'Choose delivery or pickup.';
    if ($in['fulfillment'] === 'delivery' && $in['delivery_address'] === '' && !($customer['address'] ?? '')) $errors['delivery_address'] = 'Enter the delivery address.';
    if ($in['preferred_date'] !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $in['preferred_date']) || $in['preferred_date'] < date('Y-m-d'))) $errors['preferred_date'] = 'Choose today or a later date.';
    if (!isset(PAYMENT_METHODS[$in['payment_method']])) $errors['payment_method'] = 'Choose a payment method.';
    $discount = $in['discount'] === '' ? 0 : to_cents($in['discount']);
    if ($discount === null) $errors['discount'] = 'Enter a valid amount.';
    if (!$qty) $errors['items'] = 'Enter a quantity for at least one product.';

    if (!$errors) {
        try {
            $created = db_transaction(function () use ($in, $customer, $qty, $discount, $uid) {
                if (!$customer) {
                    $existing = $in['email'] !== '' ? db_one('SELECT * FROM customers WHERE email = ?', [$in['email']]) : null;
                    if ($existing) {
                        $customer = $existing;
                    } else {
                        $cid = db_exec('INSERT INTO customers (full_name, email, phone, address, created_by) VALUES (?, ?, ?, ?, ?)',
                            [$in['full_name'], $in['email'] ?: null, $in['phone'], $in['delivery_address'] ?: null, $uid]);
                        $customer = db_one('SELECT * FROM customers WHERE id = ?', [$cid]);
                        log_activity('customer.created', 'customer', $cid, $in['full_name'], $uid);
                    }
                }
                return order_create([
                    'customer_id' => (int) $customer['id'],
                    'customer_name' => $customer['full_name'],
                    'customer_email' => $customer['email'],
                    'customer_phone' => $customer['phone'] ?: $in['phone'],
                    'fulfillment' => $in['fulfillment'],
                    'delivery_address' => $in['delivery_address'] ?: $customer['address'],
                    'preferred_date' => $in['preferred_date'],
                    'notes' => $in['notes'],
                    'payment_method' => $in['payment_method'],
                    'discount_cents' => $discount,
                ], $qty, 'admin', $uid);
            });
            flash('success', 'Order ' . $created['order_number'] . ' created as Pending. Confirm it to deduct stock.');
            redirect(url('admin/order.php?id=' . $created['id']));
        } catch (ServiceError $e) {
            $errors['items'] = $e->getMessage();
        }
    }
    flash('errors', $errors);
    flash('old', $in + ['qty' => $qty]);
    redirect(url('admin/order_new.php'));
}

$errors = take_flash('errors', []);
$old = take_flash('old', []);
$preselect = (int) ($old['customer_id'] ?? input_int('customer'));
$customers = db_all("SELECT id, full_name, phone, email FROM customers WHERE status = 'active' ORDER BY full_name LIMIT 1000");
$products = db_all(
    "SELECT p.id, p.name, p.sku, p.price, p.stock_qty, c.name AS category FROM products p JOIN categories c ON c.id = p.category_id
     WHERE p.status = 'active' ORDER BY c.sort_order, c.name, p.name"
);

admin_header('New order', 'orders');
?>
<a class="back-link" href="<?= e(url('admin/orders.php')) ?>"><?= icon('arrow-left', 'icon icon--sm') ?>Orders</a>
<?= page_head('New order', 'For phone, walk-in and message orders. The order starts as Pending; stock is deducted on confirmation.') ?>

<?php if ($errors): ?><div class="alert alert--error" role="alert"><?= icon('alert-circle') ?><p><?= e($errors['items'] ?? 'Please fix the highlighted fields.') ?></p></div><?php endif; ?>

<form method="post" class="split" data-validate novalidate>
  <?= csrf_field() ?>
  <section class="card card--flush">
    <div class="card__header card__header--pad"><h3 class="card__title">Products</h3>
      <div class="input-group input-group--sm"><span class="input-group__icon"><?= icon('search', 'icon icon--sm') ?></span>
        <input class="input" type="search" placeholder="Filter products" data-filter-rows="product-rows" aria-label="Filter products"></div></div>
    <?php if (!$products): ?>
      <?= empty_state('flower', 'No active products', 'Add products before creating orders.') ?>
    <?php else: ?>
    <div class="table-wrap"><table class="table table--stack">
      <thead><tr><th>Product</th><th class="num">Price</th><th class="num">In stock</th><th class="num">Quantity</th></tr></thead>
      <tbody id="product-rows">
      <?php foreach ($products as $p): ?>
        <tr data-row-text="<?= e(strtolower($p['name'] . ' ' . $p['sku'] . ' ' . $p['category'])) ?>">
          <td data-label="Product"><?= e($p['name']) ?><br><small class="text-muted"><?= e($p['sku']) ?> · <?= e($p['category']) ?></small></td>
          <td data-label="Price" class="num"><?= money($p['price']) ?></td>
          <td data-label="In stock" class="num"><?= (int) $p['stock_qty'] === 0 ? '<span class="badge badge--danger">Out</span>' : (int) $p['stock_qty'] ?></td>
          <td data-label="Quantity" class="num"><input class="input input--qty" type="number" name="qty[<?= (int) $p['id'] ?>]" min="0" max="<?= (int) $p['stock_qty'] ?>"
            value="<?= (int) ($old['qty'][$p['id']] ?? 0) ?: '' ?>" placeholder="0" aria-label="Quantity of <?= e($p['name']) ?>"<?= (int) $p['stock_qty'] === 0 ? ' disabled' : '' ?>></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
  </section>

  <aside class="stack">
    <section class="card form">
      <h3 class="card__title">Customer</h3>
      <div class="field"><label class="field__label" for="customer_id">Existing customer</label>
        <select class="select" id="customer_id" name="customer_id" data-toggle-new-customer>
          <option value="0">New customer…</option>
          <?php foreach ($customers as $c): ?>
            <option value="<?= (int) $c['id'] ?>"<?= $preselect === (int) $c['id'] ? ' selected' : '' ?>><?= e($c['full_name']) ?><?= $c['phone'] ? ' · ' . e($c['phone']) : '' ?></option>
          <?php endforeach; ?>
        </select><?= field_error($errors, 'customer_id') ?></div>
      <div class="stack stack--tight" data-new-customer>
        <div class="field"><label class="field__label" for="full_name">Full name</label>
          <input class="input" id="full_name" name="full_name" maxlength="150" value="<?= e($old['full_name'] ?? '') ?>"<?= field_aria($errors, 'full_name') ?>><?= field_error($errors, 'full_name') ?></div>
        <div class="field"><label class="field__label" for="phone">Phone</label>
          <input class="input" id="phone" name="phone" type="tel" maxlength="30" value="<?= e($old['phone'] ?? '') ?>"<?= field_aria($errors, 'phone') ?>><?= field_error($errors, 'phone') ?></div>
        <div class="field"><label class="field__label" for="email">Email <span class="text-muted">optional</span></label>
          <input class="input" id="email" name="email" type="email" maxlength="255" value="<?= e($old['email'] ?? '') ?>"<?= field_aria($errors, 'email') ?>><?= field_error($errors, 'email') ?></div>
      </div>
    </section>
    <section class="card form">
      <h3 class="card__title">Fulfilment and payment</h3>
      <fieldset class="field"><legend class="field__label">Fulfilment</legend>
        <div class="radio-cards">
          <label class="radio-card"><input type="radio" name="fulfillment" value="pickup" required<?= ($old['fulfillment'] ?? 'pickup') === 'pickup' ? ' checked' : '' ?>><span>Pickup</span></label>
          <label class="radio-card"><input type="radio" name="fulfillment" value="delivery"<?= ($old['fulfillment'] ?? '') === 'delivery' ? ' checked' : '' ?>><span>Delivery</span></label>
        </div><?= field_error($errors, 'fulfillment') ?></fieldset>
      <div class="field"><label class="field__label" for="delivery_address">Delivery address</label>
        <textarea class="textarea textarea--short" id="delivery_address" name="delivery_address" maxlength="1000" placeholder="Leave blank to use the customer's saved address"<?= field_aria($errors, 'delivery_address') ?>><?= e($old['delivery_address'] ?? '') ?></textarea><?= field_error($errors, 'delivery_address') ?></div>
      <div class="field"><label class="field__label" for="preferred_date">Preferred date</label>
        <input class="input" id="preferred_date" name="preferred_date" type="date" min="<?= date('Y-m-d') ?>" value="<?= e($old['preferred_date'] ?? '') ?>"<?= field_aria($errors, 'preferred_date') ?>><?= field_error($errors, 'preferred_date') ?></div>
      <div class="field"><label class="field__label" for="payment_method">Payment method</label>
        <select class="select" id="payment_method" name="payment_method" required>
          <?php foreach (PAYMENT_METHODS as $k => $l): ?><option value="<?= $k ?>"<?= ($old['payment_method'] ?? 'cash') === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?>
        </select></div>
      <div class="field"><label class="field__label" for="discount">Discount (₱)</label>
        <input class="input input--narrow" id="discount" name="discount" inputmode="decimal" pattern="\d{1,10}(\.\d{1,2})?" value="<?= e($old['discount'] ?? '0') ?>"<?= field_aria($errors, 'discount') ?>><?= field_error($errors, 'discount') ?></div>
      <div class="field"><label class="field__label" for="notes">Order notes</label>
        <textarea class="textarea textarea--short" id="notes" name="notes" maxlength="1000" placeholder="Card message, colour preferences"><?= e($old['notes'] ?? '') ?></textarea></div>
      <p class="field__hint">Delivery fee from Settings: <?= money(setting('delivery_fee', '0.00')) ?>.</p>
      <button class="btn btn--block" type="submit" data-loading-text="Creating…"><span class="btn__spinner" aria-hidden="true"></span><span class="btn__label">Create order</span></button>
    </section>
  </aside>
</form>
<?php admin_footer(); ?>

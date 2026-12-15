<?php
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/admin_layout.php';

$user = require_staff('customers.view');
$canManage = can('customers.manage');

$id = input_int('id');
$customer = $id ? db_one('SELECT * FROM customers WHERE id = ?', [$id]) : null;
if ($id && !$customer) {
    flash('error', 'That customer record was not found.');
    redirect(url('admin/customers.php'));
}
if (!$customer && !$canManage) {
    render_forbidden();
}

/** Validate customer fields shared by add and edit. */
function customer_input(array &$errors): array
{
    $in = ['full_name' => input('full_name'), 'email' => strtolower(input('email')), 'phone' => input('phone'),
           'address' => input('address'), 'notes' => input('notes')];
    if ($in['full_name'] === '' || mb_strlen($in['full_name']) > 150) $errors['full_name'] = 'Enter the customer\'s name.';
    if ($in['email'] !== '' && (!filter_var($in['email'], FILTER_VALIDATE_EMAIL) || strlen($in['email']) > 255)) $errors['email'] = 'Enter a valid email address or leave it blank.';
    if ($in['phone'] !== '' && !preg_match('/^[0-9+()\-\s]{7,30}$/', $in['phone'])) $errors['phone'] = 'Enter a valid phone number.';
    if ($in['email'] === '' && $in['phone'] === '') $errors['phone'] = 'Enter a phone number or an email address.';
    return $in;
}

if (is_post()) {
    require_csrf();
    require_permission('customers.manage');
    $action = input('action', 'save');

    if ($customer && in_array($action, ['archive', 'restore'], true)) {
        db_exec('UPDATE customers SET status = ? WHERE id = ?', [$action === 'archive' ? 'archived' : 'active', $id]);
        log_activity('customer.' . ($action === 'archive' ? 'archived' : 'restored'), 'customer', $id, $customer['full_name']);
        flash('success', $action === 'archive' ? 'Customer archived. Their shop account can no longer sign in.' : 'Customer restored.');
        redirect(url('admin/customer.php?id=' . $id));
    }

    $errors = [];
    $in = customer_input($errors);
    if (!$errors) {
        try {
            if ($customer) {
                db_exec('UPDATE customers SET full_name = ?, email = ?, phone = ?, address = ?, notes = ? WHERE id = ?',
                    [$in['full_name'], $in['email'] ?: null, $in['phone'] ?: null, $in['address'] ?: null, $in['notes'] ?: null, $id]);
                log_activity('customer.updated', 'customer', $id, $in['full_name']);
                flash('success', 'Customer saved.');
            } else {
                $id = db_exec('INSERT INTO customers (full_name, email, phone, address, notes, created_by) VALUES (?, ?, ?, ?, ?, ?)',
                    [$in['full_name'], $in['email'] ?: null, $in['phone'] ?: null, $in['address'] ?: null, $in['notes'] ?: null, (int) $user['id']]);
                log_activity('customer.created', 'customer', $id, $in['full_name']);
                flash('success', 'Customer added.');
            }
            redirect(url('admin/customer.php?id=' . $id));
        } catch (mysqli_sql_exception $e) {
            if (!is_duplicate_key($e)) throw $e;
            $errors['email'] = 'Another customer already uses this email address.';
        }
    }
    flash('errors', $errors);
    flash('old', $in);
    redirect(url('admin/customer.php' . ($customer ? '?id=' . $id : '')));
}

$errors = take_flash('errors', []);
$old = take_flash('old', []);
$v = fn(string $k) => $old[$k] ?? ($customer[$k] ?? '');
$editMode = $canManage && (!$customer || $errors || isset($_GET['edit']));

$orders = $customer && can('orders.view') ? db_all('SELECT * FROM orders WHERE customer_id = ? ORDER BY created_at DESC LIMIT 50', [$id]) : [];
$stats = $customer ? db_one(
    "SELECT COUNT(*) AS n, COALESCE(SUM(CASE WHEN status IN ('confirmed','preparing','ready_for_pickup','out_for_delivery','delivered') THEN total END), 0) AS spent
     FROM orders WHERE customer_id = ?", [$id]) : null;

admin_header($customer ? 'Customer' : 'Add customer', 'customers');
?>
<a class="back-link" href="<?= e(url('admin/customers.php')) ?>"><?= icon('arrow-left', 'icon icon--sm') ?>Customers</a>
<?php if ($customer): ?>
  <?= page_head($customer['full_name'], ($customer['password_hash'] ? 'Shop account' : 'No shop account') . ' · Customer since ' . fmt_date($customer['created_at']),
      status_badge($customer['status'])
      . ($canManage && !$editMode ? ' <a class="btn btn--outline btn--sm" href="?id=' . $id . '&edit=1">' . icon('edit', 'icon icon--sm') . 'Edit</a>' : '')
      . (can('orders.manage') && $customer['status'] === 'active' ? ' <a class="btn btn--sm" href="' . e(url('admin/order_new.php?customer=' . $id)) . '">' . icon('plus', 'icon icon--sm') . 'New order</a>' : '')) ?>
<?php else: ?>
  <?= page_head('Add customer', 'For phone, walk-in and repeat customers. Shoppers can also register in the shop.') ?>
<?php endif; ?>

<div class="split">
<?php if ($editMode): ?>
  <form class="card form" method="post" data-validate novalidate>
    <?= csrf_field() ?><input type="hidden" name="action" value="save">
    <div class="field"><label class="field__label" for="full_name">Full name</label>
      <input class="input" id="full_name" name="full_name" required maxlength="150" value="<?= e($v('full_name')) ?>" data-msg-required="Enter the customer's name."<?= field_aria($errors, 'full_name') ?>>
      <?= field_error($errors, 'full_name') ?></div>
    <div class="form-row">
      <div class="field"><label class="field__label" for="email">Email</label>
        <input class="input" id="email" name="email" type="email" maxlength="255" value="<?= e($v('email')) ?>" data-msg-type="Enter a valid email address."<?= field_aria($errors, 'email') ?>>
        <?= field_error($errors, 'email') ?></div>
      <div class="field"><label class="field__label" for="phone">Phone</label>
        <input class="input" id="phone" name="phone" type="tel" maxlength="30" value="<?= e($v('phone')) ?>"<?= field_aria($errors, 'phone') ?>>
        <?= field_error($errors, 'phone') ?></div>
    </div>
    <div class="field"><label class="field__label" for="address">Delivery address</label>
      <textarea class="textarea textarea--short" id="address" name="address" maxlength="1000"><?= e($v('address')) ?></textarea></div>
    <div class="field"><label class="field__label" for="notes">Staff notes</label>
      <textarea class="textarea textarea--short" id="notes" name="notes" maxlength="2000" placeholder="Preferences, allergies, special dates"><?= e($v('notes')) ?></textarea>
      <p class="field__hint">Only visible to staff.</p></div>
    <div class="form-actions">
      <button class="btn" type="submit"><?= $customer ? 'Save changes' : 'Add customer' ?></button>
      <a class="btn btn--ghost" href="<?= e(url($customer ? 'admin/customer.php?id=' . $id : 'admin/customers.php')) ?>">Cancel</a>
    </div>
  </form>
<?php else: ?>
  <section class="card">
    <h3 class="card__title">Details</h3>
    <dl class="details">
      <dt>Email</dt><dd><?= e($customer['email'] ?? '—') ?></dd>
      <dt>Phone</dt><dd><?= e($customer['phone'] ?? '—') ?></dd>
      <dt>Address</dt><dd><?= nl2br(e($customer['address'] ?? '—')) ?></dd>
      <dt>Notes</dt><dd><?= nl2br(e($customer['notes'] ?? '—')) ?></dd>
      <dt>Last sign-in</dt><dd><?= e(fmt_datetime($customer['last_login_at'])) ?></dd>
    </dl>
  </section>
<?php endif; ?>

<?php if ($customer): ?>
<aside class="stack">
  <section class="card">
    <h3 class="card__title">Summary</h3>
    <dl class="details">
      <dt>Orders</dt><dd><?= (int) $stats['n'] ?></dd>
      <?php if (can('reports.view')): ?><dt>Total spent</dt><dd><?= money($stats['spent']) ?></dd><?php endif; ?>
    </dl>
  </section>
  <?php if ($canManage): ?>
  <section class="card">
    <h3 class="card__title">Record status</h3>
    <form method="post" <?= $customer['status'] === 'active' ? 'data-confirm="Archive this customer? Their shop account will no longer be able to sign in."' : '' ?>>
      <?= csrf_field() ?><input type="hidden" name="action" value="<?= $customer['status'] === 'active' ? 'archive' : 'restore' ?>">
      <p class="text-muted">Records are archived, never deleted, so order history stays complete.</p>
      <button class="btn btn--outline btn--sm" type="submit"><?= icon($customer['status'] === 'active' ? 'archive' : 'restore', 'icon icon--sm') ?><?= $customer['status'] === 'active' ? 'Archive customer' : 'Restore customer' ?></button>
    </form>
  </section>
  <?php endif; ?>
</aside>
<?php endif; ?>
</div>

<?php if ($customer && can('orders.view')): ?>
<section class="card card--flush section-gap">
  <div class="card__header card__header--pad"><h3 class="card__title">Orders</h3></div>
  <?php if (!$orders): ?>
    <?= empty_state('receipt', 'No orders yet') ?>
  <?php else: ?>
  <div class="table-wrap"><table class="table table--stack">
    <thead><tr><th>Order</th><th>Date</th><th>Status</th><th>Payment</th><th class="num">Total</th></tr></thead>
    <tbody><?php foreach ($orders as $o): ?>
      <tr><td data-label="Order"><a href="<?= e(url('admin/order.php?id=' . $o['id'])) ?>"><?= e($o['order_number']) ?></a></td>
        <td data-label="Date"><?= e(fmt_datetime($o['created_at'])) ?></td>
        <td data-label="Status"><?= status_badge($o['status']) ?></td>
        <td data-label="Payment"><?= status_badge($o['payment_status']) ?></td>
        <td data-label="Total" class="num"><?= money($o['total']) ?></td></tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php admin_footer(); ?>

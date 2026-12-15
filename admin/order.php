<?php
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/admin_layout.php';

$user = require_staff('orders.view');
$uid = (int) $user['id'];
$id = input_int('id');
$order = db_one('SELECT * FROM orders WHERE id = ?', [$id]);
if (!$order) {
    flash('error', 'That order was not found.');
    redirect(url('admin/orders.php'));
}
$self = url('admin/order.php?id=' . $id);

if (is_post()) {
    require_csrf();
    $action = input('action');
    try {
        switch ($action) {
            case 'status':
                require_permission('orders.manage');
                $to = input('to');
                order_change_status($id, $to, mb_substr(input('note'), 0, 500), $uid);
                flash('success', 'Order marked as ' . label_of(ORDER_STATUSES, $to) . '.'
                    . ($to === 'confirmed' ? ' Stock was deducted.' : '')
                    . ($to === 'cancelled' && $order['stock_deducted_at'] && !$order['stock_restored_at'] ? ' Stock was restored.' : ''));
                break;
            case 'verify':
                require_permission('payments.verify');
                payment_verify(input_int('payment_id'), $uid);
                flash('success', 'Payment verified.');
                break;
            case 'reject':
                require_permission('payments.verify');
                payment_reject(input_int('payment_id'), input('reason'), $uid);
                flash('success', 'Payment rejected. The customer can submit a new proof.');
                break;
            case 'refund':
                require_permission('payments.verify');
                payment_refund(input_int('payment_id'), input('reason'), $uid);
                flash('success', 'Payment marked as refunded.');
                break;
            case 'cash':
                require_permission('payments.verify');
                $cents = to_cents(input('amount'));
                if ($cents === null) throw new ServiceError('Enter the amount received, e.g. 1500.00.');
                payment_record_cash($id, $cents, input('notes'), $uid);
                flash('success', 'Cash payment recorded.');
                break;
            default:
                flash('error', 'Unknown action.');
        }
    } catch (ServiceError $e) {
        flash('error', $e->getMessage());
    } catch (mysqli_sql_exception $e) {
        error_log('Order action failed: ' . $e->getMessage());
        flash('error', is_duplicate_key($e) ? 'This change was already applied.' : 'The change could not be saved. Nothing was changed.');
    }
    redirect($self);
}

$items = db_all('SELECT * FROM order_items WHERE order_id = ? ORDER BY id', [$id]);
$history = db_all('SELECT h.*, u.firstname, u.lastname FROM order_status_history h LEFT JOIN user_info u ON u.id = h.changed_by WHERE h.order_id = ? ORDER BY h.created_at, h.id', [$id]);
$payments = can('payments.view') ? db_all(
    'SELECT p.*, v.firstname AS v_first, v.lastname AS v_last FROM payments p LEFT JOIN user_info v ON v.id = p.verified_by
     WHERE p.order_id = ? ORDER BY p.created_at, p.id', [$id]) : [];
$paidCents = 0;
foreach ($payments as $p) if ($p['status'] === 'verified') $paidCents += to_cents($p['amount']);
$balance = to_cents($order['total']) - $paidCents;
$next = can('orders.manage') ? order_next_statuses($order) : [];
$stockLow = [];
if (in_array('confirmed', $next, true)) {
    foreach ($items as $it) {
        $stock = (int) db_value('SELECT stock_qty FROM products WHERE id = ?', [(int) $it['product_id']]);
        if ($stock < (int) $it['quantity']) $stockLow[] = $it['product_name'] . ' (' . $stock . ' in stock, needs ' . (int) $it['quantity'] . ')';
    }
}

admin_header('Order ' . $order['order_number'], 'orders');
?>
<a class="back-link" href="<?= e(url('admin/orders.php')) ?>"><?= icon('arrow-left', 'icon icon--sm') ?>Orders</a>
<?= page_head('Order ' . $order['order_number'], 'Placed ' . fmt_datetime($order['created_at']) . ' · ' . ($order['order_source'] === 'admin' ? 'created by staff' : 'from the shop'),
    status_badge($order['status']) . ' ' . status_badge($order['payment_status'])) ?>

<div class="split">
<div class="stack">
  <section class="card card--flush">
    <div class="card__header card__header--pad"><h3 class="card__title">Items</h3></div>
    <div class="table-wrap"><table class="table table--stack">
      <thead><tr><th>Product</th><th class="num">Price</th><th class="num">Qty</th><th class="num">Total</th></tr></thead>
      <tbody><?php foreach ($items as $it): ?>
        <tr><td data-label="Product"><?= e($it['product_name']) ?><br><small class="text-muted"><?= e($it['sku']) ?></small></td>
          <td data-label="Price" class="num"><?= money($it['unit_price']) ?></td>
          <td data-label="Qty" class="num"><?= (int) $it['quantity'] ?></td>
          <td data-label="Total" class="num"><?= money($it['line_total']) ?></td></tr>
      <?php endforeach; ?></tbody>
    </table></div>
    <dl class="totals">
      <dt>Subtotal</dt><dd><?= money($order['subtotal']) ?></dd>
      <?php if ($order['fulfillment'] === 'delivery'): ?><dt>Delivery fee</dt><dd><?= money($order['delivery_fee']) ?></dd><?php endif; ?>
      <?php if (to_cents($order['discount'])): ?><dt>Discount</dt><dd>-<?= money($order['discount']) ?></dd><?php endif; ?>
      <dt class="totals__grand">Total</dt><dd class="totals__grand"><?= money($order['total']) ?></dd>
    </dl>
    <p class="stock-note text-muted small">
      <?= icon('layers', 'icon icon--sm icon--inline') ?>
      <?php if ($order['stock_restored_at']): ?>Stock deducted <?= e(fmt_datetime($order['stock_deducted_at'])) ?> and restored <?= e(fmt_datetime($order['stock_restored_at'])) ?>.
      <?php elseif ($order['stock_deducted_at']): ?>Stock deducted <?= e(fmt_datetime($order['stock_deducted_at'])) ?>.
      <?php else: ?>Stock is not deducted yet; it is deducted when the order is confirmed.<?php endif; ?>
    </p>
  </section>

  <?php if ($next): ?>
  <section class="card">
    <h3 class="card__title">Update status</h3>
    <?php if ($stockLow): ?><div class="alert alert--warning"><?= icon('alert-triangle') ?><p>Not enough stock to confirm: <?= e(implode('; ', $stockLow)) ?>.</p></div><?php endif; ?>
    <?php if (in_array('confirmed', $next, true) && $order['payment_method'] !== 'cash' && $order['payment_status'] !== 'paid'): ?>
      <div class="alert alert--info"><?= icon('info') ?><p>The <?= e(label_of(PAYMENT_METHODS, $order['payment_method'])) ?> payment is not verified yet.</p></div>
    <?php endif; ?>
    <form method="post" class="form" data-status-form>
      <?= csrf_field() ?><input type="hidden" name="action" value="status">
      <fieldset class="field"><legend class="field__label">Change to</legend>
        <div class="radio-cards">
          <?php foreach ($next as $s): ?>
            <label class="radio-card<?= in_array($s, ['cancelled', 'rejected'], true) ? ' radio-card--danger' : '' ?>">
              <input type="radio" name="to" value="<?= e($s) ?>" required<?= in_array($s, ['cancelled', 'rejected'], true) ? ' data-needs-note' : '' ?>>
              <span><?= e(label_of(ORDER_STATUSES, $s)) ?></span></label>
          <?php endforeach; ?>
        </div>
      </fieldset>
      <div class="field"><label class="field__label" for="note">Note <span class="text-muted" data-note-hint>optional; required when cancelling or rejecting</span></label>
        <input class="input" id="note" name="note" maxlength="500" placeholder="Visible in the order history"></div>
      <div class="form-actions"><button class="btn" type="submit" data-confirm-status>Update order</button></div>
    </form>
  </section>
  <?php endif; ?>

  <?php if (can('payments.view')): ?>
  <section class="card">
    <div class="card__header"><h3 class="card__title">Payments</h3>
      <span class="text-muted small">Paid <?= money($paidCents, true) ?> of <?= money($order['total']) ?></span></div>
    <?php if (!$payments): ?>
      <p class="text-muted"><?= $order['payment_method'] === 'cash' ? 'No cash payment recorded yet.' : 'The customer has not submitted payment proof yet.' ?></p>
    <?php else: ?>
      <ul class="payment-list">
      <?php foreach ($payments as $p): ?>
        <li class="payment-list__item">
          <div class="payment-list__main">
            <strong><?= e(label_of(PAYMENT_METHODS, $p['method'])) ?> · <?= money($p['amount']) ?></strong> <?= status_badge($p['status']) ?><br>
            <small class="text-muted">
              <?= $p['reference_number'] ? 'Ref ' . e($p['reference_number']) . ' · ' : '' ?>Submitted <?= e(fmt_datetime($p['submitted_at'] ?? $p['created_at'])) ?>
              <?= $p['verified_at'] ? ' · ' . ($p['status'] === 'rejected' ? 'Rejected' : 'Checked') . ' by ' . e(person_name(['firstname' => $p['v_first'], 'lastname' => $p['v_last']])) . ' ' . e(fmt_datetime($p['verified_at'])) : '' ?>
            </small>
            <?php if ($p['rejection_reason']): ?><p class="small">Reason: <?= e($p['rejection_reason']) ?></p><?php endif; ?>
            <?php if ($p['notes']): ?><p class="small"><?= e($p['notes']) ?></p><?php endif; ?>
          </div>
          <div class="payment-list__actions">
            <?php if ($p['proof_path']): ?><a class="btn btn--outline btn--sm" href="<?= e(url('admin/payment_proof.php?id=' . $p['id'])) ?>" target="_blank" rel="noopener"><?= icon('image', 'icon icon--sm') ?>View proof</a><?php endif; ?>
            <?php if (can('payments.verify') && $p['status'] === 'pending'): ?>
              <form method="post" class="inline" data-confirm="Mark this payment as verified? Only do this after checking the amount and reference in your GCash or bank account.">
                <?= csrf_field() ?><input type="hidden" name="action" value="verify"><input type="hidden" name="payment_id" value="<?= (int) $p['id'] ?>">
                <button class="btn btn--sm" type="submit"><?= icon('check', 'icon icon--sm') ?>Verify</button></form>
              <button class="btn btn--ghost btn--sm" type="button" data-dialog="reason-dialog" data-fields="<?= e(json_encode(['payment_id' => (int) $p['id'], 'action' => 'reject', 'dialog_title' => 'Reject payment'])) ?>">Reject</button>
            <?php elseif (can('payments.verify') && $p['status'] === 'verified'): ?>
              <button class="btn btn--ghost btn--sm" type="button" data-dialog="reason-dialog" data-fields="<?= e(json_encode(['payment_id' => (int) $p['id'], 'action' => 'refund', 'dialog_title' => 'Mark as refunded'])) ?>">Refund</button>
            <?php endif; ?>
          </div>
        </li>
      <?php endforeach; ?>
      </ul>
    <?php endif; ?>
    <?php if (can('payments.verify') && $balance > 0 && !in_array($order['status'], ['cancelled', 'rejected'], true)): ?>
      <details class="disclosure">
        <summary>Record a cash payment</summary>
        <form method="post" class="form form--inline" data-validate novalidate>
          <?= csrf_field() ?><input type="hidden" name="action" value="cash">
          <div class="field"><label class="field__label" for="amount">Amount received (₱)</label>
            <input class="input" id="amount" name="amount" required inputmode="decimal" pattern="\d{1,10}(\.\d{1,2})?" value="<?= e(from_cents($balance)) ?>" data-msg-pattern="Use numbers like 1500.00."></div>
          <div class="field"><label class="field__label" for="cash_notes">Note</label><input class="input" id="cash_notes" name="notes" maxlength="500" placeholder="e.g. Paid at pickup"></div>
          <button class="btn btn--sm" type="submit">Record payment</button>
        </form>
      </details>
    <?php endif; ?>
  </section>
  <?php endif; ?>
</div>

<aside class="stack">
  <section class="card">
    <h3 class="card__title">Customer</h3>
    <dl class="details">
      <dt>Name</dt><dd><?php if ($order['customer_id'] && can('customers.view')): ?><a href="<?= e(url('admin/customer.php?id=' . $order['customer_id'])) ?>"><?= e($order['customer_name']) ?></a><?php else: ?><?= e($order['customer_name']) ?><?php endif; ?></dd>
      <dt>Phone</dt><dd><?= e($order['customer_phone']) ?></dd>
      <dt>Email</dt><dd><?= e($order['customer_email'] ?? '—') ?></dd>
    </dl>
  </section>
  <section class="card">
    <h3 class="card__title"><?= $order['fulfillment'] === 'delivery' ? 'Delivery' : 'Pickup' ?></h3>
    <dl class="details">
      <?php if ($order['fulfillment'] === 'delivery'): ?><dt>Address</dt><dd><?= nl2br(e($order['delivery_address'] ?? '—')) ?></dd><?php endif; ?>
      <dt>Preferred date</dt><dd><?= e(fmt_date($order['preferred_date'])) ?></dd>
      <dt>Payment method</dt><dd><?= e(label_of(PAYMENT_METHODS, $order['payment_method'])) ?></dd>
      <?php if ($order['notes']): ?><dt>Notes</dt><dd><?= nl2br(e($order['notes'])) ?></dd><?php endif; ?>
    </dl>
  </section>
  <section class="card">
    <h3 class="card__title">Status history</h3>
    <ol class="timeline">
      <?php foreach (array_reverse($history) as $h): ?>
        <li class="timeline__item">
          <span class="timeline__dot"></span>
          <div><strong><?= e(label_of(ORDER_STATUSES, $h['to_status'])) ?></strong>
            <br><small class="text-muted"><?= e(fmt_datetime($h['created_at'])) ?> · <?= e($h['firstname'] !== null ? person_name($h) : 'Customer') ?></small>
            <?php if ($h['note']): ?><p class="small"><?= e($h['note']) ?></p><?php endif; ?></div>
        </li>
      <?php endforeach; ?>
    </ol>
  </section>
</aside>
</div>

<?php if (can('payments.verify')): ?>
<dialog class="modal" id="reason-dialog" aria-labelledby="reason-title">
  <form method="post" class="form" data-validate novalidate>
    <header class="modal__header"><h2 class="modal__title" id="reason-title" data-field="dialog_title">Reason</h2>
      <button class="btn btn--ghost btn--icon" type="button" data-dialog-close aria-label="Close"><?= icon('x') ?></button></header>
    <div class="modal__body form">
      <?= csrf_field() ?><input type="hidden" name="action" value=""><input type="hidden" name="payment_id" value="">
      <div class="field"><label class="field__label" for="reason">Reason</label>
        <input class="input" id="reason" name="reason" required maxlength="255" data-msg-required="Enter a reason."
               placeholder="e.g. Reference number not found in GCash history">
        <?= field_error([], 'reason') ?></div>
    </div>
    <footer class="modal__footer"><button class="btn btn--ghost" type="button" data-dialog-close>Cancel</button><button class="btn btn--danger" type="submit">Confirm</button></footer>
  </form>
</dialog>
<?php endif; ?>
<?php admin_footer(); ?>

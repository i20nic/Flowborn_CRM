<?php
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/admin_layout.php';

require_staff('orders.view');

$q = input('q');
$status = isset(ORDER_STATUSES[$_GET['status'] ?? '']) ? $_GET['status'] : '';
$pay = isset(ORDER_PAYMENT_STATUSES[$_GET['payment'] ?? '']) ? $_GET['payment'] : '';
$method = isset(PAYMENT_METHODS[$_GET['method'] ?? '']) ? $_GET['method'] : '';
$from = preg_match('/^\d{4}-\d{2}-\d{2}$/', input('from')) ? input('from') : '';
$to = preg_match('/^\d{4}-\d{2}-\d{2}$/', input('to')) ? input('to') : '';

$where = ['1=1'];
$params = [];
if ($q !== '') {
    $where[] = '(o.order_number LIKE ? OR o.customer_name LIKE ? OR o.customer_phone LIKE ? OR o.customer_email LIKE ?)';
    array_push($params, like($q), like($q), like($q), like($q));
}
if ($status) { $where[] = 'o.status = ?'; $params[] = $status; }
if ($pay) { $where[] = 'o.payment_status = ?'; $params[] = $pay; }
if ($method) { $where[] = 'o.payment_method = ?'; $params[] = $method; }
if ($from) { $where[] = 'o.created_at >= ?'; $params[] = $from . ' 00:00:00'; }
if ($to) { $where[] = 'o.created_at <= ?'; $params[] = $to . ' 23:59:59'; }
$w = implode(' AND ', $where);

$total = (int) db_value("SELECT COUNT(*) FROM orders o WHERE $w", $params);
[$offset, $limit, $page, $pages] = paginate($total, 25);
$orders = db_all(
    "SELECT o.*, (SELECT SUM(quantity) FROM order_items i WHERE i.order_id = o.id) AS items
     FROM orders o WHERE $w ORDER BY o.created_at DESC, o.id DESC LIMIT $limit OFFSET $offset",
    $params
);
$statusCounts = array_column(db_all('SELECT status, COUNT(*) AS n FROM orders GROUP BY status'), 'n', 'status');

admin_header('Orders', 'orders');
echo page_head('Orders', 'Shop and staff orders. Stock is deducted when an order is confirmed.',
    can('orders.manage') ? '<a class="btn btn--sm" href="' . e(url('admin/order_new.php')) . '">' . icon('plus', 'icon icon--sm') . 'New order</a>' : '');
?>
<nav class="chips" aria-label="Filter by status" id="live-chips" data-live-region>
  <a class="chip<?= $status === '' ? ' is-active' : '' ?>" href="<?= e(qs(['status' => null, 'page' => null])) ?>">All <span><?= array_sum($statusCounts) ?></span></a>
  <?php foreach (ORDER_STATUSES as $k => $l): ?>
    <a class="chip<?= $status === $k ? ' is-active' : '' ?>" href="<?= e(qs(['status' => $k, 'page' => null])) ?>"><?= e($l) ?> <span><?= (int) ($statusCounts[$k] ?? 0) ?></span></a>
  <?php endforeach; ?>
</nav>

<form class="filters card" method="get" role="search" data-live-filter>
  <?php if ($status): ?><input type="hidden" name="status" value="<?= e($status) ?>"><?php endif; ?>
  <div class="field filters__search"><label class="visually-hidden" for="q">Search orders</label>
    <div class="input-group"><span class="input-group__icon"><?= icon('search') ?></span>
      <input class="input" id="q" name="q" type="search" placeholder="Order no., customer, phone or email" value="<?= e($q) ?>"></div></div>
  <div class="field"><label class="visually-hidden" for="payment">Payment status</label>
    <select class="select" id="payment" name="payment"><option value="">Any payment status</option>
      <?php foreach (ORDER_PAYMENT_STATUSES as $k => $l): ?><option value="<?= $k ?>"<?= $pay === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
  <div class="field"><label class="visually-hidden" for="method">Payment method</label>
    <select class="select" id="method" name="method"><option value="">Any method</option>
      <?php foreach (PAYMENT_METHODS as $k => $l): ?><option value="<?= $k ?>"<?= $method === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
  <div class="field"><label class="field__label field__label--inline" for="from">From</label><input class="input" type="date" id="from" name="from" value="<?= e($from) ?>"></div>
  <div class="field"><label class="field__label field__label--inline" for="to">To</label><input class="input" type="date" id="to" name="to" value="<?= e($to) ?>"></div>
  <?php $filtered = $status || $q !== '' || $pay || $method || $from || $to; ?>
  <?= filter_actions((bool) $filtered) ?>
</form>

<div id="live-results" data-live-region>
<section class="card card--flush">
<?php if (!$orders): ?>
  <?= array_sum($statusCounts) === 0
      ? empty_state('receipt', 'No orders yet', 'Orders placed in the shop or created by staff appear here.')
      : empty_state('search', 'No orders match these filters', 'Try another status, payment or date range, or reset the filters.', filter_reset_link()) ?>
<?php else: ?>
  <div class="table-wrap"><table class="table table--stack">
    <thead><tr><th>Order</th><th>Customer</th><th>Fulfilment</th><th>Status</th><th>Payment</th><th class="num">Total</th></tr></thead>
    <tbody>
    <?php foreach ($orders as $o): ?>
      <tr>
        <td data-label="Order"><a href="<?= e(url('admin/order.php?id=' . $o['id'])) ?>"><strong><?= e($o['order_number']) ?></strong></a><br>
          <small class="text-muted"><?= e(fmt_datetime($o['created_at'])) ?> · <?= $o['order_source'] === 'admin' ? 'Staff' : 'Shop' ?></small></td>
        <td data-label="Customer"><?= e($o['customer_name']) ?><br><small class="text-muted"><?= e($o['customer_phone']) ?></small></td>
        <td data-label="Fulfilment"><?= $o['fulfillment'] === 'delivery' ? 'Delivery' : 'Pickup' ?><?= $o['preferred_date'] ? '<br><small class="text-muted">' . e(fmt_date($o['preferred_date'])) . '</small>' : '' ?></td>
        <td data-label="Status"><?= status_badge($o['status']) ?></td>
        <td data-label="Payment"><?= status_badge($o['payment_status']) ?><br><small class="text-muted"><?= e(label_of(PAYMENT_METHODS, $o['payment_method'])) ?></small></td>
        <td data-label="Total" class="num"><?= money($o['total']) ?><br><small class="text-muted"><?= (int) $o['items'] ?> item<?= (int) $o['items'] === 1 ? '' : 's' ?></small></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
<?php endif; ?>
</section>
<?= pagination($page, $pages, $total, 'orders') ?>
</div>
<?php admin_footer(); ?>

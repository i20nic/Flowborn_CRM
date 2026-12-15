<?php
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/admin_layout.php';

$user = require_staff('dashboard.view');

const SALE_STATUSES = "('confirmed','preparing','ready_for_pickup','out_for_delivery','delivered')";

$today = date('Y-m-d');
$canSales = can('reports.view');

/* ---------- KPI cards ---------- */
$kpis = [];
if ($canSales) {
    $todaySales = db_one("SELECT COALESCE(SUM(total), 0) AS s, COUNT(*) AS n FROM orders WHERE status IN " . SALE_STATUSES . " AND DATE(created_at) = ?", [$today]);
    $monthSales = db_value("SELECT COALESCE(SUM(total), 0) FROM orders WHERE status IN " . SALE_STATUSES . " AND created_at >= ?", [date('Y-m-01')]);
    $kpis[] = ['Sales today', money($todaySales['s']), (int) $todaySales['n'] . ' confirmed order' . ((int) $todaySales['n'] === 1 ? '' : 's'), 'trending-up', 'rose'];
    $kpis[] = ['Sales this month', money($monthSales), date('F Y'), 'wallet', 'gold'];
}
if (can('orders.view')) {
    $ordersToday = (int) db_value('SELECT COUNT(*) FROM orders WHERE DATE(created_at) = ?', [$today]);
    $pending = (int) db_value("SELECT COUNT(*) FROM orders WHERE status = 'pending'");
    $kpis[] = ['Orders today', number_format($ordersToday), 'All statuses', 'receipt', 'forest'];
    $kpis[] = ['Pending orders', number_format($pending), 'Waiting for confirmation', 'clock', 'warning'];
}
if (can('payments.view')) {
    $toVerify = (int) db_value("SELECT COUNT(*) FROM payments WHERE status = 'pending'");
    $kpis[] = ['Payments to verify', number_format($toVerify), 'GCash and bank transfers', 'credit-card', 'info'];
}
$lowStock = [];
if (can('inventory.view')) {
    $lowStock = db_all(
        "SELECT p.id, p.name, p.sku, p.stock_qty, COALESCE(p.low_stock_threshold, ?) AS threshold
         FROM products p WHERE p.status = 'active' AND p.stock_qty <= COALESCE(p.low_stock_threshold, ?)
         ORDER BY p.stock_qty ASC, p.name LIMIT 6",
        [(int) setting('low_stock_threshold', '5'), (int) setting('low_stock_threshold', '5')]
    );
    $lowCount = (int) db_value(
        "SELECT COUNT(*) FROM products WHERE status = 'active' AND stock_qty <= COALESCE(low_stock_threshold, ?)",
        [(int) setting('low_stock_threshold', '5')]
    );
    $kpis[] = ['Low stock items', number_format($lowCount), 'At or below alert level', 'alert-triangle', $lowCount ? 'danger' : 'forest'];
}
if (can('customers.view')) {
    $kpis[] = ['Customers', number_format((int) db_value("SELECT COUNT(*) FROM customers WHERE status = 'active'")), 'Active customer records', 'users', 'sage'];
}

/* ---------- Sales chart ---------- */
$range = in_array($_GET['range'] ?? '', ['daily', 'weekly', 'monthly', 'yearly'], true) ? $_GET['range'] : 'daily';
$chart = null;
if ($canSales) {
    $buckets = [];
    switch ($range) {
        case 'weekly':
            $start = strtotime('monday this week', strtotime('-11 weeks'));
            for ($i = 0; $i < 12; $i++) {
                $d = strtotime("+$i week", $start);
                $buckets[date('Y-m-d', $d)] = date('M j', $d);
            }
            $keyExpr = "DATE(DATE_SUB(created_at, INTERVAL WEEKDAY(created_at) DAY))";
            break;
        case 'monthly':
            $start = strtotime(date('Y-m-01', strtotime('-11 months', strtotime(date('Y-m-15')))));
            for ($i = 0; $i < 12; $i++) {
                $d = strtotime("+$i month", $start);
                $buckets[date('Y-m-01', $d)] = date('M Y', $d);
            }
            $keyExpr = "DATE_FORMAT(created_at, '%Y-%m-01')";
            break;
        case 'yearly':
            $start = strtotime(date('Y-01-01', strtotime('-4 years')));
            for ($i = 0; $i < 5; $i++) {
                $y = (int) date('Y', $start) + $i;
                $buckets[(string) $y] = (string) $y;
            }
            $keyExpr = "CAST(YEAR(created_at) AS CHAR)";
            break;
        default:
            $start = strtotime('-13 days', strtotime($today));
            for ($i = 0; $i < 14; $i++) {
                $d = strtotime("+$i day", $start);
                $buckets[date('Y-m-d', $d)] = date('M j', $d);
            }
            $keyExpr = "DATE(created_at)";
    }
    $rows = db_all(
        "SELECT $keyExpr AS k, SUM(total) AS s, COUNT(*) AS n FROM orders
         WHERE status IN " . SALE_STATUSES . " AND created_at >= ? GROUP BY k",
        [date('Y-m-d 00:00:00', $start)]
    );
    $sales = array_fill_keys(array_keys($buckets), 0);
    $counts = array_fill_keys(array_keys($buckets), 0);
    foreach ($rows as $r) {
        if (isset($sales[$r['k']])) {
            $sales[$r['k']] = to_cents($r['s']) ?? 0;
            $counts[$r['k']] = (int) $r['n'];
        }
    }
    $chart = [
        'labels' => array_values($buckets),
        'sales'  => array_map(fn($c) => $c / 100, array_values($sales)),
        'orders' => array_values($counts),
        'empty'  => array_sum($counts) === 0,
    ];
}

/* ---------- Lists ---------- */
$popular = can('products.view') ? db_all(
    "SELECT oi.product_id, oi.product_name, SUM(oi.quantity) AS qty, SUM(oi.line_total) AS revenue
     FROM order_items oi JOIN orders o ON o.id = oi.order_id
     WHERE o.status IN " . SALE_STATUSES . " AND o.created_at >= ?
     GROUP BY oi.product_id, oi.product_name ORDER BY qty DESC LIMIT 5",
    [date('Y-m-d', strtotime('-30 days'))]
) : [];
$recentOrders = can('orders.view') ? db_all('SELECT id, order_number, customer_name, total, status, payment_status, created_at FROM orders ORDER BY created_at DESC, id DESC LIMIT 6') : [];
$recentActivity = can('activity.view') ? db_all(
    'SELECT a.*, u.firstname, u.lastname FROM activity_log a LEFT JOIN user_info u ON u.id = a.user_id
     ORDER BY a.created_at DESC, a.id DESC LIMIT 6'
) : [];

admin_header('Dashboard', 'dashboard');
$hour = (int) date('G');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');
?>
<?= page_head($greeting . ', ' . html_entity_decode($user['firstname'], ENT_QUOTES, 'UTF-8'), date('l, F j, Y'),
    can('orders.manage') ? '<a class="btn btn--sm" href="' . e(url('admin/order_new.php')) . '">' . icon('plus', 'icon icon--sm') . 'New order</a>' : '') ?>

<?php if ($kpis): ?>
<section class="kpi-grid" aria-label="Key figures">
  <?php foreach ($kpis as [$label, $value, $hint, $ic, $tone]): ?>
    <article class="kpi card">
      <span class="kpi__icon kpi__icon--<?= e($tone) ?>"><?= icon($ic) ?></span>
      <div>
        <p class="kpi__label"><?= e($label) ?></p>
        <p class="kpi__value"><?= e($value) ?></p>
        <p class="kpi__hint"><?= e($hint) ?></p>
      </div>
    </article>
  <?php endforeach; ?>
</section>
<?php endif; ?>

<div class="dash-grid">
  <?php if ($chart): ?>
  <section class="card dash-grid__wide">
    <div class="card__header">
      <h3 class="card__title">Sales overview</h3>
      <nav class="segmented" aria-label="Chart period">
        <?php foreach (['daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly', 'yearly' => 'Yearly'] as $k => $l): ?>
          <a href="<?= e(qs(['range' => $k])) ?>" class="segmented__item<?= $range === $k ? ' is-active' : '' ?>"<?= $range === $k ? ' aria-current="true"' : '' ?>><?= $l ?></a>
        <?php endforeach; ?>
      </nav>
    </div>
    <p class="text-muted chart-note">Confirmed, in-progress and delivered orders, by order date.</p>
    <?php if ($chart['empty']): ?>
      <?= empty_state('bar-chart', 'No sales in this period yet', 'Confirmed orders will appear here.') ?>
    <?php else: ?>
      <div class="chart-box"><canvas id="sales-chart" data-chart="<?= e(json_encode($chart)) ?>" role="img" aria-label="Sales chart, <?= e($range) ?>"></canvas></div>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <?php if (can('orders.view')): ?>
  <section class="card dash-grid__wide">
    <div class="card__header">
      <h3 class="card__title">Recent orders</h3>
      <a class="btn btn--ghost btn--sm" href="<?= e(url('admin/orders.php')) ?>">View all<?= icon('arrow-right', 'icon icon--sm') ?></a>
    </div>
    <?php if (!$recentOrders): ?>
      <?= empty_state('receipt', 'No orders yet', 'Orders from the shop and from staff will show here.') ?>
    <?php else: ?>
      <div class="table-wrap"><table class="table table--stack">
        <thead><tr><th>Order</th><th>Customer</th><th>Status</th><th>Payment</th><th class="num">Total</th><th>Date</th></tr></thead>
        <tbody>
        <?php foreach ($recentOrders as $o): ?>
          <tr>
            <td data-label="Order"><a href="<?= e(url('admin/order.php?id=' . $o['id'])) ?>"><?= e($o['order_number']) ?></a></td>
            <td data-label="Customer"><?= e($o['customer_name']) ?></td>
            <td data-label="Status"><?= status_badge($o['status']) ?></td>
            <td data-label="Payment"><?= status_badge($o['payment_status']) ?></td>
            <td data-label="Total" class="num"><?= money($o['total']) ?></td>
            <td data-label="Date"><?= e(fmt_datetime($o['created_at'])) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <?php if (can('products.view')): ?>
  <section class="card">
    <div class="card__header"><h3 class="card__title">Popular products</h3><span class="text-muted small">Last 30 days</span></div>
    <?php if (!$popular): ?>
      <?= empty_state('flower', 'No sales data yet', 'Best sellers appear after orders are confirmed.') ?>
    <?php else: ?>
      <ol class="rank-list">
        <?php foreach ($popular as $i => $p): ?>
          <li><span class="rank-list__n"><?= $i + 1 ?></span><span class="rank-list__name"><?= e($p['product_name']) ?></span>
            <span class="rank-list__meta"><?= (int) $p['qty'] ?> sold<?= $canSales ? ' · ' . money($p['revenue']) : '' ?></span></li>
        <?php endforeach; ?>
      </ol>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <?php if (can('inventory.view')): ?>
  <section class="card">
    <div class="card__header">
      <h3 class="card__title">Low stock</h3>
      <a class="btn btn--ghost btn--sm" href="<?= e(url('admin/inventory.php?filter=low')) ?>">Inventory<?= icon('arrow-right', 'icon icon--sm') ?></a>
    </div>
    <?php if (!$lowStock): ?>
      <?= empty_state('check-circle', 'Stock levels look good', 'Products at or below their alert level show here.') ?>
    <?php else: ?>
      <ul class="stock-list">
        <?php foreach ($lowStock as $p): ?>
          <li><span><?= e($p['name']) ?><small class="text-muted"> · <?= e($p['sku']) ?></small></span>
            <span class="badge badge--<?= (int) $p['stock_qty'] === 0 ? 'danger' : 'warning' ?>"><?= (int) $p['stock_qty'] === 0 ? 'Out of stock' : (int) $p['stock_qty'] . ' left' ?></span></li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <?php if (can('activity.view')): ?>
  <section class="card dash-grid__wide">
    <div class="card__header">
      <h3 class="card__title">Recent activity</h3>
      <a class="btn btn--ghost btn--sm" href="<?= e(url('admin/activity.php')) ?>">Activity log<?= icon('arrow-right', 'icon icon--sm') ?></a>
    </div>
    <?php if (!$recentActivity): ?>
      <?= empty_state('activity', 'No activity yet') ?>
    <?php else: ?>
      <ul class="activity-list">
        <?php foreach ($recentActivity as $a): ?>
          <li><span class="activity-list__who"><?= e($a['firstname'] !== null ? person_name($a) : 'System') ?></span>
            <span class="activity-list__what"><?= e(activity_label($a['action'])) ?><?= $a['details'] ? ' — ' . e($a['details']) : '' ?></span>
            <time class="activity-list__when" datetime="<?= e($a['created_at']) ?>"><?= e(fmt_datetime($a['created_at'])) ?></time></li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>
  <?php endif; ?>
</div>
<?php admin_footer($chart && !$chart['empty'] ? ['assets/vendor/chart.umd.min.js'] : []); ?>

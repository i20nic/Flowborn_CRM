<?php
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/admin_layout.php';

require_staff('reports.view');

const SALE_STATUSES_SQL = "('confirmed','preparing','ready_for_pickup','out_for_delivery','delivered')";

$from = preg_match('/^\d{4}-\d{2}-\d{2}$/', input('from')) ? input('from') : date('Y-m-01');
$to = preg_match('/^\d{4}-\d{2}-\d{2}$/', input('to')) ? input('to') : date('Y-m-d');
if ($from > $to) [$from, $to] = [$to, $from];
$range = [$from . ' 00:00:00', $to . ' 23:59:59'];

/* ---------- CSV export ---------- */
if (($_GET['export'] ?? '') !== '') {
    require_permission('reports.export');
    $type = $_GET['export'] === 'items' ? 'items' : 'orders';
    log_activity('report.exported', null, null, ucfirst($type) . ' ' . $from . ' to ' . $to);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="flowborn-' . $type . '-' . $from . '-to-' . $to . '.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel shows ₱ and accents correctly
    // Neutralise spreadsheet formulas in user-entered text.
    $cell = fn($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v;
    if ($type === 'orders') {
        fputcsv($out, ['Order number', 'Date', 'Customer', 'Phone', 'Email', 'Fulfilment', 'Status', 'Payment method', 'Payment status', 'Subtotal', 'Delivery fee', 'Discount', 'Total', 'Source']);
        $stmt = db_run('SELECT * FROM orders WHERE created_at BETWEEN ? AND ? ORDER BY created_at', $range);
        $res = $stmt->get_result();
        while ($o = $res->fetch_assoc()) {
            fputcsv($out, array_map($cell, [$o['order_number'], $o['created_at'], $o['customer_name'], $o['customer_phone'], $o['customer_email'],
                $o['fulfillment'], label_of(ORDER_STATUSES, $o['status']), label_of(PAYMENT_METHODS, $o['payment_method']),
                label_of(ORDER_PAYMENT_STATUSES, $o['payment_status']), $o['subtotal'], $o['delivery_fee'], $o['discount'], $o['total'], $o['order_source']]));
        }
    } else {
        fputcsv($out, ['Order number', 'Date', 'Order status', 'Product', 'SKU', 'Unit price', 'Quantity', 'Line total']);
        $stmt = db_run('SELECT o.order_number, o.created_at, o.status, i.* FROM order_items i JOIN orders o ON o.id = i.order_id WHERE o.created_at BETWEEN ? AND ? ORDER BY o.created_at, i.id', $range);
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            fputcsv($out, array_map($cell, [$r['order_number'], $r['created_at'], label_of(ORDER_STATUSES, $r['status']), $r['product_name'], $r['sku'], $r['unit_price'], $r['quantity'], $r['line_total']]));
        }
    }
    fclose($out);
    exit();
}

/* ---------- Figures (sales = confirmed through delivered orders) ---------- */
$summary = db_one(
    "SELECT COUNT(*) AS orders, COALESCE(SUM(total), 0) AS sales, COALESCE(SUM(discount), 0) AS discounts, COALESCE(SUM(delivery_fee), 0) AS fees
     FROM orders WHERE status IN " . SALE_STATUSES_SQL . " AND created_at BETWEEN ? AND ?", $range);
$itemsRow = db_one(
    "SELECT COALESCE(SUM(i.quantity), 0) AS qty, COALESCE(SUM(i.line_total), 0) AS revenue, COALESCE(SUM(i.quantity * p.cost_price), 0) AS cost
     FROM order_items i JOIN orders o ON o.id = i.order_id JOIN products p ON p.id = i.product_id
     WHERE o.status IN " . SALE_STATUSES_SQL . " AND o.created_at BETWEEN ? AND ?", $range);
$allOrders = (int) db_value('SELECT COUNT(*) FROM orders WHERE created_at BETWEEN ? AND ?', $range);
$cancelled = (int) db_value("SELECT COUNT(*) FROM orders WHERE status IN ('cancelled','rejected') AND created_at BETWEEN ? AND ?", $range);
$salesC = to_cents($summary['sales']);
$avg = (int) $summary['orders'] > 0 ? intdiv($salesC, (int) $summary['orders']) : 0;
$profit = to_cents($itemsRow['revenue']) - to_cents($itemsRow['cost']);

$byDay = db_all(
    "SELECT DATE(created_at) AS d, COUNT(*) AS n, SUM(total) AS s FROM orders
     WHERE status IN " . SALE_STATUSES_SQL . " AND created_at BETWEEN ? AND ? GROUP BY d ORDER BY d", $range);
$byCategory = db_all(
    "SELECT c.name, SUM(i.quantity) AS qty, SUM(i.line_total) AS revenue
     FROM order_items i JOIN orders o ON o.id = i.order_id JOIN products p ON p.id = i.product_id JOIN categories c ON c.id = p.category_id
     WHERE o.status IN " . SALE_STATUSES_SQL . " AND o.created_at BETWEEN ? AND ? GROUP BY c.id, c.name ORDER BY revenue DESC", $range);
$topProducts = db_all(
    "SELECT i.product_name, i.sku, SUM(i.quantity) AS qty, SUM(i.line_total) AS revenue
     FROM order_items i JOIN orders o ON o.id = i.order_id
     WHERE o.status IN " . SALE_STATUSES_SQL . " AND o.created_at BETWEEN ? AND ? GROUP BY i.product_id, i.product_name, i.sku ORDER BY revenue DESC LIMIT 10", $range);
$byMethod = db_all(
    "SELECT method, status, COUNT(*) AS n, SUM(amount) AS s FROM payments WHERE created_at BETWEEN ? AND ? GROUP BY method, status ORDER BY method, status", $range);
$byStatus = array_column(db_all('SELECT status, COUNT(*) AS n FROM orders WHERE created_at BETWEEN ? AND ? GROUP BY status', $range), 'n', 'status');

$chart = [
    'labels' => array_map(fn($r) => date('M j', strtotime($r['d'])), $byDay),
    'sales' => array_map(fn($r) => to_cents($r['s']) / 100, $byDay),
    'orders' => array_map(fn($r) => (int) $r['n'], $byDay),
    'empty' => !$byDay,
];

admin_header('Reports', 'reports');
$presets = [
    'This month' => [date('Y-m-01'), date('Y-m-d')],
    'Last 7 days' => [date('Y-m-d', strtotime('-6 days')), date('Y-m-d')],
    'Last 30 days' => [date('Y-m-d', strtotime('-29 days')), date('Y-m-d')],
    'Last month' => [date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last day of last month'))],
    'This year' => [date('Y-01-01'), date('Y-m-d')],
];
$exports = can('reports.export')
    ? '<a class="btn btn--outline btn--sm" href="' . e(qs(['export' => 'orders'])) . '" data-no-live>' . icon('download', 'icon icon--sm') . 'Orders CSV</a>'
      . ' <a class="btn btn--outline btn--sm" href="' . e(qs(['export' => 'items'])) . '" data-no-live>' . icon('download', 'icon icon--sm') . 'Items CSV</a>'
    : '';
echo '<div id="live-head" data-live-region>';
echo page_head('Reports', fmt_date($from) . ' – ' . fmt_date($to) . '. Sales include confirmed, in-progress and delivered orders.', $exports);
echo '</div>';
?>
<form class="filters card" method="get" role="search" data-live-filter>
  <div class="field"><label class="field__label field__label--inline" for="from">From</label><input class="input" type="date" id="from" name="from" value="<?= e($from) ?>"></div>
  <div class="field"><label class="field__label field__label--inline" for="to">To</label><input class="input" type="date" id="to" name="to" value="<?= e($to) ?>"></div>
  <div class="filters__actions"><button class="btn btn--sm" type="submit" data-filter-submit>Apply</button></div>
  <div class="chips chips--inline" id="live-presets" data-live-region aria-label="Date presets">
    <?php foreach ($presets as $label => [$f, $t]): ?><a class="chip<?= $from === $f && $to === $t ? ' is-active' : '' ?>" href="?from=<?= $f ?>&amp;to=<?= $t ?>"><?= e($label) ?></a><?php endforeach; ?>
  </div>
</form>

<div id="live-results" data-live-region>
<section class="kpi-grid" aria-label="Summary">
  <?php foreach ([
      ['Sales', money($salesC, true), (int) $summary['orders'] . ' orders', 'trending-up', 'rose'],
      ['Average order', money($avg, true), 'Per confirmed order', 'receipt', 'gold'],
      ['Items sold', number_format((int) $itemsRow['qty']), 'Units across all products', 'flower', 'forest'],
      ['Estimated gross profit', money($profit, true), 'Item sales minus current cost prices', 'wallet', 'sage'],
      ['Cancelled / rejected', number_format($cancelled), 'of ' . $allOrders . ' orders placed', 'x', 'danger'],
  ] as [$l, $v, $h, $ic, $tone]): ?>
    <article class="kpi card"><span class="kpi__icon kpi__icon--<?= $tone ?>"><?= icon($ic) ?></span>
      <div><p class="kpi__label"><?= e($l) ?></p><p class="kpi__value"><?= e($v) ?></p><p class="kpi__hint"><?= e($h) ?></p></div></article>
  <?php endforeach; ?>
</section>

<div class="dash-grid">
  <section class="card dash-grid__wide">
    <div class="card__header"><h3 class="card__title">Sales by day</h3></div>
    <?php if ($chart['empty']): ?><?= empty_state('bar-chart', 'No sales in this period') ?>
    <?php else: ?><div class="chart-box"><canvas id="sales-chart" data-chart="<?= e(json_encode($chart)) ?>" role="img" aria-label="Sales by day"></canvas></div><?php endif; ?>
  </section>

  <section class="card card--flush">
    <div class="card__header card__header--pad"><h3 class="card__title">Top products</h3></div>
    <?php if (!$topProducts): ?><?= empty_state('flower', 'No product sales') ?><?php else: ?>
    <div class="table-wrap"><table class="table table--stack"><thead><tr><th>Product</th><th class="num">Sold</th><th class="num">Revenue</th></tr></thead><tbody>
      <?php foreach ($topProducts as $p): ?><tr><td data-label="Product"><?= e($p['product_name']) ?><br><small class="text-muted"><?= e($p['sku']) ?></small></td>
        <td data-label="Sold" class="num"><?= (int) $p['qty'] ?></td><td data-label="Revenue" class="num"><?= money($p['revenue']) ?></td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
  </section>

  <section class="card card--flush">
    <div class="card__header card__header--pad"><h3 class="card__title">Sales by category</h3></div>
    <?php if (!$byCategory): ?><?= empty_state('tag', 'No category sales') ?><?php else: ?>
    <div class="table-wrap"><table class="table table--stack"><thead><tr><th>Category</th><th class="num">Items</th><th class="num">Revenue</th></tr></thead><tbody>
      <?php foreach ($byCategory as $c): ?><tr><td data-label="Category"><?= e($c['name']) ?></td><td data-label="Items" class="num"><?= (int) $c['qty'] ?></td><td data-label="Revenue" class="num"><?= money($c['revenue']) ?></td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
  </section>

  <section class="card card--flush">
    <div class="card__header card__header--pad"><h3 class="card__title">Payments</h3></div>
    <?php if (!$byMethod): ?><?= empty_state('wallet', 'No payments recorded') ?><?php else: ?>
    <div class="table-wrap"><table class="table table--stack"><thead><tr><th>Method</th><th>Status</th><th class="num">Count</th><th class="num">Amount</th></tr></thead><tbody>
      <?php foreach ($byMethod as $m): ?><tr><td data-label="Method"><?= e(label_of(PAYMENT_METHODS, $m['method'])) ?></td><td data-label="Status"><?= status_badge($m['status']) ?></td>
        <td data-label="Count" class="num"><?= (int) $m['n'] ?></td><td data-label="Amount" class="num"><?= money($m['s']) ?></td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
  </section>

  <section class="card">
    <h3 class="card__title">Orders by status</h3>
    <?php if (!$byStatus): ?><?= empty_state('receipt', 'No orders in this period') ?><?php else: ?>
    <ul class="stock-list"><?php foreach (ORDER_STATUSES as $k => $l): if (empty($byStatus[$k])) continue; ?>
      <li><span><?= e($l) ?></span><strong><?= (int) $byStatus[$k] ?></strong></li><?php endforeach; ?></ul><?php endif; ?>
  </section>
</div>
</div>
<?php admin_footer(['assets/vendor/chart.umd.min.js']); /* always: a live date change can bring in chart data */ ?>

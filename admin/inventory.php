<?php
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/admin_layout.php';

$user = require_staff('inventory.view');
$canAdjust = can('inventory.adjust');

if (is_post()) {
    require_csrf();
    require_permission('inventory.adjust');
    $qty = input('quantity');
    try {
        if (!preg_match('/^\d{1,6}$/', $qty)) {
            throw new ServiceError('Enter a whole number for the quantity.');
        }
        $after = inventory_adjust(input_int('product_id'), input('movement_type'), (int) $qty, mb_substr(input('reason'), 0, 255), (int) $user['id']);
        flash('success', 'Stock updated. New quantity: ' . $after . '.');
    } catch (ServiceError $e) {
        flash('error', $e->getMessage());
    } catch (mysqli_sql_exception $e) {
        error_log('Inventory adjust failed: ' . $e->getMessage());
        flash('error', 'The stock change could not be saved. Nothing was changed.');
    }
    redirect_back();
}

$view = ($_GET['view'] ?? '') === 'movements' ? 'movements' : 'stock';
$q = input('q');
$defaultThreshold = (int) setting('low_stock_threshold', '5');

if ($view === 'stock') {
    $filter = in_array($_GET['filter'] ?? '', ['low', 'out'], true) ? $_GET['filter'] : '';
    $where = ["p.status = 'active'"];
    $params = [];
    if ($q !== '') { $where[] = '(p.name LIKE ? OR p.sku LIKE ?)'; array_push($params, like($q), like($q)); }
    if ($filter === 'out') $where[] = 'p.stock_qty = 0';
    if ($filter === 'low') { $where[] = 'p.stock_qty <= COALESCE(p.low_stock_threshold, ?)'; $params[] = $defaultThreshold; }
    $w = implode(' AND ', $where);
    $total = (int) db_value("SELECT COUNT(*) FROM products p WHERE $w", $params);
    [$offset, $limit, $page, $pages] = paginate($total, 25);
    $rows = db_all(
        "SELECT p.id, p.name, p.sku, p.stock_qty, COALESCE(p.low_stock_threshold, $defaultThreshold) AS threshold, c.name AS category,
           (SELECT MAX(created_at) FROM inventory_movements m WHERE m.product_id = p.id) AS last_move
         FROM products p JOIN categories c ON c.id = p.category_id WHERE $w
         ORDER BY (p.stock_qty <= COALESCE(p.low_stock_threshold, $defaultThreshold)) DESC, p.name LIMIT $limit OFFSET $offset",
        $params
    );
} else {
    $type = isset(MOVEMENT_TYPES[$_GET['type'] ?? '']) ? $_GET['type'] : '';
    $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', input('from')) ? input('from') : '';
    $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', input('to')) ? input('to') : '';
    $where = ['1=1'];
    $params = [];
    if ($q !== '') { $where[] = '(p.name LIKE ? OR p.sku LIKE ?)'; array_push($params, like($q), like($q)); }
    if ($type) { $where[] = 'm.movement_type = ?'; $params[] = $type; }
    if ($from) { $where[] = 'm.created_at >= ?'; $params[] = $from . ' 00:00:00'; }
    if ($to) { $where[] = 'm.created_at <= ?'; $params[] = $to . ' 23:59:59'; }
    $w = implode(' AND ', $where);
    $total = (int) db_value("SELECT COUNT(*) FROM inventory_movements m JOIN products p ON p.id = m.product_id WHERE $w", $params);
    [$offset, $limit, $page, $pages] = paginate($total, 30);
    $rows = db_all(
        "SELECT m.*, p.name, p.sku, o.order_number, u.firstname, u.lastname
         FROM inventory_movements m JOIN products p ON p.id = m.product_id
         LEFT JOIN orders o ON o.id = m.order_id LEFT JOIN user_info u ON u.id = m.performed_by
         WHERE $w ORDER BY m.created_at DESC, m.id DESC LIMIT $limit OFFSET $offset",
        $params
    );
}

admin_header('Inventory', 'inventory');
echo page_head('Inventory', 'Stock on hand and every stock movement, including order deductions and restorations.');
?>
<nav class="tabs" aria-label="Inventory views">
  <a class="tabs__item<?= $view === 'stock' ? ' is-active' : '' ?>" href="?"<?= $view === 'stock' ? ' aria-current="page"' : '' ?>>Stock levels</a>
  <a class="tabs__item<?= $view === 'movements' ? ' is-active' : '' ?>" href="?view=movements"<?= $view === 'movements' ? ' aria-current="page"' : '' ?>>Movement history</a>
</nav>

<form class="filters card" method="get" role="search" data-live-filter>
  <?php if ($view === 'movements'): ?><input type="hidden" name="view" value="movements"><?php endif; ?>
  <div class="field filters__search">
    <label class="visually-hidden" for="q">Search</label>
    <div class="input-group"><span class="input-group__icon"><?= icon('search') ?></span>
      <input class="input" id="q" name="q" type="search" placeholder="Product name or SKU" value="<?= e($q) ?>"></div>
  </div>
  <?php if ($view === 'stock'): ?>
    <div class="field"><label class="visually-hidden" for="filter">Stock level</label>
      <select class="select" id="filter" name="filter">
        <option value="">All stock levels</option>
        <option value="low"<?= $filter === 'low' ? ' selected' : '' ?>>Low stock</option>
        <option value="out"<?= $filter === 'out' ? ' selected' : '' ?>>Out of stock</option>
      </select></div>
  <?php else: ?>
    <div class="field"><label class="visually-hidden" for="type">Movement type</label>
      <select class="select" id="type" name="type"><option value="">All movement types</option>
        <?php foreach (MOVEMENT_TYPES as $k => $l): ?><option value="<?= $k ?>"<?= $type === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?>
      </select></div>
    <div class="field"><label class="field__label field__label--inline" for="from">From</label><input class="input" type="date" id="from" name="from" value="<?= e($from) ?>"></div>
    <div class="field"><label class="field__label field__label--inline" for="to">To</label><input class="input" type="date" id="to" name="to" value="<?= e($to) ?>"></div>
  <?php endif; ?>
  <?php $filtered = $view === 'stock' ? ($q !== '' || $filter) : ($q !== '' || $type || $from || $to);
        $resetHref = $view === 'stock' ? '?' : '?view=movements'; ?>
  <?= filter_actions((bool) $filtered, $resetHref) ?>
</form>

<div id="live-results" data-live-region>
<section class="card card--flush">
<?php if (!$rows): ?>
  <?= $filtered
      ? empty_state('search', 'Nothing matches these filters', 'Try another search' . ($view === 'stock' ? ' or stock level' : ', movement type or date range') . ', or reset the filters.', filter_reset_link($resetHref))
      : ($view === 'stock'
          ? empty_state('layers', 'No active products', 'Add products to start tracking stock.')
          : empty_state('activity', 'No stock movements', 'Stock in, stock out, adjustments and order deductions appear here.')) ?>
<?php elseif ($view === 'stock'): ?>
  <div class="table-wrap"><table class="table table--stack">
    <thead><tr><th>Product</th><th>Category</th><th class="num">On hand</th><th class="num">Alert at</th><th>Last movement</th><?= $canAdjust ? '<th class="actions"><span class="visually-hidden">Actions</span></th>' : '' ?></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td data-label="Product"><strong><?= e($r['name']) ?></strong><br><small class="text-muted"><?= e($r['sku']) ?></small></td>
        <td data-label="Category"><?= e($r['category']) ?></td>
        <td data-label="On hand" class="num">
          <?php if ((int) $r['stock_qty'] === 0): ?><span class="badge badge--danger">0 · out</span>
          <?php elseif ((int) $r['stock_qty'] <= (int) $r['threshold']): ?><span class="badge badge--warning"><?= (int) $r['stock_qty'] ?> · low</span>
          <?php else: ?><strong><?= (int) $r['stock_qty'] ?></strong><?php endif; ?>
        </td>
        <td data-label="Alert at" class="num"><?= (int) $r['threshold'] ?></td>
        <td data-label="Last movement"><?= e(fmt_datetime($r['last_move'])) ?></td>
        <?php if ($canAdjust): ?>
          <td class="actions"><button class="btn btn--outline btn--sm" type="button" data-dialog="adjust-dialog"
            data-fields="<?= e(json_encode(['product_id' => (int) $r['id'], 'product_name' => $r['name'] . ' (' . $r['sku'] . ')', 'current_qty' => (int) $r['stock_qty']])) ?>"><?= icon('edit', 'icon icon--sm') ?>Adjust</button></td>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
<?php else: ?>
  <div class="table-wrap"><table class="table table--stack">
    <thead><tr><th>Date</th><th>Product</th><th>Type</th><th class="num">Change</th><th class="num">Before → after</th><th>Reason / order</th><th>By</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $m): ?>
      <tr>
        <td data-label="Date"><?= e(fmt_datetime($m['created_at'])) ?></td>
        <td data-label="Product"><?= e($m['name']) ?><br><small class="text-muted"><?= e($m['sku']) ?></small></td>
        <td data-label="Type"><?= e(label_of(MOVEMENT_TYPES, $m['movement_type'])) ?></td>
        <td data-label="Change" class="num"><span class="qty-change <?= $m['quantity_change'] > 0 ? 'is-in' : 'is-out' ?>"><?= $m['quantity_change'] > 0 ? '+' : '' ?><?= (int) $m['quantity_change'] ?></span></td>
        <td data-label="Before → after" class="num"><?= (int) $m['quantity_before'] ?> → <?= (int) $m['quantity_after'] ?></td>
        <td data-label="Reason"><?php if ($m['order_number'] && can('orders.view')): ?><a href="<?= e(url('admin/order.php?id=' . $m['order_id'])) ?>"><?= e($m['order_number']) ?></a><?php else: ?><?= e($m['reason'] ?? '—') ?><?php endif; ?></td>
        <td data-label="By"><?= e($m['firstname'] !== null ? person_name($m) : ($m['order_id'] ? 'Customer' : '—')) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
<?php endif; ?>
</section>
<?= pagination($page, $pages, $total, $view === 'stock' ? 'products' : 'movements') ?>
</div>

<?php if ($canAdjust): ?>
<dialog class="modal" id="adjust-dialog" aria-labelledby="adjust-title">
  <form method="post" class="form" data-validate novalidate>
    <header class="modal__header"><h2 class="modal__title" id="adjust-title">Adjust stock</h2>
      <button class="btn btn--ghost btn--icon" type="button" data-dialog-close aria-label="Close"><?= icon('x') ?></button></header>
    <div class="modal__body form">
      <?= csrf_field() ?>
      <input type="hidden" name="product_id" value="">
      <p><strong data-field="product_name"></strong><br><span class="text-muted">Currently <span data-field="current_qty"></span> in stock.</span></p>
      <div class="field">
        <label class="field__label" for="movement_type">Type of change</label>
        <select class="select" id="movement_type" name="movement_type" required>
          <option value="stock_in">Stock in: add received stock</option>
          <option value="stock_out">Stock out: remove damaged, wilted or used stock</option>
          <option value="adjustment">Adjustment: set the counted quantity</option>
        </select>
      </div>
      <div class="field">
        <label class="field__label" for="quantity">Quantity</label>
        <input class="input input--narrow" id="quantity" name="quantity" required inputmode="numeric" pattern="\d{1,6}" data-msg-required="Enter a quantity." data-msg-pattern="Enter a whole number.">
        <p class="field__hint">For an adjustment, enter the quantity you counted.</p>
        <?= field_error([], 'quantity') ?>
      </div>
      <div class="field">
        <label class="field__label" for="reason">Reason</label>
        <input class="input" id="reason" name="reason" required maxlength="255" placeholder="e.g. Delivery from supplier, wilted stems" data-msg-required="Enter a reason.">
        <?= field_error([], 'reason') ?>
      </div>
    </div>
    <footer class="modal__footer">
      <button class="btn btn--ghost" type="button" data-dialog-close>Cancel</button>
      <button class="btn" type="submit">Save change</button>
    </footer>
  </form>
</dialog>
<?php endif; ?>
<?php admin_footer(); ?>

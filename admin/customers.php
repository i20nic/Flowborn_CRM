<?php
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/admin_layout.php';

require_staff('customers.view');
$canManage = can('customers.manage');

$q = input('q');
$status = in_array($_GET['status'] ?? '', ['active', 'archived', 'all'], true) ? $_GET['status'] : 'active';
$type = in_array($_GET['type'] ?? '', ['registered', 'guest'], true) ? $_GET['type'] : '';

$where = ['1=1'];
$params = [];
if ($q !== '') {
    $where[] = '(c.full_name LIKE ? OR c.email LIKE ? OR c.phone LIKE ?)';
    array_push($params, like($q), like($q), like($q));
}
if ($status !== 'all') { $where[] = 'c.status = ?'; $params[] = $status; }
if ($type === 'registered') $where[] = 'c.password_hash IS NOT NULL';
if ($type === 'guest') $where[] = 'c.password_hash IS NULL';
$w = implode(' AND ', $where);

$total = (int) db_value("SELECT COUNT(*) FROM customers c WHERE $w", $params);
[$offset, $limit, $page, $pages] = paginate($total, 25);
$customers = db_all(
    "SELECT c.id, c.full_name, c.email, c.phone, c.status, c.created_at, c.password_hash IS NOT NULL AS registered,
       COUNT(o.id) AS orders,
       COALESCE(SUM(CASE WHEN o.status IN ('confirmed','preparing','ready_for_pickup','out_for_delivery','delivered') THEN o.total END), 0) AS spent,
       MAX(o.created_at) AS last_order
     FROM customers c LEFT JOIN orders o ON o.customer_id = c.id
     WHERE $w GROUP BY c.id ORDER BY c.full_name LIMIT $limit OFFSET $offset",
    $params
);

admin_header('Customers', 'customers');
echo page_head('Customers', 'Registered shoppers and customers added by staff.',
    $canManage ? '<a class="btn btn--sm" href="' . e(url('admin/customer.php')) . '">' . icon('plus', 'icon icon--sm') . 'Add customer</a>' : '');
?>
<form class="filters card" method="get" role="search" data-live-filter>
  <div class="field filters__search"><label class="visually-hidden" for="q">Search customers</label>
    <div class="input-group"><span class="input-group__icon"><?= icon('search') ?></span>
      <input class="input" id="q" name="q" type="search" placeholder="Name, email or phone" value="<?= e($q) ?>"></div></div>
  <div class="field"><label class="visually-hidden" for="type">Account type</label>
    <select class="select" id="type" name="type"><option value="">All customers</option>
      <option value="registered"<?= $type === 'registered' ? ' selected' : '' ?>>Shop accounts</option>
      <option value="guest"<?= $type === 'guest' ? ' selected' : '' ?>>Without an account</option></select></div>
  <div class="field"><label class="visually-hidden" for="status">Status</label>
    <select class="select" id="status" name="status">
      <option value="active"<?= $status === 'active' ? ' selected' : '' ?>>Active</option>
      <option value="archived"<?= $status === 'archived' ? ' selected' : '' ?>>Archived</option>
      <option value="all"<?= $status === 'all' ? ' selected' : '' ?>>All statuses</option></select></div>
  <?php $filtered = $q !== '' || $type || $status !== 'active'; ?>
  <?= filter_actions((bool) $filtered) ?>
</form>

<div id="live-results" data-live-region>
<section class="card card--flush">
<?php if (!$customers): ?>
  <?= $filtered
      ? empty_state('search', 'No customers match these filters', 'Try another name, account type or status, or reset the filters.', filter_reset_link())
      : empty_state('users', 'No customers yet', 'Customers appear when they register in the shop or when staff add them.') ?>
<?php else: ?>
  <div class="table-wrap"><table class="table table--stack">
    <thead><tr><th>Customer</th><th>Contact</th><th class="num">Orders</th><?= can('reports.view') ? '<th class="num">Spent</th>' : '' ?><th>Last order</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($customers as $c): ?>
      <tr>
        <td data-label="Customer"><div class="cell-media"><?= avatar_html(null, $c['full_name'], 'sm') ?>
          <div><a href="<?= e(url('admin/customer.php?id=' . $c['id'])) ?>"><strong><?= e($c['full_name']) ?></strong></a><br>
          <small class="text-muted"><?= $c['registered'] ? 'Shop account' : 'No account' ?></small></div></div></td>
        <td data-label="Contact"><?= e($c['email'] ?? '—') ?><br><small class="text-muted"><?= e($c['phone'] ?? '') ?></small></td>
        <td data-label="Orders" class="num"><?= (int) $c['orders'] ?></td>
        <?php if (can('reports.view')): ?><td data-label="Spent" class="num"><?= money($c['spent']) ?></td><?php endif; ?>
        <td data-label="Last order"><?= e(fmt_date($c['last_order'])) ?></td>
        <td data-label="Status"><?= status_badge($c['status']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
<?php endif; ?>
</section>
<?= pagination($page, $pages, $total, 'customers') ?>
</div>
<?php admin_footer(); ?>

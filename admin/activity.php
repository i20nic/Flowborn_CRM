<?php
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/admin_layout.php';

require_staff('activity.view');

$userFilter = input_int('user');
$area = preg_match('/^[a-z_]{1,30}$/', input('area')) ? input('area') : '';
$from = preg_match('/^\d{4}-\d{2}-\d{2}$/', input('from')) ? input('from') : '';
$to = preg_match('/^\d{4}-\d{2}-\d{2}$/', input('to')) ? input('to') : '';
$q = input('q');

$where = ['1=1'];
$params = [];
if ($userFilter) { $where[] = 'a.user_id = ?'; $params[] = $userFilter; }
if ($area) { $where[] = 'a.action LIKE ?'; $params[] = $area . '.%'; }
if ($from) { $where[] = 'a.created_at >= ?'; $params[] = $from . ' 00:00:00'; }
if ($to) { $where[] = 'a.created_at <= ?'; $params[] = $to . ' 23:59:59'; }
if ($q !== '') { $where[] = 'a.details LIKE ?'; $params[] = like($q); }
$w = implode(' AND ', $where);

$total = (int) db_value("SELECT COUNT(*) FROM activity_log a WHERE $w", $params);
[$offset, $limit, $page, $pages] = paginate($total, 40);
$rows = db_all(
    "SELECT a.*, u.firstname, u.lastname, u.role FROM activity_log a LEFT JOIN user_info u ON u.id = a.user_id
     WHERE $w ORDER BY a.created_at DESC, a.id DESC LIMIT $limit OFFSET $offset", $params);
$users = db_all('SELECT id, firstname, lastname FROM user_info WHERE role IS NOT NULL ORDER BY firstname');
$areas = ['auth' => 'Sign-in', 'account' => 'Accounts', 'role' => 'Roles', 'profile' => 'Profiles', 'product' => 'Products', 'category' => 'Categories',
          'inventory' => 'Inventory', 'order' => 'Orders', 'payment' => 'Payments', 'customer' => 'Customers', 'settings' => 'Settings', 'report' => 'Reports'];

admin_header('Activity log', 'activity');
echo page_head('Activity log', 'Who did what and when. Entries cannot be edited or removed.');
?>
<form class="filters card" method="get" role="search" data-live-filter>
  <div class="field filters__search"><label class="visually-hidden" for="q">Search details</label>
    <div class="input-group"><span class="input-group__icon"><?= icon('search') ?></span><input class="input" id="q" name="q" type="search" placeholder="Search details" value="<?= e($q) ?>"></div></div>
  <div class="field"><label class="visually-hidden" for="user">Person</label>
    <select class="select" id="user" name="user"><option value="">Everyone</option>
      <?php foreach ($users as $u): ?><option value="<?= (int) $u['id'] ?>"<?= $userFilter === (int) $u['id'] ? ' selected' : '' ?>><?= e(person_name($u)) ?></option><?php endforeach; ?></select></div>
  <div class="field"><label class="visually-hidden" for="area">Area</label>
    <select class="select" id="area" name="area"><option value="">All areas</option>
      <?php foreach ($areas as $k => $l): ?><option value="<?= $k ?>"<?= $area === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
  <div class="field"><label class="field__label field__label--inline" for="from">From</label><input class="input" type="date" id="from" name="from" value="<?= e($from) ?>"></div>
  <div class="field"><label class="field__label field__label--inline" for="to">To</label><input class="input" type="date" id="to" name="to" value="<?= e($to) ?>"></div>
  <?php $filtered = $q !== '' || $userFilter || $area || $from || $to; ?>
  <?= filter_actions((bool) $filtered) ?>
</form>
<div id="live-results" data-live-region>
<section class="card card--flush">
  <?php if (!$rows): ?><?= $filtered
      ? empty_state('search', 'No activity matches these filters', 'Try another person, area or date range, or reset the filters.', filter_reset_link())
      : empty_state('activity', 'No activity yet') ?><?php else: ?>
  <div class="table-wrap"><table class="table table--stack">
    <thead><tr><th>When</th><th>Who</th><th>Action</th><th>Details</th><th>IP</th></tr></thead>
    <tbody><?php foreach ($rows as $a): ?>
      <tr><td data-label="When"><?= e(fmt_datetime($a['created_at'])) ?></td>
        <td data-label="Who"><?= e($a['firstname'] !== null ? person_name($a) : 'System') ?><?= $a['role'] ? '<br><small class="text-muted">' . e(role_label($a['role'])) . '</small>' : '' ?></td>
        <td data-label="Action"><?= e(activity_label($a['action'])) ?></td>
        <td data-label="Details"><?= e($a['details'] ?? '—') ?></td>
        <td data-label="IP"><small class="text-muted"><?= e($a['ip_address'] ?? '') ?></small></td></tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <?php endif; ?>
</section>
<?= pagination($page, $pages, $total, 'entries') ?>
</div>
<?php admin_footer(); ?>

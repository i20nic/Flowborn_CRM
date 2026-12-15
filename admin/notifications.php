<?php
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/admin_layout.php';

$user = require_staff();
$uid = (int) $user['id'];
[$where, $params] = visible_notifications_where();

if (is_post()) {
    require_csrf();
    if (input('action') === 'read_all') {
        db_exec("INSERT IGNORE INTO notification_reads (notification_id, user_id)
                 SELECT n.id, ? FROM notifications n WHERE $where", array_merge([$uid], $params));
        flash('success', 'All notifications marked as read.');
        redirect(url('admin/notifications.php'));
    }
    // Open one notification: mark read, then follow its link.
    $n = db_one("SELECT n.* FROM notifications n WHERE n.id = ? AND $where", array_merge([input_int('id')], $params));
    if ($n) {
        db_exec('INSERT IGNORE INTO notification_reads (notification_id, user_id) VALUES (?, ?)', [(int) $n['id'], $uid]);
        if ($n['link'] && preg_match('#^admin/[a-z_]+\.php(\?[A-Za-z0-9_=&%.\-]*)?$#', $n['link'])) {
            redirect(url($n['link']));
        }
    }
    redirect(url('admin/notifications.php'));
}

$filter = ($_GET['show'] ?? '') === 'unread' ? 'unread' : 'all';
$sqlWhere = $where . ($filter === 'unread' ? ' AND r.notification_id IS NULL' : '');
$total = (int) db_value(
    "SELECT COUNT(*) FROM notifications n LEFT JOIN notification_reads r ON r.notification_id = n.id AND r.user_id = ? WHERE $sqlWhere",
    array_merge([$uid], $params));
[$offset, $limit, $page, $pages] = paginate($total, 30);
$rows = db_all(
    "SELECT n.*, r.read_at FROM notifications n LEFT JOIN notification_reads r ON r.notification_id = n.id AND r.user_id = ?
     WHERE $sqlWhere ORDER BY n.created_at DESC, n.id DESC LIMIT $limit OFFSET $offset",
    array_merge([$uid], $params));
$icons = ['new_order' => 'receipt', 'order_cancelled' => 'x', 'payment_submitted' => 'wallet', 'low_stock' => 'alert-triangle'];

admin_header('Notifications', '');
echo page_head('Notifications', 'New orders, payment proofs and stock alerts for your role.',
    '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="action" value="read_all"><button class="btn btn--outline btn--sm" type="submit">'
    . icon('check', 'icon icon--sm') . 'Mark all as read</button></form>');
?>
<nav class="tabs" aria-label="Notification filter">
  <a class="tabs__item<?= $filter === 'all' ? ' is-active' : '' ?>" href="?">All</a>
  <a class="tabs__item<?= $filter === 'unread' ? ' is-active' : '' ?>" href="?show=unread">Unread</a>
</nav>
<section class="card card--flush">
  <?php if (!$rows): ?>
    <?= empty_state('bell', $filter === 'unread' ? 'You are all caught up' : 'No notifications yet', 'New orders, payment proofs and low stock alerts appear here.') ?>
  <?php else: ?>
    <ul class="notif-list">
      <?php foreach ($rows as $n): ?>
        <li class="notif-list__item<?= $n['read_at'] ? '' : ' is-unread' ?>">
          <form method="post">
            <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $n['id'] ?>">
            <button type="submit" class="notif-list__btn">
              <span class="notif-list__icon"><?= icon($icons[$n['type']] ?? 'bell') ?></span>
              <span class="notif-list__text"><strong><?= e($n['title']) ?></strong><?php if ($n['body']): ?><span><?= e($n['body']) ?></span><?php endif; ?>
                <time datetime="<?= e($n['created_at']) ?>"><?= e(fmt_datetime($n['created_at'])) ?></time></span>
              <?php if (!$n['read_at']): ?><span class="notif-list__dot" aria-label="Unread"></span><?php endif; ?>
            </button>
          </form>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</section>
<?= pagination($page, $pages, $total, 'notifications') ?>
<?php admin_footer(); ?>

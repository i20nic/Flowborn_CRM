<?php
/**
 * Back-office page frame: sidebar navigation (filtered by permission), top bar
 * with Visit Shop, notifications and the profile menu.
 *   admin_header('Orders', 'orders');  ...page content...  admin_footer();
 */

/** SQL condition + params selecting the notifications the current user may see. */
function visible_notifications_where(): array
{
    $perms = user_permissions();
    if (!$perms) {
        return ['n.required_permission IS NULL', []];
    }
    $marks = implode(',', array_fill(0, count($perms), '?'));
    return ["(n.required_permission IS NULL OR n.required_permission IN ($marks))", $perms];
}

function unread_notification_count(int $userId): int
{
    [$where, $params] = visible_notifications_where();
    return (int) db_value(
        "SELECT COUNT(*) FROM notifications n
         LEFT JOIN notification_reads r ON r.notification_id = n.id AND r.user_id = ?
         WHERE r.notification_id IS NULL AND $where",
        array_merge([$userId], $params)
    );
}

function admin_nav(): array
{
    return [
        'Shop' => [
            ['dashboard', 'Dashboard', 'grid', 'dashboard.php', 'dashboard.view'],
            ['orders', 'Orders', 'receipt', 'admin/orders.php', 'orders.view'],
            ['payments', 'Payments', 'wallet', 'admin/payments.php', 'payments.view'],
            ['products', 'Products', 'flower', 'admin/products.php', 'products.view'],
            ['categories', 'Categories', 'tag', 'admin/categories.php', 'products.view'],
            ['inventory', 'Inventory', 'layers', 'admin/inventory.php', 'inventory.view'],
            ['customers', 'Customers', 'users', 'admin/customers.php', 'customers.view'],
            ['reports', 'Reports', 'bar-chart', 'admin/reports.php', 'reports.view'],
        ],
        'Administration' => [
            ['accounts', 'Accounts', 'user', 'admin/accounts.php', 'users.manage'],
            ['roles', 'Roles & permissions', 'shield', 'admin/roles.php', 'roles.manage'],
            ['activity', 'Activity log', 'activity', 'admin/activity.php', 'activity.view'],
            ['settings', 'Settings', 'settings', 'admin/settings.php', 'settings.manage'],
        ],
    ];
}

function admin_header(string $title, string $active, array $opts = []): void
{
    $user = current_user();
    $name = person_name($user);
    $unread = unread_notification_count((int) $user['id']);
    $pendingOrders = can('orders.view') ? (int) db_value("SELECT COUNT(*) FROM orders WHERE status = 'pending'") : 0;
    $pendingPayments = can('payments.view') ? (int) db_value("SELECT COUNT(*) FROM payments WHERE status = 'pending'") : 0;
    $counts = ['orders' => $pendingOrders, 'payments' => $pendingPayments];
    $page_title = $title;
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php include APP_ROOT . '/includes/head.php'; ?>
<link rel="stylesheet" href="<?= e(asset('assets/css/admin.css')) ?>">
<script>/* Apply the saved sidebar state and width before first paint (no flash). No saved choice: rail on tablets.
   Width limits match admin.js (200px to 420px, leaving at least 480px for the page). */
(function () { var s = null, w = 0, d = document.documentElement;
  try { s = localStorage.getItem('fb.sidebar'); w = parseInt(localStorage.getItem('fb.sidebar.width'), 10); } catch (e) {}
  if (s === 'collapsed' || (s === null && window.matchMedia('(min-width: 768px) and (max-width: 1023.98px)').matches)) d.classList.add('sidebar-collapsed');
  if (w > 0) d.style.setProperty('--sidebar-w', Math.min(Math.max(264, Math.min(420, window.innerWidth - 480)), Math.max(200, w)) + 'px'); })();</script>
</head>
<body class="admin">
<a class="skip-link" href="#main">Skip to content</a>
<div class="admin-shell">
  <aside class="sidebar" id="sidebar" aria-label="Main navigation">
    <div class="sidebar__brand">
      <a class="brand brand--light" href="<?= e(url('dashboard.php')) ?>">
        <?= shop_logo('brand-mark') ?><span class="brand__name"><?= e(shop_name()) ?></span>
      </a>
      <button class="btn btn--ghost btn--icon sidebar__toggle" type="button" data-sidebar-toggle aria-controls="sidebar" aria-expanded="true" aria-label="Collapse sidebar">
        <?= icon('panel-left-close', 'icon sidebar__toggle-close') ?><?= icon('panel-left-open', 'icon sidebar__toggle-open') ?>
      </button>
      <button class="btn btn--ghost btn--icon sidebar__close" type="button" data-drawer-close aria-label="Close menu"><?= icon('x') ?></button>
    </div>
    <nav class="sidebar__nav">
      <?php foreach (admin_nav() as $group => $items):
          $visible = array_filter($items, fn($i) => can($i[4]));
          if (!$visible) continue; ?>
        <p class="sidebar__group"><?= e($group) ?></p>
        <ul>
          <?php foreach ($visible as [$key, $label, $ic, $href]): ?>
            <li><a class="sidebar__link<?= $key === $active ? ' is-active' : '' ?>" href="<?= e(url($href)) ?>"<?= $key === $active ? ' aria-current="page"' : '' ?>>
              <?= icon($ic) ?><span class="sidebar__label"><?= e($label) ?></span>
              <?php if (!empty($counts[$key])): ?><span class="sidebar__count" title="Waiting for action"><?= $counts[$key] ?></span><?php endif; ?>
            </a></li>
          <?php endforeach; ?>
        </ul>
      <?php endforeach; ?>
    </nav>
    <div class="sidebar__foot">
      <a class="sidebar__link" href="<?= e(url('shop/')) ?>" target="_blank" rel="noopener"><?= icon('store') ?><span class="sidebar__label">Visit shop</span><?= icon('external', 'icon icon--sm') ?></a>
    </div>
  </aside>
  <div class="sidebar-resizer" data-sidebar-resizer role="separator" tabindex="0" aria-orientation="vertical" aria-controls="sidebar" aria-label="Resize sidebar" title="Drag to resize. Double-click to reset."></div>
  <div class="drawer-backdrop" data-drawer-close hidden></div>

  <div class="admin-main">
    <header class="topbar">
      <button class="btn btn--ghost btn--icon topbar__menu" type="button" data-drawer-open aria-controls="sidebar" aria-expanded="false" aria-label="Open menu"><?= icon('menu') ?></button>
      <h1 class="topbar__title"><?= e($title) ?></h1>
      <div class="topbar__actions">
        <a class="btn btn--outline btn--sm topbar__shop" href="<?= e(url('shop/')) ?>" target="_blank" rel="noopener"><?= icon('store', 'icon icon--sm') ?><span>Visit shop</span></a>
        <a class="icon-btn" href="<?= e(url('admin/notifications.php')) ?>" aria-label="Notifications<?= $unread ? ', ' . $unread . ' unread' : '' ?>">
          <?= icon('bell') ?><?php if ($unread): ?><span class="icon-btn__dot"><?= $unread > 99 ? '99+' : $unread ?></span><?php endif; ?>
        </a>
        <div class="dropdown" data-dropdown>
          <button class="profile-btn" type="button" aria-haspopup="true" aria-expanded="false" data-dropdown-toggle>
            <?= avatar_html($user['avatar'] ?? null, $name, 'sm') ?>
            <span class="profile-btn__text"><span class="profile-btn__name"><?= e($name) ?></span><span class="profile-btn__role"><?= e(role_label($user['role'])) ?></span></span>
            <?= icon('chevron-down', 'icon icon--sm') ?>
          </button>
          <div class="dropdown__menu" role="menu" hidden>
            <a role="menuitem" href="<?= e(url('admin/profile.php')) ?>"><?= icon('user', 'icon icon--sm') ?>My profile</a>
            <a role="menuitem" href="<?= e(url('admin/profile.php#password')) ?>"><?= icon('key', 'icon icon--sm') ?>Change password</a>
            <a role="menuitem" href="<?= e(url('log_out.php')) ?>"><?= icon('log-out', 'icon icon--sm') ?>Sign out</a>
          </div>
        </div>
      </div>
    </header>
    <main class="admin-content" id="main" tabindex="-1">
      <?= render_flash_alerts() ?>
    <?php
}

function admin_footer(array $scripts = []): void
{
    ?>
    </main>
  </div>
</div>
<?php foreach ($scripts as $src): ?>
<script src="<?= e(asset($src)) ?>"></script>
<?php endforeach; ?>
<script src="<?= e(asset('assets/js/flowborn.js')) ?>"></script>
<script src="<?= e(asset('assets/js/admin.js')) ?>"></script>
</body>
</html>
    <?php
}

/*
 * Instant filters. A filter form marked data-live-filter applies itself as soon as a choice changes
 * (admin.js fetches the same page and swaps every [data-live-region] by id), so the submit button is
 * only for browsers without JavaScript; admin.js hides it.
 */
function filter_reset_link(string $href = '?'): string
{
    return '<a class="btn btn--ghost btn--sm" href="' . e($href) . '">' . icon('x', 'icon icon--sm') . 'Reset filters</a>';
}

/** Submit button (no-JS fallback) and a Reset link shown only while a filter is active. */
function filter_actions(bool $filtered, string $resetHref = '?', string $label = 'Filter'): string
{
    return '<div class="filters__actions">'
        . '<button class="btn btn--sm" type="submit" data-filter-submit>' . icon('filter', 'icon icon--sm') . e($label) . '</button>'
        . '<span id="filter-reset" data-live-region>' . ($filtered ? filter_reset_link($resetHref) : '') . '</span></div>';
}

/** Page heading row with optional action buttons (trusted HTML). */
function page_head(string $heading, string $sub = '', string $actions = ''): string
{
    return '<div class="page-head"><div><h2 class="page-head__title">' . e($heading) . '</h2>'
        . ($sub !== '' ? '<p class="page-head__sub">' . e($sub) . '</p>' : '') . '</div>'
        . ($actions !== '' ? '<div class="page-head__actions">' . $actions . '</div>' : '') . '</div>';
}

<?php
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/admin_layout.php';

require_staff('products.view');
$canManage = can('products.manage');

$q = input('q');
$categoryId = input_int('category');
$status = in_array($_GET['status'] ?? '', ['active', 'archived', 'all'], true) ? $_GET['status'] : 'active';
$stock = in_array($_GET['stock'] ?? '', ['low', 'out'], true) ? $_GET['stock'] : '';
$defaultThreshold = (int) setting('low_stock_threshold', '5');

$where = ['1=1'];
$params = [];
if ($q !== '') {
    $where[] = '(p.name LIKE ? OR p.sku LIKE ?)';
    array_push($params, like($q), like($q));
}
if ($categoryId > 0) {
    $where[] = 'p.category_id = ?';
    $params[] = $categoryId;
}
if ($status !== 'all') {
    $where[] = 'p.status = ?';
    $params[] = $status;
}
if ($stock === 'out') {
    $where[] = 'p.stock_qty = 0';
} elseif ($stock === 'low') {
    $where[] = 'p.stock_qty <= COALESCE(p.low_stock_threshold, ?)';
    $params[] = $defaultThreshold;
}
$whereSql = implode(' AND ', $where);

$total = (int) db_value("SELECT COUNT(*) FROM products p WHERE $whereSql", $params);
[$offset, $limit, $page, $pages] = paginate($total, 20);
$products = db_all(
    "SELECT p.*, c.name AS category_name,
       (SELECT path FROM product_images i WHERE i.product_id = p.id ORDER BY sort_order, id LIMIT 1) AS image
     FROM products p JOIN categories c ON c.id = p.category_id
     WHERE $whereSql ORDER BY p.name LIMIT $limit OFFSET $offset",
    $params
);
$categories = db_all('SELECT id, name FROM categories ORDER BY sort_order, name');

admin_header('Products', 'products');
echo page_head('Products', 'Flowers, arrangements and add-ons sold in the shop.',
    $canManage ? '<a class="btn btn--sm" href="' . e(url('admin/product_edit.php')) . '">' . icon('plus', 'icon icon--sm') . 'Add product</a>' : '');
?>
<form class="filters card" method="get" role="search" data-live-filter>
  <div class="field filters__search">
    <label class="visually-hidden" for="q">Search products</label>
    <div class="input-group"><span class="input-group__icon"><?= icon('search') ?></span>
      <input class="input" id="q" name="q" type="search" placeholder="Search name or SKU" value="<?= e($q) ?>"></div>
  </div>
  <div class="field">
    <label class="visually-hidden" for="category">Category</label>
    <select class="select" id="category" name="category">
      <option value="">All categories</option>
      <?php foreach ($categories as $c): ?>
        <option value="<?= (int) $c['id'] ?>"<?= $categoryId === (int) $c['id'] ? ' selected' : '' ?>><?= e($c['name']) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div class="field">
    <label class="visually-hidden" for="status">Status</label>
    <select class="select" id="status" name="status">
      <option value="active"<?= $status === 'active' ? ' selected' : '' ?>>Active</option>
      <option value="archived"<?= $status === 'archived' ? ' selected' : '' ?>>Archived</option>
      <option value="all"<?= $status === 'all' ? ' selected' : '' ?>>All statuses</option>
    </select>
  </div>
  <div class="field">
    <label class="visually-hidden" for="stock">Stock</label>
    <select class="select" id="stock" name="stock">
      <option value="">Any stock level</option>
      <option value="low"<?= $stock === 'low' ? ' selected' : '' ?>>Low stock</option>
      <option value="out"<?= $stock === 'out' ? ' selected' : '' ?>>Out of stock</option>
    </select>
  </div>
  <?php $filtered = $q !== '' || $categoryId || $status !== 'active' || $stock; ?>
  <?= filter_actions((bool) $filtered) ?>
</form>

<div id="live-results" data-live-region>
<section class="card card--flush">
<?php if (!$products): ?>
  <?= !$filtered
      ? empty_state('flower', 'No products yet', 'Add your first bouquet or arrangement to start selling.',
          $canManage ? '<a class="btn btn--sm" href="' . e(url('admin/product_edit.php')) . '">' . icon('plus', 'icon icon--sm') . 'Add product</a>' : '')
      : empty_state('search', 'No products match these filters', 'Try another category, status or stock level, or reset the filters.', filter_reset_link()) ?>
<?php else: ?>
  <div class="table-wrap"><table class="table table--stack">
    <thead><tr><th>Product</th><th>Category</th><th class="num">Price</th><th class="num">Stock</th><th>Status</th><?= $canManage ? '<th class="actions"><span class="visually-hidden">Actions</span></th>' : '' ?></tr></thead>
    <tbody>
    <?php foreach ($products as $p):
        $threshold = $p['low_stock_threshold'] !== null ? (int) $p['low_stock_threshold'] : $defaultThreshold; ?>
      <tr>
        <td data-label="Product">
          <div class="cell-media">
            <?php if ($p['image']): ?><img class="thumb" src="<?= e(url($p['image'])) ?>" alt="" loading="lazy"><?php else: ?><span class="thumb thumb--empty"><?= icon('image', 'icon icon--sm') ?></span><?php endif; ?>
            <div><strong><?= e($p['name']) ?></strong><?= $p['is_featured'] ? ' <span class="badge badge--gold">Featured</span>' : '' ?><br><small class="text-muted"><?= e($p['sku']) ?></small></div>
          </div>
        </td>
        <td data-label="Category"><?= e($p['category_name']) ?></td>
        <td data-label="Price" class="num"><?= money($p['price']) ?></td>
        <td data-label="Stock" class="num">
          <?php if ((int) $p['stock_qty'] === 0): ?><span class="badge badge--danger">Out of stock</span>
          <?php elseif ((int) $p['stock_qty'] <= $threshold): ?><span class="badge badge--warning"><?= (int) $p['stock_qty'] ?> · low</span>
          <?php else: ?><?= (int) $p['stock_qty'] ?><?php endif; ?>
        </td>
        <td data-label="Status"><?= status_badge($p['status']) ?></td>
        <?php if ($canManage): ?>
          <td class="actions"><a class="btn btn--outline btn--sm" href="<?= e(url('admin/product_edit.php?id=' . $p['id'])) ?>"><?= icon('edit', 'icon icon--sm') ?>Edit</a></td>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
<?php endif; ?>
</section>
<?= pagination($page, $pages, $total, 'products') ?>
</div>
<?php admin_footer(); ?>

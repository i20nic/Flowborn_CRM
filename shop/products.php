<?php
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/shop_layout.php';
shop_require_ready();

$q = mb_substr(input('q'), 0, 100);
$catSlug = input('category');
$sort = in_array($_GET['sort'] ?? '', ['new', 'price_asc', 'price_desc', 'name'], true) ? $_GET['sort'] : 'featured';
$inStock = isset($_GET['in_stock']);

$category = $catSlug !== '' ? db_one("SELECT * FROM categories WHERE slug = ? AND status = 'active'", [$catSlug]) : null;
$where = '';
$params = [];
if ($category) { $where .= ' AND p.category_id = ?'; $params[] = (int) $category['id']; }
if ($q !== '') { $where .= ' AND (p.name LIKE ? OR p.description LIKE ? OR c.name LIKE ?)'; array_push($params, like($q), like($q), like($q)); }
if ($inStock) $where .= ' AND p.stock_qty > 0';
$order = match ($sort) {
    'new' => 'p.created_at DESC, p.id DESC',
    'price_asc' => 'p.price ASC, p.name',
    'price_desc' => 'p.price DESC, p.name',
    'name' => 'p.name',
    default => 'p.stock_qty = 0, p.is_featured DESC, c.sort_order, p.name',
};
$total = (int) db_value("SELECT COUNT(*) FROM products p JOIN categories c ON c.id = p.category_id WHERE p.status = 'active' AND c.status = 'active' $where", $params);
[$offset, $limit, $page, $pages] = paginate($total, 24);
$products = db_all(SHOP_PRODUCT_SELECT . " $where ORDER BY $order LIMIT $limit OFFSET $offset", $params);
$categories = db_all("SELECT c.name, c.slug FROM categories c WHERE c.status = 'active'
    AND EXISTS (SELECT 1 FROM products p WHERE p.category_id = c.id AND p.status = 'active') ORDER BY c.sort_order, c.name");

$title = $category ? $category['name'] : ($q !== '' ? 'Search: ' . $q : 'All flowers');
shop_header($title, 'products', $category['description'] ?? '');
?>
<div class="container section">
  <nav class="crumbs" aria-label="Breadcrumb"><a href="<?= e(url('shop/')) ?>">Home</a><span aria-hidden="true">/</span><span aria-current="page"><?= e($title) ?></span></nav>
  <div class="section__head"><div><h1 class="page-title"><?= e($title) ?></h1>
    <?php if ($category && $category['description']): ?><p class="text-muted"><?= e($category['description']) ?></p><?php endif; ?></div></div>

  <div class="catalog">
    <aside class="catalog__filters" aria-label="Filters">
      <form method="get" class="catalog__form">
        <?php if ($q !== ''): ?><input type="hidden" name="q" value="<?= e($q) ?>"><?php endif; ?>
        <div class="field"><label class="field__label" for="category">Category</label>
          <select class="select" id="category" name="category" data-autosubmit>
            <option value="">All categories</option>
            <?php foreach ($categories as $c): ?><option value="<?= e($c['slug']) ?>"<?= $category && $category['slug'] === $c['slug'] ? ' selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?>
          </select></div>
        <div class="field"><label class="field__label" for="sort">Sort by</label>
          <select class="select" id="sort" name="sort" data-autosubmit>
            <?php foreach (['featured' => 'Featured', 'new' => 'Newest', 'price_asc' => 'Price: low to high', 'price_desc' => 'Price: high to low', 'name' => 'Name'] as $k => $l): ?>
              <option value="<?= $k ?>"<?= $sort === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?>
          </select></div>
        <label class="check"><input type="checkbox" name="in_stock" value="1"<?= $inStock ? ' checked' : '' ?> data-autosubmit-check><span>In stock only</span></label>
        <noscript><button class="btn btn--sm" type="submit">Apply</button></noscript>
      </form>
    </aside>
    <div>
      <p class="text-muted small"><?= number_format($total) ?> product<?= $total === 1 ? '' : 's' ?></p>
      <?php if ($products): ?>
        <div class="product-grid"><?php foreach ($products as $p) echo product_card($p); ?></div>
        <?= pagination($page, $pages, $total, 'products') ?>
      <?php else: ?>
        <div class="card"><?= empty_state('search', 'No flowers found', $q !== '' ? 'Try a different word or browse all categories.' : 'Please check back soon.',
            '<a class="btn btn--outline btn--sm" href="' . e(url('shop/products.php')) . '">Browse all flowers</a>') ?></div>
      <?php endif; ?>
    </div>
  </div>
</div>
<?php shop_footer(); ?>

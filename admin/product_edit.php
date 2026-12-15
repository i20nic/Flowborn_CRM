<?php
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/admin_layout.php';

$user = require_staff('products.manage');
$uid = (int) $user['id'];

$id = input_int('id');
$product = $id ? db_one('SELECT * FROM products WHERE id = ?', [$id]) : null;
if ($id && !$product) {
    flash('error', 'That product no longer exists.');
    redirect(url('admin/products.php'));
}
$self = url('admin/product_edit.php' . ($product ? '?id=' . $product['id'] : ''));
const MAX_PRODUCT_IMAGES = 8;

if (is_post()) {
    require_csrf();
    $action = input('action', 'save');

    if ($product && in_array($action, ['archive', 'restore'], true)) {
        $new = $action === 'archive' ? 'archived' : 'active';
        db_exec('UPDATE products SET status = ?, updated_by = ? WHERE id = ?', [$new, $uid, $product['id']]);
        log_activity('product.' . ($action === 'archive' ? 'archived' : 'restored'), 'product', (int) $product['id'], $product['name']);
        flash('success', $product['name'] . ($action === 'archive' ? ' was archived and is hidden from the shop.' : ' is active again.'));
        redirect($self);
    }

    if ($product && in_array($action, ['delete_image', 'main_image'], true)) {
        $img = db_one('SELECT * FROM product_images WHERE id = ? AND product_id = ?', [input_int('image_id'), $product['id']]);
        if ($img && $action === 'delete_image') {
            db_exec('DELETE FROM product_images WHERE id = ?', [(int) $img['id']]);
            delete_upload($img['path']);
            flash('success', 'Image removed.');
        } elseif ($img) {
            db_exec('UPDATE product_images SET sort_order = sort_order + 1 WHERE product_id = ?', [$product['id']]);
            db_exec('UPDATE product_images SET sort_order = 0 WHERE id = ?', [(int) $img['id']]);
            flash('success', 'Main image updated.');
        }
        redirect($self);
    }

    // Save (create or update)
    $in = [
        'name' => input('name'), 'sku' => strtoupper(input('sku')), 'category_id' => input_int('category_id'),
        'description' => input('description'), 'price' => input('price'), 'cost_price' => input('cost_price', '0'),
        'low_stock_threshold' => input('low_stock_threshold'), 'is_featured' => isset($_POST['is_featured']) ? 1 : 0,
        'opening_stock' => input('opening_stock', '0'),
    ];
    $errors = [];
    if ($in['name'] === '' || mb_strlen($in['name']) > 150) $errors['name'] = 'Enter a product name (up to 150 characters).';
    if (!preg_match('/^[A-Z0-9][A-Z0-9\-_.]{1,39}$/', $in['sku'])) $errors['sku'] = 'Use 2–40 letters, numbers, dashes or dots.';
    if (!db_value("SELECT id FROM categories WHERE id = ? AND status = 'active'", [$in['category_id']])
        && !($product && (int) $product['category_id'] === $in['category_id'])) {
        $errors['category_id'] = 'Choose a category.';
    }
    $price = to_cents($in['price']);
    if ($price === null || $price <= 0) $errors['price'] = 'Enter a price, e.g. 1250.00.';
    $cost = $in['cost_price'] === '' ? 0 : to_cents($in['cost_price']);
    if ($cost === null) $errors['cost_price'] = 'Enter a valid amount or leave 0.';
    $threshold = null;
    if ($in['low_stock_threshold'] !== '') {
        if (!ctype_digit($in['low_stock_threshold']) || (int) $in['low_stock_threshold'] > 100000) $errors['low_stock_threshold'] = 'Enter a whole number, or leave blank to use the shop default.';
        else $threshold = (int) $in['low_stock_threshold'];
    }
    $opening = 0;
    if (!$product && can('inventory.adjust')) {
        if (!ctype_digit($in['opening_stock'] ?: '0') || (int) $in['opening_stock'] > 100000) $errors['opening_stock'] = 'Enter a whole number.';
        else $opening = (int) $in['opening_stock'];
    }
    $uploads = upload_list($_FILES['images'] ?? null);
    $existingCount = $product ? (int) db_value('SELECT COUNT(*) FROM product_images WHERE product_id = ?', [$product['id']]) : 0;
    if ($existingCount + count($uploads) > MAX_PRODUCT_IMAGES) $errors['images'] = 'A product can have up to ' . MAX_PRODUCT_IMAGES . ' images.';

    if (!$errors) {
        $stored = [];
        foreach ($uploads as $file) {
            [$path, $err] = store_image_upload($file, 'products');
            if ($err) { $errors['images'] = $err; break; }
            $stored[] = $path;
        }
        if ($errors) foreach ($stored as $p) delete_upload($p);
    }

    if (!$errors) {
        try {
            $productId = db_transaction(function () use ($product, $in, $price, $cost, $threshold, $opening, $stored, $existingCount, $uid) {
                if ($product) {
                    db_exec(
                        'UPDATE products SET name = ?, sku = ?, category_id = ?, description = ?, price = ?, cost_price = ?,
                           low_stock_threshold = ?, is_featured = ?, updated_by = ? WHERE id = ?',
                        [$in['name'], $in['sku'], $in['category_id'], $in['description'] ?: null, from_cents($price), from_cents($cost),
                         $threshold, $in['is_featured'], $uid, (int) $product['id']]
                    );
                    $pid = (int) $product['id'];
                } else {
                    $slug = slugify($in['name']);
                    if (db_value('SELECT id FROM products WHERE slug = ?', [$slug])) $slug .= '-' . strtolower(slugify($in['sku']));
                    $pid = db_exec(
                        'INSERT INTO products (sku, name, slug, category_id, description, price, cost_price, stock_qty, low_stock_threshold, is_featured, created_by, updated_by)
                         VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?)',
                        [$in['sku'], $in['name'], $slug, $in['category_id'], $in['description'] ?: null, from_cents($price), from_cents($cost),
                         $threshold, $in['is_featured'], $uid, $uid]
                    );
                    if ($opening > 0) {
                        $row = db_one('SELECT * FROM products WHERE id = ? FOR UPDATE', [$pid]);
                        apply_stock_change($row, $opening, 'stock_in', 'Opening stock', null, $uid);
                    }
                }
                foreach ($stored as $i => $path) {
                    db_exec('INSERT INTO product_images (product_id, path, sort_order) VALUES (?, ?, ?)', [$pid, $path, $existingCount + $i + 1]);
                }
                log_activity($product ? 'product.updated' : 'product.created', 'product', $pid, $in['name'] . ' (' . $in['sku'] . ')', $uid);
                return $pid;
            });
            flash('success', $product ? 'Product saved.' : 'Product added.');
            redirect(url('admin/product_edit.php?id=' . $productId));
        } catch (mysqli_sql_exception $e) {
            foreach ($stored as $p) delete_upload($p);
            if (!is_duplicate_key($e)) throw $e;
            $errors['sku'] = 'Another product already uses this SKU or name.';
        }
    }
    flash('errors', $errors);
    flash('old', $in);
    redirect($self);
}

$errors = take_flash('errors', []);
$old = take_flash('old', []);
$v = fn(string $k, $default = '') => $old[$k] ?? ($product[$k] ?? $default);
$categories = db_all("SELECT id, name, status FROM categories WHERE status = 'active' OR id = ? ORDER BY sort_order, name", [(int) ($product['category_id'] ?? 0)]);
$images = $product ? db_all('SELECT * FROM product_images WHERE product_id = ? ORDER BY sort_order, id', [$product['id']]) : [];
$movements = $product && can('inventory.view') ? db_all(
    'SELECT m.*, u.firstname, u.lastname FROM inventory_movements m LEFT JOIN user_info u ON u.id = m.performed_by
     WHERE m.product_id = ? ORDER BY m.created_at DESC, m.id DESC LIMIT 8', [$product['id']]) : [];

admin_header($product ? 'Edit product' : 'Add product', 'products');
?>
<a class="back-link" href="<?= e(url('admin/products.php')) ?>"><?= icon('arrow-left', 'icon icon--sm') ?>Products</a>
<?= page_head($product ? $product['name'] : 'Add product', $product ? 'SKU ' . $product['sku'] : 'Create a product for the shop catalogue.',
    $product ? status_badge($product['status']) : '') ?>

<?php if (!$categories): ?>
  <div class="alert alert--warning"><?= icon('alert-triangle') ?><p>Create an active category first in <a href="<?= e(url('admin/categories.php')) ?>">Categories</a>.</p></div>
<?php endif; ?>

<div class="split">
<form class="card form" method="post" enctype="multipart/form-data" data-validate novalidate>
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="save">
  <?php if ($errors): ?><div class="alert alert--error" role="alert"><?= icon('alert-circle') ?><p>Please fix the highlighted fields.</p></div><?php endif; ?>

  <div class="form-row">
    <div class="field">
      <label class="field__label" for="name">Product name</label>
      <input class="input" id="name" name="name" required maxlength="150" value="<?= e($v('name')) ?>" data-msg-required="Enter a product name."<?= field_aria($errors, 'name') ?>>
      <?= field_error($errors, 'name') ?>
    </div>
    <div class="field">
      <label class="field__label" for="sku">SKU</label>
      <input class="input" id="sku" name="sku" required maxlength="40" pattern="[A-Za-z0-9][A-Za-z0-9\-_.]{1,39}" value="<?= e($v('sku')) ?>"
             data-msg-required="Enter a SKU." data-msg-pattern="Use letters, numbers, dashes or dots."<?= field_aria($errors, 'sku') ?>>
      <?= field_error($errors, 'sku') ?>
    </div>
  </div>

  <div class="form-row">
    <div class="field">
      <label class="field__label" for="category_id">Category</label>
      <select class="select" id="category_id" name="category_id" required data-msg-required="Choose a category."<?= field_aria($errors, 'category_id') ?>>
        <option value="">Choose…</option>
        <?php foreach ($categories as $c): ?>
          <option value="<?= (int) $c['id'] ?>"<?= (int) $v('category_id', 0) === (int) $c['id'] ? ' selected' : '' ?>><?= e($c['name']) ?><?= $c['status'] === 'archived' ? ' (archived)' : '' ?></option>
        <?php endforeach; ?>
      </select>
      <?= field_error($errors, 'category_id') ?>
    </div>
    <div class="field">
      <label class="field__label" for="price">Price (₱)</label>
      <input class="input" id="price" name="price" required inputmode="decimal" pattern="\d{1,10}(\.\d{1,2})?" value="<?= e($v('price')) ?>"
             placeholder="0.00" data-msg-required="Enter a price." data-msg-pattern="Use numbers like 1250 or 1250.50."<?= field_aria($errors, 'price') ?>>
      <?= field_error($errors, 'price') ?>
    </div>
  </div>

  <div class="form-row">
    <div class="field">
      <label class="field__label" for="cost_price">Cost price (₱) <span class="text-muted">optional</span></label>
      <input class="input" id="cost_price" name="cost_price" inputmode="decimal" pattern="\d{1,10}(\.\d{1,2})?" value="<?= e($v('cost_price', '0.00')) ?>"
             data-msg-pattern="Use numbers like 800 or 800.50."<?= field_aria($errors, 'cost_price') ?>>
      <p class="field__hint">Used for profit in reports. Never shown to customers.</p>
      <?= field_error($errors, 'cost_price') ?>
    </div>
    <div class="field">
      <label class="field__label" for="low_stock_threshold">Low stock alert at <span class="text-muted">optional</span></label>
      <input class="input" id="low_stock_threshold" name="low_stock_threshold" inputmode="numeric" pattern="\d{1,6}" value="<?= e($v('low_stock_threshold')) ?>"
             placeholder="Shop default (<?= (int) setting('low_stock_threshold', '5') ?>)" data-msg-pattern="Enter a whole number."<?= field_aria($errors, 'low_stock_threshold') ?>>
      <?= field_error($errors, 'low_stock_threshold') ?>
    </div>
  </div>

  <?php if (!$product && can('inventory.adjust')): ?>
  <div class="field">
    <label class="field__label" for="opening_stock">Opening stock</label>
    <input class="input input--narrow" id="opening_stock" name="opening_stock" inputmode="numeric" pattern="\d{1,6}" value="<?= e($old['opening_stock'] ?? '0') ?>"
           data-msg-pattern="Enter a whole number."<?= field_aria($errors, 'opening_stock') ?>>
    <p class="field__hint">Recorded as a "Stock in" movement. Later changes are made in Inventory.</p>
    <?= field_error($errors, 'opening_stock') ?>
  </div>
  <?php elseif ($product): ?>
  <p class="field__hint">Stock on hand: <strong><?= (int) $product['stock_qty'] ?></strong>.
    <?php if (can('inventory.adjust')): ?><a href="<?= e(url('admin/inventory.php?q=' . rawurlencode($product['sku']))) ?>">Adjust in Inventory</a><?php endif; ?></p>
  <?php endif; ?>

  <div class="field">
    <label class="field__label" for="description">Description</label>
    <textarea class="textarea" id="description" name="description" maxlength="5000"><?= e($v('description')) ?></textarea>
  </div>

  <label class="check"><input type="checkbox" name="is_featured" value="1"<?= $v('is_featured', 0) ? ' checked' : '' ?>><span>Feature on the shop home page</span></label>

  <div class="field">
    <label class="field__label" for="images">Add images</label>
    <input class="input input--file" id="images" name="images[]" type="file" multiple <?= image_accept() ?> data-preview="image-preview"<?= field_aria($errors, 'images') ?>>
    <p class="field__hint">JPG, PNG or WebP, up to 5 MB each, <?= MAX_PRODUCT_IMAGES ?> images per product. The first image is the main photo.</p>
    <?= field_error($errors, 'images') ?>
    <div class="image-preview" id="image-preview"></div>
  </div>

  <div class="form-actions">
    <button class="btn" type="submit" data-loading-text="Saving…"><span class="btn__spinner" aria-hidden="true"></span><span class="btn__label"><?= $product ? 'Save changes' : 'Add product' ?></span></button>
    <a class="btn btn--ghost" href="<?= e(url('admin/products.php')) ?>">Cancel</a>
  </div>
</form>

<?php if ($product): ?>
<aside class="stack">
  <section class="card">
    <h3 class="card__title">Images</h3>
    <?php if (!$images): ?>
      <?= empty_state('image', 'No images yet', 'Customers see a placeholder until you add one.') ?>
    <?php else: ?>
      <ul class="gallery-admin">
        <?php foreach ($images as $i => $img): ?>
          <li>
            <img src="<?= e(url($img['path'])) ?>" alt="" loading="lazy">
            <?php if ($i === 0): ?><span class="badge badge--success gallery-admin__main">Main</span><?php endif; ?>
            <div class="gallery-admin__actions">
              <?php if ($i > 0): ?>
              <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="main_image"><input type="hidden" name="image_id" value="<?= (int) $img['id'] ?>">
                <button class="btn btn--outline btn--sm" type="submit">Make main</button></form>
              <?php endif; ?>
              <form method="post" data-confirm="Remove this image?"><?= csrf_field() ?><input type="hidden" name="action" value="delete_image"><input type="hidden" name="image_id" value="<?= (int) $img['id'] ?>">
                <button class="btn btn--ghost btn--sm btn--icon" type="submit" aria-label="Remove image"><?= icon('trash', 'icon icon--sm') ?></button></form>
            </div>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>

  <section class="card">
    <h3 class="card__title">Availability</h3>
    <?php if ($product['status'] === 'active'): ?>
      <p class="text-muted">Archiving hides the product from the shop. Past orders keep their records.</p>
      <form method="post" data-confirm="Archive <?= e($product['name']) ?>? It will be hidden from the shop."><?= csrf_field() ?><input type="hidden" name="action" value="archive">
        <button class="btn btn--outline btn--sm" type="submit"><?= icon('archive', 'icon icon--sm') ?>Archive product</button></form>
    <?php else: ?>
      <p class="text-muted">This product is archived and hidden from the shop.</p>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="restore">
        <button class="btn btn--outline btn--sm" type="submit"><?= icon('restore', 'icon icon--sm') ?>Restore product</button></form>
    <?php endif; ?>
    <?php if ($product['status'] === 'active'): ?>
      <p class="small"><a href="<?= e(url('shop/product.php?slug=' . rawurlencode($product['slug']))) ?>" target="_blank" rel="noopener">View in shop<?= icon('external', 'icon icon--sm icon--inline') ?></a></p>
    <?php endif; ?>
  </section>

  <?php if ($movements): ?>
  <section class="card">
    <h3 class="card__title">Recent stock movements</h3>
    <ul class="movement-list">
      <?php foreach ($movements as $m): ?>
        <li><span class="movement-list__qty <?= $m['quantity_change'] > 0 ? 'is-in' : 'is-out' ?>"><?= $m['quantity_change'] > 0 ? '+' : '' ?><?= (int) $m['quantity_change'] ?></span>
          <span><?= e(label_of(MOVEMENT_TYPES, $m['movement_type'])) ?> · <?= (int) $m['quantity_after'] ?> left<br><small class="text-muted"><?= e(fmt_datetime($m['created_at'])) ?></small></span></li>
      <?php endforeach; ?>
    </ul>
  </section>
  <?php endif; ?>
</aside>
<?php endif; ?>
</div>
<?php admin_footer(); ?>

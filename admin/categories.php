<?php
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/admin_layout.php';

$user = require_staff('products.view');
$canManage = can('products.manage');
$uid = (int) $user['id'];

if (is_post()) {
    require_csrf();
    require_permission('products.manage');
    $action = input('action', 'save');
    $id = input_int('id');
    $cat = $id ? db_one('SELECT * FROM categories WHERE id = ?', [$id]) : null;

    if ($cat && in_array($action, ['archive', 'restore'], true)) {
        db_exec('UPDATE categories SET status = ? WHERE id = ?', [$action === 'archive' ? 'archived' : 'active', $id]);
        log_activity('category.' . ($action === 'archive' ? 'archived' : 'restored'), 'category', $id, $cat['name']);
        flash('success', $cat['name'] . ($action === 'archive' ? ' archived. Its products are hidden from the shop.' : ' restored.'));
        redirect(url('admin/categories.php'));
    }

    $in = ['name' => input('name'), 'description' => input('description'), 'sort_order' => input('sort_order', '0')];
    $errors = [];
    if ($in['name'] === '' || mb_strlen($in['name']) > 100) $errors['name'] = 'Enter a category name (up to 100 characters).';
    if (!preg_match('/^-?\d{1,6}$/', $in['sort_order'])) $errors['sort_order'] = 'Enter a whole number.';
    $image = null;
    if (!$errors && upload_present($_FILES['image'] ?? null)) {
        [$image, $err] = store_image_upload($_FILES['image'], 'categories');
        if ($err) $errors['image'] = $err;
    }
    if (!$errors) {
        try {
            if ($cat) {
                db_exec('UPDATE categories SET name = ?, description = ?, sort_order = ?' . ($image ? ', image_path = ?' : '') . ' WHERE id = ?',
                    array_merge([$in['name'], $in['description'] ?: null, (int) $in['sort_order']], $image ? [$image] : [], [$id]));
                if ($image) delete_upload($cat['image_path']);
                log_activity('category.updated', 'category', $id, $in['name']);
                flash('success', 'Category saved.');
            } else {
                $slug = slugify($in['name']);
                if (db_value('SELECT id FROM categories WHERE slug = ?', [$slug])) $slug .= '-' . bin2hex(random_bytes(2));
                $newId = db_exec('INSERT INTO categories (name, slug, description, image_path, sort_order, created_by) VALUES (?, ?, ?, ?, ?, ?)',
                    [$in['name'], $slug, $in['description'] ?: null, $image, (int) $in['sort_order'], $uid]);
                log_activity('category.created', 'category', $newId, $in['name']);
                flash('success', 'Category added.');
            }
            redirect(url('admin/categories.php'));
        } catch (mysqli_sql_exception $e) {
            delete_upload($image);
            if (!is_duplicate_key($e)) throw $e;
            $errors['name'] = 'A category with this name already exists.';
        }
    }
    flash('errors', $errors);
    flash('old', $in);
    redirect(url('admin/categories.php' . ($cat ? '?edit=' . $id : '')));
}

$errors = take_flash('errors', []);
$old = take_flash('old', []);
$editing = $canManage && input_int('edit') ? db_one('SELECT * FROM categories WHERE id = ?', [input_int('edit')]) : null;
$v = fn(string $k, $d = '') => $old[$k] ?? ($editing[$k] ?? $d);

$categories = db_all(
    "SELECT c.*, COUNT(p.id) AS products, SUM(p.status = 'active') AS active_products
     FROM categories c LEFT JOIN products p ON p.category_id = c.id
     GROUP BY c.id ORDER BY c.status, c.sort_order, c.name"
);

admin_header('Categories', 'categories');
echo page_head('Categories', 'Group products so customers can browse the shop.');
?>
<div class="split<?= $canManage ? '' : ' split--single' ?>">
<section class="card card--flush">
  <?php if (!$categories): ?>
    <?= empty_state('tag', 'No categories yet', 'Add a category to start organising products.') ?>
  <?php else: ?>
  <div class="table-wrap"><table class="table table--stack">
    <thead><tr><th>Category</th><th class="num">Products</th><th class="num">Order</th><th>Status</th><?= $canManage ? '<th class="actions"><span class="visually-hidden">Actions</span></th>' : '' ?></tr></thead>
    <tbody>
    <?php foreach ($categories as $c): ?>
      <tr>
        <td data-label="Category"><div class="cell-media">
          <?php if ($c['image_path']): ?><img class="thumb" src="<?= e(url($c['image_path'])) ?>" alt="" loading="lazy"><?php else: ?><span class="thumb thumb--empty"><?= icon('tag', 'icon icon--sm') ?></span><?php endif; ?>
          <div><strong><?= e($c['name']) ?></strong><?php if ($c['description']): ?><br><small class="text-muted"><?= e(mb_strimwidth($c['description'], 0, 70, '…')) ?></small><?php endif; ?></div>
        </div></td>
        <td data-label="Products" class="num"><a href="<?= e(url('admin/products.php?status=all&category=' . $c['id'])) ?>"><?= (int) $c['products'] ?></a></td>
        <td data-label="Order" class="num"><?= (int) $c['sort_order'] ?></td>
        <td data-label="Status"><?= status_badge($c['status']) ?></td>
        <?php if ($canManage): ?>
        <td class="actions">
          <a class="btn btn--outline btn--sm" href="?edit=<?= (int) $c['id'] ?>"><?= icon('edit', 'icon icon--sm') ?>Edit</a>
          <form class="inline" method="post" <?= $c['status'] === 'active' ? 'data-confirm="Archive ' . e($c['name']) . '? Its products will be hidden from the shop."' : '' ?>>
            <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
            <input type="hidden" name="action" value="<?= $c['status'] === 'active' ? 'archive' : 'restore' ?>">
            <button class="btn btn--ghost btn--sm" type="submit"><?= $c['status'] === 'active' ? 'Archive' : 'Restore' ?></button>
          </form>
        </td>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>

<?php if ($canManage): ?>
<aside>
  <form class="card form" method="post" enctype="multipart/form-data" data-validate novalidate>
    <h3 class="card__title"><?= $editing ? 'Edit category' : 'Add category' ?></h3>
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">
    <?php if ($editing): ?><input type="hidden" name="id" value="<?= (int) $editing['id'] ?>"><?php endif; ?>
    <div class="field">
      <label class="field__label" for="name">Name</label>
      <input class="input" id="name" name="name" required maxlength="100" value="<?= e($v('name')) ?>" data-msg-required="Enter a category name."<?= field_aria($errors, 'name') ?>>
      <?= field_error($errors, 'name') ?>
    </div>
    <div class="field">
      <label class="field__label" for="description">Description</label>
      <textarea class="textarea textarea--short" id="description" name="description" maxlength="1000"><?= e($v('description')) ?></textarea>
    </div>
    <div class="field">
      <label class="field__label" for="sort_order">Display order</label>
      <input class="input input--narrow" id="sort_order" name="sort_order" inputmode="numeric" pattern="-?\d{1,6}" value="<?= e($v('sort_order', '0')) ?>" data-msg-pattern="Enter a whole number."<?= field_aria($errors, 'sort_order') ?>>
      <p class="field__hint">Lower numbers appear first in the shop.</p>
      <?= field_error($errors, 'sort_order') ?>
    </div>
    <div class="field">
      <label class="field__label" for="image">Image <span class="text-muted">optional</span></label>
      <input class="input input--file" id="image" name="image" type="file" <?= image_accept() ?> data-preview="cat-preview"<?= field_aria($errors, 'image') ?>>
      <?= field_error($errors, 'image') ?>
      <div class="image-preview" id="cat-preview"><?php if ($editing && $editing['image_path']): ?><img src="<?= e(url($editing['image_path'])) ?>" alt=""><?php endif; ?></div>
    </div>
    <div class="form-actions">
      <button class="btn" type="submit"><?= $editing ? 'Save category' : 'Add category' ?></button>
      <?php if ($editing): ?><a class="btn btn--ghost" href="<?= e(url('admin/categories.php')) ?>">Cancel</a><?php endif; ?>
    </div>
  </form>
</aside>
<?php endif; ?>
</div>
<?php admin_footer(); ?>

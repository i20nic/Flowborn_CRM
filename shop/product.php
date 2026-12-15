<?php
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/shop_layout.php';
shop_require_ready();

$product = db_one(SHOP_PRODUCT_SELECT . ' AND p.slug = ?', [input('slug')]);
if (!$product) {
    http_response_code(404);
    shop_header('Not found', 'products');
    echo '<div class="container section"><div class="card">'
        . empty_state('flower', 'This product is not available', 'It may have sold out for the season.',
            '<a class="btn btn--sm" href="' . e(url('shop/products.php')) . '">Browse flowers</a>') . '</div></div>';
    shop_footer();
    exit();
}
$images = db_all('SELECT path FROM product_images WHERE product_id = ? ORDER BY sort_order, id', [(int) $product['id']]);
$related = db_all(SHOP_PRODUCT_SELECT . ' AND p.category_id = ? AND p.id <> ? ORDER BY p.stock_qty = 0, RAND() LIMIT 4',
    [(int) $product['category_id'], (int) $product['id']]);
$stock = (int) $product['stock_qty'];
$inCart = cart_get()[(int) $product['id']] ?? 0;
$maxAdd = max(0, min(CART_MAX_QTY, $stock) - $inCart);

shop_header($product['name'], 'products', mb_strimwidth((string) $product['description'], 0, 155, '…'));
?>
<div class="container section">
  <nav class="crumbs" aria-label="Breadcrumb"><a href="<?= e(url('shop/')) ?>">Home</a><span aria-hidden="true">/</span>
    <a href="<?= e(url('shop/products.php?category=' . rawurlencode($product['category_slug']))) ?>"><?= e($product['category_name']) ?></a><span aria-hidden="true">/</span>
    <span aria-current="page"><?= e($product['name']) ?></span></nav>

  <div class="pdp">
    <div class="gallery" data-gallery>
      <div class="gallery__main">
        <?php if ($images): ?><img src="<?= e(url($images[0]['path'])) ?>" alt="<?= e($product['name']) ?>" data-gallery-main>
        <?php else: ?><span class="gallery__placeholder"><?= icon('flower', 'icon icon--lg') ?></span><?php endif; ?>
      </div>
      <?php if (count($images) > 1): ?>
        <ul class="gallery__thumbs" aria-label="More photos">
          <?php foreach ($images as $i => $img): ?>
            <li><button type="button" class="gallery__thumb<?= $i === 0 ? ' is-active' : '' ?>" data-gallery-src="<?= e(url($img['path'])) ?>" aria-label="Photo <?= $i + 1 ?> of <?= count($images) ?>"<?= $i === 0 ? ' aria-current="true"' : '' ?>>
              <img src="<?= e(url($img['path'])) ?>" alt="" loading="lazy"></button></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>

    <div class="pdp__info">
      <p class="eyebrow"><?= e($product['category_name']) ?></p>
      <h1 class="pdp__title"><?= e($product['name']) ?></h1>
      <p class="pdp__price"><?= money($product['price']) ?></p>
      <p class="pdp__stock">
        <?php if ($stock === 0): ?><span class="badge badge--muted">Sold out</span>
        <?php elseif ($stock <= 5): ?><span class="badge badge--rose">Only <?= $stock ?> left</span>
        <?php else: ?><span class="badge badge--success">In stock</span><?php endif; ?>
      </p>

      <?php if ($stock > 0 && $maxAdd > 0): ?>
      <form method="post" action="<?= e(url('shop/cart.php')) ?>" class="pdp__buy">
        <?= csrf_field() ?><input type="hidden" name="action" value="add"><input type="hidden" name="product_id" value="<?= (int) $product['id'] ?>">
        <div class="field"><label class="field__label" for="qty">Quantity</label>
          <div class="qty" data-qty><button type="button" class="qty__btn" data-qty-step="-1" aria-label="Decrease quantity"><?= icon('minus', 'icon icon--sm') ?></button>
            <input class="input qty__input" id="qty" name="qty" type="number" inputmode="numeric" min="1" max="<?= $maxAdd ?>" value="1" required>
            <button type="button" class="qty__btn" data-qty-step="1" aria-label="Increase quantity"><?= icon('plus', 'icon icon--sm') ?></button></div></div>
        <button class="btn btn--block" type="submit"><?= icon('bag', 'icon btn__icon') ?><span class="btn__label">Add to cart</span></button>
        <button class="btn btn--secondary btn--block" type="submit" name="buy_now" value="1">Buy now</button>
      </form>
      <?php elseif ($stock > 0): ?>
        <p class="text-muted">You already have the most we can sell of this item in your cart. <a href="<?= e(url('shop/cart.php')) ?>">View cart</a></p>
      <?php endif; ?>

      <?php if ($product['description']): ?>
        <div class="pdp__desc"><h2 class="pdp__h">Details</h2><p><?= nl2br(e($product['description'])) ?></p></div>
      <?php endif; ?>
      <ul class="pdp__notes">
        <?php if (setting_on('delivery_enabled')): ?><li><?= icon('truck', 'icon icon--sm') ?><span>Delivery<?= to_cents(setting('delivery_fee', '0')) ? ' for ' . money(setting('delivery_fee')) : '' ?><?= setting('delivery_area_note') !== '' ? ' · ' . e(setting('delivery_area_note')) : '' ?></span></li><?php endif; ?>
        <?php if (setting_on('pickup_enabled')): ?><li><?= icon('store', 'icon icon--sm') ?><span>Free store pickup<?= setting('shop_address') !== '' ? ' at ' . e(setting('shop_address')) : '' ?></span></li><?php endif; ?>
        <li><?= icon('wallet', 'icon icon--sm') ?><span>Pay with <?= e(implode(', ', enabled_payment_methods())) ?></span></li>
      </ul>
    </div>
  </div>

  <?php if ($related): ?>
  <section class="section">
    <div class="section__head"><h2>You may also like</h2></div>
    <div class="product-grid"><?php foreach ($related as $p) echo product_card($p); ?></div>
  </section>
  <?php endif; ?>
</div>
<?php shop_footer(); ?>

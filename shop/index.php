<?php
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/shop_layout.php';
shop_require_ready();

$categories = db_all(
    "SELECT c.*, COUNT(p.id) AS n FROM categories c
     JOIN products p ON p.category_id = c.id AND p.status = 'active'
     WHERE c.status = 'active' GROUP BY c.id ORDER BY c.sort_order, c.name");
$featured = db_all(SHOP_PRODUCT_SELECT . ' AND p.is_featured = 1 ORDER BY p.stock_qty = 0, p.updated_at DESC, p.id DESC LIMIT 8');
$newest = db_all(SHOP_PRODUCT_SELECT . ' ORDER BY p.stock_qty = 0, p.created_at DESC, p.id DESC LIMIT 8');

shop_header(setting('shop_tagline', 'Flower shop'), 'home');
?>
<section class="hero">
  <div class="container hero__inner">
    <div class="hero__copy">
      <p class="eyebrow"><?= e(shop_name()) ?></p>
      <h1 class="hero__title"><?= e(setting('storefront_hero_title', 'Flowers for every moment')) ?></h1>
      <p class="hero__text"><?= e(setting('storefront_hero_text', 'Hand-tied bouquets and arrangements, prepared fresh for delivery or pickup.')) ?></p>
      <div class="hero__actions">
        <a class="btn" href="<?= e(url('shop/products.php')) ?>">Shop flowers<?= icon('arrow-right', 'icon btn__icon') ?></a>
        <a class="btn btn--outline" href="<?= e(url('shop/track.php')) ?>">Track an order</a>
      </div>
      <ul class="hero__points">
        <?php if (setting_on('delivery_enabled')): ?><li><?= icon('truck', 'icon icon--sm') ?>Delivery available</li><?php endif; ?>
        <?php if (setting_on('pickup_enabled')): ?><li><?= icon('store', 'icon icon--sm') ?>Store pickup</li><?php endif; ?>
        <li><?= icon('wallet', 'icon icon--sm') ?><?= e(implode(', ', enabled_payment_methods())) ?></li>
      </ul>
    </div>
    <div class="hero__art" aria-hidden="true"><img src="<?= e(url('assets/img/botanical.svg')) ?>" alt="" width="400" height="520"></div>
  </div>
</section>

<?php if ($categories): ?>
<section class="container section">
  <div class="section__head"><h2>Shop by category</h2></div>
  <ul class="category-grid">
    <?php foreach ($categories as $c): ?>
      <li><a class="category-tile" href="<?= e(url('shop/products.php?category=' . rawurlencode($c['slug']))) ?>">
        <?php if ($c['image_path']): ?><img src="<?= e(url($c['image_path'])) ?>" alt="" loading="lazy"><?php else: ?><span class="category-tile__icon"><?= icon('flower', 'icon icon--lg') ?></span><?php endif; ?>
        <span class="category-tile__name"><?= e($c['name']) ?></span><span class="category-tile__count"><?= (int) $c['n'] ?> item<?= (int) $c['n'] === 1 ? '' : 's' ?></span></a></li>
    <?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>

<?php if ($featured): ?>
<section class="container section">
  <div class="section__head"><h2>Featured</h2><a href="<?= e(url('shop/products.php')) ?>">View all<?= icon('arrow-right', 'icon icon--sm icon--inline') ?></a></div>
  <div class="product-grid"><?php foreach ($featured as $p) echo product_card($p); ?></div>
</section>
<?php endif; ?>

<section class="container section">
  <div class="section__head"><h2>New arrivals</h2><?php if ($newest): ?><a href="<?= e(url('shop/products.php?sort=new')) ?>">View all<?= icon('arrow-right', 'icon icon--sm icon--inline') ?></a><?php endif; ?></div>
  <?php if ($newest): ?>
    <div class="product-grid"><?php foreach ($newest as $p) echo product_card($p); ?></div>
  <?php else: ?>
    <div class="card"><?= empty_state('flower', 'New flowers are on the way', 'Our catalogue is being prepared. Please check back soon.') ?></div>
  <?php endif; ?>
</section>

<?php if (setting('shop_description') !== ''): ?>
<section class="container section about">
  <h2>About <?= e(shop_name()) ?></h2>
  <p><?= nl2br(e(setting('shop_description'))) ?></p>
</section>
<?php endif; ?>
<?php shop_footer(); ?>

<?php
/**
 * Storefront frame, cart helpers and product card.
 * The cart lives in the session as [product_id => quantity]; prices and stock
 * are always re-read from the database.
 */

const CART_MAX_QTY = 50;

function shop_require_ready(): void
{
    if (!schema_ready()) {
        http_response_code(503);
        $page_title = 'Opening soon';
        ?>
<!DOCTYPE html>
<html lang="en"><head><?php include APP_ROOT . '/includes/head.php'; ?></head>
<body class="notice-page"><main class="notice-card card">
  <span class="brand"><?= brand_mark() ?><span class="brand__name">Flowborn</span></span>
  <h1 class="notice-card__title">Our shop is opening soon</h1>
  <p>We are getting the shop ready. Please check back shortly.</p>
</main></body></html>
        <?php
        exit();
    }
}

/* ---------- Cart ---------- */

function cart_get(): array
{
    $cart = $_SESSION['cart'] ?? [];
    return is_array($cart) ? array_filter(array_map('intval', $cart), fn($q) => $q > 0) : [];
}

function cart_set(array $cart): void
{
    $_SESSION['cart'] = array_filter($cart, fn($q) => $q > 0);
}

function cart_count(): int
{
    return array_sum(cart_get());
}

/** Cart lines with current product data. Unavailable products are dropped and quantities clamped to stock. */
function cart_lines(?array &$notices = null): array
{
    $notices = [];
    $cart = cart_get();
    if (!$cart) return [];
    $ids = array_keys($cart);
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $rows = db_all(
        "SELECT p.*, (SELECT path FROM product_images i WHERE i.product_id = p.id ORDER BY sort_order, id LIMIT 1) AS image
         FROM products p JOIN categories c ON c.id = p.category_id
         WHERE p.id IN ($marks) AND p.status = 'active' AND c.status = 'active'", $ids);
    $byId = array_column($rows, null, 'id');
    $lines = [];
    $changed = false;
    foreach ($cart as $pid => $qty) {
        $p = $byId[$pid] ?? null;
        if (!$p || (int) $p['stock_qty'] === 0) {
            $notices[] = ($p['name'] ?? 'An item') . ' is no longer available and was removed from your cart.';
            unset($cart[$pid]);
            $changed = true;
            continue;
        }
        if ($qty > (int) $p['stock_qty']) {
            $notices[] = 'Only ' . (int) $p['stock_qty'] . ' of ' . $p['name'] . ' left; your quantity was updated.';
            $qty = $cart[$pid] = (int) $p['stock_qty'];
            $changed = true;
        }
        $unit = to_cents($p['price']);
        $lines[] = ['product' => $p, 'qty' => $qty, 'unit' => $unit, 'total' => $unit * $qty];
    }
    if ($changed) cart_set($cart);
    return $lines;
}

/* ---------- Product helpers ---------- */

const SHOP_PRODUCT_SELECT = "SELECT p.*, c.name AS category_name, c.slug AS category_slug,
    (SELECT path FROM product_images i WHERE i.product_id = p.id ORDER BY sort_order, id LIMIT 1) AS image
  FROM products p JOIN categories c ON c.id = p.category_id
  WHERE p.status = 'active' AND c.status = 'active'";

function product_card(array $p): string
{
    $href = url('shop/product.php?slug=' . rawurlencode($p['slug']));
    $stock = (int) $p['stock_qty'];
    $img = $p['image']
        ? '<img src="' . e(url($p['image'])) . '" alt="" loading="lazy">'
        : '<span class="product-card__placeholder">' . icon('flower', 'icon icon--lg') . '</span>';
    $badge = $stock === 0 ? '<span class="badge badge--muted product-card__badge">Sold out</span>'
        : ($stock <= 3 ? '<span class="badge badge--rose product-card__badge">Only ' . $stock . ' left</span>' : '');
    return '<article class="product-card' . ($stock === 0 ? ' is-sold-out' : '') . '">'
        . '<a class="product-card__media" href="' . e($href) . '" tabindex="-1" aria-hidden="true">' . $img . '</a>' . $badge
        . '<div class="product-card__body"><p class="product-card__cat">' . e($p['category_name']) . '</p>'
        . '<h3 class="product-card__name"><a href="' . e($href) . '">' . e($p['name']) . '</a></h3>'
        . '<p class="product-card__price">' . money($p['price']) . '</p></div></article>';
}

/* ---------- Frame ---------- */

function shop_header(string $title, string $active = '', string $description = ''): void
{
    $customer = current_customer();
    $count = cart_count();
    $announcement = setting('storefront_announcement');
    $page_title = $title;
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php include APP_ROOT . '/includes/head.php'; ?>
<meta name="description" content="<?= e($description !== '' ? $description : setting('shop_tagline', 'Fresh flowers, thoughtfully arranged')) ?>">
<link rel="stylesheet" href="<?= e(asset('assets/css/shop.css')) ?>">
</head>
<body class="shop">
<a class="skip-link" href="#main">Skip to content</a>
<?php if ($announcement !== ''): ?><div class="announcement"><?= e($announcement) ?></div><?php endif; ?>
<header class="shop-header">
  <div class="shop-header__inner container">
    <button class="btn btn--ghost btn--icon shop-header__menu" type="button" data-shop-menu aria-controls="shop-nav" aria-expanded="false" aria-label="Menu"><?= icon('menu') ?></button>
    <a class="brand" href="<?= e(url('shop/')) ?>"><?= shop_logo('brand-mark') ?><span class="brand__name"><?= e(shop_name()) ?></span></a>
    <nav class="shop-nav" id="shop-nav" aria-label="Shop">
      <a href="<?= e(url('shop/')) ?>"<?= $active === 'home' ? ' aria-current="page"' : '' ?>>Home</a>
      <a href="<?= e(url('shop/products.php')) ?>"<?= $active === 'products' ? ' aria-current="page"' : '' ?>>Shop flowers</a>
      <a href="<?= e(url('shop/track.php')) ?>"<?= $active === 'track' ? ' aria-current="page"' : '' ?>>Track order</a>
      <?php if ($customer): ?>
        <a class="shop-nav__mobile" href="<?= e(url('shop/account.php')) ?>">My account</a>
      <?php else: ?>
        <a class="shop-nav__mobile" href="<?= e(url('shop/login.php')) ?>">Sign in</a>
      <?php endif; ?>
    </nav>
    <div class="shop-header__actions">
      <form class="shop-search" action="<?= e(url('shop/products.php')) ?>" method="get" role="search">
        <label class="visually-hidden" for="shop-q">Search flowers</label>
        <input class="input" id="shop-q" name="q" type="search" placeholder="Search flowers" value="<?= e($_GET['q'] ?? '') ?>">
        <button class="btn btn--ghost btn--icon" type="submit" aria-label="Search"><?= icon('search') ?></button>
      </form>
      <a class="icon-link shop-header__account" href="<?= e(url($customer ? 'shop/account.php' : 'shop/login.php')) ?>" aria-label="<?= $customer ? 'My account' : 'Sign in' ?>">
        <?= $customer ? avatar_html(null, $customer['full_name'], 'sm') : icon('user') ?></a>
      <a class="icon-link" href="<?= e(url('shop/cart.php')) ?>" aria-label="Cart, <?= $count ?> item<?= $count === 1 ? '' : 's' ?>">
        <?= icon('bag') ?><?php if ($count): ?><span class="icon-link__count"><?= $count ?></span><?php endif; ?></a>
    </div>
  </div>
</header>
<main id="main" class="shop-main" tabindex="-1">
  <?php $alerts = render_flash_alerts(); if ($alerts !== ''): ?><div class="container shop-alerts"><?= $alerts ?></div><?php endif; ?>
    <?php
}

function shop_footer(): void
{
    $phone = setting('contact_phone');
    $email = setting('contact_email');
    $address = setting('shop_address');
    $hours = setting('business_hours');
    ?>
</main>
<footer class="shop-footer">
  <div class="container shop-footer__grid">
    <div>
      <span class="brand brand--light"><?= shop_logo('brand-mark') ?><span class="brand__name"><?= e(shop_name()) ?></span></span>
      <p class="shop-footer__tag"><?= e(setting('shop_tagline', 'Fresh flowers, thoughtfully arranged')) ?></p>
    </div>
    <div>
      <h2 class="shop-footer__h">Shop</h2>
      <ul><li><a href="<?= e(url('shop/products.php')) ?>">All flowers</a></li><li><a href="<?= e(url('shop/track.php')) ?>">Track an order</a></li>
        <li><a href="<?= e(url('shop/account.php')) ?>">My account</a></li></ul>
    </div>
    <?php if ($phone || $email || $address || $hours): ?>
    <div>
      <h2 class="shop-footer__h">Visit or contact us</h2>
      <ul class="shop-footer__contact">
        <?php if ($address): ?><li><?= icon('map-pin', 'icon icon--sm') ?><span><?= e($address) ?></span></li><?php endif; ?>
        <?php if ($hours): ?><li><?= icon('clock', 'icon icon--sm') ?><span><?= e($hours) ?></span></li><?php endif; ?>
        <?php if ($phone): ?><li><?= icon('phone', 'icon icon--sm') ?><a href="tel:<?= e(preg_replace('/[^0-9+]/', '', $phone)) ?>"><?= e($phone) ?></a></li><?php endif; ?>
        <?php if ($email): ?><li><?= icon('mail', 'icon icon--sm') ?><a href="mailto:<?= e($email) ?>"><?= e($email) ?></a></li><?php endif; ?>
      </ul>
    </div>
    <?php endif; ?>
  </div>
  <div class="container shop-footer__base">
    <span>© <?= date('Y') ?> <?= e(setting('business_name', shop_name())) ?></span>
    <a href="<?= e(url('log_in.php')) ?>">Staff sign-in</a>
  </div>
</footer>
<script src="<?= e(asset('assets/js/flowborn.js')) ?>"></script>
<script src="<?= e(asset('assets/js/admin.js')) ?>"></script>
<script src="<?= e(asset('assets/js/shop.js')) ?>"></script>
</body>
</html>
    <?php
}

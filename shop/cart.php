<?php
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/shop_layout.php';
shop_require_ready();

if (is_post()) {
    require_csrf();
    $cart = cart_get();
    $action = input('action');
    $pid = input_int('product_id');
    $product = $pid ? db_one("SELECT p.id, p.name, p.slug, p.stock_qty FROM products p JOIN categories c ON c.id = p.category_id
                              WHERE p.id = ? AND p.status = 'active' AND c.status = 'active'", [$pid]) : null;

    if ($action === 'add' && $product) {
        $qty = max(1, input_int('qty', 1));
        $limit = min(CART_MAX_QTY, (int) $product['stock_qty']);
        $current = $cart[$pid] ?? 0;
        $requested = $current + $qty;
        $new = min($limit, $requested);
        if ($new <= $current) {
            flash('error', $limit === 0 ? $product['name'] . ' is sold out.' : 'You already have the most we can sell of ' . $product['name'] . ' in your cart.');
        } else {
            $cart[$pid] = $new;
            cart_set($cart);
            if ($new < $requested) {
                flash('info', 'Only ' . $limit . ' of ' . $product['name'] . ' available; your cart has the maximum.');
            } else {
                flash('success', $product['name'] . ' added to your cart.');
            }
        }
        redirect(isset($_POST['buy_now']) ? url('shop/checkout.php') : url('shop/product.php?slug=' . rawurlencode($product['slug'])));
    }
    if ($action === 'update') {
        foreach ((array) ($_POST['qty'] ?? []) as $id => $q) {
            $id = (int) $id;
            if (!isset($cart[$id]) || !is_string($q) || !ctype_digit($q)) continue;
            $cart[$id] = min((int) $q, CART_MAX_QTY);
        }
        cart_set($cart);
        flash('success', 'Cart updated.');
    }
    if ($action === 'remove') {
        unset($cart[$pid]);
        cart_set($cart);
        flash('success', 'Item removed.');
    }
    redirect(url('shop/cart.php'));
}

$lines = cart_lines($notices);
$subtotal = array_sum(array_column($lines, 'total'));

shop_header('Your cart', 'cart');
?>
<div class="container section">
  <h1 class="page-title">Your cart</h1>
  <?php foreach ($notices as $n): ?><div class="alert alert--warning"><?= icon('alert-triangle') ?><p><?= e($n) ?></p></div><?php endforeach; ?>
  <?php if (!$lines): ?>
    <div class="card"><?= empty_state('bag', 'Your cart is empty', 'Browse our bouquets and arrangements to find something lovely.',
        '<a class="btn btn--sm" href="' . e(url('shop/products.php')) . '">Shop flowers</a>') ?></div>
  <?php else: ?>
  <div class="cart">
    <form method="post" class="card cart__items">
      <?= csrf_field() ?><input type="hidden" name="action" value="update">
      <ul class="cart-list">
        <?php foreach ($lines as $l): $p = $l['product']; ?>
          <li class="cart-line">
            <a class="cart-line__media" href="<?= e(url('shop/product.php?slug=' . rawurlencode($p['slug']))) ?>">
              <?php if ($p['image']): ?><img src="<?= e(url($p['image'])) ?>" alt=""><?php else: ?><span class="thumb--empty"><?= icon('flower') ?></span><?php endif; ?></a>
            <div class="cart-line__info"><a class="cart-line__name" href="<?= e(url('shop/product.php?slug=' . rawurlencode($p['slug']))) ?>"><?= e($p['name']) ?></a>
              <span class="text-muted small"><?= money($l['unit'], true) ?> each</span></div>
            <div class="cart-line__qty"><label class="visually-hidden" for="qty-<?= (int) $p['id'] ?>">Quantity of <?= e($p['name']) ?></label>
              <input class="input qty__input" id="qty-<?= (int) $p['id'] ?>" type="number" name="qty[<?= (int) $p['id'] ?>]" min="0" max="<?= min(CART_MAX_QTY, (int) $p['stock_qty']) ?>" value="<?= (int) $l['qty'] ?>" inputmode="numeric"></div>
            <strong class="cart-line__total"><?= money($l['total'], true) ?></strong>
            <button class="btn btn--ghost btn--icon btn--sm" type="submit" form="remove-<?= (int) $p['id'] ?>" aria-label="Remove <?= e($p['name']) ?>"><?= icon('trash', 'icon icon--sm') ?></button>
          </li>
        <?php endforeach; ?>
      </ul>
      <div class="cart__update"><button class="btn btn--outline btn--sm" type="submit"><?= icon('refresh', 'icon icon--sm') ?>Update quantities</button></div>
    </form>
    <?php foreach ($lines as $l): ?>
      <form id="remove-<?= (int) $l['product']['id'] ?>" method="post" hidden><?= csrf_field() ?><input type="hidden" name="action" value="remove"><input type="hidden" name="product_id" value="<?= (int) $l['product']['id'] ?>"></form>
    <?php endforeach; ?>

    <aside class="card cart__summary">
      <h2 class="card__title">Summary</h2>
      <dl class="totals totals--flush">
        <dt>Subtotal</dt><dd><?= money($subtotal, true) ?></dd>
        <?php if (setting_on('delivery_enabled')): ?><dt>Delivery</dt><dd class="text-muted small"><?= to_cents(setting('delivery_fee', '0')) ? money(setting('delivery_fee')) . ' if delivered' : 'Free' ?></dd><?php endif; ?>
      </dl>
      <a class="btn btn--block" href="<?= e(url('shop/checkout.php')) ?>">Checkout<?= icon('arrow-right', 'icon btn__icon') ?></a>
      <a class="btn btn--ghost btn--block" href="<?= e(url('shop/products.php')) ?>">Continue shopping</a>
    </aside>
  </div>
  <?php endif; ?>
</div>
<?php shop_footer(); ?>

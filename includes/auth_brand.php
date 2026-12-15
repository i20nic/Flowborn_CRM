<?php
/** Left-hand brand panel shared by the login and registration pages. */
?>
<aside class="auth-brand" aria-hidden="true">
  <div class="auth-brand__top">
    <span class="brand">
      <?= schema_ready() ? shop_logo('brand-mark brand-mark--lg') : brand_mark('brand-mark brand-mark--lg') ?>
      <span class="brand__name"><?= e(schema_ready() ? shop_name() : 'Flowborn') ?></span>
    </span>
  </div>
  <img class="auth-brand__art" src="<?= e(url('assets/img/botanical.svg')) ?>" alt="" width="400" height="520">
  <div class="auth-brand__copy">
    <p class="auth-brand__eyebrow">Flower shop management</p>
    <p class="auth-brand__quote">Every arrangement, order and stem — tended in one place.</p>
  </div>
</aside>

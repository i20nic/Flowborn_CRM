<?php
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/admin_layout.php';

$user = require_staff('settings.manage');

$textFields = [
    'shop_name' => 60, 'shop_tagline' => 120, 'shop_description' => 1000, 'contact_email' => 255, 'contact_phone' => 30,
    'shop_address' => 500, 'business_hours' => 300, 'business_name' => 150, 'business_registration' => 100,
    'gcash_account_name' => 100, 'gcash_number' => 20, 'bank_name' => 100, 'bank_account_name' => 100, 'bank_account_number' => 40,
    'delivery_area_note' => 500, 'pickup_note' => 500,
    'storefront_hero_title' => 120, 'storefront_hero_text' => 300, 'storefront_announcement' => 200,
];
$toggles = ['payment_cash_enabled', 'payment_gcash_enabled', 'payment_bank_enabled', 'delivery_enabled', 'pickup_enabled'];

if (is_post()) {
    require_csrf();
    if (input('action') === 'remove_logo') {
        $old = setting('shop_logo');
        settings_save(['shop_logo' => ''], (int) $user['id']);
        delete_upload($old);
        log_activity('settings.updated', 'settings', null, 'Removed shop logo');
        flash('success', 'Logo removed. The default Flowborn mark is shown.');
        redirect(url('admin/settings.php'));
    }

    $values = [];
    $errors = [];
    foreach ($textFields as $key => $max) {
        $values[$key] = mb_substr(input($key), 0, $max);
    }
    foreach ($toggles as $key) {
        $values[$key] = isset($_POST[$key]) ? '1' : '0';
    }
    if ($values['shop_name'] === '') $errors['shop_name'] = 'Enter the shop name.';
    if ($values['contact_email'] !== '' && !filter_var($values['contact_email'], FILTER_VALIDATE_EMAIL)) $errors['contact_email'] = 'Enter a valid email address.';
    if ($values['gcash_number'] !== '' && !preg_match('/^[0-9+\s\-]{10,20}$/', $values['gcash_number'])) $errors['gcash_number'] = 'Enter a valid mobile number.';
    $fee = to_cents(input('delivery_fee', '0'));
    if ($fee === null) $errors['delivery_fee'] = 'Enter an amount such as 150.00.';
    else $values['delivery_fee'] = from_cents($fee);
    $low = input('low_stock_threshold', '5');
    if (!ctype_digit($low) || (int) $low > 100000) $errors['low_stock_threshold'] = 'Enter a whole number.';
    else $values['low_stock_threshold'] = (string) (int) $low;
    if ($values['payment_cash_enabled'] . $values['payment_gcash_enabled'] . $values['payment_bank_enabled'] === '000') $errors['payments'] = 'Keep at least one payment method enabled.';
    if ($values['delivery_enabled'] . $values['pickup_enabled'] === '00') $errors['fulfilment'] = 'Keep delivery or pickup enabled.';
    if ($values['payment_gcash_enabled'] === '1' && ($values['gcash_account_name'] === '' || $values['gcash_number'] === '')) $errors['gcash_number'] = 'Enter the GCash name and number, or turn GCash off.';
    if ($values['payment_bank_enabled'] === '1' && ($values['bank_name'] === '' || $values['bank_account_number'] === '')) $errors['bank_account_number'] = 'Enter the bank details, or turn bank transfer off.';

    $logo = null;
    if (!$errors && upload_present($_FILES['shop_logo'] ?? null)) {
        [$logo, $err] = store_image_upload($_FILES['shop_logo'], 'branding');
        if ($err) $errors['shop_logo'] = $err;
    }
    if (!$errors) {
        $oldLogo = setting('shop_logo');
        if ($logo) $values['shop_logo'] = $logo;
        $changed = array_keys(array_diff_assoc($values, array_intersect_key(settings_all(), $values)));
        settings_save($values, (int) $user['id']);
        if ($logo) delete_upload($oldLogo);
        log_activity('settings.updated', 'settings', null, $changed ? 'Changed: ' . implode(', ', $changed) : 'No changes');
        flash('success', 'Settings saved.');
        redirect(url('admin/settings.php'));
    }
    flash('errors', $errors);
    flash('old', $values);
    redirect(url('admin/settings.php'));
}

$errors = take_flash('errors', []);
$old = take_flash('old', []);
$s = fn(string $k) => $old[$k] ?? setting($k);
$checked = fn(string $k) => ($old[$k] ?? setting($k, '0')) === '1' ? ' checked' : '';

/** Text input row. */
function setting_input(string $key, string $label, array $errors, callable $s, string $type = 'text', string $hint = '', string $extra = ''): string
{
    return '<div class="field"><label class="field__label" for="' . $key . '">' . e($label) . '</label>'
        . '<input class="input" id="' . $key . '" name="' . $key . '" type="' . $type . '" value="' . e($s($key)) . '"' . field_aria($errors, $key) . ($extra ? ' ' . $extra : '') . '>'
        . ($hint !== '' ? '<p class="field__hint">' . e($hint) . '</p>' : '') . field_error($errors, $key) . '</div>';
}

admin_header('Settings', 'settings');
echo page_head('Settings', 'Shop details, payment instructions, delivery and storefront text.');
?>
<?php if ($errors): ?><div class="alert alert--error" role="alert"><?= icon('alert-circle') ?><p><?= e($errors['payments'] ?? $errors['fulfilment'] ?? 'Please fix the highlighted fields.') ?></p></div><?php endif; ?>

<form method="post" enctype="multipart/form-data" class="settings-form" data-validate novalidate>
  <?= csrf_field() ?>
  <section class="card form">
    <h3 class="card__title">Shop profile</h3>
    <div class="form-row">
      <?= setting_input('shop_name', 'Shop name', $errors, $s, 'text', '', 'required maxlength="60" data-msg-required="Enter the shop name."') ?>
      <?= setting_input('shop_tagline', 'Tagline', $errors, $s, 'text', '', 'maxlength="120"') ?>
    </div>
    <div class="field"><label class="field__label" for="shop_description">About the shop</label>
      <textarea class="textarea textarea--short" id="shop_description" name="shop_description" maxlength="1000"><?= e($s('shop_description')) ?></textarea></div>
    <div class="logo-field">
      <div class="logo-field__preview"><?= shop_logo('brand-mark brand-mark--xl') ?></div>
      <div class="field">
        <label class="field__label" for="shop_logo">Shop logo</label>
        <input class="input input--file" id="shop_logo" name="shop_logo" type="file" <?= image_accept() ?> data-preview="logo-preview"<?= field_aria($errors, 'shop_logo') ?>>
        <p class="field__hint">Square JPG, PNG or WebP, up to 5 MB. Shown in the shop header and back office. Profile pictures are separate and set by each user.</p>
        <?= field_error($errors, 'shop_logo') ?>
        <div class="image-preview" id="logo-preview"></div>
        <?php if (setting('shop_logo') !== ''): ?>
          <button class="btn btn--ghost btn--sm" type="submit" name="action" value="remove_logo" formnovalidate>Use the default mark instead</button>
        <?php endif; ?>
      </div>
    </div>
  </section>

  <section class="card form">
    <h3 class="card__title">Contact and business</h3>
    <div class="form-row">
      <?= setting_input('contact_email', 'Contact email', $errors, $s, 'email', '', 'maxlength="255"') ?>
      <?= setting_input('contact_phone', 'Contact phone', $errors, $s, 'tel', '', 'maxlength="30"') ?>
    </div>
    <?= setting_input('shop_address', 'Shop address', $errors, $s, 'text', 'Shown for pickup orders.', 'maxlength="500"') ?>
    <?= setting_input('business_hours', 'Business hours', $errors, $s, 'text', 'e.g. Mon–Sat 8:00 AM – 7:00 PM', 'maxlength="300"') ?>
    <div class="form-row">
      <?= setting_input('business_name', 'Registered business name', $errors, $s, 'text', '', 'maxlength="150"') ?>
      <?= setting_input('business_registration', 'DTI / SEC / BIR number', $errors, $s, 'text', '', 'maxlength="100"') ?>
    </div>
  </section>

  <section class="card form">
    <h3 class="card__title">Payment methods</h3>
    <p class="text-muted">Customers see these instructions at checkout. GCash and bank payments stay "Pending" until staff verify them.</p>
    <?= field_error($errors, 'payments') ?>
    <label class="check"><input type="checkbox" name="payment_cash_enabled" value="1"<?= $checked('payment_cash_enabled') ?>><span><strong>Cash</strong>: on pickup or delivery</span></label>
    <label class="check"><input type="checkbox" name="payment_gcash_enabled" value="1"<?= $checked('payment_gcash_enabled') ?>><span><strong>GCash</strong></span></label>
    <div class="form-row form-row--indent">
      <?= setting_input('gcash_account_name', 'GCash account name', $errors, $s, 'text', '', 'maxlength="100"') ?>
      <?= setting_input('gcash_number', 'GCash number', $errors, $s, 'tel', '', 'maxlength="20"') ?>
    </div>
    <label class="check"><input type="checkbox" name="payment_bank_enabled" value="1"<?= $checked('payment_bank_enabled') ?>><span><strong>Bank transfer</strong></span></label>
    <div class="form-row form-row--indent form-row--3">
      <?= setting_input('bank_name', 'Bank', $errors, $s, 'text', '', 'maxlength="100"') ?>
      <?= setting_input('bank_account_name', 'Account name', $errors, $s, 'text', '', 'maxlength="100"') ?>
      <?= setting_input('bank_account_number', 'Account number', $errors, $s, 'text', '', 'maxlength="40"') ?>
    </div>
  </section>

  <section class="card form">
    <h3 class="card__title">Delivery and pickup</h3>
    <?= field_error($errors, 'fulfilment') ?>
    <label class="check"><input type="checkbox" name="delivery_enabled" value="1"<?= $checked('delivery_enabled') ?>><span><strong>Delivery</strong></span></label>
    <div class="form-row form-row--indent">
      <?= setting_input('delivery_fee', 'Delivery fee (₱)', $errors, $s, 'text', 'Flat fee added to delivery orders.', 'inputmode="decimal" pattern="\d{1,10}(\.\d{1,2})?" data-msg-pattern="Use numbers like 150.00."') ?>
      <?= setting_input('delivery_area_note', 'Delivery area note', $errors, $s, 'text', 'e.g. Within Quezon City only', 'maxlength="500"') ?>
    </div>
    <label class="check"><input type="checkbox" name="pickup_enabled" value="1"<?= $checked('pickup_enabled') ?>><span><strong>Store pickup</strong></span></label>
    <div class="form-row--indent"><?= setting_input('pickup_note', 'Pickup instructions', $errors, $s, 'text', '', 'maxlength="500"') ?></div>
  </section>

  <section class="card form">
    <h3 class="card__title">Inventory and storefront</h3>
    <?= setting_input('low_stock_threshold', 'Default low stock alert level', $errors, $s, 'text', 'Products without their own level use this number.', 'inputmode="numeric" pattern="\d{1,6}"') ?>
    <?= setting_input('storefront_hero_title', 'Home page headline', $errors, $s, 'text', '', 'maxlength="120"') ?>
    <?= setting_input('storefront_hero_text', 'Home page text', $errors, $s, 'text', '', 'maxlength="300"') ?>
    <?= setting_input('storefront_announcement', 'Announcement bar', $errors, $s, 'text', 'Optional short notice at the top of the shop, e.g. holiday hours.', 'maxlength="200"') ?>
  </section>

  <div class="sticky-actions"><button class="btn" type="submit" name="action" value="save" data-loading-text="Saving…"><span class="btn__spinner" aria-hidden="true"></span><span class="btn__label">Save settings</span></button></div>
</form>
<?php admin_footer(); ?>

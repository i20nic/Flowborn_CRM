<?php
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/admin_layout.php';

$user = require_staff();
$uid = (int) $user['id'];

if (is_post()) {
    require_csrf();
    $action = input('action');

    if ($action === 'password') {
        $errors = change_own_password($user, (string) ($_POST['current_password'] ?? ''), (string) ($_POST['new_password'] ?? ''), (string) ($_POST['confirm_password'] ?? ''));
        if ($errors) {
            flash('errors', $errors);
        } else {
            flash('success', 'Password changed.');
        }
        redirect(url('admin/profile.php#password'));
    }

    if ($action === 'remove_avatar') {
        db_exec('UPDATE user_info SET avatar = NULL WHERE id = ?', [$uid]);
        delete_upload($user['avatar']);
        log_activity('profile.avatar', 'user', $uid, 'Removed');
        flash('success', 'Profile picture removed.');
        redirect(url('admin/profile.php'));
    }

    // Profile details and picture
    $in = ['firstname' => input('firstname'), 'lastname' => input('lastname'), 'phone' => input('phone')];
    $errors = [];
    if ($in['firstname'] === '' || mb_strlen($in['firstname']) > 60) $errors['firstname'] = 'Enter your first name.';
    if ($in['lastname'] === '' || mb_strlen($in['lastname']) > 60) $errors['lastname'] = 'Enter your last name.';
    if ($in['phone'] !== '' && !preg_match('/^[0-9+()\-\s]{7,30}$/', $in['phone'])) $errors['phone'] = 'Enter a valid phone number or leave it blank.';
    if (!$errors && $in['phone'] !== '' && db_value('SELECT id FROM user_info WHERE phone = ? AND id <> ?', [$in['phone'], $uid])) $errors['phone'] = 'This phone number is used by another account.';
    $avatar = null;
    if (!$errors && upload_present($_FILES['avatar'] ?? null)) {
        [$avatar, $err] = store_image_upload($_FILES['avatar'], 'avatars');
        if ($err) $errors['avatar'] = $err;
    }
    if ($errors) {
        flash('errors', $errors);
        flash('old', $in);
        redirect(url('admin/profile.php'));
    }
    // Names are stored HTML-escaped, matching the existing records.
    db_exec('UPDATE user_info SET firstname = ?, lastname = ?, phone = ?' . ($avatar ? ', avatar = ?' : '') . ' WHERE id = ?',
        array_merge([htmlspecialchars($in['firstname'], ENT_QUOTES, 'UTF-8'), htmlspecialchars($in['lastname'], ENT_QUOTES, 'UTF-8'), $in['phone'] ?: null],
            $avatar ? [$avatar] : [], [$uid]));
    if ($avatar) {
        delete_upload($user['avatar']);
        log_activity('profile.avatar', 'user', $uid, 'Uploaded');
    }
    log_activity('profile.updated', 'user', $uid);
    $_SESSION['user_info'] = htmlspecialchars($in['firstname'], ENT_QUOTES, 'UTF-8');
    flash('success', 'Profile saved.');
    redirect(url('admin/profile.php'));
}

$errors = take_flash('errors', []);
$old = take_flash('old', []);
$name = person_name($user);
$v = fn(string $k) => $old[$k] ?? html_entity_decode((string) ($user[$k] ?? ''), ENT_QUOTES, 'UTF-8');

admin_header('My profile', '');
echo page_head('My profile', role_label($user['role']) . ' · ' . $user['email']);
?>
<div class="split split--even">
  <form class="card form" method="post" enctype="multipart/form-data" data-validate novalidate>
    <h3 class="card__title">Profile</h3>
    <?= csrf_field() ?><input type="hidden" name="action" value="profile">
    <div class="avatar-field">
      <?= avatar_html($user['avatar'], $name, 'lg') ?>
      <div class="field">
        <label class="field__label" for="avatar">Profile picture</label>
        <input class="input input--file" id="avatar" name="avatar" type="file" <?= image_accept() ?> data-preview="avatar-preview"<?= field_aria($errors, 'avatar') ?>>
        <p class="field__hint">JPG, PNG or WebP, up to 5 MB. Without a picture, your initials are shown.</p>
        <?= field_error($errors, 'avatar') ?>
        <div class="image-preview image-preview--round" id="avatar-preview"></div>
        <?php if ($user['avatar']): ?><button class="btn btn--ghost btn--sm" type="submit" name="action" value="remove_avatar" formnovalidate>Remove picture</button><?php endif; ?>
      </div>
    </div>
    <div class="form-row">
      <div class="field"><label class="field__label" for="firstname">First name</label>
        <input class="input" id="firstname" name="firstname" required maxlength="60" value="<?= e($v('firstname')) ?>"<?= field_aria($errors, 'firstname') ?>><?= field_error($errors, 'firstname') ?></div>
      <div class="field"><label class="field__label" for="lastname">Last name</label>
        <input class="input" id="lastname" name="lastname" required maxlength="60" value="<?= e($v('lastname')) ?>"<?= field_aria($errors, 'lastname') ?>><?= field_error($errors, 'lastname') ?></div>
    </div>
    <div class="field"><label class="field__label" for="email">Email</label>
      <input class="input" id="email" type="email" value="<?= e($user['email']) ?>" disabled><p class="field__hint">Ask the Super Admin to change your sign-in email.</p></div>
    <div class="field"><label class="field__label" for="phone">Phone</label>
      <input class="input" id="phone" name="phone" type="tel" maxlength="30" value="<?= e($v('phone')) ?>"<?= field_aria($errors, 'phone') ?>><?= field_error($errors, 'phone') ?></div>
    <div class="form-actions"><button class="btn" type="submit">Save profile</button></div>
  </form>

  <form class="card form" method="post" id="password" data-validate novalidate>
    <h3 class="card__title">Change password</h3>
    <?= csrf_field() ?><input type="hidden" name="action" value="password">
    <div class="field"><label class="field__label" for="current_password">Current password</label>
      <?= password_input('current_password', $errors, 'autocomplete="current-password"') ?><?= field_error($errors, 'current_password') ?></div>
    <div class="field"><label class="field__label" for="new_password">New password</label>
      <?= password_input('new_password', $errors, 'autocomplete="new-password" maxlength="72"') ?><?= field_error($errors, 'new_password') ?>
      <?= password_strength('new_password') ?></div>
    <div class="field"><label class="field__label" for="confirm_password">Confirm new password</label>
      <?= password_input('confirm_password', $errors, 'autocomplete="new-password" data-match="new_password"') ?><?= field_error($errors, 'confirm_password') ?></div>
    <div class="form-actions"><button class="btn" type="submit">Change password</button></div>
    <p class="field__hint">Last changed: <?= e(fmt_datetime($user['password_changed_at'])) ?></p>
  </form>
</div>
<?php admin_footer(); ?>

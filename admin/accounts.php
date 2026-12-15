<?php
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/admin_layout.php';

$me = require_staff('users.manage');
$myId = (int) $me['id'];
$assignable = db_all("SELECT name, label FROM roles WHERE name <> 'super_admin' ORDER BY is_system DESC, id");
$assignableNames = array_column($assignable, 'name');

if (is_post()) {
    require_csrf();
    $action = input('action');
    $target = input_int('id') ? db_one('SELECT * FROM user_info WHERE id = ?', [input_int('id')]) : null;

    if ($action === 'create') {
        $in = ['firstname' => input('firstname'), 'lastname' => input('lastname'), 'email' => strtolower(input('email')),
               'phone' => input('phone'), 'role' => input('role')];
        $errors = [];
        foreach (['firstname' => 'first', 'lastname' => 'last'] as $k => $w) {
            if ($in[$k] === '' || mb_strlen($in[$k]) > 60) $errors[$k] = 'Enter a ' . $w . ' name (up to 60 characters).';
        }
        if (!filter_var($in['email'], FILTER_VALIDATE_EMAIL) || strlen($in['email']) > 100) $errors['email'] = 'Enter a valid email address.';
        if ($in['phone'] !== '' && !preg_match('/^[0-9+()\-\s]{7,30}$/', $in['phone'])) $errors['phone'] = 'Enter a valid phone number or leave it blank.';
        if (!in_array($in['role'], $assignableNames, true)) $errors['role'] = 'Choose a role.';
        if (!$errors && db_value('SELECT id FROM user_info WHERE email = ?', [$in['email']])) $errors['email'] = 'An account with this email already exists.';
        if (!$errors && $in['phone'] !== '' && db_value('SELECT id FROM user_info WHERE phone = ?', [$in['phone']])) $errors['phone'] = 'This phone number is already used.';
        if ($errors) {
            flash('errors', $errors);
            flash('old', $in);
            redirect(url('admin/accounts.php?new=1'));
        }
        $temp = generate_temp_password();
        try {
            $newId = db_exec(
                'INSERT INTO user_info (firstname, lastname, email, phone, password, role, status, must_change_password, temp_password_expires_at, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, \'active\', 1, ?, ?)',
                [htmlspecialchars($in['firstname'], ENT_QUOTES, 'UTF-8'), htmlspecialchars($in['lastname'], ENT_QUOTES, 'UTF-8'), $in['email'],
                 $in['phone'] ?: null, password_hash($temp, PASSWORD_DEFAULT), $in['role'], date('Y-m-d H:i:s', time() + TEMP_PASSWORD_TTL_HOURS * 3600), $myId]
            );
        } catch (mysqli_sql_exception $e) {
            if (!is_duplicate_key($e)) throw $e;
            flash('errors', ['email' => 'An account with this email or phone already exists.']);
            flash('old', $in);
            redirect(url('admin/accounts.php?new=1'));
        }
        log_activity('account.created', 'user', $newId, $in['email'] . ' as ' . role_label($in['role']));
        // Shown once on the next page only; never stored or logged.
        flash('temp_password', ['email' => $in['email'], 'password' => $temp]);
        redirect(url('admin/accounts.php'));
    }

    if (!$target) {
        flash('error', 'Account not found.');
        redirect(url('admin/accounts.php'));
    }
    if ((int) $target['id'] === $myId || $target['role'] === 'super_admin') {
        flash('error', 'Super Admin accounts cannot be changed here. Use My profile for your own account.');
        redirect(url('admin/accounts.php'));
    }
    $email = $target['email'];

    switch ($action) {
        case 'reset':
            $temp = generate_temp_password();
            db_exec('UPDATE user_info SET password = ?, must_change_password = 1, temp_password_expires_at = ? WHERE id = ?',
                [password_hash($temp, PASSWORD_DEFAULT), date('Y-m-d H:i:s', time() + TEMP_PASSWORD_TTL_HOURS * 3600), (int) $target['id']]);
            log_activity('account.password_reset', 'user', (int) $target['id'], $email);
            flash('temp_password', ['email' => $email, 'password' => $temp]);
            break;
        case 'disable':
        case 'enable':
            db_exec('UPDATE user_info SET status = ? WHERE id = ?', [$action === 'disable' ? 'disabled' : 'active', (int) $target['id']]);
            log_activity('account.' . ($action === 'disable' ? 'disabled' : 'enabled'), 'user', (int) $target['id'], $email);
            flash('success', $email . ($action === 'disable' ? ' can no longer sign in.' : ' can sign in again.'));
            break;
        case 'role':
            $role = input('role');
            if (!in_array($role, $assignableNames, true)) {
                flash('error', 'Choose a valid role.');
                break;
            }
            db_exec('UPDATE user_info SET role = ? WHERE id = ?', [$role, (int) $target['id']]);
            log_activity('account.role_changed', 'user', (int) $target['id'], $email . ': ' . role_label($target['role']) . ' → ' . role_label($role));
            flash('success', 'Role updated for ' . $email . '.');
            break;
        default:
            flash('error', 'Unknown action.');
    }
    redirect(url('admin/accounts.php'));
}

$errors = take_flash('errors', []);
$old = take_flash('old', []);
$temp = take_flash('temp_password');
// Filters (instant in the browser; plain GET parameters without JavaScript).
$allRoles = db_all('SELECT name, label FROM roles ORDER BY is_system DESC, id');
$q = input('q');
$roleFilter = input('role');
if ($roleFilter !== 'none' && !in_array($roleFilter, array_column($allRoles, 'name'), true)) $roleFilter = '';
$statusFilter = in_array(input('status'), ['active', 'disabled'], true) ? input('status') : '';
$where = ['1=1'];
$params = [];
if ($q !== '') { $where[] = '(u.firstname LIKE ? OR u.lastname LIKE ? OR u.email LIKE ? OR u.phone LIKE ?)'; array_push($params, like($q), like($q), like($q), like($q)); }
if ($roleFilter === 'none') $where[] = 'u.role IS NULL';
elseif ($roleFilter !== '') { $where[] = 'u.role = ?'; $params[] = $roleFilter; }
if ($statusFilter !== '') { $where[] = 'u.status = ?'; $params[] = $statusFilter; }
$filtered = $q !== '' || $roleFilter !== '' || $statusFilter !== '';
$accounts = db_all('SELECT u.*, c.firstname AS c_first, c.lastname AS c_last FROM user_info u LEFT JOIN user_info c ON c.id = u.created_by
    WHERE ' . implode(' AND ', $where) . ' ORDER BY u.role IS NULL, FIELD(u.role, \'super_admin\', \'admin\', \'staff\'), u.firstname', $params);
$showForm = isset($_GET['new']) || $errors;

admin_header('Accounts', 'accounts');
echo page_head('Accounts', 'Back-office accounts. New accounts get a temporary password that expires after 24 hours.',
    '<button class="btn btn--sm" type="button" data-dialog="new-account">' . icon('plus', 'icon icon--sm') . 'New account</button>');
?>
<?php if ($temp): ?>
  <div class="alert alert--success temp-pass" role="status">
    <?= icon('key') ?>
    <div>
      <p><strong>Temporary password for <?= e($temp['email']) ?></strong></p>
      <p class="temp-pass__value"><code id="temp-pass"><?= e($temp['password']) ?></code>
        <button class="btn btn--outline btn--sm" type="button" data-copy="temp-pass"><?= icon('copy', 'icon icon--sm') ?>Copy</button></p>
      <p class="small">Shown only once and not stored anywhere. Share it privately. It expires in 24 hours and must be changed at first sign-in.</p>
    </div>
  </div>
<?php endif; ?>

<form class="filters card" method="get" role="search" data-live-filter>
  <div class="field filters__search"><label class="visually-hidden" for="q">Search accounts</label>
    <div class="input-group"><span class="input-group__icon"><?= icon('search') ?></span>
      <input class="input" id="q" name="q" type="search" placeholder="Name, email or phone" value="<?= e($q) ?>"></div></div>
  <div class="field"><label class="visually-hidden" for="role-filter">Role</label>
    <select class="select" id="role-filter" name="role"><option value="">All roles</option>
      <?php foreach ($allRoles as $r): ?><option value="<?= e($r['name']) ?>"<?= $roleFilter === $r['name'] ? ' selected' : '' ?>><?= e($r['label'] ?: $r['name']) ?></option><?php endforeach; ?>
      <option value="none"<?= $roleFilter === 'none' ? ' selected' : '' ?>>No role (no access)</option></select></div>
  <div class="field"><label class="visually-hidden" for="status-filter">Status</label>
    <select class="select" id="status-filter" name="status"><option value="">Any status</option>
      <option value="active"<?= $statusFilter === 'active' ? ' selected' : '' ?>>Active</option>
      <option value="disabled"<?= $statusFilter === 'disabled' ? ' selected' : '' ?>>Disabled</option></select></div>
  <?= filter_actions($filtered) ?>
</form>

<div id="live-results" data-live-region>
<section class="card card--flush">
  <?php if (!$accounts): ?>
  <?= empty_state('search', 'No accounts match these filters', 'Try another name, role or status, or reset the filters.', filter_reset_link()) ?>
  <?php else: ?>
  <div class="table-wrap"><table class="table table--stack">
    <thead><tr><th>Account</th><th>Role</th><th>Status</th><th>Last sign-in</th><th class="actions"><span class="visually-hidden">Actions</span></th></tr></thead>
    <tbody>
    <?php foreach ($accounts as $a):
        $name = person_name($a);
        $exp = temp_password_expires_at($a);
        $locked = (int) $a['id'] === $myId || $a['role'] === 'super_admin'; ?>
      <tr>
        <td data-label="Account"><div class="cell-media"><?= avatar_html($a['avatar'], $name, 'sm') ?>
          <div><strong><?= e($name) ?></strong><?= (int) $a['id'] === $myId ? ' <span class="badge badge--muted">You</span>' : '' ?><br>
          <small class="text-muted"><?= e($a['email']) ?><?= $a['phone'] ? ' · ' . e($a['phone']) : '' ?></small></div></div></td>
        <td data-label="Role">
          <?php if ($locked): ?><?= e(role_label($a['role'])) ?>
          <?php else: ?>
            <form method="post" class="inline-select">
              <?= csrf_field() ?><input type="hidden" name="action" value="role"><input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
              <label class="visually-hidden" for="role-<?= (int) $a['id'] ?>">Role for <?= e($name) ?></label>
              <select class="select select--sm" id="role-<?= (int) $a['id'] ?>" name="role" data-autosubmit data-confirm-change="Change the role for <?= e($a['email']) ?>?">
                <?php if ($a['role'] === null || !in_array($a['role'], $assignableNames, true)): ?><option value="" selected disabled>No role (no access)</option><?php endif; ?>
                <?php foreach ($assignable as $r): ?><option value="<?= e($r['name']) ?>"<?= $a['role'] === $r['name'] ? ' selected' : '' ?>><?= e($r['label'] ?: $r['name']) ?></option><?php endforeach; ?>
              </select>
            </form>
          <?php endif; ?>
        </td>
        <td data-label="Status"><?= status_badge($a['status']) ?>
          <?php if ($exp !== null): ?><br><small class="<?= $exp < time() ? 'text-danger' : 'text-muted' ?>"><?= $exp < time() ? 'Temporary password expired' : 'Temporary password until ' . e(date('M j, g:i A', $exp)) ?></small><?php endif; ?></td>
        <td data-label="Last sign-in"><?= e(fmt_datetime($a['last_login_at'])) ?></td>
        <td class="actions">
          <?php if (!$locked): ?>
            <form method="post" class="inline" data-confirm="Issue a new temporary password for <?= e($a['email']) ?>? Their current password stops working immediately.">
              <?= csrf_field() ?><input type="hidden" name="action" value="reset"><input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
              <button class="btn btn--outline btn--sm" type="submit"><?= icon('key', 'icon icon--sm') ?>Reset password</button></form>
            <form method="post" class="inline"<?= $a['status'] === 'active' ? ' data-confirm="Disable ' . e($a['email']) . '? They will be signed out and cannot sign in."' : '' ?>>
              <?= csrf_field() ?><input type="hidden" name="action" value="<?= $a['status'] === 'active' ? 'disable' : 'enable' ?>"><input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
              <button class="btn btn--ghost btn--sm" type="submit"><?= $a['status'] === 'active' ? 'Disable' : 'Enable' ?></button></form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>
<nav class="pager" aria-label="Results"><span class="pager__info"><?= count($accounts) ?> account<?= count($accounts) === 1 ? '' : 's' ?></span></nav>
</div>
<p class="text-muted small section-gap">Accounts are disabled, never deleted, so the activity history stays complete. Accounts without a role can sign in but see no back-office pages.</p>

<dialog class="modal" id="new-account" aria-labelledby="new-account-title"<?= $showForm ? ' data-open' : '' ?>>
  <form method="post" class="form" data-validate novalidate>
    <header class="modal__header"><h2 class="modal__title" id="new-account-title">New account</h2>
      <button class="btn btn--ghost btn--icon" type="button" data-dialog-close aria-label="Close"><?= icon('x') ?></button></header>
    <div class="modal__body form">
      <?= csrf_field() ?><input type="hidden" name="action" value="create">
      <div class="form-row">
        <div class="field"><label class="field__label" for="firstname">First name</label>
          <input class="input" id="firstname" name="firstname" required maxlength="60" value="<?= e($old['firstname'] ?? '') ?>"<?= field_aria($errors, 'firstname') ?>><?= field_error($errors, 'firstname') ?></div>
        <div class="field"><label class="field__label" for="lastname">Last name</label>
          <input class="input" id="lastname" name="lastname" required maxlength="60" value="<?= e($old['lastname'] ?? '') ?>"<?= field_aria($errors, 'lastname') ?>><?= field_error($errors, 'lastname') ?></div>
      </div>
      <div class="field"><label class="field__label" for="email">Email</label>
        <input class="input" id="email" name="email" type="email" required maxlength="100" value="<?= e($old['email'] ?? '') ?>"<?= field_aria($errors, 'email') ?>><?= field_error($errors, 'email') ?></div>
      <div class="field"><label class="field__label" for="phone">Phone <span class="text-muted">optional</span></label>
        <input class="input" id="phone" name="phone" type="tel" maxlength="30" value="<?= e($old['phone'] ?? '') ?>"<?= field_aria($errors, 'phone') ?>><?= field_error($errors, 'phone') ?></div>
      <div class="field"><label class="field__label" for="role">Role</label>
        <select class="select" id="role" name="role" required<?= field_aria($errors, 'role') ?>>
          <?php foreach ($assignable as $r): ?><option value="<?= e($r['name']) ?>"<?= ($old['role'] ?? 'staff') === $r['name'] ? ' selected' : '' ?>><?= e($r['label'] ?: $r['name']) ?></option><?php endforeach; ?>
        </select><?= field_error($errors, 'role') ?></div>
      <p class="field__hint">A 14-character temporary password is generated and shown once. It expires after 24 hours and must be changed at first sign-in.</p>
    </div>
    <footer class="modal__footer"><button class="btn btn--ghost" type="button" data-dialog-close>Cancel</button><button class="btn" type="submit">Create account</button></footer>
  </form>
</dialog>
<?php admin_footer(); ?>

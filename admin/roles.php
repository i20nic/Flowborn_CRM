<?php
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/admin_layout.php';

$me = require_staff('roles.manage');

$roles = db_all("SELECT * FROM roles WHERE name <> 'super_admin' ORDER BY is_system DESC, id");
$permissions = db_all('SELECT * FROM permissions ORDER BY id');
$grantable = array_column(array_filter($permissions, fn($p) => !$p['super_admin_only']), 'id', 'perm_key');

if (is_post()) {
    require_csrf();
    if (input('action') === 'create') {
        $label = input('label');
        $name = trim(preg_replace('/[^a-z0-9]+/', '_', strtolower($label)), '_');
        if ($label === '' || mb_strlen($label) > 60 || $name === '') {
            flash('error', 'Enter a role name (up to 60 characters).');
        } elseif ($name === 'super_admin' || db_value('SELECT id FROM roles WHERE name = ?', [$name])) {
            flash('error', 'A role with this name already exists.');
        } else {
            $id = db_exec('INSERT INTO roles (name, label, description, is_system) VALUES (?, ?, ?, 0)', [$name, $label, mb_substr(input('description'), 0, 255)]);
            log_activity('role.created', 'role', $id, $label);
            flash('success', 'Role created with no permissions. Tick what it may do below.');
        }
        redirect(url('admin/roles.php'));
    }

    // Save the whole matrix in one transaction.
    $posted = (array) ($_POST['perm'] ?? []);
    $changes = [];
    db_transaction(function () use ($roles, $grantable, $posted, $me, &$changes) {
        foreach ($roles as $role) {
            $want = [];
            foreach ((array) ($posted[$role['id']] ?? []) as $key => $_) {
                if (isset($grantable[$key])) $want[] = (int) $grantable[$key];
            }
            $have = array_map('intval', array_column(db_all('SELECT permission_id FROM role_permissions WHERE role_id = ? FOR UPDATE', [(int) $role['id']]), 'permission_id'));
            $add = array_diff($want, $have);
            $remove = array_diff($have, $want);
            foreach ($add as $pid) {
                db_exec('INSERT INTO role_permissions (role_id, permission_id, granted_by) VALUES (?, ?, ?)', [(int) $role['id'], $pid, (int) $me['id']]);
            }
            foreach ($remove as $pid) {
                db_exec('DELETE FROM role_permissions WHERE role_id = ? AND permission_id = ?', [(int) $role['id'], $pid]);
            }
            if ($add || $remove) {
                $keys = array_flip($grantable);
                $changes[] = ($role['label'] ?: $role['name']) . ': '
                    . ($add ? '+' . implode(', +', array_map(fn($i) => $keys[$i], $add)) : '')
                    . ($add && $remove ? '; ' : '')
                    . ($remove ? '-' . implode(', -', array_map(fn($i) => $keys[$i], $remove)) : '');
            }
        }
        foreach ($changes as $c) {
            log_activity('role.permissions', 'role', null, $c, (int) $me['id']);
        }
    });
    flash('success', $changes ? 'Permissions saved.' : 'No changes to save.');
    redirect(url('admin/roles.php'));
}

$granted = [];
foreach (db_all('SELECT role_id, permission_id FROM role_permissions') as $rp) {
    $granted[(int) $rp['role_id']][(int) $rp['permission_id']] = true;
}
$members = array_column(db_all('SELECT role, COUNT(*) AS n FROM user_info WHERE role IS NOT NULL GROUP BY role'), 'n', 'role');
$byModule = [];
foreach ($permissions as $p) $byModule[$p['module']][] = $p;

admin_header('Roles & permissions', 'roles');
echo page_head('Roles & permissions', 'Super Admin always has every permission. Account and role management stay with the Super Admin only.',
    '<button class="btn btn--outline btn--sm" type="button" data-dialog="new-role">' . icon('plus', 'icon icon--sm') . 'New role</button>');
?>
<form method="post">
  <?= csrf_field() ?><input type="hidden" name="action" value="save">
  <section class="card card--flush">
    <div class="table-wrap"><table class="table matrix">
      <thead><tr><th scope="col">Permission</th><th scope="col" class="matrix__role">Super Admin<br><small class="text-muted"><?= (int) ($members['super_admin'] ?? 0) ?> account(s)</small></th>
        <?php foreach ($roles as $r): ?><th scope="col" class="matrix__role"><?= e($r['label'] ?: $r['name']) ?><br><small class="text-muted"><?= (int) ($members[$r['name']] ?? 0) ?> account(s)</small></th><?php endforeach; ?></tr></thead>
      <tbody>
      <?php foreach ($byModule as $module => $perms): ?>
        <tr class="matrix__group"><th colspan="<?= count($roles) + 2 ?>" scope="rowgroup"><?= e($module) ?></th></tr>
        <?php foreach ($perms as $p): ?>
          <tr>
            <th scope="row" class="matrix__perm"><?= e($p['label']) ?><br><small class="text-muted"><?= e($p['perm_key']) ?></small></th>
            <td class="matrix__cell"><span class="matrix__fixed" title="Always granted"><?= icon('check', 'icon icon--sm') ?><span class="visually-hidden">Always granted</span></span></td>
            <?php foreach ($roles as $r): ?>
              <td class="matrix__cell">
                <?php if ($p['super_admin_only']): ?>
                  <span class="matrix__locked" title="Super Admin only"><?= icon('lock', 'icon icon--sm') ?><span class="visually-hidden">Super Admin only</span></span>
                <?php else: ?>
                  <label class="check check--solo"><input type="checkbox" name="perm[<?= (int) $r['id'] ?>][<?= e($p['perm_key']) ?>]" value="1"<?= isset($granted[(int) $r['id']][(int) $p['id']]) ? ' checked' : '' ?>>
                    <span class="visually-hidden"><?= e(($r['label'] ?: $r['name']) . ': ' . $p['label']) ?></span></label>
                <?php endif; ?>
              </td>
            <?php endforeach; ?>
          </tr>
        <?php endforeach; ?>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </section>
  <div class="sticky-actions"><button class="btn" type="submit" data-confirm-submit="Save permission changes? They apply on each user's next page load.">Save permissions</button></div>
</form>

<dialog class="modal" id="new-role" aria-labelledby="new-role-title">
  <form method="post" class="form" data-validate novalidate>
    <header class="modal__header"><h2 class="modal__title" id="new-role-title">New role</h2>
      <button class="btn btn--ghost btn--icon" type="button" data-dialog-close aria-label="Close"><?= icon('x') ?></button></header>
    <div class="modal__body form">
      <?= csrf_field() ?><input type="hidden" name="action" value="create">
      <div class="field"><label class="field__label" for="label">Role name</label><input class="input" id="label" name="label" required maxlength="60" placeholder="e.g. Florist"><?= field_error([], 'label') ?></div>
      <div class="field"><label class="field__label" for="description">Description</label><input class="input" id="description" name="description" maxlength="255"></div>
      <p class="field__hint">New roles start with no permissions.</p>
    </div>
    <footer class="modal__footer"><button class="btn btn--ghost" type="button" data-dialog-close>Cancel</button><button class="btn" type="submit">Create role</button></footer>
  </form>
</dialog>
<?php admin_footer(); ?>

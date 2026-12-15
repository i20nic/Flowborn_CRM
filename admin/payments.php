<?php
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/admin_layout.php';

$user = require_staff('payments.view');
$uid = (int) $user['id'];

if (is_post()) {
    require_csrf();
    require_permission('payments.verify');
    try {
        $pid = input_int('payment_id');
        match (input('action')) {
            'verify' => payment_verify($pid, $uid),
            'reject' => payment_reject($pid, input('reason'), $uid),
            'refund' => payment_refund($pid, input('reason'), $uid),
            default => throw new ServiceError('Unknown action.'),
        };
        flash('success', ['verify' => 'Payment verified.', 'reject' => 'Payment rejected.', 'refund' => 'Payment marked as refunded.'][input('action')]);
    } catch (ServiceError $e) {
        flash('error', $e->getMessage());
    }
    redirect_back();
}

$status = isset(PAYMENT_STATUSES[$_GET['status'] ?? '']) ? $_GET['status'] : (isset($_GET['status']) ? '' : 'pending');
$method = isset(PAYMENT_METHODS[$_GET['method'] ?? '']) ? $_GET['method'] : '';
$q = input('q');
$where = ['1=1'];
$params = [];
if ($status) { $where[] = 'p.status = ?'; $params[] = $status; }
if ($method) { $where[] = 'p.method = ?'; $params[] = $method; }
if ($q !== '') { $where[] = '(o.order_number LIKE ? OR p.reference_number LIKE ? OR o.customer_name LIKE ?)'; array_push($params, like($q), like($q), like($q)); }
$w = implode(' AND ', $where);
$total = (int) db_value("SELECT COUNT(*) FROM payments p JOIN orders o ON o.id = p.order_id WHERE $w", $params);
[$offset, $limit, $page, $pages] = paginate($total, 25);
$rows = db_all(
    "SELECT p.*, o.order_number, o.customer_name, o.total AS order_total, o.status AS order_status
     FROM payments p JOIN orders o ON o.id = p.order_id WHERE $w
     ORDER BY p.status = 'pending' DESC, p.created_at DESC, p.id DESC LIMIT $limit OFFSET $offset",
    $params
);
$counts = array_column(db_all('SELECT status, COUNT(*) AS n FROM payments GROUP BY status'), 'n', 'status');

admin_header('Payments', 'payments');
echo page_head('Payments', 'Check GCash and bank transfer proofs against your account before verifying.');
?>
<nav class="chips" aria-label="Filter by payment status" id="live-chips" data-live-region>
  <?php foreach (['' => 'All'] + PAYMENT_STATUSES as $k => $l): ?>
    <a class="chip<?= $status === $k ? ' is-active' : '' ?>" href="<?= e(qs(['status' => $k === '' ? 'all' : $k, 'page' => null])) ?>"><?= e($l) ?> <span><?= $k === '' ? array_sum($counts) : (int) ($counts[$k] ?? 0) ?></span></a>
  <?php endforeach; ?>
</nav>
<form class="filters card" method="get" role="search" data-live-filter>
  <input type="hidden" name="status" value="<?= e($status ?: 'all') ?>">
  <div class="field filters__search"><label class="visually-hidden" for="q">Search</label>
    <div class="input-group"><span class="input-group__icon"><?= icon('search') ?></span>
      <input class="input" id="q" name="q" type="search" placeholder="Order no., reference or customer" value="<?= e($q) ?>"></div></div>
  <div class="field"><label class="visually-hidden" for="method">Method</label>
    <select class="select" id="method" name="method"><option value="">Any method</option>
      <?php foreach (PAYMENT_METHODS as $k => $l): ?><option value="<?= $k ?>"<?= $method === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
  <?php $filtered = $status !== 'pending' || $method || $q !== ''; /* default view: the Pending queue */ ?>
  <?= filter_actions($filtered) ?>
</form>

<div id="live-results" data-live-region>
<section class="card card--flush">
<?php if (!$rows): ?>
  <?= $status === 'pending' && !$method && $q === ''
      ? empty_state('wallet', 'No payments waiting for verification', 'Proofs that customers upload appear here.')
      : empty_state('search', 'No payments match these filters', 'Try another status, method or search, or reset the filters.', filter_reset_link()) ?>
<?php else: ?>
  <div class="table-wrap"><table class="table table--stack">
    <thead><tr><th>Order</th><th>Method</th><th>Reference</th><th class="num">Amount</th><th>Submitted</th><th>Status</th><th class="actions"><span class="visually-hidden">Actions</span></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $p): $mismatch = to_cents($p['amount']) !== to_cents($p['order_total']) && $p['method'] !== 'cash'; ?>
      <tr>
        <td data-label="Order"><a href="<?= e(url('admin/order.php?id=' . $p['order_id'])) ?>"><?= e($p['order_number']) ?></a><br><small class="text-muted"><?= e($p['customer_name']) ?></small></td>
        <td data-label="Method"><?= e(label_of(PAYMENT_METHODS, $p['method'])) ?></td>
        <td data-label="Reference"><?= e($p['reference_number'] ?? '—') ?></td>
        <td data-label="Amount" class="num"><?= money($p['amount']) ?><?= $mismatch ? '<br><small class="text-danger">Order total ' . money($p['order_total']) . '</small>' : '' ?></td>
        <td data-label="Submitted"><?= e(fmt_datetime($p['submitted_at'] ?? $p['created_at'])) ?></td>
        <td data-label="Status"><?= status_badge($p['status']) ?><?= $p['rejection_reason'] ? '<br><small class="text-muted">' . e($p['rejection_reason']) . '</small>' : '' ?></td>
        <td class="actions">
          <?php if ($p['proof_path']): ?><a class="btn btn--outline btn--sm" href="<?= e(url('admin/payment_proof.php?id=' . $p['id'])) ?>" target="_blank" rel="noopener"><?= icon('image', 'icon icon--sm') ?>Proof</a><?php endif; ?>
          <?php if (can('payments.verify') && $p['status'] === 'pending'): ?>
            <form method="post" class="inline" data-confirm="Verify <?= e(money($p['amount'])) ?> for <?= e($p['order_number']) ?>? Only do this after the money is in your account.">
              <?= csrf_field() ?><input type="hidden" name="action" value="verify"><input type="hidden" name="payment_id" value="<?= (int) $p['id'] ?>">
              <button class="btn btn--sm" type="submit">Verify</button></form>
            <button class="btn btn--ghost btn--sm" type="button" data-dialog="reason-dialog" data-fields="<?= e(json_encode(['payment_id' => (int) $p['id'], 'action' => 'reject', 'dialog_title' => 'Reject payment for ' . $p['order_number']])) ?>">Reject</button>
          <?php elseif (can('payments.verify') && $p['status'] === 'verified'): ?>
            <button class="btn btn--ghost btn--sm" type="button" data-dialog="reason-dialog" data-fields="<?= e(json_encode(['payment_id' => (int) $p['id'], 'action' => 'refund', 'dialog_title' => 'Refund payment for ' . $p['order_number']])) ?>">Refund</button>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
<?php endif; ?>
</section>
<?= pagination($page, $pages, $total, 'payments') ?>
</div>

<?php if (can('payments.verify')): ?>
<dialog class="modal" id="reason-dialog" aria-labelledby="reason-title">
  <form method="post" class="form" data-validate novalidate>
    <header class="modal__header"><h2 class="modal__title" id="reason-title" data-field="dialog_title">Reason</h2>
      <button class="btn btn--ghost btn--icon" type="button" data-dialog-close aria-label="Close"><?= icon('x') ?></button></header>
    <div class="modal__body form">
      <?= csrf_field() ?><input type="hidden" name="action" value=""><input type="hidden" name="payment_id" value="">
      <div class="field"><label class="field__label" for="reason">Reason</label>
        <input class="input" id="reason" name="reason" required maxlength="255" data-msg-required="Enter a reason.">
        <?= field_error([], 'reason') ?></div>
    </div>
    <footer class="modal__footer"><button class="btn btn--ghost" type="button" data-dialog-close>Cancel</button><button class="btn btn--danger" type="submit">Confirm</button></footer>
  </form>
</dialog>
<?php endif; ?>
<?php admin_footer(); ?>

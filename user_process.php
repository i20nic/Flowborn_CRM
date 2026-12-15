<?php
// Retired: staff accounts are created in admin/accounts.php (Super Admin only,
// role whitelist, CSRF, temporary password). This endpoint no longer writes anything.
require __DIR__ . '/includes/bootstrap.php';
redirect(url('admin/accounts.php'));

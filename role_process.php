<?php
// Retired: roles and permissions are managed in admin/roles.php (Super Admin only).
// This endpoint no longer writes anything.
require __DIR__ . '/includes/bootstrap.php';
redirect(url('admin/roles.php'));

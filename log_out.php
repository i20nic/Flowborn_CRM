<?php
require __DIR__ . '/includes/bootstrap.php';

if (!empty($_SESSION['user_id']) && schema_ready()) {
    log_activity('auth.logout', 'user', (int) $_SESSION['user_id']);
}

// Staff sign-out also ends any storefront customer session in this browser.
$_SESSION = [];
session_regenerate_id(true);

flash('notice', 'You have been logged out.');
redirect('log_in.php');

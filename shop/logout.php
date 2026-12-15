<?php
require __DIR__ . '/../includes/bootstrap.php';

if (is_post() && csrf_is_valid()) {
    unset($_SESSION['customer_id'], $_SESSION['cart']);
    session_regenerate_id(true);
    flash('success', 'You have been signed out.');
}
redirect(url('shop/'));

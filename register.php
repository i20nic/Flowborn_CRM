<?php
// Public sign-ups are storefront customer accounts. Staff accounts are created
// by the Super Admin in admin/accounts.php.
require __DIR__ . '/includes/bootstrap.php';
redirect(url('shop/register.php'));

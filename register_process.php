<?php
// Retired: public registration no longer creates back-office (user_info) accounts.
// Customers register at shop/register.php; staff accounts are created by the Super Admin.
require __DIR__ . '/includes/bootstrap.php';
redirect(url('shop/register.php'));

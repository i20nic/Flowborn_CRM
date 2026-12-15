<?php
// Streams a private payment proof image to staff who may view payments.
require __DIR__ . '/../includes/bootstrap.php';

require_staff('payments.view');

$payment = db_one('SELECT proof_path FROM payments WHERE id = ?', [input_int('id')]);
$path = $payment['proof_path'] ?? '';
if (!preg_match('#^storage/payment_proofs/[a-f0-9]{32}\.(jpg|png|webp)$#', $path, $m) || !is_file(APP_ROOT . '/' . $path)) {
    http_response_code(404);
    exit('Proof not found.');
}

$types = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
header('Content-Type: ' . $types[$m[1]]);
header('Content-Length: ' . filesize(APP_ROOT . '/' . $path));
header('Content-Disposition: inline; filename="payment-proof.' . $m[1] . '"');
header('Cache-Control: private, no-store');
header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'");
readfile(APP_ROOT . '/' . $path);

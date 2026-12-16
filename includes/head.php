<?php
/** Shared <head> contents. Set $page_title before including. */
$__brand = schema_ready() ? shop_name() : 'Flowborn';
?>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#244B3C">
<title><?= e(isset($page_title) && $page_title !== $__brand ? $page_title . ' · ' . $__brand : $__brand) ?></title>
<link rel="icon" href="<?= e(asset('assets/img/favicon.svg')) ?>" type="image/svg+xml">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=DM+Sans:opsz,wght@9..40,400;9..40,500;9..40,600;9..40,700&family=Playfair+Display:wght@500;600;700&display=swap">
<link rel="stylesheet" href="<?= e(asset('assets/css/flowborn.css')) ?>">

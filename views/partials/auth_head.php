<?php
/**
 * <head> + shell untuk halaman autentikasi (login & setup OWNER).
 * Variabel: $pageTitle
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($pageTitle ?? 'Masuk') ?> · <?= e(APP_NAME) ?></title>
    <meta name="robots" content="noindex, nofollow">
    <?php require __DIR__ . '/theme_boot.php'; ?>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/app.css?v=<?= (int) @filemtime(APP_ROOT . '/assets/css/app.css') ?>">
</head>
<body class="auth-body">
<div class="auth-shell">
    <aside class="auth-aside">
        <div class="auth-aside__inner">
            <span class="auth-wordmark">
                <span class="auth-wordmark__rule"></span>
                <span class="brand-mark__name"><?= e(APP_NAME) ?></span>
                <span class="auth-wordmark__sub">NEXT</span>
            </span>
            <h1 class="auth-aside__title">Produk, penjualan, dan keuangan dalam satu tempat.</h1>
            <p class="auth-aside__text">
                Catat sekali, dipakai di mana-mana: master produk &amp; SKU, produksi per batch,
                stok, penjualan offline &amp; marketplace, sampai keuangan.
            </p>
            <div class="auth-flow">
                <span class="auth-flow__step"><span class="auth-flow__num">1</span> Produk &amp; SKU</span>
                <span class="auth-flow__step"><span class="auth-flow__num">2</span> Produksi</span>
                <span class="auth-flow__step"><span class="auth-flow__num">3</span> Stok</span>
                <span class="auth-flow__step"><span class="auth-flow__num">4</span> Penjualan</span>
                <span class="auth-flow__step"><span class="auth-flow__num">5</span> Keuangan</span>
            </div>
        </div>
        <p class="auth-aside__foot">Rancangan v2.4 · siap operasional</p>
    </aside>

    <main class="auth-main">

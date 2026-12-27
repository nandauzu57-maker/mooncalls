<?php
/**
 * <head> untuk shell aplikasi.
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
    <title><?= e($pageTitle ?? 'Dashboard') ?> · <?= e(APP_NAME) ?></title>
    <meta name="robots" content="noindex, nofollow">
    <?php require __DIR__ . '/theme_boot.php'; ?>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/app.css?v=<?= (int) @filemtime(APP_ROOT . '/assets/css/app.css') ?>">
</head>
<body>
<div class="shell">

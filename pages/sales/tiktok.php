<?php
/**
 * Penjualan & Marketplace → TikTok Shop (S11).
 * Halaman memakai template bersama pages/sales/_marketplace.php.
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

$marketplaceChannel = 'TIKTOKSHOP';

require __DIR__ . '/_marketplace.php';

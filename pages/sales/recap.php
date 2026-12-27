<?php
/**
 * Penjualan & Marketplace → Rekap Penjualan (S12).
 *
 * Rekap gabungan TIDAK disimpan sebagai angka kedua: halaman ini mengarahkan ke
 * Laporan → Penjualan yang sudah memuat rekap per kanal, per produk, dan per SKU
 * dari satu database penjualan.
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

flash('info', 'Rekap penjualan gabungan (offline, Shopee, TikTok) ada di Laporan → Penjualan.');
redirect_to('reports.sales');

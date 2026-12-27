<?php
/**
 * Tugas terjadwal: hapus permanen data Sampah Data yang sudah melewati 30 hari.
 *
 * Dipanggil oleh penjadwal (cron / cron-job.org / UptimeRobot) lewat URL:
 *
 *   https://<domain>/<slug>/tasks/purge.php?token=<TOKEN>
 *
 * Token dibaca dari `next-data/.trash-purge-token` (DI LUAR docroot, tidak bisa
 * diunduh). Tidak ada token = endpoint menolak semua permintaan.
 *
 * Hasil: JSON ringkas {ok, due, purged, blocked, skipped, at}.
 * Pekerjaan ini juga dijalankan otomatis (paling sering sekali sejam) dari
 * request aplikasi mana pun sebagai jaring pengaman — lihat trash_auto_sweep().
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

$expected = '';
$tokenFile = data_dir() . '/.trash-purge-token';
if (is_file($tokenFile)) {
    $expected = trim((string) @file_get_contents($tokenFile));
}

$given = (string) ($_GET['token'] ?? $_SERVER['HTTP_X_PURGE_TOKEN'] ?? '');

if ($expected === '' ) {
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'Token penjadwal belum disiapkan.']);
    exit;
}

if (!hash_equals($expected, $given)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Token tidak valid.']);
    exit;
}

// Penjadwal tidak punya sesi user: pemrosesan berjalan sebagai "system".
try {
    ensure_schema();
    $result = trash_purge_due(200);

    audit_log('TRASH_SCHEDULED_PURGE', 'settings.trash', null,
        'Penghapusan otomatis terjadwal: ' . $result['purged'] . ' dihapus permanen, '
        . $result['blocked'] . ' tertunda karena dependensi, ' . $result['skipped'] . ' gagal',
        null, 'penjadwal');

    echo json_encode([
        'ok'      => true,
        'due'     => $result['due'],
        'purged'  => $result['purged'],
        'blocked' => $result['blocked'],
        'skipped' => $result['skipped'],
        'at'      => now(),
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('[MOONCALLS NEXT] scheduled purge: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Gagal memproses Sampah Data.']);
}

<?php
/**
 * Tugas terjadwal (v20): tarik pesanan Shopee / TikTok Shop lewat API resmi.
 *
 * Dipanggil oleh penjadwal (cron / cron-job.org / UptimeRobot) lewat URL:
 *
 *   https://<domain>/<slug>/tasks/marketplace-sync.php?token=<TOKEN>
 *
 * Token dibaca dari `next-data/.marketplace-sync-token` (DI LUAR docroot, tidak bisa
 * diunduh; dibuat otomatis 64 hex bila belum ada). Tanpa token = endpoint menolak
 * semua permintaan (503). Hanya koneksi berstatus AKTIF dengan `auto_sync = 1`
 * yang diproses. Hasil: JSON ringkas.
 *
 * Pekerjaan yang sama juga berjalan sebagai jaring pengaman dari request aplikasi
 * (paling sering sekali per 15 menit) — lihat mpapi_auto_sweep().
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function mpapi_sync_token(): string
{
    $file = data_dir() . '/.marketplace-sync-token';
    if (is_file($file)) {
        $value = trim((string) @file_get_contents($file));
        if ($value !== '') {
            return $value;
        }
    }
    $value = bin2hex(random_bytes(32));
    @file_put_contents($file, $value . "\n", LOCK_EX);
    @chmod($file, 0600);

    return $value;
}

$expected = mpapi_sync_token();
$given = (string) ($_GET['token'] ?? $_SERVER['HTTP_X_SYNC_TOKEN'] ?? '');

if ($expected === '') {
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'Token penjadwal belum siap.']);
    exit;
}
if (!hash_equals($expected, $given)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Token tidak valid.']);
    exit;
}

$force = (string) ($_GET['force'] ?? '') === '1';
$results = [];
try {
    foreach (mpapi_channels() as $channel) {
        $conn = mpapi_connection_ensure($channel);
        if ((string) $conn['status'] !== 'ACTIVE' || (empty($conn['auto_sync']) && !$force)) {
            continue;
        }
        $results[$channel] = mpapi_sync_orders($channel, 'SCHEDULED', ['force' => $force]);
        if ((int) ($conn['auto_finance_sync'] ?? 1) === 1) {
            $results[$channel . '_finance'] = mpapi_sync_finance($channel, 'SCHEDULED', ['force' => $force]);
        }
    }
    echo json_encode(['ok' => true, 'results' => $results, 'at' => now()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('[MOONCALLS NEXT] marketplace-sync: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Sinkronisasi gagal diproses.']);
}

<?php
/**
 * MOONCALLS NEXT — konfigurasi dasar (S1: Fondasi).
 *
 * ATURAN PENTING
 * - Aplikasi ini SEPENUHNYA terpisah dari aplikasi lama (folder `mooncalls/`).
 * - Database berada DI LUAR folder yang di-serve web (data_dir()).
 * - Jangan pernah menunjuk ke database aplikasi lama.
 */
declare(strict_types=1);

const APP_NAME    = 'MOONCALLS';
const APP_TAGLINE = 'Sistem Produk, Penjualan, dan Keuangan';

/**
 * Versi skema database aplikasi BARU (terpisah dari aplikasi lama).
 * v1 = fondasi (S1) · v2 = master Series/Produk/Varian/SKU (S2)
 * v3 = produksi (S3) · v4 = stok & FIFO (S4) · v5 = transfer HomeStore (S5)
 * v6 = HPP manual/referensi (S6) · v7 = penjualan offline (S7)
 * v8 = retur & refund (S8) · v9 = keuangan inti (S9) · v10 = pengeluaran (S10)
 * · v11 = marketplace Shopee & TikTok Shop (S11) · v12 = laporan & advertising (S12)
 * · v13 = Sampah Data / Recycle Bin (R1).
 * · v14 = koreksi sumber stok pesanan yang belum diserahkan (R2).
 * · v15 = fondasi koreksi data pesanan marketplace (tabel riwayat)
 * · v16 = pengecualian baris + pemetaan produk/variasi + koreksi (flag OFF default)
 * · v17 = pusat pemetaan SKU (status nonaktif + riwayat perubahan).
 * · v18 = impor penjualan historis marketplace (tanggal kirim/selesai asli + penanda historis).
 * · v19 = fondasi import marketplace (format profil, laporan keuangan TikTok, perbaikan ID pesanan).
 */
const SCHEMA_VERSION = 22;

/** Kode perusahaan default. */
const DEFAULT_COMPANY_CODE = 'MOONCALLS';
const DEFAULT_COMPANY_NAME = 'MOONCALLS';

/** Batas sesi. */
const SESSION_IDLE_TIMEOUT     = 7200;   // 2 jam
const SESSION_ABSOLUTE_TIMEOUT = 43200;  // 12 jam

define('APP_ROOT', dirname(__DIR__));

/**
 * Folder data (database + file sesi) — DI LUAR docroot.
 *
 * `MOONCALLS_NEXT_DATA_DIR` hanya dipakai untuk pengujian (DB buangan).
 * Urutan: env uji → folder induk app (`../next-data`) → fallback di dalam app
 * (dengan peringatan di error log; hanya terjadi bila tidak ada pilihan lain).
 */
function data_dir(): string
{
    static $dir = null;
    if ($dir !== null) {
        return $dir;
    }

    $candidates = [];

    // PENGAMAN: hanya terima path ABSOLUT dari env uji.
    // Path relatif (mis. "next-data") berbahaya karena PHP built-in server mengubah
    // working directory ke docroot saat menangani request — akibatnya database bisa
    // terbentuk DI DALAM folder aplikasi (bisa terunduh lewat web).
    $env = getenv('MOONCALLS_NEXT_DATA_DIR');
    if (is_string($env) && $env !== '') {
        $absoluteUnix = str_starts_with($env, '/');
        $absoluteWindows = preg_match('/^[A-Za-z]:[\\\\\\/]/', $env) === 1;
        $absoluteUnc = str_starts_with($env, '\\\\');
        if ($absoluteUnix || $absoluteWindows || $absoluteUnc) {
            $candidates[] = $env;
        } else {
            error_log('[MOONCALLS NEXT] MOONCALLS_NEXT_DATA_DIR diabaikan (harus path absolut): ' . $env);
        }
    }

    $candidates[] = dirname(APP_ROOT) . '/next-data';
    $candidates[] = APP_ROOT . '/data';

    foreach ($candidates as $candidate) {
        if (is_dir($candidate) && is_writable($candidate)) {
            return $dir = $candidate;
        }
        if (!is_dir($candidate) && @mkdir($candidate, 0775, true)) {
            return $dir = $candidate;
        }
    }

    // Tidak ada yang bisa ditulis: pakai kandidat pertama agar pesannya jelas.
    return $dir = $candidates[0];
}

function db_path(): string
{
    return data_dir() . '/next.sqlite';
}

function session_dir(): string
{
    return data_dir() . '/sessions';
}

/** True bila folder data berada di dalam docroot (tidak ideal — dicatat di log). */
function data_dir_is_public(): bool
{
    $data = realpath(data_dir());
    $root = realpath(APP_ROOT);

    return $data !== false && $root !== false && str_starts_with($data, $root . DIRECTORY_SEPARATOR);
}

/** File penanda debug (buat file ini untuk melihat error di browser saat lokal). */
function debug_flag_file(): string
{
    return data_dir() . '/.debug';
}

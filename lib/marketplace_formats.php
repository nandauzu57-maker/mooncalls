<?php
/**
 * MOONCALLS NEXT — FONDASI IMPORT MARKETPLACE (Kelompok 1, skema v19).
 *
 * Satu registry jenis laporan untuk SEMUA marketplace (TikTok Shop & Shopee):
 *   - apa saja jenis laporan yang didukung / direncanakan per channel,
 *   - definisi kolom + alias tiap jenis laporan,
 *   - deteksi jenis laporan dari ISI sheet (bukan dari nama file/sheet),
 *   - analisis perubahan format (kolom hilang / kolom baru),
 *   - profil format tersimpan (marketplace_format_profiles).
 *
 * Tidak ada parser Shopee baru di sini: jenis laporan Shopee yang belum ada file
 * aslinya berstatus PLANNED (hanya terdaftar, tidak dipakai membaca data).
 */
declare(strict_types=1);

/**
 * Registry jenis laporan per channel.
 *  status: ACTIVE = benar-benar dibaca; PLANNED = fondasi (belum ada parser).
 *  family: ORDER | FINANCE | GUIDE
 */
function marketplace_report_kinds(): array
{
    return [
        'SHOPEE' => [
            'ORDER' => [
                'label' => 'Pesanan Shopee',
                'status' => 'ACTIVE',
                'family' => 'ORDER',
                'hint' => 'Ekspor pesanan Shopee (No. Pesanan, Status Pesanan, Nama Produk, ...).',
            ],
            'SETTLEMENT' => [
                'label' => 'Settlement Shopee (tabel per pesanan)',
                'status' => 'ACTIVE',
                'family' => 'FINANCE',
                'hint' => 'Impor settlement per baris pesanan (format tabel yang sudah didukung).',
            ],
            'FINANCE_DETAIL' => [
                'label' => 'Detail transaksi keuangan Shopee',
                'status' => 'PLANNED',
                'family' => 'FINANCE',
                'hint' => 'Menunggu file ekspor asli Shopee — struktur kolom belum diperiksa.',
            ],
            'SETTLEMENT_REPORT' => [
                'label' => 'Laporan settlement / penghasilan Shopee',
                'status' => 'PLANNED',
                'family' => 'FINANCE',
                'hint' => 'Menunggu file ekspor asli Shopee.',
            ],
            'INCOME' => [
                'label' => 'Laporan pemasukan (income) Shopee',
                'status' => 'PLANNED',
                'family' => 'FINANCE',
                'hint' => 'Menunggu file ekspor asli Shopee.',
            ],
            'WITHDRAWAL' => [
                'label' => 'Riwayat pencairan Shopee',
                'status' => 'PLANNED',
                'family' => 'FINANCE',
                'hint' => 'Menunggu file ekspor asli Shopee.',
            ],
            'REFUND' => [
                'label' => 'Refund / pengembalian dana Shopee',
                'status' => 'PLANNED',
                'family' => 'FINANCE',
                'hint' => 'Menunggu file ekspor asli Shopee.',
            ],
        ],
        'TIKTOKSHOP' => [
            'ORDER' => [
                'label' => 'Pesanan TikTok Shop',
                'status' => 'ACTIVE',
                'family' => 'ORDER',
                'hint' => 'Ekspor pesanan TikTok Shop (Order ID, Order Status, Product Name, ...).',
            ],
            'FINANCE_DETAIL' => [
                'label' => 'Detail pesanan / penyesuaian (keuangan)',
                'status' => 'ACTIVE',
                'family' => 'FINANCE',
                'hint' => 'Sheet "Detail pesanan": satu baris = satu transaksi pesanan/penyesuaian.',
            ],
            'FINANCE_REPORT' => [
                'label' => 'Laporan periode (keuangan)',
                'status' => 'ACTIVE',
                'family' => 'FINANCE',
                'hint' => 'Sheet "Laporan": ringkasan pendapatan, biaya, penyesuaian, penyelesaian per periode.',
            ],
            'WITHDRAWALS' => [
                'label' => 'Riwayat penarikan',
                'status' => 'ACTIVE',
                'family' => 'FINANCE',
                'hint' => 'Sheet "Riwayat penarikan": penyelesaian pembayaran pesanan, bayaran, potongan.',
            ],
            'FEE_GUIDE' => [
                'label' => 'Penjelasan tentang biaya (referensi)',
                'status' => 'ACTIVE',
                'family' => 'GUIDE',
                'hint' => 'Sheet "Penjelasan tentang biaya": referensi nama biaya → penjelasan. Tidak diimpor sebagai transaksi.',
            ],
        ],
    ];
}

/** Meta satu jenis laporan (null bila tidak terdaftar untuk channel itu). */
function marketplace_report_kind_meta(string $channel, string $kind): ?array
{
    $all = marketplace_report_kinds();

    return $all[$channel][$kind] ?? null;
}

/** Jenis laporan aktif (boleh dibaca) untuk channel. */
function marketplace_report_kind_active(string $channel, string $kind): bool
{
    $meta = marketplace_report_kind_meta($channel, $kind);

    return $meta !== null && $meta['status'] === 'ACTIVE';
}

/** Semua jenis laporan aktif untuk channel. */
function marketplace_report_kinds_active(string $channel): array
{
    $out = [];
    foreach (marketplace_report_kinds()[$channel] ?? [] as $kind => $meta) {
        if ($meta['status'] === 'ACTIVE') {
            $out[$kind] = $meta;
        }
    }

    return $out;
}

// ---------------------------------------------------------------------------
// Deteksi jenis laporan dari isi sheet
// ---------------------------------------------------------------------------

/** Header (nama kolom) dari satu sheet — tabel atau null bila bukan tabel. */
function marketplace_format_sheet_headers(array $sheet): ?array
{
    $grid = $sheet['grid'] ?? [];
    if (!$grid) { return null; }
    if (sheet_grid_is_keyvalue($grid)) { return null; }
    $table = sheet_grid_table($grid);

    return $table['headers'] ? array_values($table['headers']) : null;
}

/** Label key-value dari satu sheet (null bila bukan key-value). */
function marketplace_format_sheet_kv(array $sheet): ?array
{
    $grid = $sheet['grid'] ?? [];
    if (!$grid) { return null; }
    if (!sheet_grid_is_keyvalue($grid)) { return null; }

    return sheet_grid_keyvalue($grid);
}

/** Normalisasi nama kolom → kunci pembanding. */
function marketplace_format_norm(string $header): string
{
    return marketplace_normalize_header($header);
}

/** Apakah daftar header memuat semua nama yang diminta (normalisasi). */
function marketplace_format_has_headers(array $normHeaders, array $wanted): bool
{
    foreach ($wanted as $w) {
        if (!in_array(marketplace_format_norm($w), $normHeaders, true)) {
            return false;
        }
    }

    return true;
}

/**
 * Deteksi jenis laporan satu sheet berdasarkan ISI.
 *
 * @return array{kind:?string,family:?string,confidence:string,reason:string,headers:array,is_kv:bool}
 */
function marketplace_format_detect_sheet(string $channel, array $sheet): array
{
    $name = (string) ($sheet['name'] ?? '');
    $kv = marketplace_format_sheet_kv($sheet);
    if ($kv !== null) {
        $pairs = $kv['pairs'];
        $labels = array_map('marketplace_format_norm', array_keys($pairs));
        $sections = array_map('marketplace_format_norm', $kv['sections']);

        if (marketplace_format_has_headers($labels, ['Jumlah penyelesaian pembayaran', 'Total Pendapatan', 'Total Biaya'])) {
            return ['kind' => 'FINANCE_REPORT', 'family' => 'FINANCE', 'confidence' => 'TINGGI',
                'reason' => 'Sheet ringkasan periode (Laporan): label Jumlah penyelesaian pembayaran / Total Pendapatan / Total Biaya.',
                'headers' => [], 'is_kv' => true];
        }
        if (in_array('penjelasan tentang biaya', $sections, true)
            || (isset($pairs['Nama']) && in_array('penjelasan', $labels, true))
            || in_array('penjelasan tentang biaya', $labels, true)) {
            return ['kind' => 'FEE_GUIDE', 'family' => 'GUIDE', 'confidence' => 'SEDANG',
                'reason' => 'Sheet penjelasan biaya (key-value: Nama → Penjelasan).',
                'headers' => [], 'is_kv' => true];
        }

        return ['kind' => null, 'family' => null, 'confidence' => 'RENDAH',
            'reason' => 'Sheet key-value tidak dikenali ("' . $name . '").', 'headers' => [], 'is_kv' => true];
    }

    $headers = marketplace_format_sheet_headers($sheet);
    if ($headers === null) {
        return ['kind' => null, 'family' => null, 'confidence' => 'RENDAH',
            'reason' => 'Sheet "' . $name . '" kosong / tidak memuat tabel.', 'headers' => [], 'is_kv' => false];
    }
    $norm = array_map('marketplace_format_norm', $headers);

    if ($channel === 'TIKTOKSHOP') {
        if (marketplace_format_has_headers($norm, ['ID Pesanan/Penyesuaian', 'Jenis transaksi', 'Jumlah penyelesaian pembayaran'])) {
            return ['kind' => 'FINANCE_DETAIL', 'family' => 'FINANCE', 'confidence' => 'TINGGI',
                'reason' => 'Sheet Detail pesanan keuangan TikTok (ID Pesanan/Penyesuaian + Jenis transaksi + Jumlah penyelesaian pembayaran).',
                'headers' => $headers, 'is_kv' => false];
        }
        if (marketplace_format_has_headers($norm, ['ID referensi', 'Waktu permintaan', 'Status', 'Total'])) {
            return ['kind' => 'WITHDRAWALS', 'family' => 'FINANCE', 'confidence' => 'TINGGI',
                'reason' => 'Sheet riwayat penarikan (ID referensi + Waktu permintaan + Status + Total).',
                'headers' => $headers, 'is_kv' => false];
        }
        if (marketplace_format_has_headers($norm, ['Order ID', 'Order Status', 'Product Name'])) {
            return ['kind' => 'ORDER', 'family' => 'ORDER', 'confidence' => 'TINGGI',
                'reason' => 'Ekspor pesanan TikTok Shop (Order ID + Order Status + Product Name).',
                'headers' => $headers, 'is_kv' => false];
        }
    }
    if ($channel === 'SHOPEE') {
        if (marketplace_format_has_headers($norm, ['No. Pesanan', 'Status Pesanan', 'Nama Produk'])) {
            return ['kind' => 'ORDER', 'family' => 'ORDER', 'confidence' => 'TINGGI',
                'reason' => 'Ekspor pesanan Shopee (No. Pesanan + Status Pesanan + Nama Produk).',
                'headers' => $headers, 'is_kv' => false];
        }
    }

    return ['kind' => null, 'family' => null, 'confidence' => 'RENDAH',
        'reason' => 'Struktur kolom sheet "' . $name . '" belum dikenali untuk '
            . marketplace_channel_label($channel) . '.', 'headers' => $headers, 'is_kv' => false];
}

/**
 * Sidik format header — berbasis NAMA kolom terurut (urutan kolom bebas).
 */
function marketplace_format_signature(array $headers): string
{
    $norm = [];
    foreach ($headers as $h) {
        $n = marketplace_format_norm((string) $h);
        if ($n !== '' && !preg_match('/^kolom \d+$/', $n)) {
            $norm[] = $n;
        }
    }
    sort($norm);

    return sha1(implode('|', $norm));
}

// ---------------------------------------------------------------------------
// Definisi field + alias per jenis laporan
// ---------------------------------------------------------------------------

/** Definisi kolom untuk Detail pesanan keuangan TikTok (Kelompok 2). */
function mf_finance_detail_fields(): array
{
    return [
        'external_ref' => ['label' => 'ID Pesanan/Penyesuaian', 'required' => true,
            'aliases' => ['id pesanan/penyesuaian', 'id pesanan penyesuaian', 'id transaksi', 'order/adjustment id']],
        'txn_type' => ['label' => 'Jenis transaksi', 'required' => true,
            'aliases' => ['jenis transaksi', 'transaction type']],
        'order_date' => ['label' => 'Waktu pemesanan', 'required' => false,
            'aliases' => ['waktu pemesanan', 'tanggal pesanan']],
        'pay_date' => ['label' => 'Waktu pembayaran pesanan', 'required' => true,
            'aliases' => ['waktu pembayaran pesanan', 'waktu pembayaran']],
        'currency' => ['label' => 'Mata uang', 'required' => false,
            'aliases' => ['mata uang']],
        'net' => ['label' => 'Jumlah penyelesaian pembayaran', 'required' => true,
            'aliases' => ['jumlah penyelesaian pembayaran']],
        'income' => ['label' => 'Total Pendapatan', 'required' => true,
            'aliases' => ['total pendapatan']],
        'sub_after_seller_discount' => ['label' => 'Subtotal setelah diskon penjual', 'required' => false,
            'aliases' => ['subtotal setelah diskon penjual']],
        'sub_before_discount' => ['label' => 'Subtotal sebelum diskon', 'required' => false,
            'aliases' => ['subtotal sebelum diskon']],
        'seller_discount' => ['label' => 'Diskon penjual', 'required' => false,
            'aliases' => ['diskon penjual']],
        'refund_after_discount' => ['label' => 'Total pengembalian dana setelah diskon', 'required' => false,
            'aliases' => ['total pengembalian dana setelah diskon']],
        'refund_before_discount' => ['label' => 'Total pengembalian dana sebelum diskon', 'required' => false,
            'aliases' => ['total pengembalian dana sebelum diskon']],
        'refund_seller_discount' => ['label' => 'Pengembalian dana diskon penjual', 'required' => false,
            'aliases' => ['pengembalian dana diskon penjual']],
        'total_cost' => ['label' => 'Total Biaya', 'required' => true,
            'aliases' => ['total biaya']],
        'adjustment' => ['label' => 'Penyesuaian', 'required' => false,
            'aliases' => ['penyesuaian']],
        'adjustment_reason' => ['label' => 'Alasan penyesuaian', 'required' => false,
            'aliases' => ['alasan penyesuaian']],
        'related_order' => ['label' => 'ID pesanan terkait', 'required' => false,
            'aliases' => ['id pesanan terkait']],
        'buyer_paid' => ['label' => 'Pembayaran oleh pembeli', 'required' => false,
            'aliases' => ['pembayaran oleh pembeli']],
        'product_detail' => ['label' => 'Detail produk terjual', 'required' => false,
            'aliases' => ['detail produk terjual']],
        'source' => ['label' => 'Sumber pesanan', 'required' => false,
            'aliases' => ['sumber pesanan']],
    ];
}

/** Definisi kolom Riwayat penarikan TikTok. */
function mf_withdrawal_fields(): array
{
    return [
        'txn_type' => ['label' => 'Jenis transaksi', 'required' => true,
            'aliases' => ['jenis transaksi']],
        'ref' => ['label' => 'ID referensi', 'required' => true,
            'aliases' => ['id referensi', 'id referensi penarikan']],
        'request_date' => ['label' => 'Waktu permintaan', 'required' => true,
            'aliases' => ['waktu permintaan', 'tanggal permintaan']],
        'amount' => ['label' => 'Total', 'required' => true,
            'aliases' => ['total', 'nominal', 'jumlah']],
        'status' => ['label' => 'Status', 'required' => true,
            'aliases' => ['status']],
        'success_date' => ['label' => 'Waktu keberhasilan', 'required' => false,
            'aliases' => ['waktu keberhasilan', 'tanggal berhasil']],
        'bank_account' => ['label' => 'Rekening bank', 'required' => false,
            'aliases' => ['rekening bank', 'rekening']],
    ];
}

/** Definisi field untuk satu jenis laporan (ORDER/SETTLEMENT memakai definisi lama). */
function marketplace_format_kind_fields(string $channel, string $kind): array
{
    return match ($kind) {
        'FINANCE_DETAIL' => mf_finance_detail_fields(),
        'WITHDRAWALS' => mf_withdrawal_fields(),
        'ORDER' => marketplace_order_fields(),
        'SETTLEMENT' => marketplace_settlement_fields(),
        default => [],
    };
}

/**
 * Analisis format satu sheet tabel terhadap jenis laporan yang terdeteksi.
 *
 * @return array{ok:bool,kind:string,map:array<string,?string>,missing:array<int,string>,
 *   used_headers:array<int,string>,unknown_headers:array<int,string>,empty_headers:int,
 *   headers_hash:string,profile:?array,change:array{changed:bool,added:array,removed:array,note:string}}
 */
function marketplace_format_analyze(string $channel, string $kind, array $headers,
    array $extraKnown = []): array
{
    $fields = marketplace_format_kind_fields($channel, $kind);
    $map = [];
    $missing = [];
    $used = [];

    if ($fields) {
        $res = marketplace_map_headers($headers, $fields);
        $map = $res['map'];
        $missing = $res['missing'];
        foreach ($map as $h) {
            if ($h !== null) { $used[$h] = true; }
        }
    }
    // Kolom tambahan yang SUDAH dikenal meski tidak dipetakan sebagai field inti
    // (mis. kolom biaya marketplace yang dibaca sebagai rincian biaya).
    foreach ($extraKnown as $extra) {
        foreach ($headers as $h) {
            if ((string) $h === (string) $extra) { $used[(string) $h] = true; }
        }
    }

    $unknown = [];
    $empty = 0;
    foreach ($headers as $h) {
        $h = (string) $h;
        if ($h === '' || preg_match('/^kolom_\d+$/', $h)) {
            $empty++;
            continue;
        }
        if (!isset($used[$h])) {
            $unknown[] = $h;
        }
    }

    $hash = marketplace_format_signature($headers);
    $profile = null;
    $change = ['changed' => false, 'added' => [], 'removed' => [], 'note' => ''];

    try {
        $profile = marketplace_format_profile_get($channel, $kind, $hash);
        $latest = marketplace_format_profile_latest($channel, $kind);
        if ($profile === null && $latest !== null) {
            $prev = json_decode((string) ($latest['headers_json'] ?? '[]'), true) ?: [];
            $prevNorm = [];
            foreach ($prev as $p) {
                $n = marketplace_format_norm((string) $p);
                if ($n !== '' && !preg_match('/^kolom \d+$/', $n)) { $prevNorm[] = $n; }
            }
            $curNorm = [];
            foreach ($headers as $h) {
                $n = marketplace_format_norm((string) $h);
                if ($n !== '' && !preg_match('/^kolom \d+$/', $n)) { $curNorm[] = $n; }
            }
            $added = array_values(array_diff($curNorm, $prevNorm));
            $removed = array_values(array_diff($prevNorm, $curNorm));
            $change = [
                'changed' => ($added !== [] || $removed !== []),
                'added' => $added,
                'removed' => $removed,
                'note' => $added !== [] || $removed !== []
                    ? 'Kolom berubah dibanding format terakhir yang pernah dibaca ('
                        . '\'' . ($latest['last_seen_at'] ?? '?') . '\').'
                    : 'Susunan kolom sama (urutan boleh berbeda).',
            ];
        }
    } catch (Throwable $e) {
        // Tabel profil belum ada (contoh: sebelum migrasi) — jangan gagalkan analisis.
        $profile = null;
    }

    return [
        'ok' => $missing === [],
        'kind' => $kind,
        'map' => $map,
        'missing' => $missing,
        'used_headers' => array_keys($used),
        'unknown_headers' => $unknown,
        'empty_headers' => $empty,
        'headers_hash' => $hash,
        'profile' => $profile,
        'change' => $change,
    ];
}

// ---------------------------------------------------------------------------
// Profil format tersimpan (marketplace_format_profiles)
// ---------------------------------------------------------------------------

function marketplace_format_profile_get(string $channel, string $kind, string $hash): ?array
{
    return db_one(
        "SELECT * FROM marketplace_format_profiles
          WHERE channel = :ch AND report_kind = :k AND headers_hash = :h",
        [':ch' => $channel, ':k' => $kind, ':h' => $hash]
    );
}

function marketplace_format_profile_latest(string $channel, string $kind): ?array
{
    return db_one(
        "SELECT * FROM marketplace_format_profiles
          WHERE channel = :ch AND report_kind = :k
          ORDER BY last_seen_at DESC, id DESC LIMIT 1",
        [':ch' => $channel, ':k' => $kind]
    );
}

/**
 * Catat/segarkan profil format yang terbaca. (Tidak mengubah data bisnis.)
 * Dipanggil saat file gagal/dikonfirmasi — dipakai untuk mendeteksi perubahan format.
 */
function marketplace_format_profile_record(string $channel, string $kind, array $headers,
    array $map = [], array $unknown = []): ?int
{
    $hash = marketplace_format_signature($headers);
    $available = db_value("SELECT name FROM sqlite_master WHERE type='table' AND name='marketplace_format_profiles'");
    if (!$available) {
        return null;
    }
    $existing = marketplace_format_profile_get($channel, $kind, $hash);
    $now = now();
    if ($existing) {
        db_exec("UPDATE marketplace_format_profiles
                    SET used_count = used_count + 1, last_seen_at = :at
                  WHERE id = :id", [':at' => $now, ':id' => (int) $existing['id']]);

        return (int) $existing['id'];
    }

    $id = db_insert(
        "INSERT INTO marketplace_format_profiles
            (channel, report_kind, headers_hash, headers_json, column_map_json, unknown_json,
             status, first_seen_at, last_seen_at)
         VALUES (:ch, :k, :h, :hj, :mj, :uj, 'AUTO', :at, :at)",
        [':ch' => $channel, ':k' => $kind, ':h' => $hash,
         ':hj' => json_encode(array_values($headers), JSON_UNESCAPED_UNICODE),
         ':mj' => json_encode($map, JSON_UNESCAPED_UNICODE),
         ':uj' => json_encode(array_values($unknown), JSON_UNESCAPED_UNICODE),
         ':at' => $now]
    );

    return $id;
}

/**
 * Daftar seluruh profil format untuk satu channel (terbaru lebih dulu).
 * Dipakai UI untuk menunjukkan profil mana yang sudah APPROVED dan mana yang AUTO.
 */
function marketplace_format_profiles_all(?string $channel = null): array
{
    $sql = "SELECT p.*, u.name AS approved_by_name
              FROM marketplace_format_profiles p
              LEFT JOIN users u ON u.id = p.approved_by";
    $params = [];
    if ($channel !== null && marketplace_channel_valid($channel)) {
        $sql .= " WHERE p.channel = :ch";
        $params[':ch'] = $channel;
    }
    $sql .= " ORDER BY p.channel, p.report_kind, p.last_seen_at DESC, p.id DESC";

    return db_all($sql, $params);
}

/** Setujui profil format (mapping yang disetujui OWNER → status APPROVED). */
function marketplace_format_profile_approve(int $id, string $note = ''): void
{
    $profile = db_one("SELECT * FROM marketplace_format_profiles WHERE id = :id", [':id' => $id]);
    if (!$profile) {
        throw new MarketplaceException('Profil format tidak ditemukan.');
    }
    $actor = current_user();
    db_exec("UPDATE marketplace_format_profiles
                SET status = 'APPROVED', note = :n, approved_by = :by, approved_at = :at
              WHERE id = :id",
        [':n' => $note !== '' ? $note : $profile['note'], ':by' => $actor['id'] ?? null,
         ':at' => now(), ':id' => $id]);
}

<?php
/**
 * MOONCALLS NEXT — IMPORT LAPORAN KEUANGAN MARKETPLACE (Kelompok 1 + 2, skema v19).
 *
 * Alur: unggah workbook → baca semua sheet → deteksi jenis laporan → validasi &
 * pratinjau (STAGING, payload JSON) → konfirmasi (satu transaksi, idempotensi
 * lewat row_hash) → hasil + rekonsiliasi. Tidak ada data bisnis yang ditulis
 * sebelum konfirmasi.
 *
 * TIGA KONSEP BERBEDA (tidak boleh dicampur):
 *   1. Nilai penjualan  → sales_orders (akrual, modul Sales; tidak disentuh modul ini).
 *   2. Net settlement   → marketplace_finance_periods (ringkasan periode Laporan).
 *   3. Uang di rekening → marketplace_withdrawals (penarikan "Bayaran" yang
 *                         berhasil) → finance_transactions (SETTLEMENT, IN).
 *
 * Modul ini TIDAK menulis stock_ledger / sales_orders / payments.
 */
declare(strict_types=1);

class MarketplaceFinanceException extends MarketplaceException
{
}

// ---------------------------------------------------------------------------
// Parser nilai & tanggal
// ---------------------------------------------------------------------------

/** Nominal rupiah (boleh negatif, boleh "/" atau kosong) → minor unit (sen). */
function mf_parse_money_minor(string $raw, bool $allowEmpty = true): ?int
{
    $t = trim(str_replace(["\xC2\xA0", ' '], '', $raw));
    $t = preg_replace('/^rp\.?/i', '', $t) ?? $t;
    if ($t === '' || $t === '/') {
        return $allowEmpty ? 0 : null;
    }
    $neg = str_starts_with($t, '-');
    if ($neg) { $t = ltrim(substr($t, 1)); }
    $parsed = money_minor_parse($t, false);
    if (!$parsed['ok']) {
        return null;
    }

    return $neg ? -(int) $parsed['minor'] : (int) $parsed['minor'];
}

/** Tanggal TikTok (YYYY/MM/DD atau DD/MM/YYYY) → Y-m-d atau null. */
function mf_parse_date(string $raw): ?string
{
    $raw = trim($raw);
    if ($raw === '' || $raw === '/') { return null; }
    $d = marketplace_parse_date($raw);

    return $d !== null ? $d : null;
}

/** "2026/02/01 - 2026/03/31" → ['2026-02-01','2026-03-31'] atau null. */
function mf_parse_period_range(string $raw): ?array
{
    $raw = trim($raw);
    if ($raw === '') { return null; }
    $parts = preg_split('/\s*[-–—]\s*/u', $raw);
    if ($parts === false || count($parts) < 2) { return null; }
    $a = mf_parse_date((string) $parts[0]);
    $b = mf_parse_date((string) $parts[1]);
    if ($a === null || $b === null || $a > $b) { return null; }

    return [$a, $b];
}

/** Slug kode biaya dari label kolom (mis. "Biaya komisi platform" → biaya_komisi_platform). */
function mf_fee_code(string $label): string
{
    $s = strtolower(trim($label));
    $s = preg_replace('/[^a-z0-9]+/', '_', $s) ?? $s;

    return trim($s, '_') !== '' ? trim($s, '_') : 'biaya';
}

/**
 * Kategori biaya (bucket) dari label biaya TikTok.
 * Hanya untuk pengelompokan laporan — nominal TIDAK pernah diubah.
 */
function mf_fee_bucket(string $label): string
{
    $l = mb_strtolower($label);
    if (str_contains($l, 'afiliasi') || str_contains($l, 'affiliate')) { return 'AFFILIATE'; }
    if (str_contains($l, 'pph') || str_contains($l, 'pajak') || str_contains($l, 'restitusi')) { return 'TAX'; }
    if (str_contains($l, 'ongkir') || str_contains($l, 'logistik') || str_contains($l, 'asuransi')
        || str_contains($l, 'pengiriman')) { return 'LOGISTICS'; }
    if (str_contains($l, 'campaign') || str_contains($l, 'promosi') || str_contains($l, 'voucher gmv')
        || str_contains($l, 'pemasaran') || str_contains($l, 'paket keuntungan')
        || str_contains($l, 'flash sale') || str_contains($l, 'promo')) { return 'PROMO'; }
    if (str_contains($l, 'layanan pre-order') || str_contains($l, 'layanan mall')
        || str_contains($l, 'biaya layanan program') || str_contains($l, 'growth xtra')
        || str_contains($l, 'khusus live') || str_contains($l, 'eams')
        || str_contains($l, 'penginstalan') || str_contains($l, 'layanan khusus platform')
        || str_contains($l, 'biaya layanan sekali')) { return 'SERVICE'; }
    if (str_contains($l, 'komisi') || str_contains($l, 'pemrosesan pesanan')
        || str_contains($l, 'biaya pembayaran') || str_contains($l, 'handling fee')
        || str_contains($l, 'nso') || str_contains($l, 'dilayani tokopedia')
        || str_contains($l, 'paylater') || str_contains($l, 'biaya layanan gudang')
        || str_contains($l, 'layanan penginstalan') || str_contains($l, 'autopilot')) {
        return 'ADMIN';
    }

    return 'OTHER';
}

/** Kategori transaksi detail (dari kolom "Jenis transaksi"). */
function mf_detail_class(string $txnTypeRaw): string
{
    $l = mb_strtolower(trim($txnTypeRaw));
    if ($l === 'pesanan' || $l === 'order') { return 'ORDER'; }
    if (str_contains($l, 'iklan') || str_contains($l, 'gmv') || str_contains($l, 'ads')) { return 'ADS'; }
    if (str_contains($l, 'pph') || str_contains($l, 'pajak')) { return 'TAX'; }
    if (str_contains($l, 'pengembalian dana') || str_contains($l, 'refund')) { return 'REFUND'; }
    if (str_contains($l, 'penyesuaian') || str_contains($l, 'adjustment')) { return 'ADJUSTMENT'; }

    // Jenis transaksi yang tidak dikenali TIDAK ditebak — baris ditandai UNKNOWN
    // dan tidak diimpor sampai pemetaan jenisnya ditambahkan.
    return 'UNKNOWN';
}

/** Kategori baris riwayat penarikan. */
function mf_withdrawal_class(string $txnTypeRaw): string
{
    $l = mb_strtolower(trim($txnTypeRaw));
    if ($l === 'bayaran' || str_contains($l, 'penarikan') || str_contains($l, 'withdraw')) {
        return 'BANK_TRANSFER';
    }
    if (str_contains($l, 'penyelesaian pembayaran')) { return 'SETTLEMENT'; }
    if (str_contains($l, 'iklan') || str_contains($l, 'gmv')) { return 'ADS_DEDUCTION'; }
    if (str_contains($l, 'pph') || str_contains($l, 'pajak')) { return 'TAX_REFUND'; }

    return 'OTHER';
}

/** Status penarikan bank yang benar-benar berhasil (boleh dicatat ke kas/bank). */
function mf_withdrawal_is_success(array $row): bool
{
    $s = mb_strtolower(trim((string) ($row['status_raw'] ?? '')));

    return in_array($s, ['ditransfer', 'selesai', 'berhasil', 'sukses', 'completed', 'success'], true);
}

/** Status penarikan bank yang masih ditunda (belum boleh dicatat ke kas). */
function mf_withdrawal_is_pending(array $row): bool
{
    $s = mb_strtolower(trim((string) ($row['status_raw'] ?? '')));

    return in_array($s, ['diproses', 'menunggu', 'pending', 'processing', 'ditahan'], true);
}

// ---------------------------------------------------------------------------
// Parser workbook → payload terstruktur
// ---------------------------------------------------------------------------

/** Prefix sheet untuk pengelompokan multi-periode (mis. "P02-03_Detail" → "p02-03"). */
function mf_sheet_prefix(string $name): string
{
    $name = trim($name);
    if (!str_contains($name, '_')) {
        return '';
    }
    $p = strtolower(trim(explode('_', $name, 2)[0]));

    return $p;
}

/**
 * Baca workbook keuangan & susun payload terstruktur (belum menulis DB).
 *
 * @return array{ok:bool,error:?string,payload:array}
 */
function mf_parse_workbook(string $path, string $originalName, string $channel): array
{
    $wb = sheet_read_workbook($path);
    if (!$wb['ok']) {
        return ['ok' => false, 'error' => (string) $wb['error'], 'payload' => []];
    }

    $payload = [
        'channel' => $channel,
        'file' => ['name' => sheet_safe_filename($originalName), 'sha256' => $wb['sha256'],
            'size' => $wb['size']],
        'sheets' => [],
        'unknown_sheets' => [],
        'periods' => [],
        'details' => [],
        'withdrawals' => [],
        'fee_guide_rows' => 0,
        'warnings' => [],
        'format' => [],
        // Pesan yang MENGHENTIKAN impor (format belum dikenali / kolom wajib hilang).
        'blocking' => [],
        // Label kolom biaya tingkat kategori (dari hierarki sheet Laporan) — dipakai
        // untuk memilih kolom biaya per transaksi (tanpa kolom info/berat/sub-item ganda).
        'fee_top_labels' => [],
    ];

    // 1) Kenali setiap sheet berdasarkan isi.
    $detailSheets = [];
    $reportSheets = [];
    $withdrawalSheets = [];
    foreach ($wb['sheets'] as $sheet) {
        $det = marketplace_format_detect_sheet($channel, $sheet);
        $kind = $det['kind'];
        $payload['sheets'][] = [
            'name' => (string) $sheet['name'], 'kind' => $kind,
            'family' => $det['family'], 'confidence' => $det['confidence'],
            'rows' => (int) $sheet['row_count'], 'reason' => $det['reason'],
        ];
        if ($kind === 'FINANCE_DETAIL') { $detailSheets[] = $sheet; }
        elseif ($kind === 'FINANCE_REPORT') { $reportSheets[] = $sheet; }
        elseif ($kind === 'WITHDRAWALS') { $withdrawalSheets[] = $sheet; }
        elseif ($kind === 'FEE_GUIDE') { $payload['fee_guide_rows'] += (int) $sheet['row_count']; }
        elseif ($kind === 'ORDER') {
            // Sheet pesanan (bukan laporan keuangan) — diabaikan di sini dengan pesan jelas.
            $payload['warnings'][] = 'Sheet "' . $sheet['name'] . '" adalah ekspor PESANAN — gunakan Impor Pesanan, bukan impor keuangan.';
        } else {
            $payload['unknown_sheets'][] = ['name' => (string) $sheet['name'], 'reason' => $det['reason']];
        }
    }

    if (!$detailSheets && !$reportSheets && !$withdrawalSheets) {
        return ['ok' => false,
            'error' => 'Tidak ada jenis laporan keuangan yang dikenali pada workbook ini'
                . ($payload['unknown_sheets'] ? ' (' . count($payload['unknown_sheets']) . ' sheet tidak dikenali)' : '') . '.',
            'payload' => $payload];
    }

    // 2) Laporan periode (key-value) → daftar periode.
    $periodIndex = [];   // [prefix => index]
    foreach ($reportSheets as $sheet) {
        $kv = marketplace_format_sheet_kv($sheet);
        $pairs = $kv['pairs'] ?? [];
        $range = mf_parse_period_range((string) ($pairs['Periode'] ?? ''));
        if ($range === null) {
            $payload['warnings'][] = 'Sheet "' . $sheet['name'] . '": label "Periode" tidak ditemukan/tidak valid.';
            continue;
        }
        [$start, $end] = $range;
        $income = mf_parse_money_minor((string) ($pairs['Total Pendapatan'] ?? ''));
        $cost = mf_parse_money_minor((string) ($pairs['Total Biaya'] ?? ''));
        $adj = mf_parse_money_minor((string) ($pairs['Penyesuaian'] ?? ''));
        $net = mf_parse_money_minor((string) ($pairs['Jumlah penyelesaian pembayaran'] ?? ''));
        if ($income === null || $cost === null || $adj === null || $net === null) {
            $payload['warnings'][] = 'Sheet "' . $sheet['name'] . '": ada nominal ringkasan yang tidak dapat dibaca.';
            continue;
        }

        // Rincian biaya = item utama bagian "Total Biaya" (indentasi level kategori),
        // BUKAN sub-total "Ongkir" + sub-itemnya (bisa dobel) dan BUKAN bagian
        // "Penyesuaian" (penyesuaian disimpan terpisah di adjustment_minor).
        $kvRows = $kv['rows'] ?? [];
        $costStart = null; $adjStart = null;
        foreach ($kvRows as $kr) {
            if ((string) $kr['label'] === 'Total Biaya' && $costStart === null) { $costStart = (int) $kr['row_no']; }
            if ((string) $kr['label'] === 'Penyesuaian' && $costStart !== null && $adjStart === null) {
                $adjStart = (int) $kr['row_no'];
            }
        }
        $range = [];
        foreach ($kvRows as $kr) {
            $rn = (int) $kr['row_no'];
            if ($costStart !== null && $rn > $costStart && ($adjStart === null || $rn < $adjStart)) {
                $range[] = $kr;
            }
        }
        $fees = [];
        if ($range) {
            $minCol = PHP_INT_MAX;
            foreach ($range as $kr) { $minCol = min($minCol, (int) ($kr['label_col'] ?? 0)); }
            foreach ($range as $kr) {
                if ((int) ($kr['label_col'] ?? 0) !== $minCol) { continue; }   // sub-item, ikut induknya
                $payload['fee_top_labels'][] = (string) $kr['label'];
                $amt = mf_parse_money_minor((string) $kr['value']);
                if ($amt === null) { continue; }
                $fees[] = ['code' => mf_fee_code((string) $kr['label']), 'label' => (string) $kr['label'],
                    'bucket' => mf_fee_bucket((string) $kr['label']), 'amount_minor' => $amt];
            }
        }
        $payload['fee_top_labels'] = array_values(array_unique($payload['fee_top_labels']));
        // Item penyesuaian (mis. "Pengembalian PPh Pasal 22 yang dipotong") — disimpan
        // di payload untuk keterangan; tidak dicampur ke rincian biaya.
        $adjustmentItems = [];
        if ($adjStart !== null) {
            $adjRange = [];
            foreach ($kvRows as $kr) {
                if ((int) $kr['row_no'] > $adjStart) { $adjRange[] = $kr; }
            }
            if ($adjRange) {
                $minCol = PHP_INT_MAX;
                foreach ($adjRange as $kr) { $minCol = min($minCol, (int) ($kr['label_col'] ?? 0)); }
                foreach ($adjRange as $kr) {
                    if ((int) ($kr['label_col'] ?? 0) !== $minCol) { continue; }
                    $amt = mf_parse_money_minor((string) $kr['value']);
                    if ($amt === null || $amt === 0) { continue; }
                    $adjustmentItems[] = ['label' => (string) $kr['label'], 'amount_minor' => $amt];
                }
            }
        }

        $idx = count($payload['periods']);
        $payload['periods'][] = [
            'sheet' => (string) $sheet['name'], 'prefix' => mf_sheet_prefix((string) $sheet['name']),
            'period_start' => $start, 'period_end' => $end,
            'income_minor' => $income, 'cost_minor' => $cost,
            'adjustment_minor' => $adj, 'net_minor' => $net,
            'fees' => $fees, 'adjustment_items' => $adjustmentItems,
            'detail_income_minor' => 0, 'detail_cost_minor' => 0,
            'detail_adjustment_minor' => 0, 'detail_net_minor' => 0,
            'recon_status' => 'MATCHED', 'recon_note' => '',
        ];
        $periodIndex[$payload['periods'][$idx]['prefix']] = $idx;
    }
    $multi = count($payload['periods']) > 1;

    // 3) Detail pesanan.
    foreach ($detailSheets as $sheet) {
        $headers = marketplace_format_sheet_headers($sheet);
        if ($headers === null) { continue; }
        $analysis = marketplace_format_analyze($channel, 'FINANCE_DETAIL', $headers,
            (array) ($payload['fee_top_labels'] ?? []));
        $payload['format']['FINANCE_DETAIL'] = [
            'missing' => $analysis['missing'], 'unknown' => $analysis['unknown_headers'],
            'change' => $analysis['change'], 'headers_hash' => $analysis['headers_hash'],
            'sheet' => (string) $sheet['name'],
        ];
        if ($analysis['missing']) {
            $msg = 'Sheet "' . $sheet['name'] . '": kolom wajib tidak ditemukan: '
                . implode(', ', $analysis['missing']) . '.';
            $payload['warnings'][] = $msg;
            $payload['blocking'][] = $msg . ' Baris sheet ini TIDAK dibaca dan impor dihentikan '
                . 'sampai pemetaan format diperbaiki.';
            continue;
        }
        $map = $analysis['map'];
        $usedHeaders = array_flip($analysis['used_headers']);
        $table = sheet_grid_table($sheet['grid']);
        $prefix = mf_sheet_prefix((string) $sheet['name']);
        $pidx = null;
        if ($multi) {
            $pidx = $periodIndex[$prefix] ?? null;
        } elseif (count($payload['periods']) === 1) {
            $pidx = 0;
        }

        foreach ($table['rows'] as $row) {
            $assoc = $row['assoc'];
            $val = static function (string $field) use ($map, $assoc): string {
                $h = $map[$field] ?? null;
                if ($h === null) { return ''; }
                return trim((string) ($assoc[$h] ?? ''));
            };
            $txnTypeRaw = $val('txn_type');
            $externalRef = $val('external_ref');
            if ($externalRef === '' && $txnTypeRaw === '') {
                continue;   // baris kosong
            }
            $class = mf_detail_class($txnTypeRaw);
            $income = mf_parse_money_minor($val('income'));
            $cost = mf_parse_money_minor($val('total_cost'));
            $adj = mf_parse_money_minor($val('adjustment'));
            $net = mf_parse_money_minor($val('net'));
            $buyerPaid = mf_parse_money_minor($val('buyer_paid'));
            $before = mf_parse_money_minor($val('sub_before_discount'));
            $sellerDisc = mf_parse_money_minor($val('seller_discount'));
            $refund = mf_parse_money_minor($val('refund_after_discount'));

            // Rincian biaya per transaksi. Bila label biaya tingkat kategori dari sheet
            // Laporan tersedia → HANYA kolom itu yang dibaca (tanpa kolom info seperti
            // berat paket / diskon, dan tanpa sub-item ganda seperti Ongkir vs
            // Biaya layanan logistik). Fallback: kolom numerik non-field.
            $fees = [];
            $headersByCol = $headers;
            $feeTop = (array) ($payload['fee_top_labels'] ?? []);
            if ($feeTop) {
                $normIndex = [];
                foreach ($headersByCol as $ci => $h) {
                    $normIndex[marketplace_format_norm((string) $h)] = (int) $ci;
                }
                foreach ($feeTop as $feeLabel) {
                    $ci = $normIndex[marketplace_format_norm((string) $feeLabel)] ?? null;
                    if ($ci === null || !array_key_exists($ci, $row['values'])) { continue; }
                    $amt = mf_parse_money_minor((string) $row['values'][$ci]);
                    if ($amt === null || $amt === 0) { continue; }
                    $fees[] = ['code' => mf_fee_code((string) $feeLabel), 'label' => (string) $feeLabel,
                        'bucket' => mf_fee_bucket((string) $feeLabel), 'amount_minor' => $amt];
                }
            } else {
                foreach ($row['values'] as $ci => $cellValue) {
                    $h = (string) ($headersByCol[$ci] ?? '');
                    if ($h === '' || isset($usedHeaders[$h]) || preg_match('/^kolom_\d+$/', $h)) { continue; }
                    $amt = mf_parse_money_minor($cellValue);
                    if ($amt === null || $amt === 0) { continue; }
                    $fees[] = ['code' => mf_fee_code($h), 'label' => $h,
                        'bucket' => mf_fee_bucket($h), 'amount_minor' => $amt];
                }
            }

            $details = [
                'sheet' => (string) $sheet['name'], 'row_no' => (int) $row['row_no'],
                'period_index' => $pidx,
                'txn_type_raw' => $txnTypeRaw,
                'txn_class' => $class,
                'external_ref' => $externalRef,
                'related_order_ref' => $val('related_order') === '/' ? '' : $val('related_order'),
                'order_date' => mf_parse_date($val('order_date')),
                'pay_date' => mf_parse_date($val('pay_date')),
                'income_minor' => $income ?? 0,
                'cost_minor' => $cost ?? 0,
                'adjustment_minor' => $adj ?? 0,
                'net_minor' => $net ?? 0,
                'buyer_paid_minor' => $buyerPaid,
                'before_discount_minor' => $before,
                'seller_discount_minor' => $sellerDisc,
                'refund_minor' => $refund ?? 0,
                'product_ref' => $val('product_detail') === '/' ? '' : $val('product_detail'),
                'fees' => $fees,
                'raw' => $assoc,
            ];
            $details['row_hash'] = mf_detail_row_hash($channel, $details);
            $details['match_status'] = 'UNMATCHED';
            $details['sales_order_id'] = null;
            $details['match_note'] = '';
            $details['duplicate'] = false;
            $payload['details'][] = $details;

            if ($pidx !== null && isset($payload['periods'][$pidx])) {
                $payload['periods'][$pidx]['detail_income_minor'] += $details['income_minor'];
                $payload['periods'][$pidx]['detail_cost_minor'] += $details['cost_minor'];
                $payload['periods'][$pidx]['detail_adjustment_minor'] += $details['adjustment_minor'];
                $payload['periods'][$pidx]['detail_net_minor'] += $details['net_minor'];
            }
        }
    }

    // 4) Riwayat penarikan.
    foreach ($withdrawalSheets as $sheet) {
        $headers = marketplace_format_sheet_headers($sheet);
        if ($headers === null) { continue; }
        $analysis = marketplace_format_analyze($channel, 'WITHDRAWALS', $headers);
        $payload['format']['WITHDRAWALS'] = [
            'missing' => $analysis['missing'], 'unknown' => $analysis['unknown_headers'],
            'change' => $analysis['change'], 'headers_hash' => $analysis['headers_hash'],
            'sheet' => (string) $sheet['name'],
        ];
        if ($analysis['missing']) {
            $msg = 'Sheet "' . $sheet['name'] . '": kolom wajib tidak ditemukan: '
                . implode(', ', $analysis['missing']) . '.';
            $payload['warnings'][] = $msg;
            $payload['blocking'][] = $msg . ' Riwayat penarikan sheet ini TIDAK dibaca dan impor dihentikan '
                . 'sampai pemetaan format diperbaiki.';
            continue;
        }
        $map = $analysis['map'];
        $table = sheet_grid_table($sheet['grid']);
        foreach ($table['rows'] as $row) {
            $assoc = $row['assoc'];
            $val = static function (string $field) use ($map, $assoc): string {
                $h = $map[$field] ?? null;
                return $h === null ? '' : trim((string) ($assoc[$h] ?? ''));
            };
            $typeRaw = $val('txn_type');
            $ref = $val('ref');
            if ($ref === '' && $typeRaw === '') { continue; }
            $amt = mf_parse_money_minor($val('amount'));
            $payload['withdrawals'][] = [
                'sheet' => (string) $sheet['name'], 'row_no' => (int) $row['row_no'],
                'txn_kind_raw' => $typeRaw,
                'withdrawal_class' => mf_withdrawal_class($typeRaw),
                'withdrawal_ref' => $ref,
                'request_date' => mf_parse_date($val('request_date')),
                'amount_minor' => $amt ?? 0,
                'status_raw' => $val('status'),
                'success_date' => mf_parse_date($val('success_date')),
                'bank_account' => $val('bank_account') === '/' ? '' : $val('bank_account'),
                'raw' => $assoc,
                'duplicate' => false,
            ];
        }
    }

    return ['ok' => true, 'error' => null, 'payload' => $payload];
}

/** Hash identitas satu baris detail (untuk dedupe impor ulang). */
function mf_detail_row_hash(string $channel, array $d): string
{
    return hash('sha256', implode('|', [
        $channel, (string) $d['txn_class'], (string) $d['external_ref'],
        (string) ($d['order_date'] ?? ''), (string) ($d['pay_date'] ?? ''),
        (string) $d['income_minor'], (string) $d['cost_minor'],
        (string) $d['adjustment_minor'], (string) $d['net_minor'],
    ]));
}

// ---------------------------------------------------------------------------
// Validasi payload terhadap database (match pesanan, duplikat, rekonsiliasi)
// ---------------------------------------------------------------------------

/**
 * Lengkapi payload: cocokkan transaksi pesanan ke sales_orders, tandai duplikat,
 * hitung rekonsiliasi periode. Tidak menulis DB.
 *
 * @return array{matched:int,unmatched:int,unknown:int,duplicate:int,duplicate_periods:int,withdrawals:int,duplicate_withdrawals:int}
 */
function mf_validate_payload(array &$payload, string $channel): array
{
    $matched = 0; $unmatched = 0; $unknown = 0; $duplicate = 0;
    $usedOrderIds = [];
    $usedRefs = [];

    foreach ($payload['details'] as &$d) {
        $d['match_status'] = 'UNMATCHED';
        $d['sales_order_id'] = null;
        $d['match_note'] = '';
        $d['duplicate'] = (bool) db_value(
            "SELECT 1 FROM marketplace_finance_rows WHERE channel = :ch AND row_hash = :h LIMIT 1",
            [':ch' => $channel, ':h' => $d['row_hash']]
        );
        if ($d['duplicate']) { $duplicate++; continue; }

        if ($d['txn_class'] === 'UNKNOWN') {
            $d['match_status'] = 'UNKNOWN_TYPE';
            $d['match_note'] = 'Jenis transaksi "' . $d['txn_type_raw'] . '" belum dikenali — baris ini tidak diimpor.';
            $unknown++;
            continue;
        }
        if ($d['txn_class'] !== 'ORDER') {
            $d['match_status'] = 'NON_ORDER';
            $d['match_note'] = 'Bukan pesanan (' . $d['txn_type_raw'] . ') — tidak dicocokkan ke pesanan.';
            continue;
        }

        // --- Cocokkan transaksi Pesanan ke pesanan di sistem ---
        $ref = (string) $d['external_ref'];
        $order = null; $how = '';
        if ($ref !== '') {
            $order = db_one("SELECT id, number, external_order_id, subtotal_minor, customer_name, order_date
                               FROM sales_orders
                              WHERE channel = :ch AND external_order_id = :ref
                              LIMIT 1", [':ch' => $channel, ':ref' => $ref]);
            if ($order) { $how = 'ID persis'; }

            if (!$order) {
                // Pemetaan perbaikan ID yang sudah diterapkan
                $rep = db_one("SELECT sales_order_id FROM marketplace_external_id_repairs
                                WHERE channel = :ch AND new_external_id = :ref AND status = 'APPLIED'
                                LIMIT 1", [':ch' => $channel, ':ref' => $ref]);
                if ($rep) {
                    $order = db_one("SELECT id, number, external_order_id, subtotal_minor, customer_name, order_date
                                       FROM sales_orders WHERE id = :id", [':id' => (int) $rep['sales_order_id']]);
                    if ($order) { $how = 'pemetaan perbaikan ID'; }
                }
            }
            if (!$order) {
                // ID lama (notasi ilmiah) — cocokkan lewat 13 digit pertama mantissa
                // (Excel hanya menyimpan ~15–16 digit signifikan, digit terakhir bisa
                // berbeda karena pembulatan → prefix 13 digit, seperti hasil audit).
                $cands = [];
                foreach (db_all("SELECT id, number, external_order_id, subtotal_minor, customer_name, order_date
                                   FROM sales_orders
                                  WHERE channel = :ch AND (external_order_id LIKE '%e+%' OR external_order_id LIKE '%E+%')",
                                  [':ch' => $channel]) as $o) {
                    $eid = strtolower((string) $o['external_order_id']);
                    $mant = str_replace('.', '', explode('e+', $eid)[0]);
                    if (strlen($mant) >= 13 && str_starts_with($ref, substr($mant, 0, 13))) {
                        $cands[] = $o;
                    }
                }
                if (count($cands) > 1) {
                    // Perkecil dengan bukti nominal: Total Pendapatan = subtotal pesanan.
                    $byAmount = array_values(array_filter($cands,
                        static fn(array $o): bool => (int) $o['subtotal_minor'] === (int) $d['income_minor']));
                    if (count($byAmount) === 1) { $cands = $byAmount; }
                }
                if (count($cands) === 1) {
                    $order = $cands[0];
                    $how = 'prefix 13 digit ID lama (notasi ilmiah)';
                } elseif (count($cands) > 1) {
                    $d['match_note'] = 'Lebih dari satu pesanan cocok dengan prefix ID — perlu perbaikan ID.';
                }
            }
        }

        if ($order && !isset($usedOrderIds[(int) $order['id']])) {
            $usedOrderIds[(int) $order['id']] = true;
            $d['sales_order_id'] = (int) $order['id'];
            $d['match_status'] = 'MATCHED';
            $okAmt = ((int) $d['income_minor'] === (int) $order['subtotal_minor']);
            $d['match_note'] = 'Cocok pesanan ' . $order['number'] . ' (' . $how . ')'
                . ($okAmt ? '' : ' — PERHATIAN: Total Pendapatan berbeda dari subtotal pesanan.');
            $matched++;
        } else {
            $d['match_status'] = 'UNMATCHED';
            if ($d['match_note'] === '') {
                $d['match_note'] = $order
                    ? 'Pesanan sudah dicocokkan oleh baris lain.'
                    : 'Belum ada pesanan di sistem dengan ID ini — transaksi di luar pesanan yang ada / belum teridentifikasi.';
            }
            $unmatched++;
        }
    }
    unset($d);

    // Rekonsiliasi periode (Laporan vs Σ Detail).
    $duplicatePeriods = 0;
    foreach ($payload['periods'] as &$p) {
        $p['recon_note'] = '';
        $diff = [];
        foreach ([['income_minor', 'Pendapatan'], ['cost_minor', 'Biaya'], ['adjustment_minor', 'Penyesuaian'], ['net_minor', 'Net']] as [$k, $label]) {
            if ((int) $p[$k] !== (int) $p['detail_' . $k]) {
                $diff[] = $label . ' laporan ' . fmt_minor((int) $p[$k])
                    . ' ≠ Σ detail ' . fmt_minor((int) $p['detail_' . $k]);
            }
        }
        $formulaBad = ((int) $p['income_minor'] + (int) $p['cost_minor'] + (int) $p['adjustment_minor'] !== (int) $p['net_minor']);
        if ($formulaBad) {
            $diff[] = 'Rumus laporan tidak cocok: pendapatan + biaya + penyesuaian ≠ jumlah penyelesaian pembayaran.';
        }
        $p['recon_status'] = $diff === [] ? 'MATCHED' : 'DIFF';
        $p['recon_note'] = $diff === [] ? 'Laporan periode cocok dengan rincian Detail pesanan.'
            : implode(' · ', $diff);
        $p['duplicate'] = (bool) db_value(
            "SELECT 1 FROM marketplace_finance_periods
              WHERE channel = :ch AND period_start = :s AND period_end = :e LIMIT 1",
            [':ch' => $channel, ':s' => $p['period_start'], ':e' => $p['period_end']]
        );
        if ($p['duplicate']) { $duplicatePeriods++; }
    }
    unset($p);

    // Duplikat penarikan.
    $duplicateWithdrawals = 0;
    foreach ($payload['withdrawals'] as &$w) {
        $w['duplicate'] = (bool) db_value(
            "SELECT 1 FROM marketplace_withdrawals
              WHERE channel = :ch AND withdrawal_ref = :r AND txn_kind_raw = :k LIMIT 1",
            [':ch' => $channel, ':r' => (string) $w['withdrawal_ref'], ':k' => (string) $w['txn_kind_raw']]
        );
        if ($w['duplicate']) { $duplicateWithdrawals++; }
    }
    unset($w);

    // Duplikat file: batch finance yang sama (sha256) pernah IMPORTED.
    $payload['duplicate_file_of'] = null;
    $sha = (string) ($payload['file']['sha256'] ?? '');
    if ($sha !== '') {
        $prev = db_one("SELECT id, number, created_at FROM marketplace_finance_batches
                         WHERE channel = :ch AND file_sha256 = :sha AND status = 'IMPORTED'
                         ORDER BY id DESC LIMIT 1", [':ch' => $channel, ':sha' => $sha]);
        if ($prev) {
            $payload['duplicate_file_of'] = ['id' => (int) $prev['id'], 'number' => (string) $prev['number'],
                'created_at' => (string) $prev['created_at']];
        }
    }

    return [
        'matched' => $matched, 'unmatched' => $unmatched, 'unknown' => $unknown,
        'duplicate' => $duplicate, 'duplicate_periods' => $duplicatePeriods,
        'withdrawals' => count($payload['withdrawals']),
        'duplicate_withdrawals' => $duplicateWithdrawals,
    ];
}

// ---------------------------------------------------------------------------
// Batch (staging + konfirmasi)
// ---------------------------------------------------------------------------

function mf_next_number(PDO $pdo): string
{
    $stored = (int) $pdo->query("SELECT value FROM meta WHERE key = 'marketplace_finance_batch_seq'")->fetchColumn();
    $max = (int) $pdo->query("SELECT COALESCE(MAX(CAST(SUBSTR(number, 5) AS INTEGER)), 0)
                                FROM marketplace_finance_batches WHERE number LIKE 'MFB-%'")->fetchColumn();
    $next = max($stored, $max) + 1;
    $pdo->prepare("INSERT INTO meta (key, value) VALUES ('marketplace_finance_batch_seq', :v)
                   ON CONFLICT(key) DO UPDATE SET value = excluded.value")->execute([':v' => (string) $next]);

    return 'MFB-' . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
}

function mf_batch_find(int $id): ?array
{
    $row = db_one("SELECT * FROM marketplace_finance_batches WHERE id = :id", [':id' => $id]);
    if (!$row) { return null; }
    $row['payload'] = json_decode((string) ($row['payload_json'] ?? ''), true) ?: [];

    return $row;
}

/**
 * Buat batch STAGING dari file yang diunggah: parse → validasi → simpan payload.
 *
 * @return array{id:int,number:string,payload:array}
 */
function mf_batch_create_from_file(string $path, string $originalName, string $channel, string $note = ''): array
{
    if (!marketplace_channel_valid($channel)) {
        throw new MarketplaceFinanceException('Platform tidak dikenal.');
    }
    $parsed = mf_parse_workbook($path, $originalName, $channel);
    if (!$parsed['ok']) {
        throw new MarketplaceFinanceException((string) $parsed['error']);
    }
    $payload = $parsed['payload'];
    $counts = mf_validate_payload($payload, $channel);

    $actor = current_user();
    $now = now();
    $detailCount = count($payload['details']);
    $errorCount = $counts['unknown'];
    $unmatchedCount = $counts['unmatched'];
    $status = 'VALIDATED';

    $result = db_transaction(function (PDO $pdo) use (
        $channel, $payload, $counts, $actor, $now, $note, $detailCount,
        $errorCount, $unmatchedCount, $status
    ): array {
        $number = mf_next_number($pdo);
        $pdo->prepare(
            "INSERT INTO marketplace_finance_batches
                (number, channel, file_name, file_sha256, file_size, sheets_json,
                 period_count, detail_count, matched_count, unmatched_count, unknown_count,
                 error_count, duplicate_count, withdrawal_count, status, payload_json, note,
                 created_by, created_at, validated_at)
             VALUES (:number, :ch, :name, :sha, :size, :sheets,
                     :pc, :dc, :mc, :uc, :unk, :ec, :dup, :wc, :status, :payload, :note,
                     :by, :at, :vat)"
        )->execute([
            ':number' => $number, ':ch' => $channel,
            ':name' => (string) $payload['file']['name'],
            ':sha' => (string) $payload['file']['sha256'],
            ':size' => (int) $payload['file']['size'],
            ':sheets' => json_encode($payload['sheets'], JSON_UNESCAPED_UNICODE),
            ':pc' => count($payload['periods']), ':dc' => $detailCount,
            ':mc' => $counts['matched'], ':uc' => $unmatchedCount,
            ':unk' => $counts['unknown'], ':ec' => $errorCount,
            ':dup' => $counts['duplicate'] + $counts['duplicate_withdrawals'],
            ':wc' => $counts['withdrawals'], ':status' => $status,
            ':payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            ':note' => $note !== '' ? $note : null,
            ':by' => $actor['id'] ?? null, ':at' => $now, ':vat' => $now,
        ]);
        $id = (int) $pdo->lastInsertId();

        return ['id' => $id, 'number' => $number];
    });

    // Catat profil format (di luar transaksi utama; kegagalan profil tidak membatalkan batch).
    try {
        foreach ($payload['sheets'] as $sh) {
            if (in_array($sh['kind'], ['FINANCE_DETAIL', 'WITHDRAWALS'], true)) {
                $kind = $sh['kind'];
                // Ambil header dari sheet asli.
                foreach (sheet_read_workbook($path)['sheets'] as $ws) {
                    if ((string) $ws['name'] !== (string) $sh['name']) { continue; }
                    $headers = marketplace_format_sheet_headers($ws);
                    if ($headers !== null) {
                        $an = marketplace_format_analyze($channel, $kind, $headers);
                        marketplace_format_profile_record($channel, $kind, $headers, $an['map'], $an['unknown_headers']);
                    }
                }
            }
        }
    } catch (Throwable $e) {
        error_log('[MOONCALLS NEXT] format profile: ' . $e->getMessage());
    }

    audit_log('MARKETPLACE_FINANCE_STAGED', 'sales.' . ($channel === 'SHOPEE' ? 'shopee' : 'tiktok'),
        (string) $result['id'], 'Membaca laporan keuangan "' . $payload['file']['name'] . '" ('
        . $result['number'] . '): ' . count($payload['periods']) . ' periode, ' . $detailCount
        . ' transaksi detail (' . $counts['matched'] . ' cocok, ' . $unmatchedCount . ' belum cocok, '
        . $counts['unknown'] . ' belum dikenali), ' . $counts['withdrawals'] . ' baris penarikan.');

    return ['id' => $result['id'], 'number' => $result['number'], 'payload' => $payload];
}

/**
 * Buat batch keuangan dari PAYLOAD SIAP PAKAI (v22) — dipakai sinkronisasi API.
 *
 * Payload berbentuk sama dengan hasil mf_parse_workbook(): periods[], details[],
 * withdrawals[], file{nama/sha256/size}. Validasi tetap memakai mf_validate_payload()
 * sehingga pencocokan pesanan, duplikat, dan rekonsiliasi periode sama persis
 * dengan impor berkas. Tidak ada jalur pencatatan kedua.
 *
 * @return array{id:int,number:string,payload:array}
 */
function mf_batch_create_from_payload(array $payload, string $channel, string $note = ''): array
{
    if (!marketplace_channel_valid($channel)) {
        throw new MarketplaceFinanceException('Platform tidak dikenal.');
    }
    foreach (['periods', 'details', 'withdrawals'] as $k) {
        if (!isset($payload[$k]) || !is_array($payload[$k])) {
            $payload[$k] = [];
        }
    }
    $payload['channel'] = $channel;
    $payload['sheets'] = $payload['sheets'] ?? [];
    $payload['unknown_sheets'] = $payload['unknown_sheets'] ?? [];
    $payload['warnings'] = $payload['warnings'] ?? [];
    $payload['format'] = $payload['format'] ?? [];
    $payload['blocking'] = $payload['blocking'] ?? [];
    $payload['fee_guide_rows'] = $payload['fee_guide_rows'] ?? 0;
    $payload['fee_top_labels'] = $payload['fee_top_labels'] ?? [];
    $payload['file'] = $payload['file'] ?? ['name' => '', 'sha256' => '', 'size' => 0];

    $counts = mf_validate_payload($payload, $channel);
    $actor = current_user();
    $now = now();
    $detailCount = count($payload['details']);
    $unmatchedCount = $counts['unmatched'];
    $errorCount = $counts['unknown'];

    $result = db_transaction(function (PDO $pdo) use (
        $channel, $payload, $counts, $actor, $now, $note, $detailCount,
        $errorCount, $unmatchedCount
    ): array {
        $number = mf_next_number($pdo);
        $pdo->prepare(
            "INSERT INTO marketplace_finance_batches
                (number, channel, file_name, file_sha256, file_size, sheets_json,
                 period_count, detail_count, matched_count, unmatched_count, unknown_count,
                 error_count, duplicate_count, withdrawal_count, status, payload_json, note,
                 created_by, created_at, validated_at)
             VALUES (:number, :ch, :name, :sha, :size, :sheets,
                     :pc, :dc, :mc, :uc, :unk, :ec, :dup, :wc, 'VALIDATED', :payload, :note,
                     :by, :at, :vat)"
        )->execute([
            ':number' => $number, ':ch' => $channel,
            ':name' => (string) ($payload['file']['name'] ?? ''),
            ':sha' => (string) ($payload['file']['sha256'] ?? ''),
            ':size' => (int) ($payload['file']['size'] ?? 0),
            ':sheets' => json_encode($payload['sheets'], JSON_UNESCAPED_UNICODE),
            ':pc' => count($payload['periods']), ':dc' => $detailCount,
            ':mc' => $counts['matched'], ':uc' => $unmatchedCount,
            ':unk' => $counts['unknown'], ':ec' => $errorCount,
            ':dup' => $counts['duplicate'] + $counts['duplicate_withdrawals'],
            ':wc' => $counts['withdrawals'],
            ':payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            ':note' => $note !== '' ? $note : null,
            ':by' => $actor['id'] ?? null, ':at' => $now, ':vat' => $now,
        ]);
        $id = (int) $pdo->lastInsertId();

        return ['id' => $id, 'number' => $number];
    });

    audit_log('MARKETPLACE_FINANCE_STAGED', 'sales.' . ($channel === 'SHOPEE' ? 'shopee' : 'tiktok'),
        (string) $result['id'], 'Membaca laporan keuangan dari API "' . (string) ($payload['file']['name'] ?? '')
        . '" (' . $result['number'] . '): ' . count($payload['periods']) . ' periode, ' . $detailCount
        . ' transaksi detail (' . $counts['matched'] . ' cocok, ' . $unmatchedCount . ' belum cocok, '
        . $counts['unknown'] . ' belum dikenali), ' . $counts['withdrawals'] . ' baris penarikan.');

    return ['id' => $result['id'], 'number' => $result['number'], 'payload' => $payload];
}

/** Validasi ulang payload tersimpan (mis. setelah data master berubah). */
function mf_batch_revalidate(int $id, string $channel): array
{
    $batch = mf_batch_find($id);
    if (!$batch) { throw new MarketplaceFinanceException('Batch keuangan tidak ditemukan.'); }
    if ((string) $batch['channel'] !== $channel) {
        throw new MarketplaceFinanceException('Batch bukan milik platform ini.');
    }
    if ((string) $batch['status'] === 'IMPORTED' || (string) $batch['status'] === 'CANCELLED') {
        throw new MarketplaceFinanceException('Batch sudah selesai/dibatalkan.');
    }
    $payload = $batch['payload'];
    $counts = mf_validate_payload($payload, $channel);
    db_exec("UPDATE marketplace_finance_batches
                SET payload_json = :p, period_count = :pc, detail_count = :dc,
                    matched_count = :mc, unmatched_count = :uc, unknown_count = :unk,
                    error_count = :ec, duplicate_count = :dup, withdrawal_count = :wc,
                    validated_at = :vat
              WHERE id = :id", [
        ':p' => json_encode($payload, JSON_UNESCAPED_UNICODE),
        ':pc' => count($payload['periods']), ':dc' => count($payload['details']),
        ':mc' => $counts['matched'], ':uc' => $counts['unmatched'], ':unk' => $counts['unknown'],
        ':ec' => $counts['unknown'], ':dup' => $counts['duplicate'] + $counts['duplicate_withdrawals'],
        ':wc' => $counts['withdrawals'], ':vat' => now(), ':id' => $id,
    ]);

    return $counts;
}

function mf_batch_cancel(int $id, string $channel): void
{
    $batch = mf_batch_find($id);
    if (!$batch) { throw new MarketplaceFinanceException('Batch keuangan tidak ditemukan.'); }
    if ((string) $batch['channel'] !== $channel) {
        throw new MarketplaceFinanceException('Batch bukan milik platform ini.');
    }
    if ((string) $batch['status'] === 'IMPORTED') {
        throw new MarketplaceFinanceException('Batch yang sudah diimpor tidak dapat dibatalkan.');
    }
    if ((string) $batch['status'] === 'CANCELLED') { return; }
    db_exec("UPDATE marketplace_finance_batches SET status = 'CANCELLED' WHERE id = :id", [':id' => $id]);
    audit_log('MARKETPLACE_FINANCE_CANCELLED', 'sales.' . ($channel === 'SHOPEE' ? 'shopee' : 'tiktok'),
        (string) $id, 'Membatalkan batch keuangan ' . $batch['number'] . ' (staging, belum ada data yang diimpor).');
}

/**
 * Konfirmasi batch → tulis periode, transaksi detail, rincian biaya, penarikan.
 * SATU transaksi; idempoten (row_hash / kunci alami); rollback penuh bila gagal.
 *
 * @param array{allow_partial?:bool} $opts
 * @return array{periods:int,details:int,duplicates:int,withdrawals:int,skipped_unknown:int}
 */
function mf_batch_confirm(int $id, string $channel, array $opts = []): array
{
    $allowPartial = !empty($opts['allow_partial']);

    $result = db_transaction(function (PDO $pdo) use ($id, $channel, $allowPartial): array {
        $lock = $pdo->prepare("SELECT * FROM marketplace_finance_batches WHERE id = :id");
        $lock->execute([':id' => $id]);
        $batch = $lock->fetch();
        if (!$batch) { throw new MarketplaceFinanceException('Batch keuangan tidak ditemukan.'); }
        if ((string) $batch['channel'] !== $channel) {
            throw new MarketplaceFinanceException('Batch bukan milik platform ini.');
        }
        if ((string) $batch['status'] === 'IMPORTED') {
            throw new MarketplaceFinanceException('Batch ini sudah diimpor — tidak akan diproses dua kali.');
        }
        if ((string) $batch['status'] === 'CANCELLED') {
            throw new MarketplaceFinanceException('Batch ini sudah dibatalkan.');
        }
        $payload = json_decode((string) $batch['payload_json'], true);
        if (!is_array($payload)) {
            throw new MarketplaceFinanceException('Data pratinjau batch tidak terbaca.');
        }

        // Format belum dikenali (kolom wajib hilang) → HARD STOP: tidak ada yang diimpor.
        if (!empty($payload['blocking'])) {
            throw new MarketplaceFinanceException(
                'Format file belum dikenali: ' . implode(' ', array_slice((array) $payload['blocking'], 0, 3))
                . ' Tidak ada data yang diimpor. Laporkan file ini agar pemetaan formatnya ditambahkan.'
            );
        }

        // Validasi ulang di dalam transaksi (write-lock sudah diambil).
        $counts = mf_validate_payload($payload, $channel);
        $unknown = (int) $counts['unknown'];
        if ($unknown > 0 && !$allowPartial) {
            throw new MarketplaceFinanceException(
                'Ada ' . $unknown . ' baris yang jenis transaksinya belum dikenali. '
                . 'Periksa pratinjau lalu centang "tetap impor baris yang dikenali" (baris tak dikenal dilewati).'
            );
        }

        $actor = current_user();
        $now = now();
        $periodIds = [];
        $periodsInserted = 0;
        foreach ($payload['periods'] as $p) {
            $existing = null;
            $st = $pdo->prepare("SELECT id FROM marketplace_finance_periods
                                  WHERE channel = :ch AND period_start = :s AND period_end = :e");
            $st->execute([':ch' => $channel, ':s' => $p['period_start'], ':e' => $p['period_end']]);
            $existing = $st->fetchColumn();
            if ($existing !== false) {
                $periodIds[] = (int) $existing;
                continue;
            }
            $ins = $pdo->prepare(
                "INSERT INTO marketplace_finance_periods
                    (batch_id, channel, period_start, period_end, income_minor, cost_minor,
                     adjustment_minor, net_minor, detail_income_minor, detail_cost_minor,
                     detail_adjustment_minor, detail_net_minor, recon_status, recon_note, created_at)
                 VALUES (:b, :ch, :s, :e, :inc, :cost, :adj, :net, :dinc, :dcost, :dadj, :dnet,
                         :rs, :rn, :at)"
            );
            $ins->execute([
                ':b' => $id, ':ch' => $channel, ':s' => $p['period_start'], ':e' => $p['period_end'],
                ':inc' => (int) $p['income_minor'], ':cost' => (int) $p['cost_minor'],
                ':adj' => (int) $p['adjustment_minor'], ':net' => (int) $p['net_minor'],
                ':dinc' => (int) $p['detail_income_minor'], ':dcost' => (int) $p['detail_cost_minor'],
                ':dadj' => (int) $p['detail_adjustment_minor'], ':dnet' => (int) $p['detail_net_minor'],
                ':rs' => (string) $p['recon_status'], ':rn' => (string) $p['recon_note'], ':at' => $now,
            ]);
            $pid = (int) $pdo->lastInsertId();
            $periodIds[] = $pid;
            $periodsInserted++;
            $feeIns = $pdo->prepare(
                "INSERT INTO marketplace_finance_period_fees
                    (period_id, fee_code, fee_label, fee_bucket, amount_minor)
                 VALUES (:pid, :c, :l, :b, :a)"
            );
            foreach ($p['fees'] as $f) {
                $feeIns->execute([':pid' => $pid, ':c' => $f['code'], ':l' => $f['label'],
                    ':b' => $f['bucket'], ':a' => (int) $f['amount_minor']]);
            }
        }

        $detailsInserted = 0;
        $detailsDuplicate = 0;
        $skippedUnknown = 0;
        $rowIns = $pdo->prepare(
            "INSERT INTO marketplace_finance_rows
                (batch_id, period_id, channel, sheet_name, row_no, txn_type_raw, txn_class,
                 external_ref, related_order_ref, order_date, pay_date, income_minor, cost_minor,
                 adjustment_minor, net_minor, buyer_paid_minor, before_discount_minor,
                 seller_discount_minor, refund_minor, product_ref, match_status, sales_order_id,
                 match_note, row_hash, raw_json, created_at)
             VALUES (:b, :pid, :ch, :sh, :rn, :tt, :tc, :ref, :rel, :od, :pd, :inc, :cost,
                     :adj, :net, :bp, :bf, :sd, :rf, :pr, :ms, :so, :mn, :rh, :raw, :at)"
        );
        $feeInsRow = $pdo->prepare(
            "INSERT INTO marketplace_finance_row_fees (row_id, fee_code, fee_label, fee_bucket, amount_minor)
             VALUES (:r, :c, :l, :b, :a)"
        );
        foreach ($payload['details'] as $d) {
            if ($d['txn_class'] === 'UNKNOWN') { $skippedUnknown++; continue; }
            $exists = $pdo->prepare("SELECT 1 FROM marketplace_finance_rows WHERE channel = :ch AND row_hash = :h LIMIT 1");
            $exists->execute([':ch' => $channel, ':h' => $d['row_hash']]);
            if ($exists->fetchColumn()) { $detailsDuplicate++; continue; }

            $pidx = $d['period_index'];
            $pid = ($pidx !== null && isset($periodIds[$pidx])) ? $periodIds[$pidx] : null;
            $rowIns->execute([
                ':b' => $id, ':pid' => $pid, ':ch' => $channel,
                ':sh' => (string) $d['sheet'], ':rn' => (int) $d['row_no'],
                ':tt' => (string) $d['txn_type_raw'], ':tc' => (string) $d['txn_class'],
                ':ref' => (string) $d['external_ref'], ':rel' => $d['related_order_ref'] !== '' ? $d['related_order_ref'] : null,
                ':od' => $d['order_date'], ':pd' => $d['pay_date'],
                ':inc' => (int) $d['income_minor'], ':cost' => (int) $d['cost_minor'],
                ':adj' => (int) $d['adjustment_minor'], ':net' => (int) $d['net_minor'],
                ':bp' => $d['buyer_paid_minor'], ':bf' => $d['before_discount_minor'],
                ':sd' => $d['seller_discount_minor'], ':rf' => (int) $d['refund_minor'],
                ':pr' => $d['product_ref'] !== '' ? $d['product_ref'] : null,
                ':ms' => (string) $d['match_status'], ':so' => $d['sales_order_id'],
                ':mn' => $d['match_note'] !== '' ? $d['match_note'] : null,
                ':rh' => (string) $d['row_hash'],
                ':raw' => json_encode($d['raw'], JSON_UNESCAPED_UNICODE), ':at' => $now,
            ]);
            $rowId = (int) $pdo->lastInsertId();
            $detailsInserted++;
            foreach ($d['fees'] as $f) {
                try {
                    $feeInsRow->execute([':r' => $rowId, ':c' => $f['code'], ':l' => $f['label'],
                        ':b' => $f['bucket'], ':a' => (int) $f['amount_minor']]);
                } catch (Throwable $e) {
                    // kode biaya ganda dalam satu baris — abaikan baris kedua
                }
            }
        }

        $wdInserted = 0;
        $wdDuplicate = 0;
        $wdIns = $pdo->prepare(
            "INSERT INTO marketplace_withdrawals
                (batch_id, channel, withdrawal_ref, txn_kind_raw, withdrawal_class, request_date,
                 amount_minor, status_raw, success_date, bank_account, raw_json, created_at)
             VALUES (:b, :ch, :ref, :k, :cl, :rd, :amt, :st, :sd, :bank, :raw, :at)"
        );
        foreach ($payload['withdrawals'] as $w) {
            $exists = $pdo->prepare("SELECT 1 FROM marketplace_withdrawals
                                     WHERE channel = :ch AND withdrawal_ref = :r AND txn_kind_raw = :k LIMIT 1");
            $exists->execute([':ch' => $channel, ':r' => (string) $w['withdrawal_ref'],
                ':k' => (string) $w['txn_kind_raw']]);
            if ($exists->fetchColumn()) { $wdDuplicate++; continue; }
            $wdIns->execute([
                ':b' => $id, ':ch' => $channel, ':ref' => (string) $w['withdrawal_ref'],
                ':k' => (string) $w['txn_kind_raw'], ':cl' => (string) $w['withdrawal_class'],
                ':rd' => (string) ($w['request_date'] ?? ''), ':amt' => (int) $w['amount_minor'],
                ':st' => (string) $w['status_raw'], ':sd' => $w['success_date'],
                ':bank' => $w['bank_account'] !== '' ? (string) $w['bank_account'] : null,
                ':raw' => json_encode($w['raw'], JSON_UNESCAPED_UNICODE), ':at' => $now,
            ]);
            $wdInserted++;
        }

        $pdo->prepare(
            "UPDATE marketplace_finance_batches
                SET status = 'IMPORTED', confirmed_at = :at,
                    period_count = :pc, detail_count = :dc, matched_count = :mc,
                    unmatched_count = :uc, unknown_count = :unk, error_count = :ec,
                    duplicate_count = :dup, withdrawal_count = :wc, payload_json = :p
              WHERE id = :id"
        )->execute([
            ':at' => $now, ':pc' => count($payload['periods']),
            ':dc' => count($payload['details']), ':mc' => $counts['matched'],
            ':uc' => $counts['unmatched'], ':unk' => $counts['unknown'],
            ':ec' => $counts['unknown'], ':dup' => $counts['duplicate'] + $counts['duplicate_withdrawals'],
            ':wc' => count($payload['withdrawals']),
            ':p' => json_encode($payload, JSON_UNESCAPED_UNICODE), ':id' => $id,
        ]);

        return [
            'periods' => $periodsInserted, 'details' => $detailsInserted,
            'duplicates' => $detailsDuplicate + $wdDuplicate, 'withdrawals' => $wdInserted,
            'skipped_unknown' => $skippedUnknown,
            'number' => (string) $batch['number'],
        ];
    });

    audit_log('MARKETPLACE_FINANCE_IMPORTED', 'sales.' . ($channel === 'SHOPEE' ? 'shopee' : 'tiktok'),
        (string) $id, 'Konfirmasi impor laporan keuangan ' . $result['number'] . ': '
        . $result['periods'] . ' periode, ' . $result['details'] . ' transaksi detail, '
        . $result['withdrawals'] . ' baris penarikan, ' . $result['duplicates'] . ' duplikat dilewati, '
        . $result['skipped_unknown'] . ' baris belum dikenali dilewati. Tidak menyentuh stok/pesanan.');

    return $result;
}

// ---------------------------------------------------------------------------
// Pembacaan untuk UI & laporan
// ---------------------------------------------------------------------------

function mf_batch_list(string $channel, int $limit = 20, int $offset = 0): array
{
    return db_all(
        "SELECT * FROM marketplace_finance_batches WHERE channel = :ch
          ORDER BY id DESC LIMIT $limit OFFSET $offset", [':ch' => $channel]
    );
}

function mf_period_list(string $channel, ?int $limit = null): array
{
    $sql = "SELECT * FROM marketplace_finance_periods WHERE channel = :ch ORDER BY period_start DESC";
    if ($limit !== null) { $sql .= " LIMIT " . (int) $limit; }

    return db_all($sql, [':ch' => $channel]);
}

function mf_period_fees(int $periodId): array
{
    return db_all("SELECT * FROM marketplace_finance_period_fees WHERE period_id = :p
                    ORDER BY ABS(amount_minor) DESC, fee_label", [':p' => $periodId]);
}

function mf_detail_list(string $channel, ?int $periodId = null, ?int $batchId = null, int $limit = 100): array
{
    $where = ['channel = :ch'];
    $params = [':ch' => $channel];
    if ($periodId !== null) { $where[] = 'period_id = :p'; $params[':p'] = $periodId; }
    if ($batchId !== null) { $where[] = 'batch_id = :b'; $params[':b'] = $batchId; }
    $sql = "SELECT * FROM marketplace_finance_rows WHERE " . implode(' AND ', $where)
        . " ORDER BY COALESCE(pay_date, order_date) DESC, id DESC LIMIT " . (int) $limit;

    return db_all($sql, $params);
}

function mf_detail_row_fees(int $rowId): array
{
    return db_all("SELECT * FROM marketplace_finance_row_fees WHERE row_id = :r
                    ORDER BY ABS(amount_minor) DESC, fee_label", [':r' => $rowId]);
}

function mf_withdrawal_list(string $channel, ?int $limit = null): array
{
    $sql = "SELECT w.*, f.number AS tx_number, f.trx_date AS tx_date
              FROM marketplace_withdrawals w
              LEFT JOIN finance_transactions f ON f.id = w.finance_tx_id
             WHERE w.channel = :ch
             ORDER BY w.request_date DESC, w.id DESC";
    if ($limit !== null) { $sql .= " LIMIT " . (int) $limit; }

    return db_all($sql, [':ch' => $channel]);
}

function mf_withdrawal_find(int $id): ?array
{
    return db_one("SELECT * FROM marketplace_withdrawals WHERE id = :id", [':id' => $id]);
}

/**
 * Ringkasan keuangan TikTok/Shopee (tiga konsep dipisah).
 */
function mf_finance_summary(string $channel): array
{
    $p = db_one(
        "SELECT COUNT(*) AS periods,
                COALESCE(SUM(income_minor), 0) AS income,
                COALESCE(SUM(cost_minor), 0) AS cost,
                COALESCE(SUM(adjustment_minor), 0) AS adjustment,
                COALESCE(SUM(net_minor), 0) AS net,
                COALESCE(SUM(CASE WHEN recon_status <> 'MATCHED' THEN 1 ELSE 0 END), 0) AS diff_periods
           FROM marketplace_finance_periods WHERE channel = :ch", [':ch' => $channel]
    );
    $d = db_one(
        "SELECT COUNT(*) AS rows_total,
                COALESCE(SUM(CASE WHEN txn_class = 'ORDER' THEN 1 ELSE 0 END), 0) AS order_rows,
                COALESCE(SUM(CASE WHEN match_status = 'MATCHED' THEN 1 ELSE 0 END), 0) AS matched,
                COALESCE(SUM(CASE WHEN match_status = 'UNMATCHED' THEN 1 ELSE 0 END), 0) AS unmatched,
                COALESCE(SUM(CASE WHEN match_status = 'UNKNOWN_TYPE' THEN 1 ELSE 0 END), 0) AS unknown,
                COALESCE(SUM(CASE WHEN txn_class = 'ORDER' THEN income_minor ELSE 0 END), 0) AS order_income,
                COALESCE(SUM(CASE WHEN txn_class = 'ORDER' THEN net_minor ELSE 0 END), 0) AS order_net
           FROM marketplace_finance_rows WHERE channel = :ch", [':ch' => $channel]
    );
    $w = db_one(
        "SELECT COUNT(*) AS rows_total,
                COALESCE(SUM(CASE WHEN withdrawal_class = 'BANK_TRANSFER' AND amount_minor < 0 THEN -amount_minor ELSE 0 END), 0) AS bank_total,
                COALESCE(SUM(CASE WHEN withdrawal_class = 'BANK_TRANSFER' AND amount_minor < 0 AND finance_tx_id IS NOT NULL THEN -amount_minor ELSE 0 END), 0) AS bank_recorded,
                COALESCE(SUM(CASE WHEN withdrawal_class = 'BANK_TRANSFER' AND amount_minor < 0 AND finance_tx_id IS NULL THEN 1 ELSE 0 END), 0) AS bank_unrecorded
           FROM marketplace_withdrawals WHERE channel = :ch", [':ch' => $channel]
    );

    return [
        'periods' => (int) $p['periods'], 'income_minor' => (int) $p['income'],
        'cost_minor' => (int) $p['cost'], 'adjustment_minor' => (int) $p['adjustment'],
        'net_settlement_minor' => (int) $p['net'], 'diff_periods' => (int) $p['diff_periods'],
        'detail_rows' => (int) $d['rows_total'], 'order_rows' => (int) $d['order_rows'],
        'matched' => (int) $d['matched'], 'unmatched' => (int) $d['unmatched'],
        'unknown' => (int) $d['unknown'],
        'order_income_minor' => (int) $d['order_income'], 'order_net_minor' => (int) $d['order_net'],
        'withdrawal_rows' => (int) $w['rows_total'],
        'withdrawn_minor' => (int) $w['bank_total'],
        'withdrawn_recorded_minor' => (int) $w['bank_recorded'],
        'withdrawal_unrecorded' => (int) $w['bank_unrecorded'],
        'not_yet_withdrawn_minor' => (int) $p['net'] - (int) $w['bank_total'],
    ];
}

/** Rekap biaya per bucket & label (dari rincian periode). */
function mf_fee_summary(string $channel, ?string $periodStart = null, ?string $periodEnd = null): array
{
    $where = ['p.channel = :ch'];
    $params = [':ch' => $channel];
    if ($periodStart !== null && $periodEnd !== null) {
        $where[] = 'p.period_start >= :s AND p.period_end <= :e';
        $params[':s'] = $periodStart; $params[':e'] = $periodEnd;
    }
    $rows = db_all(
        "SELECT f.fee_bucket, f.fee_code, f.fee_label, SUM(f.amount_minor) AS amount_minor, COUNT(*) AS n
           FROM marketplace_finance_period_fees f
           JOIN marketplace_finance_periods p ON p.id = f.period_id
          WHERE " . implode(' AND ', $where) . "
          GROUP BY f.fee_bucket, f.fee_code, f.fee_label
          ORDER BY SUM(ABS(f.amount_minor)) DESC",
        $params
    );
    $byBucket = [];
    foreach ($rows as $r) {
        $b = (string) $r['fee_bucket'];
        $byBucket[$b] = ($byBucket[$b] ?? 0) + (int) $r['amount_minor'];
    }

    return ['rows' => $rows, 'by_bucket' => $byBucket];
}

function mf_bucket_labels(): array
{
    return [
        'ADMIN' => 'Komisi & biaya admin',
        'SERVICE' => 'Biaya layanan program',
        'AFFILIATE' => 'Komisi afiliasi',
        'PROMO' => 'Promosi & campaign',
        'TAX' => 'Pajak (PPh 22)',
        'LOGISTICS' => 'Ongkir & logistik',
        'OTHER' => 'Biaya lainnya',
    ];
}

// ---------------------------------------------------------------------------
// Pencatatan penarikan berhasil ke kas/bank (SATU arah; tidak menambah omzet)
// ---------------------------------------------------------------------------

/**
 * Catat penarikan bank (jenis "Bayaran", status berhasil) sebagai uang masuk ke
 * akun Kas/Bank: SATU transaksi finance bertipe SETTLEMENT (IN), sumber WITHDRAWAL.
 * Tidak menyentuh sales_orders / stock_ledger / settlement — tidak menambah omzet.
 *
 * @return array{posted:bool,tx_id:int,tx_number:string,amount_minor:int,skipped:?string}
 */
function mf_post_withdrawal_to_cash(int $withdrawalId, int $accountId): array
{
    $w = mf_withdrawal_find($withdrawalId);
    if (!$w) {
        throw new MarketplaceFinanceException('Baris penarikan tidak ditemukan.');
    }
    if ((string) $w['withdrawal_class'] !== 'BANK_TRANSFER') {
        throw new MarketplaceFinanceException('Hanya penarikan bank (jenis "Bayaran") yang dapat dicatat ke kas/bank.');
    }
    if ((int) $w['amount_minor'] >= 0) {
        throw new MarketplaceFinanceException('Nominal penarikan tidak valid (harus negatif / uang keluar dari saldo marketplace).');
    }
    if (!mf_withdrawal_is_success($w)) {
        throw new MarketplaceFinanceException('Penarikan berstatus "' . $w['status_raw'] . '" belum berhasil — belum boleh dicatat ke kas/bank.');
    }
    if ($w['finance_tx_id'] !== null) {
        $tx = db_one("SELECT id, number FROM finance_transactions WHERE id = :id", [':id' => (int) $w['finance_tx_id']]);

        return ['posted' => false, 'tx_id' => (int) ($tx['id'] ?? 0), 'tx_number' => (string) ($tx['number'] ?? ''),
            'amount_minor' => (int) $w['amount_minor'], 'skipped' => 'Penarikan ini sudah dicatat ke kas/bank.'];
    }
    $account = $accountId > 0 ? finance_account_find($accountId) : null;
    if (!$account) {
        throw new MarketplaceFinanceException('Akun kas/bank tujuan wajib dipilih.');
    }
    if ((string) $account['status'] !== 'ACTIVE') {
        throw new MarketplaceFinanceException('Akun "' . $account['name'] . '" tidak aktif.');
    }
    $amount = -(int) $w['amount_minor'];
    $date = $w['success_date'] ?: $w['request_date'];
    if (production_date((string) $date) === null) {
        $date = hpp_today();
    }
    $channelLabel = marketplace_channel_label((string) $w['channel']);
    $actor = current_user();

    $result = db_transaction(function (PDO $pdo) use ($withdrawalId, $w, $amount, $date, $accountId, $channelLabel, $actor): array {
        $chk = $pdo->prepare("SELECT finance_tx_id FROM marketplace_withdrawals WHERE id = :id");
        $chk->execute([':id' => $withdrawalId]);
        $existingTx = $chk->fetchColumn();
        if ($existingTx !== false && $existingTx !== null) {
            throw new MarketplaceFinanceException('Penarikan ini sudah dicatat ke kas.');
        }
        $tx = finance_post_transaction($pdo, [
            'trx_date' => (string) $date,
            'type' => 'SETTLEMENT',
            'amount_minor' => $amount,
            'account_id' => $accountId,
            'party_name' => $channelLabel,
            'source_type' => 'WITHDRAWAL',
            'source_id' => $withdrawalId,
            'dedupe_key' => 'WDT-' . $withdrawalId,
            'reference' => (string) $w['withdrawal_ref'],
            'note' => 'Penarikan dana ' . $channelLabel . ' ' . $w['withdrawal_ref'] . ' → ' . $accountId,
            'actor' => $actor,
        ]);
        $pdo->prepare("UPDATE marketplace_withdrawals
                          SET finance_tx_id = :tx, recorded_at = :at, recorded_by = :by
                        WHERE id = :id AND finance_tx_id IS NULL")
            ->execute([':tx' => $tx['id'], ':at' => now(), ':by' => $actor['id'] ?? null, ':id' => $withdrawalId]);

        return ['tx_id' => (int) $tx['id'], 'tx_number' => (string) $tx['number']];
    });

    audit_log('MARKETPLACE_WITHDRAWAL_POSTED', 'finance.cash', (string) $withdrawalId,
        'Penarikan ' . $channelLabel . ' ' . $w['withdrawal_ref'] . ' ' . fmt_minor($amount)
        . ' dicatat ke kas/bank (' . $result['tx_number'] . ') — bukan omzet penjualan.');

    return ['posted' => true, 'tx_id' => $result['tx_id'], 'tx_number' => $result['tx_number'],
        'amount_minor' => $amount, 'skipped' => null];
}

/** Sisa penyelesaian yang belum ditarik per periode (alokasi FIFO penarikan bank). */
function mf_period_withdrawal_allocation(string $channel): array
{
    $periods = db_all("SELECT id, period_start, period_end, net_minor FROM marketplace_finance_periods
                        WHERE channel = :ch ORDER BY period_start, period_end, id", [':ch' => $channel]);
    $withdrawals = db_all("SELECT id, withdrawal_ref, request_date, amount_minor FROM marketplace_withdrawals
                            WHERE channel = :ch AND withdrawal_class = 'BANK_TRANSFER' AND amount_minor < 0
                            ORDER BY request_date, id", [':ch' => $channel]);

    $remaining = [];
    foreach ($periods as $i => $p) { $remaining[$i] = max(0, (int) $p['net_minor']); }
    $alloc = array_fill(0, count($periods), 0);
    $cashToBank = 0;
    foreach ($withdrawals as $w) {
        $left = -(int) $w['amount_minor'];
        $cashToBank += $left;
        foreach ($periods as $i => $p) {
            if ($left <= 0) { break; }
            $take = min($left, $remaining[$i]);
            if ($take > 0) { $remaining[$i] -= $take; $alloc[$i] += $take; $left -= $take; }
        }
    }
    $over = $cashToBank - array_sum(array_map(static fn(array $p): int => (int) $p['net_minor'], $periods));

    return ['allocated' => $alloc, 'remaining' => $remaining, 'withdrawn_total' => $cashToBank,
        'over_allocated' => $over];
}

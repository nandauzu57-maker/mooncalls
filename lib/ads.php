<?php
/**
 * MOONCALLS NEXT — ADVERTISING (S12, schema v12).
 *
 * Impor laporan iklan Shopee Ads & TikTok Shop Ads sebagai ALAT ANALISIS &
 * REKONSILIASI. Aturan yang tidak boleh dilanggar:
 *
 *  1. Impor TIDAK PERNAH membuat pengeluaran/transaksi keuangan. Biaya iklan
 *     tetap dicatat manual di S10 (Pengeluaran). Ini menjaga "jangan mencatat
 *     biaya dua kali" secara konstruksi — hanya ada satu jalan menuju kas.
 *  2. Penjualan teratribusi TIDAK PERNAH ditambahkan ke `sales_orders`.
 *  3. Alur wajib: unggah → baca → pemetaan kolom → validasi → pratinjau →
 *     konfirmasi → simpan.
 *  4. Baris yang biayanya sudah tercatat di Pengeluaran dicocokkan
 *     (MATCHED_EXPENSE) agar pengguna melihat mana yang belum dicatat —
 *     pencocokan tidak menulis apa pun.
 *  5. Duplikasi dideteksi dari identitas data (platform + jenis + tanggal +
 *     campaign + biaya), bukan dari nama file.
 */
declare(strict_types=1);

class AdsException extends RuntimeException
{
}

// --- Platform & jenis laporan --------------------------------------------

function ads_platforms(): array
{
    return [
        'SHOPEE' => ['label' => 'Shopee Ads', 'channel' => 'SHOPEE', 'tone' => 'warn'],
        'TIKTOK' => ['label' => 'TikTok Shop Ads', 'channel' => 'TIKTOKSHOP', 'tone' => 'info'],
    ];
}

function ads_report_kinds(): array
{
    return [
        'PERFORMANCE' => [
            'label' => 'Laporan Performa Iklan',
            'hint' => 'Impresi, klik, pesanan & penjualan teratribusi. Hanya untuk analisis.',
        ],
        'COST' => [
            'label' => 'Laporan Biaya Iklan',
            'hint' => 'Biaya iklan aktual per campaign/tanggal — dibandingkan dengan Pengeluaran.',
        ],
    ];
}

function ads_platform_label(?string $platform): string
{
    $map = ads_platforms();

    return $map[(string) $platform]['label'] ?? (string) $platform;
}

function ads_platform_tone(?string $platform): string
{
    $map = ads_platforms();

    return $map[(string) $platform]['tone'] ?? 'muted';
}

function ads_channel_for(?string $platform): string
{
    $map = ads_platforms();

    return $map[(string) $platform]['channel'] ?? '';
}

function ads_platform_valid(?string $platform): bool
{
    return isset(ads_platforms()[(string) $platform]);
}

function ads_kind_valid(?string $kind): bool
{
    return isset(ads_report_kinds()[(string) $kind]);
}

function ads_kind_label(?string $kind): string
{
    $map = ads_report_kinds();

    return $map[(string) $kind]['label'] ?? (string) $kind;
}

// --- Definisi kolom -------------------------------------------------------

function ads_fields(string $kind): array
{
    $date = ['tanggal', 'date', 'hari', 'day', 'tanggal laporan', 'report date', 'stat date',
        'waktu', 'periode', 'tanggal data', 'tanggal biaya', 'billing date'];
    $campaign = ['nama campaign', 'campaign', 'campaign name', 'nama kampanye', 'kampanye',
        'nama iklan', 'ad name', 'nama grup iklan', 'ad group', 'adgroup name', 'campaign nama',
        'nama kampanye iklan'];

    $spend = ['label' => 'Biaya iklan', 'type' => 'money', 'aliases' => [
        'biaya', 'spend', 'cost', 'ad spend', 'biaya iklan', 'pengeluaran', 'biaya total',
        'total biaya', 'amount spent', 'expense', 'biaya aktual']];

    $common = [
        'report_date' => ['label' => 'Tanggal', 'type' => 'date', 'aliases' => $date],
        'campaign_name' => ['label' => 'Campaign', 'type' => 'text', 'aliases' => $campaign],
    ];

    if ($kind === 'COST') {
        // Laporan biaya WAJIB punya kolom biaya.
        return $common + ['spend' => ['required' => true] + $spend];
    }

    // Laporan performa: kolom biaya OPSIONAL (banyak ekspor performa tidak memuatnya).
    return $common + ['spend' => $spend] + [
        'product_name' => ['label' => 'Produk', 'type' => 'text',
            'aliases' => ['nama produk', 'product name', 'produk', 'product', 'judul produk']],
        'sku' => ['label' => 'SKU', 'type' => 'text',
            'aliases' => ['sku', 'seller sku', 'kode produk', 'product id', 'item id', 'sku produk']],
        'impressions' => ['label' => 'Impresi', 'type' => 'int',
            'aliases' => ['impresi', 'impression', 'impressions', 'tayangan', 'views', 'penayangan']],
        'clicks' => ['label' => 'Klik', 'type' => 'int',
            'aliases' => ['klik', 'click', 'clicks', 'jumlah klik']],
        'attributed_orders' => ['label' => 'Pesanan teratribusi', 'type' => 'int',
            'aliases' => ['pesanan', 'orders', 'konversi', 'conversion', 'pesanan langsung',
                'direct orders', 'jumlah pesanan', 'order', 'conversions']],
        'attributed_units' => ['label' => 'Unit terjual', 'type' => 'int',
            'aliases' => ['unit', 'units', 'produk terjual', 'item terjual', 'qty',
                'quantity sold', 'jumlah produk terjual']],
        'attributed_sales' => ['label' => 'Penjualan teratribusi', 'type' => 'money',
            'aliases' => ['penjualan', 'sales', 'gmv', 'omzet', 'revenue', 'penjualan langsung',
                'direct sales', 'nilai penjualan', 'total penjualan', 'attributed sales']],
    ];
}

function ads_normalize_header(string $header): string
{
    $header = mb_strtolower(trim($header));
    $header = str_replace(["\xC2\xA0", '_'], ' ', $header);
    $header = preg_replace('/[^\p{L}\p{N} ]+/u', ' ', $header) ?? $header;

    return trim(preg_replace('/\s+/', ' ', $header) ?? $header);
}

/**
 * Petakan judul kolom ke field internal.
 *
 * @return array{map:array<string,?string>,missing:array<int,string>,ok:bool,error:?string}
 */
function ads_map_headers(array $headers, string $kind): array
{
    if (!ads_kind_valid($kind)) {
        return ['map' => [], 'missing' => [], 'ok' => false, 'error' => 'Jenis laporan tidak dikenal.'];
    }

    $fields = ads_fields($kind);
    $normalized = [];
    foreach ($headers as $header) {
        $normalized[(string) $header] = ads_normalize_header((string) $header);
    }

    $map = [];
    $used = [];
    foreach ($fields as $field => $def) {
        $best = null;
        $bestScore = 0;
        foreach ($normalized as $original => $norm) {
            if ($norm === '' || isset($used[$original])) {
                continue;
            }
            foreach ($def['aliases'] as $alias) {
                $aliasNorm = ads_normalize_header($alias);
                if ($aliasNorm === '') {
                    continue;
                }
                $score = 0;
                if ($norm === $aliasNorm) {
                    $score = 100;
                } elseif (str_starts_with($norm, $aliasNorm)) {
                    $score = 78;
                } elseif (str_contains($norm, $aliasNorm)) {
                    $score = 62;
                } elseif (str_contains($aliasNorm, $norm) && mb_strlen($norm) >= 4) {
                    $score = 54;
                }
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $best = $original;
                }
            }
        }
        $map[$field] = $best;
        if ($best !== null) {
            $used[$best] = true;
        }
    }

    $missing = [];
    foreach ($fields as $field => $def) {
        if (!empty($def['required']) && $map[$field] === null) {
            $missing[] = (string) $def['label'];
        }
    }

    return ['map' => $map, 'missing' => $missing, 'ok' => $missing === [],
        'error' => $missing === [] ? null : 'Kolom wajib belum terpetakan: ' . implode(', ', $missing) . '.'];
}

function ads_field_value(array $row, array $map, string $field): string
{
    $header = $map[$field] ?? null;
    if ($header === null || !array_key_exists($header, $row)) {
        return '';
    }

    return trim((string) $row[$header]);
}

// --- Parser nilai ---------------------------------------------------------

function ads_parse_int(?string $raw): ?int
{
    $raw = trim((string) $raw);
    if ($raw === '') {
        return null;
    }
    $raw = str_replace([' ', "\xC2\xA0", '%'], '', $raw);
    $raw = str_replace(',', '.', $raw);
    if (!preg_match('/^-?[0-9]+(\.[0-9]+)?$/', $raw)) {
        return null;
    }

    return (int) round((float) $raw);
}

function ads_parse_money(?string $raw, bool $allowEmpty = true): ?int
{
    $raw = trim((string) $raw);
    if ($raw === '') {
        return $allowEmpty ? 0 : null;
    }
    $parsed = money_minor_parse($raw, $allowEmpty);

    return $parsed['ok'] ? (int) $parsed['minor'] : null;
}

function ads_parse_number(?string $raw): ?float
{
    $raw = trim((string) $raw);
    if ($raw === '') {
        return null;
    }
    $raw = str_replace([' ', "\xC2\xA0", '%'], '', $raw);
    $raw = str_replace(',', '.', $raw);
    if (!preg_match('/^-?[0-9]+(\.[0-9]+)?$/', $raw)) {
        return null;
    }

    return (float) $raw;
}

function ads_parse_date(?string $raw): ?string
{
    return marketplace_parse_date((string) $raw);
}

/**
 * Kunci identitas produk untuk deteksi duplikasi: kosong bila SKU & nama
 * produk sama-sama kosong (tipe laporan COST biasanya tidak punya kolom produk).
 */
function ads_product_key(?string $sku, ?string $product): string
{
    $sku = trim((string) $sku);
    $product = trim((string) $product);
    if ($sku === '' && $product === '') {
        return '';
    }

    return ads_key($sku . '|' . $product);
}

function ads_key(?string $value): string
{
    $value = mb_strtolower(trim((string) $value));
    $value = preg_replace('/\s+/', ' ', $value) ?? $value;

    return $value === '' ? '' : mb_substr($value, 0, 120);
}

// --- Baca file ------------------------------------------------------------

function ads_read_upload(array $file): array
{
    $empty = ['ok' => false, 'error' => null, 'headers' => [], 'rows' => [], 'name' => '',
        'size' => 0, 'sha256' => '', 'type' => '', 'warnings' => []];

    if (!isset($file['tmp_name']) || !is_string($file['tmp_name'])) {
        return array_merge($empty, ['error' => 'Tidak ada file yang diunggah.']);
    }
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $messages = [
            UPLOAD_ERR_INI_SIZE => 'Ukuran file melebihi batas server.',
            UPLOAD_ERR_FORM_SIZE => 'Ukuran file melebihi batas formulir.',
            UPLOAD_ERR_PARTIAL => 'File hanya terunggah sebagian. Coba lagi.',
            UPLOAD_ERR_NO_FILE => 'Tidak ada file yang diunggah.',
            UPLOAD_ERR_NO_TMP_DIR => 'Folder sementara server tidak tersedia.',
            UPLOAD_ERR_CANT_WRITE => 'Server gagal menulis file sementara.',
        ];

        return array_merge($empty, ['error' => $messages[(int) $file['error']] ?? 'Berkas gagal diunggah.']);
    }
    if (!is_uploaded_file((string) $file['tmp_name'])) {
        return array_merge($empty, ['error' => 'Berkas unggahan tidak sah.']);
    }

    return ads_read_file((string) $file['tmp_name'], (string) ($file['name'] ?? 'file'));
}

/**
 * Baca file laporan iklan dari path (dipakai unggahan & pengujian).
 * Memakai pembaca spreadsheet yang sudah ada (CSV/XLSX, tanpa ekstensi tambahan).
 */
function ads_read_file(string $path, string $originalName = ''): array
{
    $empty = ['ok' => false, 'error' => null, 'headers' => [], 'rows' => [], 'name' => '',
        'size' => 0, 'sha256' => '', 'type' => '', 'warnings' => []];

    $name = sheet_safe_filename($originalName !== '' ? $originalName : basename($path));
    $detected = sheet_detect_type($path, $name);
    if (!$detected['ok']) {
        return array_merge($empty, ['error' => (string) $detected['error']]);
    }

    $read = sheet_read($path, (string) $detected['type']);
    if (!($read['ok'] ?? false)) {
        return array_merge($empty, ['error' => (string) ($read['error'] ?? 'File tidak dapat dibaca.')]);
    }
    if (!$read['rows']) {
        return array_merge($empty, ['error' => 'File tidak memuat baris data.']);
    }

    return [
        'ok' => true, 'error' => null,
        'headers' => $read['headers'], 'rows' => $read['rows'],
        'name' => $name,
        'size' => (int) (@filesize($path) ?: 0),
        'sha256' => (string) @hash_file('sha256', $path),
        'type' => (string) $detected['type'],
        'warnings' => $read['warnings'] ?? [],
    ];
}

// --- Batch ----------------------------------------------------------------

function ads_next_number(PDO $pdo): string
{
    $stored = $pdo->prepare("SELECT value FROM meta WHERE key = 'ads_batch_seq'");
    $stored->execute();
    $next = (int) ($stored->fetchColumn() ?: 0) + 1;
    $pdo->prepare("INSERT INTO meta (key, value) VALUES ('ads_batch_seq', :v)
                   ON CONFLICT(key) DO UPDATE SET value = excluded.value")
        ->execute([':v' => (string) $next]);

    return 'ADS-' . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
}

function ads_batch_find(int $id): ?array
{
    return db_one(
        "SELECT b.*, u.name AS created_by_name
           FROM ads_import_batches b
           LEFT JOIN users u ON u.id = b.created_by
          WHERE b.id = :id",
        [':id' => $id]
    );
}

function ads_batch_rows(int $batchId): array
{
    return db_all("SELECT * FROM ads_import_rows WHERE batch_id = :id ORDER BY row_no, id",
        [':id' => $batchId]);
}

function ads_batch_list(array $filters = [], int $limit = 20, int $offset = 0): array
{
    $where = ['1 = 1'];
    $params = [];
    if (ads_platform_valid($filters['platform'] ?? null)) {
        $where[] = 'b.platform = :pf';
        $params[':pf'] = (string) $filters['platform'];
    }
    if (ads_kind_valid($filters['kind'] ?? null)) {
        $where[] = 'b.report_kind = :kind';
        $params[':kind'] = (string) $filters['kind'];
    }

    $limit = max(1, min(100, $limit));
    $offset = max(0, $offset);

    return db_all(
        "SELECT b.*, u.name AS created_by_name
           FROM ads_import_batches b
           LEFT JOIN users u ON u.id = b.created_by
          WHERE " . implode(' AND ', $where) . "
          ORDER BY b.created_at DESC, b.id DESC
          LIMIT $limit OFFSET $offset",
        $params
    );
}

function ads_batch_count(array $filters = []): int
{
    $where = ['1 = 1'];
    $params = [];
    if (ads_platform_valid($filters['platform'] ?? null)) {
        $where[] = 'platform = :pf';
        $params[':pf'] = (string) $filters['platform'];
    }
    if (ads_kind_valid($filters['kind'] ?? null)) {
        $where[] = 'report_kind = :kind';
        $params[':kind'] = (string) $filters['kind'];
    }

    return (int) db_value("SELECT COUNT(*) FROM ads_import_batches WHERE " . implode(' AND ', $where), $params);
}

/**
 * Simpan hasil pembacaan file sebagai batch STAGING (belum menjadi laporan).
 *
 * @return array{id:int,number:string,warnings:array<int,string>}
 */
function ads_batch_create(string $platform, string $kind, array $read, array $map = [], array $opts = []): array
{
    if (!ads_platform_valid($platform)) {
        throw new AdsException('Platform iklan tidak dikenal.');
    }
    if (!ads_kind_valid($kind)) {
        throw new AdsException('Jenis laporan iklan tidak dikenal.');
    }
    if (!($read['ok'] ?? false)) {
        throw new AdsException((string) ($read['error'] ?? 'File tidak dapat dibaca.'));
    }

    $auto = ads_map_headers($read['headers'], $kind);
    $finalMap = [];
    foreach (ads_fields($kind) as $field => $def) {
        $chosen = trim((string) ($map[$field] ?? ''));
        $finalMap[$field] = ($chosen !== '' && in_array($chosen, $read['headers'], true))
            ? $chosen : ($auto['map'][$field] ?? null);
    }

    $periodStart = production_date((string) ($opts['period_start'] ?? ''));
    $periodEnd = production_date((string) ($opts['period_end'] ?? ''));
    $note = trim((string) ($opts['note'] ?? ''));
    $actor = current_user();
    $now = now();

    $warnings = [];
    if ((string) ($read['sha256'] ?? '') !== '') {
        $previous = db_one(
            "SELECT number, created_at FROM ads_import_batches
              WHERE platform = :pf AND report_kind = :kind AND file_sha256 = :sha
                AND status = 'IMPORTED' ORDER BY id DESC LIMIT 1",
            [':pf' => $platform, ':kind' => $kind, ':sha' => (string) $read['sha256']]
        );
        if ($previous) {
            $warnings[] = 'File identik pernah diimpor sebagai ' . $previous['number']
                . ' (' . fmt_datetime((string) $previous['created_at'])
                . '). Periksa apakah perlu diimpor lagi.';
        }
    }

    $batchId = db_transaction(function (PDO $pdo) use (
        $platform, $kind, $read, $finalMap, $periodStart, $periodEnd, $note, $actor, $now
    ): int {
        $number = ads_next_number($pdo);

        $pdo->prepare(
            "INSERT INTO ads_import_batches
                (number, platform, report_kind, file_name, file_sha256, file_size,
                 headers_json, column_map_json, period_start, period_end, row_count,
                 status, note, created_by, created_at)
             VALUES (:number, :pf, :kind, :name, :sha, :size, :headers, :map,
                     :pstart, :pend, :rows, 'STAGING', :note, :by, :at)"
        )->execute([
            ':number' => $number, ':pf' => $platform, ':kind' => $kind,
            ':name' => (string) $read['name'], ':sha' => (string) ($read['sha256'] ?? '') ?: null,
            ':size' => (int) ($read['size'] ?? 0),
            ':headers' => json_encode(array_values($read['headers']), JSON_UNESCAPED_UNICODE),
            ':map' => json_encode($finalMap, JSON_UNESCAPED_UNICODE),
            ':pstart' => $periodStart, ':pend' => $periodEnd,
            ':rows' => count($read['rows']), ':note' => $note !== '' ? $note : null,
            ':by' => $actor['id'] ?? null, ':at' => $now,
        ]);
        $id = (int) $pdo->lastInsertId();

        $insert = $pdo->prepare(
            "INSERT INTO ads_import_rows (batch_id, row_no, raw_json, created_at)
             VALUES (:batch, :row, :raw, :at)"
        );
        $rowNo = 0;
        foreach ($read['rows'] as $row) {
            $rowNo++;
            $insert->execute([':batch' => $id, ':row' => $rowNo,
                ':raw' => json_encode($row, JSON_UNESCAPED_UNICODE), ':at' => $now]);
        }

        return $id;
    });

    audit_log('ADS_IMPORT_STARTED', 'reports.ads', (string) $batchId,
        'Membaca file ' . ads_kind_label($kind) . ' ' . ads_platform_label($platform) . ' "'
        . $read['name'] . '": ' . count($read['rows']) . ' baris');

    return [
        'id' => $batchId,
        'number' => (string) db_value("SELECT number FROM ads_import_batches WHERE id = :i", [':i' => $batchId]),
        'warnings' => $warnings,
    ];
}

/** Ubah pemetaan kolom lalu validasi ulang. */
function ads_batch_remap(int $batchId, array $map): array
{
    $batch = ads_batch_find($batchId);
    if (!$batch) {
        throw new AdsException('Batch impor iklan tidak ditemukan.');
    }
    if (!in_array((string) $batch['status'], ['STAGING', 'VALIDATED'], true)) {
        throw new AdsException('Batch ini sudah dikonfirmasi — pemetaan tidak bisa diubah.');
    }

    $headers = json_decode((string) $batch['headers_json'], true) ?: [];
    $current = json_decode((string) $batch['column_map_json'], true) ?: [];
    $final = [];
    foreach (ads_fields((string) $batch['report_kind']) as $field => $def) {
        if (!array_key_exists($field, $map)) {
            $final[$field] = $current[$field] ?? null;
            continue;
        }
        $chosen = trim((string) $map[$field]);
        $final[$field] = ($chosen !== '' && in_array($chosen, $headers, true)) ? $chosen : null;
    }

    db_exec("UPDATE ads_import_batches SET column_map_json = :m WHERE id = :id",
        [':m' => json_encode($final, JSON_UNESCAPED_UNICODE), ':id' => $batchId]);

    return ads_batch_validate($batchId);
}

/** Tandai baris pengeluaran Marketing yang sudah tercatat (untuk pencocokan). */
function ads_marketing_expenses(string $from, string $to): array
{
    $rows = db_all(
        "SELECT e.id, e.number, e.expense_date, e.description, e.amount_minor,
                e.party_name, e.subcategory_id,
                COALESCE(sc.name, c.name, '—') AS category_label
           FROM finance_expenses e
           LEFT JOIN finance_categories c ON c.id = e.category_id
           LEFT JOIN finance_categories sc ON sc.id = e.subcategory_id
          WHERE e.status = 'POSTED'
            AND e.expense_date >= :from AND e.expense_date <= :to
            AND (c.code = 'MARKETING' OR c.parent_id = (SELECT id FROM finance_categories WHERE code = 'MARKETING')
                 OR sc.code LIKE 'MKT_%')
          ORDER BY e.expense_date, e.id",
        [':from' => $from, ':to' => $to]
    );

    return $rows;
}

/**
 * Validasi seluruh baris batch; menulis kolom turunan + status baris.
 *
 * @return array{ok:bool,counts:array<string,int>,error:?string}
 */
function ads_batch_validate(int $batchId): array
{
    $batch = ads_batch_find($batchId);
    if (!$batch) {
        throw new AdsException('Batch impor iklan tidak ditemukan.');
    }
    if (!in_array((string) $batch['status'], ['STAGING', 'VALIDATED'], true)) {
        throw new AdsException('Batch ini sudah dikonfirmasi.');
    }

    $kind = (string) $batch['report_kind'];
    $platform = (string) $batch['platform'];
    $map = json_decode((string) $batch['column_map_json'], true) ?: [];
    $headers = json_decode((string) $batch['headers_json'], true) ?: [];

    $missing = [];
    foreach (ads_fields($kind) as $field => $def) {
        if (!empty($def['required'])
            && (($map[$field] ?? null) === null || !in_array($map[$field], $headers, true))) {
            $missing[] = (string) $def['label'];
        }
    }

    $rows = ads_batch_rows($batchId);
    $counts = ['row_count' => count($rows), 'valid_count' => 0, 'warning_count' => 0,
        'error_count' => 0, 'duplicate_count' => 0, 'matched_count' => 0,
        'spend_minor' => 0, 'attributed_sales_minor' => 0, 'impressions' => 0, 'clicks' => 0,
        'attributed_orders' => 0, 'attributed_units' => 0,
        'period_start' => null, 'period_end' => null];

    if ($missing) {
        db_exec("UPDATE ads_import_batches SET status = 'STAGING', validated_at = NULL WHERE id = :id",
            [':id' => $batchId]);

        return ['ok' => false, 'counts' => $counts,
            'error' => 'Kolom wajib belum terpetakan: ' . implode(', ', $missing) . '.'];
    }

    // Pengeluaran Marketing yang tersedia untuk pencocokan (dipakai sekali per baris).
    $expenses = $kind === 'COST'
        ? ads_marketing_expenses('2000-01-01', '2999-12-31')
        : [];
    $usedExpenses = [];

    db_transaction(function (PDO $pdo) use (
        $batchId, $platform, $kind, $map, $rows, $expenses, &$usedExpenses, &$counts
    ): void {
        $update = $pdo->prepare(
            "UPDATE ads_import_rows
                SET report_date = :date, campaign_name = :campaign, campaign_key = :campaign_key,
                    product_name = :product, sku = :sku, product_key = :product_key,
                    impressions = :impressions, clicks = :clicks,
                    attributed_orders = :aorders, attributed_units = :aunits,
                    attributed_sales_minor = :asales, spend_minor = :spend, roas = :roas,
                    validation_status = :vstatus, match_status = :mstatus,
                    matched_expense_id = :expense, message = :message
              WHERE id = :id"
        );

        foreach ($rows as $row) {
            $raw = json_decode((string) $row['raw_json'], true);
            if (!is_array($raw)) {
                $raw = [];
            }

            $dateRaw = ads_field_value($raw, $map, 'report_date');
            $campaign = ads_field_value($raw, $map, 'campaign_name');
            $spendRaw = ads_field_value($raw, $map, 'spend');
            $product = ads_field_value($raw, $map, 'product_name');
            $sku = ads_field_value($raw, $map, 'sku');

            $date = ads_parse_date($dateRaw);
            $spend = ads_parse_money($spendRaw, true);
            $impressions = ads_parse_int(ads_field_value($raw, $map, 'impressions'));
            $clicks = ads_parse_int(ads_field_value($raw, $map, 'clicks'));
            $aOrders = ads_parse_int(ads_field_value($raw, $map, 'attributed_orders'));
            $aUnits = ads_parse_int(ads_field_value($raw, $map, 'attributed_units'));
            $aSales = ads_parse_money(ads_field_value($raw, $map, 'attributed_sales'), true);

            // Baris kosong: seluruh kolom penting kosong.
            if ($date === null && $campaign === '' && $spendRaw === '' && $product === '' && $sku === '') {
                $update->execute([
                    ':date' => null, ':campaign' => null, ':campaign_key' => null,
                    ':product' => null, ':sku' => null, ':product_key' => null,
                    ':impressions' => null, ':clicks' => null, ':aorders' => null, ':aunits' => null,
                    ':asales' => null, ':spend' => null, ':roas' => null,
                    ':vstatus' => 'SKIPPED', ':mstatus' => 'SKIPPED', ':expense' => null,
                    ':message' => 'Baris kosong.', ':id' => (int) $row['id'],
                ]);
                continue;
            }

            $errors = [];
            if ($date === null) {
                $errors[] = 'tanggal tidak dikenali';
            }
            if ($spend === null) {
                $errors[] = 'biaya tidak valid';
            }

            $vStatus = 'VALID';
            $mStatus = 'NEW';
            $matchedExpense = null;
            $messages = [];
            $roas = null;

            if ($errors) {
                $vStatus = 'ERROR';
                $messages[] = implode('; ', $errors) . '.';
            } else {
                if ($spend === 0) {
                    $vStatus = 'WARNING';
                    $messages[] = 'Biaya 0 — periksa apakah campaign benar-benar tanpa biaya.';
                }
                if ($campaign === '') {
                    $vStatus = 'WARNING';
                    $messages[] = 'Nama campaign kosong.';
                }
                if ($aSales !== null && $spend > 0) {
                    $roas = round(($aSales / 100) / ($spend / 100), 2);
                }

                // Duplikasi identitas data (bukan nama file).
                $dupe = db_one(
                    // CAST wajib: PDO mengikat parameter sebagai TEXT, sehingga
                    // perbandingan ekspresi (tanpa affinity kolom) tidak pernah cocok.
                    "SELECT r.id, b.number FROM ads_import_rows r
                       JOIN ads_import_batches b ON b.id = r.batch_id
                      WHERE b.platform = :pf AND b.report_kind = :kind AND b.status = 'IMPORTED'
                        AND CAST(r.batch_id AS INTEGER) <> CAST(:batch AS INTEGER)
                        AND r.report_date = :date
                        AND COALESCE(r.campaign_key, '') = :campaign
                        AND CAST(COALESCE(r.spend_minor, 0) AS INTEGER) = CAST(:spend AS INTEGER)
                        AND COALESCE(r.product_key, '') = :product
                      LIMIT 1",
                    [':pf' => $platform, ':kind' => $kind, ':batch' => $batchId,
                        ':date' => $date, ':campaign' => ads_key($campaign),
                        ':spend' => $spend, ':product' => ads_product_key($sku, $product)]
                );
                if ($dupe) {
                    $vStatus = 'DUPLICATE';
                    $mStatus = 'DUPLICATE';
                    $messages[] = 'Sudah diimpor pada ' . $dupe['number'] . '.';
                }

                // Pencocokan biaya dengan pengeluaran S10 (Marketing) — hanya COST.
                if ($kind === 'COST' && $spend > 0 && $vStatus !== 'DUPLICATE') {
                    foreach ($expenses as $expense) {
                        $key = (int) $expense['id'];
                        if (isset($usedExpenses[$key])) {
                            continue;
                        }
                        if ((string) $expense['expense_date'] === $date
                            && (int) $expense['amount_minor'] === $spend) {
                            $usedExpenses[$key] = true;
                            $mStatus = 'MATCHED_EXPENSE';
                            $matchedExpense = $key;
                            $messages[] = 'Cocok dengan pengeluaran ' . $expense['number'] . '.';
                            break;
                        }
                    }
                    if ($mStatus === 'NEW') {
                        $mStatus = 'UNMATCHED';
                        $messages[] = 'Belum ada pengeluaran dengan nominal & tanggal sama — '
                            . 'catat manual di Pengeluaran.';
                    }
                }
            }

            $update->execute([
                ':date' => $date, ':campaign' => $campaign !== '' ? $campaign : null,
                ':campaign_key' => ads_key($campaign) ?: null,
                ':product' => $product !== '' ? $product : null,
                ':sku' => $sku !== '' ? $sku : null,
                ':product_key' => ads_product_key($sku, $product) ?: null,
                ':impressions' => $impressions, ':clicks' => $clicks,
                ':aorders' => $aOrders, ':aunits' => $aUnits, ':asales' => $aSales,
                ':spend' => $spend, ':roas' => $roas,
                ':vstatus' => $vStatus, ':mstatus' => $mStatus, ':expense' => $matchedExpense,
                ':message' => $messages ? implode(' ', $messages) : null,
                ':id' => (int) $row['id'],
            ]);

            if ($vStatus === 'DUPLICATE') {
                $counts['duplicate_count']++;
            } elseif ($vStatus === 'ERROR') {
                $counts['error_count']++;
            } else {
                if ($vStatus === 'WARNING') {
                    $counts['warning_count']++;
                }
                $counts['valid_count']++;
                $counts['spend_minor'] += (int) $spend;
                $counts['attributed_sales_minor'] += (int) ($aSales ?? 0);
                $counts['impressions'] += (int) ($impressions ?? 0);
                $counts['clicks'] += (int) ($clicks ?? 0);
                $counts['attributed_orders'] += (int) ($aOrders ?? 0);
                $counts['attributed_units'] += (int) ($aUnits ?? 0);
                if ($mStatus === 'MATCHED_EXPENSE') {
                    $counts['matched_count']++;
                }
                if ($counts['period_start'] === null || ($date !== null && $date < $counts['period_start'])) {
                    $counts['period_start'] = $date;
                }
                if ($counts['period_end'] === null || ($date !== null && $date > $counts['period_end'])) {
                    $counts['period_end'] = $date;
                }
            }
        }

        $pdo->prepare(
            "UPDATE ads_import_batches
                SET valid_count = :valid, warning_count = :warn, error_count = :err,
                    duplicate_count = :dup, matched_count = :matched,
                    impressions = :impressions, clicks = :clicks,
                    attributed_orders = :aorders, attributed_units = :aunits,
                    attributed_sales_minor = :asales, spend_minor = :spend,
                    period_start = COALESCE(period_start, :pstart),
                    period_end = COALESCE(period_end, :pend),
                    status = :status, validated_at = :at
              WHERE id = :id"
        )->execute([
            ':valid' => $counts['valid_count'], ':warn' => $counts['warning_count'],
            ':err' => $counts['error_count'], ':dup' => $counts['duplicate_count'],
            ':matched' => $counts['matched_count'],
            ':impressions' => $counts['impressions'], ':clicks' => $counts['clicks'],
            ':aorders' => $counts['attributed_orders'], ':aunits' => $counts['attributed_units'],
            ':asales' => $counts['attributed_sales_minor'], ':spend' => $counts['spend_minor'],
            ':pstart' => $counts['period_start'], ':pend' => $counts['period_end'],
            ':status' => ($counts['valid_count'] + $counts['duplicate_count']) > 0 ? 'VALIDATED' : 'STAGING',
            ':at' => now(), ':id' => $batchId,
        ]);
    });

    return ['ok' => true, 'counts' => $counts, 'error' => null];
}

/** Konfirmasi batch → baris menjadi bagian laporan. Tidak menulis keuangan. */
function ads_batch_confirm(int $batchId): array
{
    $batch = ads_batch_find($batchId);
    if (!$batch) {
        throw new AdsException('Batch impor iklan tidak ditemukan.');
    }
    if ((string) $batch['status'] !== 'VALIDATED') {
        throw new AdsException('Batch harus dalam status TERVALIDASI sebelum dikonfirmasi.');
    }

    $counts = ads_batch_counts_refresh($batchId);

    db_exec(
        "UPDATE ads_import_batches
            SET status = :status, confirmed_at = :at, row_count = :rows,
                valid_count = :valid, error_count = :err, duplicate_count = :dup
          WHERE id = :id",
        [':status' => 'IMPORTED', ':at' => now(), ':rows' => $counts['row_count'],
            ':valid' => $counts['valid_count'], ':err' => $counts['error_count'],
            ':dup' => $counts['duplicate_count'], ':id' => $batchId]
    );

    audit_log('ADS_IMPORT_CONFIRMED', 'reports.ads', (string) $batchId,
        'Konfirmasi ' . ads_kind_label((string) $batch['report_kind']) . ' '
        . ads_platform_label((string) $batch['platform']) . ' ' . $batch['number']
        . ': ' . $counts['valid_count'] . ' baris valid, biaya '
        . fmt_minor((int) $batch['spend_minor'])
        . ' · TIDAK membuat pengeluaran/transaksi');

    return ['id' => $batchId, 'number' => (string) $batch['number'],
        'valid' => $counts['valid_count'], 'matched' => (int) $batch['matched_count']];
}

function ads_batch_counts_refresh(int $batchId): array
{
    $row = db_one(
        "SELECT COUNT(*) AS total,
                SUM(CASE WHEN validation_status IN ('VALID','WARNING') THEN 1 ELSE 0 END) AS valid,
                SUM(CASE WHEN validation_status = 'ERROR' THEN 1 ELSE 0 END) AS err,
                SUM(CASE WHEN validation_status = 'DUPLICATE' THEN 1 ELSE 0 END) AS dup,
                SUM(CASE WHEN validation_status IN ('VALID','WARNING') THEN COALESCE(spend_minor,0) ELSE 0 END) AS spend,
                SUM(CASE WHEN validation_status IN ('VALID','WARNING') THEN COALESCE(attributed_sales_minor,0) ELSE 0 END) AS asales,
                SUM(CASE WHEN match_status = 'MATCHED_EXPENSE' THEN 1 ELSE 0 END) AS matched
           FROM ads_import_rows WHERE batch_id = :id",
        [':id' => $batchId]
    );

    return [
        'row_count' => (int) ($row['total'] ?? 0),
        'valid_count' => (int) ($row['valid'] ?? 0),
        'error_count' => (int) ($row['err'] ?? 0),
        'duplicate_count' => (int) ($row['dup'] ?? 0),
        'matched_count' => (int) ($row['matched'] ?? 0),
        'spend_minor' => (int) ($row['spend'] ?? 0),
        'attributed_sales_minor' => (int) ($row['asales'] ?? 0),
    ];
}

function ads_batch_cancel(int $batchId): void
{
    $batch = ads_batch_find($batchId);
    if (!$batch) {
        throw new AdsException('Batch impor iklan tidak ditemukan.');
    }
    if (!in_array((string) $batch['status'], ['STAGING', 'VALIDATED'], true)) {
        throw new AdsException('Batch ini sudah dikonfirmasi — tidak bisa dibatalkan.');
    }

    db_exec("UPDATE ads_import_batches SET status = 'CANCELLED' WHERE id = :id", [':id' => $batchId]);
    audit_log('ADS_IMPORT_CANCELLED', 'reports.ads', (string) $batchId,
        'Membatalkan batch impor iklan ' . $batch['number'] . ' (tidak ada data yang dibuat)');
}

// --- Ringkasan laporan ----------------------------------------------------

/** WHERE + params untuk baris iklan pada periode. */
function ads_row_where(string $from, string $to, array $filters = [], bool $costOnly = false): array
{
    $sql = " WHERE b.status = 'IMPORTED' AND r.validation_status IN ('VALID','WARNING')
               AND r.report_date >= :from AND r.report_date <= :to";
    $params = [':from' => $from, ':to' => $to];

    if ($costOnly) {
        $sql .= " AND b.report_kind = 'COST'";
    }
    if (ads_platform_valid($filters['platform'] ?? null)) {
        $sql .= ' AND b.platform = :pf';
        $params[':pf'] = (string) $filters['platform'];
    }
    if (ads_kind_valid($filters['kind'] ?? null)) {
        $sql .= ' AND b.report_kind = :kind';
        $params[':kind'] = (string) $filters['kind'];
    }

    return ['sql' => $sql, 'params' => $params];
}

/**
 * Ringkasan iklan (performa + biaya) pada periode.
 * Metrik turunan hanya dihitung bila datanya tersedia.
 */
function ads_summary(string $from, string $to, array $filters = []): array
{
    $cost = ads_row_where($from, $to, $filters + ['kind' => 'COST'], true);
    $costRow = db_one(
        "SELECT COUNT(*) AS rows, COALESCE(SUM(r.spend_minor), 0) AS spend,
                COALESCE(SUM(r.attributed_sales_minor), 0) AS sales,
                COALESCE(SUM(r.impressions), 0) AS impressions,
                COALESCE(SUM(r.clicks), 0) AS clicks,
                COALESCE(SUM(r.attributed_orders), 0) AS orders,
                COALESCE(SUM(r.attributed_units), 0) AS units
           FROM ads_import_rows r JOIN ads_import_batches b ON b.id = r.batch_id"
        . $cost['sql'],
        $cost['params']
    );

    $perf = ads_row_where($from, $to, $filters + ['kind' => 'PERFORMANCE'], false);
    $perf['sql'] .= " AND b.report_kind = 'PERFORMANCE'";
    $perfRow = db_one(
        "SELECT COUNT(*) AS rows, COALESCE(SUM(r.spend_minor), 0) AS spend,
                COALESCE(SUM(r.attributed_sales_minor), 0) AS sales,
                COALESCE(SUM(r.impressions), 0) AS impressions,
                COALESCE(SUM(r.clicks), 0) AS clicks,
                COALESCE(SUM(r.attributed_orders), 0) AS orders,
                COALESCE(SUM(r.attributed_units), 0) AS units
           FROM ads_import_rows r JOIN ads_import_batches b ON b.id = r.batch_id"
        . $perf['sql'],
        $perf['params']
    );

    // Biaya aktual dari Pengeluaran (S10) pada kategori Marketing.
    $actualRows = ads_marketing_expenses($from, $to);
    $actual = 0;
    foreach ($actualRows as $row) {
        $actual += (int) $row['amount_minor'];
    }

    $spend = (int) ($costRow['spend'] ?? 0) + (int) ($perfRow['spend'] ?? 0);
    $sales = (int) ($costRow['sales'] ?? 0) + (int) ($perfRow['sales'] ?? 0);
    $impressions = (int) ($costRow['impressions'] ?? 0) + (int) ($perfRow['impressions'] ?? 0);
    $clicks = (int) ($costRow['clicks'] ?? 0) + (int) ($perfRow['clicks'] ?? 0);
    $orders = (int) ($costRow['orders'] ?? 0) + (int) ($perfRow['orders'] ?? 0);
    $units = (int) ($costRow['units'] ?? 0) + (int) ($perfRow['units'] ?? 0);

    return [
        'cost_rows' => (int) ($costRow['rows'] ?? 0),
        'performance_rows' => (int) ($perfRow['rows'] ?? 0),
        'spend_minor' => $spend,
        'attributed_sales_minor' => $sales,
        'impressions' => $impressions,
        'clicks' => $clicks,
        'attributed_orders' => $orders,
        'attributed_units' => $units,
        'roas' => ($spend > 0 && $sales > 0) ? round($sales / $spend, 2) : null,
        'ctr' => $impressions > 0 ? $clicks / $impressions : null,
        'cpc_minor' => $clicks > 0 ? (int) round($spend / $clicks) : null,
        'cpm_minor' => $impressions > 0 ? (int) round($spend / $impressions * 1000) : null,
        'cvr' => $clicks > 0 ? $orders / $clicks : null,
        'actual_expense_minor' => $actual,
        'actual_expense_docs' => count($actualRows),
        'difference_minor' => $actual - $spend,
    ];
}

/** Perbandingan performa/biaya per platform. */
function ads_platform_breakdown(string $from, string $to, array $filters = []): array
{
    $out = [];
    foreach (ads_platforms() as $platform => $meta) {
        $summary = ads_summary($from, $to, ['platform' => $platform] + $filters);
        $out[$platform] = $summary + ['label' => $meta['label']];
    }

    return $out;
}

/** Baris biaya yang belum punya pengeluaran pasangan. */
function ads_unmatched_costs(string $from, string $to): array
{
    return db_all(
        "SELECT r.*, b.platform, b.number AS batch_number
           FROM ads_import_rows r
           JOIN ads_import_batches b ON b.id = r.batch_id
          WHERE b.status = 'IMPORTED' AND b.report_kind = 'COST'
            AND r.validation_status IN ('VALID','WARNING')
            AND r.match_status = 'UNMATCHED'
            AND r.report_date >= :from AND r.report_date <= :to
          ORDER BY r.report_date DESC, r.id DESC
          LIMIT 200",
        [':from' => $from, ':to' => $to]
    );
}

/** Rekap campaign (top) untuk tabel laporan. */
function ads_campaign_rows(string $from, string $to, array $filters = [], int $limit = 30): array
{
    $where = ads_row_where($from, $to, $filters);
    $limit = max(1, min(200, $limit));

    return db_all(
        "SELECT b.platform, COALESCE(r.campaign_name, '(tanpa nama)') AS campaign,
                COALESCE(SUM(r.spend_minor), 0) AS spend_minor,
                COALESCE(SUM(r.attributed_sales_minor), 0) AS sales_minor,
                COALESCE(SUM(r.impressions), 0) AS impressions,
                COALESCE(SUM(r.clicks), 0) AS clicks,
                COALESCE(SUM(r.attributed_orders), 0) AS orders
           FROM ads_import_rows r JOIN ads_import_batches b ON b.id = r.batch_id"
        . $where['sql'] . "
          GROUP BY b.platform, campaign
          ORDER BY spend_minor DESC, campaign COLLATE NOCASE
          LIMIT $limit",
        $where['params']
    );
}

/** Tren harian biaya & penjualan teratribusi. */
function ads_trend(string $from, string $to, array $filters = []): array
{
    $where = ads_row_where($from, $to, $filters);

    return db_all(
        "SELECT r.report_date AS day,
                COALESCE(SUM(r.spend_minor), 0) AS spend_minor,
                COALESCE(SUM(r.attributed_sales_minor), 0) AS sales_minor
           FROM ads_import_rows r JOIN ads_import_batches b ON b.id = r.batch_id"
        . $where['sql'] . "
          GROUP BY r.report_date ORDER BY r.report_date",
        $where['params']
    );
}

/** Pengeluaran Marketing yang tercatat (untuk tabel rekonsiliasi). */
function ads_expense_rows(string $from, string $to): array
{
    return ads_marketing_expenses($from, $to);
}

<?php
/**
 * Sampah Data (Recycle Bin) — mesin inti.
 *
 * PRINSIP (jangan dilanggar):
 * 1. Tidak ada angka stok, saldo, atau laporan baru yang dibuat di sini. Data yang
 *    boleh masuk ke sini HANYA data yang memang belum pernah memengaruhi stok/uang
 *    (draft, permintaan, master tanpa turunan) — persis data yang memang sudah boleh
 *    dihapus sebelum fitur ini ada.
 * 2. Pemindahan ke sampah = potret (snapshot) SELURUH baris (induk + anak) disimpan
 *    sebagai JSON, lalu baris aslinya dihapus dalam SATU transaksi. Tidak ada
 *    duplikasi transaksi, tidak ada baris "bayangan" di tabel aslinya.
 * 3. Pemulihan menulis ulang baris dengan ID ASLI (bukan ID baru) setelah semua
 *    dependensi diperiksa. Kalau tidak aman → ditolak dengan alasan jelas.
 * 4. Penghapusan permanen menghapus POTRET (isinya benar-benar hilang), tetapi baris
 *    jejak di `trash_items` dipertahankan (status PURGED, payload NULL) supaya audit
 *    tidak ikut hilang.
 * 5. Jangan pakai ON DELETE CASCADE untuk data bisnis. Anak-anak tabel dihapus
 *    eksplisit dan sudah dipotret lebih dulu.
 */
declare(strict_types=1);

/** Masa simpan di Sampah Data. */
const TRASH_RETENTION_DAYS = 30;

/** Batas aman pemrosesan otomatis per putaran. */
const TRASH_PURGE_BATCH = 50;

class TrashException extends RuntimeException
{
}

/**
 * Daftar jenis data yang DIDUKUNG Sampah Data.
 *
 * `children` = tabel anak yang harus ikut dipotret & dihapus, berurutan
 * (induk dulu, anak belakangan, karena anak mereferensikan induk).
 *
 * Jenis data yang TIDAK ada di sini sengaja tidak didukung karena penghapusannya
 * akan merusak stok/keuangan — gunakan pembatalan (void) atau penonaktifan.
 */
function trash_entities(): array
{
    return [
        'product_series' => [
            'label'      => 'Series Produk',
            'module'     => 'product.series',
            'module_label' => 'Produk & Inventory',
            'table'      => 'product_series',
            'children'   => [],
            'title'      => static fn(array $h): string => (string) $h['code'] . ' — ' . (string) $h['name'],
            'reference'  => static fn(array $h): string => (string) $h['code'],
            'summary'    => static fn(array $h): string => 'Series produk · ' . (string) $h['status'],
            'amount'     => static fn(array $h): ?int => null,
        ],
        'product' => [
            'label'      => 'Produk',
            'module'     => 'product.products',
            'module_label' => 'Produk & Inventory',
            'table'      => 'products',
            'children'   => [],
            'title'      => static fn(array $h): string => (string) $h['code'] . ' — ' . (string) $h['name'],
            'reference'  => static fn(array $h): string => (string) $h['code'],
            'summary'    => static fn(array $h): string => 'Master produk · ' . (string) $h['status'],
            'amount'     => static fn(array $h): ?int => null,
        ],
        'production_batch' => [
            'label'      => 'Batch Produksi',
            'module'     => 'production.batches',
            'module_label' => 'Produksi',
            'table'      => 'production_batches',
            'children'   => [['production_batch_targets', 'batch_id']],
            'title'      => static fn(array $h): string => (string) $h['code'] . ' · batch produksi',
            'reference'  => static fn(array $h): string => (string) $h['code'],
            'summary'    => static fn(array $h): string => 'Target ' . (int) $h['target_qty']
                . ' pcs · ' . (string) $h['status'],
            'amount'     => static fn(array $h): ?int => null,
        ],
        'production_receipt' => [
            'label'      => 'Penerimaan Produksi',
            'module'     => 'production.batches',
            'module_label' => 'Produksi',
            'table'      => 'production_receipts',
            'children'   => [['production_receipt_items', 'receipt_id']],
            'title'      => static fn(array $h): string => (string) $h['code'] . ' · penerimaan hasil',
            'reference'  => static fn(array $h): string => (string) $h['code'],
            'summary'    => static fn(array $h): string => 'Hasil produksi ' . (string) $h['receipt_date'],
            'amount'     => static fn(array $h): ?int => null,
        ],
        'sales_order' => [
            'label'      => 'Pesanan Penjualan',
            'module'     => 'sales.offline',
            'module_label' => 'Penjualan & Marketplace',
            'table'      => 'sales_orders',
            'children'   => [['sales_order_items', 'order_id']],
            'title'      => static fn(array $h): string => (string) $h['number']
                . ' · ' . ((string) ($h['customer_name'] ?? '') !== '' ? (string) $h['customer_name'] : 'tanpa nama'),
            'reference'  => static fn(array $h): string => (string) $h['number'],
            'summary'    => static fn(array $h): string => 'Pesanan ' . (string) $h['channel']
                . ' · ' . (string) $h['status'] . ' · ' . (int) $h['item_count'] . ' baris',
            'amount'     => static fn(array $h): ?int => (int) $h['total_minor'],
        ],
        'sales_return' => [
            'label'      => 'Retur Penjualan',
            'module'     => 'sales.returns',
            'module_label' => 'Penjualan & Marketplace',
            'table'      => 'sales_returns',
            // Pemeriksaan (sales_return_inspections) tidak dipotret: retur hanya boleh
            // dihapus saat status DIMINTA, ketika belum ada pemeriksaan sama sekali.
            'children'   => [['sales_return_items', 'return_id']],
            'title'      => static fn(array $h): string => (string) $h['number'] . ' · dokumen retur',
            'reference'  => static fn(array $h): string => (string) $h['number'],
            'summary'    => static fn(array $h): string => 'Retur · ' . (string) $h['status'],
            'amount'     => static fn(array $h): ?int => null,
        ],
    ];
}

function trash_entity_definition(string $entity): array
{
    $all = trash_entities();
    if (!isset($all[$entity])) {
        throw new TrashException('Jenis data "' . $entity . '" tidak didukung Sampah Data.');
    }

    return $all[$entity];
}

function trash_statuses(): array
{
    return [
        'TRASHED'  => ['label' => 'Di sampah',            'tone' => 'warn'],
        'RESTORED' => ['label' => 'Sudah dipulihkan',     'tone' => 'ok'],
        'PURGED'   => ['label' => 'Dihapus permanen',     'tone' => 'muted'],
    ];
}

function trash_status_label(string $status): string
{
    return trash_statuses()[$status]['label'] ?? $status;
}

function trash_status_badge(string $status): string
{
    return badge(trash_status_label($status), trash_statuses()[$status]['tone'] ?? 'muted');
}

/** Daftar kolom nyata sebuah tabel (dipakai saat menulis ulang baris). */
function trash_table_columns(string $table): array
{
    static $cache = [];
    if (isset($cache[$table])) {
        return $cache[$table];
    }

    $columns = [];
    foreach (db_all('PRAGMA table_info(' . $table . ')') as $row) {
        $columns[] = (string) $row['name'];
    }

    return $cache[$table] = $columns;
}

/**
 * Semua kolom yang mereferensikan $table → id, beserta jumlah baris yang memakainya.
 * Dipakai untuk memastikan tidak ada relasi rusak sebelum pulih/hapus permanen.
 *
 * @return array<string,int> ["tabel.kolom" => jumlah]
 */
function trash_fk_references(string $table, int $id): array
{
    static $map = null;
    if ($map === null) {
        $map = [];
        $tables = db_all("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'");
        foreach ($tables as $row) {
            $child = (string) $row['name'];
            foreach (db_all('PRAGMA foreign_key_list(' . $child . ')') as $fk) {
                $parent = (string) $fk['table'];
                $map[$parent][] = ['table' => $child, 'column' => (string) $fk['from']];
            }
        }
    }

    $found = [];
    foreach ($map[$table] ?? [] as $link) {
        $count = (int) db_value(
            'SELECT COUNT(*) FROM ' . $link['table'] . ' WHERE ' . $link['column'] . ' = :id',
            [':id' => $id]
        );
        if ($count > 0) {
            $found[$link['table'] . '.' . $link['column']] = $count;
        }
    }

    return $found;
}

/** Jejak non-FK yang harus nol sebelum pulih/hapus permanen (stok & keuangan). */
function trash_side_effects(string $entity, int $id): array
{
    $found = [];

    $probe = static function (string $sql, array $params) use (&$found): void {
        $count = (int) db_value($sql, $params);
        if ($count > 0) {
            $found[] = $count . ' baris';
        }
    };

    if ($entity === 'sales_order') {
        $probe("SELECT COUNT(*) FROM stock_ledger WHERE source_type = 'SALE' AND source_id = :id", [':id' => $id]);
        $probe("SELECT COUNT(*) FROM finance_transactions WHERE source_type = 'SALE_ORDER' AND source_id = :id", [':id' => $id]);
        $probe("SELECT COUNT(*) FROM payments WHERE doc_type = 'SALE' AND doc_id = :id", [':id' => $id]);
    }
    if ($entity === 'sales_return') {
        $probe("SELECT COUNT(*) FROM stock_ledger WHERE source_type = 'RETURN' AND source_id = :id", [':id' => $id]);
        $probe("SELECT COUNT(*) FROM sales_refunds WHERE return_id = :id", [':id' => $id]);
        $probe("SELECT COUNT(*) FROM payments WHERE doc_type = 'REFUND' AND doc_id IN
                (SELECT id FROM sales_refunds WHERE return_id = :id)", [':id' => $id]);
    }
    if ($entity === 'production_batch') {
        $probe('SELECT COUNT(*) FROM stock_ledger WHERE batch_id = :id', [':id' => $id]);
        $probe('SELECT COUNT(*) FROM hpp_entries WHERE batch_id = :id', [':id' => $id]);
    }

    return $found;
}

/** Jumlah baris anak yang dipotret (untuk ditampilkan di UI). */
function trash_child_count(array $children): int
{
    $total = 0;
    foreach ($children as $rows) {
        $total += count($rows);
    }

    return $total;
}

/**
 * Pindahkan satu baris ke Sampah Data (potret + info). TIDAK menghapus baris asli —
 * pemanggil yang menghapus, di dalam transaksi yang sama.
 */
function trash_capture(string $entity, int $id, string $reason = '', ?array $actor = null): int
{
    $def = trash_entity_definition($entity);
    $table = $def['table'];

    $header = db_one('SELECT * FROM ' . $table . ' WHERE id = :id', [':id' => $id]);
    if (!$header) {
        throw new TrashException('Data yang akan dihapus tidak ditemukan (mungkin sudah diproses).');
    }

    $children = [];
    foreach ($def['children'] as [$childTable, $childColumn]) {
        $children[$childTable] = db_all(
            'SELECT * FROM ' . $childTable . ' WHERE ' . $childColumn . ' = :id ORDER BY id',
            [':id' => $id]
        );
    }

    // Retur yang sudah diperiksa tidak boleh dipotret: hasil pemeriksaan memegang
    // jejak HPP dan tidak ikut tersimpan. (Tidak mungkin terjadi lewat alur normal.)
    if ($entity === 'sales_return') {
        $inspections = (int) db_value(
            'SELECT COUNT(*) FROM sales_return_inspections i
               JOIN sales_return_items ri ON ri.id = i.return_item_id
              WHERE ri.return_id = :id',
            [':id' => $id]
        );
        if ($inspections > 0) {
            throw new TrashException('Retur ini sudah punya hasil pemeriksaan (' . $inspections
                . ' baris), jadi tidak boleh dihapus. Gunakan pembatalan sesuai prosedur.');
        }
    }

    // Relasi lain (yang bukan baris anak milik dokumen ini) = tidak boleh dihapus.
    $managed = array_map(static fn(array $pair): string => $pair[0], $def['children']);
    $blocking = [];
    foreach (trash_fk_references($def['table'], $id) as $key => $count) {
        $table = explode('.', $key)[0];
        if (!in_array($table, $managed, true)) {
            $blocking[$key] = $count;
        }
    }
    if ($blocking) {
        throw new TrashException('Data ini masih dipakai data lain (' . implode(', ', array_keys($blocking))
            . '), jadi tidak bisa dihapus. Selesaikan atau batalkan data terkait lebih dulu.');
    }

    // Jejak stok/keuangan = TIDAK BOLEH masuk sampah (akan merusak laporan).
    if (trash_side_effects($entity, $id)) {
        throw new TrashException('Data ini sudah memengaruhi stok atau keuangan, jadi tidak boleh dihapus. '
            . 'Gunakan pembatalan (void) atau dokumen koreksi sesuai prosedur.');
    }

    $actor = $actor ?? current_user();
    $now   = now();
    $payload = json_encode([
        'v'        => 1,
        'entity'   => $entity,
        'table'    => $table,
        'header'   => $header,
        'children' => $children,
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

    db_insert(
        "INSERT INTO trash_items
            (entity, entity_label, module, module_label, table_name, entity_id, label, reference, summary,
             amount_minor, record_created_at, payload, child_count, status, deleted_at, deleted_by,
             deleted_by_name, reason, purge_after, created_at)
         VALUES
            (:entity, :entity_label, :module, :module_label, :table_name, :entity_id, :label, :reference, :summary,
             :amount, :record_created, :payload, :child_count, 'TRASHED', :deleted_at, :deleted_by,
             :deleted_by_name, :reason, :purge_after, :created_at)",
        [
            ':entity'          => $entity,
            ':entity_label'    => $def['label'],
            ':module'          => $def['module'],
            ':module_label'    => $def['module_label'],
            ':table_name'      => $table,
            ':entity_id'       => $id,
            ':label'           => (string) ($def['title'])($header),
            ':reference'       => (string) ($def['reference'])($header),
            ':summary'         => (string) ($def['summary'])($header),
            ':amount'          => ($def['amount'])($header),
            ':record_created'  => $header['created_at'] ?? null,
            ':payload'         => $payload,
            ':child_count'     => trash_child_count($children),
            ':deleted_at'      => $now,
            ':deleted_by'      => $actor['id'] ?? null,
            ':deleted_by_name' => $actor['name'] ?? 'system',
            ':reason'          => trim($reason) === '' ? null : mb_substr(trim($reason), 0, 300),
            ':purge_after'     => date('Y-m-d H:i:s', strtotime($now . ' +' . TRASH_RETENTION_DAYS . ' days')),
            ':created_at'      => $now,
        ]
    );

    return (int) db()->lastInsertId();
}

/** Hapus baris asli (anak dulu, induk belakangan). Dipanggil setelah trash_capture(). */
function trash_delete_rows(string $entity, int $id): void
{
    $def = trash_entity_definition($entity);
    $children = array_reverse($def['children']);

    foreach ($children as [$childTable, $childColumn]) {
        db_exec('DELETE FROM ' . $childTable . ' WHERE ' . $childColumn . ' = :id', [':id' => $id]);
    }
    db_exec('DELETE FROM ' . $def['table'] . ' WHERE id = :id', [':id' => $id]);
}

/**
 * Pindahkan data ke Sampah Data secara utuh: potret + hapus + audit, satu transaksi.
 * Dipakai oleh fungsi hapus di tiap modul.
 */
function trash_move(string $entity, int $id, string $reason = ''): void
{
    $def = trash_entity_definition($entity);

    db_transaction(function () use ($entity, $id, $reason, $def): void {
        $trashId = trash_capture($entity, $id, $reason);
        trash_delete_rows($entity, $id);

        audit_log('TRASH_DELETED', $def['module'], (string) $id,
            'Memindahkan ' . $def['label'] . ' #' . $id . ' ke Sampah Data (sampah #' . $trashId . ')'
            . ($reason !== '' ? ' · alasan: ' . $reason : ''));
    });
}

function trash_find(int $trashId): ?array
{
    return db_one('SELECT * FROM trash_items WHERE id = :id', [':id' => $trashId]);
}

/** Isi potret yang sudah didekode (null bila sudah dihapus permanen). */
function trash_payload(array $row): ?array
{
    if (empty($row['payload'])) {
        return null;
    }
    try {
        $data = json_decode((string) $row['payload'], true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        return null;
    }

    return is_array($data) ? $data : null;
}

/** Sisa waktu sebelum penghapusan otomatis (label manusiawi). */
function trash_remaining_label(string $purgeAfter): string
{
    $left = strtotime($purgeAfter) - strtotime(now());
    if ($left <= 0) {
        return 'menunggu penghapusan otomatis';
    }
    $days = (int) floor($left / 86400);
    if ($days >= 1) {
        return $days . ' hari lagi';
    }
    $hours = (int) floor($left / 3600);
    if ($hours >= 1) {
        return $hours . ' jam lagi';
    }

    return 'kurang dari 1 jam lagi';
}

/** Label sumber data (modul + jenis). */
function trash_source_label(array $row): string
{
    return (string) $row['module_label'] . ' · ' . (string) $row['entity_label'];
}

// ---------------------------------------------------------------- pemulihan

/**
 * Periksa apakah data boleh dipulihkan. Mengembalikan ['ok'=>bool,'reason'=>string,'hint'=>?int].
 * `hint` = id sampah lain yang perlu dipulihkan lebih dulu (bila ada).
 */
function trash_restore_check(array $row): array
{
    if (($row['status'] ?? '') !== 'TRASHED') {
        return ['ok' => false, 'reason' => 'Data ini tidak berada di Sampah Data (status: '
            . trash_status_label((string) $row['status']) . ').'];
    }

    $payload = trash_payload($row);
    if (!$payload || !isset($payload['header']) || !is_array($payload['header'])) {
        return ['ok' => false, 'reason' => 'Potret data tidak terbaca, pemulihan tidak bisa dijalankan.'];
    }

    $entity = (string) $row['entity'];
    $id     = (int) $row['entity_id'];
    $def    = trash_entity_definition($entity);
    $header = $payload['header'];

    // 1. Baris dengan ID itu sudah ada lagi? (mis. dipulihkan lewat jalur lain)
    $exists = (int) db_value('SELECT COUNT(*) FROM ' . $def['table'] . ' WHERE id = :id', [':id' => $id]);
    if ($exists > 0) {
        return ['ok' => false, 'reason' => 'Data dengan ID asli #' . $id . ' sudah ada di tabel aktif. '
            . 'Pemulihan akan membuat data ganda, jadi dibatalkan.'];
    }

    // 2. Ada relasi lain yang memakai ID ini? (tidak boleh ada)
    $refs = trash_fk_references($def['table'], $id);
    if ($refs) {
        return ['ok' => false, 'reason' => 'ID ini masih dipakai data lain: '
            . implode(', ', array_keys($refs)) . '. Pulihkan bertahap agar relasi tidak bentrok.'];
    }

    // 3. Dampak stok/keuangan (tidak boleh ada untuk data yang boleh dipulihkan)
    if (trash_side_effects($entity, $id)) {
        return ['ok' => false, 'reason' => 'Data ini sudah punya jejak stok/keuangan. '
            . 'Pemulihan akan membuat perhitungan ganda.'];
    }

    // 4. Aturan per jenis data (induk harus ada, status harus cocok, kode/nomor tidak bentrok)
    switch ($entity) {
        case 'product_series':
            $code = (string) ($header['code'] ?? '');
            if ((int) db_value('SELECT COUNT(*) FROM product_series WHERE code = :c', [':c' => $code]) > 0) {
                return ['ok' => false, 'reason' => 'Kode series ' . $code . ' sudah dipakai series aktif lain. '
                    . 'Ubah kode series aktif itu dulu.'];
            }
            break;

        case 'product':
            $seriesId = (int) ($header['series_id'] ?? 0);
            if ((int) db_value('SELECT COUNT(*) FROM product_series WHERE id = :id', [':id' => $seriesId]) === 0) {
                return [
                    'ok'     => false,
                    'reason' => 'Series induk (#' . $seriesId . ') tidak ada. Pulihkan series-nya lebih dulu.',
                    'hint'   => trash_hint('product_series', $seriesId),
                ];
            }
            $code = (string) ($header['code'] ?? '');
            if ((int) db_value('SELECT COUNT(*) FROM products WHERE code = :c', [':c' => $code]) > 0) {
                return ['ok' => false, 'reason' => 'Kode produk ' . $code . ' sudah dipakai produk lain.'];
            }
            break;

        case 'production_batch':
            $productId = (int) ($header['product_id'] ?? 0);
            if ((int) db_value('SELECT COUNT(*) FROM products WHERE id = :id', [':id' => $productId]) === 0) {
                return ['ok' => false, 'reason' => 'Produk untuk batch ini tidak ada. Pulihkan produknya dulu.',
                    'hint' => trash_hint('product', $productId)];
            }
            $code = (string) ($header['code'] ?? '');
            if ((int) db_value('SELECT COUNT(*) FROM production_batches WHERE code = :c', [':c' => $code]) > 0) {
                return ['ok' => false, 'reason' => 'Kode batch ' . $code . ' sudah dipakai batch lain.'];
            }
            $seq = (int) ($header['seq'] ?? 0);
            if ((int) db_value('SELECT COUNT(*) FROM production_batches WHERE product_id = :p AND seq = :s',
                    [':p' => $productId, ':s' => $seq]) > 0) {
                return ['ok' => false, 'reason' => 'Urutan batch ke-' . $seq . ' untuk produk ini sudah dipakai. '
                    . 'Hapus/ubah batch aktif tersebut dulu.'];
            }
            foreach (($payload['children']['production_batch_targets'] ?? []) as $target) {
                $skuId = (int) $target['sku_id'];
                if ((int) db_value('SELECT COUNT(*) FROM skus WHERE id = :id', [':id' => $skuId]) === 0) {
                    return ['ok' => false, 'reason' => 'SKU #' . $skuId . ' pada target batch sudah tidak ada.'];
                }
            }
            break;

        case 'production_receipt':
            $batchId = (int) ($header['batch_id'] ?? 0);
            $batch   = db_one('SELECT id, code, status FROM production_batches WHERE id = :id', [':id' => $batchId]);
            if (!$batch) {
                return ['ok' => false, 'reason' => 'Batch induk penerimaan ini tidak ada. Pulihkan batch-nya dulu.',
                    'hint' => trash_hint('production_batch', $batchId)];
            }
            if ((string) $batch['status'] !== 'IN_PROGRESS') {
                return ['ok' => false, 'reason' => 'Batch ' . $batch['code'] . ' sudah '
                    . production_status_label((string) $batch['status'])
                    . '. Penerimaan hanya bisa dipulihkan selama batch masih berjalan.'];
            }
            $code = (string) ($header['code'] ?? '');
            if ((int) db_value('SELECT COUNT(*) FROM production_receipts WHERE code = :c', [':c' => $code]) > 0) {
                return ['ok' => false, 'reason' => 'Kode penerimaan ' . $code . ' sudah dipakai dokumen lain.'];
            }
            foreach (($payload['children']['production_receipt_items'] ?? []) as $item) {
                $skuId = (int) $item['sku_id'];
                if ((int) db_value('SELECT COUNT(*) FROM skus WHERE id = :id', [':id' => $skuId]) === 0) {
                    return ['ok' => false, 'reason' => 'SKU #' . $skuId . ' pada penerimaan ini sudah tidak ada.'];
                }
            }
            break;

        case 'sales_order':
            $number = (string) ($header['number'] ?? '');
            if ((int) db_value('SELECT COUNT(*) FROM sales_orders WHERE number = :n', [':n' => $number]) > 0) {
                return ['ok' => false, 'reason' => 'Nomor pesanan ' . $number . ' sudah dipakai pesanan aktif lain.'];
            }
            $categoryId = (int) ($header['offline_category_id'] ?? 0);
            if ($categoryId > 0
                && (int) db_value('SELECT COUNT(*) FROM offline_categories WHERE id = :id', [':id' => $categoryId]) === 0) {
                return ['ok' => false, 'reason' => 'Kategori penjualan pesanan ini sudah tidak ada.'];
            }
            foreach (($payload['children']['sales_order_items'] ?? []) as $item) {
                $skuId = (int) $item['sku_id'];
                if ((int) db_value('SELECT COUNT(*) FROM skus WHERE id = :id', [':id' => $skuId]) === 0) {
                    return ['ok' => false, 'reason' => 'SKU #' . $skuId . ' pada pesanan ini sudah tidak ada.'];
                }
            }
            break;

        case 'sales_return':
            $number = (string) ($header['number'] ?? '');
            if ((int) db_value('SELECT COUNT(*) FROM sales_returns WHERE number = :n', [':n' => $number]) > 0) {
                return ['ok' => false, 'reason' => 'Nomor retur ' . $number . ' sudah dipakai dokumen lain.'];
            }
            $orderId = (int) ($header['order_id'] ?? 0);
            if ((int) db_value('SELECT COUNT(*) FROM sales_orders WHERE id = :id', [':id' => $orderId]) === 0) {
                return ['ok' => false, 'reason' => 'Pesanan asal retur ini tidak ada.'];
            }
            foreach (($payload['children']['sales_return_items'] ?? []) as $item) {
                $orderItemId = (int) $item['order_item_id'];
                if ((int) db_value('SELECT COUNT(*) FROM sales_order_items WHERE id = :id', [':id' => $orderItemId]) === 0) {
                    return ['ok' => false, 'reason' => 'Baris pesanan asal retur ini sudah tidak ada.'];
                }
            }
            break;
    }

    return ['ok' => true, 'reason' => ''];
}

/** Cari entri sampah aktif untuk entitas + id tertentu (untuk pesan "pulihkan dulu"). */
function trash_hint(string $entity, int $entityId): ?int
{
    $value = db_value(
        "SELECT id FROM trash_items WHERE entity = :e AND entity_id = :i AND status = 'TRASHED' LIMIT 1",
        [':e' => $entity, ':i' => $entityId]
    );

    return $value === null ? null : (int) $value;
}

/** Tulis ulang baris dari potret dengan ID asli. */
function trash_insert_rows(string $table, array $rows): void
{
    if (!$rows) {
        return;
    }
    $columns = trash_table_columns($table);
    $names   = array_values(array_intersect(array_keys($rows[0] ?? []), $columns));
    if (!$names) {
        throw new TrashException('Potret data tidak cocok dengan struktur tabel ' . $table . '.');
    }

    $placeholders = [];
    foreach ($names as $name) {
        $placeholders[] = ':' . $name;
    }
    $sql = 'INSERT INTO ' . $table . ' (' . implode(', ', $names) . ') VALUES (' . implode(', ', $placeholders) . ')';
    $statement = db()->prepare($sql);

    foreach ($rows as $row) {
        $params = [];
        foreach ($names as $name) {
            $params[':' . $name] = $row[$name] ?? null;
        }
        $statement->execute($params);
    }
}

/**
 * Pulihkan data dari Sampah Data.
 * @return array{ok:bool,message:string}
 */
function trash_restore(int $trashId): array
{
    $row = trash_find($trashId);
    if (!$row) {
        throw new TrashException('Data sampah #' . $trashId . ' tidak ditemukan.');
    }

    $check = trash_restore_check($row);
    if (!$check['ok']) {
        audit_log('TRASH_RESTORE_BLOCKED', 'settings.trash', (string) $trashId,
            'Pemulihan ditolak untuk ' . $row['label'] . ': ' . $check['reason']);

        return ['ok' => false, 'message' => $check['reason']];
    }

    $payload = trash_payload($row);
    $def     = trash_entity_definition((string) $row['entity']);

    db_transaction(function () use ($row, $payload, $def): void {
        trash_insert_rows($def['table'], [$payload['header']]);

        foreach ($def['children'] as [$childTable, $childColumn]) {
            $rows = $payload['children'][$childTable] ?? [];
            if (!$rows) {
                continue;
            }
            trash_insert_rows($childTable, $rows);
            // Pastikan kolom penghubung benar-benar menunjuk induk yang baru dipulihkan.
            foreach ($rows as $child) {
                if ((int) ($child[$childColumn] ?? 0) !== (int) $row['entity_id']) {
                    throw new TrashException('Potret anak ' . $childTable . ' tidak konsisten dengan induknya.');
                }
            }
        }

        db_exec(
            "UPDATE trash_items
                SET status = 'RESTORED', restored_at = :at, restored_by = :by, restored_by_name = :name
              WHERE id = :id AND status = 'TRASHED'",
            [
                ':at'   => now(),
                ':by'   => current_user()['id'] ?? null,
                ':name' => current_user()['name'] ?? 'system',
                ':id'   => (int) $row['id'],
            ]
        );

        audit_log('TRASH_RESTORED', $def['module'], (string) $row['entity_id'],
            'Memulihkan ' . $def['label'] . ' ' . $row['reference'] . ' dari Sampah Data (sampah #'
            . (int) $row['id'] . ', ID asli dipertahankan)');
    });

    return ['ok' => true, 'message' => $def['label'] . ' ' . $row['reference'] . ' dipulihkan dengan ID asli #'
        . (int) $row['entity_id'] . '.'];
}

// -------------------------------------------------------- hapus permanen

/**
 * Periksa apakah data boleh dihapus permanen.
 * @return array{ok:bool,reason:string}
 */
function trash_purge_check(array $row): array
{
    if (($row['status'] ?? '') !== 'TRASHED') {
        return ['ok' => false, 'reason' => 'Data ini tidak berada di Sampah Data.'];
    }

    $def = trash_entity_definition((string) $row['entity']);
    $id  = (int) $row['entity_id'];

    // 1. Baris aktif dengan ID itu sudah ada (mis. dipulihkan manual) → jangan hapus potret.
    if ((int) db_value('SELECT COUNT(*) FROM ' . $def['table'] . ' WHERE id = :id', [':id' => $id]) > 0) {
        return ['ok' => false, 'reason' => 'Data dengan ID #' . $id . ' ada kembali di tabel aktif '
            . '(kemungkinan sudah dipulihkan). Potret tidak dihapus agar tidak ada data ganda.'];
    }

    // 2. Relasi lain yang masih menunjuk ID ini.
    $refs = trash_fk_references($def['table'], $id);
    if ($refs) {
        return ['ok' => false, 'reason' => 'Masih dipakai data lain: ' . implode(', ', array_keys($refs))
            . '. Hapus/lepas relasi tersebut lebih dulu.'];
    }

    // 3. Jejak stok/keuangan yang tidak boleh kehilangan sumbernya.
    if ($side = trash_side_effects((string) $row['entity'], $id)) {
        return ['ok' => false, 'reason' => 'Data ini punya jejak stok/keuangan (' . implode(', ', $side)
            . ') yang harus dipertahankan.'];
    }

    return ['ok' => true, 'reason' => ''];
}

/**
 * Hapus permanen: potret (isi data) dihapus, jejak audit dipertahankan.
 *
 * @return array{ok:bool,message:string}
 */
function trash_purge(int $trashId, string $mode = 'MANUAL', string $reason = ''): array
{
    $row = trash_find($trashId);
    if (!$row) {
        throw new TrashException('Data sampah #' . $trashId . ' tidak ditemukan.');
    }

    $check = trash_purge_check($row);
    if (!$check['ok']) {
        db_exec(
            'UPDATE trash_items SET purge_checked_at = :at, purge_note = :note WHERE id = :id',
            [':at' => now(), ':note' => mb_substr($check['reason'], 0, 300), ':id' => $trashId]
        );
        audit_log('TRASH_PURGE_BLOCKED', 'settings.trash', (string) $trashId,
            'Penghapusan permanen ditunda untuk ' . $row['label'] . ': ' . $check['reason']);

        return ['ok' => false, 'message' => $check['reason']];
    }

    $def = trash_entity_definition((string) $row['entity']);

    db_transaction(function () use ($row, $trashId, $mode, $reason, $def): void {
        // Isi data benar-benar dihapus; baris jejak tetap ada untuk audit.
        db_exec(
            "UPDATE trash_items
                SET status = 'PURGED', payload = NULL, purged_at = :at, purge_mode = :mode,
                    purge_note = :note, purge_checked_at = :at
              WHERE id = :id AND status = 'TRASHED'",
            [
                ':at'   => now(),
                ':mode' => $mode,
                ':note' => trim($reason) === '' ? null : mb_substr(trim($reason), 0, 300),
                ':id'   => $trashId,
            ]
        );

        audit_log('TRASH_PURGED', $def['module'], (string) $row['entity_id'],
            'Menghapus permanen ' . $def['label'] . ' ' . $row['reference']
            . ' (sampah #' . $trashId . ', mode ' . $mode . ') — data tidak dapat dipulihkan lagi'
            . (trim($reason) !== '' ? ' · alasan: ' . $reason : ''));
    });

    return ['ok' => true, 'message' => $def['label'] . ' ' . $row['reference'] . ' dihapus permanen.'];
}

/**
 * Jalankan penghapusan permanen untuk data yang sudah melewati masa simpan.
 *
 * @return array{due:int,purged:int,blocked:int,skipped:int}
 */
function trash_purge_due(int $limit = TRASH_PURGE_BATCH): array
{
    $rows = db_all(
        "SELECT * FROM trash_items
          WHERE status = 'TRASHED' AND purge_after <= :now
          ORDER BY purge_after
          LIMIT " . max(1, $limit),
        [':now' => now()]
    );

    $result = ['due' => count($rows), 'purged' => 0, 'blocked' => 0, 'skipped' => 0];
    foreach ($rows as $row) {
        try {
            $outcome = trash_purge((int) $row['id'], 'AUTO', 'otomatis: melewati masa simpan '
                . TRASH_RETENTION_DAYS . ' hari');
            if ($outcome['ok']) {
                $result['purged']++;
            } else {
                $result['blocked']++;
            }
        } catch (Throwable $e) {
            $result['skipped']++;
            error_log('[MOONCALLS NEXT] trash purge failed: ' . $e->getMessage());
        }
    }

    db_exec(
        "INSERT INTO meta (key, value) VALUES ('trash_last_purge', :v)
         ON CONFLICT(key) DO UPDATE SET value = excluded.value",
        [':v' => now()]
    );

    return $result;
}

/**
 * Pemeriksaan berkala ringan: paling sering sekali sejam, dijalankan dari request
 * apa pun (bukan hanya halaman Sampah Data) — sebagai jaring pengaman bila
 * penjadwal eksternal tidak tersedia.
 */
function trash_auto_sweep(): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $last = (string) (db_value("SELECT value FROM meta WHERE key = 'trash_last_purge'") ?? '');
        if ($last !== '' && strtotime($last) > strtotime(now()) - 3600) {
            return;
        }

        $due = (int) db_value(
            "SELECT COUNT(*) FROM trash_items WHERE status = 'TRASHED' AND purge_after <= :now",
            [':now' => now()]
        );
        if ($due === 0) {
            db_exec(
                "INSERT INTO meta (key, value) VALUES ('trash_last_purge', :v)
                 ON CONFLICT(key) DO UPDATE SET value = excluded.value",
                [':v' => now()]
            );

            return;
        }

        $result = trash_purge_due();
        audit_log('TRASH_AUTO_SWEEP', 'settings.trash', null,
            'Pemeriksaan otomatis: ' . $result['purged'] . ' dihapus permanen, '
            . $result['blocked'] . ' tertunda karena dependensi');
    } catch (Throwable $e) {
        error_log('[MOONCALLS NEXT] trash sweep: ' . $e->getMessage());
    }
}

// -------------------------------------------------------------- daftar & UI

function trash_filters(): array
{
    $from = (string) ($_GET['from'] ?? '');
    $to   = (string) ($_GET['to'] ?? '');

    return [
        'q'    => filter_value('q'),
        'm'    => filter_value('m', array_keys(trash_entities())),
        'st'   => filter_value('st', array_keys(trash_statuses())),
        'from' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) ? $from : '',
        'to'   => preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) ? $to : '',
    ];
}

function trash_where(array $filters): array
{
    $where  = [];
    $params = [];

    if ($filters['q'] !== '') {
        $where[] = '(label LIKE :q OR reference LIKE :q OR IFNULL(reason, \'\') LIKE :q
                     OR IFNULL(deleted_by_name, \'\') LIKE :q)';
        $params[':q'] = '%' . $filters['q'] . '%';
    }
    if ($filters['m'] !== '') {
        $where[] = 'entity = :m';
        $params[':m'] = $filters['m'];
    }
    if ($filters['st'] !== '') {
        $where[] = 'status = :st';
        $params[':st'] = $filters['st'];
    }
    if ($filters['from'] !== '') {
        $where[] = 'date(deleted_at) >= :from';
        $params[':from'] = $filters['from'];
    }
    if ($filters['to'] !== '') {
        $where[] = 'date(deleted_at) <= :to';
        $params[':to'] = $filters['to'];
    }

    return [$where ? 'WHERE ' . implode(' AND ', $where) : '', $params];
}

function trash_count(array $filters): int
{
    [$whereSql, $params] = trash_where($filters);

    return (int) db_value('SELECT COUNT(*) FROM trash_items ' . $whereSql, $params);
}

function trash_query(array $filters, int $limit, int $offset): array
{
    [$whereSql, $params] = trash_where($filters);

    return db_all(
        'SELECT * FROM trash_items ' . $whereSql
        . ' ORDER BY CASE status WHEN \'TRASHED\' THEN 0 ELSE 1 END, deleted_at DESC, id DESC'
        . ' LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset),
        $params
    );
}

function trash_stats(): array
{
    return [
        'trashed'  => (int) db_value("SELECT COUNT(*) FROM trash_items WHERE status = 'TRASHED'"),
        'restored' => (int) db_value("SELECT COUNT(*) FROM trash_items WHERE status = 'RESTORED'"),
        'purged'   => (int) db_value("SELECT COUNT(*) FROM trash_items WHERE status = 'PURGED'"),
        'due_soon' => (int) db_value(
            "SELECT COUNT(*) FROM trash_items WHERE status = 'TRASHED' AND purge_after <= :d",
            [':d' => date('Y-m-d H:i:s', strtotime(now() . ' +3 days'))]
        ),
        'blocked'  => (int) db_value(
            "SELECT COUNT(*) FROM trash_items WHERE status = 'TRASHED' AND IFNULL(purge_note, '') <> ''"
        ),
        'last_purge' => (string) (db_value("SELECT value FROM meta WHERE key = 'trash_last_purge'") ?? ''),
    ];
}

/** Pilihan filter modul: entity => label. */
function trash_module_options(): array
{
    $options = [];
    foreach (trash_entities() as $key => $def) {
        $options[$key] = $def['label'] . ' — ' . $def['module_label'];
    }

    return $options;
}

/** Ringkas isi potret untuk halaman detail (tanpa menampilkan JSON mentah). */
function trash_payload_rows(array $row): array
{
    $payload = trash_payload($row);
    if (!$payload) {
        return [];
    }

    $header = $payload['header'] ?? [];
    $labels = [
        'id' => 'ID asli', 'code' => 'Kode', 'number' => 'Nomor', 'name' => 'Nama',
        'status' => 'Status', 'series_id' => 'Series (ID)', 'product_id' => 'Produk (ID)',
        'batch_id' => 'Batch (ID)', 'order_id' => 'Pesanan (ID)', 'variant_id' => 'Varian (ID)',
        'cell' => 'Sel', 'vendor_name' => 'Vendor/Konveksi', 'batch_date' => 'Tanggal batch',
        'target_qty' => 'Target (pcs)', 'receipt_date' => 'Tanggal terima', 'note' => 'Catatan',
        'order_date' => 'Tanggal pesanan', 'due_date' => 'Jatuh tempo', 'channel' => 'Kanal',
        'customer_name' => 'Nama pelanggan', 'customer_phone' => 'Telepon',
        'total_minor' => 'Nilai pesanan', 'paid_minor' => 'Sudah dibayar', 'item_count' => 'Jumlah baris',
        'qty_total' => 'Total qty', 'created_at' => 'Dibuat', 'updated_at' => 'Diubah',
        'description' => 'Deskripsi', 'category' => 'Kategori', 'seq' => 'Urutan',
    ];

    $out = [];
    foreach ($header as $key => $value) {
        if ($value === null || $value === '') {
            continue;
        }
        $label = $labels[$key] ?? ucwords(str_replace('_', ' ', $key));
        if (str_ends_with($key, '_minor') && is_numeric($value)) {
            $value = fmt_minor((int) $value);
        } elseif (str_contains($key, '_date') || str_ends_with($key, '_at')) {
            $value = fmt_datetime((string) $value);
        }
        $out[$label] = (string) $value;
    }

    return $out;
}

/** Ringkasan anak: ["Baris pesanan" => 3]. */
function trash_child_summary(array $row): array
{
    $payload = trash_payload($row);
    if (!$payload) {
        return [];
    }

    $labels = [
        'production_batch_targets'   => 'Target per SKU',
        'production_receipt_items'   => 'Baris penerimaan',
        'sales_order_items'          => 'Baris pesanan',
        'sales_return_items'         => 'Baris retur',
        'sales_return_inspections'   => 'Hasil pemeriksaan',
    ];

    $out = [];
    foreach (($payload['children'] ?? []) as $table => $rows) {
        $out[$labels[$table] ?? $table] = count($rows);
    }

    return $out;
}

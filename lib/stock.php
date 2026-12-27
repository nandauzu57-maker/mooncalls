<?php
/**
 * Domain stok (S4): ledger immutable + FIFO per batch produksi.
 *
 * PRINSIP
 *  - TIDAK ADA angka stok tersimpan. Saldo selalu diturunkan dari `stock_ledger`:
 *        saldo(SKU, batch, lokasi) = Σ qty IN − Σ qty OUT
 *    sehingga tidak ada nilai yang bisa "diedit manual" dan menjadi kebenaran kedua.
 *  - Stok masuk HANYA dari penerimaan produksi berkondisi GOOD
 *    (`movement_type = PRODUCTION_IN`, satu baris per SKU per batch, idempoten).
 *    Cacat & ditolak tidak pernah masuk ledger — tidak ada jalur kedua.
 *  - Setiap pengeluaran mencatat batch asal. FIFO = batch yang paling dahulu masuk
 *    dikonsumsi lebih dulu, dan satu pengeluaran boleh mengambil dari beberapa batch.
 *  - Ledger IMMUTABLE (trigger database): koreksi hanya lewat dokumen
 *    `stock_adjustments` yang menyimpan alasan + audit.
 *  - Stok tidak boleh negatif: dicek di dalam transaksi tulis (BEGIN IMMEDIATE)
 *    DAN dijaga trigger database.
 */
declare(strict_types=1);

class StockException extends RuntimeException
{
}

/** Lokasi stok. HomeStore dipakai mulai S5 (transfer), ledger sudah mendukung sejak S4. */
function stock_locations(): array
{
    return [
        'WAREHOUSE' => 'Gudang',
        'HOMESTORE' => 'HomeStore',
    ];
}

function stock_location_label(?string $location): string
{
    $map = stock_locations();

    return $map[(string) $location] ?? (string) $location;
}

/** Jenis pergerakan + arah + label (satu daftar untuk seluruh aplikasi). */
function stock_movement_types(): array
{
    return [
        'PRODUCTION_IN'  => ['label' => 'Masuk dari produksi', 'direction' => 'IN'],
        'RETURN_IN'      => ['label' => 'Masuk dari retur',    'direction' => 'IN'],
        'ADJUSTMENT_IN'  => ['label' => 'Penyesuaian tambah',  'direction' => 'IN'],
        'TRANSFER_IN'    => ['label' => 'Transfer masuk',      'direction' => 'IN'],
        'SALE'           => ['label' => 'Penjualan',           'direction' => 'OUT'],
        'ADJUSTMENT_OUT' => ['label' => 'Penyesuaian kurang',  'direction' => 'OUT'],
        'TRANSFER_OUT'   => ['label' => 'Transfer keluar',     'direction' => 'OUT'],
        'GOODS_OUT'      => ['label' => 'Barang keluar',       'direction' => 'OUT'],
    ];
}

function stock_movement_label(?string $type): string
{
    $map = stock_movement_types();

    return $map[(string) $type]['label'] ?? (string) $type;
}

function stock_movement_badge(?string $type): string
{
    $map  = stock_movement_types();
    $meta = $map[(string) $type] ?? ['label' => (string) $type, 'direction' => 'OUT'];

    return badge($meta['label'], $meta['direction'] === 'IN' ? 'ok' : 'warn');
}

/** Alasan penyesuaian stok (koreksi wajib beralasan). */
function stock_adjustment_reasons(): array
{
    return [
        'CORRECTION'   => 'Koreksi salah catat',
        'STOCK_OPNAME' => 'Hasil hitung fisik (opname)',
        'DAMAGED'      => 'Rusak / tidak layak jual',
        'LOST'         => 'Hilang',
        'OTHER'        => 'Lainnya (wajib catatan)',
    ];
}

function stock_reason_label(?string $reason): string
{
    $map = stock_adjustment_reasons();

    return $map[(string) $reason] ?? (string) $reason;
}

// --- Saldo (selalu diturunkan dari ledger) --------------------------------

/** Saldo satu SKU pada satu lokasi. */
function stock_balance(int $skuId, string $location = 'WAREHOUSE'): int
{
    return (int) db_value(
        "SELECT COALESCE(SUM(CASE WHEN direction = 'IN' THEN qty ELSE -qty END), 0)
           FROM stock_ledger WHERE sku_id = :sku AND location = :loc",
        [':sku' => $skuId, ':loc' => $location]
    );
}

/**
 * Saldo per batch untuk satu SKU — urut FIFO (batch tertua lebih dulu).
 *
 * Urutan FIFO (rancangan §14): completed_at batch (fallback batch_date), lalu seq,
 * lalu batch_id. Dipakai baik untuk tampilan maupun konsumsi FIFO.
 *
 * @return array<int,array<string,mixed>> baris: batch_id, batch_code, qty_in, qty_out,
 *                                               qty_on_hand, fifo_rank, completed_at, batch_date
 */
function stock_batch_balances(int $skuId, string $location = 'WAREHOUSE'): array
{
    $rows = db_all(
        "SELECT l.batch_id,
                b.code AS batch_code,
                b.batch_date,
                b.completed_at,
                b.seq,
                SUM(CASE WHEN l.direction = 'IN' THEN l.qty ELSE 0 END) AS qty_in,
                SUM(CASE WHEN l.direction = 'OUT' THEN l.qty ELSE 0 END) AS qty_out,
                SUM(CASE WHEN l.direction = 'IN' THEN l.qty ELSE -l.qty END) AS qty_on_hand
           FROM stock_ledger l
           LEFT JOIN production_batches b ON b.id = l.batch_id
          WHERE l.sku_id = :sku AND l.location = :loc
          GROUP BY l.batch_id
          ORDER BY COALESCE(b.completed_at, b.batch_date, '9999-12-31') ASC,
                   COALESCE(b.seq, 2147483647) ASC,
                   l.batch_id ASC",
        [':sku' => $skuId, ':loc' => $location]
    );

    // Peringkat FIFO hanya untuk lapisan yang masih bersisa — #1 = yang dipakai berikutnya.
    $rank = 0;
    foreach ($rows as $index => $row) {
        $onHand = (int) $row['qty_on_hand'];
        $rows[$index]['qty_in']      = (int) $row['qty_in'];
        $rows[$index]['qty_out']     = (int) $row['qty_out'];
        $rows[$index]['qty_on_hand'] = $onHand;
        if ($onHand > 0) {
            $rank++;
            $rows[$index]['fifo_rank'] = $rank;
        } else {
            $rows[$index]['fifo_rank'] = null;
        }
    }

    return $rows;
}

/** True bila SKU punya riwayat stok sama sekali (masuk/keluar). */
function stock_sku_has_history(int $skuId): bool
{
    return (int) db_value("SELECT COUNT(*) FROM stock_ledger WHERE sku_id = :s", [':s' => $skuId]) > 0;
}

// --- Stok masuk dari produksi --------------------------------------------

/**
 * Posting stok dari satu batch produksi yang sudah COMPLETED.
 *
 * Idempoten: tiap SKU hanya dibuatkan SATU baris PRODUCTION_IN per batch
 * (dijaga unique index `idx_stock_production_unique` + pengecekan di sini),
 * jadi memanggil ulang fungsi ini tidak pernah menggandakan stok.
 * Hanya GOOD yang diposting; cacat & ditolak tidak pernah masuk ledger.
 *
 * @return array{posted:int,skipped:int,rows:array<int,array<string,mixed>>}
 */
function stock_post_production_batch(int $batchId, ?PDO $pdo = null): array
{
    $run = static function (PDO $conn) use ($batchId): array {
        $batch = $conn->prepare("SELECT * FROM production_batches WHERE id = :id");
        $batch->execute([':id' => $batchId]);
        $row = $batch->fetch();

        if ($row === false) {
            throw new StockException('Batch produksi tidak ditemukan.');
        }
        if ($row['status'] !== 'COMPLETED') {
            throw new StockException('Stok hanya boleh dicatat dari batch yang sudah selesai (status sekarang: '
                . production_status_label((string) $row['status']) . ').');
        }

        $goods = $conn->prepare(
            "SELECT i.sku_id, SUM(i.qty_good) AS qty_good
               FROM production_receipt_items i
               JOIN production_receipts r ON r.id = i.receipt_id
              WHERE r.batch_id = :b
              GROUP BY i.sku_id
             HAVING SUM(i.qty_good) > 0"
        );
        $goods->execute([':b' => $batchId]);
        $lines = $goods->fetchAll();

        $exists = $conn->prepare(
            "SELECT 1 FROM stock_ledger
              WHERE movement_type = 'PRODUCTION_IN' AND batch_id = :b AND sku_id = :s LIMIT 1"
        );
        $insert = $conn->prepare(
            "INSERT INTO stock_ledger
                (sku_id, batch_id, location, direction, qty, movement_type,
                 source_type, source_id, ref_no, note, created_by, created_at)
             VALUES (:sku, :batch, 'WAREHOUSE', 'IN', :qty, 'PRODUCTION_IN',
                     'PRODUCTION_BATCH', :batch2, :ref, :note, :by, :at)"
        );

        $posted  = 0;
        $skipped = 0;
        $rows    = [];
        $now     = now();
        $actor   = current_user();

        foreach ($lines as $line) {
            $skuId = (int) $line['sku_id'];
            $qty   = (int) $line['qty_good'];
            if ($qty <= 0) {
                continue;
            }

            $exists->execute([':b' => $batchId, ':s' => $skuId]);
            if ($exists->fetchColumn() !== false) {
                $skipped++;
                continue;
            }

            $insert->execute([
                ':sku' => $skuId, ':batch' => $batchId, ':batch2' => $batchId,
                ':qty' => $qty, ':ref' => (string) $row['code'],
                ':note' => 'Penerimaan produksi GOOD batch ' . $row['code'],
                ':by' => $actor['id'] ?? null, ':at' => $now,
            ]);
            $posted++;
            $rows[] = ['sku_id' => $skuId, 'qty' => $qty, 'batch_id' => $batchId,
                'batch_code' => (string) $row['code']];
        }

        return ['posted' => $posted, 'skipped' => $skipped, 'rows' => $rows];
    };

    if ($pdo instanceof PDO) {
        return $run($pdo);
    }

    return db_transaction($run);
}

/**
 * Batch COMPLETED yang punya GOOD tetapi belum diposting ke stok.
 * Hanya untuk peringatan/sinkronisasi data lama — bukan sumber stok baru.
 */
function stock_unposted_batches(): array
{
    return db_all(
        "SELECT t.* FROM (
            SELECT b.id, b.code, b.completed_at,
                   (SELECT COALESCE(SUM(i.qty_good), 0)
                      FROM production_receipt_items i
                      JOIN production_receipts r ON r.id = i.receipt_id
                     WHERE r.batch_id = b.id) AS qty_good
              FROM production_batches b
             WHERE b.status = 'COMPLETED'
         ) t
         WHERE t.qty_good > 0
           AND NOT EXISTS (SELECT 1 FROM stock_ledger l
                            WHERE l.movement_type = 'PRODUCTION_IN' AND l.batch_id = t.id)
         ORDER BY t.completed_at ASC, t.id ASC"
    );
}

// --- FIFO ----------------------------------------------------------------

/**
 * Lapisan FIFO yang masih bersisa untuk satu SKU pada satu lokasi (READ-ONLY).
 * Dipakai pratinjau transfer & tampilan — tidak menulis apa pun.
 *
 * @return array<int,array{batch_id:int,batch_code:?string,qty_on_hand:int,completed_at:?string,batch_date:?string}>
 */
function stock_fifo_layers(int $skuId, string $location = 'WAREHOUSE'): array
{
    $rows = db_all(
        "SELECT l.batch_id,
                b.code AS batch_code,
                b.completed_at,
                b.batch_date,
                SUM(CASE WHEN l.direction = 'IN' THEN l.qty ELSE -l.qty END) AS qty_on_hand
           FROM stock_ledger l
           LEFT JOIN production_batches b ON b.id = l.batch_id
          WHERE l.sku_id = :sku AND l.location = :loc
          GROUP BY l.batch_id
         HAVING SUM(CASE WHEN l.direction = 'IN' THEN l.qty ELSE -l.qty END) > 0
          ORDER BY COALESCE(b.completed_at, b.batch_date, '9999-12-31') ASC,
                   COALESCE(b.seq, 2147483647) ASC,
                   l.batch_id ASC",
        [':sku' => $skuId, ':loc' => $location]
    );

    return array_map(static fn(array $row): array => [
        'batch_id'     => (int) $row['batch_id'],
        'batch_code'   => $row['batch_code'] !== null ? (string) $row['batch_code'] : null,
        'qty_on_hand'  => (int) $row['qty_on_hand'],
        'completed_at' => $row['completed_at'] !== null ? (string) $row['completed_at'] : null,
        'batch_date'   => $row['batch_date'] !== null ? (string) $row['batch_date'] : null,
    ], $rows);
}

/**
 * Rencana alokasi FIFO untuk sejumlah qty (READ-ONLY), tanpa menulis apa pun.
 * @return array{ok:bool,taken:array<int,array{batch_id:int,batch_code:?string,qty:int}>,
 *               shortfall:int,available:int}
 */
function stock_plan_fifo(int $skuId, int $qty, string $location = 'WAREHOUSE'): array
{
    $layers    = stock_fifo_layers($skuId, $location);
    $available = array_sum(array_column($layers, 'qty_on_hand'));
    $remaining = max(0, $qty);
    $taken     = [];

    foreach ($layers as $layer) {
        if ($remaining <= 0) {
            break;
        }
        $take = min((int) $layer['qty_on_hand'], $remaining);
        if ($take <= 0) {
            continue;
        }
        $taken[] = ['batch_id' => $layer['batch_id'], 'batch_code' => $layer['batch_code'], 'qty' => $take];
        $remaining -= $take;
    }

    return ['ok' => $remaining === 0, 'taken' => $taken, 'shortfall' => $remaining, 'available' => $available];
}

/**
 * Keluarkan stok dengan metode FIFO (batch tertua lebih dulu).
 *
 * Dipakai modul Stok (penyesuaian) sekarang, dan disiapkan untuk modul Penjualan (S7)
 * yang cukup memanggil fungsi ini dengan `movement_type = 'SALE'`.
 *
 * @param array{location?:string,movement_type?:string,source_type?:string,source_id?:?int,
 *              ref_no?:?string,note?:?string} $options
 * @return array{consumed:array<int,array{batch_id:int,batch_code:?string,qty:int}>,
 *               total:int,available:int,sku_id:int}
 */
function stock_consume_fifo(int $skuId, int $qty, array $options = []): array
{
    return db_transaction(fn(PDO $pdo) => stock_consume_fifo_in($pdo, $skuId, $qty, $options));
}

/**
 * Inti FIFO — WAJIB dipanggil di dalam transaksi yang sudah mengambil write-lock.
 * Dipisah supaya modul lain (penyesuaian sekarang, penjualan pada S7) dapat
 * memakainya di dalam transaksi mereka sendiri tanpa BEGIN bersarang.
 *
 * @return array{consumed:array<int,array{batch_id:int,batch_code:?string,qty:int}>,
 *               total:int,available:int,sku_id:int}
 */
function stock_consume_fifo_in(PDO $pdo, int $skuId, int $qty, array $options = []): array
{
    $skuId = (int) $skuId;
    $qty   = (int) $qty;

    if ($skuId <= 0) {
        throw new StockException('SKU tidak valid.');
    }
    if ($qty <= 0) {
        throw new StockException('Jumlah pengeluaran harus lebih besar dari 0.');
    }

    $location     = (string) ($options['location'] ?? 'WAREHOUSE');
    $movementType = (string) ($options['movement_type'] ?? 'ADJUSTMENT_OUT');
    $sourceType   = (string) ($options['source_type'] ?? 'ADJUSTMENT');
    $sourceId     = $options['source_id'] ?? null;
    $refNo        = $options['ref_no'] ?? null;
    $note         = $options['note'] ?? null;

    if (!isset(stock_locations()[$location])) {
        throw new StockException('Lokasi stok tidak dikenal.');
    }
    $types = stock_movement_types();
    if (!isset($types[$movementType]) || $types[$movementType]['direction'] !== 'OUT') {
        throw new StockException('Jenis pergerakan untuk pengeluaran tidak valid.');
    }

    // Cek stok DI DALAM transaksi tulis (write-lock sudah diambil).
    $sumStmt = $pdo->prepare(
        "SELECT COALESCE(SUM(CASE WHEN direction = 'IN' THEN qty ELSE -qty END), 0)
           FROM stock_ledger WHERE sku_id = :sku AND location = :loc"
    );
    $sumStmt->execute([':sku' => $skuId, ':loc' => $location]);
    $available = (int) $sumStmt->fetchColumn();

    if ($available < $qty) {
        throw new StockException('Stok tidak mencukupi. Tersedia ' . $available
            . ' pcs, diminta ' . $qty . ' pcs.');
    }

    $layerStmt = $pdo->prepare(
        "SELECT l.batch_id,
                b.code AS batch_code,
                SUM(CASE WHEN l.direction = 'IN' THEN l.qty ELSE -l.qty END) AS qty_on_hand
           FROM stock_ledger l
           LEFT JOIN production_batches b ON b.id = l.batch_id
          WHERE l.sku_id = :sku AND l.location = :loc
          GROUP BY l.batch_id
         HAVING SUM(CASE WHEN l.direction = 'IN' THEN l.qty ELSE -l.qty END) > 0
          ORDER BY COALESCE(b.completed_at, b.batch_date, '9999-12-31') ASC,
                   COALESCE(b.seq, 2147483647) ASC,
                   l.batch_id ASC"
    );
    $layerStmt->execute([':sku' => $skuId, ':loc' => $location]);
    $layers = $layerStmt->fetchAll();

    $insert = $pdo->prepare(
        "INSERT INTO stock_ledger
            (sku_id, batch_id, location, direction, qty, movement_type,
             source_type, source_id, ref_no, note, created_by, created_at)
         VALUES (:sku, :batch, :loc, 'OUT', :qty, :type, :source, :source_id, :ref, :note, :by, :at)"
    );

    $remaining = $qty;
    $consumed  = [];
    // v18: opsi `at` mengisi created_at ledger dengan WAKTU PERISTIWA (dipakai
    // posting penjualan historis). Default tetap waktu sekarang (perilaku lama).
    $now       = trim((string) ($options['at'] ?? ''));
    if ($now === '') {
        $now = now();
    }
    $actor     = current_user();

    foreach ($layers as $layer) {
        if ($remaining <= 0) {
            break;
        }
        $onHand = (int) $layer['qty_on_hand'];
        if ($onHand <= 0) {
            continue;
        }
        $take = min($onHand, $remaining);

        $insert->execute([
            ':sku' => $skuId, ':batch' => (int) $layer['batch_id'], ':loc' => $location,
            ':qty' => $take, ':type' => $movementType,
            ':source' => $sourceType, ':source_id' => $sourceId,
            ':ref' => $refNo, ':note' => $note,
            ':by' => $actor['id'] ?? null, ':at' => $now,
        ]);

        $consumed[] = [
            'batch_id'   => (int) $layer['batch_id'],
            'batch_code' => $layer['batch_code'] !== null ? (string) $layer['batch_code'] : null,
            'qty'        => $take,
        ];
        $remaining -= $take;
    }

    if ($remaining > 0) {
        // Tidak mungkin terjadi bila cek saldo di atas benar, tetapi jangan pernah
        // meninggalkan pengeluaran setengah jadi.
        throw new StockException('Stok tidak mencukupi untuk menyelesaikan pengeluaran ini.');
    }

    return ['consumed' => $consumed, 'total' => $qty, 'available' => $available, 'sku_id' => $skuId];
}

// --- Penyesuaian stok (satu-satunya jalur koreksi) -----------------------

function stock_adjustment_find(int $id): ?array
{
    return db_one(
        "SELECT a.*, u.name AS created_by_name
           FROM stock_adjustments a
           LEFT JOIN users u ON u.id = a.created_by
          WHERE a.id = :id",
        [':id' => $id]
    );
}

/** Nomor dokumen penyesuaian berikutnya: ADJ-0001 (monoton, tidak dipakai ulang). */
function stock_next_adjustment_code(PDO $pdo): string
{
    $stored = (int) $pdo->query("SELECT value FROM meta WHERE key = 'stock_adjustment_seq'")->fetchColumn();
    $maxCode = (int) $pdo->query(
        "SELECT COALESCE(MAX(CAST(SUBSTR(code, 5) AS INTEGER)), 0)
           FROM stock_adjustments WHERE code LIKE 'ADJ-%'"
    )->fetchColumn();

    $next = max($stored, $maxCode) + 1;

    $pdo->prepare(
        "INSERT INTO meta (key, value) VALUES ('stock_adjustment_seq', :v)
         ON CONFLICT(key) DO UPDATE SET value = excluded.value"
    )->execute([':v' => (string) $next]);

    return 'ADJ-' . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
}

/**
 * Buat dokumen penyesuaian stok.
 *
 * direction = ADD    → menambah stok pada batch tertentu (batch wajib dipilih,
 *                      karena setiap stok masuk harus jelas asalnya).
 * direction = REMOVE → mengurangi stok memakai FIFO (boleh lintas batch).
 *
 * Ledger tidak pernah diubah/dihapus; dokumen penyesuaian juga immutable.
 *
 * @return array{id:int,code:string,direction:string,qty:int,consumed:array<int,array<string,mixed>>}
 */
function stock_adjustment_create(array $input): array
{
    $skuId     = (int) ($input['sku_id'] ?? 0);
    $direction = strtoupper(trim((string) ($input['direction'] ?? 'REMOVE')));
    $reason    = strtoupper(trim((string) ($input['reason'] ?? '')));
    $note      = trim((string) ($input['note'] ?? ''));
    $date      = trim((string) ($input['adjustment_date'] ?? ''));
    $batchId   = (int) ($input['batch_id'] ?? 0);
    $location  = strtoupper(trim((string) ($input['location'] ?? 'WAREHOUSE')));

    $qty = $input['qty'] ?? '';
    $qty = is_int($qty) ? $qty : str_replace(['.', ' ', "\xC2\xA0"], '', trim((string) $qty));
    $qty = preg_match('/^\d+$/', (string) $qty) ? (int) $qty : 0;

    $sku = $skuId > 0 ? db_one(
        "SELECT s.*, p.name AS product_name FROM skus s JOIN products p ON p.id = s.product_id WHERE s.id = :id",
        [':id' => $skuId]
    ) : null;

    if (!$sku) {
        throw new StockException('SKU wajib dipilih dan harus terdaftar.');
    }
    if (!in_array($direction, ['ADD', 'REMOVE'], true)) {
        throw new StockException('Arah penyesuaian tidak dikenal.');
    }
    if (!isset(stock_locations()[$location])) {
        throw new StockException('Lokasi stok tidak dikenal.');
    }
    if (!array_key_exists($reason, stock_adjustment_reasons())) {
        throw new StockException('Alasan penyesuaian wajib dipilih.');
    }
    if ($reason === 'OTHER' && $note === '') {
        throw new StockException('Alasan "Lainnya" wajib disertai catatan.');
    }
    if ($qty <= 0) {
        throw new StockException('Jumlah penyesuaian harus lebih besar dari 0.');
    }
    if (mb_strlen($note) > 500) {
        throw new StockException('Catatan maksimal 500 karakter.');
    }

    $adjustmentDate = production_date($date);
    if ($adjustmentDate === null) {
        throw new StockException('Tanggal penyesuaian wajib diisi dengan format tanggal yang benar.');
    }

    if ($direction === 'ADD') {
        if ($batchId <= 0) {
            throw new StockException('Stok yang ditambahkan wajib menunjuk batch asal produksi.');
        }
        $batch = db_one(
            "SELECT b.*, p.id AS product_id FROM production_batches b
               JOIN products p ON p.id = b.product_id WHERE b.id = :id",
            [':id' => $batchId]
        );
        if (!$batch) {
            throw new StockException('Batch asal tidak ditemukan.');
        }
        if ((int) $batch['product_id'] !== (int) $sku['product_id']) {
            throw new StockException('Batch asal bukan milik produk SKU ini.');
        }
        if ($batch['status'] !== 'COMPLETED') {
            throw new StockException('Stok hanya bisa ditambahkan ke batch yang sudah selesai.');
        }
    }

    $result = db_transaction(function (PDO $pdo) use (
        $skuId, $sku, $direction, $reason, $note, $qty, $adjustmentDate, $batchId, $location
    ): array {
        $code = stock_next_adjustment_code($pdo);
        $now  = now();
        $actor = current_user();

        $pdo->prepare(
            "INSERT INTO stock_adjustments (code, adjustment_date, reason, note, created_by, created_at)
             VALUES (:code, :date, :reason, :note, :by, :at)"
        )->execute([
            ':code' => $code, ':date' => $adjustmentDate, ':reason' => $reason,
            ':note' => $note !== '' ? $note : null,
            ':by' => $actor['id'] ?? null, ':at' => $now,
        ]);
        $adjustmentId = (int) $pdo->lastInsertId();

        if ($direction === 'ADD') {
            $pdo->prepare(
                "INSERT INTO stock_ledger
                    (sku_id, batch_id, location, direction, qty, movement_type,
                     source_type, source_id, ref_no, note, created_by, created_at)
                 VALUES (:sku, :batch, :loc, 'IN', :qty, 'ADJUSTMENT_IN',
                         'ADJUSTMENT', :source_id, :ref, :note, :by, :at)"
            )->execute([
                ':sku' => $skuId, ':batch' => $batchId, ':loc' => $location, ':qty' => $qty,
                ':source_id' => $adjustmentId, ':ref' => $code,
                ':note' => $note !== '' ? $note : stock_reason_label($reason),
                ':by' => $actor['id'] ?? null, ':at' => $now,
            ]);

            return ['id' => $adjustmentId, 'code' => $code, 'direction' => 'ADD', 'qty' => $qty,
                'location' => $location, 'consumed' => []];
        }

        // REMOVE → FIFO di dalam transaksi yang sama (tanpa BEGIN bersarang).
        $consumed = stock_consume_fifo_in($pdo, $skuId, $qty, [
            'location' => $location,
            'movement_type' => 'ADJUSTMENT_OUT',
            'source_type' => 'ADJUSTMENT',
            'source_id' => $adjustmentId,
            'ref_no' => $code,
            'note' => $note !== '' ? $note : stock_reason_label($reason),
        ]);

        return ['id' => $adjustmentId, 'code' => $code, 'direction' => 'REMOVE',
            'qty' => $qty, 'location' => $location, 'consumed' => $consumed['consumed']];
    });

    audit_log('STOCK_ADJUSTMENT', 'inventory.stock', (string) $result['id'],
        'Penyesuaian stok ' . $result['code'] . ' (' . stock_reason_label($reason) . ') di '
        . stock_location_label($location) . ': '
        . $direction . ' ' . $qty . ' pcs ' . $sku['code']
        . ($direction === 'ADD'
            ? ' → batch ' . ($batchId)
            : ' ← FIFO dari ' . count($result['consumed']) . ' batch')
        . ($note !== '' ? ' · catatan: ' . $note : ''));

    return $result;
}

/** Baris ledger satu dokumen penyesuaian. */
function stock_adjustment_movements(int $adjustmentId): array
{
    return db_all(
        "SELECT l.*, b.code AS batch_code, s.code AS sku_code
           FROM stock_ledger l
           LEFT JOIN production_batches b ON b.id = l.batch_id
           JOIN skus s ON s.id = l.sku_id
          WHERE l.source_type = 'ADJUSTMENT' AND l.source_id = :id
          ORDER BY l.id",
        [':id' => $adjustmentId]
    );
}

// --- Daftar & riwayat ----------------------------------------------------

/**
 * Daftar SKU yang punya riwayat stok, lengkap dengan saldo (diturunkan) dan
 * sebaran per batch. Dipakai tabel utama halaman Stok.
 */
function stock_sku_rows(array $filters = []): array
{
    $where  = ["l.location = :loc"];
    $params = [':loc' => $filters['location'] ?? 'WAREHOUSE'];

    if (($filters['q'] ?? '') !== '') {
        $where[] = '(s.code LIKE :q OR p.name LIKE :q OR p.code LIKE :q OR ps.name LIKE :q
                     OR v.color LIKE :q OR v.size LIKE :q)';
        $params[':q'] = '%' . $filters['q'] . '%';
    }
    if (!empty($filters['product_id'])) {
        $where[] = 'p.id = :pid';
        $params[':pid'] = (int) $filters['product_id'];
    }

    $rows = db_all(
        "SELECT s.id AS sku_id, s.code AS sku_code, s.status AS sku_status,
                p.id AS product_id, p.name AS product_name, p.code AS product_code,
                ps.name AS series_name,
                v.color, v.size,
                SUM(CASE WHEN l.direction = 'IN' THEN l.qty ELSE -l.qty END) AS qty_on_hand,
                SUM(CASE WHEN l.direction = 'IN' THEN l.qty ELSE 0 END) AS qty_in,
                SUM(CASE WHEN l.direction = 'OUT' THEN l.qty ELSE 0 END) AS qty_out,
                COUNT(l.id) AS movement_count,
                COUNT(DISTINCT l.batch_id) AS batch_count,
                MAX(l.created_at) AS last_movement_at
           FROM stock_ledger l
           JOIN skus s ON s.id = l.sku_id
           JOIN products p ON p.id = s.product_id
           JOIN product_variants v ON v.id = s.variant_id
           LEFT JOIN product_series ps ON ps.id = p.series_id
          WHERE " . implode(' AND ', $where) . "
          GROUP BY s.id
          ORDER BY p.name COLLATE NOCASE, v.color COLLATE NOCASE, v.size COLLATE NOCASE",
        $params
    );

    $status = (string) ($filters['stock'] ?? '');
    foreach ($rows as $index => $row) {
        $rows[$index]['qty_on_hand'] = (int) $row['qty_on_hand'];
        $rows[$index]['qty_in']      = (int) $row['qty_in'];
        $rows[$index]['qty_out']     = (int) $row['qty_out'];
        $rows[$index]['batch_count'] = (int) $row['batch_count'];
        $rows[$index]['movement_count'] = (int) $row['movement_count'];
    }

    if ($status === 'available') {
        $rows = array_values(array_filter($rows, fn($r) => $r['qty_on_hand'] > 0));
    } elseif ($status === 'empty') {
        $rows = array_values(array_filter($rows, fn($r) => $r['qty_on_hand'] <= 0));
    }

    return $rows;
}

/** WHERE + params untuk riwayat pergerakan stok. */
function stock_movement_where(array $filters): array
{
    $where  = ['l.location = :loc'];
    $params = [':loc' => $filters['location'] ?? 'WAREHOUSE'];

    if (!empty($filters['sku_id'])) {
        $where[] = 'l.sku_id = :sku';
        $params[':sku'] = (int) $filters['sku_id'];
    }
    if (($filters['q'] ?? '') !== '') {
        $where[] = '(s.code LIKE :q OR b.code LIKE :q OR l.ref_no LIKE :q OR p.name LIKE :q OR l.note LIKE :q)';
        $params[':q'] = '%' . $filters['q'] . '%';
    }
    if (($filters['movement'] ?? '') !== '' && isset(stock_movement_types()[$filters['movement']])) {
        $where[] = 'l.movement_type = :mv';
        $params[':mv'] = $filters['movement'];
    }
    if (($filters['from'] ?? '') !== '') {
        $where[] = 'l.created_at >= :from';
        $params[':from'] = $filters['from'] . ' 00:00:00';
    }
    if (($filters['to'] ?? '') !== '') {
        $where[] = 'l.created_at <= :to';
        $params[':to'] = $filters['to'] . ' 23:59:59';
    }

    return ['sql' => implode(' AND ', $where), 'params' => $params];
}

function stock_movement_count(array $filters): int
{
    $where = stock_movement_where($filters);

    return (int) db_value(
        "SELECT COUNT(*) FROM stock_ledger l
           JOIN skus s ON s.id = l.sku_id
           JOIN products p ON p.id = s.product_id
           LEFT JOIN production_batches b ON b.id = l.batch_id
          WHERE " . $where['sql'],
        $where['params']
    );
}

function stock_movements(array $filters, int $limit = 30, int $offset = 0): array
{
    $where  = stock_movement_where($filters);
    $limit  = max(1, min($limit, 200));
    $offset = max(0, $offset);

    return db_all(
        "SELECT l.*, s.code AS sku_code, p.name AS product_name,
                b.code AS batch_code, u.name AS created_by_name
           FROM stock_ledger l
           JOIN skus s ON s.id = l.sku_id
           JOIN products p ON p.id = s.product_id
           LEFT JOIN production_batches b ON b.id = l.batch_id
           LEFT JOIN users u ON u.id = l.created_by
          WHERE " . $where['sql'] . "
          ORDER BY l.created_at DESC, l.id DESC
          LIMIT $limit OFFSET $offset",
        $where['params']
    );
}

/** Filter periode dari query string (tanggal valid saja). */
function stock_period_filters(): array
{
    $from = (string) ($_GET['from'] ?? '');
    $to   = (string) ($_GET['to'] ?? '');

    return [
        'from' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) ? $from : '',
        'to'   => preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) ? $to : '',
    ];
}

// --- KPI -----------------------------------------------------------------

/** Ringkasan stok untuk halaman & dashboard (semua dihitung dari ledger). */
function stock_overview(string $location = 'WAREHOUSE'): array
{
    $row = db_one(
        "SELECT COALESCE(SUM(CASE WHEN direction = 'IN' THEN qty ELSE -qty END), 0) AS on_hand,
                COALESCE(SUM(CASE WHEN direction = 'IN' THEN qty ELSE 0 END), 0) AS qty_in,
                COALESCE(SUM(CASE WHEN direction = 'OUT' THEN qty ELSE 0 END), 0) AS qty_out,
                COUNT(*) AS movements,
                COUNT(DISTINCT sku_id) AS skus,
                COUNT(DISTINCT batch_id) AS batches
           FROM stock_ledger WHERE location = :loc",
        [':loc' => $location]
    );

    $withStock = (int) db_value(
        "SELECT COUNT(*) FROM (
            SELECT sku_id FROM stock_ledger WHERE location = :loc
             GROUP BY sku_id
            HAVING SUM(CASE WHEN direction = 'IN' THEN qty ELSE -qty END) > 0
         )",
        [':loc' => $location]
    );

    return [
        'on_hand'   => (int) ($row['on_hand'] ?? 0),
        'qty_in'    => (int) ($row['qty_in'] ?? 0),
        'qty_out'   => (int) ($row['qty_out'] ?? 0),
        'movements' => (int) ($row['movements'] ?? 0),
        'skus'      => (int) ($row['skus'] ?? 0),
        'skus_with_stock' => $withStock,
        'batches'   => (int) ($row['batches'] ?? 0),
        'adjustments' => (int) db_value("SELECT COUNT(*) FROM stock_adjustments"),
    ];
}

/**
 * Opsi SKU yang punya riwayat stok pada satu lokasi
 * (dipakai form penyesuaian & form transfer).
 *
 * $withStockOnly = true → hanya SKU yang stoknya > 0 di lokasi itu.
 */
function stock_sku_options(bool $withStockOnly = false, string $location = 'WAREHOUSE'): array
{
    $rows = db_all(
        "SELECT s.id, s.code, p.name AS product_name, v.color, v.size,
                COALESCE(SUM(CASE WHEN l.direction = 'IN' THEN l.qty ELSE -l.qty END), 0) AS qty_on_hand
           FROM stock_ledger l
           JOIN skus s ON s.id = l.sku_id
           JOIN products p ON p.id = s.product_id
           JOIN product_variants v ON v.id = s.variant_id
          WHERE l.location = :loc
          GROUP BY s.id
          ORDER BY p.name COLLATE NOCASE, v.color COLLATE NOCASE, v.size COLLATE NOCASE",
        [':loc' => $location]
    );

    $options = [];
    foreach ($rows as $row) {
        $qty = (int) $row['qty_on_hand'];
        if ($withStockOnly && $qty <= 0) {
            continue;
        }
        $options[(int) $row['id']] = $row['code'] . ' · ' . $row['product_name']
            . ' (' . ($row['color'] !== '' ? $row['color'] : '—') . '/' . ($row['size'] !== '' ? $row['size'] : '—') . ')'
            . ' — ' . $qty . ' pcs';
    }

    return $options;
}

/** Batch yang boleh menjadi tujuan penambahan stok untuk satu SKU. */
function stock_batch_options(int $skuId): array
{
    $rows = db_all(
        "SELECT b.id, b.code, b.batch_date, b.completed_at,
                (SELECT COALESCE(SUM(i.qty_good), 0) FROM production_receipt_items i
                   JOIN production_receipts r ON r.id = i.receipt_id
                  WHERE r.batch_id = b.id AND i.sku_id = :s) AS qty_good,
                (SELECT COALESCE(SUM(l2.qty), 0) FROM stock_ledger l2
                  WHERE l2.batch_id = b.id AND l2.sku_id = :s AND l2.direction = 'IN') AS qty_in
           FROM production_batches b
           JOIN skus s ON s.id = :s
          WHERE b.product_id = s.product_id AND b.status = 'COMPLETED'
          ORDER BY COALESCE(b.completed_at, b.batch_date) ASC, b.seq ASC",
        [':s' => $skuId]
    );

    $options = [];
    foreach ($rows as $row) {
        $options[(int) $row['id']] = $row['code'] . ' · ' . fmt_date((string) $row['batch_date'])
            . ' · GOOD ' . (int) $row['qty_good'] . ' pcs';
    }

    return $options;
}

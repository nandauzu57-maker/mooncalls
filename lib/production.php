<?php
/**
 * Domain produksi (S3): batch per produk, banyak SKU, penerimaan bertahap.
 *
 * ATURAN YANG DITEGAKKAN
 *  - Satu batch = SATU produk, boleh berisi BANYAK SKU (target & penerimaan per SKU).
 *  - Status: DRAFT → IN_PROGRESS → COMPLETED (terkunci total) · CANCELLED sebelum ada hasil.
 *  - Target per SKU hanya boleh diubah saat DRAFT.
 *  - Penerimaan hanya boleh dicatat saat IN_PROGRESS, boleh bertahap.
 *  - Hanya jumlah BAGUS (GOOD) yang layak jual; cacat & ditolak tetap tercatat sebagai riwayat.
 *  - Produksi TIDAK menulis stok dan TIDAK membuat transaksi keuangan
 *    (stok = S4, biaya produksi = Keuangan → Pengeluaran).
 *  - Angka turunan (diterima, sisa target) SELALU dihitung dari baris penerimaan,
 *    tidak pernah disimpan sebagai kolom.
 *  - Tidak ada data contoh yang dibuat fungsi mana pun di sini.
 */
declare(strict_types=1);

class ProductionException extends RuntimeException
{
}

function production_statuses(): array
{
    return [
        'DRAFT'       => ['label' => 'Draf',           'tone' => 'muted'],
        'IN_PROGRESS' => ['label' => 'Sedang produksi', 'tone' => 'info'],
        'COMPLETED'   => ['label' => 'Selesai',        'tone' => 'ok'],
        'CANCELLED'   => ['label' => 'Dibatalkan',     'tone' => 'danger'],
    ];
}

function production_status_label(?string $status): string
{
    $map = production_statuses();

    return $map[(string) $status]['label'] ?? (string) $status;
}

function production_status_badge(?string $status): string
{
    $map  = production_statuses();
    $meta = $map[(string) $status] ?? ['label' => (string) $status, 'tone' => 'muted'];

    return badge($meta['label'], $meta['tone']);
}

/** Tanggal valid (Y-m-d). Null bila tidak valid. */
function production_date(?string $value): ?string
{
    $value = trim((string) $value);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return null;
    }
    [$y, $m, $d] = array_map('intval', explode('-', $value));

    return checkdate($m, $d, $y) ? $value : null;
}

/** Bilangan bulat >= 0 dari input teks/angka (null bila bukan angka). */
function production_int($value): ?int
{
    if (is_int($value)) {
        return $value >= 0 ? $value : null;
    }
    $value = str_replace(['.', ' ', "\xC2\xA0"], '', trim((string) $value));
    if ($value === '') {
        return 0;
    }
    if (!preg_match('/^\d+$/', $value)) {
        return null;
    }

    return (int) $value;
}

// --- Batch ---------------------------------------------------------------

function production_batch_find(int $id): ?array
{
    return db_one(
        "SELECT b.*, p.code AS product_code, p.name AS product_name, p.status AS product_status,
                s.name AS series_name,
                u.name AS created_by_name
           FROM production_batches b
           JOIN products p ON p.id = b.product_id
           LEFT JOIN product_series s ON s.id = p.series_id
           LEFT JOIN users u ON u.id = b.created_by
          WHERE b.id = :id",
        [':id' => $id]
    );
}

/** Nomor urut batch berikutnya untuk sebuah produk (per produk, mulai 1). */
function production_next_seq(int $productId): int
{
    return (int) db_value(
        "SELECT COALESCE(MAX(seq), 0) + 1 FROM production_batches WHERE product_id = :p",
        [':p' => $productId]
    );
}

/** Kode batch: <kode produk>-P01 (per produk). */
function production_batch_code(string $productCode, int $seq): string
{
    return product_normalize_code($productCode) . '-P' . str_pad((string) $seq, 2, '0', STR_PAD_LEFT);
}

/**
 * Nomor penerimaan berikutnya (global): TRM-0001.
 *
 * Memakai penghitung monoton di `meta` supaya nomor TIDAK dipakai ulang setelah
 * penerimaan dibatalkan (audit tetap terbaca jelas). Penghitung disimpan di dalam
 * transaksi pemanggil, jadi aman untuk penulisan bersamaan.
 */
function production_next_receipt_code(PDO $pdo): string
{
    $stored = (int) $pdo->query("SELECT value FROM meta WHERE key = 'production_receipt_seq'")
        ->fetchColumn();
    $maxCode = (int) $pdo->query(
        "SELECT COALESCE(MAX(CAST(SUBSTR(code, 5) AS INTEGER)), 0)
           FROM production_receipts WHERE code LIKE 'TRM-%'"
    )->fetchColumn();

    $next = max($stored, $maxCode) + 1;

    $pdo->prepare(
        "INSERT INTO meta (key, value) VALUES ('production_receipt_seq', :v)
         ON CONFLICT(key) DO UPDATE SET value = excluded.value"
    )->execute([':v' => (string) $next]);

    return 'TRM-' . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
}

/** Opsi SKU satu produk (untuk target & penerimaan). */
function production_sku_options(int $productId, bool $activeOnly = true): array
{
    $sql = "SELECT s.id, s.code, s.status, v.color, v.size
              FROM skus s
              JOIN product_variants v ON v.id = s.variant_id
             WHERE s.product_id = :p"
        . ($activeOnly ? " AND s.status = 'ACTIVE'" : '')
        . " ORDER BY v.color COLLATE NOCASE, v.size COLLATE NOCASE";

    $options = [];
    foreach (db_all($sql, [':p' => $productId]) as $row) {
        $variant = trim(($row['color'] !== '' ? $row['color'] : '—') . ' / ' . ($row['size'] !== '' ? $row['size'] : '—'));
        $options[(int) $row['id']] = $row['code'] . ' · ' . $variant;
    }

    return $options;
}

/**
 * Validasi input batch (header + target per SKU).
 * Target: array sku_id => qty (0/kosong = tidak dipakai).
 *
 * @return array{errors:array<int,string>,data:array<string,mixed>}
 */
function production_validate_batch(array $input, ?int $editId = null): array
{
    $errors = [];

    $productId = (int) ($input['product_id'] ?? 0);
    $product   = $productId > 0 ? product_find($productId) : null;
    $batchDate = production_date($input['batch_date'] ?? '');
    $targetQty = production_int($input['target_qty'] ?? '');
    $vendor    = trim((string) ($input['vendor_name'] ?? ''));
    $note      = trim((string) ($input['note'] ?? ''));

    if (!$product) {
        $errors[] = 'Produk wajib dipilih dan harus terdaftar.';
    }
    if ($batchDate === null) {
        $errors[] = 'Tanggal produksi wajib diisi dengan format tanggal yang benar.';
    }
    if ($targetQty === null) {
        $errors[] = 'Jumlah produksi (target) harus berupa angka bulat.';
        $targetQty = 0;
    } elseif ($targetQty <= 0) {
        $errors[] = 'Jumlah produksi (target) harus lebih besar dari 0.';
    }
    if (mb_strlen($vendor) > 120) {
        $errors[] = 'Nama vendor/konveksi maksimal 120 karakter.';
    }
    if (mb_strlen($note) > 500) {
        $errors[] = 'Catatan maksimal 500 karakter.';
    }
    if ($product && !production_sku_options($productId)) {
        $errors[] = 'Produk ini belum punya SKU aktif. Tambahkan varian/SKU lebih dulu di menu Produk.';
    }

    // Target per SKU.
    $targets = [];
    $rawTargets = $input['targets'] ?? [];
    if (is_array($rawTargets)) {
        foreach ($rawTargets as $skuId => $qtyRaw) {
            $skuId = (int) $skuId;
            $qty   = production_int(is_scalar($qtyRaw) ? (string) $qtyRaw : '');
            if ($qty === null) {
                $errors[] = 'Target per SKU harus berupa angka bulat.';
                continue;
            }
            if ($qty <= 0) {
                continue;   // dianggap tidak diisi
            }
            $targets[$skuId] = $qty;
        }
    }

    if ($product && $targets) {
        $allowed = production_sku_options($productId, false);
        foreach (array_keys($targets) as $skuId) {
            if (!isset($allowed[$skuId])) {
                $errors[] = 'Ada SKU target yang bukan milik produk ini.';
                break;
            }
        }
        $sum = array_sum($targets);
        if ($targetQty > 0 && $sum > $targetQty) {
            $errors[] = 'Total target per SKU (' . $sum . ') melebihi jumlah produksi (' . $targetQty . ').';
        }
    }

    return ['errors' => $errors, 'data' => [
        'product_id' => $productId,
        'batch_date' => $batchDate,
        'target_qty' => $targetQty,
        'vendor_name' => $vendor,
        'note'       => $note,
        'targets'    => $targets,
    ]];
}

/**
 * Buat batch baru (DRAFT). Bila $startNow = true, batch langsung IN_PROGRESS.
 * Mengembalikan id batch baru.
 */
function production_batch_create(array $input, bool $startNow = false): int
{
    $validated = production_validate_batch($input);
    if ($validated['errors']) {
        throw new ProductionException(implode(' ', $validated['errors']));
    }
    $data   = $validated['data'];
    $product = product_find((int) $data['product_id']);
    $actor  = current_user();

    $batchId = db_transaction(function (PDO $pdo) use ($data, $product, $startNow, $actor): int {
        $now = now();
        $seq = production_next_seq((int) $data['product_id']);

        $pdo->prepare(
            "INSERT INTO production_batches
                (code, seq, product_id, batch_date, vendor_name, target_qty, status, note,
                 created_by, created_at, updated_at)
             VALUES (:code, :seq, :product, :date, :vendor, :target, :status, :note,
                     :by, :created, :updated)"
        )->execute([
            ':code'    => production_batch_code((string) $product['code'], $seq),
            ':seq'     => $seq,
            ':product' => (int) $data['product_id'],
            ':date'    => (string) $data['batch_date'],
            ':vendor'  => $data['vendor_name'] !== '' ? (string) $data['vendor_name'] : null,
            ':target'  => (int) $data['target_qty'],
            // Selalu lahir sebagai DRAFT: target per SKU hanya boleh ditulis saat DRAFT
            // (dijaga trigger). Bila diminta langsung mulai, status diubah setelah target ditulis.
            ':status'  => 'DRAFT',
            ':note'    => $data['note'] !== '' ? (string) $data['note'] : null,
            ':by'      => $actor['id'] ?? null,
            ':created' => $now,
            ':updated' => $now,
        ]);
        $id = (int) $pdo->lastInsertId();

        production_write_targets($pdo, $id, $data['targets'], $now);

        if ($startNow) {
            $pdo->prepare("UPDATE production_batches SET status = 'IN_PROGRESS' WHERE id = :id")
                ->execute([':id' => $id]);
        }

        return $id;
    });

    $batch = production_batch_find($batchId);
    audit_log('PRODUCTION_CREATED', 'production.batches', (string) $batchId,
        'Membuat batch ' . ($batch['code'] ?? ('#' . $batchId)) . ' untuk produk '
        . $product['code'] . ' · target ' . (int) $data['target_qty'] . ' pcs'
        . ($data['targets'] ? ' · ' . count($data['targets']) . ' SKU' : '')
        . ($startNow ? ' · langsung dimulai' : ' · DRAFT'));

    return $batchId;
}

/** Tulis (ganti) target per SKU — hanya dipakai saat batch DRAFT. */
function production_write_targets(PDO $pdo, int $batchId, array $targets, ?string $now = null): void
{
    $now = $now ?? now();
    $pdo->prepare("DELETE FROM production_batch_targets WHERE batch_id = :b")->execute([':b' => $batchId]);

    if (!$targets) {
        return;
    }
    $insert = $pdo->prepare(
        "INSERT INTO production_batch_targets (batch_id, sku_id, target_qty, created_at, updated_at)
         VALUES (:batch, :sku, :qty, :created, :updated)"
    );
    foreach ($targets as $skuId => $qty) {
        $insert->execute([
            ':batch' => $batchId, ':sku' => (int) $skuId, ':qty' => (int) $qty,
            ':created' => $now, ':updated' => $now,
        ]);
    }
}

/** Ubah batch (hanya DRAFT): header + target. */
function production_batch_update(int $batchId, array $input): void
{
    $batch = production_batch_find($batchId);
    if (!$batch) {
        throw new ProductionException('Batch produksi tidak ditemukan.');
    }
    if ($batch['status'] !== 'DRAFT') {
        throw new ProductionException('Batch yang sudah dimulai tidak bisa diubah. Hanya batch DRAFT yang dapat diubah.');
    }

    $validated = production_validate_batch($input, $batchId);
    if ($validated['errors']) {
        throw new ProductionException(implode(' ', $validated['errors']));
    }
    $data = $validated['data'];

    db_transaction(function (PDO $pdo) use ($batchId, $data): void {
        $now = now();
        $pdo->prepare(
            "UPDATE production_batches
                SET batch_date = :date, vendor_name = :vendor, target_qty = :target,
                    note = :note, updated_at = :updated
              WHERE id = :id"
        )->execute([
            ':date' => (string) $data['batch_date'],
            ':vendor' => $data['vendor_name'] !== '' ? (string) $data['vendor_name'] : null,
            ':target' => (int) $data['target_qty'],
            ':note' => $data['note'] !== '' ? (string) $data['note'] : null,
            ':updated' => $now, ':id' => $batchId,
        ]);

        production_write_targets($pdo, $batchId, $data['targets'], $now);
    });

    audit_log('PRODUCTION_UPDATED', 'production.batches', (string) $batchId,
        'Mengubah batch ' . $batch['code'] . ': tanggal ' . $batch['batch_date'] . ' → ' . $data['batch_date']
        . ' · target ' . (int) $batch['target_qty'] . ' → ' . (int) $data['target_qty']
        . ' pcs · ' . count($data['targets']) . ' SKU target');
}

/** Mulai produksi: DRAFT → IN_PROGRESS (mulai menerima hasil). */
function production_batch_start(int $batchId): void
{
    $batch = production_batch_find($batchId);
    if (!$batch) {
        throw new ProductionException('Batch produksi tidak ditemukan.');
    }
    if ($batch['status'] !== 'DRAFT') {
        throw new ProductionException('Hanya batch DRAFT yang bisa dimulai (status sekarang: '
            . production_status_label($batch['status']) . ').');
    }

    db_exec("UPDATE production_batches SET status = 'IN_PROGRESS', updated_at = :at WHERE id = :id",
        [':at' => now(), ':id' => $batchId]);

    audit_log('PRODUCTION_STARTED', 'production.batches', (string) $batchId,
        'Mulai produksi batch ' . $batch['code'] . ' (target ' . (int) $batch['target_qty'] . ' pcs)');
}

/**
 * Catat penerimaan hasil produksi (boleh bertahap, bukan pengiriman stok).
 *
 * $items: array sku_id => ['good'=>int,'defective'=>int,'rejected'=>int]
 * @return array{receipt_id:int,code:string,total:int}
 */
function production_receipt_create(int $batchId, array $input): array
{
    $batch = production_batch_find($batchId);
    if (!$batch) {
        throw new ProductionException('Batch produksi tidak ditemukan.');
    }
    if ($batch['status'] !== 'IN_PROGRESS') {
        throw new ProductionException('Penerimaan hanya bisa dicatat saat batch sedang produksi. Status sekarang: '
            . production_status_label($batch['status']) . '.');
    }

    $receiptDate = production_date($input['receipt_date'] ?? '') ?? production_date(date('Y-m-d'));
    if (!empty($input['receipt_date']) && production_date($input['receipt_date']) === null) {
        throw new ProductionException('Tanggal penerimaan tidak valid.');
    }

    $note     = trim((string) ($input['note'] ?? ''));
    $rawItems = $input['items'] ?? [];
    $allowed  = production_sku_options((int) $batch['product_id'], false);

    $items = [];
    $total = 0;

    if (!is_array($rawItems)) {
        throw new ProductionException('Rincian penerimaan tidak valid.');
    }

    foreach ($rawItems as $skuId => $row) {
        $skuId = (int) $skuId;
        if (!is_array($row)) {
            continue;
        }
        $good = production_int(is_scalar($row['good'] ?? null) ? (string) $row['good'] : '');
        $def  = production_int(is_scalar($row['defective'] ?? null) ? (string) $row['defective'] : '');
        $rej  = production_int(is_scalar($row['rejected'] ?? null) ? (string) $row['rejected'] : '');

        if ($good === null || $def === null || $rej === null) {
            throw new ProductionException('Jumlah bagus/cacat/ditolak harus berupa angka bulat (tidak boleh negatif).');
        }
        $line = $good + $def + $rej;
        if ($line === 0) {
            continue;   // baris tidak diisi
        }
        if (!isset($allowed[$skuId])) {
            throw new ProductionException('Ada SKU penerimaan yang bukan milik produk batch ini.');
        }
        $items[$skuId] = ['good' => $good, 'defective' => $def, 'rejected' => $rej];
        $total += $line;
    }

    if (!$items) {
        throw new ProductionException('Isi minimal satu jumlah (bagus, cacat, atau ditolak) pada satu SKU.');
    }
    if (mb_strlen($note) > 500) {
        throw new ProductionException('Catatan penerimaan maksimal 500 karakter.');
    }

    $actor = current_user();

    $result = db_transaction(function (PDO $pdo) use ($batchId, $receiptDate, $note, $items, $actor): array {
        $now  = now();
        $code = production_next_receipt_code($pdo);

        $pdo->prepare(
            "INSERT INTO production_receipts (code, batch_id, receipt_date, note, created_by, created_at)
             VALUES (:code, :batch, :date, :note, :by, :created)"
        )->execute([
            ':code' => $code, ':batch' => $batchId, ':date' => $receiptDate,
            ':note' => $note !== '' ? $note : null,
            ':by' => $actor['id'] ?? null, ':created' => $now,
        ]);
        $receiptId = (int) $pdo->lastInsertId();

        $insert = $pdo->prepare(
            "INSERT INTO production_receipt_items
                (receipt_id, sku_id, qty_good, qty_defective, qty_rejected)
             VALUES (:receipt, :sku, :good, :defective, :rejected)"
        );
        foreach ($items as $skuId => $row) {
            $insert->execute([
                ':receipt' => $receiptId, ':sku' => (int) $skuId,
                ':good' => $row['good'], ':defective' => $row['defective'], ':rejected' => $row['rejected'],
            ]);
        }

        $pdo->prepare("UPDATE production_batches SET updated_at = :at WHERE id = :id")
            ->execute([':at' => $now, ':id' => $batchId]);

        return ['receipt_id' => $receiptId, 'code' => $code];
    });

    audit_log('PRODUCTION_RECEIVED', 'production.batches', (string) $batchId,
        'Penerimaan ' . $result['code'] . ' pada batch ' . $batch['code'] . ': ' . $total
        . ' pcs (' . count($items) . ' SKU) · stok belum berubah (stok di modul Stok)');

    return $result + ['total' => $total];
}

/**
 * Batalkan penerimaan — hanya selama batch masih IN_PROGRESS (koreksi salah input).
 * Sejak v13: dokumen dipindahkan ke Sampah Data (dapat dipulihkan selama batch
 * masih berjalan). Stok tidak pernah tersentuh oleh operasi ini.
 */
function production_receipt_delete(int $receiptId, string $reason = ''): void
{
    $receipt = db_one(
        "SELECT r.*, b.code AS batch_code, b.status AS batch_status
           FROM production_receipts r JOIN production_batches b ON b.id = r.batch_id
          WHERE r.id = :id",
        [':id' => $receiptId]
    );
    if (!$receipt) {
        throw new ProductionException('Penerimaan tidak ditemukan.');
    }
    if ($receipt['batch_status'] !== 'IN_PROGRESS') {
        throw new ProductionException('Penerimaan hanya bisa dibatalkan selama batch masih berjalan. '
            . 'Batch ' . $receipt['batch_code'] . ' sudah ' . production_status_label((string) $receipt['batch_status']) . '.');
    }

    trash_move('production_receipt', $receiptId, $reason);
}

/**
 * Selesaikan & kunci batch: IN_PROGRESS → COMPLETED.
 *
 * Di dalam transaksi yang SAMA, hasil GOOD diposting ke ledger stok
 * (satu baris `PRODUCTION_IN` per SKU, idempoten). Cacat & ditolak tidak pernah
 * masuk stok. Bila posting gagal, penyelesaian batch ikut dibatalkan (lebih baik
 * gagal daripada kehilangan jejak stok).
 */
function production_batch_complete(int $batchId): void
{
    $batch = production_batch_find($batchId);
    if (!$batch) {
        throw new ProductionException('Batch produksi tidak ditemukan.');
    }
    if ($batch['status'] !== 'IN_PROGRESS') {
        throw new ProductionException('Hanya batch yang sedang produksi yang bisa diselesaikan (status sekarang: '
            . production_status_label($batch['status']) . ').');
    }

    $summary = production_batch_summary($batchId);
    if ($summary['receipt_count'] === 0) {
        throw new ProductionException('Belum ada penerimaan hasil. Catat minimal satu penerimaan sebelum menyelesaikan batch.');
    }

    $posted = db_transaction(function (PDO $pdo) use ($batchId, $batch): array {
        $now = now();
        $st = $pdo->prepare(
            "UPDATE production_batches SET status = 'COMPLETED', completed_at = :at, updated_at = :at
              WHERE id = :id AND status = 'IN_PROGRESS'"
        );
        $st->execute([':at' => $now, ':id' => $batchId]);
        if ($st->rowCount() !== 1) {
            throw new ProductionException('Batch sudah berubah status. Muat ulang halaman.');
        }

        // Stok masuk dari GOOD — idempoten (satu baris per SKU per batch).
        return stock_post_production_batch($batchId, $pdo);
    });

    audit_log('PRODUCTION_COMPLETED', 'production.batches', (string) $batchId,
        'Batch ' . $batch['code'] . ' selesai & terkunci: ' . $summary['qty_good'] . ' bagus, '
        . $summary['qty_defective'] . ' cacat, ' . $summary['qty_rejected'] . ' ditolak'
        . ' (target ' . (int) $batch['target_qty'] . ') · hanya bagus yang layak jual');

    if ($posted['posted'] > 0) {
        audit_log('STOCK_IN_FROM_PRODUCTION', 'inventory.stock', (string) $batchId,
            'Stok masuk dari batch ' . $batch['code'] . ': ' . $posted['posted'] . ' SKU, '
            . array_sum(array_map(fn($r) => (int) $r['qty'], $posted['rows'])) . ' pcs GOOD'
            . ' (cacat & ditolak tidak masuk stok)');
    }
}

/** Batalkan batch — hanya bila belum ada hasil (DRAFT atau IN_PROGRESS tanpa penerimaan). */
function production_batch_cancel(int $batchId): void
{
    $batch = production_batch_find($batchId);
    if (!$batch) {
        throw new ProductionException('Batch produksi tidak ditemukan.');
    }
    if (in_array($batch['status'], ['COMPLETED', 'CANCELLED'], true)) {
        throw new ProductionException('Batch yang sudah ' . production_status_label($batch['status'])
            . ' tidak bisa dibatalkan.');
    }
    $summary = production_batch_summary($batchId);
    if ($summary['receipt_count'] > 0) {
        throw new ProductionException('Batch ini sudah punya penerimaan hasil. Hapus penerimaannya dulu '
            . '(selama masih berjalan) bila memang salah input.');
    }

    db_exec("UPDATE production_batches SET status = 'CANCELLED', updated_at = :at WHERE id = :id",
        [':at' => now(), ':id' => $batchId]);

    audit_log('PRODUCTION_CANCELLED', 'production.batches', (string) $batchId,
        'Membatalkan batch ' . $batch['code'] . ' (belum ada penerimaan hasil)');
}

/**
 * Hapus batch — hanya DRAFT. Sejak v13 dipindahkan ke Sampah Data
 * (target per SKU ikut tersimpan di potret), bukan dihapus permanen.
 */
function production_batch_delete(int $batchId, string $reason = ''): void
{
    $batch = production_batch_find($batchId);
    if (!$batch) {
        throw new ProductionException('Batch produksi tidak ditemukan.');
    }
    if ($batch['status'] !== 'DRAFT') {
        throw new ProductionException('Hanya batch DRAFT yang bisa dihapus. Batch berjalan dibatalkan, '
            . 'batch selesai bersifat final.');
    }

    trash_move('production_batch', $batchId, $reason);
}

// --- Angka turunan -------------------------------------------------------

/**
 * Baris per SKU untuk satu batch: target & hasil per kondisi.
 * Hanya SKU yang punya target atau hasil (tidak menampilkan seluruh katalog).
 */
function production_batch_lines(int $batchId): array
{
    $batch = production_batch_find($batchId);
    if (!$batch) {
        return [];
    }

    return db_all(
        "SELECT s.id AS sku_id, s.code AS sku_code, s.status AS sku_status, v.color, v.size,
                COALESCE((SELECT t.target_qty FROM production_batch_targets t
                           WHERE t.batch_id = :b AND t.sku_id = s.id), 0) AS target_qty,
                COALESCE((SELECT SUM(i.qty_good) FROM production_receipt_items i
                            JOIN production_receipts r ON r.id = i.receipt_id
                           WHERE r.batch_id = :b AND i.sku_id = s.id), 0) AS qty_good,
                COALESCE((SELECT SUM(i.qty_defective) FROM production_receipt_items i
                            JOIN production_receipts r ON r.id = i.receipt_id
                           WHERE r.batch_id = :b AND i.sku_id = s.id), 0) AS qty_defective,
                COALESCE((SELECT SUM(i.qty_rejected) FROM production_receipt_items i
                            JOIN production_receipts r ON r.id = i.receipt_id
                           WHERE r.batch_id = :b AND i.sku_id = s.id), 0) AS qty_rejected
           FROM skus s
           JOIN product_variants v ON v.id = s.variant_id
          WHERE s.product_id = :p
            AND (EXISTS (SELECT 1 FROM production_batch_targets t2
                          WHERE t2.batch_id = :b AND t2.sku_id = s.id)
              OR EXISTS (SELECT 1 FROM production_receipt_items i2
                           JOIN production_receipts r2 ON r2.id = i2.receipt_id
                          WHERE r2.batch_id = :b AND i2.sku_id = s.id))
          ORDER BY v.color COLLATE NOCASE, v.size COLLATE NOCASE",
        [':b' => $batchId, ':p' => (int) $batch['product_id']]
    );
}

/**
 * Ringkasan satu batch (semua angka dihitung, tidak disimpan).
 * @return array{target_qty:int,target_sku:int,qty_good:int,qty_defective:int,qty_rejected:int,
 *               qty_total:int,receipt_count:int,sku_count:int}
 */
function production_batch_summary(int $batchId): array
{
    $row = db_one(
        "SELECT
            COALESCE((SELECT SUM(qty_good) FROM production_receipt_items i
                        JOIN production_receipts r ON r.id = i.receipt_id
                       WHERE r.batch_id = :b), 0) AS qty_good,
            COALESCE((SELECT SUM(qty_defective) FROM production_receipt_items i
                        JOIN production_receipts r ON r.id = i.receipt_id
                       WHERE r.batch_id = :b), 0) AS qty_defective,
            COALESCE((SELECT SUM(qty_rejected) FROM production_receipt_items i
                        JOIN production_receipts r ON r.id = i.receipt_id
                       WHERE r.batch_id = :b), 0) AS qty_rejected,
            (SELECT COUNT(*) FROM production_receipts WHERE batch_id = :b) AS receipt_count,
            COALESCE((SELECT SUM(target_qty) FROM production_batch_targets WHERE batch_id = :b), 0) AS target_sku,
            (SELECT COUNT(*) FROM production_receipt_items i
                JOIN production_receipts r ON r.id = i.receipt_id
               WHERE r.batch_id = :b) AS sku_count",
        [':b' => $batchId]
    );

    $batch = db_one("SELECT target_qty FROM production_batches WHERE id = :id", [':id' => $batchId]);

    $good = (int) ($row['qty_good'] ?? 0);
    $def  = (int) ($row['qty_defective'] ?? 0);
    $rej  = (int) ($row['qty_rejected'] ?? 0);

    return [
        'target_qty'    => (int) ($batch['target_qty'] ?? 0),
        'target_sku'    => (int) ($row['target_sku'] ?? 0),
        'qty_good'      => $good,
        'qty_defective' => $def,
        'qty_rejected'  => $rej,
        'qty_total'     => $good + $def + $rej,
        'receipt_count' => (int) ($row['receipt_count'] ?? 0),
        'sku_count'     => (int) ($row['sku_count'] ?? 0),
    ];
}

/** Semua penerimaan satu batch, masing-masing dengan barisnya. */
function production_receipts(int $batchId): array
{
    $receipts = db_all(
        "SELECT r.*, u.name AS created_by_name
           FROM production_receipts r
           LEFT JOIN users u ON u.id = r.created_by
          WHERE r.batch_id = :b
          ORDER BY r.receipt_date ASC, r.id ASC",
        [':b' => $batchId]
    );

    if (!$receipts) {
        return [];
    }

    $ids = array_map(fn($row) => (int) $row['id'], $receipts);
    $in  = implode(',', array_fill(0, count($ids), '?'));

    $items = db_all(
        "SELECT i.*, s.code AS sku_code, v.color, v.size
           FROM production_receipt_items i
           JOIN skus s ON s.id = i.sku_id
           JOIN product_variants v ON v.id = s.variant_id
          WHERE i.receipt_id IN ($in)
          ORDER BY v.color COLLATE NOCASE, v.size COLLATE NOCASE",
        $ids
    );

    $byReceipt = [];
    foreach ($items as $item) {
        $byReceipt[(int) $item['receipt_id']][] = $item;
    }
    foreach ($receipts as $index => $receipt) {
        $receipts[$index]['items'] = $byReceipt[(int) $receipt['id']] ?? [];
        $receipts[$index]['total'] = array_sum(array_map(
            fn($i) => (int) $i['qty_good'] + (int) $i['qty_defective'] + (int) $i['qty_rejected'],
            $receipts[$index]['items']
        ));
    }

    return $receipts;
}

/** Rekap jumlah bagus yang layak jual — dipakai modul Stok (S4) nanti. */
function production_good_totals(?int $batchId = null): array
{
    if ($batchId === null) {
        return db_all(
            "SELECT b.id AS batch_id, b.code AS batch_code, b.product_id,
                    s.id AS sku_id, s.code AS sku_code,
                    SUM(i.qty_good) AS qty_good
               FROM production_receipt_items i
               JOIN production_receipts r ON r.id = i.receipt_id
               JOIN production_batches b ON b.id = r.batch_id
               JOIN skus s ON s.id = i.sku_id
              WHERE b.status = 'COMPLETED'
              GROUP BY b.id, s.id
              HAVING SUM(i.qty_good) > 0
              ORDER BY b.id, s.code"
        );
    }

    return db_all(
        "SELECT i.sku_id, s.code AS sku_code, SUM(i.qty_good) AS qty_good
           FROM production_receipt_items i
           JOIN production_receipts r ON r.id = i.receipt_id
           JOIN skus s ON s.id = i.sku_id
          WHERE r.batch_id = :b
          GROUP BY i.sku_id
          HAVING SUM(i.qty_good) > 0
          ORDER BY s.code",
        [':b' => $batchId]
    );
}

/** KPI halaman produksi (semua dihitung dari tabel, tidak ada angka tersimpan). */
function production_overview(): array
{
    $byStatus = [];
    foreach (db_all("SELECT status, COUNT(*) AS c FROM production_batches GROUP BY status") as $row) {
        $byStatus[(string) $row['status']] = (int) $row['c'];
    }

    $totals = db_one(
        "SELECT COALESCE(SUM(qty_good),0) AS good,
                COALESCE(SUM(qty_defective),0) AS defective,
                COALESCE(SUM(qty_rejected),0) AS rejected
           FROM production_receipt_items"
    );

    return [
        'total'     => array_sum($byStatus),
        'draft'     => $byStatus['DRAFT'] ?? 0,
        'running'   => $byStatus['IN_PROGRESS'] ?? 0,
        'completed' => $byStatus['COMPLETED'] ?? 0,
        'cancelled' => $byStatus['CANCELLED'] ?? 0,
        'good'      => (int) ($totals['good'] ?? 0),
        'defective' => (int) ($totals['defective'] ?? 0),
        'rejected'  => (int) ($totals['rejected'] ?? 0),
    ];
}

/** Simpan biaya batch untuk kalkulasi HPP otomatis. */
function production_batch_cost_save(int $batchId, array $input): void
{
    $batch = db_one("SELECT id, status FROM production_batches WHERE id = :id", [':id' => $batchId]);
    if (!$batch) throw new ProductionException('Batch produksi tidak ditemukan.');
    if ((string) $batch['status'] === 'COMPLETED') {
        throw new ProductionException('Biaya batch yang sudah selesai terkunci.');
    }
    $fields = ['material', 'labor', 'overhead', 'shipping', 'other'];
    $minor = [];
    foreach ($fields as $field) {
        $parsed = money_minor_parse((string) ($input[$field] ?? '0'), true);
        if (!$parsed['ok']) throw new ProductionException('Biaya ' . $field . ' tidak valid.');
        $minor[$field] = (int) $parsed['minor'];
    }
    $now = now();
    $actor = current_user();
    db()->prepare(
        "INSERT INTO production_batch_costs
         (batch_id, material_minor, labor_minor, overhead_minor, shipping_minor, other_minor, note, created_by, created_at, updated_at)
         VALUES (:batch, :material, :labor, :overhead, :shipping, :other, :note, :by, :created, :updated)
         ON CONFLICT(batch_id) DO UPDATE SET
          material_minor=excluded.material_minor, labor_minor=excluded.labor_minor,
          overhead_minor=excluded.overhead_minor, shipping_minor=excluded.shipping_minor,
          other_minor=excluded.other_minor, note=excluded.note, updated_at=excluded.updated_at"
    )->execute([
        ':batch' => $batchId, ':material' => $minor['material'], ':labor' => $minor['labor'],
        ':overhead' => $minor['overhead'], ':shipping' => $minor['shipping'], ':other' => $minor['other'],
        ':note' => trim((string) ($input['note'] ?? '')) ?: null,
        ':by' => $actor['id'] ?? null, ':created' => $now, ':updated' => $now,
    ]);
}

function production_batch_cost_find(int $batchId): ?array
{
    return db_one("SELECT * FROM production_batch_costs WHERE batch_id = :id", [':id' => $batchId]);
}

/** Produk yang bisa dipakai membuat batch (punya minimal satu SKU). */
function production_product_options(bool $activeOnly = true): array
{
    $sql = "SELECT p.id, p.code, p.name, p.status,
                   (SELECT COUNT(*) FROM skus s WHERE s.product_id = p.id) AS sku_count
              FROM products p"
        . ($activeOnly ? " WHERE p.status = 'ACTIVE'" : '')
        . " ORDER BY p.name COLLATE NOCASE";

    $options = [];
    foreach (db_all($sql) as $row) {
        if ((int) $row['sku_count'] === 0) {
            continue;
        }
        $options[(int) $row['id']] = $row['name'] . ' (' . $row['code'] . ') · '
            . (int) $row['sku_count'] . ' SKU';
    }

    return $options;
}

<?php
/**
 * Domain transfer stok (S5): WAREHOUSE → HOMESTORE.
 *
 * ATURAN YANG DITEGAKKAN
 *  - HomeStore adalah LOKASI stok yang sama perusahaannya, bukan entitas kedua.
 *    Total stok perusahaan TIDAK berubah karena transfer.
 *  - Transfer hanya WAREHOUSE → HOMESTORE pada tahap ini (tidak ada transfer bebas).
 *  - Stok yang dipindahkan diambil dengan FIFO dari batch yang ada di WAREHOUSE;
 *    satu dokumen boleh memuat beberapa SKU dan satu SKU boleh berasal dari
 *    beberapa batch.
 *  - Setiap pemindahan menulis DUA baris ledger per (SKU, batch): TRANSFER_OUT dari
 *    lokasi asal dan TRANSFER_IN ke lokasi tujuan, di dalam SATU transaksi.
 *    Rincian batch asal karena itu tetap tertelusur di `stock_ledger`.
 *  - Stok kurang (di lokasi mana pun) → seluruh dokumen dibatalkan.
 *  - Transfer TIDAK membuat pemasukan, pengeluaran, penjualan, atau baris keuangan.
 *  - Dokumen transfer immutable (trigger); koreksi memakai Stock Adjustment (S4)
 *    pada lokasi yang ingin diperbaiki, dengan alasan + audit.
 *  - Anti dobel: `submit_token` UNIQUE + unique index ledger per (dokumen, SKU, batch, arah).
 */
declare(strict_types=1);

class TransferException extends RuntimeException
{
}

/** Arah transfer yang diizinkan pada tahap ini. */
function transfer_routes(): array
{
    return [
        'WAREHOUSE>HOMESTORE' => [
            'from'  => 'WAREHOUSE',
            'to'    => 'HOMESTORE',
            'label' => 'Gudang → HomeStore',
        ],
    ];
}

/** Nomor dokumen transfer berikutnya: TRF-0001 (monoton, tidak dipakai ulang). */
function transfer_next_code(PDO $pdo): string
{
    $stored = (int) $pdo->query("SELECT value FROM meta WHERE key = 'stock_transfer_seq'")->fetchColumn();
    $maxCode = (int) $pdo->query(
        "SELECT COALESCE(MAX(CAST(SUBSTR(code, 5) AS INTEGER)), 0)
           FROM stock_transfers WHERE code LIKE 'TRF-%'"
    )->fetchColumn();

    $next = max($stored, $maxCode) + 1;

    $pdo->prepare(
        "INSERT INTO meta (key, value) VALUES ('stock_transfer_seq', :v)
         ON CONFLICT(key) DO UPDATE SET value = excluded.value"
    )->execute([':v' => (string) $next]);

    return 'TRF-' . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
}

/**
 * Normalisasi & validasi baris input transfer.
 *
 * $rawLines bentuknya: [sku_id => qty] (qty 0/kosong diabaikan), atau
 * [['sku_id'=>..,'qty'=>..], ...] — keduanya diterima.
 *
 * @return array{errors:array<int,string>,lines:array<int,array{sku_id:int,qty:int}>}
 */
function transfer_validate_lines(array $rawLines): array
{
    $errors = [];
    $lines  = [];

    foreach ($rawLines as $key => $value) {
        if (is_array($value)) {
            $skuId = (int) ($value['sku_id'] ?? 0);
            $qtyRaw = $value['qty'] ?? '';
        } else {
            $skuId  = (int) $key;
            $qtyRaw = $value;
        }

        if (is_int($qtyRaw)) {
            $qty = $qtyRaw;
        } else {
            $clean = str_replace(['.', ' ', "\xC2\xA0"], '', trim((string) $qtyRaw));
            $qty   = preg_match('/^\d+$/', $clean) ? (int) $clean : null;
        }

        if ($qtyRaw === '' || $qtyRaw === null) {
            continue;   // baris kosong
        }
        if ($qty === null) {
            $errors[] = 'Jumlah pada salah satu baris bukan angka bulat.';
            continue;
        }
        if ($qty < 0) {
            $errors[] = 'Jumlah transfer tidak boleh negatif.';
            continue;
        }
        if ($qty === 0) {
            continue;   // dianggap tidak diisi
        }
        if ($skuId <= 0) {
            $errors[] = 'Baris dengan jumlah terisi harus memilih SKU.';
            continue;
        }

        $sku = db_one(
            "SELECT s.id, s.code, s.status, p.name AS product_name
               FROM skus s JOIN products p ON p.id = s.product_id WHERE s.id = :id",
            [':id' => $skuId]
        );
        if (!$sku) {
            $errors[] = 'Ada SKU yang tidak dikenal.';
            continue;
        }
        if (isset($lines[$skuId])) {
            $errors[] = 'SKU ' . $sku['code'] . ' muncul lebih dari sekali dalam satu dokumen.';
            continue;
        }

        $lines[$skuId] = ['sku_id' => $skuId, 'qty' => $qty];
    }

    if (!$lines && !$errors) {
        $errors[] = 'Isi minimal satu SKU dengan jumlah lebih besar dari 0.';
    }

    return ['errors' => $errors, 'lines' => array_values($lines)];
}

/**
 * Pratinjau transfer (READ-ONLY): stok asal, alokasi FIFO per batch, dan stok
 * sesudah transfer di kedua lokasi. Tidak menulis apa pun.
 *
 * @return array{ok:bool,error:?string,lines:array<int,array<string,mixed>>,
 *               total_qty:int,total_skus:int,from:string,to:string}
 */
function transfer_preview(array $input): array
{
    $routeKey = (string) ($input['route'] ?? 'WAREHOUSE>HOMESTORE');
    $route    = transfer_routes()[$routeKey] ?? transfer_routes()['WAREHOUSE>HOMESTORE'];
    $date     = production_date($input['transfer_date'] ?? '');
    $note     = trim((string) ($input['note'] ?? ''));

    $validated = transfer_validate_lines(is_array($input['lines'] ?? null) ? $input['lines'] : []);
    if ($validated['errors']) {
        return ['ok' => false, 'error' => implode(' ', $validated['errors']), 'lines' => [],
            'total_qty' => 0, 'total_skus' => 0, 'from' => $route['from'], 'to' => $route['to']];
    }
    if ($date === null) {
        return ['ok' => false, 'error' => 'Tanggal transfer wajib diisi dengan format tanggal yang benar.',
            'lines' => [], 'total_qty' => 0, 'total_skus' => 0, 'from' => $route['from'], 'to' => $route['to']];
    }
    if (mb_strlen($note) > 500) {
        return ['ok' => false, 'error' => 'Catatan maksimal 500 karakter.', 'lines' => [],
            'total_qty' => 0, 'total_skus' => 0, 'from' => $route['from'], 'to' => $route['to']];
    }

    $rows  = [];
    $total = 0;
    $fatal = [];

    foreach ($validated['lines'] as $line) {
        $sku = db_one(
            "SELECT s.id, s.code, s.status, p.name AS product_name,
                    v.color, v.size
               FROM skus s
               JOIN products p ON p.id = s.product_id
               JOIN product_variants v ON v.id = s.variant_id
              WHERE s.id = :id",
            [':id' => $line['sku_id']]
        );
        if (!$sku) {
            $fatal[] = 'Ada SKU yang tidak dikenal.';
            continue;
        }

        $plan = stock_plan_fifo($line['sku_id'], $line['qty'], $route['from']);
        if (!$plan['ok']) {
            $fatal[] = 'Stok ' . stock_location_label($route['from']) . ' untuk SKU '
                . $sku['code'] . ' tidak mencukupi: tersedia ' . $plan['available']
                . ' pcs, diminta ' . $line['qty'] . ' pcs.';
        }

        $rows[] = [
            'sku_id'       => (int) $sku['id'],
            'sku_code'     => (string) $sku['code'],
            'product_name' => (string) $sku['product_name'],
            'color'        => (string) $sku['color'],
            'size'         => (string) $sku['size'],
            'qty'          => (int) $line['qty'],
            'available'    => (int) $plan['available'],
            'allocations'  => $plan['taken'],
            'from_after'   => (int) $plan['available'] - (int) $line['qty'],
            'to_before'    => stock_balance((int) $sku['id'], $route['to']),
            'to_after'     => stock_balance((int) $sku['id'], $route['to']) + (int) $line['qty'],
        ];
        $total += (int) $line['qty'];
    }

    if ($fatal) {
        return ['ok' => false, 'error' => implode(' ', $fatal), 'lines' => $rows,
            'total_qty' => $total, 'total_skus' => count($rows), 'from' => $route['from'], 'to' => $route['to']];
    }

    return ['ok' => true, 'error' => null, 'lines' => $rows, 'total_qty' => $total,
        'total_skus' => count($rows), 'from' => $route['from'], 'to' => $route['to']];
}

/**
 * Simpan dokumen transfer.
 *
 * Satu transaksi:
 *   1. simpan header + baris,
 *   2. untuk setiap SKU: ambil FIFO dari lokasi asal (TRANSFER_OUT),
 *   3. untuk setiap batch yang terpakai: tulis TRANSFER_IN ke lokasi tujuan.
 * Bila salah satu langkah gagal → seluruh dokumen dibatalkan (tidak ada transfer sebagian).
 *
 * Idempoten lewat `submit_token` UNIQUE: token yang sama tidak menghasilkan dokumen kedua.
 *
 * @return array{id:int,code:string,lines:int,total_qty:int,token:string}
 */
function transfer_create(array $input, string $submitToken): array
{
    $submitToken = trim($submitToken);
    if (!preg_match('/^[a-f0-9]{32,64}$/', $submitToken)) {
        throw new TransferException('Token formulir tidak valid. Muat ulang halaman lalu coba lagi.');
    }

    $routeKey = (string) ($input['route'] ?? 'WAREHOUSE>HOMESTORE');
    $route    = transfer_routes()[$routeKey] ?? null;
    if ($route === null) {
        throw new TransferException('Arah transfer tidak diizinkan. Pada tahap ini hanya Gudang → HomeStore.');
    }

    $date = production_date($input['transfer_date'] ?? '');
    if ($date === null) {
        throw new TransferException('Tanggal transfer wajib diisi dengan format tanggal yang benar.');
    }

    $note      = trim((string) ($input['note'] ?? ''));
    if (mb_strlen($note) > 500) {
        throw new TransferException('Catatan maksimal 500 karakter.');
    }

    $validated = transfer_validate_lines(is_array($input['lines'] ?? null) ? $input['lines'] : []);
    if ($validated['errors']) {
        throw new TransferException(implode(' ', $validated['errors']));
    }
    $lines = $validated['lines'];

    // Cek ketersediaan di lokasi asal sebelum menulis apa pun: satu SKU kurang
    // membatalkan SELURUH dokumen (tidak ada transfer sebagian).
    foreach ($lines as $line) {
        $sku = db_one(
            "SELECT s.code FROM skus s JOIN products p ON p.id = s.product_id WHERE s.id = :id",
            [':id' => (int) $line['sku_id']]
        );
        $available = stock_balance((int) $line['sku_id'], $route['from']);
        if ($available < (int) $line['qty']) {
            throw new TransferException('Stok ' . stock_location_label($route['from'])
                . ' untuk SKU ' . ($sku['code'] ?? ('#' . $line['sku_id'])) . ' tidak mencukupi: tersedia '
                . $available . ' pcs, diminta ' . (int) $line['qty'] . ' pcs. '
                . 'Tidak ada stok yang dipindahkan.');
        }
    }

    // Token yang sudah pernah dipakai → jangan buat dokumen kedua (idempoten).
    $existing = db_one("SELECT id, code FROM stock_transfers WHERE submit_token = :t", [':t' => $submitToken]);
    if ($existing) {
        return ['id' => (int) $existing['id'], 'code' => (string) $existing['code'],
            'lines' => count($lines), 'total_qty' => array_sum(array_column($lines, 'qty')),
            'token' => $submitToken, 'duplicate' => true];
    }

    $actor = current_user();

    try {
    $result = db_transaction(function (PDO $pdo) use ($lines, $date, $note, $route, $submitToken, $actor): array {
        $code = transfer_next_code($pdo);
        $now  = now();

        $pdo->prepare(
            "INSERT INTO stock_transfers
                (code, transfer_date, from_location, to_location, note, submit_token, created_by, created_at)
             VALUES (:code, :date, :from, :to, :note, :token, :by, :at)"
        )->execute([
            ':code' => $code, ':date' => $date,
            ':from' => $route['from'], ':to' => $route['to'],
            ':note' => $note !== '' ? $note : null,
            ':token' => $submitToken,
            ':by' => $actor['id'] ?? null, ':at' => $now,
        ]);
        $transferId = (int) $pdo->lastInsertId();

        $insertItem = $pdo->prepare(
            "INSERT INTO stock_transfer_items (transfer_id, sku_id, qty, created_at)
             VALUES (:transfer, :sku, :qty, :at)"
        );
        $move = $pdo->prepare(
            "INSERT INTO stock_ledger
                (sku_id, batch_id, location, direction, qty, movement_type,
                 source_type, source_id, ref_no, note, created_by, created_at)
             VALUES (:sku, :batch, :loc, :direction, :qty, :type,
                     'TRANSFER', :transfer, :ref, :note, :by, :at)"
        );

        $totalQty    = 0;
        $batchCount  = 0;

        foreach ($lines as $line) {
            $skuId = (int) $line['sku_id'];
            $qty   = (int) $line['qty'];

            $insertItem->execute([':transfer' => $transferId, ':sku' => $skuId,
                ':qty' => $qty, ':at' => $now]);

            // FIFO dari lokasi asal (cek stok dilakukan di dalam transaksi ini).
            $consumed = stock_consume_fifo_in($pdo, $skuId, $qty, [
                'location'      => $route['from'],
                'movement_type' => 'TRANSFER_OUT',
                'source_type'   => 'TRANSFER',
                'source_id'     => $transferId,
                'ref_no'        => $code,
                'note'          => 'Transfer ke ' . stock_location_label($route['to'])
                    . ($note !== '' ? ' · ' . $note : ''),
            ]);

            // Pasangkan setiap batch yang terpakai dengan baris TRANSFER_IN
            // di lokasi tujuan → batch asal tetap tertelusur di HomeStore.
            foreach ($consumed['consumed'] as $layer) {
                $move->execute([
                    ':sku' => $skuId, ':batch' => (int) $layer['batch_id'],
                    ':loc' => $route['to'], ':direction' => 'IN',
                    ':qty' => (int) $layer['qty'], ':type' => 'TRANSFER_IN',
                    ':transfer' => $transferId, ':ref' => $code,
                    ':note' => 'Transfer dari ' . stock_location_label($route['from']),
                    ':by' => $actor['id'] ?? null, ':at' => $now,
                ]);
                $batchCount++;
            }

            $totalQty += $qty;
        }

        return ['id' => $transferId, 'code' => $code, 'lines' => count($lines),
            'total_qty' => $totalQty, 'batches' => $batchCount, 'token' => $submitToken];
    });

    } catch (StockException $e) {
        // Stok berubah di antara pengecekan dan penulisan → seluruh dokumen dibatalkan.
        throw new TransferException('Transfer dibatalkan: ' . $e->getMessage()
            . ' Tidak ada stok yang dipindahkan.');
    }

    audit_log('STOCK_TRANSFER', 'inventory.stock', (string) $result['id'],
        'Transfer ' . $result['code'] . ' ' . stock_location_label($route['from']) . ' → '
        . stock_location_label($route['to']) . ': ' . $result['lines'] . ' SKU, '
        . $result['total_qty'] . ' pcs, ' . $result['batches'] . ' batch asal · total stok perusahaan tetap'
        . ($note !== '' ? ' · catatan: ' . $note : ''));

    return $result;
}

// --- Data & tampilan ------------------------------------------------------

function transfer_find(int $id): ?array
{
    return db_one(
        "SELECT t.*, u.name AS created_by_name
           FROM stock_transfers t
           LEFT JOIN users u ON u.id = t.created_by
          WHERE t.id = :id",
        [':id' => $id]
    );
}

/** Baris SKU satu dokumen transfer (qty dari dokumen, bukan dari ledger). */
function transfer_items(int $transferId): array
{
    return db_all(
        "SELECT i.*, s.code AS sku_code, p.name AS product_name, v.color, v.size,
                (SELECT COALESCE(SUM(l.qty), 0) FROM stock_ledger l
                  WHERE l.source_type = 'TRANSFER' AND l.source_id = i.transfer_id
                    AND l.sku_id = i.sku_id AND l.direction = 'OUT') AS qty_out,
                (SELECT COALESCE(SUM(l.qty), 0) FROM stock_ledger l
                  WHERE l.source_type = 'TRANSFER' AND l.source_id = i.transfer_id
                    AND l.sku_id = i.sku_id AND l.direction = 'IN') AS qty_in
           FROM stock_transfer_items i
           JOIN skus s ON s.id = i.sku_id
           JOIN products p ON p.id = s.product_id
           JOIN product_variants v ON v.id = s.variant_id
          WHERE i.transfer_id = :t
          ORDER BY p.name COLLATE NOCASE, v.color COLLATE NOCASE, v.size COLLATE NOCASE",
        [':t' => $transferId]
    );
}

/** Rincian batch asal sebuah transfer, diambil dari ledger (sumber kebenaran). */
function transfer_batches(int $transferId): array
{
    return db_all(
        "SELECT l.sku_id, s.code AS sku_code, l.location, l.direction, l.qty,
                l.batch_id, b.code AS batch_code, b.completed_at, b.batch_date
           FROM stock_ledger l
           JOIN skus s ON s.id = l.sku_id
           LEFT JOIN production_batches b ON b.id = l.batch_id
          WHERE l.source_type = 'TRANSFER' AND l.source_id = :t
          ORDER BY s.code, l.direction DESC, COALESCE(b.completed_at, b.batch_date) ASC",
        [':t' => $transferId]
    );
}

/** WHERE + params untuk daftar transfer. */
function transfer_where(array $filters): array
{
    $where  = [];
    $params = [];

    if (($filters['q'] ?? '') !== '') {
        $where[] = '(t.code LIKE :q OR t.note LIKE :q
                     OR EXISTS (SELECT 1 FROM stock_transfer_items i
                                 JOIN skus s ON s.id = i.sku_id
                                 JOIN products p ON p.id = s.product_id
                                WHERE i.transfer_id = t.id
                                  AND (s.code LIKE :q OR p.name LIKE :q)))';
        $params[':q'] = '%' . $filters['q'] . '%';
    }
    if (($filters['sku_id'] ?? 0) > 0) {
        $where[] = 'EXISTS (SELECT 1 FROM stock_transfer_items i2
                             WHERE i2.transfer_id = t.id AND i2.sku_id = :sku)';
        $params[':sku'] = (int) $filters['sku_id'];
    }
    if (($filters['from'] ?? '') !== '') {
        $where[] = 't.transfer_date >= :from';
        $params[':from'] = $filters['from'];
    }
    if (($filters['to'] ?? '') !== '') {
        $where[] = 't.transfer_date <= :to';
        $params[':to'] = $filters['to'];
    }

    return ['sql' => $where ? implode(' AND ', $where) : '', 'params' => $params];
}

function transfer_count(array $filters): int
{
    $where = transfer_where($filters);

    return (int) db_value(
        "SELECT COUNT(*) FROM stock_transfers t" . ($where['sql'] !== '' ? ' WHERE ' . $where['sql'] : ''),
        $where['params']
    );
}

function transfer_list(array $filters, int $limit = 20, int $offset = 0): array
{
    $where  = transfer_where($filters);
    $limit  = max(1, min($limit, 200));
    $offset = max(0, $offset);

    return db_all(
        "SELECT t.*, u.name AS created_by_name,
                (SELECT COUNT(*) FROM stock_transfer_items i WHERE i.transfer_id = t.id) AS sku_count,
                (SELECT COALESCE(SUM(i.qty), 0) FROM stock_transfer_items i
                  WHERE i.transfer_id = t.id) AS total_qty
           FROM stock_transfers t
           LEFT JOIN users u ON u.id = t.created_by"
        . ($where['sql'] !== '' ? ' WHERE ' . $where['sql'] : '')
        . " ORDER BY t.transfer_date DESC, t.id DESC
            LIMIT $limit OFFSET $offset",
        $where['params']
    );
}

/** Ringkasan transfer untuk KPI (semua diturunkan dari dokumen & ledger). */
function transfer_overview(): array
{
    $row = db_one(
        "SELECT COUNT(*) AS transfers,
                COALESCE((SELECT SUM(i.qty) FROM stock_transfer_items i), 0) AS total_qty,
                (SELECT COUNT(DISTINCT i.sku_id) FROM stock_transfer_items i) AS skus,
                (SELECT COUNT(DISTINCT l.batch_id) FROM stock_ledger l
                  WHERE l.source_type = 'TRANSFER') AS batches
           FROM stock_transfers"
    );

    $last = db_one("SELECT code, transfer_date FROM stock_transfers ORDER BY id DESC LIMIT 1");

    return [
        'transfers'  => (int) ($row['transfers'] ?? 0),
        'total_qty'  => (int) ($row['total_qty'] ?? 0),
        'skus'       => (int) ($row['skus'] ?? 0),
        'batches'    => (int) ($row['batches'] ?? 0),
        'last_code'  => $last['code'] ?? null,
        'last_date'  => $last['transfer_date'] ?? null,
        'homestore'  => stock_overview('HOMESTORE')['on_hand'],
        'warehouse'  => stock_overview('WAREHOUSE')['on_hand'],
    ];
}

/** Opsi SKU yang punya stok di lokasi asal (untuk form transfer & filter). */
function transfer_sku_options(string $location = 'WAREHOUSE'): array
{
    return stock_sku_options(true, $location);
}

/** Saran nomor dokumen berikutnya untuk ditampilkan di form (tanpa memesan nomor). */
function transfer_next_code_preview(): string
{
    $stored  = (int) db_value("SELECT value FROM meta WHERE key = 'stock_transfer_seq'");
    $maxCode = (int) db_value(
        "SELECT COALESCE(MAX(CAST(SUBSTR(code, 5) AS INTEGER)), 0)
           FROM stock_transfers WHERE code LIKE 'TRF-%'"
    );

    return 'TRF-' . str_pad((string) (max($stored, $maxCode) + 1), 4, '0', STR_PAD_LEFT);
}

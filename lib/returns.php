<?php
/**
 * Domain retur & refund (S8).
 *
 * DUA DOKUMEN, DUA PROSES
 *   RETUR  = pergerakan BARANG  (REQUESTED → APPROVED → IN_TRANSIT → RECEIVED
 *                                → INSPECTED → COMPLETED / REJECTED / CANCELLED)
 *   REFUND = pergerakan UANG    (PENDING → COMPLETED / CANCELLED)
 * Keduanya terpisah: retur boleh tanpa refund, refund boleh tanpa retur.
 *
 * ATURAN YANG DITEGAKKAN
 *  - Retur hanya dari pesanan yang sudah DISERAHKAN; jumlah retur ≤ qty terkirim
 *    dikurangi retur aktif sebelumnya (dijaga aplikasi + trigger).
 *  - Stok masuk HANYA dari hasil inspeksi GOOD, dan hanya ditulis SEKALI
 *    (status RECEIVED + stock_posted_at + unique index ledger).
 *  - Batch asal ditelusuri dari snapshot FIFO penjualan asli
 *    (`sales_order_item_batches`); HPP yang dibalik memakai SNAPSHOT itu,
 *    bukan HPP saat ini.
 *  - DEFECTIVE/REJECTED tidak menambah stok dan tidak membalik HPP.
 *  - Refund ≤ pembayaran diterima − refund aktif; COMPLETED mengurangi pendapatan,
 *    PENDING belum. Refund tanpa retur diperbolehkan (kompensasi).
 *  - Tidak ada transaksi kas di sini: `sales_refunds.finance_tx_id` disiapkan untuk S9.
 */
declare(strict_types=1);

class ReturnException extends RuntimeException
{
}

// --- Status & label -------------------------------------------------------

function return_statuses(): array
{
    return [
        'REQUESTED'  => ['label' => 'Diminta',        'tone' => 'muted'],
        'APPROVED'   => ['label' => 'Disetujui',      'tone' => 'info'],
        'IN_TRANSIT' => ['label' => 'Dalam kiriman',  'tone' => 'brand'],
        'RECEIVED'   => ['label' => 'Diterima',       'tone' => 'warn'],
        'INSPECTED'  => ['label' => 'Diperiksa',      'tone' => 'warn'],
        'COMPLETED'  => ['label' => 'Selesai',        'tone' => 'ok'],
        'REJECTED'   => ['label' => 'Ditolak',        'tone' => 'danger'],
        'CANCELLED'  => ['label' => 'Dibatalkan',     'tone' => 'danger'],
    ];
}

function return_transitions(): array
{
    return [
        'REQUESTED'  => ['APPROVED', 'REJECTED', 'CANCELLED'],
        'APPROVED'   => ['IN_TRANSIT', 'REJECTED', 'CANCELLED'],
        'IN_TRANSIT' => ['RECEIVED', 'REJECTED', 'CANCELLED'],
        'RECEIVED'   => ['INSPECTED', 'REJECTED', 'CANCELLED'],
        'INSPECTED'  => ['COMPLETED'],
        'COMPLETED'  => [],
        'REJECTED'   => [],
        'CANCELLED'  => [],
    ];
}

function return_status_label(?string $status): string
{
    $map = return_statuses();

    return $map[(string) $status]['label'] ?? (string) $status;
}

function return_status_badge(?string $status): string
{
    $map  = return_statuses();
    $meta = $map[(string) $status] ?? ['label' => (string) $status, 'tone' => 'muted'];

    return badge($meta['label'], $meta['tone']);
}

/** Kondisi barang hasil pemeriksaan. */
function return_conditions(): array
{
    return [
        'GOOD'      => ['label' => 'Bagus (layak jual)', 'tone' => 'ok',
            'hint' => 'Masuk kembali ke stok jual; HPP dibalik sesuai snapshot penjualan.'],
        'DEFECTIVE' => ['label' => 'Cacat',              'tone' => 'warn',
            'hint' => 'Tidak masuk stok jual; HPP tidak dibalik.'],
        'REJECTED'  => ['label' => 'Ditolak',            'tone' => 'danger',
            'hint' => 'Tidak diterima kembali sebagai stok jual; HPP tidak dibalik.'],
    ];
}

function return_condition_label(?string $condition): string
{
    $map = return_conditions();

    return $map[(string) $condition]['label'] ?? (string) $condition;
}

function return_condition_badge(?string $condition): string
{
    $map  = return_conditions();
    $meta = $map[(string) $condition] ?? ['label' => (string) $condition, 'tone' => 'muted'];

    return badge($meta['label'], $meta['tone']);
}

/** Status refund. */
function refund_statuses(): array
{
    return [
        'PENDING'   => ['label' => 'Menunggu',   'tone' => 'warn'],
        'COMPLETED' => ['label' => 'Selesai',    'tone' => 'ok'],
        'CANCELLED' => ['label' => 'Dibatalkan', 'tone' => 'danger'],
    ];
}

function refund_status_label(?string $status): string
{
    $map = refund_statuses();

    return $map[(string) $status]['label'] ?? (string) $status;
}

function refund_status_badge(?string $status): string
{
    $map  = refund_statuses();
    $meta = $map[(string) $status] ?? ['label' => (string) $status, 'tone' => 'muted'];

    return badge($meta['label'], $meta['tone']);
}

/** Sumber dana refund (MARKETPLACE tidak membuat kas keluar — lihat catatan S11). */
function refund_methods(): array
{
    return [
        'CASH'          => 'Tunai',
        'BANK_TRANSFER' => 'Transfer bank',
        'QRIS'          => 'QRIS',
        'MARKETPLACE'   => 'Marketplace (potong pencairan)',
        'OTHER'         => 'Lainnya',
    ];
}

function refund_method_label(?string $method): string
{
    $map = refund_methods();

    return $map[(string) $method] ?? (string) $method;
}

// --- Nomor dokumen --------------------------------------------------------

function return_next_number(PDO $pdo): string
{
    $stored = (int) $pdo->query("SELECT value FROM meta WHERE key = 'sales_return_seq'")->fetchColumn();
    $max = (int) $pdo->query(
        "SELECT COALESCE(MAX(CAST(SUBSTR(number, 5) AS INTEGER)), 0)
           FROM sales_returns WHERE number LIKE 'RET-%'"
    )->fetchColumn();
    $next = max($stored, $max) + 1;

    $pdo->prepare("INSERT INTO meta (key, value) VALUES ('sales_return_seq', :v)
                   ON CONFLICT(key) DO UPDATE SET value = excluded.value")
        ->execute([':v' => (string) $next]);

    return 'RET-' . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
}

function refund_next_number(PDO $pdo): string
{
    $stored = (int) $pdo->query("SELECT value FROM meta WHERE key = 'sales_refund_seq'")->fetchColumn();
    $max = (int) $pdo->query(
        "SELECT COALESCE(MAX(CAST(SUBSTR(number, 5) AS INTEGER)), 0)
           FROM sales_refunds WHERE number LIKE 'RFD-%'"
    )->fetchColumn();
    $next = max($stored, $max) + 1;

    $pdo->prepare("INSERT INTO meta (key, value) VALUES ('sales_refund_seq', :v)
                   ON CONFLICT(key) DO UPDATE SET value = excluded.value")
        ->execute([':v' => (string) $next]);

    return 'RFD-' . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
}

function return_number_preview(): string
{
    $stored = (int) db_value("SELECT value FROM meta WHERE key = 'sales_return_seq'");
    $max = (int) db_value("SELECT COALESCE(MAX(CAST(SUBSTR(number, 5) AS INTEGER)), 0)
                             FROM sales_returns WHERE number LIKE 'RET-%'");

    return 'RET-' . str_pad((string) (max($stored, $max) + 1), 4, '0', STR_PAD_LEFT);
}

function refund_number_preview(): string
{
    $stored = (int) db_value("SELECT value FROM meta WHERE key = 'sales_refund_seq'");
    $max = (int) db_value("SELECT COALESCE(MAX(CAST(SUBSTR(number, 5) AS INTEGER)), 0)
                             FROM sales_refunds WHERE number LIKE 'RFD-%'");

    return 'RFD-' . str_pad((string) (max($stored, $max) + 1), 4, '0', STR_PAD_LEFT);
}

// --- Kuantitas yang bisa diretur -----------------------------------------

/**
 * Baris pesanan + kuota retur.
 *
 * qty_shipped   = qty yang benar-benar keluar (dari baris pesanan, hanya bila terkirim)
 * qty_returned  = Σ retur AKTIF (bukan REJECTED/CANCELLED)
 * qty_available = qty_shipped − qty_returned
 *
 * @return array<int,array<string,mixed>>
 */
function return_order_lines(int $orderId): array
{
    $rows = db_all(
        "SELECT i.id AS order_item_id, i.sku_id, i.qty, i.price_minor, i.discount_minor,
                i.line_total_minor, i.hpp_total_minor, i.hpp_unit_minor, i.hpp_available,
                s.code AS sku_code, p.code AS product_code, p.name AS product_name,
                ps.name AS series_name, v.color, v.size,
                COALESCE((SELECT SUM(ri.qty_requested)
                            FROM sales_return_items ri
                            JOIN sales_returns r ON r.id = ri.return_id
                           WHERE ri.order_item_id = i.id
                             AND r.status NOT IN ('REJECTED', 'CANCELLED')), 0) AS qty_returned
           FROM sales_order_items i
           JOIN skus s ON s.id = i.sku_id
           JOIN products p ON p.id = s.product_id
           JOIN product_variants v ON v.id = s.variant_id
           LEFT JOIN product_series ps ON ps.id = p.series_id
          WHERE i.order_id = :id
          ORDER BY p.name COLLATE NOCASE, v.color COLLATE NOCASE, v.size COLLATE NOCASE",
        [':id' => $orderId]
    );

    foreach ($rows as $index => $row) {
        $returned = (int) $row['qty_returned'];
        $rows[$index]['qty_returned'] = $returned;
        $rows[$index]['qty_available'] = max(0, (int) $row['qty'] - $returned);
        $rows[$index]['unit_price_minor'] = (int) $row['price_minor'];
    }

    return $rows;
}

/** Batch asal (snapshot FIFO) satu baris pesanan, sisa yang bisa diretur per batch. */
function return_item_batches(int $orderItemId): array
{
    $rows = db_all(
        "SELECT b.batch_id, pb.code AS batch_code, pb.batch_date, pb.completed_at,
                b.qty AS qty_sold, b.hpp_unit_minor, b.hpp_total_minor,
                b.hpp_entry_id, b.hpp_available,
                COALESCE((SELECT SUM(ins.qty)
                            FROM sales_return_inspections ins
                            JOIN sales_return_items ri ON ri.id = ins.return_item_id
                            JOIN sales_returns r ON r.id = ri.return_id
                           WHERE ri.order_item_id = b.order_item_id
                             AND ins.batch_id = b.batch_id
                             AND ins.condition_code = 'GOOD'
                             AND r.status <> 'CANCELLED'), 0) AS qty_good_returned,
                COALESCE((SELECT SUM(ins.qty)
                            FROM sales_return_inspections ins
                            JOIN sales_return_items ri ON ri.id = ins.return_item_id
                            JOIN sales_returns r ON r.id = ri.return_id
                           WHERE ri.order_item_id = b.order_item_id
                             AND ins.batch_id = b.batch_id
                             AND ins.condition_code <> 'GOOD'
                             AND r.status <> 'CANCELLED'), 0) AS qty_other_returned
           FROM sales_order_item_batches b
           JOIN production_batches pb ON pb.id = b.batch_id
          WHERE b.order_item_id = :id
          ORDER BY COALESCE(pb.completed_at, pb.batch_date) ASC, pb.id ASC",
        [':id' => $orderItemId]
    );

    foreach ($rows as $index => $row) {
        $rows[$index]['qty_sold'] = (int) $row['qty_sold'];
        $rows[$index]['qty_returned'] = (int) $row['qty_good_returned'] + (int) $row['qty_other_returned'];
    }

    return $rows;
}

/** Pesanan yang boleh diretur (sudah diserahkan). */
function return_order_options(): array
{
    $options = [];
    foreach (db_all(
        "SELECT o.id, o.number, o.customer_name, o.shipped_at, c.name AS category_name
           FROM sales_orders o
           LEFT JOIN offline_categories c ON c.id = o.offline_category_id
          WHERE o.shipped_at IS NOT NULL AND o.status NOT IN ('CANCELLED')
          ORDER BY o.order_date DESC, o.id DESC
          LIMIT 200"
    ) as $row) {
        $options[(int) $row['id']] = $row['number']
            . ' · ' . ($row['customer_name'] !== null && $row['customer_name'] !== ''
                ? $row['customer_name'] : 'tanpa nama')
            . ' · ' . fmt_date((string) $row['shipped_at']);
    }

    return $options;
}

// --- Retur: buat & proses -------------------------------------------------

function sales_return_find(int $id): ?array
{
    return db_one(
        "SELECT r.*, o.number AS order_number, o.customer_name, o.shipped_at,
                o.total_minor AS order_total_minor, o.paid_minor AS order_paid_minor,
                o.is_income, c.name AS category_name, u.name AS created_by_name
           FROM sales_returns r
           JOIN sales_orders o ON o.id = r.order_id
           LEFT JOIN offline_categories c ON c.id = o.offline_category_id
           LEFT JOIN users u ON u.id = r.created_by
          WHERE r.id = :id",
        [':id' => $id]
    );
}

function sales_return_items(int $returnId): array
{
    return db_all(
        "SELECT ri.*, i.sku_id, i.qty AS order_qty, i.price_minor AS order_price_minor,
                s.code AS sku_code, p.name AS product_name, ps.name AS series_name,
                v.color, v.size
           FROM sales_return_items ri
           JOIN sales_order_items i ON i.id = ri.order_item_id
           JOIN skus s ON s.id = i.sku_id
           JOIN products p ON p.id = s.product_id
           JOIN product_variants v ON v.id = s.variant_id
           LEFT JOIN product_series ps ON ps.id = p.series_id
          WHERE ri.return_id = :id
          ORDER BY p.name COLLATE NOCASE, v.color COLLATE NOCASE, v.size COLLATE NOCASE",
        [':id' => $returnId]
    );
}

function sales_return_inspections(int $returnItemId): array
{
    return db_all(
        "SELECT ins.*, pb.code AS batch_code
           FROM sales_return_inspections ins
           JOIN production_batches pb ON pb.id = ins.batch_id
          WHERE ins.return_item_id = :id
          ORDER BY ins.condition_code, COALESCE(pb.completed_at, pb.batch_date)",
        [':id' => $returnItemId]
    );
}

/**
 * Buat dokumen retur (status REQUESTED).
 *
 * @param array{order_id?:int,return_date?:string,reason?:string,note?:string,
 *              items?:array<int|string,int|array{qty:int}>} $input
 * @return array{id:int,number:string,token:string,lines:int}
 */
function sales_return_create(array $input, string $submitToken): array
{
    $submitToken = trim($submitToken);
    if (!preg_match('/^[a-f0-9]{32,64}$/', $submitToken)) {
        throw new ReturnException('Token formulir tidak valid. Muat ulang halaman lalu coba lagi.');
    }

    $existing = db_one("SELECT id, number FROM sales_returns WHERE submit_token = :t", [':t' => $submitToken]);
    if ($existing) {
        return ['id' => (int) $existing['id'], 'number' => (string) $existing['number'],
            'token' => $submitToken, 'duplicate' => true,
            'lines' => (int) db_value("SELECT COUNT(*) FROM sales_return_items WHERE return_id = :i",
                [':i' => (int) $existing['id']])];
    }

    $orderId = (int) ($input['order_id'] ?? 0);
    $order = $orderId > 0 ? sales_order_find($orderId) : null;
    if (!$order) {
        throw new ReturnException('Pesanan wajib dipilih.');
    }
    if ($order['shipped_at'] === null) {
        throw new ReturnException('Retur hanya untuk pesanan yang sudah diserahkan/dikirim.');
    }
    if (in_array($order['status'], ['CANCELLED'], true)) {
        throw new ReturnException('Pesanan yang sudah dibatalkan tidak bisa diretur.');
    }

    $returnDate = production_date($input['return_date'] ?? '');
    if ($returnDate === null) {
        throw new ReturnException('Tanggal retur wajib diisi dengan format tanggal yang benar.');
    }
    if ($returnDate < (string) substr((string) $order['order_date'], 0, 10)) {
        throw new ReturnException('Tanggal retur tidak boleh sebelum tanggal transaksi.');
    }

    $reason = trim((string) ($input['reason'] ?? ''));
    $note = trim((string) ($input['note'] ?? ''));
    if (mb_strlen($note) > 500) {
        throw new ReturnException('Catatan maksimal 500 karakter.');
    }

    $lines = return_order_lines($orderId);
    $byId = [];
    foreach ($lines as $line) {
        $byId[(int) $line['order_item_id']] = $line;
    }

    $raw = $input['items'] ?? [];
    if (!is_array($raw) || !$raw) {
        throw new ReturnException('Pilih minimal satu produk untuk diretur.');
    }

    $items = [];
    foreach ($raw as $key => $value) {
        $itemId = is_array($value) ? (int) ($value['order_item_id'] ?? 0) : (int) $key;
        $qtyRaw = is_array($value) ? ($value['qty'] ?? '') : $value;

        if (is_int($qtyRaw)) {
            $qty = $qtyRaw;
        } else {
            $clean = str_replace(['.', ' ', "\xC2\xA0"], '', trim((string) $qtyRaw));
            $qty = $clean === '' ? 0 : (preg_match('/^\d+$/', $clean) ? (int) $clean : -1);
        }

        if ($qty === 0) {
            continue;   // tidak diisi
        }
        if ($qty < 0) {
            throw new ReturnException('Jumlah retur harus berupa angka bulat tidak negatif.');
        }
        if (!isset($byId[$itemId])) {
            throw new ReturnException('Ada baris retur yang bukan milik pesanan ini.');
        }
        $available = (int) $byId[$itemId]['qty_available'];
        if ($qty > $available) {
            throw new ReturnException('Jumlah retur untuk ' . $byId[$itemId]['sku_code']
                . ' melebihi yang tersedia (' . $available . ' pcs).');
        }
        if (isset($items[$itemId])) {
            throw new ReturnException('Baris pesanan yang sama muncul lebih dari sekali.');
        }
        $items[$itemId] = ['order_item_id' => $itemId, 'qty' => $qty];
    }

    if (!$items) {
        throw new ReturnException('Pilih minimal satu produk dengan jumlah lebih besar dari 0.');
    }

    $actor = current_user();

    $result = db_transaction(function (PDO $pdo) use ($orderId, $returnDate, $reason, $note,
        $items, $submitToken, $actor): array {
        $number = return_next_number($pdo);
        $now = now();

        $pdo->prepare(
            "INSERT INTO sales_returns
                (number, order_id, return_date, status, reason, note, submit_token,
                 created_by, created_at, updated_at)
             VALUES (:number, :order, :date, 'REQUESTED', :reason, :note, :token,
                     :by, :created, :updated)"
        )->execute([
            ':number' => $number, ':order' => $orderId, ':date' => $returnDate,
            ':reason' => $reason !== '' ? $reason : null,
            ':note' => $note !== '' ? $note : null,
            ':token' => $submitToken, ':by' => $actor['id'] ?? null,
            ':created' => $now, ':updated' => $now,
        ]);
        $returnId = (int) $pdo->lastInsertId();

        $insert = $pdo->prepare(
            "INSERT INTO sales_return_items (return_id, order_item_id, qty_requested, created_at)
             VALUES (:return, :item, :qty, :at)"
        );
        foreach ($items as $item) {
            $insert->execute([':return' => $returnId, ':item' => $item['order_item_id'],
                ':qty' => $item['qty'], ':at' => $now]);
        }

        return ['id' => $returnId, 'number' => $number, 'token' => $submitToken,
            'lines' => count($items)];
    });

    audit_log('RETURN_CREATED', 'sales.returns', (string) $result['id'],
        'Membuat retur ' . $result['number'] . ' untuk pesanan ' . $order['number'] . ': '
        . $result['lines'] . ' SKU · status DIMINTA (stok belum berubah)'
        . ($reason !== '' ? ' · alasan: ' . $reason : ''));

    return $result;
}

/** Pindah status retur (tanpa stok) — inspeksi punya fungsi sendiri. */
function sales_return_set_status(int $returnId, string $to): void
{
    $return = sales_return_find($returnId);
    if (!$return) {
        throw new ReturnException('Dokumen retur tidak ditemukan.');
    }

    $from = (string) $return['status'];
    $to = strtoupper(trim($to));

    if ($to === 'INSPECTED') {
        throw new ReturnException('Gunakan form pemeriksaan untuk menyelesaikan inspeksi.');
    }
    if (!array_key_exists($to, return_statuses())) {
        throw new ReturnException('Status retur tidak dikenal.');
    }
    if (!in_array($to, return_transitions()[$from] ?? [], true)) {
        throw new ReturnException('Tidak bisa memindahkan status dari '
            . return_status_label($from) . ' ke ' . return_status_label($to) . '.');
    }

    $fields = ['status = :status', 'updated_at = :at'];
    $params = [':status' => $to, ':at' => now(), ':id' => $returnId];
    if ($to === 'RECEIVED') {
        // Kuantitas diterima default = diminta (boleh dikoreksi lewat form penerimaan).
        db_exec("UPDATE sales_return_items SET qty_received = qty_requested
                  WHERE return_id = :id AND qty_received IS NULL", [':id' => $returnId]);
        $fields[] = 'received_at = :recv';
        $params[':recv'] = now();
    }
    if ($to === 'REJECTED') {
        $fields[] = 'completed_at = :done';
        $params[':done'] = now();
    }

    db_exec("UPDATE sales_returns SET " . implode(', ', $fields) . " WHERE id = :id", $params);

    audit_log('RETURN_' . $to, 'sales.returns', (string) $returnId,
        'Retur ' . $return['number'] . ': ' . return_status_label($from)
        . ' → ' . return_status_label($to));
}

/** Catat kuantitas yang benar-benar diterima per baris (saat status RECEIVED). */
function sales_return_receive(int $returnId, array $received): void
{
    $return = sales_return_find($returnId);
    if (!$return) {
        throw new ReturnException('Dokumen retur tidak ditemukan.');
    }
    if ($return['status'] !== 'IN_TRANSIT') {
        throw new ReturnException('Penerimaan barang hanya dari status DALAM KIRIMAN. Status sekarang: '
            . return_status_label((string) $return['status']) . '.');
    }

    $items = sales_return_items($returnId);
    $byId = [];
    foreach ($items as $item) {
        $byId[(int) $item['id']] = $item;
    }

    $updates = [];
    foreach ($received as $itemId => $qtyRaw) {
        $itemId = (int) $itemId;
        if (!isset($byId[$itemId])) {
            continue;
        }
        $clean = str_replace(['.', ' ', "\xC2\xA0"], '', trim((string) $qtyRaw));
        $qty = $clean === '' ? 0 : (preg_match('/^\d+$/', $clean) ? (int) $clean : -1);
        if ($qty < 0) {
            throw new ReturnException('Kuantitas diterima harus berupa angka bulat tidak negatif.');
        }
        if ($qty > (int) $byId[$itemId]['qty_requested']) {
            throw new ReturnException('Kuantitas diterima melebihi yang diminta untuk SKU '
                . $byId[$itemId]['sku_code'] . '.');
        }
        $updates[$itemId] = $qty;
    }

    if (!$updates) {
        throw new ReturnException('Isi minimal satu kuantitas diterima.');
    }

    db_transaction(function (PDO $pdo) use ($returnId, $updates): void {
        $now = now();
        $stmt = $pdo->prepare("UPDATE sales_return_items SET qty_received = :qty WHERE id = :id AND return_id = :rid");
        foreach ($updates as $itemId => $qty) {
            $stmt->execute([':qty' => $qty, ':id' => $itemId, ':rid' => $returnId]);
        }
        $pdo->prepare(
            "UPDATE sales_returns SET status = 'RECEIVED', received_at = :at, updated_at = :at WHERE id = :id"
        )->execute([':at' => $now, ':id' => $returnId]);
    });

    audit_log('RETURN_RECEIVED', 'sales.returns', (string) $returnId,
        'Barang retur ' . $return['number'] . ' diterima: ' . count($updates) . ' baris '
        . '(stok belum bertambah — menunggu pemeriksaan)');
}

// --- Inspeksi (GOOD / DEFECTIVE / REJECTED) -------------------------------

/**
 * Simpan hasil pemeriksaan + posting stok GOOD + pembalikan HPP snapshot.
 *
 * $input['items'][return_item_id] = ['good'=>x,'defective'=>y,'rejected'=>z]
 * Σ hasil harus = qty_received (dijaga aplikasi).
 *
 * Stok masuk hanya untuk GOOD, per batch asal (snapshot FIFO), dan hanya SEKALI:
 * guard `stock_posted_at` + unique index ledger.
 *
 * @return array{posted:int,batches:int,qty_good:int,qty_defective:int,qty_rejected:int,
 *               hpp_reversed_minor:int,hpp_available:bool}
 */
function sales_return_inspect(int $returnId, array $input): array
{
    $return = sales_return_find($returnId);
    if (!$return) {
        throw new ReturnException('Dokumen retur tidak ditemukan.');
    }
    if ($return['status'] !== 'RECEIVED') {
        throw new ReturnException('Pemeriksaan hanya bisa dilakukan setelah barang DITERIMA. '
            . 'Status sekarang: ' . return_status_label((string) $return['status']) . '.');
    }
    if ($return['stock_posted_at'] !== null) {
        throw new ReturnException('Hasil pemeriksaan retur ini sudah diposting — tidak bisa diulang.');
    }

    $items = sales_return_items($returnId);
    if (!$items) {
        throw new ReturnException('Dokumen retur tidak punya baris barang.');
    }

    $raw = $input['items'] ?? [];
    if (!is_array($raw) || !$raw) {
        throw new ReturnException('Isi hasil pemeriksaan minimal satu baris.');
    }

    $plan = [];
    $totals = ['good' => 0, 'defective' => 0, 'rejected' => 0];

    foreach ($items as $item) {
        $itemId = (int) $item['id'];
        $received = (int) ($item['qty_received'] ?? 0);
        $row = $raw[$itemId] ?? $raw[(string) $itemId] ?? null;

        $good = $def = $rej = 0;
        if (is_array($row)) {
            foreach (['good' => 'good', 'defective' => 'defective', 'rejected' => 'rejected'] as $key => $field) {
                $clean = str_replace(['.', ' ', "\xC2\xA0"], '', trim((string) ($row[$field] ?? '0')));
                $value = $clean === '' ? 0 : (preg_match('/^\d+$/', $clean) ? (int) $clean : -1);
                if ($value < 0) {
                    throw new ReturnException('Kuantitas ' . $key . ' harus angka bulat tidak negatif.');
                }
                if ($key === 'good') {
                    $good = $value;
                } elseif ($key === 'defective') {
                    $def = $value;
                } else {
                    $rej = $value;
                }
            }
        }

        if ($good + $def + $rej !== $received) {
            throw new ReturnException('Total hasil pemeriksaan untuk ' . $item['sku_code']
                . ' harus sama dengan kuantitas diterima (' . $received . ' pcs).');
        }
        if ($received === 0) {
            continue;
        }

        $plan[$itemId] = ['item' => $item, 'good' => $good, 'defective' => $def, 'rejected' => $rej];
        $totals['good'] += $good;
        $totals['defective'] += $def;
        $totals['rejected'] += $rej;
    }

    if (!$plan) {
        throw new ReturnException('Tidak ada barang yang bisa diperiksa (kuantitas diterima 0).');
    }

    // Lokasi tujuan barang GOOD: lokasi pesanan asal (kebijakan retur S8).
    $order = sales_order_find((int) $return['order_id']);
    $location = $order ? (string) $order['source_location'] : 'WAREHOUSE';
    $actor = current_user();

    $result = db_transaction(function (PDO $pdo) use ($returnId, $return, $plan, $location, $actor): array {
        $now = now();

        // Guard di dalam transaksi (anti proses ganda).
        $guard = $pdo->prepare(
            "UPDATE sales_returns SET stock_posted_at = :at, inspected_at = :at, updated_at = :at,
                    status = 'INSPECTED'
              WHERE id = :id AND status = 'RECEIVED' AND stock_posted_at IS NULL"
        );
        $guard->execute([':at' => $now, ':id' => $returnId]);
        if ($guard->rowCount() !== 1) {
            throw new ReturnException('Retur ini sudah diproses. Muat ulang halaman.');
        }

        $insertInspection = $pdo->prepare(
            "INSERT INTO sales_return_inspections
                (return_item_id, batch_id, condition_code, qty, hpp_unit_minor, hpp_total_minor,
                 hpp_entry_id, hpp_available, created_at)
             VALUES (:item, :batch, :condition, :qty, :unit, :total, :entry, :available, :at)"
        );
        $updateItem = $pdo->prepare(
            "UPDATE sales_return_items
                SET qty_good = :good, qty_defective = :defective, qty_rejected = :rejected
              WHERE id = :id"
        );

        $hppReversed = 0;
        $hppAvailable = true;
        $postedRows = 0;
        $postedBatches = 0;

        /** Bagi kuantitas ke batch asal sesuai urutan FIFO penjualan. */
        $allocate = static function (array $batchRows, int $qty): array {
            $remaining = $qty;
            $alloc = [];
            foreach ($batchRows as $batch) {
                if ($remaining <= 0) {
                    break;
                }
                $already = (int) $batch['qty_returned'];
                $sisa = (int) $batch['qty_sold'] - $already;
                if ($sisa <= 0) {
                    continue;
                }
                $take = min($sisa, $remaining);
                $alloc[] = ['batch' => $batch, 'qty' => $take];
                $remaining -= $take;
            }

            return ['alloc' => $alloc, 'remaining' => $remaining];
        };

        foreach ($plan as $itemId => $line) {
            /** @var array $item */
            $item = $line['item'];
            $batchRows = return_item_batches((int) $item['order_item_id']);

            $updateItem->execute([
                ':good' => $line['good'], ':defective' => $line['defective'],
                ':rejected' => $line['rejected'], ':id' => $itemId,
            ]);

            foreach (['GOOD' => $line['good'], 'DEFECTIVE' => $line['defective'],
                         'REJECTED' => $line['rejected']] as $condition => $qty) {
                if ($qty <= 0) {
                    continue;
                }

                $split = $allocate($batchRows, $qty);
                if ($split['remaining'] > 0) {
                    throw new ReturnException('Batch asal untuk ' . $item['sku_code']
                        . ' tidak mencukupi untuk retur ini. Periksa riwayat penjualan aslinya.');
                }

                foreach ($split['alloc'] as $alloc) {
                    $batch = $alloc['batch'];
                    $take = (int) $alloc['qty'];
                    $batchAvailable = (int) $batch['hpp_available'] === 1;
                    $unit = $batchAvailable ? (int) $batch['hpp_unit_minor'] : null;
                    // HPP dibalik memakai SNAPSHOT penjualan asli, bukan HPP saat ini.
                    $lineTotal = ($condition === 'GOOD' && $batchAvailable) ? $take * (int) $unit : null;

                    $insertInspection->execute([
                        ':item' => $itemId, ':batch' => (int) $batch['batch_id'],
                        ':condition' => $condition, ':qty' => $take,
                        ':unit' => $unit, ':total' => $lineTotal,
                        ':entry' => $batch['hpp_entry_id'],
                        ':available' => $batchAvailable ? 1 : 0,
                        ':at' => $now,
                    ]);

                    if ($condition === 'GOOD') {
                        if ($batchAvailable) {
                            $hppReversed += (int) $lineTotal;
                        } else {
                            $hppAvailable = false;
                        }

                        // Hanya GOOD yang menulis stok masuk, ke batch asal & lokasi pesanan.
                        $pdo->prepare(
                            "INSERT INTO stock_ledger
                                (sku_id, batch_id, location, direction, qty, movement_type,
                                 source_type, source_id, ref_no, note, created_by, created_at)
                             VALUES (:sku, :batch, :loc, 'IN', :qty, 'RETURN_IN',
                                     'RETURN', :return, :ref, :note, :by, :at)"
                        )->execute([
                            ':sku' => (int) $item['sku_id'], ':batch' => (int) $batch['batch_id'],
                            ':loc' => $location, ':qty' => $take,
                            ':return' => $returnId, ':ref' => (string) $return['number'],
                            ':note' => 'Retur GOOD ' . $return['number'],
                            ':by' => $actor['id'] ?? null, ':at' => $now,
                        ]);
                        $postedRows++;
                        $postedBatches++;
                    }

                    // Kurangi sisa batch yang sudah dipakai retur (agar alokasi berikutnya benar).
                    foreach ($batchRows as $index => $row) {
                        if ((int) $row['batch_id'] === (int) $batch['batch_id']) {
                            $batchRows[$index]['qty_returned'] = (int) $row['qty_returned'] + $take;
                        }
                    }
                }
            }

            // Tandai baris retur selesai diperiksa (status dokumen diurus di bawah).
        }

        return ['posted' => $postedRows, 'batches' => $postedBatches,
            'hpp_reversed_minor' => $hppReversed, 'hpp_available' => $hppAvailable];
    });

    audit_log('RETURN_INSPECTED', 'sales.returns', (string) $returnId,
        'Pemeriksaan retur ' . $return['number'] . ': GOOD ' . $totals['good']
        . ' · DEFECTIVE ' . $totals['defective'] . ' · REJECTED ' . $totals['rejected']
        . ' · stok masuk ' . $result['posted'] . ' baris (' . $location . ')'
        . ' · HPP dibalik ' . ($result['hpp_available'] ? fmt_minor($result['hpp_reversed_minor']) : 'BELUM TERSEDIA'));

    return $result + [
        'qty_good' => $totals['good'],
        'qty_defective' => $totals['defective'],
        'qty_rejected' => $totals['rejected'],
    ];
}

/** Selesaikan retur (INSPECTED → COMPLETED). */
function sales_return_complete(int $returnId): void
{
    $return = sales_return_find($returnId);
    if (!$return) {
        throw new ReturnException('Dokumen retur tidak ditemukan.');
    }
    if ($return['status'] !== 'INSPECTED') {
        throw new ReturnException('Retur hanya bisa diselesaikan setelah diperiksa. Status: '
            . return_status_label((string) $return['status']) . '.');
    }

    db_exec("UPDATE sales_returns SET status = 'COMPLETED', completed_at = :at, updated_at = :at
              WHERE id = :id", [':at' => now(), ':id' => $returnId]);

    audit_log('RETURN_COMPLETED', 'sales.returns', (string) $returnId,
        'Retur ' . $return['number'] . ' selesai: barang GOOD sudah masuk stok, HPP dibalik sesuai snapshot');
}

/** Hapus draf retur (REQUESTED, tanpa refund) — dipindahkan ke Sampah Data (v13). */
function sales_return_delete(int $returnId, string $reason = ''): void
{
    $return = sales_return_find($returnId);
    if (!$return) {
        throw new ReturnException('Dokumen retur tidak ditemukan.');
    }
    if ($return['status'] !== 'REQUESTED') {
        throw new ReturnException('Hanya retur berstatus DIMINTA yang bisa dihapus. Gunakan pembatalan.');
    }
    if ((int) db_value("SELECT COUNT(*) FROM sales_refunds WHERE return_id = :id", [':id' => $returnId]) > 0) {
        throw new ReturnException('Retur ini sudah punya dokumen refund — batalkan, jangan dihapus.');
    }

    trash_move('sales_return', $returnId, $reason);
}

// --- Refund --------------------------------------------------------------

function sales_refund_find(int $id): ?array
{
    return db_one(
        "SELECT r.*, o.number AS order_number, o.customer_name, o.paid_minor AS order_paid_minor,
                o.total_minor AS order_total_minor, o.is_income,
                sr.number AS return_number, u.name AS created_by_name
           FROM sales_refunds r
           JOIN sales_orders o ON o.id = r.order_id
           LEFT JOIN sales_returns sr ON sr.id = r.return_id
           LEFT JOIN users u ON u.id = r.created_by
          WHERE r.id = :id",
        [':id' => $id]
    );
}

function sales_refunds_for_order(int $orderId): array
{
    return db_all(
        "SELECT r.*, sr.number AS return_number
           FROM sales_refunds r
           LEFT JOIN sales_returns sr ON sr.id = r.return_id
          WHERE r.order_id = :id
          ORDER BY r.refund_date ASC, r.id ASC",
        [':id' => $orderId]
    );
}

/**
 * Batas refund satu pesanan.
 *
 *   received  = Σ pembayaran diterima (payments doc_type SALE, POSTED)
 *   refunded  = Σ refund aktif (bukan CANCELLED)
 *   remaining = received − refunded
 *
 * @return array{received_minor:int,refunded_minor:int,pending_minor:int,completed_minor:int,
 *               remaining_minor:int}
 */
function refund_limits(int $orderId): array
{
    $received = (int) db_value(
        "SELECT COALESCE(SUM(amount_minor), 0) FROM payments
          WHERE doc_type = 'SALE' AND doc_id = :id AND status = 'POSTED'",
        [':id' => $orderId]
    );

    $active = db_one(
        "SELECT COALESCE(SUM(CASE WHEN status <> 'CANCELLED' THEN amount_minor ELSE 0 END), 0) AS active,
                COALESCE(SUM(CASE WHEN status = 'PENDING' THEN amount_minor ELSE 0 END), 0) AS pending,
                COALESCE(SUM(CASE WHEN status = 'COMPLETED' THEN amount_minor ELSE 0 END), 0) AS completed
           FROM sales_refunds WHERE order_id = :id",
        [':id' => $orderId]
    );

    $activeSum = (int) ($active['active'] ?? 0);

    return [
        'received_minor' => $received,
        'refunded_minor' => $activeSum,
        'pending_minor' => (int) ($active['pending'] ?? 0),
        'completed_minor' => (int) ($active['completed'] ?? 0),
        'remaining_minor' => max(0, $received - $activeSum),
    ];
}

/**
 * Buat dokumen refund (PENDING). Boleh tanpa retur (kompensasi).
 *
 * @return array{id:int,number:string,token:string,amount_minor:int,remaining_minor:int}
 */
function sales_refund_create(array $input, string $submitToken): array
{
    $submitToken = trim($submitToken);
    if (!preg_match('/^[a-f0-9]{32,64}$/', $submitToken)) {
        throw new ReturnException('Token formulir tidak valid. Muat ulang halaman lalu coba lagi.');
    }

    $existing = db_one("SELECT id, number FROM sales_refunds WHERE submit_token = :t", [':t' => $submitToken]);
    if ($existing) {
        return ['id' => (int) $existing['id'], 'number' => (string) $existing['number'],
            'token' => $submitToken, 'duplicate' => true,
            'amount_minor' => (int) db_value("SELECT amount_minor FROM sales_refunds WHERE id = :i",
                [':i' => (int) $existing['id']]),
            'remaining_minor' => 0];
    }

    $orderId = (int) ($input['order_id'] ?? 0);
    $order = $orderId > 0 ? sales_order_find($orderId) : null;
    if (!$order) {
        throw new ReturnException('Pesanan wajib dipilih.');
    }

    $returnId = (int) ($input['return_id'] ?? 0);
    if ($returnId > 0) {
        $return = sales_return_find($returnId);
        if (!$return || (int) $return['order_id'] !== $orderId) {
            throw new ReturnException('Dokumen retur tidak cocok dengan pesanan ini.');
        }
        $existingForReturn = (int) db_value(
            "SELECT COUNT(*) FROM sales_refunds WHERE return_id = :id AND status <> 'CANCELLED'",
            [':id' => $returnId]
        );
        if ($existingForReturn > 0) {
            throw new ReturnException('Retur ' . $return['number']
                . ' sudah punya dokumen refund aktif — gunakan dokumen itu.');
        }
    }

    $amount = money_minor_parse((string) ($input['amount'] ?? ''), false);
    if (!$amount['ok']) {
        throw new ReturnException('Nominal refund tidak valid: ' . $amount['error']);
    }
    $amountMinor = (int) $amount['minor'];
    if ($amountMinor <= 0) {
        throw new ReturnException('Nominal refund harus lebih besar dari 0.');
    }

    $limits = refund_limits($orderId);
    if ($amountMinor > $limits['remaining_minor']) {
        throw new ReturnException('Refund melebihi batas. Pembayaran diterima '
            . fmt_minor($limits['received_minor']) . ', sudah direfund '
            . fmt_minor($limits['refunded_minor']) . ' — sisa batas '
            . fmt_minor($limits['remaining_minor']) . '.');
    }

    $refundDate = production_date($input['refund_date'] ?? '');
    if ($refundDate === null) {
        throw new ReturnException('Tanggal refund wajib diisi dengan format tanggal yang benar.');
    }

    $method = strtoupper(trim((string) ($input['method'] ?? 'CASH')));
    if (!isset(refund_methods()[$method])) {
        throw new ReturnException('Metode refund tidak dikenal.');
    }

    $status = strtoupper(trim((string) ($input['status'] ?? 'PENDING')));
    if (!in_array($status, ['PENDING', 'COMPLETED'], true)) {
        throw new ReturnException('Status refund awal harus MENUNGGU atau SELESAI.');
    }

    $reason = trim((string) ($input['reason'] ?? ''));
    $note = trim((string) ($input['note'] ?? ''));
    if (mb_strlen($note) > 500) {
        throw new ReturnException('Catatan maksimal 500 karakter.');
    }

    $actor = current_user();

    $result = db_transaction(function (PDO $pdo) use ($orderId, $returnId, $amountMinor,
        $refundDate, $method, $status, $reason, $note, $submitToken, $actor): array {
        $number = refund_next_number($pdo);
        $now = now();

        $pdo->prepare(
            "INSERT INTO sales_refunds
                (number, order_id, return_id, refund_date, amount_minor, method, status,
                 reason, note, completed_at, submit_token, created_by, created_at, updated_at)
             VALUES (:number, :order, :return, :date, :amount, :method, :status,
                     :reason, :note, :completed, :token, :by, :created, :updated)"
        )->execute([
            ':number' => $number, ':order' => $orderId,
            ':return' => $returnId > 0 ? $returnId : null,
            ':date' => $refundDate, ':amount' => $amountMinor, ':method' => $method,
            ':status' => $status, ':reason' => $reason !== '' ? $reason : null,
            ':note' => $note !== '' ? $note : null,
            ':completed' => $status === 'COMPLETED' ? $now : null,
            ':token' => $submitToken, ':by' => $actor['id'] ?? null,
            ':created' => $now, ':updated' => $now,
        ]);

        return ['id' => (int) $pdo->lastInsertId(), 'number' => $number, 'token' => $submitToken,
            'amount_minor' => $amountMinor, 'status' => $status];
    });

    $limitsAfter = refund_limits($orderId);

    audit_log('REFUND_CREATED', 'sales.returns', (string) $result['id'],
        'Membuat refund ' . $result['number'] . ' untuk pesanan ' . $order['number'] . ': '
        . fmt_minor($amountMinor) . ' (' . refund_method_label($method) . ') status ' . $status
        . ($returnId > 0 ? ' · terkait retur' : ' · tanpa retur (kompensasi)')
        . ($status === 'PENDING' ? ' · pendapatan belum dikurangi' : ' · pendapatan dikurangi'));

    return $result + ['remaining_minor' => $limitsAfter['remaining_minor']];
}

/** Selesaikan refund (PENDING → COMPLETED). */
function sales_refund_complete(int $refundId): void
{
    $refund = sales_refund_find($refundId);
    if (!$refund) {
        throw new ReturnException('Dokumen refund tidak ditemukan.');
    }
    if ($refund['status'] !== 'PENDING') {
        throw new ReturnException('Hanya refund MENUNGGU yang bisa diselesaikan. Status: '
            . refund_status_label((string) $refund['status']) . '.');
    }

    db_exec("UPDATE sales_refunds SET status = 'COMPLETED', completed_at = :at, updated_at = :at
              WHERE id = :id AND status = 'PENDING'", [':at' => now(), ':id' => $refundId]);

    audit_log('REFUND_COMPLETED', 'sales.returns', (string) $refundId,
        'Refund ' . $refund['number'] . ' selesai: ' . fmt_minor((int) $refund['amount_minor'])
        . ' · mulai mengurangi pendapatan');
}

/** Batalkan refund (PENDING → CANCELLED). */
function sales_refund_cancel(int $refundId, string $reason): void
{
    $refund = sales_refund_find($refundId);
    if (!$refund) {
        throw new ReturnException('Dokumen refund tidak ditemukan.');
    }
    if ($refund['status'] !== 'PENDING') {
        throw new ReturnException('Hanya refund MENUNGGU yang bisa dibatalkan.');
    }

    $reason = trim($reason);
    if ($reason === '') {
        throw new ReturnException('Alasan pembatalan refund wajib diisi.');
    }

    db_exec("UPDATE sales_refunds SET status = 'CANCELLED', cancelled_at = :at, updated_at = :at,
                    note = TRIM(COALESCE(note, '') || ' [dibatalkan: ' || :reason || ']')
              WHERE id = :id AND status = 'PENDING'",
        [':at' => now(), ':reason' => mb_substr($reason, 0, 200), ':id' => $refundId]);

    audit_log('REFUND_CANCELLED', 'sales.returns', (string) $refundId,
        'Refund ' . $refund['number'] . ' dibatalkan · alasan: ' . $reason);
}

// --- Dampak ke pendapatan & laba kotor -----------------------------------

/**
 * Dampak retur/refund satu pesanan terhadap pendapatan & laba kotor.
 *
 *   revenue_kotor   = subtotal − diskon header
 *   refund_final    = Σ refund COMPLETED
 *   refund_pending  = Σ refund PENDING       (belum mengurangi)
 *   revenue_net     = revenue_kotor − refund_final
 *   hpp_reversed    = Σ HPP snapshot dari inspeksi GOOD
 *   hpp_net         = HPP penjualan − hpp_reversed
 *   laba_kotor      = revenue_net − hpp_net
 *
 * `final` = false bila ada refund PENDING, atau HPP penjualan belum tersedia,
 * atau ada GOOD yang HPP-nya tidak tersedia.
 *
 * @return array{revenue_gross_minor:int,refund_completed_minor:int,refund_pending_minor:int,
 *               revenue_net_minor:int,hpp_gross_minor:?int,hpp_reversed_minor:int,
 *               hpp_net_minor:?int,gross_profit_minor:?int,final:bool,reason:?string}
 */
function sales_order_profit_with_returns(array $order): array
{
    $revenueGross = (int) $order['subtotal_minor'] - (int) $order['discount_minor'];

    if ((int) $order['is_income'] !== 1) {
        return ['revenue_gross_minor' => 0, 'refund_completed_minor' => 0, 'refund_pending_minor' => 0,
            'revenue_net_minor' => 0, 'hpp_gross_minor' => null, 'hpp_reversed_minor' => 0,
            'hpp_net_minor' => null, 'gross_profit_minor' => null, 'final' => true,
            'reason' => 'bukan transaksi pemasukan'];
    }

    $limits = refund_limits((int) $order['id']);
    $revenueNet = $revenueGross - $limits['completed_minor'];

    // HPP yang dibalik: hanya dari inspeksi GOOD (snapshot penjualan asli).
    $reversed = db_one(
        "SELECT COALESCE(SUM(ins.hpp_total_minor), 0) AS total,
                COALESCE(SUM(CASE WHEN ins.condition_code = 'GOOD' AND ins.hpp_available = 0
                                  THEN 1 ELSE 0 END), 0) AS missing
           FROM sales_return_inspections ins
           JOIN sales_return_items ri ON ri.id = ins.return_item_id
           JOIN sales_returns r ON r.id = ri.return_id
          WHERE r.order_id = :id AND ins.condition_code = 'GOOD' AND r.status <> 'CANCELLED'",
        [':id' => (int) $order['id']]
    );

    $hppReversed = (int) ($reversed['total'] ?? 0);
    $goodMissingHpp = (int) ($reversed['missing'] ?? 0);

    $result = [
        'revenue_gross_minor' => $revenueGross,
        'refund_completed_minor' => $limits['completed_minor'],
        'refund_pending_minor' => $limits['pending_minor'],
        'revenue_net_minor' => $revenueNet,
        'hpp_gross_minor' => (int) $order['hpp_available'] === 1 ? (int) $order['hpp_total_minor'] : null,
        'hpp_reversed_minor' => $hppReversed,
        'hpp_net_minor' => null,
        'gross_profit_minor' => null,
        'final' => true,
        'reason' => null,
    ];

    if ($order['shipped_at'] === null) {
        $result['final'] = false;
        $result['reason'] = 'barang belum diserahkan';

        return $result;
    }
    if ((int) $order['hpp_available'] !== 1 || $goodMissingHpp > 0) {
        $result['final'] = false;
        $result['reason'] = 'HPP belum tersedia untuk sebagian batch';

        return $result;
    }

    $hppNet = (int) $order['hpp_total_minor'] - $hppReversed;
    $result['hpp_net_minor'] = $hppNet;
    $result['gross_profit_minor'] = $revenueNet - $hppNet;

    if ($limits['pending_minor'] > 0) {
        $result['final'] = false;
        $result['reason'] = 'ada refund yang masih menunggu diselesaikan';
    }

    return $result;
}

// --- Daftar, filter, KPI --------------------------------------------------

function sales_return_where(array $filters): array
{
    $where = [];
    $params = [];

    if (($filters['q'] ?? '') !== '') {
        $where[] = '(r.number LIKE :q OR o.number LIKE :q OR o.customer_name LIKE :q)';
        $params[':q'] = '%' . $filters['q'] . '%';
    }
    if (($filters['status'] ?? '') !== '') {
        $where[] = 'r.status = :status';
        $params[':status'] = $filters['status'];
    }
    if (($filters['from'] ?? '') !== '') {
        $where[] = 'r.return_date >= :from';
        $params[':from'] = $filters['from'];
    }
    if (($filters['to'] ?? '') !== '') {
        $where[] = 'r.return_date <= :to';
        $params[':to'] = $filters['to'];
    }

    return ['sql' => $where ? 'WHERE ' . implode(' AND ', $where) : '', 'params' => $params];
}

function sales_return_count(array $filters): int
{
    $where = sales_return_where($filters);

    return (int) db_value(
        "SELECT COUNT(*) FROM sales_returns r JOIN sales_orders o ON o.id = r.order_id " . $where['sql'],
        $where['params']
    );
}

function sales_return_list(array $filters, int $limit = 15, int $offset = 0): array
{
    $where = sales_return_where($filters);
    $limit = max(1, min($limit, 200));
    $offset = max(0, $offset);

    return db_all(
        "SELECT r.*, o.number AS order_number, o.customer_name,
                (SELECT COUNT(*) FROM sales_return_items ri WHERE ri.return_id = r.id) AS item_count,
                (SELECT COALESCE(SUM(ri.qty_requested), 0) FROM sales_return_items ri
                  WHERE ri.return_id = r.id) AS qty_requested,
                (SELECT COALESCE(SUM(ri.qty_good), 0) FROM sales_return_items ri
                  WHERE ri.return_id = r.id) AS qty_good,
                (SELECT COALESCE(SUM(ri.qty_defective), 0) FROM sales_return_items ri
                  WHERE ri.return_id = r.id) AS qty_defective,
                (SELECT COALESCE(SUM(ri.qty_rejected), 0) FROM sales_return_items ri
                  WHERE ri.return_id = r.id) AS qty_rejected
           FROM sales_returns r
           JOIN sales_orders o ON o.id = r.order_id
           {$where['sql']}
          ORDER BY r.return_date DESC, r.id DESC
          LIMIT $limit OFFSET $offset",
        $where['params']
    );
}

function sales_refund_where(array $filters): array
{
    $where = [];
    $params = [];

    if (($filters['q'] ?? '') !== '') {
        $where[] = '(f.number LIKE :q OR o.number LIKE :q OR o.customer_name LIKE :q)';
        $params[':q'] = '%' . $filters['q'] . '%';
    }
    if (($filters['refund_status'] ?? '') !== '') {
        $where[] = 'f.status = :status';
        $params[':status'] = $filters['refund_status'];
    }
    if (($filters['from'] ?? '') !== '') {
        $where[] = 'f.refund_date >= :from';
        $params[':from'] = $filters['from'];
    }
    if (($filters['to'] ?? '') !== '') {
        $where[] = 'f.refund_date <= :to';
        $params[':to'] = $filters['to'];
    }

    return ['sql' => $where ? 'WHERE ' . implode(' AND ', $where) : '', 'params' => $params];
}

function sales_refund_count(array $filters): int
{
    $where = sales_refund_where($filters);

    return (int) db_value(
        "SELECT COUNT(*) FROM sales_refunds f JOIN sales_orders o ON o.id = f.order_id " . $where['sql'],
        $where['params']
    );
}

function sales_refund_list(array $filters, int $limit = 15, int $offset = 0): array
{
    $where = sales_refund_where($filters);
    $limit = max(1, min($limit, 200));
    $offset = max(0, $offset);

    return db_all(
        "SELECT f.*, o.number AS order_number, o.customer_name, sr.number AS return_number
           FROM sales_refunds f
           JOIN sales_orders o ON o.id = f.order_id
           LEFT JOIN sales_returns sr ON sr.id = f.return_id
           {$where['sql']}
          ORDER BY f.refund_date DESC, f.id DESC
          LIMIT $limit OFFSET $offset",
        $where['params']
    );
}

/** KPI retur & refund. */
function returns_overview(): array
{
    $returns = db_one(
        "SELECT COUNT(*) AS total,
                COALESCE(SUM(CASE WHEN status IN ('REQUESTED','APPROVED','IN_TRANSIT','RECEIVED')
                                  THEN 1 ELSE 0 END), 0) AS running,
                COALESCE(SUM(CASE WHEN status = 'COMPLETED' THEN 1 ELSE 0 END), 0) AS completed
           FROM sales_returns"
    );

    $qty = db_one(
        "SELECT COALESCE(SUM(qty_good), 0) AS good,
                COALESCE(SUM(qty_defective), 0) AS defective,
                COALESCE(SUM(qty_rejected), 0) AS rejected
           FROM sales_return_items"
    );

    $refunds = db_one(
        "SELECT COUNT(*) AS total,
                COALESCE(SUM(CASE WHEN status = 'PENDING' THEN amount_minor ELSE 0 END), 0) AS pending,
                COALESCE(SUM(CASE WHEN status = 'COMPLETED' THEN amount_minor ELSE 0 END), 0) AS completed
           FROM sales_refunds"
    );

    return [
        'returns' => (int) ($returns['total'] ?? 0),
        'returns_running' => (int) ($returns['running'] ?? 0),
        'returns_completed' => (int) ($returns['completed'] ?? 0),
        'qty_good' => (int) ($qty['good'] ?? 0),
        'qty_defective' => (int) ($qty['defective'] ?? 0),
        'qty_rejected' => (int) ($qty['rejected'] ?? 0),
        'refunds' => (int) ($refunds['total'] ?? 0),
        'refund_pending_minor' => (int) ($refunds['pending'] ?? 0),
        'refund_completed_minor' => (int) ($refunds['completed'] ?? 0),
    ];
}

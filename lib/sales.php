<?php
/**
 * Domain penjualan offline (S7) — SATU tabel penjualan untuk semua channel.
 *
 * PRINSIP
 *  - Satu database penjualan: `sales_orders` + `sales_order_items` dipakai offline
 *    sekarang DAN marketplace pada S11 (channel + external_order_id sudah disiapkan).
 *  - Input sekali: stok keluar, snapshot FIFO + HPP, dan pembayaran ditulis dari sini,
 *    lalu dibaca modul lain (stok, HPP, laporan) tanpa pencatatan ulang.
 *  - Stok keluar HANYA saat status SHIPPED (barang benar-benar diserahkan).
 *    DRAFT/CONFIRMED/PROCESSING tidak menyentuh stok; CANCELLED sebelum SHIPPED
 *    tidak pernah membuat baris ledger. Tidak ada reservasi stok.
 *  - FIFO per LOKASI SUMBER kategori (HomeStore hanya dari HOMESTORE).
 *  - HPP di-snapshot PER BATCH yang benar-benar keluar (bisa beda tiap batch);
 *    bila ada batch tanpa HPP → baris ditandai BELUM TERSEDIA (bukan Rp0).
 *  - Status pembayaran terpisah dari status pemenuhan. Pembayaran dicatat per
 *    penerimaan uang (`payments`, doc_type SALE) — bukan seluruh total di muka.
 */
declare(strict_types=1);

class SalesException extends RuntimeException
{
}

/** Kategori offline awal (ditanam migrasi v7 sebagai konfigurasi, bukan data bisnis). */
function offline_category_seed(): array
{
    return [
        ['code' => 'HOMESTORE', 'name' => 'HomeStore', 'is_income' => 1,
            'source_location' => 'HOMESTORE', 'sort_order' => 10],
        ['code' => 'RESELLER', 'name' => 'Reseller', 'is_income' => 1,
            'source_location' => 'WAREHOUSE', 'sort_order' => 20],
        ['code' => 'OWNER', 'name' => 'Owner', 'is_income' => 0,
            'source_location' => 'WAREHOUSE', 'sort_order' => 30],
        ['code' => 'ENDORSE', 'name' => 'Endorse', 'is_income' => 0,
            'source_location' => 'WAREHOUSE', 'sort_order' => 40],
        ['code' => 'GIVEAWAY', 'name' => 'Giveaway', 'is_income' => 0,
            'source_location' => 'WAREHOUSE', 'sort_order' => 50],
    ];
}

// --- Status & label -------------------------------------------------------

/** Status pemenuhan barang (urutan alur). */
function sales_statuses(): array
{
    return [
        'DRAFT'      => ['label' => 'Draf',              'tone' => 'muted'],
        'CONFIRMED'  => ['label' => 'Dikonfirmasi',      'tone' => 'info'],
        'PROCESSING' => ['label' => 'Diproses',          'tone' => 'brand'],
        'SHIPPED'    => ['label' => 'Diserahkan',        'tone' => 'warn'],
        'DELIVERED'  => ['label' => 'Diterima',          'tone' => 'ok'],
        'COMPLETED'  => ['label' => 'Selesai',           'tone' => 'ok'],
        'CANCELLED'  => ['label' => 'Dibatalkan',        'tone' => 'danger'],
        'REFUNDED'   => ['label' => 'Dikembalikan',      'tone' => 'danger'],
    ];
}

/** Transisi status pemenuhan yang diizinkan (S7; retur penuh di S8). */
function sales_transitions(): array
{
    return [
        'DRAFT'      => ['CONFIRMED', 'CANCELLED'],
        'CONFIRMED'  => ['PROCESSING', 'CANCELLED'],
        'PROCESSING' => ['SHIPPED', 'CANCELLED'],
        'SHIPPED'    => ['DELIVERED'],
        'DELIVERED'  => ['COMPLETED'],
        'COMPLETED'  => [],
        'CANCELLED'  => [],
        'REFUNDED'   => [],
    ];
}

function sales_status_label(?string $status): string
{
    $map = sales_statuses();

    return $map[(string) $status]['label'] ?? (string) $status;
}

function sales_status_badge(?string $status): string
{
    $map  = sales_statuses();
    $meta = $map[(string) $status] ?? ['label' => (string) $status, 'tone' => 'muted'];

    return badge($meta['label'], $meta['tone']);
}

/** Status pembayaran. */
function sales_payment_statuses(): array
{
    return [
        'UNPAID'       => ['label' => 'Belum dibayar',   'tone' => 'danger'],
        'PARTIAL'      => ['label' => 'Dibayar sebagian', 'tone' => 'warn'],
        'PAID'         => ['label' => 'Lunas',           'tone' => 'ok'],
        'NOT_REQUIRED' => ['label' => 'Tanpa tagihan',   'tone' => 'muted'],
        'REFUNDED'     => ['label' => 'Dikembalikan',    'tone' => 'danger'],
    ];
}

function sales_payment_label(?string $status): string
{
    $map = sales_payment_statuses();

    return $map[(string) $status]['label'] ?? (string) $status;
}

function sales_payment_badge(?string $status): string
{
    $map  = sales_payment_statuses();
    $meta = $map[(string) $status] ?? ['label' => (string) $status, 'tone' => 'muted'];

    return badge($meta['label'], $meta['tone']);
}

/** Metode pembayaran (S7: tanpa akun kas — pemetaan akun di S9). */
function sales_payment_methods(): array
{
    return [
        'CASH'          => 'Tunai',
        'BANK_TRANSFER' => 'Transfer bank',
        'QRIS'          => 'QRIS',
        'MARKETPLACE'   => 'Marketplace (potong pencairan)',
        'OTHER'         => 'Lainnya',
    ];
}

function sales_payment_method_label(?string $method): string
{
    $map = sales_payment_methods();

    return $map[(string) $method] ?? (string) $method;
}

/** Channel penjualan — offline aktif sekarang; marketplace memakai tabel yang sama (S11). */
function sales_channels(): array
{
    return [
        'OFFLINE'    => ['label' => 'Offline',     'marketplace' => false],
        'SHOPEE'     => ['label' => 'Shopee',      'marketplace' => true],
        'TIKTOKSHOP' => ['label' => 'TikTok Shop', 'marketplace' => true],
        'WEBSITE'    => ['label' => 'Website',     'marketplace' => false],
    ];
}

function sales_channel_label(?string $channel): string
{
    $map = sales_channels();

    return $map[(string) $channel]['label'] ?? (string) $channel;
}

// --- Kategori offline -----------------------------------------------------

function offline_categories(bool $activeOnly = false): array
{
    return db_all(
        "SELECT * FROM offline_categories"
        . ($activeOnly ? " WHERE status = 'ACTIVE'" : '')
        . " ORDER BY sort_order ASC, name COLLATE NOCASE"
    );
}

function offline_category_find(int $id): ?array
{
    return db_one("SELECT * FROM offline_categories WHERE id = :id", [':id' => $id]);
}

function offline_category_by_code(string $code): ?array
{
    return db_one("SELECT * FROM offline_categories WHERE code = :c",
        [':c' => strtoupper(trim($code))]);
}

/** Opsi dropdown kategori aktif: id => label (+ penanda non-pemasukan & lokasi). */
function offline_category_options(): array
{
    $options = [];
    foreach (offline_categories(true) as $row) {
        $options[(int) $row['id']] = $row['name']
            . ((int) $row['is_income'] === 1 ? '' : ' · non-pemasukan')
            . ' · stok ' . stock_location_label((string) $row['source_location']);
    }

    return $options;
}

/**
 * Simpan kategori (baru/ubah). Pengguna boleh menambah kategori sendiri dengan
 * pengaturan is_income + source_location sendiri.
 */
function offline_category_save(array $input, ?int $editId = null): int
{
    $code = strtoupper(trim((string) ($input['code'] ?? '')));
    $code = preg_replace('/[^A-Z0-9._-]+/', '-', $code) ?? '';
    $code = trim($code, '-_.');

    $name = trim((string) ($input['name'] ?? ''));
    $isIncome = (string) ($input['is_income'] ?? '1') === '1' ? 1 : 0;
    $location = strtoupper(trim((string) ($input['source_location'] ?? 'WAREHOUSE')));
    $sort = (int) ($input['sort_order'] ?? 60);
    $status = strtoupper(trim((string) ($input['status'] ?? 'ACTIVE')));

    if ($code === '') {
        throw new SalesException('Kode kategori wajib diisi (huruf/angka, contoh: EVENT).');
    }
    if (mb_strlen($code) > 24) {
        throw new SalesException('Kode kategori maksimal 24 karakter.');
    }
    if (mb_strlen($name) < 2) {
        throw new SalesException('Nama kategori minimal 2 karakter.');
    }
    if (!isset(stock_locations()[$location])) {
        throw new SalesException('Lokasi sumber stok tidak dikenal.');
    }
    if (!in_array($status, ['ACTIVE', 'INACTIVE'], true)) {
        throw new SalesException('Status kategori tidak dikenal.');
    }

    $existing = offline_category_by_code($code);
    if ($existing && (int) $existing['id'] !== (int) ($editId ?? 0)) {
        throw new SalesException('Kode kategori "' . $code . '" sudah dipakai.');
    }

    $now = now();

    if ($editId === null) {
        $id = db_transaction(function (PDO $pdo) use ($code, $name, $isIncome, $location, $sort, $status, $now): int {
            $pdo->prepare(
                "INSERT INTO offline_categories
                    (code, name, is_income, source_location, sort_order, status, is_system, created_at, updated_at)
                 VALUES (:code, :name, :income, :loc, :sort, :status, 0, :created, :updated)"
            )->execute([
                ':code' => $code, ':name' => $name, ':income' => $isIncome, ':loc' => $location,
                ':sort' => $sort, ':status' => $status, ':created' => $now, ':updated' => $now,
            ]);

            return (int) $pdo->lastInsertId();
        });

        audit_log('SALES_CATEGORY_CREATED', 'sales.offline', (string) $id,
            'Membuat kategori offline ' . $code . ' — ' . $name
            . ' · ' . ($isIncome ? 'pemasukan' : 'non-pemasukan')
            . ' · stok dari ' . stock_location_label($location));

        return $id;
    }

    $before = offline_category_find($editId);
    if (!$before) {
        throw new SalesException('Kategori tidak ditemukan.');
    }

    db_transaction(function (PDO $pdo) use ($editId, $code, $name, $isIncome, $location, $sort, $status, $now): void {
        $pdo->prepare(
            "UPDATE offline_categories
                SET code = :code, name = :name, is_income = :income,
                    source_location = :loc, sort_order = :sort, status = :status, updated_at = :updated
              WHERE id = :id"
        )->execute([
            ':code' => $code, ':name' => $name, ':income' => $isIncome, ':loc' => $location,
            ':sort' => $sort, ':status' => $status, ':updated' => $now, ':id' => $editId,
        ]);
    });

    audit_log('SALES_CATEGORY_UPDATED', 'sales.offline', (string) $editId,
        'Mengubah kategori offline ' . $before['code'] . ': '
        . ($before['is_income'] ? 'pemasukan' : 'non-pemasukan') . ' → ' . ($isIncome ? 'pemasukan' : 'non-pemasukan')
        . ' · stok ' . stock_location_label((string) $before['source_location']) . ' → '
        . stock_location_label($location) . ' · status ' . $before['status'] . ' → ' . $status);

    return $editId;
}

// --- Nomor dokumen --------------------------------------------------------

function sales_next_number(PDO $pdo): string
{
    $stored = (int) $pdo->query("SELECT value FROM meta WHERE key = 'sales_order_seq'")->fetchColumn();
    $maxCode = (int) $pdo->query(
        "SELECT COALESCE(MAX(CAST(SUBSTR(number, 4) AS INTEGER)), 0)
           FROM sales_orders WHERE number LIKE 'SO-%'"
    )->fetchColumn();

    $next = max($stored, $maxCode) + 1;

    $pdo->prepare(
        "INSERT INTO meta (key, value) VALUES ('sales_order_seq', :v)
         ON CONFLICT(key) DO UPDATE SET value = excluded.value"
    )->execute([':v' => (string) $next]);

    return 'SO-' . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
}

function sales_number_preview(): string
{
    $stored = (int) db_value("SELECT value FROM meta WHERE key = 'sales_order_seq'");
    $maxCode = (int) db_value(
        "SELECT COALESCE(MAX(CAST(SUBSTR(number, 4) AS INTEGER)), 0)
           FROM sales_orders WHERE number LIKE 'SO-%'"
    );

    return 'SO-' . str_pad((string) (max($stored, $maxCode) + 1), 4, '0', STR_PAD_LEFT);
}

// --- Perhitungan ----------------------------------------------------------

/**
 * Hitung ulang total pesanan dari barisnya.
 *
 *   line_total = qty × harga − diskon baris
 *   subtotal   = Σ line_total
 *   total      = subtotal − diskon header + ongkir + lain
 *
 * Diskon header TIDAK dialokasikan ke baris (tidak ada angka karangan); laba kotor
 * memakai revenue = subtotal − diskon header.
 *
 * @return array{subtotal_minor:int,discount_minor:int,total_minor:int,item_count:int,qty_total:int}
 */
function sales_recalc_totals(PDO $pdo, int $orderId): array
{
    $row = $pdo->prepare(
        "SELECT COALESCE(SUM(line_total_minor), 0) AS subtotal,
                COUNT(*) AS items, COALESCE(SUM(qty), 0) AS qty
           FROM sales_order_items WHERE order_id = :id"
    );
    $row->execute([':id' => $orderId]);
    $sum = $row->fetch();

    $order = $pdo->prepare(
        "SELECT discount_minor, shipping_minor, other_minor FROM sales_orders WHERE id = :id"
    );
    $order->execute([':id' => $orderId]);
    $header = $order->fetch();

    $subtotal = (int) ($sum['subtotal'] ?? 0);
    $discount = (int) ($header['discount_minor'] ?? 0);
    $shipping = (int) ($header['shipping_minor'] ?? 0);
    $other    = (int) ($header['other_minor'] ?? 0);
    $total    = $subtotal - $discount + $shipping + $other;

    if ($total < 0) {
        throw new SalesException('Diskon melebihi nilai transaksi. Periksa diskon.');
    }

    $pdo->prepare(
        "UPDATE sales_orders
            SET subtotal_minor = :subtotal, total_minor = :total,
                item_count = :items, qty_total = :qty, updated_at = :at
          WHERE id = :id"
    )->execute([
        ':subtotal' => $subtotal, ':total' => $total,
        ':items' => (int) ($sum['items'] ?? 0), ':qty' => (int) ($sum['qty'] ?? 0),
        ':at' => now(), ':id' => $orderId,
    ]);

    return ['subtotal_minor' => $subtotal, 'discount_minor' => $discount,
        'total_minor' => $total, 'item_count' => (int) ($sum['items'] ?? 0),
        'qty_total' => (int) ($sum['qty'] ?? 0)];
}

/** Status pembayaran diturunkan dari paid_minor vs total & is_income. */
function sales_derive_payment_status(int $paidMinor, int $totalMinor, int $isIncome): string
{
    if ($isIncome !== 1) {
        return 'NOT_REQUIRED';
    }
    if ($paidMinor <= 0) {
        return 'UNPAID';
    }
    if ($paidMinor >= $totalMinor) {
        return 'PAID';
    }

    return 'PARTIAL';
}

/**
 * Normalisasi baris input.
 *
 * @param array<int|string,array<string,mixed>> $raw
 * @return array<int,array{sku_id:int,qty:int,price_minor:int,discount_minor:int,line_total_minor:int,note:?string}>
 */
function sales_normalize_items(array $raw): array
{
    $items = [];
    $errors = [];

    foreach ($raw as $row) {
        if (!is_array($row)) {
            continue;
        }
        $skuId = (int) ($row['sku_id'] ?? 0);
        $qtyRaw = $row['qty'] ?? '';
        $priceRaw = $row['price'] ?? '';
        $discountRaw = $row['discount'] ?? '';

        $qty = is_int($qtyRaw) ? $qtyRaw
            : (preg_match('/^\d+$/', str_replace(['.', ' '], '', trim((string) $qtyRaw)))
                ? (int) str_replace(['.', ' '], '', trim((string) $qtyRaw)) : null);

        if ($skuId <= 0 && ($qty === null || $qty === 0) && trim((string) $priceRaw) === '') {
            continue;   // baris kosong
        }
        if ($skuId <= 0) {
            $errors[] = 'Setiap baris yang diisi harus memilih SKU.';
            continue;
        }
        if ($qty === null || $qty <= 0) {
            $errors[] = 'Jumlah pada setiap baris harus lebih besar dari 0.';
            continue;
        }

        $price = money_minor_parse(is_int($priceRaw) ? (string) $priceRaw : (string) $priceRaw, true);
        if (!$price['ok']) {
            $errors[] = 'Harga baris tidak valid: ' . $price['error'];
            continue;
        }
        $discount = money_minor_parse(is_int($discountRaw) ? (string) $discountRaw : (string) $discountRaw, true);
        if (!$discount['ok']) {
            $errors[] = 'Diskon baris tidak valid: ' . $discount['error'];
            continue;
        }

        $priceMinor = (int) $price['minor'];
        $discountMinor = (int) $discount['minor'];
        $lineTotal = $qty * $priceMinor - $discountMinor;
        if ($lineTotal < 0) {
            $errors[] = 'Diskon baris melebihi nilai baris (qty × harga).';
            continue;
        }

        if (isset($items[$skuId])) {
            $errors[] = 'SKU yang sama muncul lebih dari sekali dalam satu pesanan — gabungkan jumlahnya.';
            continue;
        }

        $sku = db_one("SELECT id FROM skus WHERE id = :id", [':id' => $skuId]);
        if (!$sku) {
            $errors[] = 'Ada SKU yang tidak dikenal.';
            continue;
        }

        $items[$skuId] = [
            'sku_id' => $skuId, 'qty' => $qty,
            'price_minor' => $priceMinor, 'discount_minor' => $discountMinor,
            'line_total_minor' => $lineTotal,
            'note' => trim((string) ($row['note'] ?? '')) ?: null,
        ];
    }

    if (!$items && !$errors) {
        $errors[] = 'Tambahkan minimal satu baris produk.';
    }
    if ($errors) {
        throw new SalesException(implode(' ', $errors));
    }

    return array_values($items);
}

// --- Simpan pesanan -------------------------------------------------------

/**
 * Buat pesanan baru (DRAFT).
 *
 * Tidak menyentuh stok: stok keluar hanya saat `sales_ship_order()`.
 *
 * @return array{id:int,number:string,token:string,total_minor:int}
 */
function sales_create_order(array $input, string $submitToken): array
{
    $submitToken = trim($submitToken);
    if (!preg_match('/^[a-f0-9]{32,64}$/', $submitToken)) {
        throw new SalesException('Token formulir tidak valid. Muat ulang halaman lalu coba lagi.');
    }

    $existing = db_one("SELECT id, number FROM sales_orders WHERE submit_token = :t", [':t' => $submitToken]);
    if ($existing) {
        return ['id' => (int) $existing['id'], 'number' => (string) $existing['number'],
            'token' => $submitToken, 'duplicate' => true,
            'total_minor' => (int) db_value("SELECT total_minor FROM sales_orders WHERE id = :id",
                [':id' => (int) $existing['id']])];
    }

    $categoryId = (int) ($input['offline_category_id'] ?? 0);
    $category = $categoryId > 0 ? offline_category_find($categoryId) : null;
    if (!$category) {
        throw new SalesException('Kategori penjualan wajib dipilih.');
    }
    if ($category['status'] !== 'ACTIVE') {
        throw new SalesException('Kategori "' . $category['name'] . '" tidak aktif. Pilih kategori lain.');
    }

    $orderDate = production_date($input['order_date'] ?? '');
    if ($orderDate === null) {
        throw new SalesException('Tanggal transaksi wajib diisi dengan format tanggal yang benar.');
    }

    $dueDate = trim((string) ($input['due_date'] ?? ''));
    if ($dueDate !== '') {
        $dueDate = production_date($dueDate);
        if ($dueDate === null) {
            throw new SalesException('Tanggal jatuh tempo tidak valid.');
        }
        if ($dueDate < $orderDate) {
            throw new SalesException('Tanggal jatuh tempo tidak boleh sebelum tanggal transaksi.');
        }
    } else {
        $dueDate = null;
    }

    $isIncome = (int) $category['is_income'];
    $location = (string) $category['source_location'];

    $items = sales_normalize_items(is_array($input['items'] ?? null) ? $input['items'] : []);

    $discount = money_minor_parse((string) ($input['discount'] ?? ''), true);
    if (!$discount['ok']) {
        throw new SalesException('Diskon transaksi tidak valid: ' . $discount['error']);
    }
    $shipping = money_minor_parse((string) ($input['shipping'] ?? ''), true);
    if (!$shipping['ok']) {
        throw new SalesException('Ongkir tidak valid: ' . $shipping['error']);
    }
    $other = money_minor_parse((string) ($input['other'] ?? ''), true);
    if (!$other['ok']) {
        throw new SalesException('Biaya lain tidak valid: ' . $other['error']);
    }

    if ($isIncome !== 1 && ((int) $discount['minor'] > 0 || (int) $shipping['minor'] > 0
        || (int) $other['minor'] > 0)) {
        throw new SalesException('Kategori non-pemasukan (Owner/Endorse/Giveaway) tidak memakai '
            . 'diskon/ongkir/biaya — catat nilainya sebagai transaksi keuangan terpisah bila perlu.');
    }

    $note = trim((string) ($input['note'] ?? ''));
    if (mb_strlen($note) > 500) {
        throw new SalesException('Catatan maksimal 500 karakter.');
    }

    $customer = trim((string) ($input['customer_name'] ?? ''));
    $phone = trim((string) ($input['customer_phone'] ?? ''));

    $actor = current_user();

    // Subtotal & total dihitung dari baris yang sudah tervalidasi SEBELUM menulis,
    // karena CHECK database menuntut total = subtotal − diskon + ongkir + lain.
    $subtotal = 0;
    foreach ($items as $item) {
        $subtotal += $item['line_total_minor'];
    }
    $total = $subtotal - (int) $discount['minor'] + (int) $shipping['minor'] + (int) $other['minor'];
    if ($total < 0) {
        throw new SalesException('Diskon melebihi nilai transaksi. Periksa diskon.');
    }
    $qtyTotal = array_sum(array_column($items, 'qty'));

    $result = db_transaction(function (PDO $pdo) use (
        $category, $isIncome, $location, $orderDate, $dueDate, $items,
        $discount, $shipping, $other, $note, $customer, $phone, $submitToken, $actor,
        $subtotal, $total, $qtyTotal
    ): array {
        $number = sales_next_number($pdo);
        $now = now();

        $paymentStatus = sales_derive_payment_status(0, $total, $isIncome);

        $pdo->prepare(
            "INSERT INTO sales_orders
                (number, channel, offline_category_id, is_income, source_location,
                 customer_name, customer_phone, order_date, due_date, status, payment_status,
                 subtotal_minor, discount_minor, shipping_minor, other_minor, total_minor,
                 item_count, qty_total,
                 paid_minor, note, submit_token, created_by, created_at, updated_at)
             VALUES (:number, 'OFFLINE', :category, :income, :loc,
                     :customer, :phone, :date, :due, 'DRAFT', :pstatus,
                     :subtotal, :discount, :shipping, :other, :total,
                     :items, :qty,
                     0, :note, :token, :by, :created, :updated)"
        )->execute([
            ':number' => $number, ':category' => (int) $category['id'],
            ':income' => $isIncome, ':loc' => $location,
            ':customer' => $customer !== '' ? $customer : null,
            ':phone' => $phone !== '' ? $phone : null,
            ':date' => $orderDate, ':due' => $dueDate,
            ':pstatus' => $paymentStatus,
            ':subtotal' => $subtotal,
            ':discount' => (int) $discount['minor'],
            ':shipping' => (int) $shipping['minor'],
            ':other' => (int) $other['minor'],
            ':total' => $total,
            ':items' => count($items), ':qty' => $qtyTotal,
            ':note' => $note !== '' ? $note : null,
            ':token' => $submitToken, ':by' => $actor['id'] ?? null,
            ':created' => $now, ':updated' => $now,
        ]);
        $orderId = (int) $pdo->lastInsertId();

        $insert = $pdo->prepare(
            "INSERT INTO sales_order_items
                (order_id, sku_id, qty, price_minor, discount_minor, line_total_minor, note, created_at)
             VALUES (:order, :sku, :qty, :price, :discount, :line, :note, :at)"
        );
        foreach ($items as $item) {
            $insert->execute([
                ':order' => $orderId, ':sku' => $item['sku_id'], ':qty' => $item['qty'],
                ':price' => $item['price_minor'], ':discount' => $item['discount_minor'],
                ':line' => $item['line_total_minor'], ':note' => $item['note'], ':at' => $now,
            ]);
        }

        $totals = sales_recalc_totals($pdo, $orderId);

        // Status pembayaran awal: non-pemasukan = NOT_REQUIRED.
        $pdo->prepare("UPDATE sales_orders SET payment_status = :s WHERE id = :id")
            ->execute([':s' => sales_derive_payment_status(0, $totals['total_minor'], $isIncome),
                ':id' => $orderId]);

        return ['id' => $orderId, 'number' => $number, 'token' => $submitToken,
            'total_minor' => $totals['total_minor']];
    });

    audit_log('SALES_ORDER_CREATED', 'sales.offline', (string) $result['id'],
        'Membuat pesanan ' . $result['number'] . ' (' . $category['name'] . '): '
        . count($items) . ' SKU · total ' . fmt_minor($result['total_minor'])
        . ' · stok dari ' . stock_location_label($location)
        . ($isIncome === 1 ? '' : ' · non-pemasukan'));

    return $result;
}

/**
 * Ubah pesanan — hanya DRAFT. Nomor, channel, dan status tidak berubah di sini.
 */
function sales_update_order(int $orderId, array $input): void
{
    $order = sales_order_find($orderId);
    if (!$order) {
        throw new SalesException('Pesanan tidak ditemukan.');
    }
    if ($order['status'] !== 'DRAFT') {
        throw new SalesException('Pesanan yang sudah dikonfirmasi tidak bisa diubah. '
            . 'Hanya draf yang dapat diubah.');
    }

    $category = offline_category_find((int) ($input['offline_category_id'] ?? 0));
    if (!$category || $category['status'] !== 'ACTIVE') {
        throw new SalesException('Kategori penjualan wajib dipilih dan harus aktif.');
    }

    $orderDate = production_date($input['order_date'] ?? '');
    if ($orderDate === null) {
        throw new SalesException('Tanggal transaksi tidak valid.');
    }
    $dueDate = trim((string) ($input['due_date'] ?? ''));
    if ($dueDate !== '') {
        $dueDate = production_date($dueDate);
        if ($dueDate === null || $dueDate < $orderDate) {
            throw new SalesException('Tanggal jatuh tempo tidak valid.');
        }
    } else {
        $dueDate = null;
    }

    $isIncome = (int) $category['is_income'];
    $items = sales_normalize_items(is_array($input['items'] ?? null) ? $input['items'] : []);

    $discount = money_minor_parse((string) ($input['discount'] ?? ''), true);
    $shipping = money_minor_parse((string) ($input['shipping'] ?? ''), true);
    $other    = money_minor_parse((string) ($input['other'] ?? ''), true);
    foreach (['diskon' => $discount, 'ongkir' => $shipping, 'biaya lain' => $other] as $label => $parsed) {
        if (!$parsed['ok']) {
            throw new SalesException(ucfirst($label) . ' tidak valid: ' . $parsed['error']);
        }
    }
    if ($isIncome !== 1 && ((int) $discount['minor'] > 0 || (int) $shipping['minor'] > 0
        || (int) $other['minor'] > 0)) {
        throw new SalesException('Kategori non-pemasukan tidak memakai diskon/ongkir/biaya.');
    }

    db_transaction(function (PDO $pdo) use ($orderId, $category, $isIncome, $orderDate, $dueDate,
        $items, $discount, $shipping, $other, $input): void {
        $now = now();

        $pdo->prepare(
            "UPDATE sales_orders
                SET offline_category_id = :category, is_income = :income, source_location = :loc,
                    customer_name = :customer, customer_phone = :phone,
                    order_date = :date, due_date = :due, discount_minor = :discount,
                    shipping_minor = :shipping, other_minor = :other, note = :note, updated_at = :at
              WHERE id = :id"
        )->execute([
            ':category' => (int) $category['id'], ':income' => $isIncome,
            ':loc' => (string) $category['source_location'],
            ':customer' => trim((string) ($input['customer_name'] ?? '')) ?: null,
            ':phone' => trim((string) ($input['customer_phone'] ?? '')) ?: null,
            ':date' => $orderDate, ':due' => $dueDate,
            ':discount' => (int) $discount['minor'], ':shipping' => (int) $shipping['minor'],
            ':other' => (int) $other['minor'],
            ':note' => trim((string) ($input['note'] ?? '')) ?: null,
            ':at' => $now, ':id' => $orderId,
        ]);

        $pdo->prepare("DELETE FROM sales_order_items WHERE order_id = :id")->execute([':id' => $orderId]);

        $insert = $pdo->prepare(
            "INSERT INTO sales_order_items
                (order_id, sku_id, qty, price_minor, discount_minor, line_total_minor, note, created_at)
             VALUES (:order, :sku, :qty, :price, :discount, :line, :note, :at)"
        );
        foreach ($items as $item) {
            $insert->execute([
                ':order' => $orderId, ':sku' => $item['sku_id'], ':qty' => $item['qty'],
                ':price' => $item['price_minor'], ':discount' => $item['discount_minor'],
                ':line' => $item['line_total_minor'], ':note' => $item['note'], ':at' => $now,
            ]);
        }

        $totals = sales_recalc_totals($pdo, $orderId);
        $pdo->prepare("UPDATE sales_orders SET payment_status = :s WHERE id = :id")
            ->execute([':s' => sales_derive_payment_status(0, $totals['total_minor'], $isIncome),
                ':id' => $orderId]);
    });

    audit_log('SALES_ORDER_UPDATED', 'sales.offline', (string) $orderId,
        'Mengubah draf pesanan ' . $order['number'] . ': ' . count($items) . ' SKU · kategori '
        . $category['name']);
}

/**
 * Hapus pesanan — hanya DRAFT yang belum punya pembayaran.
 * Sejak v13: dipindahkan ke Sampah Data (baris pesanan ikut dipotret).
 */
function sales_delete_order(int $orderId, string $reason = ''): void
{
    $order = sales_order_find($orderId);
    if (!$order) {
        throw new SalesException('Pesanan tidak ditemukan.');
    }
    if ($order['status'] !== 'DRAFT') {
        throw new SalesException('Hanya draf pesanan yang bisa dihapus. Pesanan berjalan dibatalkan.');
    }
    if ((int) $order['paid_minor'] > 0) {
        throw new SalesException('Pesanan sudah punya pembayaran — batalkan pesanan, jangan dihapus.');
    }

    trash_move('sales_order', $orderId, $reason);
}

function sales_order_find(int $id): ?array
{
    return db_one(
        "SELECT o.*, c.name AS category_name, c.code AS category_code, c.is_income AS category_is_income,
                u.name AS created_by_name
           FROM sales_orders o
           LEFT JOIN offline_categories c ON c.id = o.offline_category_id
           LEFT JOIN users u ON u.id = o.created_by
          WHERE o.id = :id",
        [':id' => $id]
    );
}

function sales_order_items(int $orderId): array
{
    return db_all(
        "SELECT i.*, s.code AS sku_code, s.status AS sku_status,
                p.code AS product_code, p.name AS product_name,
                ps.name AS series_name, v.color, v.size
           FROM sales_order_items i
           JOIN skus s ON s.id = i.sku_id
           JOIN products p ON p.id = s.product_id
           JOIN product_variants v ON v.id = s.variant_id
           LEFT JOIN product_series ps ON ps.id = p.series_id
          WHERE i.order_id = :id
          ORDER BY p.name COLLATE NOCASE, v.color COLLATE NOCASE, v.size COLLATE NOCASE",
        [':id' => $orderId]
    );
}

/** Snapshot batch (FIFO + HPP) satu baris pesanan. */
function sales_item_batches(int $orderItemId): array
{
    return db_all(
        "SELECT b.*, pb.code AS batch_code, pb.batch_date, pb.completed_at,
                h.effective_date AS hpp_effective_date, h.scope AS hpp_scope
           FROM sales_order_item_batches b
           JOIN production_batches pb ON pb.id = b.batch_id
           LEFT JOIN hpp_entries h ON h.id = b.hpp_entry_id
          WHERE b.order_item_id = :id
          ORDER BY COALESCE(pb.completed_at, pb.batch_date) ASC, pb.id ASC",
        [':id' => $orderItemId]
    );
}

/** Pembayaran satu pesanan. */
function sales_payments(int $orderId): array
{
    return db_all(
        "SELECT p.*, u.name AS created_by_name
           FROM payments p
           LEFT JOIN users u ON u.id = p.created_by
          WHERE p.doc_type = 'SALE' AND p.doc_id = :id AND p.status = 'POSTED'
          ORDER BY p.pay_date ASC, p.id ASC",
        [':id' => $orderId]
    );
}

// --- Status pemenuhan -----------------------------------------------------

/** True bila status boleh berpindah ke $to. */
function sales_can_transition(string $from, string $to): bool
{
    return in_array($to, sales_transitions()[$from] ?? [], true);
}

/**
 * Pindah status pemenuhan (tanpa stok) — kecuali SHIPPED yang punya fungsi sendiri.
 *
 * CANCELLED hanya boleh sebelum barang diserahkan (stok belum keluar).
 */
function sales_set_status(int $orderId, string $to, array $options = []): void
{
    $order = sales_order_find($orderId);
    if (!$order) {
        throw new SalesException('Pesanan tidak ditemukan.');
    }

    $from = (string) $order['status'];
    $to = strtoupper(trim($to));

    if ($to === 'SHIPPED') {
        throw new SalesException('Gunakan aksi "Serahkan / Kirim" untuk memproses penyerahan barang.');
    }
    if (!array_key_exists($to, sales_statuses())) {
        throw new SalesException('Status tidak dikenal.');
    }
    if (!sales_can_transition($from, $to)) {
        throw new SalesException('Tidak bisa mengubah status dari ' . sales_status_label($from)
            . ' ke ' . sales_status_label($to) . '.');
    }
    if ($order['item_count'] === 0 && $to !== 'CANCELLED') {
        throw new SalesException('Pesanan tanpa produk tidak bisa diproses.');
    }
    if ($to === 'CANCELLED' && $order['shipped_at'] !== null) {
        throw new SalesException('Barang sudah diserahkan — pembatalan tidak menghapus riwayat stok. '
            . 'Gunakan modul Retur & Refund (S8).');
    }

    // v18: opsi `at` = waktu PERISTIWA (mis. tanggal selesai asli Shopee untuk
    // posting historis). updated_at tetap waktu nyata pencatatan.
    $eventAt = trim((string) ($options['at'] ?? ''));
    if ($eventAt === '') {
        $eventAt = now();
    }

    $fields = ['status = :status', 'updated_at = :at'];
    $params = [':status' => $to, ':at' => now(), ':id' => $orderId];

    if ($to === 'COMPLETED') {
        $fields[] = 'completed_at = :done';
        $params[':done'] = $eventAt;
    }
    if ($to === 'CANCELLED') {
        $fields[] = 'cancelled_at = :cancel';
        $params[':cancel'] = $eventAt;
    }

    db_exec("UPDATE sales_orders SET " . implode(', ', $fields) . " WHERE id = :id", $params);

    audit_log('SALES_ORDER_' . $to, 'sales.offline', (string) $orderId,
        'Pesanan ' . $order['number'] . ': ' . sales_status_label($from) . ' → ' . sales_status_label($to)
        . ($to === 'CANCELLED' ? ' (stok tidak pernah keluar)' : ''));
}

/**
 * SERAHKAN / KIRIM pesanan — satu-satunya titik stok keluar.
 *
 * Dalam SATU transaksi:
 *   1. guard status (PROCESSING) + shipped_at masih NULL (anti dobel),
 *   2. per SKU: FIFO dari lokasi sumber pesanan (`stock_consume_fifo_in`),
 *   3. per batch yang keluar: snapshot HPP saat ini (`hpp_snapshot_for_sale`),
 *   4. total HPP baris (Σ qty × HPP batch) + HPP rata-rata tertimbang,
 *   5. total HPP pesanan + penanda ketersediaan HPP,
 *   6. status → SHIPPED + shipped_at.
 *
 * Stok kurang pada SKU mana pun → seluruh penyerahan dibatalkan (tidak sebagian).
 *
 * @return array{consumed:int,batches:int,hpp_available:bool,hpp_total_minor:int}
 */
function sales_ship_order(int $orderId, array $options = []): array
{
    return db_transaction(fn(PDO $pdo) => sales_ship_order_in($pdo, $orderId, $options));
}

/**
 * Inti penyerahan barang — WAJIB dipanggil di dalam transaksi milik pemanggil
 * (write-lock sudah diambil). Dipisah (v18) supaya posting penjualan HISTORIS
 * dapat memakai jalur yang sama di dalam SATU transaksi all-or-nothing.
 *
 * Opsi (v18, opsional):
 *   · shipped_at   'Y-m-d H:i:s' = waktu PERISTIWA penyerahan (default: sekarang).
 *                  Mengisi sales_orders.shipped_at DAN stock_ledger.created_at.
 *   · historical   true = penanda posting historis (masuk teks audit).
 *   · ledger_note  teks catatan baris stock_ledger (default: 'Penjualan <nomor>').
 *
 * @return array{consumed:int,batches:int,hpp_available:bool,hpp_total_minor:int}
 */
function sales_ship_order_in(PDO $pdo, int $orderId, array $options = []): array
{
    $order = sales_order_find($orderId);
    if (!$order) {
        throw new SalesException('Pesanan tidak ditemukan.');
    }
    if ($order['status'] !== 'PROCESSING') {
        throw new SalesException('Barang hanya bisa diserahkan dari status DIPROSES. Status sekarang: '
            . sales_status_label((string) $order['status']) . '.');
    }
    if ($order['shipped_at'] !== null) {
        throw new SalesException('Pesanan ini sudah diserahkan — stok tidak boleh keluar dua kali.');
    }

    $items = sales_order_items($orderId);
    if (!$items) {
        throw new SalesException('Pesanan tanpa produk tidak bisa diserahkan.');
    }

    $location = (string) $order['source_location'];

    // Waktu peristiwa (v18): default waktu sekarang; posting historis mengirim
    // tanggal penyerahan asli Shopee.
    $shippedAt = trim((string) ($options['shipped_at'] ?? ''));
    if ($shippedAt === '') {
        $shippedAt = now();
    }
    $hppDate    = substr($shippedAt, 0, 10);
    $historical = !empty($options['historical']);
    $ledgerNote = trim((string) ($options['ledger_note'] ?? ''));
    if ($ledgerNote === '') {
        $ledgerNote = 'Penjualan ' . $order['number'];
    }

    // Cek ketersediaan semua baris lebih dulu (pesan jelas, tidak ada penyerahan sebagian).
    foreach ($items as $item) {
        $available = stock_balance((int) $item['sku_id'], $location);
        if ($available < (int) $item['qty']) {
            throw new SalesException('Stok ' . stock_location_label($location) . ' untuk SKU '
                . $item['sku_code'] . ' tidak mencukupi: tersedia ' . $available . ' pcs, diminta '
                . (int) $item['qty'] . ' pcs. Tidak ada barang yang diserahkan.'
                . ($location === 'HOMESTORE' ? ' Lakukan transfer dari Gudang (menu Stok → Transfer HomeStore) lebih dulu.' : ''));
        }
    }

    {
        // Guard di DALAM transaksi (write-lock sudah diambil) + anti dobel.
        // shipped_at = waktu peristiwa; updated_at = waktu nyata pencatatan.
        $guard = $pdo->prepare(
            "UPDATE sales_orders SET status = 'SHIPPED', shipped_at = :at, updated_at = :upd
              WHERE id = :id AND status = 'PROCESSING' AND shipped_at IS NULL"
        );
        $guard->execute([':at' => $shippedAt, ':upd' => now(), ':id' => $orderId]);
        if ($guard->rowCount() !== 1) {
            throw new SalesException('Pesanan sudah berubah status. Muat ulang halaman.');
        }

        $snapshotInsert = $pdo->prepare(
            "INSERT INTO sales_order_item_batches
                (order_item_id, batch_id, qty, hpp_unit_minor, hpp_total_minor,
                 hpp_entry_id, hpp_available, created_at)
             VALUES (:item, :batch, :qty, :unit, :total, :entry, :available, :at)"
        );
        $updateItem = $pdo->prepare(
            "UPDATE sales_order_items
                SET hpp_total_minor = :total, hpp_unit_minor = :unit,
                    hpp_available = :available, batch_count = :batches
              WHERE id = :id"
        );

        $orderHppTotal = 0;
        $orderQty = 0;
        $orderHppAvailable = true;
        $consumedLines = 0;
        $batchLines = 0;

        foreach ($items as $item) {
            $skuId = (int) $item['sku_id'];
            $qty = (int) $item['qty'];

            $consumed = stock_consume_fifo_in($pdo, $skuId, $qty, [
                'location'      => $location,
                'movement_type' => 'SALE',
                'source_type'   => 'SALES',
                'source_id'     => $orderId,
                'ref_no'        => (string) $order['number'],
                'note'          => $ledgerNote,
                'at'            => $shippedAt,
            ]);
            $consumedLines++;

            $lineHppTotal = 0;
            $lineHppAvailable = true;
            $batchCount = 0;

            foreach ($consumed['consumed'] as $layer) {
                $snapshot = hpp_snapshot_for_sale($skuId, (int) $layer['batch_id'], $hppDate);
                $batchQty = (int) $layer['qty'];
                $batchCount++;

                $unit = $snapshot['hpp_minor'];
                $lineTotal = $snapshot['available'] ? $batchQty * (int) $unit : null;

                if ($snapshot['available']) {
                    $lineHppTotal += (int) $lineTotal;
                } else {
                    $lineHppAvailable = false;
                }

                $snapshotInsert->execute([
                    ':item' => (int) $item['id'], ':batch' => (int) $layer['batch_id'],
                    ':qty' => $batchQty, ':unit' => $unit, ':total' => $lineTotal,
                    ':entry' => $snapshot['entry_id'],
                    ':available' => $snapshot['available'] ? 1 : 0,
                    ':at' => now(),
                ]);
                $batchLines++;
            }

            // HPP baris: total hanya bila SEMUA batch punya HPP; rata-rata tertimbang.
            $lineTotalOut = $lineHppAvailable ? $lineHppTotal : null;
            $lineUnitOut = ($lineHppAvailable && $qty > 0) ? (int) round($lineHppTotal / $qty) : null;

            $updateItem->execute([
                ':total' => $lineTotalOut, ':unit' => $lineUnitOut,
                ':available' => $lineHppAvailable ? 1 : 0,
                ':batches' => $batchCount, ':id' => (int) $item['id'],
            ]);

            if ($lineHppAvailable) {
                $orderHppTotal += $lineHppTotal;
            } else {
                $orderHppAvailable = false;
            }
            $orderQty += $qty;
        }

        $orderHppUnit = ($orderHppAvailable && $orderQty > 0)
            ? (int) round($orderHppTotal / $orderQty) : null;

        $pdo->prepare(
            "UPDATE sales_orders
                SET hpp_total_minor = :total, hpp_unit_minor = :unit, hpp_available = :available,
                    updated_at = :at
              WHERE id = :id"
        )->execute([
            ':total' => $orderHppAvailable ? $orderHppTotal : 0,
            ':unit' => $orderHppUnit,
            ':available' => $orderHppAvailable ? 1 : 0,
            ':at' => now(), ':id' => $orderId,
        ]);

        $result = ['consumed' => $consumedLines, 'batches' => $batchLines,
            'hpp_available' => $orderHppAvailable, 'hpp_total_minor' => $orderHppAvailable ? $orderHppTotal : 0];

        audit_log('SALES_ORDER_SHIPPED', 'sales.offline', (string) $orderId,
            'Menyerahkan pesanan ' . $order['number'] . ' dari ' . stock_location_label($location)
            . ': ' . $result['consumed'] . ' SKU, ' . $result['batches'] . ' batch (FIFO), HPP '
            . ($result['hpp_available'] ? fmt_minor($result['hpp_total_minor']) : 'BELUM TERSEDIA')
            . ($historical ? ' · HISTORIS: waktu peristiwa ' . $shippedAt . ' (ledger bertanggal peristiwa)' : ''));

        return $result;
    }
}

// --- Pembayaran -----------------------------------------------------------

/**
 * Catat satu pembayaran (uang benar-benar diterima).
 *
 * Aturan:
 *  - hanya untuk kategori pemasukan (is_income = 1),
 *  - tidak boleh melebihi sisa tagihan,
 *  - satu baris `payments` = satu penerimaan (nanti menjadi satu transaksi kas di S9),
 *  - `paid_minor` & status pembayaran diturunkan ulang dari Σ pembayaran POSTED.
 *
 * @return array{id:int,amount_minor:int,paid_minor:int,remaining_minor:int,payment_status:string}
 */
function sales_record_payment(int $orderId, array $input): array
{
    $order = sales_order_find($orderId);
    if (!$order) {
        throw new SalesException('Pesanan tidak ditemukan.');
    }
    if ((int) $order['is_income'] !== 1) {
        throw new SalesException('Kategori ini bukan transaksi pemasukan — tidak ada tagihan '
            . '(barang keluar tetap tercatat, nilai uang dicatat sebagai transaksi keuangan terpisah).');
    }
    if (in_array($order['status'], ['DRAFT', 'CANCELLED'], true)) {
        throw new SalesException('Pembayaran hanya bisa dicatat setelah pesanan dikonfirmasi.');
    }

    $amount = money_minor_parse((string) ($input['amount'] ?? ''), false);
    if (!$amount['ok']) {
        throw new SalesException('Nominal pembayaran tidak valid: ' . $amount['error']);
    }
    $amountMinor = (int) $amount['minor'];
    if ($amountMinor <= 0) {
        throw new SalesException('Nominal pembayaran harus lebih besar dari 0.');
    }

    $payDate = production_date($input['pay_date'] ?? '') ?? production_date($order['order_date']);
    if (production_date($input['pay_date'] ?? '') === null && trim((string) ($input['pay_date'] ?? '')) !== '') {
        throw new SalesException('Tanggal pembayaran tidak valid.');
    }

    $method = strtoupper(trim((string) ($input['method'] ?? 'CASH')));
    if (!isset(sales_payment_methods()[$method])) {
        throw new SalesException('Metode pembayaran tidak dikenal.');
    }

    $note = trim((string) ($input['note'] ?? ''));
    if (mb_strlen($note) > 300) {
        throw new SalesException('Catatan pembayaran maksimal 300 karakter.');
    }

    $reference = trim((string) ($input['reference'] ?? ''));
    $actor = current_user();

    $result = db_transaction(function (PDO $pdo) use (
        $orderId, $order, $amountMinor, $payDate, $method, $note, $reference, $actor
    ): array {
        // Hitung ulang di dalam transaksi (paid bisa berubah oleh request lain).
        $sum = $pdo->prepare(
            "SELECT COALESCE(SUM(amount_minor), 0) FROM payments
              WHERE doc_type = 'SALE' AND doc_id = :id AND status = 'POSTED'"
        );
        $sum->execute([':id' => $orderId]);
        $paid = (int) $sum->fetchColumn();

        $total = (int) $order['total_minor'];
        $remaining = $total - $paid;
        if ($amountMinor > $remaining) {
            throw new SalesException('Pembayaran melebihi sisa tagihan. Sisa saat ini '
                . fmt_minor($remaining) . '.');
        }

        $dedupe = 'SALE-PAY-' . bin2hex(random_bytes(8));
        $pdo->prepare(
            "INSERT INTO payments
                (doc_type, doc_id, pay_date, amount_minor, direction, method, reference, note,
                 dedupe_key, status, created_by, created_at)
             VALUES ('SALE', :doc, :date, :amount, 'IN', :method, :ref, :note,
                     :dedupe, 'POSTED', :by, :at)"
        )->execute([
            ':doc' => $orderId, ':date' => $payDate, ':amount' => $amountMinor,
            ':method' => $method, ':ref' => $reference !== '' ? $reference : null,
            ':note' => $note !== '' ? $note : null, ':dedupe' => $dedupe,
            ':by' => $actor['id'] ?? null, ':at' => now(),
        ]);
        $paymentId = (int) $pdo->lastInsertId();

        $newPaid = $paid + $amountMinor;
        $status = sales_derive_payment_status($newPaid, $total, (int) $order['is_income']);

        $pdo->prepare("UPDATE sales_orders SET paid_minor = :paid, payment_status = :status, updated_at = :at
                        WHERE id = :id")
            ->execute([':paid' => $newPaid, ':status' => $status, ':at' => now(), ':id' => $orderId]);

        return ['id' => $paymentId, 'amount_minor' => $amountMinor, 'paid_minor' => $newPaid,
            'remaining_minor' => $total - $newPaid, 'payment_status' => $status];
    });

    audit_log('SALES_PAYMENT', 'sales.offline', (string) $orderId,
        'Pembayaran pesanan ' . $order['number'] . ': ' . fmt_minor($result['amount_minor'])
        . ' (' . sales_payment_method_label($method) . ') · total dibayar '
        . fmt_minor($result['paid_minor']) . ' · sisa ' . fmt_minor($result['remaining_minor'])
        . ' · status ' . sales_payment_label($result['payment_status']));

    return $result;
}

/** Ringkasan uang satu pesanan (dipakai UI & laporan S12). */
function sales_payment_summary(array $order): array
{
    $total = (int) $order['total_minor'];
    $paid = (int) $order['paid_minor'];

    return [
        'total_minor' => $total,
        'paid_minor' => $paid,
        'remaining_minor' => max(0, $total - $paid),
        'payment_status' => (string) $order['payment_status'],
        'is_overdue' => $order['due_date'] !== null
            && $paid < $total
            && (string) $order['due_date'] < hpp_today(),
    ];
}

/**
 * Laba kotor pesanan berdasarkan snapshot HPP batch.
 *
 *   revenue = subtotal − diskon header   (ongkir & biaya lain bukan pendapatan produk)
 *   laba    = revenue − Σ HPP snapshot
 *
 * Hanya dihitung untuk pesanan pemasukan yang sudah diserahkan dan punya HPP lengkap.
 * Bila ada batch tanpa HPP → `final = false` (JANGAN tampilkan angka palsu).
 *
 * @return array{revenue_minor:int,hpp_minor:?int,gross_profit_minor:?int,final:bool,reason:?string}
 */
function sales_gross_profit(array $order): array
{
    $revenue = (int) $order['subtotal_minor'] - (int) $order['discount_minor'];

    if ((int) $order['is_income'] !== 1) {
        return ['revenue_minor' => 0, 'hpp_minor' => null, 'gross_profit_minor' => null,
            'final' => true, 'reason' => 'bukan transaksi pemasukan'];
    }
    if ($order['shipped_at'] === null) {
        return ['revenue_minor' => $revenue, 'hpp_minor' => null, 'gross_profit_minor' => null,
            'final' => false, 'reason' => 'barang belum diserahkan'];
    }
    if ((int) $order['hpp_available'] !== 1) {
        return ['revenue_minor' => $revenue, 'hpp_minor' => null, 'gross_profit_minor' => null,
            'final' => false, 'reason' => 'HPP belum tersedia untuk sebagian batch'];
    }

    $hpp = (int) $order['hpp_total_minor'];

    return ['revenue_minor' => $revenue, 'hpp_minor' => $hpp,
        'gross_profit_minor' => $revenue - $hpp, 'final' => true, 'reason' => null];
}

// --- Daftar, filter, KPI --------------------------------------------------

/** WHERE + params daftar pesanan. */
function sales_order_where(array $filters): array
{
    $where = [];
    $params = [];

    if (($filters['q'] ?? '') !== '') {
        $where[] = '(o.number LIKE :q OR o.customer_name LIKE :q OR o.customer_phone LIKE :q
                     OR EXISTS (SELECT 1 FROM sales_order_items i
                                 JOIN skus s ON s.id = i.sku_id
                                 JOIN products p ON p.id = s.product_id
                                WHERE i.order_id = o.id
                                  AND (s.code LIKE :q OR p.name LIKE :q)))';
        $params[':q'] = '%' . $filters['q'] . '%';
    }
    if (!empty($filters['category_id'])) {
        $where[] = 'o.offline_category_id = :category';
        $params[':category'] = (int) $filters['category_id'];
    }
    if (($filters['status'] ?? '') !== '') {
        $where[] = 'o.status = :status';
        $params[':status'] = $filters['status'];
    }
    if (($filters['payment'] ?? '') !== '') {
        $where[] = 'o.payment_status = :payment';
        $params[':payment'] = $filters['payment'];
    }
    if (($filters['income'] ?? '') !== '') {
        $where[] = 'o.is_income = :income';
        $params[':income'] = $filters['income'] === '1' ? 1 : 0;
    }
    if (($filters['from'] ?? '') !== '') {
        $where[] = 'o.order_date >= :from';
        $params[':from'] = $filters['from'];
    }
    if (($filters['to'] ?? '') !== '') {
        $where[] = 'o.order_date <= :to';
        $params[':to'] = $filters['to'];
    }
    if (!empty($filters['overdue'])) {
        $where[] = "o.due_date IS NOT NULL AND o.due_date < :today
                    AND o.paid_minor < o.total_minor AND o.is_income = 1
                    AND o.status NOT IN ('CANCELLED')";
        $params[':today'] = hpp_today();
    }

    return ['sql' => $where ? 'WHERE ' . implode(' AND ', $where) : '', 'params' => $params];
}

function sales_order_count(array $filters): int
{
    $where = sales_order_where($filters);

    return (int) db_value("SELECT COUNT(*) FROM sales_orders o " . $where['sql'], $where['params']);
}

function sales_order_list(array $filters, int $limit = 20, int $offset = 0): array
{
    $where  = sales_order_where($filters);
    $limit  = max(1, min($limit, 200));
    $offset = max(0, $offset);

    return db_all(
        "SELECT o.*, c.name AS category_name
           FROM sales_orders o
           LEFT JOIN offline_categories c ON c.id = o.offline_category_id
           {$where['sql']}
          ORDER BY o.order_date DESC, o.id DESC
          LIMIT $limit OFFSET $offset",
        $where['params']
    );
}

/** Ringkasan penjualan (KPI). Stok/keuangan tidak dihitung di sini. */
function sales_overview(): array
{
    $row = db_one(
        "SELECT
            COUNT(*) AS total,
            COALESCE(SUM(CASE WHEN status = 'DRAFT' THEN 1 ELSE 0 END), 0) AS draft,
            COALESCE(SUM(CASE WHEN status IN ('CONFIRMED','PROCESSING') THEN 1 ELSE 0 END), 0) AS running,
            COALESCE(SUM(CASE WHEN status IN ('SHIPPED','DELIVERED','COMPLETED') THEN 1 ELSE 0 END), 0) AS shipped,
            COALESCE(SUM(CASE WHEN status = 'CANCELLED' THEN 1 ELSE 0 END), 0) AS cancelled,
            COALESCE(SUM(CASE WHEN is_income = 1 AND status <> 'CANCELLED' THEN total_minor ELSE 0 END), 0) AS sales_total,
            COALESCE(SUM(CASE WHEN is_income = 1 AND status <> 'CANCELLED' THEN paid_minor ELSE 0 END), 0) AS paid_total,
            COALESCE(SUM(CASE WHEN is_income = 1 AND status <> 'CANCELLED' THEN total_minor - paid_minor ELSE 0 END), 0) AS remaining_total
           FROM sales_orders"
    );

    $nonIncome = (int) db_value(
        "SELECT COUNT(*) FROM sales_orders WHERE is_income = 0 AND status <> 'CANCELLED'"
    );
    $overdue = (int) db_value(
        "SELECT COUNT(*) FROM sales_orders
          WHERE is_income = 1 AND due_date IS NOT NULL AND due_date < :today
            AND paid_minor < total_minor AND status NOT IN ('CANCELLED')",
        [':today' => hpp_today()]
    );

    return [
        'total' => (int) ($row['total'] ?? 0),
        'draft' => (int) ($row['draft'] ?? 0),
        'running' => (int) ($row['running'] ?? 0),
        'shipped' => (int) ($row['shipped'] ?? 0),
        'cancelled' => (int) ($row['cancelled'] ?? 0),
        'sales_total' => (int) ($row['sales_total'] ?? 0),
        'paid_total' => (int) ($row['paid_total'] ?? 0),
        'remaining_total' => (int) ($row['remaining_total'] ?? 0),
        'non_income' => $nonIncome,
        'overdue' => $overdue,
        'not_required' => (int) db_value(
            "SELECT COUNT(*) FROM sales_orders WHERE payment_status = 'NOT_REQUIRED'"
        ),
    ];
}

/** Pesanan yang siap diserahkan (antrean pemenuhan). */
function sales_fulfillment_queue(array $filters = [], int $limit = 20, int $offset = 0): array
{
    $where = ["o.status IN ('CONFIRMED', 'PROCESSING')"];
    $params = [];

    if (($filters['q'] ?? '') !== '') {
        $where[] = '(o.number LIKE :q OR o.customer_name LIKE :q)';
        $params[':q'] = '%' . $filters['q'] . '%';
    }

    return [
        'total' => (int) db_value("SELECT COUNT(*) FROM sales_orders o WHERE " . implode(' AND ', $where), $params),
        'rows' => db_all(
            "SELECT o.*, c.name AS category_name
               FROM sales_orders o
               LEFT JOIN offline_categories c ON c.id = o.offline_category_id
              WHERE " . implode(' AND ', $where) . "
              ORDER BY o.order_date ASC, o.id ASC
              LIMIT " . max(1, min($limit, 200)) . " OFFSET " . max(0, $offset),
            $params
        ),
    ];
}

/** Opsi SKU untuk form pesanan (hanya SKU aktif, ditandai stok di lokasi kategori). */
function sales_sku_options(string $location = 'WAREHOUSE'): array
{
    $rows = db_all(
        "SELECT s.id, s.code, s.status, s.price_minor, p.name AS product_name, ps.name AS series_name,
                v.color, v.size,
                COALESCE((SELECT SUM(CASE WHEN l.direction = 'IN' THEN l.qty ELSE -l.qty END)
                            FROM stock_ledger l
                           WHERE l.sku_id = s.id AND l.location = :loc), 0) AS qty_on_hand
           FROM skus s
           JOIN products p ON p.id = s.product_id
           JOIN product_variants v ON v.id = s.variant_id
           LEFT JOIN product_series ps ON ps.id = p.series_id
          WHERE s.status = 'ACTIVE'
          ORDER BY p.name COLLATE NOCASE, v.color COLLATE NOCASE, v.size COLLATE NOCASE",
        [':loc' => $location]
    );

    return $rows;
}

// ---------------------------------------------------------------------------
// KOREKSI SUMBER STOK PESANAN (R2)
//
// `sales_orders.source_location` adalah SNAPSHOT lokasi pada saat pesanan dibuat
// (diambil dari pengaturan kategori). Mengubah pengaturan kategori BELUM TENTU
// mengubah pesanan lama — itu disengaja supaya histori tidak berubah diam-diam.
//
// Koreksi di sini hanya mengubah SATU kolom pada pesanan yang BELUM menyerahkan
// barang. Tidak ada baris ledger yang dibuat/diubah/dihapus, tidak ada nominal
// atau status pembayaran yang disentuh, dan tidak ada dokumen baru.
// ---------------------------------------------------------------------------

/** Lokasi sumber pesanan masih boleh dikoreksi? (belum ada pergerakan stok) */
function sales_source_location_editable(array $order): bool
{
    if (!empty($order['shipped_at'])) {
        return false;
    }
    if (!in_array((string) $order['status'], ['DRAFT', 'CONFIRMED', 'PROCESSING'], true)) {
        return false;
    }

    return (int) db_value(
        "SELECT COUNT(*) FROM stock_ledger WHERE source_type = 'SALES' AND source_id = :id",
        [':id' => (int) $order['id']]
    ) === 0;
}

/**
 * Pratinjau dampak koreksi: ketersediaan tiap SKU pada lokasi tujuan.
 * Hanya membaca — tidak mengubah apa pun.
 *
 * @return array{location:string,label:string,items:array<int,array>,
 *               enough:bool,short_skus:array<int,string>,can_correct:bool,reason:string}
 */
function sales_source_correction_preview(array $order, string $location): array
{
    $location = strtoupper(trim($location));
    $items = [];
    $short = [];

    if (isset(stock_locations()[$location])) {
        foreach (sales_order_items((int) $order['id']) as $item) {
            $available = stock_balance((int) $item['sku_id'], $location);
            $need = (int) $item['qty'];
            $enough = $available >= $need;
            if (!$enough) {
                $short[] = (string) $item['sku_code'];
            }
            $items[] = [
                'sku_id'    => (int) $item['sku_id'],
                'sku'       => (string) $item['sku_code'],
                'product'   => (string) ($item['product_name'] ?? ''),
                'need'      => $need,
                'available' => $available,
                'enough'    => $enough,
            ];
        }
    }

    $current = (string) $order['source_location'];
    $canCorrect = sales_source_location_editable($order) && $location !== $current;

    $reason = '';
    if (!isset(stock_locations()[$location])) {
        $reason = 'Lokasi stok tidak dikenal.';
    } elseif (!empty($order['shipped_at'])) {
        $reason = 'Barang pesanan ini sudah diserahkan — sumber stok tidak bisa diubah lagi.';
    } elseif (!in_array((string) $order['status'], ['DRAFT', 'CONFIRMED', 'PROCESSING'], true)) {
        $reason = 'Pesanan berstatus ' . sales_status_label((string) $order['status'])
            . ' — sumber stok tidak bisa dikoreksi.';
    } elseif (!sales_source_location_editable($order)) {
        $reason = 'Pesanan ini sudah memiliki pergerakan stok — sumber stok tidak bisa dikoreksi.';
    } elseif ($location === $current) {
        $reason = 'Sumber stok sudah ' . stock_location_label($current) . '.';
    }

    return [
        'location'    => $location,
        'label'       => stock_location_label($location),
        'items'       => $items,
        'enough'      => $short === [],
        'short_skus'  => $short,
        'can_correct' => $canCorrect,
        'reason'      => $reason,
    ];
}

/**
 * Koreksi sumber stok pesanan yang BELUM diserahkan.
 *
 * Aman karena:
 *  - guard status/waktu di dalam transaksi tulis (rowCount harus 1),
 *  - ditolak bila sudah ada baris ledger SALE untuk pesanan itu,
 *  - TIDAK menulis/mengubah/menghapus baris stock_ledger sama sekali,
 *  - nominal, status, dan pembayaran tidak disentuh,
 *  - setiap koreksi dicatat di audit log (lokasi lama → baru + alasan).
 *
 * @return array{from:string,to:string,preview:array}
 */
function sales_correct_source_location(int $orderId, string $newLocation, string $reason): array
{
    $order = sales_order_find($orderId);
    if (!$order) {
        throw new SalesException('Pesanan tidak ditemukan.');
    }

    $newLocation = strtoupper(trim($newLocation));
    if (!isset(stock_locations()[$newLocation])) {
        throw new SalesException('Lokasi stok tidak dikenal.');
    }

    $oldLocation = (string) $order['source_location'];
    if ($newLocation === $oldLocation) {
        throw new SalesException('Sumber stok pesanan ini sudah '
            . stock_location_label($oldLocation) . ' — tidak ada yang perlu dikoreksi.');
    }

    if (!empty($order['shipped_at'])) {
        throw new SalesException('Barang pesanan ini sudah diserahkan. Sumber stoknya tidak bisa '
            . 'diubah karena stok memang keluar dari lokasi tersebut.');
    }
    if (!in_array((string) $order['status'], ['DRAFT', 'CONFIRMED', 'PROCESSING'], true)) {
        throw new SalesException('Pesanan berstatus ' . sales_status_label((string) $order['status'])
            . ' tidak bisa dikoreksi sumber stoknya.');
    }

    $reason = trim($reason);
    if (mb_strlen($reason) < 5) {
        throw new SalesException('Alasan koreksi wajib diisi (minimal 5 karakter) untuk audit.');
    }
    if (mb_strlen($reason) > 200) {
        throw new SalesException('Alasan koreksi maksimal 200 karakter.');
    }

    $preview = sales_source_correction_preview($order, $newLocation);

    db_transaction(function (PDO $pdo) use ($orderId, $newLocation): void {
        $moved = $pdo->prepare(
            "SELECT COUNT(*) FROM stock_ledger WHERE source_type = 'SALES' AND source_id = :id"
        );
        $moved->execute([':id' => $orderId]);
        if ((int) $moved->fetchColumn() > 0) {
            throw new SalesException('Pesanan ini sudah memiliki pergerakan stok — koreksi dibatalkan.');
        }

        $stmt = $pdo->prepare(
            "UPDATE sales_orders SET source_location = :loc, updated_at = :at
              WHERE id = :id AND shipped_at IS NULL"
        );
        $stmt->execute([':loc' => $newLocation, ':at' => now(), ':id' => $orderId]);
        if ($stmt->rowCount() !== 1) {
            throw new SalesException('Pesanan sudah berubah (mungkin baru diserahkan). Muat ulang halaman.');
        }
    });

    audit_log('SALES_SOURCE_CORRECTED', 'sales.fulfillment', (string) $orderId,
        'Koreksi sumber stok pesanan ' . $order['number'] . ': '
        . stock_location_label($oldLocation) . ' → ' . stock_location_label($newLocation)
        . ' · alasan: ' . $reason
        . ' · tanpa pergerakan stok (belum diserahkan)');

    return ['from' => $oldLocation, 'to' => $newLocation, 'preview' => $preview];
}

// ---------------------------------------------------------------------------
// KOREKSI SUMBER STOK MASSAL (belum diserahkan)
//
// Memakai mekanisme koreksi yang SAMA dengan sales_correct_source_location():
// hanya mengubah kolom sales_orders.source_location. Tidak menulis stock_ledger,
// tidak membuat transfer/pembayaran/transaksi keuangan, tidak mengubah SKU,
// qty, harga, maupun data sumber marketplace.
// ---------------------------------------------------------------------------

/** Hanya OWNER/ADMIN (dan punya izin ubah Pengiriman) yang boleh koreksi massal. */
function sales_source_bulk_can_write(?array $user = null): bool
{
    $user = $user ?? current_user();
    if (!$user) {
        return false;
    }
    $roles = array_map('strtoupper', (array) ($user['roles'] ?? []));
    if (!array_intersect($roles, ['OWNER', 'ADMIN'])) {
        return false;
    }

    return can('sales.fulfillment', 'EDIT', $user);
}

/**
 * Pratinjau koreksi sumber stok massal — READ-ONLY, tidak menulis apa pun.
 *
 * @param array<int,int|string> $orderIds
 * @return array{location:string,label:string,total_selected:int,affected:array<int,array>,
 *               skipped:array<int,array>,skus:array<int,array>,total_qty:int,enough:bool,
 *               short_skus:array<int,string>,can_apply:bool,reason:string}
 */
function sales_source_bulk_preview(array $orderIds, string $newLocation): array
{
    $location = strtoupper(trim($newLocation));
    $label    = stock_location_label($location);

    $out = [
        'location' => $location, 'label' => $label,
        'total_selected' => 0, 'affected' => [], 'skipped' => [],
        'skus' => [], 'total_qty' => 0,
        'enough' => false, 'short_skus' => [], 'can_apply' => false, 'reason' => '',
    ];

    if (!isset(stock_locations()[$location])) {
        $out['reason'] = 'Lokasi stok tidak dikenal.';

        return $out;
    }

    $ids = [];
    foreach ($orderIds as $id) {
        $id = (int) $id;
        if ($id > 0) {
            $ids[$id] = $id;
        }
    }
    $out['total_selected'] = count($ids);
    if (!$ids) {
        $out['reason'] = 'Pilih minimal satu pesanan.';

        return $out;
    }

    $need = [];
    foreach ($ids as $id) {
        $order = sales_order_find($id);
        if (!$order) {
            $out['skipped'][] = ['id' => $id, 'number' => '#' . $id, 'reason' => 'Pesanan tidak ditemukan'];
            continue;
        }
        if (!empty($order['shipped_at'])) {
            $out['skipped'][] = ['id' => $id, 'number' => (string) $order['number'],
                'reason' => 'Sudah diserahkan — tidak bisa diubah'];
            continue;
        }
        if (!in_array((string) $order['status'], ['DRAFT', 'CONFIRMED', 'PROCESSING'], true)) {
            $out['skipped'][] = ['id' => $id, 'number' => (string) $order['number'],
                'reason' => 'Status ' . sales_status_label((string) $order['status']) . ' — tidak bisa diubah'];
            continue;
        }
        if (!sales_source_location_editable($order)) {
            $out['skipped'][] = ['id' => $id, 'number' => (string) $order['number'],
                'reason' => 'Sudah ada pergerakan stok — tidak bisa diubah'];
            continue;
        }
        if ((string) $order['source_location'] === $location) {
            $out['skipped'][] = ['id' => $id, 'number' => (string) $order['number'],
                'reason' => 'Sudah bersumber ' . $label];
            continue;
        }

        foreach (sales_order_items($id) as $item) {
            $skuId = (int) $item['sku_id'];
            if (!isset($need[$skuId])) {
                $need[$skuId] = ['sku_id' => $skuId, 'sku' => (string) $item['sku_code'],
                    'product' => (string) ($item['product_name'] ?? ''), 'qty' => 0];
            }
            $need[$skuId]['qty'] += (int) $item['qty'];
        }

        $out['affected'][] = [
            'id' => $id, 'number' => (string) $order['number'],
            'from' => (string) $order['source_location'],
            'qty' => (int) $order['qty_total'],
        ];
        $out['total_qty'] += (int) $order['qty_total'];
    }

    foreach ($need as $skuId => $row) {
        $available = stock_balance((int) $skuId, $location);
        $row['available'] = $available;
        $row['enough'] = $available >= (int) $row['qty'];
        if (!$row['enough']) {
            $out['short_skus'][] = (string) $row['sku'];
        }
        $out['skus'][] = $row;
    }

    $out['enough']    = $out['short_skus'] === [];
    $out['can_apply'] = $out['affected'] !== [] && $out['enough'];

    if ($out['affected'] === []) {
        $out['reason'] = 'Tidak ada pesanan yang bisa dikoreksi pada pilihan ini.';
    } elseif (!$out['enough']) {
        $out['reason'] = 'Stok ' . $label . ' tidak cukup untuk: ' . implode(', ', $out['short_skus'])
            . '. Perubahan dibatalkan — stok tidak boleh minus.';
    }

    return $out;
}

/**
 * Terapkan koreksi sumber stok massal — SATU transaksi untuk semua pesanan.
 *
 * ALL-OR-NOTHING: bila stok lokasi tujuan tidak cukup untuk seluruh pesanan terpilih,
 * TIDAK ADA yang diubah (tidak ada perubahan sebagian).
 *
 * @param array<int,int|string> $orderIds
 * @return array{affected:int,to:string,label:string,numbers:array<int,string>,skus:array<int,array>}
 */
function sales_source_bulk_correct(array $orderIds, string $newLocation, string $reason): array
{
    $reason = trim($reason);
    if (mb_strlen($reason) < 5) {
        throw new SalesException('Alasan koreksi wajib diisi (minimal 5 karakter) untuk audit.');
    }
    if (mb_strlen($reason) > 200) {
        throw new SalesException('Alasan koreksi maksimal 200 karakter.');
    }

    $location = strtoupper(trim($newLocation));
    if (!isset(stock_locations()[$location])) {
        throw new SalesException('Lokasi stok tidak dikenal.');
    }

    $result = db_transaction(function (PDO $pdo) use ($orderIds, $location): array {
        // Pemeriksaan ulang DI DALAM transaksi (write-lock sudah diambil).
        $preview = sales_source_bulk_preview($orderIds, $location);
        if ($preview['affected'] === []) {
            throw new SalesException('Tidak ada pesanan yang bisa dikoreksi pada pilihan ini.');
        }
        if (!$preview['enough']) {
            throw new SalesException('Stok ' . $preview['label'] . ' tidak cukup untuk: '
                . implode(', ', $preview['short_skus']) . '. Tidak ada pesanan yang diubah.');
        }

        $upd = $pdo->prepare(
            "UPDATE sales_orders SET source_location = :loc, updated_at = :at
              WHERE id = :id AND shipped_at IS NULL"
        );
        foreach ($preview['affected'] as $row) {
            $order = sales_order_find((int) $row['id']);
            if (!$order || !sales_source_location_editable($order)) {
                throw new SalesException('Pesanan ' . $row['number']
                    . ' berubah saat proses — perubahan dibatalkan seluruhnya.');
            }
            $upd->execute([':loc' => $location, ':at' => now(), ':id' => (int) $row['id']]);
            if ($upd->rowCount() !== 1) {
                throw new SalesException('Pesanan ' . $row['number']
                    . ' gagal diperbarui — perubahan dibatalkan seluruhnya.');
            }
        }

        return $preview;
    });

    // Audit log per pesanan (sama seperti koreksi tunggal) + satu ringkasan.
    foreach ($result['affected'] as $row) {
        audit_log('SALES_SOURCE_CORRECTED', 'sales.fulfillment', (string) $row['id'],
            'Koreksi sumber stok pesanan ' . $row['number'] . ': '
            . stock_location_label((string) $row['from']) . ' → ' . stock_location_label($location)
            . ' · alasan: ' . $reason
            . ' · tanpa pergerakan stok (belum diserahkan) [massal]');
    }
    audit_log('SALES_SOURCE_BULK_CORRECTED', 'sales.fulfillment', null,
        'Koreksi massal sumber stok: ' . count($result['affected']) . ' pesanan → '
        . stock_location_label($location) . ' · ' . $result['total_qty'] . ' pcs · alasan: ' . $reason);

    return [
        'affected' => count($result['affected']),
        'to' => $location,
        'label' => (string) $result['label'],
        'numbers' => array_column($result['affected'], 'number'),
        'skus' => $result['skus'],
        'preview' => $result,
    ];
}

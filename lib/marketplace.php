<?php
/**
 * MOONCALLS NEXT — MARKETPLACE Shopee & TikTok Shop (S11, schema v11).
 *
 * Lapisan SUMBER/INTEGRASI — bukan sistem penjualan kedua:
 *
 * 1. Impor pesanan TIDAK PERNAH langsung menyimpan data. Alurnya wajib:
 *    unggah → baca → pemetaan kolom → pemetaan SKU → validasi → pratinjau →
 *    konfirmasi → simpan. Sebelum konfirmasi tidak ada `sales_orders` baru.
 * 2. Pesanan masuk ke tabel `sales_orders` yang SAMA (channel SHOPEE/TIKTOKSHOP)
 *    dengan status PROCESSING dan **tidak menyentuh stok**. Stok keluar hanya
 *    lewat `sales_ship_order()` (S7) di halaman Pengiriman.
 * 3. SKU marketplace yang tidak dikenal TIDAK membuat produk/SKU baru —
 *    masuk daftar pemeriksaan (NEED_MAPPING).
 * 4. Nilai pesanan BUKAN uang masuk. Hanya pencairan (net) yang benar-benar
 *    diterima yang menambah Kas & Bank, lewat `payments` doc_type SETTLEMENT →
 *    tepat satu transaksi kas (engine S9). `received_net` tidak disimpan.
 * 5. Potongan marketplace hanya untuk ANALISIS settlement — tidak otomatis
 *    menjadi pengeluaran S10 (tidak ada arus kas terpisah).
 * 6. Refund marketplace yang sudah dipotong di settlement dicatat sebagai
 *    dokumen refund metode MARKETPLACE (S8) → TIDAK membuat kas keluar, dan
 *    tidak boleh dicatat dua kali untuk (settlement, order) yang sama.
 */
declare(strict_types=1);

class MarketplaceException extends RuntimeException
{
}

// --- Kanal & jenis --------------------------------------------------------

function marketplace_channels(): array
{
    return [
        'SHOPEE'      => ['label' => 'Shopee',      'tone' => 'warn', 'short' => 'SHP'],
        'TIKTOKSHOP'  => ['label' => 'TikTok Shop', 'tone' => 'info', 'short' => 'TTK'],
    ];
}

function marketplace_channel_label(?string $channel): string
{
    $map = marketplace_channels();

    return $map[(string) $channel]['label'] ?? (string) $channel;
}

function marketplace_channel_tone(?string $channel): string
{
    $map = marketplace_channels();

    return $map[(string) $channel]['tone'] ?? 'muted';
}

function marketplace_channel_valid(?string $channel): bool
{
    return isset(marketplace_channels()[(string) $channel]);
}

function marketplace_kinds(): array
{
    return [
        'ORDER'      => ['label' => 'Pesanan'],
        'SETTLEMENT' => ['label' => 'Pencairan / Settlement'],
    ];
}

function marketplace_kind_label(?string $kind): string
{
    $map = marketplace_kinds();

    return $map[(string) $kind]['label'] ?? (string) $kind;
}

// --- Status pesanan marketplace ------------------------------------------

/**
 * Peta status marketplace → status MOONCALLS.
 *
 * Marketplace TIDAK PERNAH mengubah status menjadi SHIPPED (satu-satunya titik
 * stok keluar adalah halaman Pengiriman). Status "dikirim/selesai" hanya dipakai
 * untuk memberi tahu operator bahwa barang perlu dikirim.
 *
 * @return array{mapped:?string,flag:?string,label:string,known:bool}
 */
function marketplace_map_status(?string $raw): array
{
    $key = marketplace_normalize_status((string) $raw);

    $table = [
        // Belum ada uang / menunggu proses → tetap PROCESSING di sistem.
        'unpaid' => ['PROCESSING', null, 'Belum dibayar'],
        'belum dibayar' => ['PROCESSING', null, 'Belum dibayar'],
        'belum bayar' => ['PROCESSING', null, 'Belum dibayar'],
        'pending' => ['PROCESSING', null, 'Menunggu'],
        'menunggu pembayaran' => ['PROCESSING', null, 'Menunggu pembayaran'],
        'awaiting payment' => ['PROCESSING', null, 'Menunggu pembayaran'],
        'ready to ship' => ['PROCESSING', null, 'Siap dikirim'],
        'siap dikirim' => ['PROCESSING', null, 'Siap dikirim'],
        'to ship' => ['PROCESSING', null, 'Siap dikirim'],
        'perlu dikirim' => ['PROCESSING', null, 'Siap dikirim'],
        'processed' => ['PROCESSING', null, 'Diproses'],
        'diproses' => ['PROCESSING', null, 'Diproses'],
        'processing' => ['PROCESSING', null, 'Diproses'],
        'in process' => ['PROCESSING', null, 'Diproses'],
        'sedang diproses' => ['PROCESSING', null, 'Diproses'],
        'menunggu pengiriman' => ['PROCESSING', null, 'Menunggu pengiriman'],
        'awaiting shipment' => ['PROCESSING', null, 'Menunggu pengiriman'],
        'preparing' => ['PROCESSING', null, 'Disiapkan'],
        // Dikirim di marketplace → TETAP PROCESSING (stok belum keluar di sistem).
        'shipped' => ['PROCESSING', null, 'Dikirim (perlu diserahkan di sistem)'],
        'dikirim' => ['PROCESSING', null, 'Dikirim (perlu diserahkan di sistem)'],
        'sedang dikirim' => ['PROCESSING', null, 'Sedang dikirim'],
        // v18.1: Shopee Indonesia memakai "Telah Dikirim" (barang sudah diserahkan ke ekspedisi).
        // Tetap PROCESSING — stok belum keluar di sistem (bukan COMPLETED).
        'telah dikirim' => ['PROCESSING', null, 'Telah dikirim (perlu diserahkan di sistem)'],
        'in transit' => ['PROCESSING', null, 'Dalam pengiriman'],
        'dalam pengiriman' => ['PROCESSING', null, 'Dalam pengiriman'],
        'shipping' => ['PROCESSING', null, 'Dalam pengiriman'],
        'handed over to courier' => ['PROCESSING', null, 'Diserahkan ke kurir'],
        // Selesai / diterima.
        'delivered' => ['DELIVERED', null, 'Diterima'],
        'diterima' => ['DELIVERED', null, 'Diterima'],
        'completed' => ['COMPLETED', null, 'Selesai'],
        'selesai' => ['COMPLETED', null, 'Selesai'],
        'pesanan selesai' => ['COMPLETED', null, 'Selesai'],
        'order completed' => ['COMPLETED', null, 'Selesai'],
        // Batal.
        'cancelled' => ['CANCELLED', null, 'Dibatalkan'],
        'canceled' => ['CANCELLED', null, 'Dibatalkan'],
        'dibatalkan' => ['CANCELLED', null, 'Dibatalkan'],
        'batal' => ['CANCELLED', null, 'Dibatalkan'],
        'ditolak' => ['CANCELLED', null, 'Ditolak'],
        'cancelled by seller' => ['CANCELLED', null, 'Dibatalkan penjual'],
        'cancelled by buyer' => ['CANCELLED', null, 'Dibatalkan pembeli'],
        // Pengembalian / refund → FLAG (bukan perubahan status otomatis).
        'return' => ['PROCESSING', 'REFUND', 'Retur'],
        'returned' => ['PROCESSING', 'REFUND', 'Barang dikembalikan'],
        'pengembalian' => ['PROCESSING', 'REFUND', 'Pengembalian'],
        'dikembalikan' => ['PROCESSING', 'REFUND', 'Dikembalikan'],
        'return in progress' => ['PROCESSING', 'REFUND', 'Retur diproses'],
        'sedang dikembalikan' => ['PROCESSING', 'REFUND', 'Sedang dikembalikan'],
        'refund' => ['PROCESSING', 'REFUND', 'Refund'],
        'refunded' => ['PROCESSING', 'REFUND', 'Dana dikembalikan'],
        'dana dikembalikan' => ['PROCESSING', 'REFUND', 'Dana dikembalikan'],
        'refund completed' => ['PROCESSING', 'REFUND', 'Refund selesai'],
        'pengembalian dana selesai' => ['PROCESSING', 'REFUND', 'Refund selesai'],
    ];

    if ($key === '') {
        return ['mapped' => null, 'flag' => null, 'label' => 'Kosong', 'known' => false];
    }
    if (!isset($table[$key])) {
        return ['mapped' => null, 'flag' => null, 'label' => (string) $raw, 'known' => false];
    }

    [$mapped, $flag, $label] = $table[$key];

    return ['mapped' => $mapped, 'flag' => $flag, 'label' => $label, 'known' => true];
}

function marketplace_normalize_status(string $raw): string
{
    $raw = mb_strtolower(trim($raw));
    $raw = str_replace(["\xC2\xA0", '_', '-', '/'], ' ', $raw);
    $raw = preg_replace('/[^\p{L}\p{N} ]+/u', ' ', $raw) ?? $raw;

    return trim(preg_replace('/\s+/', ' ', $raw) ?? $raw);
}

// --- Definisi kolom & pemetaan -------------------------------------------

function marketplace_order_fields(): array
{
    return [
        'order_id' => ['label' => 'ID Pesanan', 'required' => true, 'aliases' => [
            'order id', 'no pesanan', 'nomor pesanan', 'order no', 'order number', 'pesanan',
            'no. pesanan', 'kode pesanan', 'order id (shopee)', 'nomor order', 'id pesanan',
            'order/adjustment id', 'order sn', 'no. order', 'nomor transaksi']],
        'order_status' => ['label' => 'Status Pesanan', 'aliases' => [
            'status pesanan', 'order status', 'status order', 'status', 'status transaksi',
            'order state', 'status pengiriman']],
        'order_date' => ['label' => 'Tanggal Pesanan', 'aliases' => [
            'tanggal pesanan', 'waktu pesanan', 'order date', 'created time', 'tanggal order',
            'waktu order dibuat', 'tanggal transaksi', 'order time', 'created at', 'tanggal',
            'waktu pesanan dibuat']],
        'customer' => ['label' => 'Nama Pembeli', 'aliases' => [
            'nama pembeli', 'pembeli', 'buyer username', 'nama penerima', 'customer name',
            'username (pembeli)', 'buyer name', 'recipient', 'nama customer', 'nama']],
        'sku' => ['label' => 'SKU Marketplace', 'aliases' => [
            'sku', 'sku marketplace', 'nomor referensi sku', 'seller sku', 'sku induk',
            'kode produk', 'sku produk', 'variation sku', 'seller sku id', 'sku id',
            'product sku', 'kode sku']],
        'product_name' => ['label' => 'Nama Produk', 'aliases' => [
            'nama produk', 'product name', 'nama barang', 'produk', 'item name']],
        'variant' => ['label' => 'Variasi', 'aliases' => [
            'variasi', 'variation', 'varian', 'opsi variasi', 'variation name', 'warna ukuran']],
        'qty' => ['label' => 'Jumlah', 'required' => true, 'aliases' => [
            'jumlah', 'quantity', 'qty', 'kuantitas', 'jumlah produk', 'item quantity',
            'quantity purchased', 'jumlah barang']],
        'price' => ['label' => 'Harga Satuan', 'required' => true, 'aliases' => [
            'harga', 'harga satuan', 'unit price', 'price', 'harga produk', 'item price',
            'harga jual', 'harga barang', 'sku unit price']],
        'discount' => ['label' => 'Diskon Baris', 'aliases' => [
            'diskon', 'potongan', 'diskon penjual', 'seller discount', 'total diskon',
            'diskon produk', 'item discount', 'sku discount']],
        'shipping' => ['label' => 'Ongkir', 'aliases' => [
            'ongkir', 'ongkos kirim', 'shipping fee', 'biaya kirim', 'biaya pengiriman',
            'shipping', 'ongkos']],
        'order_total' => ['label' => 'Total Pesanan', 'aliases' => [
            'total', 'total pembayaran', 'grand total', 'order total', 'total pesanan',
            'total transaksi', 'order amount']],
        'payment_method' => ['label' => 'Metode Pembayaran', 'aliases' => [
            'metode pembayaran', 'payment method', 'cara pembayaran', 'payment channel']],
        'note' => ['label' => 'Catatan', 'aliases' => ['catatan', 'note', 'remarks', 'keterangan']],
        // v18 — kolom opsional untuk impor penjualan HISTORIS. Tidak wajib; bila tidak
        // ada/terpetakan, nilainya kosong dan impor biasa berjalan seperti sebelumnya.
        'ship_date' => ['label' => 'Tanggal Pengiriman (Shopee)', 'aliases' => [
            'waktu pengiriman diatur', 'tanggal pengiriman', 'waktu pengiriman', 'tanggal kirim',
            'shipped time', 'ship time', 'shipping time', 'tanggal diserahkan']],
        'complete_date' => ['label' => 'Tanggal Selesai', 'aliases' => [
            'waktu pesanan selesai', 'tanggal pesanan selesai', 'tanggal selesai', 'waktu selesai',
            'completed time', 'order completed time', 'tanggal diterima',
            // TikTok Shop — kolom "Delivered Time" (v19)
            'delivered time', 'waktu diterima', 'waktu tiba']],
        'returned_qty' => ['label' => 'Jumlah Retur', 'aliases' => [
            'returned quantity', 'returned qty', 'jumlah retur', 'jumlah dikembalikan', 'qty retur',
            // TikTok Shop — kolom "Sku Quantity of return" (v19)
            'sku quantity of return', 'sku qty of return', 'quantity of return']],
    ];
}

function marketplace_settlement_fields(): array
{
    return [
        'settlement_ref' => ['label' => 'Referensi Pencairan', 'aliases' => [
            'no pencairan', 'id pencairan', 'withdrawal id', 'nomor pencairan', 'payout id',
            'no. pengajuan pencairan', 'no pengajuan pencairan', 'transaction id', 'ref',
            'reference', 'settlement id', 'no pencairan dana', 'nomor pencairan dana',
            'withdrawal', 'pencairan']],
        'order_id' => ['label' => 'ID Pesanan', 'aliases' => [
            'order id', 'no pesanan', 'nomor pesanan', 'id pesanan', 'order no', 'order number',
            'order/adjustment id', 'no. pesanan', 'order sn']],
        'gross' => ['label' => 'Nilai Penjualan', 'required' => true, 'aliases' => [
            'nilai penjualan', 'total penjualan', 'gross', 'gross sales', 'penjualan',
            'order amount', 'total penjualan (rp)', 'amount', 'sales', 'nilai transaksi',
            'total transaksi']],
        'voucher' => ['label' => 'Voucher / Subsidi', 'aliases' => [
            'voucher', 'voucher discount', 'diskon voucher', 'subsidi', 'voucher penjual',
            'seller voucher', 'subsidi promo']],
        'admin' => ['label' => 'Biaya Administrasi', 'aliases' => [
            'biaya administrasi', 'admin fee', 'biaya admin', 'administrasi', 'admin']],
        'service' => ['label' => 'Biaya Layanan', 'aliases' => [
            'biaya layanan', 'service fee', 'biaya layanan marketplace', 'biaya layanan (rp)',
            'service charge', 'layanan']],
        'promo' => ['label' => 'Biaya Promosi', 'aliases' => [
            'biaya promosi', 'promo', 'campaign', 'biaya kampanye', 'promotion fee',
            'biaya promosi (rp)', 'promo fee', 'campaign fee']],
        'affiliate' => ['label' => 'Komisi Affiliate', 'aliases' => [
            'komisi affiliate', 'affiliate', 'biaya affiliate', 'affiliate commission',
            'komisi afiliasi', 'affiliate fee']],
        'other' => ['label' => 'Potongan Lain', 'required' => true, 'aliases' => [
            'potongan lain', 'biaya lain', 'other deduction', 'other fee', 'penyesuaian',
            'potongan lainnya', 'biaya lainnya', 'other']],
        'refund' => ['label' => 'Refund / Penyesuaian', 'aliases' => [
            'refund', 'pengembalian dana', 'pengembalian', 'dana dikembalikan', 'refund amount',
            'refund penjual', 'total refund']],
        'net' => ['label' => 'Nilai Bersih', 'required' => true, 'aliases' => [
            'nilai bersih', 'net', 'net settlement', 'jumlah pencairan', 'total pencairan',
            'pencairan', 'net amount', 'amount released', 'nilai pencairan', 'dana diterima',
            'total diterima', 'net sales']],
        'date' => ['label' => 'Tanggal Pencairan', 'aliases' => [
            'tanggal', 'date', 'tanggal pencairan', 'settlement date', 'waktu', 'tanggal cair',
            'release date']],
    ];
}

/** Normalisasi judul kolom untuk pencocokan alias. */
function marketplace_normalize_header(string $header): string
{
    $header = mb_strtolower(trim($header));
    $header = str_replace(["\xC2\xA0", '_'], ' ', $header);
    $header = preg_replace('/[^\p{L}\p{N} ]+/u', ' ', $header) ?? $header;

    return trim(preg_replace('/\s+/', ' ', $header) ?? $header);
}

/**
 * Petakan judul kolom file ke field internal.
 *
 * @return array{map:array<string,?string>,scores:array<string,int>,missing:array<int,string>,
 *               ok:bool,error:?string}
 */
function marketplace_map_headers(array $headers, array $fields): array
{
    $normalized = [];
    foreach ($headers as $header) {
        $normalized[(string) $header] = marketplace_normalize_header((string) $header);
    }

    $map = [];
    $scores = [];
    $used = [];

    foreach ($fields as $field => $def) {
        $best = null;
        $bestScore = 0;

        foreach ($normalized as $original => $norm) {
            if ($norm === '' || isset($used[$original])) {
                continue;
            }
            foreach ($def['aliases'] as $alias) {
                $aliasNorm = marketplace_normalize_header($alias);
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

        if ($best !== null) {
            $map[$field] = $best;
            $scores[$field] = $bestScore;
            $used[$best] = true;
        } else {
            $map[$field] = null;
            $scores[$field] = 0;
        }
    }

    $missing = [];
    foreach ($fields as $field => $def) {
        if (!empty($def['required']) && ($map[$field] ?? null) === null) {
            $missing[] = (string) $def['label'];
        }
    }

    return [
        'map' => $map,
        'scores' => $scores,
        'missing' => $missing,
        'ok' => $missing === [],
        'error' => $missing === [] ? null
            : 'Kolom wajib belum terpetakan: ' . implode(', ', $missing) . '.',
    ];
}

/** Nilai satu field dari baris mentah memakai peta kolom. */
function marketplace_field_value(array $row, array $map, string $field): string
{
    $header = $map[$field] ?? null;
    if ($header === null || !array_key_exists($header, $row)) {
        return '';
    }

    return trim((string) $row[$header]);
}

// --- Parser nilai ---------------------------------------------------------

function marketplace_parse_money(string $raw, bool $allowEmpty = true): ?int
{
    $parsed = money_minor_parse($raw, $allowEmpty);

    return $parsed['ok'] ? (int) $parsed['minor'] : null;
}

function marketplace_parse_qty(string $raw): ?int
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    $raw = str_replace([' ', "\xC2\xA0"], '', $raw);
    if (preg_match('/^[0-9]+([.,][0-9]+)?$/', $raw)) {
        $raw = str_replace(',', '.', $raw);
        $value = (float) $raw;
        if ($value <= 0) {
            return null;
        }

        return (int) round($value);
    }

    return null;
}

function marketplace_parse_date(string $raw): ?string
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    if (preg_match('/(\d{4})-(\d{2})-(\d{2})/', $raw, $m)) {
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $m[1] . '-' . $m[2] . '-' . $m[3] : null;
    }
    if (preg_match('#^(\d{1,2})[/-](\d{1,2})[/-](\d{4})#', $raw, $m)) {
        $a = (int) $m[1];
        $b = (int) $m[2];
        $y = (int) $m[3];
        $day = $a;
        $month = $b;
        if ($month > 12 && $day <= 12) {
            $day = $b;
            $month = $a;
        }

        return checkdate($month, $day, $y) ? sprintf('%04d-%02d-%02d', $y, $month, $day) : null;
    }
    $ts = strtotime($raw);

    return $ts !== false ? date('Y-m-d', $ts) : null;
}

/**
 * Tanggal + jam dari file marketplace → 'Y-m-d H:i:s' (v18).
 * Bila file hanya memuat tanggal, jam diisi 00:00:00. Null bila tidak dikenali.
 */
function marketplace_parse_datetime(string $raw): ?string
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    $date = marketplace_parse_date($raw);
    if ($date === null) {
        return null;
    }
    $time = '00:00:00';
    if (preg_match('/(\d{1,2}):(\d{2})(?::(\d{2}))?/', $raw, $m)) {
        $h = (int) $m[1];
        $i = (int) $m[2];
        $sec = (int) ($m[3] ?? 0);
        if ($h < 24 && $i < 60 && $sec < 60) {
            $time = sprintf('%02d:%02d:%02d', $h, $i, $sec);
        }
    }

    return $date . ' ' . $time;
}

// --- Baca file unggahan ---------------------------------------------------

/**
 * Baca file marketplace tanpa menyimpan file ke disk aplikasi.
 *
 * @return array{ok:bool,error:?string,headers:array,rows:array,name:string,size:int,
 *               sha256:string,type:string,warnings:array}
 */
function marketplace_read_upload(array $file): array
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

    return marketplace_read_file((string) $file['tmp_name'], (string) ($file['name'] ?? 'file'));
}

/**
 * Baca file dari path (dipakai untuk unggahan & pengujian).
 *
 * @return array{ok:bool,error:?string,headers:array,rows:array,name:string,size:int,
 *               sha256:string,type:string,warnings:array}
 */
function marketplace_read_file(string $path, string $originalName = ''): array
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
        'ok' => true,
        'error' => null,
        'headers' => $read['headers'],
        'rows' => $read['rows'],
        'name' => $name,
        'size' => (int) (@filesize($path) ?: 0),
        'sha256' => (string) @hash_file('sha256', $path),
        'type' => (string) $detected['type'],
        'warnings' => $read['warnings'] ?? [],
    ];
}

// --- Nomor dokumen --------------------------------------------------------

function marketplace_next_number(PDO $pdo, string $prefix, string $seqKey): string
{
    $stored = $pdo->prepare("SELECT value FROM meta WHERE key = :k");
    $stored->execute([':k' => $seqKey]);
    $current = (int) ($stored->fetchColumn() ?: 0);
    $next = $current + 1;

    $pdo->prepare("INSERT INTO meta (key, value) VALUES (:k, :v)
                   ON CONFLICT(key) DO UPDATE SET value = excluded.value")
        ->execute([':k' => $seqKey, ':v' => (string) $next]);

    return $prefix . '-' . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
}

// --- Pemetaan SKU ---------------------------------------------------------

function marketplace_sku_map_all(?string $channel = null): array
{
    $sql = "SELECT m.*, s.code AS sku_code, s.status AS sku_status,
                   COALESCE(m.status, 'ACTIVE') AS map_status,
                   p.name AS product_name, v.color, v.size
              FROM marketplace_sku_maps m
              JOIN skus s ON s.id = m.sku_id
              JOIN products p ON p.id = s.product_id
              JOIN product_variants v ON v.id = s.variant_id";
    $params = [];
    if ($channel !== null && marketplace_channel_valid($channel)) {
        $sql .= " WHERE m.channel = :ch";
        $params[':ch'] = $channel;
    }
    $sql .= " ORDER BY m.marketplace_sku COLLATE NOCASE";

    return db_all($sql, $params);
}

function marketplace_sku_map_find(string $channel, string $marketplaceSku): ?array
{
    return db_one(
        "SELECT * FROM marketplace_sku_maps WHERE channel = :ch AND marketplace_sku = :sku",
        [':ch' => $channel, ':sku' => $marketplaceSku]
    );
}

/** SKU MOONCALLS untuk SKU marketplace tertentu (null = belum dipetakan). */
function marketplace_sku_resolve(string $channel, string $marketplaceSku): ?int
{
    $marketplaceSku = trim($marketplaceSku);
    if ($marketplaceSku === '') {
        return null;
    }
    $row = marketplace_sku_map_find($channel, $marketplaceSku);

    return $row ? (int) $row['sku_id'] : null;
}

/** Simpan/ubah pemetaan SKU marketplace → SKU MOONCALLS. */
function marketplace_sku_map_save(string $channel, string $marketplaceSku, int $skuId, string $note = ''): int
{
    if (!marketplace_channel_valid($channel)) {
        throw new MarketplaceException('Platform tidak dikenal.');
    }
    $marketplaceSku = trim($marketplaceSku);
    if ($marketplaceSku === '') {
        throw new MarketplaceException('SKU marketplace wajib diisi.');
    }
    if (mb_strlen($marketplaceSku) > 120) {
        throw new MarketplaceException('SKU marketplace maksimal 120 karakter.');
    }

    $sku = db_one("SELECT id, code, status FROM skus WHERE id = :id", [':id' => $skuId]);
    if (!$sku) {
        throw new MarketplaceException('SKU MOONCALLS tidak ditemukan.');
    }
    if ((string) $sku['status'] !== 'ACTIVE') {
        throw new MarketplaceException('SKU "' . $sku['code'] . '" tidak aktif. Pilih SKU aktif.');
    }

    $note = trim($note);
    if (mb_strlen($note) > 200) {
        throw new MarketplaceException('Catatan pemetaan maksimal 200 karakter.');
    }

    $actor = current_user();
    $now = now();

    $existing = marketplace_sku_map_find($channel, $marketplaceSku);
    if ($existing) {
        db_exec(
            "UPDATE marketplace_sku_maps SET sku_id = :sku, note = :note, updated_at = :at WHERE id = :id",
            [':sku' => $skuId, ':note' => $note !== '' ? $note : null, ':at' => $now,
                ':id' => (int) $existing['id']]
        );
        audit_log('MARKETPLACE_SKU_MAPPED', 'sales.' . ($channel === 'SHOPEE' ? 'shopee' : 'tiktok'),
            (string) $existing['id'],
            'Pemetaan SKU ' . marketplace_channel_label($channel) . ': "' . $marketplaceSku
            . '" → ' . $sku['code'] . ' (diperbarui)');

        // v17: catat perubahan target SKU ke riwayat pemetaan.
        marketplace_mapping_history_add($channel, 'SKU_MAP', (int) $existing['id'], $marketplaceSku,
            (string) ($existing['status'] ?? 'ACTIVE'), (string) ($existing['status'] ?? 'ACTIVE'),
            (int) $existing['sku_id'], $skuId,
            'Target SKU diubah' . ($note !== '' ? ': ' . $note : ''));

        return (int) $existing['id'];
    }

    $id = db_insert(
        "INSERT INTO marketplace_sku_maps
            (channel, marketplace_sku, sku_id, note, created_by, created_at, updated_at)
         VALUES (:ch, :sku, :sku_id, :note, :by, :at, :at)",
        [':ch' => $channel, ':sku' => $marketplaceSku, ':sku_id' => $skuId,
            ':note' => $note !== '' ? $note : null, ':by' => $actor['id'] ?? null, ':at' => $now]
    );

    audit_log('MARKETPLACE_SKU_MAPPED', 'sales.' . ($channel === 'SHOPEE' ? 'shopee' : 'tiktok'),
        (string) $id, 'Pemetaan SKU ' . marketplace_channel_label($channel) . ': "'
        . $marketplaceSku . '" → ' . $sku['code']);

    // v17: pemetaan baru tercatat di riwayat.
    marketplace_mapping_history_add($channel, 'SKU_MAP', $id, $marketplaceSku, null, 'ACTIVE',
        null, $skuId, 'Pemetaan baru' . ($note !== '' ? ': ' . $note : ''));

    return $id;
}

/** SKU marketplace yang muncul di impor tetapi belum dipetakan. */
function marketplace_unmapped_skus(?string $channel = null): array
{
    $sql = "SELECT r.marketplace_sku, COUNT(*) AS occurrences,
                   MAX(b.channel) AS channel, MAX(r.product_name) AS product_name,
                   MAX(r.variant_name) AS variant_name, MAX(r.created_at) AS last_seen
              FROM marketplace_import_rows r
              JOIN marketplace_import_batches b ON b.id = r.batch_id
             WHERE b.kind = 'ORDER' AND r.marketplace_sku IS NOT NULL AND TRIM(r.marketplace_sku) <> ''
               -- v19: ID numerik notasi ilmiah (presisi hilang) BUKAN identitas SKU sah
               AND r.marketplace_sku NOT LIKE '%e+%' AND r.marketplace_sku NOT LIKE '%E+%'
               AND NOT EXISTS (SELECT 1 FROM marketplace_sku_maps m
                                WHERE m.channel = b.channel
                                  AND m.marketplace_sku = r.marketplace_sku
                                  AND COALESCE(m.status, 'ACTIVE') = 'ACTIVE')";
    $params = [];
    if ($channel !== null && marketplace_channel_valid($channel)) {
        $sql .= " AND b.channel = :ch";
        $params[':ch'] = $channel;
    }
    $sql .= " GROUP BY r.marketplace_sku ORDER BY occurrences DESC, r.marketplace_sku COLLATE NOCASE";

    return db_all($sql, $params);
}

// --- Batch impor ----------------------------------------------------------

function marketplace_batch_find(int $id): ?array
{
    return db_one(
        "SELECT b.*, u.name AS created_by_name
           FROM marketplace_import_batches b
           LEFT JOIN users u ON u.id = b.created_by
          WHERE b.id = :id",
        [':id' => $id]
    );
}

function marketplace_batch_rows(int $batchId): array
{
    return db_all(
        "SELECT * FROM marketplace_import_rows WHERE batch_id = :id ORDER BY row_no, id",
        [':id' => $batchId]
    );
}

/**
 * Simpan hasil pembacaan file sebagai batch STAGING + baris mentah.
 * TIDAK membuat pesanan/settlement — hanya bahan pemeriksaan.
 *
 * @return array{id:int,number:string,warnings:array<int,string>}
 */
function marketplace_batch_create(string $channel, string $kind, array $read, array $map, array $opts = []): array
{
    if (!marketplace_channel_valid($channel)) {
        throw new MarketplaceException('Platform tidak dikenal.');
    }
    if (!isset(marketplace_kinds()[$kind])) {
        throw new MarketplaceException('Jenis impor tidak dikenal.');
    }
    if (!($read['ok'] ?? false)) {
        throw new MarketplaceException((string) ($read['error'] ?? 'File tidak dapat dibaca.'));
    }

    $fields = $kind === 'ORDER' ? marketplace_order_fields() : marketplace_settlement_fields();
    $auto = marketplace_map_headers($read['headers'], $fields);
    $finalMap = [];
    foreach ($fields as $field => $def) {
        $chosen = trim((string) ($map[$field] ?? ''));
        if ($chosen !== '' && in_array($chosen, $read['headers'], true)) {
            $finalMap[$field] = $chosen;
        } else {
            $finalMap[$field] = $auto['map'][$field] ?? null;
        }
    }

    $reference = trim((string) ($opts['reference'] ?? ''));
    $periodStart = production_date((string) ($opts['period_start'] ?? ''));
    $periodEnd = production_date((string) ($opts['period_end'] ?? ''));
    $note = trim((string) ($opts['note'] ?? ''));
    $actor = current_user();
    $now = now();

    $warnings = [];
    if (($read['sha256'] ?? '') !== '') {
        $previous = db_one(
            "SELECT number, created_at FROM marketplace_import_batches
              WHERE channel = :ch AND kind = :kind AND file_sha256 = :sha
                AND status IN ('IMPORTED', 'PARTIAL') ORDER BY id DESC LIMIT 1",
            [':ch' => $channel, ':kind' => $kind, ':sha' => (string) $read['sha256']]
        );
        if ($previous) {
            $warnings[] = 'File identik pernah diimpor sebagai ' . $previous['number']
                . ' (' . fmt_datetime((string) $previous['created_at']) . '). Periksa hasilnya sebelum konfirmasi.';
        }
    }

    $batchId = db_transaction(function (PDO $pdo) use (
        $channel, $kind, $read, $finalMap, $reference, $periodStart, $periodEnd, $note, $actor, $now
    ): int {
        $number = marketplace_next_number($pdo, 'IMP', 'marketplace_batch_seq');

        $pdo->prepare(
            "INSERT INTO marketplace_import_batches
                (number, channel, kind, file_name, file_sha256, file_size, headers_json,
                 column_map_json, row_count, status, reference, period_start, period_end, note,
                 created_by, created_at)
             VALUES (:number, :ch, :kind, :name, :sha, :size, :headers,
                     :map, :rows, 'STAGING', :reference, :pstart, :pend, :note, :by, :at)"
        )->execute([
            ':number' => $number, ':ch' => $channel, ':kind' => $kind,
            ':name' => (string) $read['name'], ':sha' => (string) ($read['sha256'] ?? '') ?: null,
            ':size' => (int) ($read['size'] ?? 0),
            ':headers' => json_encode(array_values($read['headers']), JSON_UNESCAPED_UNICODE),
            ':map' => json_encode($finalMap, JSON_UNESCAPED_UNICODE),
            ':rows' => count($read['rows']),
            ':reference' => $reference !== '' ? $reference : null,
            ':pstart' => $periodStart, ':pend' => $periodEnd,
            ':note' => $note !== '' ? $note : null,
            ':by' => $actor['id'] ?? null, ':at' => $now,
        ]);
        $id = (int) $pdo->lastInsertId();

        $insert = $pdo->prepare(
            "INSERT INTO marketplace_import_rows (batch_id, row_no, raw_json, created_at)
             VALUES (:batch, :row, :raw, :at)"
        );
        $rowNo = 0;
        foreach ($read['rows'] as $row) {
            $rowNo++;
            $insert->execute([
                ':batch' => $id, ':row' => $rowNo,
                ':raw' => json_encode($row, JSON_UNESCAPED_UNICODE), ':at' => $now,
            ]);
        }

        return $id;
    });

    audit_log('MARKETPLACE_IMPORT_STARTED', 'sales.' . ($channel === 'SHOPEE' ? 'shopee' : 'tiktok'),
        (string) $batchId, 'Membaca file ' . $kind . ' ' . marketplace_channel_label($channel)
        . ' "' . $read['name'] . '": ' . count($read['rows']) . ' baris');

    return ['id' => $batchId,
        'number' => (string) db_value("SELECT number FROM marketplace_import_batches WHERE id = :i", [':i' => $batchId]),
        'warnings' => $warnings];
}

/** Ubah peta kolom lalu validasi ulang. */
function marketplace_batch_remap(int $batchId, array $map): array
{
    $batch = marketplace_batch_find($batchId);
    if (!$batch) {
        throw new MarketplaceException('Batch impor tidak ditemukan.');
    }
    if (!in_array((string) $batch['status'], ['STAGING', 'VALIDATED'], true)) {
        throw new MarketplaceException('Batch ini sudah dikonfirmasi — pemetaan tidak bisa diubah.');
    }

    $fields = $batch['kind'] === 'ORDER' ? marketplace_order_fields() : marketplace_settlement_fields();
    $headers = json_decode((string) $batch['headers_json'], true) ?: [];

    // Peta yang tidak dikirim (partial post) dipertahankan; yang dikirim kosong = dilepas.
    $current = json_decode((string) $batch['column_map_json'], true) ?: [];
    $final = [];
    foreach ($fields as $field => $def) {
        if (!array_key_exists($field, $map)) {
            $final[$field] = $current[$field] ?? null;
            continue;
        }
        $chosen = trim((string) $map[$field]);
        $final[$field] = ($chosen !== '' && in_array($chosen, $headers, true)) ? $chosen : null;
    }

    db_exec("UPDATE marketplace_import_batches SET column_map_json = :m WHERE id = :id",
        [':m' => json_encode($final, JSON_UNESCAPED_UNICODE), ':id' => $batchId]);

    return marketplace_batch_validate($batchId);
}

/**
 * Terapkan peta kolom ke seluruh baris mentah, lalu validasi.
 * Menulis ulang kolom turunan baris + hitungan & status batch.
 *
 * @return array{ok:bool,counts:array<string,int>,map:array,error:?string}
 */
function marketplace_batch_validate(int $batchId): array
{
    $batch = marketplace_batch_find($batchId);
    if (!$batch) {
        throw new MarketplaceException('Batch impor tidak ditemukan.');
    }
    if (!in_array((string) $batch['status'], ['STAGING', 'VALIDATED'], true)) {
        throw new MarketplaceException('Batch ini sudah dikonfirmasi.');
    }

    $kind = (string) $batch['kind'];
    $channel = (string) $batch['channel'];
    $fields = $kind === 'ORDER' ? marketplace_order_fields() : marketplace_settlement_fields();
    $map = json_decode((string) $batch['column_map_json'], true) ?: [];
    $headers = json_decode((string) $batch['headers_json'], true) ?: [];

    // v18: kolom tanggal historis + jumlah retur bersifat OPSIONAL. Bila belum ada di
    // peta kolom (mis. batch lama sebelum schema v18), coba deteksi otomatis dari judul
    // kolom file TANPA mengubah pemetaan field lain.
    if ($kind === 'ORDER') {
        $autoMap = marketplace_map_headers($headers, $fields)['map'];
        foreach (['ship_date', 'complete_date', 'returned_qty'] as $histField) {
            if (($map[$histField] ?? null) === null && ($autoMap[$histField] ?? null) !== null) {
                $map[$histField] = $autoMap[$histField];
            }
        }
    }

    $missing = [];
    foreach ($fields as $field => $def) {
        if (!empty($def['required']) && (($map[$field] ?? null) === null
            || !in_array($map[$field], $headers, true))) {
            $missing[] = (string) $def['label'];
        }
    }

    $rows = marketplace_batch_rows($batchId);
    $counts = ['row_count' => count($rows), 'ready_count' => 0, 'need_mapping_count' => 0,
        'duplicate_count' => 0, 'error_count' => 0, 'skipped_count' => 0, 'imported_count' => 0];

    if ($missing) {
        db_exec("UPDATE marketplace_import_batches SET status = 'STAGING', validated_at = NULL WHERE id = :id",
            [':id' => $batchId]);

        return ['ok' => false, 'counts' => $counts, 'map' => $map,
            'error' => 'Kolom wajib belum terpetakan: ' . implode(', ', $missing) . '.'];
    }

    db_transaction(function (PDO $pdo) use ($batchId, $kind, $channel, $map, $rows, &$counts): void {
        $update = $pdo->prepare(
            "UPDATE marketplace_import_rows
                SET external_order_id = :order_id, order_date = :order_date,
                    status_raw = :status_raw, mapped_status = :mapped_status,
                    customer_name = :customer, marketplace_sku = :sku,
                    product_name = :product, variant_name = :variant,
                    qty = :qty, price_minor = :price, discount_minor = :discount,
                    shipping_minor = :shipping, line_total_minor = :line_total,
                    settlement_ref = :settlement_ref, gross_minor = :gross,
                    admin_fee_minor = :admin, service_fee_minor = :service,
                    promo_fee_minor = :promo, affiliate_fee_minor = :affiliate,
                    other_deduction_minor = :other, refund_minor = :refund, net_minor = :net,
                    ship_date = :ship_date, complete_date = :complete_date,
                    returned_qty = :returned_qty,
                    match_status = :status, message = :message,
                    sales_order_id = :sales_order_id, sales_order_item_id = NULL
              WHERE id = :id"
        );

        foreach ($rows as $row) {
            $raw = json_decode((string) $row['raw_json'], true);
            if (!is_array($raw)) {
                $raw = [];
            }

            if ($kind === 'ORDER') {
                $parsed = marketplace_validate_order_row($raw, $map, $channel);
            } else {
                $parsed = marketplace_validate_settlement_row($raw, $map);
            }

            $update->execute([
                ':order_id' => $parsed['external_order_id'] ?: null,
                ':order_date' => $parsed['order_date'],
                ':status_raw' => $parsed['status_raw'] ?: null,
                ':mapped_status' => $parsed['mapped_status'],
                ':customer' => $parsed['customer_name'] ?: null,
                ':sku' => $parsed['marketplace_sku'] ?: null,
                ':product' => $parsed['product_name'] ?: null,
                ':variant' => $parsed['variant_name'] ?: null,
                ':qty' => $parsed['qty'],
                ':price' => $parsed['price_minor'],
                ':discount' => (int) $parsed['discount_minor'],
                ':shipping' => (int) $parsed['shipping_minor'],
                ':line_total' => $parsed['line_total_minor'],
                ':settlement_ref' => $parsed['settlement_ref'] ?: null,
                ':gross' => $parsed['gross_minor'],
                ':admin' => (int) $parsed['admin_fee_minor'],
                ':service' => (int) $parsed['service_fee_minor'],
                ':promo' => (int) $parsed['promo_fee_minor'],
                ':affiliate' => (int) $parsed['affiliate_fee_minor'],
                ':other' => (int) $parsed['other_deduction_minor'],
                ':refund' => (int) $parsed['refund_minor'],
                ':net' => $parsed['net_minor'],
                ':ship_date' => $kind === 'ORDER' ? $parsed['ship_date'] : null,
                ':complete_date' => $kind === 'ORDER' ? $parsed['complete_date'] : null,
                ':returned_qty' => $kind === 'ORDER' ? (int) $parsed['returned_qty'] : 0,
                ':status' => $parsed['match_status'],
                ':message' => $parsed['message'],
                ':sales_order_id' => $parsed['sales_order_id'],
                ':id' => (int) $row['id'],
            ]);

            switch ($parsed['match_status']) {
                case 'READY':
                case 'REFUND_FLAG':
                    $counts['ready_count']++;
                    break;
                case 'NEED_MAPPING':
                    $counts['need_mapping_count']++;
                    break;
                case 'DUPLICATE':
                case 'STATUS_CHANGED':
                    $counts['duplicate_count']++;
                    break;
                case 'SKIPPED':
                case 'CANCELLATION':
                    $counts['skipped_count']++;
                    break;
                default:
                    $counts['error_count']++;
            }
        }

        // VALIDATED hanya bila ada baris yang benar-benar bisa diproses.
        $status = ($counts['ready_count'] + $counts['duplicate_count']) > 0
            ? 'VALIDATED' : 'STAGING';

        $pdo->prepare(
            "UPDATE marketplace_import_batches
                SET ready_count = :ready, need_mapping_count = :need, duplicate_count = :dup,
                    error_count = :err, status = :status, validated_at = :at
              WHERE id = :id"
        )->execute([
            ':ready' => $counts['ready_count'], ':need' => $counts['need_mapping_count'],
            ':dup' => $counts['duplicate_count'], ':err' => $counts['error_count'],
            ':status' => $status, ':at' => now(), ':id' => $batchId,
        ]);
    });

    return ['ok' => true, 'counts' => $counts, 'map' => $map, 'error' => null];
}

/** Validasi satu baris pesanan (tanpa menulis apa pun). */
function marketplace_validate_order_row(array $raw, array $map, string $channel): array
{
    $out = [
        'external_order_id' => '', 'order_date' => null, 'status_raw' => '', 'mapped_status' => null,
        'customer_name' => '', 'marketplace_sku' => '', 'product_name' => '', 'variant_name' => '',
        'qty' => null, 'price_minor' => null, 'discount_minor' => 0, 'shipping_minor' => 0,
        'line_total_minor' => null, 'settlement_ref' => '', 'gross_minor' => null,
        'admin_fee_minor' => 0, 'service_fee_minor' => 0, 'promo_fee_minor' => 0,
        'affiliate_fee_minor' => 0, 'other_deduction_minor' => 0, 'refund_minor' => 0,
        'net_minor' => null, 'sales_order_id' => null, 'match_status' => 'READY', 'message' => null,
        'ship_date' => null, 'complete_date' => null, 'returned_qty' => 0,
    ];

    $orderId = marketplace_field_value($raw, $map, 'order_id');
    $sku = marketplace_field_value($raw, $map, 'sku');
    $qtyRaw = marketplace_field_value($raw, $map, 'qty');
    $priceRaw = marketplace_field_value($raw, $map, 'price');
    $statusRaw = marketplace_field_value($raw, $map, 'order_status');
    $dateRaw = marketplace_field_value($raw, $map, 'order_date');
    $customer = marketplace_field_value($raw, $map, 'customer');
    $product = marketplace_field_value($raw, $map, 'product_name');
    $variant = marketplace_field_value($raw, $map, 'variant');
    $discountRaw = marketplace_field_value($raw, $map, 'discount');
    $shippingRaw = marketplace_field_value($raw, $map, 'shipping');

    // Baris kosong: semua kolom penting kosong → dilewati (bukan error).
    if ($orderId === '' && $sku === '' && $qtyRaw === '' && $priceRaw === '') {
        $out['match_status'] = 'SKIPPED';
        $out['message'] = 'Baris kosong.';

        return $out;
    }

    $out['external_order_id'] = $orderId;
    $out['status_raw'] = $statusRaw;
    $out['customer_name'] = $customer;
    $out['marketplace_sku'] = $sku;
    $out['product_name'] = $product;
    $out['variant_name'] = $variant;

    $status = marketplace_map_status($statusRaw);
    $out['mapped_status'] = $status['mapped'];
    $out['order_date'] = marketplace_parse_date($dateRaw);

    // v18: tanggal kirim/selesai asli + jumlah retur (opsional; kosong = 0/null).
    $out['ship_date'] = marketplace_parse_datetime(
        marketplace_field_value($raw, $map, 'ship_date'));
    $out['complete_date'] = marketplace_parse_datetime(
        marketplace_field_value($raw, $map, 'complete_date'));
    $retQty = marketplace_parse_qty(marketplace_field_value($raw, $map, 'returned_qty'));
    $out['returned_qty'] = $retQty === null ? 0 : max(0, $retQty);

    $errors = [];
    if ($orderId === '') {
        $errors[] = 'ID pesanan kosong';
    }
    // SKU kosong BUKAN error: banyak ekspor Shopee tidak mengisi SKU Induk.
    // Baris seperti ini jatuh ke pemetaan produk+variansi → NEED_MAPPING.
    if ($sku === '' && trim($product) === '') {
        $errors[] = 'SKU dan nama produk sama-sama kosong';
    }
    $qty = marketplace_parse_qty($qtyRaw);
    if ($qty === null) {
        $errors[] = 'Jumlah tidak valid';
    }
    $out['qty'] = $qty;

    $price = marketplace_parse_money($priceRaw, false);
    if ($price === null) {
        $errors[] = 'Harga tidak valid';
    }
    $out['price_minor'] = $price;

    $discount = marketplace_parse_money($discountRaw, true);
    if ($discount === null) {
        $errors[] = 'Diskon tidak valid';
    }
    $out['discount_minor'] = (int) ($discount ?? 0);

    $shipping = marketplace_parse_money($shippingRaw, true);
    if ($shipping === null) {
        $errors[] = 'Ongkir tidak valid';
    }
    $out['shipping_minor'] = (int) ($shipping ?? 0);

    if ($out['order_date'] === null) {
        $errors[] = 'Tanggal pesanan tidak dikenali';
    }
    if (!$status['known']) {
        $errors[] = 'Status "' . ($statusRaw !== '' ? $statusRaw : '(kosong)') . '" tidak dikenal';
    }

    if ($errors) {
        $out['match_status'] = 'ERROR';
        $out['message'] = implode('; ', $errors) . '.';

        return $out;
    }

    $out['line_total_minor'] = $qty * $price - (int) $out['discount_minor'];
    if ($out['line_total_minor'] < 0) {
        $out['match_status'] = 'ERROR';
        $out['message'] = 'Diskon melebihi nilai baris (qty × harga).';

        return $out;
    }

    // Pesanan yang sudah ada dikenali lebih dulu supaya pembatalan/refund dari
    // marketplace bisa diterapkan ke pesanan lama (bukan dibuat ulang).
    $existing = db_one(
        "SELECT id, number, status FROM sales_orders WHERE channel = :ch AND external_order_id = :ext",
        [':ch' => $channel, ':ext' => $orderId]
    );
    if ($existing) {
        $out['sales_order_id'] = (int) $existing['id'];
    }

    if ($status['mapped'] === 'CANCELLED') {
        $out['match_status'] = 'CANCELLATION';
        $out['message'] = $existing
            ? 'Dibatalkan di marketplace — pesanan lama akan dibatalkan bila belum dikirim.'
            : 'Dibatalkan di marketplace — tidak dibuat di sistem.';

        return $out;
    }

    // Resolusi: SKU marketplace bila ada → pemetaan produk+variansi (APPROVED) → NEED_MAPPING
    $resolved = marketplace_resolve_row_sku($channel, [
        'marketplace_sku' => $sku,
        'product_name'    => $product,
        'variant_name'    => $variant,
    ]);
    if ($resolved === null) {
        $out['match_status'] = 'NEED_MAPPING';
        $out['message'] = $sku !== ''
            ? 'SKU marketplace "' . $sku . '" belum dipetakan ke SKU MOONCALLS.'
            : 'SKU marketplace kosong dan produk/variasi "' . $product . ' / ' . $variant
              . '" belum dipetakan ke SKU MOONCALLS.';

        return $out;
    }

    if ($existing) {
        if ($status['mapped'] !== null && $status['mapped'] !== (string) $existing['status']) {
            $out['match_status'] = 'STATUS_CHANGED';
            $out['message'] = 'Sudah diimpor sebagai ' . $existing['number'] . ' (status '
                . sales_status_label((string) $existing['status']) . ') → marketplace: '
                . $status['label'] . '.';
        } else {
            $out['match_status'] = 'DUPLICATE';
            $out['message'] = 'Sudah diimpor sebagai ' . $existing['number'] . '.';
        }

        if ($status['flag'] === 'REFUND') {
            $out['message'] .= ' Marketplace menandai refund/retur — catat lewat Retur & Refund.';
        }

        return $out;
    }

    if ($status['flag'] === 'REFUND') {
        $out['match_status'] = 'REFUND_FLAG';
        $out['message'] = 'Marketplace menandai refund/retur. Pesanan tetap diimpor; '
            . 'catat refund lewat Retur & Refund.';
    }

    return $out;
}

/** Validasi satu baris settlement (tanpa menulis apa pun). */
function marketplace_validate_settlement_row(array $raw, array $map): array
{
    $out = [
        'external_order_id' => '', 'order_date' => null, 'status_raw' => '', 'mapped_status' => null,
        'customer_name' => '', 'marketplace_sku' => '', 'product_name' => '', 'variant_name' => '',
        'qty' => null, 'price_minor' => null, 'discount_minor' => 0, 'shipping_minor' => 0,
        'line_total_minor' => null, 'settlement_ref' => '', 'gross_minor' => null,
        'admin_fee_minor' => 0, 'service_fee_minor' => 0, 'promo_fee_minor' => 0,
        'affiliate_fee_minor' => 0, 'other_deduction_minor' => 0, 'refund_minor' => 0,
        'net_minor' => null, 'sales_order_id' => null, 'match_status' => 'READY', 'message' => null,
    ];

    $ref = marketplace_field_value($raw, $map, 'settlement_ref');
    $orderId = marketplace_field_value($raw, $map, 'order_id');
    $grossRaw = marketplace_field_value($raw, $map, 'gross');
    $netRaw = marketplace_field_value($raw, $map, 'net');

    if ($ref === '' && $orderId === '' && $grossRaw === '' && $netRaw === '') {
        $out['match_status'] = 'SKIPPED';
        $out['message'] = 'Baris kosong.';

        return $out;
    }

    $out['settlement_ref'] = $ref;
    $out['external_order_id'] = $orderId;

    $gross = marketplace_parse_money($grossRaw, false);
    $out['gross_minor'] = $gross;
    $out['net_minor'] = marketplace_parse_money($netRaw, true);
    $out['admin_fee_minor'] = (int) (marketplace_parse_money(marketplace_field_value($raw, $map, 'admin'), true) ?? 0);
    $out['service_fee_minor'] = (int) (marketplace_parse_money(marketplace_field_value($raw, $map, 'service'), true) ?? 0);
    $out['promo_fee_minor'] = (int) (marketplace_parse_money(marketplace_field_value($raw, $map, 'promo'), true) ?? 0);
    $out['affiliate_fee_minor'] = (int) (marketplace_parse_money(marketplace_field_value($raw, $map, 'affiliate'), true) ?? 0);
    $out['other_deduction_minor'] = (int) (marketplace_parse_money(marketplace_field_value($raw, $map, 'other'), true) ?? 0);
    $out['refund_minor'] = (int) (marketplace_parse_money(marketplace_field_value($raw, $map, 'refund'), true) ?? 0);
    $out['discount_minor'] = (int) (marketplace_parse_money(marketplace_field_value($raw, $map, 'voucher'), true) ?? 0);

    $errors = [];
    if ($gross === null || $gross <= 0) {
        $errors[] = 'Nilai penjualan tidak valid';
    }
    if ($errors) {
        $out['match_status'] = 'ERROR';
        $out['message'] = implode('; ', $errors) . '.';

        return $out;
    }

    $computed = $gross - $out['admin_fee_minor'] - $out['service_fee_minor']
        - $out['promo_fee_minor'] - $out['affiliate_fee_minor']
        - $out['other_deduction_minor'] - $out['refund_minor'];
    if ($computed < 0) {
        $out['match_status'] = 'ERROR';
        $out['message'] = 'Potongan melebihi nilai penjualan.';

        return $out;
    }

    if ($orderId !== '') {
        $order = db_one("SELECT id FROM sales_orders WHERE external_order_id = :ext", [':ext' => $orderId]);
        $out['sales_order_id'] = $order ? (int) $order['id'] : null;
        if (!$order) {
            $out['message'] = 'Pesanan belum ada di sistem (akan dicocokkan saat konfirmasi).';
        }
    }

    return $out;
}

// --- Konfirmasi impor pesanan --------------------------------------------

/**
 * Konfirmasi batch pesanan: membuat pesanan BARU hanya untuk baris READY /
 * REFUND_FLAG, menyinkronkan status untuk baris DUPLICATE / STATUS_CHANGED /
 * CANCELLATION. Tidak pernah menyentuh stok.
 *
 * @return array{created:int,synced:int,skipped:int,failed:int,orders:array<int,string>}
 */
function marketplace_confirm_order_batch(int $batchId, array $options = []): array
{
    $batch = marketplace_batch_find($batchId);
    if (!$batch) {
        throw new MarketplaceException('Batch impor tidak ditemukan.');
    }
    if ((string) $batch['kind'] !== 'ORDER') {
        throw new MarketplaceException('Batch ini bukan impor pesanan.');
    }
    if ((string) $batch['status'] !== 'VALIDATED') {
        throw new MarketplaceException('Batch harus dalam status TERVALIDASI sebelum dikonfirmasi.');
    }

    $channel = (string) $batch['channel'];

    // v18: mode impor. LIVE = impor biasa (perilaku lama: sumber stok WAREHOUSE).
    // HISTORICAL = impor penjualan historis — lokasi sumber WAJIB dipilih operator
    // (tidak pernah ditebak), dan posting stoknya dilakukan terpisah (historical_post).
    $mode = strtoupper(trim((string) ($options['import_mode'] ?? 'LIVE')));
    if (!in_array($mode, ['LIVE', 'HISTORICAL'], true)) {
        throw new MarketplaceException('Mode impor tidak dikenal.');
    }
    $sourceLocation = strtoupper(trim((string) ($options['source_location'] ?? '')));
    if ($mode === 'HISTORICAL') {
        if (!isset(stock_locations()[$sourceLocation])) {
            throw new MarketplaceException('Lokasi sumber stok wajib dipilih untuk impor historis '
                . '(HomeStore atau Gudang) — lokasi tidak ditebak sistem.');
        }
    } elseif (!isset(stock_locations()[$sourceLocation])) {
        $sourceLocation = 'WAREHOUSE';
    }

    $rows = marketplace_batch_rows($batchId);

    // Kelompokkan per ID pesanan (satu pesanan marketplace = satu pesanan MOONCALLS).
    // Baris yang DIKECUALIKAN dilewati HANYA baris itu — item lain dalam pesanan
    // yang sama tetap diproses (data aslinya tidak dihapus).
    $groups = [];
    $blocked = [];
    $excludedCount = 0;
    foreach ($rows as $row) {
        if (marketplace_row_is_excluded((int) $row['id'])) {
            if (!in_array((string) $row['match_status'], ['IMPORTED'], true)) {
                db_exec("UPDATE marketplace_import_rows
                            SET match_status = 'SKIPPED', message = 'Dikecualikan dari pemetaan operasional'
                          WHERE id = :id", [':id' => (int) $row['id']]);
            }
            $excludedCount++;
            continue;
        }

        $ext = trim((string) ($row['external_order_id'] ?? ''));
        if ($ext === '') {
            continue;
        }
        $groups[$ext][] = $row;
        if (in_array((string) $row['match_status'], ['ERROR', 'NEED_MAPPING'], true)) {
            $blocked[$ext] = true;
        }
    }

    $created = 0;
    $synced = 0;
    $skipped = 0;
    $failed = 0;
    $orders = [];

    foreach ($groups as $ext => $groupRows) {
        try {
            if (isset($blocked[$ext])) {
                foreach ($groupRows as $row) {
                    if (in_array((string) $row['match_status'], ['ERROR', 'NEED_MAPPING'], true)) {
                        continue;   // status aslinya dipertahankan agar bisa diperbaiki
                    }
                    db_exec(
                        "UPDATE marketplace_import_rows
                            SET match_status = 'SKIPPED',
                                message = 'Pesanan dilewati karena ada baris lain yang bermasalah.'
                          WHERE id = :id", [':id' => (int) $row['id']]
                    );
                    $skipped++;
                }
                continue;
            }

            $statuses = array_unique(array_map(
                static fn(array $r): string => (string) $r['match_status'], $groupRows
            ));
            $cancelled = in_array('CANCELLATION', $statuses, true);

            $existingId = null;
            foreach ($groupRows as $row) {
                if ($row['sales_order_id'] !== null) {
                    $existingId = (int) $row['sales_order_id'];
                    break;
                }
            }

            if ($existingId !== null) {
                $sync = marketplace_sync_order_status($existingId, $groupRows);
                foreach ($groupRows as $row) {
                    db_exec(
                        "UPDATE marketplace_import_rows
                            SET match_status = 'DUPLICATE', sales_order_id = :order,
                                sales_order_item_id = :item, message = :msg
                          WHERE id = :id",
                        [':order' => $existingId,
                            ':item' => marketplace_row_item_id($channel, $existingId, $row),
                            ':msg' => $sync['message'], ':id' => (int) $row['id']]
                    );
                    $synced++;
                }
                $orders[] = 'Pesanan #' . $existingId . ' ' . $sync['message'];
                continue;
            }

            if ($cancelled) {
                foreach ($groupRows as $row) {
                    db_exec(
                        "UPDATE marketplace_import_rows
                            SET match_status = 'SKIPPED',
                                message = 'Dibatalkan di marketplace — tidak dibuat di sistem.'
                          WHERE id = :id", [':id' => (int) $row['id']]
                    );
                    $skipped++;
                }
                continue;
            }

            $order = marketplace_create_order_from_rows($groupRows, $batch, $sourceLocation);
            foreach ($groupRows as $row) {
                db_exec(
                    "UPDATE marketplace_import_rows
                        SET match_status = 'IMPORTED', sales_order_id = :order,
                            sales_order_item_id = :item, message = :msg
                      WHERE id = :id",
                    [':order' => $order['id'],
                        ':item' => marketplace_row_item_id($channel, (int) $order['id'], $row),
                        ':msg' => 'Diimpor sebagai ' . $order['number']
                            . ' (status DIPROSES, stok belum keluar).',
                        ':id' => (int) $row['id']]
                );
                $created++;
            }
            $orders[] = $order['number'] . ' dibuat (DIPROSES, stok belum keluar)';
        } catch (Throwable $e) {
            $failed++;
            error_log('[MOONCALLS NEXT] marketplace confirm group ' . $ext . ': ' . $e->getMessage());
            foreach ($groupRows as $row) {
                db_exec(
                    "UPDATE marketplace_import_rows SET match_status = 'ERROR', message = :msg WHERE id = :id",
                    [':msg' => 'Gagal diimpor: ' . $e->getMessage(), ':id' => (int) $row['id']]
                );
            }
        }
    }

    $counts = marketplace_batch_counts_refresh($batchId);
    $status = ($counts['error_count'] > 0 || $counts['need_mapping_count'] > 0) ? 'PARTIAL' : 'IMPORTED';

    db_exec(
        "UPDATE marketplace_import_batches
            SET status = :status, imported_count = :imported, confirmed_at = :at,
                import_mode = :mode
          WHERE id = :id",
        [':status' => $status, ':imported' => $counts['imported_count'], ':at' => now(),
            ':mode' => $mode, ':id' => $batchId]
    );

    audit_log('MARKETPLACE_IMPORT_COMPLETED', 'sales.' . ($channel === 'SHOPEE' ? 'shopee' : 'tiktok'),
        (string) $batchId, 'Konfirmasi impor pesanan ' . $batch['number'] . ' ('
        . marketplace_channel_label($channel) . '): ' . $created . ' baris dibuat, '
        . $synced . ' disinkronkan, ' . $skipped . ' dilewati, ' . $failed . ' gagal. '
        . 'Stok tidak berubah.' . ($mode === 'HISTORICAL'
            ? ' Mode HISTORIS · lokasi sumber ' . stock_location_label($sourceLocation)
              . ' — posting stok historis dilakukan terpisah.' : ''));

    return ['created' => $created, 'synced' => $synced, 'skipped' => $skipped,
        'failed' => $failed, 'orders' => $orders, 'mode' => $mode,
        'source_location' => $sourceLocation];
}

/**
 * ID baris `sales_order_items` yang cocok untuk satu baris impor (v18).
 * Null bila SKU belum bisa diresolusi / item tidak ditemukan.
 */
function marketplace_row_item_id(string $channel, int $orderId, array $row): ?int
{
    $skuId = marketplace_resolve_row_sku($channel, $row);
    if ($skuId === null) {
        return null;
    }
    $itemId = (int) db_value(
        "SELECT id FROM sales_order_items WHERE order_id = :o AND sku_id = :s",
        [':o' => $orderId, ':s' => $skuId]
    );

    return $itemId > 0 ? $itemId : null;
}

/** Hitung ulang statistik batch dari isi baris. */
function marketplace_batch_counts_refresh(int $batchId): array
{
    $row = db_one(
        "SELECT COUNT(*) AS total,
                SUM(CASE WHEN match_status = 'READY' THEN 1 ELSE 0 END) AS ready,
                SUM(CASE WHEN match_status = 'NEED_MAPPING' THEN 1 ELSE 0 END) AS need,
                SUM(CASE WHEN match_status IN ('DUPLICATE','STATUS_CHANGED') THEN 1 ELSE 0 END) AS dup,
                SUM(CASE WHEN match_status = 'ERROR' THEN 1 ELSE 0 END) AS err,
                SUM(CASE WHEN match_status = 'IMPORTED' THEN 1 ELSE 0 END) AS imported
           FROM marketplace_import_rows WHERE batch_id = :id",
        [':id' => $batchId]
    );

    return [
        'row_count' => (int) ($row['total'] ?? 0),
        'ready_count' => (int) ($row['ready'] ?? 0),
        'need_mapping_count' => (int) ($row['need'] ?? 0),
        'duplicate_count' => (int) ($row['dup'] ?? 0),
        'error_count' => (int) ($row['err'] ?? 0),
        'imported_count' => (int) ($row['imported'] ?? 0),
    ];
}

/** Buat SATU pesanan dari sekelompok baris (satu ID pesanan marketplace). */
function marketplace_create_order_from_rows(array $rows, array $batch, string $sourceLocation = 'WAREHOUSE'): array
{
    $first = $rows[0];
    $channel = (string) $batch['channel'];
    // v18: lokasi sumber stok dipilih eksplisit oleh operator (impor historis wajib).
    // Impor biasa tetap memakai WAREHOUSE seperti sebelumnya.
    $sourceLocation = strtoupper(trim($sourceLocation));
    if (!isset(stock_locations()[$sourceLocation])) {
        $sourceLocation = 'WAREHOUSE';
    }
    $externalId = (string) $first['external_order_id'];
    $orderDate = (string) ($first['order_date'] ?? hpp_today());
    $customer = (string) ($first['customer_name'] ?? '');

    $items = [];
    $shipping = 0;
    foreach ($rows as $row) {
        $skuId = marketplace_resolve_row_sku($channel, $row);
        if ($skuId === null) {
            throw new MarketplaceException('Baris "' . ($row['product_name'] ?? '')
                . ' / ' . ($row['variant_name'] ?? '') . '" belum dipetakan ke SKU MOONCALLS.');
        }
        $qty = (int) $row['qty'];
        $price = (int) $row['price_minor'];
        $discount = (int) $row['discount_minor'];

        if (!isset($items[$skuId])) {
            $items[$skuId] = ['qty' => 0, 'price' => $price, 'discount' => 0];
        }
        $items[$skuId]['qty'] += $qty;
        $items[$skuId]['discount'] += $discount;
        $shipping = max($shipping, (int) $row['shipping_minor']);
    }

    $subtotal = 0;
    foreach ($items as $item) {
        $subtotal += $item['qty'] * $item['price'] - $item['discount'];
    }
    if ($subtotal < 0) {
        throw new MarketplaceException('Nilai pesanan negatif setelah diskon — periksa file.');
    }
    $total = $subtotal + $shipping;
    $qtyTotal = 0;
    foreach ($items as $item) {
        $qtyTotal += $item['qty'];
    }

    $actor = current_user();
    $now = now();
    $note = 'Impor ' . marketplace_channel_label($channel) . ' · ' . $batch['number'];

    return db_transaction(function (PDO $pdo) use (
        $channel, $externalId, $orderDate, $customer, $items, $shipping, $subtotal, $total,
        $qtyTotal, $note, $actor, $now, $sourceLocation
    ): array {
        // Token unik per pesanan (submit_token NOT NULL UNIQUE di sales_orders).
        $token = bin2hex(random_bytes(16));
        while ($pdo->query("SELECT 1 FROM sales_orders WHERE submit_token = " . $pdo->quote($token))->fetchColumn()) {
            $token = bin2hex(random_bytes(16));
        }

        $number = sales_next_number($pdo);

        $pdo->prepare(
            "INSERT INTO sales_orders
                (number, channel, offline_category_id, is_income, source_location,
                 external_order_id, customer_name, order_date, status, payment_status,
                 subtotal_minor, discount_minor, shipping_minor, other_minor, total_minor,
                 item_count, qty_total, paid_minor, note, submit_token, created_by,
                 created_at, updated_at)
             VALUES (:number, :channel, NULL, 1, :loc,
                     :external, :customer, :date, 'PROCESSING', 'UNPAID',
                     :subtotal, 0, :shipping, 0, :total,
                     :items, :qty, 0, :note, :token, :by, :created, :updated)"
        )->execute([
            ':number' => $number, ':channel' => $channel, ':external' => $externalId,
            ':loc' => $sourceLocation,
            ':customer' => $customer !== '' ? $customer : null,
            ':date' => $orderDate, ':subtotal' => $subtotal, ':shipping' => $shipping,
            ':total' => $total, ':items' => count($items), ':qty' => $qtyTotal,
            ':note' => $note, ':token' => $token, ':by' => $actor['id'] ?? null,
            ':created' => $now, ':updated' => $now,
        ]);
        $orderId = (int) $pdo->lastInsertId();

        $insert = $pdo->prepare(
            "INSERT INTO sales_order_items
                (order_id, sku_id, qty, price_minor, discount_minor, line_total_minor, note, created_at)
             VALUES (:order, :sku, :qty, :price, :discount, :line, :note, :at)"
        );
        foreach ($items as $skuId => $item) {
            $lineTotal = $item['qty'] * $item['price'] - $item['discount'];
            $insert->execute([
                ':order' => $orderId, ':sku' => (int) $skuId, ':qty' => $item['qty'],
                ':price' => $item['price'], ':discount' => $item['discount'],
                ':line' => $lineTotal, ':note' => 'Impor marketplace', ':at' => $now,
            ]);
        }

        sales_recalc_totals($pdo, $orderId);

        return ['id' => $orderId, 'number' => $number];
    });
}

/**
 * Sinkronkan status pesanan lama dari file marketplace.
 * Tidak pernah mengubah status menjadi SHIPPED (stok tetap lewat Pengiriman).
 *
 * @return array{changed:bool,message:string}
 */
function marketplace_sync_order_status(int $orderId, array $groupRows): array
{
    $order = sales_order_find($orderId);
    if (!$order) {
        return ['changed' => false, 'message' => 'Pesanan tidak ditemukan.'];
    }

    $mapped = null;
    $flag = false;
    foreach ($groupRows as $row) {
        $raw = (string) ($row['status_raw'] ?? '');
        if ($raw === '') {
            continue;
        }
        $status = marketplace_map_status($raw);
        if ($status['mapped'] !== null) {
            $mapped = $status['mapped'];
        }
        if ($status['flag'] === 'REFUND') {
            $flag = true;
        }
    }

    $current = (string) $order['status'];
    $message = 'Sudah diimpor sebelumnya; tidak ada perubahan.';

    if ($mapped === 'CANCELLED') {
        if (in_array($current, ['DRAFT', 'CONFIRMED', 'PROCESSING'], true)) {
            sales_set_status($orderId, 'CANCELLED');
            audit_log('MARKETPLACE_ORDER_CANCELLED', 'sales.' . strtolower(marketplace_channel_label((string) $order['channel'])),
                (string) $orderId, 'Marketplace membatalkan pesanan ' . $order['number']
                . ' — stok tidak pernah keluar.');

            return ['changed' => true, 'message' => 'Dibatalkan mengikuti marketplace (stok tidak keluar).'];
        }

        return ['changed' => false,
            'message' => 'Marketplace membatalkan, tetapi barang sudah diserahkan — gunakan Retur & Refund.'];
    }

    if ($mapped === 'COMPLETED' || $mapped === 'DELIVERED') {
        if ($current === 'SHIPPED') {
            sales_set_status($orderId, 'DELIVERED');
            if ($mapped === 'COMPLETED') {
                sales_set_status($orderId, 'COMPLETED');
            }
            $message = 'Status diperbarui menjadi ' . ($mapped === 'COMPLETED' ? 'SELESAI' : 'DITERIMA') . '.';
        } elseif ($current === 'DELIVERED' && $mapped === 'COMPLETED') {
            sales_set_status($orderId, 'COMPLETED');
            $message = 'Status diperbarui menjadi SELESAI.';
        } elseif (in_array($current, ['DRAFT', 'CONFIRMED', 'PROCESSING'], true)) {
            $message = 'Marketplace menandai selesai, tetapi barang belum diserahkan di sistem — '
                . 'kirim lewat halaman Pengiriman.';
        }
    } elseif ($mapped === 'PROCESSING') {
        if ($current === 'DRAFT') {
            sales_set_status($orderId, 'CONFIRMED');
            sales_set_status($orderId, 'PROCESSING');
            $message = 'Status diselaraskan menjadi DIPROSES.';
        } elseif ($current === 'CONFIRMED') {
            sales_set_status($orderId, 'PROCESSING');
            $message = 'Status diselaraskan menjadi DIPROSES.';
        }
    }

    if ($flag) {
        $message .= ' Marketplace menandai refund/retur — catat lewat Retur & Refund (bukan kas keluar).';
    }

    return ['changed' => false, 'message' => $message];
}

/** Batalkan batch yang belum dikonfirmasi. */
function marketplace_batch_cancel(int $batchId): void
{
    $batch = marketplace_batch_find($batchId);
    if (!$batch) {
        throw new MarketplaceException('Batch impor tidak ditemukan.');
    }
    if (!in_array((string) $batch['status'], ['STAGING', 'VALIDATED'], true)) {
        throw new MarketplaceException('Batch ini sudah dikonfirmasi — tidak bisa dibatalkan.');
    }

    db_exec("UPDATE marketplace_import_batches SET status = 'CANCELLED' WHERE id = :id", [':id' => $batchId]);
    $module = 'sales.' . ((string) $batch['channel'] === 'SHOPEE' ? 'shopee' : 'tiktok');
    audit_log('MARKETPLACE_IMPORT_CANCELLED', $module, (string) $batchId,
        'Membatalkan batch impor ' . $batch['number'] . ' (tidak ada data yang dibuat)');
}

function marketplace_batch_list(array $filters, int $limit = 20, int $offset = 0): array
{
    $where = ['1 = 1'];
    $params = [];
    if (marketplace_channel_valid($filters['channel'] ?? null)) {
        $where[] = 'b.channel = :ch';
        $params[':ch'] = (string) $filters['channel'];
    }
    if (isset(marketplace_kinds()[(string) ($filters['kind'] ?? '')])) {
        $where[] = 'b.kind = :kind';
        $params[':kind'] = (string) $filters['kind'];
    }

    $limit = max(1, min(100, $limit));
    $offset = max(0, $offset);

    return db_all(
        "SELECT b.*, u.name AS created_by_name
           FROM marketplace_import_batches b
           LEFT JOIN users u ON u.id = b.created_by
          WHERE " . implode(' AND ', $where) . "
          ORDER BY b.created_at DESC, b.id DESC
          LIMIT " . $limit . ' OFFSET ' . $offset,
        $params
    );
}

function marketplace_batch_count(array $filters): int
{
    $where = ['1 = 1'];
    $params = [];
    if (marketplace_channel_valid($filters['channel'] ?? null)) {
        $where[] = 'channel = :ch';
        $params[':ch'] = (string) $filters['channel'];
    }
    if (isset(marketplace_kinds()[(string) ($filters['kind'] ?? '')])) {
        $where[] = 'kind = :kind';
        $params[':kind'] = (string) $filters['kind'];
    }

    return (int) db_value("SELECT COUNT(*) FROM marketplace_import_batches WHERE " . implode(' AND ', $where), $params);
}

// --- Settlement -----------------------------------------------------------

function marketplace_settlement_find(int $id): ?array
{
    return db_one(
        "SELECT s.*, b.number AS batch_number, u.name AS created_by_name
           FROM marketplace_settlements s
           LEFT JOIN marketplace_import_batches b ON b.id = s.batch_id
           LEFT JOIN users u ON u.id = s.created_by
          WHERE s.id = :id",
        [':id' => $id]
    );
}

function marketplace_settlement_lines(int $settlementId): array
{
    return db_all(
        "SELECT l.*, o.number AS order_number, o.status AS order_status
           FROM marketplace_settlement_lines l
           LEFT JOIN sales_orders o ON o.id = l.sales_order_id
          WHERE l.settlement_id = :id
          ORDER BY l.id",
        [':id' => $settlementId]
    );
}

/** Uang yang benar-benar diterima (diturunkan dari payments POSTED). */
function marketplace_settlement_received(int $settlementId): int
{
    return (int) db_value(
        "SELECT COALESCE(SUM(amount_minor), 0) FROM payments
          WHERE doc_type = 'SETTLEMENT' AND doc_id = :id AND status = 'POSTED'",
        [':id' => $settlementId]
    );
}

function marketplace_settlement_status(array $settlement): string
{
    $received = marketplace_settlement_received((int) $settlement['id']);
    $net = (int) $settlement['net_settlement_minor'];
    if ($received <= 0) {
        return 'PENDING';
    }
    if ($received >= $net) {
        return 'RECEIVED';
    }

    return 'PARTIAL';
}

function marketplace_settlement_status_meta(string $status): array
{
    return [
        'PENDING' => ['label' => 'Belum Dicairkan', 'tone' => 'warn'],
        'PARTIAL' => ['label' => 'Dicairkan Sebagian', 'tone' => 'info'],
        'RECEIVED' => ['label' => 'Sudah Diterima', 'tone' => 'ok'],
    ][$status] ?? ['label' => $status, 'tone' => 'muted'];
}

/**
 * Konfirmasi batch settlement menjadi dokumen settlement + rincian.
 *
 * @param array{sync_refunds?:bool,reference?:string,settlement_date?:string} $opts
 * @return array{id:int,number:string,lines:int,refunds:int,warning:?string}
 */
function marketplace_confirm_settlement_batch(int $batchId, array $opts = []): array
{
    $batch = marketplace_batch_find($batchId);
    if (!$batch) {
        throw new MarketplaceException('Batch impor tidak ditemukan.');
    }
    if ((string) $batch['kind'] !== 'SETTLEMENT') {
        throw new MarketplaceException('Batch ini bukan impor settlement.');
    }
    if ((string) $batch['status'] !== 'VALIDATED') {
        throw new MarketplaceException('Batch harus dalam status TERVALIDASI sebelum dikonfirmasi.');
    }

    $channel = (string) $batch['channel'];
    $rows = array_values(array_filter(
        marketplace_batch_rows($batchId),
        static fn(array $r): bool => in_array((string) $r['match_status'], ['READY', 'DUPLICATE', 'STATUS_CHANGED'], true)
    ));
    if (!$rows) {
        throw new MarketplaceException('Tidak ada baris settlement yang valid untuk dikonfirmasi.');
    }

    // Baris error / kosong tidak diikutkan (dilaporkan di pratinjau).
    $reference = trim((string) ($opts['reference'] ?? ($batch['reference'] ?? '')));
    if ($reference === '') {
        $reference = trim((string) ($rows[0]['settlement_ref'] ?? ''));
    }
    if ($reference === '') {
        throw new MarketplaceException('Referensi pencairan wajib diisi (dari file atau formulir).');
    }
    if (mb_strlen($reference) > 120) {
        throw new MarketplaceException('Referensi pencairan maksimal 120 karakter.');
    }

    $date = production_date((string) ($opts['settlement_date'] ?? ''));
    if ($date === null) {
        $date = production_date((string) ($batch['period_end'] ?? '')) ?? hpp_today();
    }

    $duplicate = db_one(
        "SELECT number FROM marketplace_settlements WHERE channel = :ch AND reference = :ref",
        [':ch' => $channel, ':ref' => $reference]
    );
    if ($duplicate) {
        throw new MarketplaceException('Settlement dengan referensi "' . $reference . '" sudah ada ('
            . $duplicate['number'] . '). Import ulang tidak menggandakan.');
    }

    // Apakah file benar-benar memuat kolom rincian potongan?
    $batchMap = json_decode((string) $batch['column_map_json'], true) ?: [];
    $feesFromFile = false;
    foreach (['voucher', 'admin', 'service', 'promo', 'affiliate', 'other', 'refund'] as $feeField) {
        if (($batchMap[$feeField] ?? null) !== null) {
            $feesFromFile = true;
            break;
        }
    }
    $reportedNet = null;
    $totals = ['gross' => 0, 'voucher' => 0, 'admin' => 0, 'service' => 0, 'promo' => 0,
        'affiliate' => 0, 'other' => 0, 'refund' => 0, 'adjustment' => 0, 'net' => 0];

    $lines = [];
    foreach ($rows as $row) {
        $gross = (int) $row['gross_minor'];
        $voucher = (int) $row['discount_minor'];
        $admin = (int) $row['admin_fee_minor'];
        $service = (int) $row['service_fee_minor'];
        $promo = (int) $row['promo_fee_minor'];
        $affiliate = (int) $row['affiliate_fee_minor'];
        $other = (int) $row['other_deduction_minor'];
        $refund = (int) $row['refund_minor'];
        $netFile = $row['net_minor'] !== null ? (int) $row['net_minor'] : null;

        $computed = $gross - $voucher - $admin - $service - $promo - $affiliate - $other - $refund;
        $adjustment = 0;

        if ($netFile !== null) {
            $diff = $computed - $netFile;
            if ($diff > 0) {
                $other += $diff;          // potongan tak terinci di file → potongan lain
            } elseif ($diff < 0) {
                $adjustment = -$diff;     // file melaporkan uang lebih besar
            }
            $reportedNet = ($reportedNet ?? 0) + $netFile;
        }

        $lineNet = $gross - $voucher - $admin - $service - $promo - $affiliate - $other - $refund + $adjustment;
        if ($lineNet < 0) {
            throw new MarketplaceException('Baris pesanan ' . ($row['external_order_id'] ?? '-')
                . ' bernilai negatif setelah potongan — periksa file.');
        }

        $lines[] = [
            'external_order_id' => $row['external_order_id'] ?: null,
            'sales_order_id' => $row['sales_order_id'],
            'gross' => $gross, 'voucher' => $voucher, 'admin' => $admin, 'service' => $service,
            'promo' => $promo, 'affiliate' => $affiliate, 'other' => $other, 'refund' => $refund,
            'adjustment' => $adjustment, 'net' => $lineNet,
        ];
    }

    foreach ($lines as $line) {
        foreach (['gross', 'voucher', 'admin', 'service', 'promo', 'affiliate', 'other', 'refund'] as $key) {
            $totals[$key] += $line[$key];
        }
        $totals['adjustment'] += $line['adjustment'];
        $totals['net'] += $line['net'];
    }

    $net = $totals['gross'] - $totals['voucher'] - $totals['admin'] - $totals['service']
        - $totals['promo'] - $totals['affiliate'] - $totals['other'] - $totals['refund']
        + $totals['adjustment'];
    if ($net !== $totals['net']) {
        throw new MarketplaceException('Nilai bersih settlement tidak konsisten — periksa file.');
    }

    $noteParts = [];
    if ($totals['adjustment'] > 0) {
        $noteParts[] = 'Penyesuaian ' . fmt_minor($totals['adjustment'])
            . ' dari selisih nilai bersih file.';
    }
    if ($reportedNet !== null && $reportedNet !== $net) {
        $noteParts[] = 'Nilai bersih file ' . fmt_minor($reportedNet) . ', dihitung '
            . fmt_minor($net) . ' dari komponen.';
    }
    $note = $noteParts ? implode(' ', $noteParts) : null;

    $actor = current_user();
    $now = now();
    $syncRefunds = !empty($opts['sync_refunds']);

    $result = db_transaction(function (PDO $pdo) use (
        $channel, $reference, $date, $batch, $totals, $net, $reportedNet, $feesFromFile,
        $lines, $note, $actor, $now
    ): array {
        $number = marketplace_next_number($pdo, 'STL', 'marketplace_settlement_seq');

        $pdo->prepare(
            "INSERT INTO marketplace_settlements
                (number, channel, reference, settlement_date, period_start, period_end,
                 gross_sales_minor, voucher_discount_minor, admin_fee_minor, service_fee_minor,
                 promo_fee_minor, affiliate_fee_minor, other_deduction_minor, refund_minor,
                 adjustment_minor, net_settlement_minor, reported_net_minor, fees_from_file,
                 note, batch_id, created_by, created_at, updated_at)
             VALUES (:number, :ch, :ref, :date, :pstart, :pend,
                     :gross, :voucher, :admin, :service,
                     :promo, :affiliate, :other, :refund,
                     :adjustment, :net, :reported, :fees,
                     :note, :batch, :by, :created, :updated)"
        )->execute([
            ':number' => $number, ':ch' => $channel, ':ref' => $reference, ':date' => $date,
            ':pstart' => $batch['period_start'] ?? null, ':pend' => $batch['period_end'] ?? null,
            ':gross' => $totals['gross'], ':voucher' => $totals['voucher'],
            ':admin' => $totals['admin'], ':service' => $totals['service'],
            ':promo' => $totals['promo'], ':affiliate' => $totals['affiliate'],
            ':other' => $totals['other'], ':refund' => $totals['refund'],
            ':adjustment' => $totals['adjustment'], ':net' => $net,
            ':reported' => $reportedNet, ':fees' => $feesFromFile ? 1 : 0,
            ':note' => $note, ':batch' => (int) $batch['id'],
            ':by' => $actor['id'] ?? null, ':created' => $now, ':updated' => $now,
        ]);
        $settlementId = (int) $pdo->lastInsertId();

        $insert = $pdo->prepare(
            "INSERT INTO marketplace_settlement_lines
                (settlement_id, external_order_id, sales_order_id, gross_minor,
                 voucher_discount_minor, admin_fee_minor, service_fee_minor, promo_fee_minor,
                 affiliate_fee_minor, other_deduction_minor, refund_minor, adjustment_minor,
                 net_minor, created_at)
             VALUES (:settle, :ext, :order, :gross, :voucher, :admin, :service, :promo,
                     :affiliate, :other, :refund, :adjustment, :net, :at)"
        );
        foreach ($lines as $line) {
            $insert->execute([
                ':settle' => $settlementId, ':ext' => $line['external_order_id'],
                ':order' => $line['sales_order_id'], ':gross' => $line['gross'],
                ':voucher' => $line['voucher'], ':admin' => $line['admin'],
                ':service' => $line['service'], ':promo' => $line['promo'],
                ':affiliate' => $line['affiliate'], ':other' => $line['other'],
                ':refund' => $line['refund'], ':adjustment' => $line['adjustment'],
                ':net' => $line['net'], ':at' => $now,
            ]);
        }

        return ['id' => $settlementId, 'number' => $number];
    });

    // Cocokkan pesanan untuk baris yang belum tertaut (berdasarkan ID pesanan).
    foreach ($rows as $row) {
        if ($row['sales_order_id'] !== null || empty($row['external_order_id'])) {
            continue;
        }
        $order = db_one(
            "SELECT id FROM sales_orders WHERE channel = :ch AND external_order_id = :ext",
            [':ch' => $channel, ':ext' => (string) $row['external_order_id']]
        );
        if ($order) {
            db_exec(
                "UPDATE marketplace_settlement_lines SET sales_order_id = :o
                  WHERE settlement_id = :s AND external_order_id = :ext AND sales_order_id IS NULL",
                [':o' => (int) $order['id'], ':s' => $result['id'], ':ext' => (string) $row['external_order_id']]
            );
        }
    }

    $refunds = 0;
    if ($syncRefunds) {
        $refunds = marketplace_settlement_sync_refunds($result['id']);
    }

    $counts = marketplace_batch_counts_refresh($batchId);
    db_exec(
        "UPDATE marketplace_import_batches
            SET status = 'IMPORTED', confirmed_at = :at, reference = :ref
          WHERE id = :id",
        [':at' => now(), ':ref' => $reference, ':id' => $batchId]
    );

    audit_log('MARKETPLACE_SETTLEMENT_IMPORTED', 'sales.' . ($channel === 'SHOPEE' ? 'shopee' : 'tiktok'),
        (string) $result['id'], 'Settlement ' . $result['number'] . ' (' . $reference . ') '
        . marketplace_channel_label($channel) . ': penjualan ' . fmt_minor($totals['gross'])
        . ' → bersih ' . fmt_minor($net) . ' · ' . count($lines) . ' baris · '
        . ($refunds > 0 ? $refunds . ' refund dicatat (tanpa kas keluar)' : 'tanpa refund baru')
        . ' · bukan uang masuk sampai pencairan dicatat');

    return ['id' => $result['id'], 'number' => $result['number'], 'lines' => count($lines),
        'refunds' => $refunds, 'warning' => null];
}

/**
 * Catat refund dari potongan settlement sebagai dokumen refund MARKETPLACE.
 * Tidak membuat transaksi kas keluar (potongannya sudah ada di net pencairan).
 *
 * @return int jumlah refund baru
 */
function marketplace_settlement_sync_refunds(int $settlementId): int
{
    $settlement = marketplace_settlement_find($settlementId);
    if (!$settlement) {
        throw new MarketplaceException('Settlement tidak ditemukan.');
    }

    $created = 0;
    foreach (marketplace_settlement_lines($settlementId) as $line) {
        $refundMinor = (int) $line['refund_minor'];
        if ($refundMinor <= 0 || $line['sales_order_id'] === null) {
            continue;
        }
        try {
            $result = marketplace_refund_create_from_settlement(
                $settlementId, (int) $line['sales_order_id'], $refundMinor
            );
            if (!empty($result['created'])) {
                $created++;
            }
        } catch (Throwable $e) {
            error_log('[MOONCALLS NEXT] settlement sync refund ' . $settlementId . ': ' . $e->getMessage());
        }
    }

    return $created;
}

/**
 * Buat refund MARKETPLACE dari potongan settlement.
 *
 * Batas: nilai pesanan − refund marketplace aktif (uang pembeli sudah diterima
 * marketplace). Metode MARKETPLACE → `finance_post_refund()` sengaja melewatkan
 * kas keluar, sehingga tidak ada pencatatan ganda dengan net pencairan.
 *
 * @return array{id:int,number:string,created:bool}
 */
function marketplace_refund_create_from_settlement(int $settlementId, int $orderId, int $amountMinor): array
{
    $settlement = marketplace_settlement_find($settlementId);
    if (!$settlement) {
        throw new MarketplaceException('Settlement tidak ditemukan.');
    }
    $order = sales_order_find($orderId);
    if (!$order) {
        throw new MarketplaceException('Pesanan tidak ditemukan.');
    }
    if ((string) $order['channel'] !== (string) $settlement['channel']) {
        throw new MarketplaceException('Pesanan bukan berasal dari platform settlement ini.');
    }
    if ($amountMinor <= 0) {
        throw new MarketplaceException('Nominal refund harus lebih besar dari 0.');
    }

    $existing = db_one(
        "SELECT id, number FROM sales_refunds
          WHERE settlement_id = :s AND order_id = :o AND status <> 'CANCELLED'",
        [':s' => $settlementId, ':o' => $orderId]
    );
    if ($existing) {
        return ['id' => (int) $existing['id'], 'number' => (string) $existing['number'], 'created' => false];
    }

    $active = (int) db_value(
        "SELECT COALESCE(SUM(amount_minor), 0) FROM sales_refunds
          WHERE order_id = :o AND method = 'MARKETPLACE' AND status <> 'CANCELLED'",
        [':o' => $orderId]
    );
    $limit = (int) $order['total_minor'] - $active;
    if ($amountMinor > $limit) {
        throw new MarketplaceException('Refund melebihi nilai pesanan yang diterima marketplace. '
            . 'Batas saat ini ' . fmt_minor(max(0, $limit)) . '.');
    }

    $date = (string) $settlement['settlement_date'];
    $actor = current_user();
    $now = now();
    $token = bin2hex(random_bytes(16));

    $id = db_insert(
        "INSERT INTO sales_refunds
            (number, order_id, return_id, refund_date, amount_minor, method, status,
             finance_tx_id, settlement_id, reason, note, completed_at, submit_token,
             created_by, created_at, updated_at)
         VALUES (:number, :order, NULL, :date, :amount, 'MARKETPLACE', 'COMPLETED',
                 NULL, :settlement, :reason, :note, :at, :token, :by, :at, :at)",
        [':number' => refund_next_number(db()), ':order' => $orderId, ':date' => $date,
            ':amount' => $amountMinor, ':settlement' => $settlementId,
            ':reason' => 'Refund tercantum pada settlement ' . $settlement['reference'],
            ':note' => 'Diproses lewat potongan pencairan marketplace — tidak ada kas keluar.',
            ':at' => $now, ':token' => $token, ':by' => $actor['id'] ?? null]
    );
    $number = (string) db_value("SELECT number FROM sales_refunds WHERE id = :i", [':i' => $id]);

    audit_log('MARKETPLACE_REFUND_LINKED', 'sales.returns', (string) $id,
        'Refund ' . $number . ' (' . fmt_minor($amountMinor) . ') untuk pesanan ' . $order['number']
        . ' dicatat dari settlement ' . $settlement['reference']
        . ' · metode MARKETPLACE · TIDAK ada kas keluar');

    return ['id' => $id, 'number' => $number, 'created' => true];
}

/**
 * Catat pencairan (uang benar-benar diterima) → satu `payments` + satu transaksi kas.
 *
 * @param array{amount:string,account_id:int,pay_date:string,method?:string,reference?:string,
 *              note?:string,override_reason?:string,pay_token?:string} $input
 * @return array{payment_id:int,tx_id:int,tx_number:string,received:int,remaining:int,status:string}
 */
function marketplace_settlement_record_payout(int $settlementId, array $input): array
{
    $settlement = marketplace_settlement_find($settlementId);
    if (!$settlement) {
        throw new MarketplaceException('Settlement tidak ditemukan.');
    }

    $amount = money_minor_parse((string) ($input['amount'] ?? ''), false);
    if (!$amount['ok']) {
        throw new MarketplaceException('Nominal pencairan tidak valid: ' . $amount['error']);
    }
    $amountMinor = (int) $amount['minor'];
    if ($amountMinor <= 0) {
        throw new MarketplaceException('Nominal pencairan harus lebih besar dari 0.');
    }

    $accountId = (int) ($input['account_id'] ?? 0);
    $account = $accountId > 0 ? finance_account_find($accountId) : null;
    if (!$account) {
        throw new MarketplaceException('Akun kas/bank penerima wajib dipilih.');
    }
    if ((string) $account['status'] !== 'ACTIVE') {
        throw new MarketplaceException('Akun "' . $account['name'] . '" tidak aktif.');
    }

    $date = production_date((string) ($input['pay_date'] ?? ''));
    if ($date === null) {
        $date = production_date((string) $settlement['settlement_date']) ?? hpp_today();
    }

    $method = strtoupper(trim((string) ($input['method'] ?? 'BANK_TRANSFER')));
    if (!isset(expense_payment_methods()[$method]) || $method === 'MARKETPLACE') {
        throw new MarketplaceException('Metode pencairan tidak dikenal.');
    }

    $reference = trim((string) ($input['reference'] ?? ''));
    $note = trim((string) ($input['note'] ?? ''));
    $override = trim((string) ($input['override_reason'] ?? ''));
    if (mb_strlen($reference) > 80 || mb_strlen($note) > 300) {
        throw new MarketplaceException('Referensi maksimal 80 karakter, catatan maksimal 300 karakter.');
    }

    $token = trim((string) ($input['pay_token'] ?? ''));
    $dedupe = 'SETTLEPAY-' . ($token !== '' ? $token : bin2hex(random_bytes(12)));

    $actor = current_user();
    $now = now();

    $result = db_transaction(function (PDO $pdo) use (
        $settlementId, $settlement, $amountMinor, $accountId, $date, $method,
        $reference, $note, $override, $dedupe, $actor, $now
    ): array {
        $lock = $pdo->prepare("SELECT net_settlement_minor, reference FROM marketplace_settlements WHERE id = :id");
        $lock->execute([':id' => $settlementId]);
        $row = $lock->fetch();
        if (!$row) {
            throw new MarketplaceException('Settlement tidak ditemukan.');
        }
        $net = (int) $row['net_settlement_minor'];

        $sum = $pdo->prepare(
            "SELECT COALESCE(SUM(amount_minor), 0) FROM payments
              WHERE doc_type = 'SETTLEMENT' AND doc_id = :id AND status = 'POSTED'"
        );
        $sum->execute([':id' => $settlementId]);
        $received = (int) $sum->fetchColumn();
        $remaining = $net - $received;
        if ($remaining <= 0) {
            throw new MarketplaceException('Settlement ini sudah diterima penuh.');
        }
        if ($amountMinor > $remaining && $override === '') {
            throw new MarketplaceException('Pencairan melebihi sisa yang belum diterima ('
                . fmt_minor($remaining) . '). Isi alasan penyesuaian bila memang lebih.');
        }

        $finalNote = trim($note . ($override !== '' ? ' · penyesuaian: ' . $override : ''));

        // Anti ganda: token formulir yang sama tidak boleh membuat dua penerimaan.
        $dupe = $pdo->prepare(
            "SELECT id FROM payments WHERE doc_type = 'SETTLEMENT' AND doc_id = :doc AND dedupe_key = :key"
        );
        $dupe->execute([':doc' => $settlementId, ':key' => $dedupe]);
        if ($dupe->fetchColumn()) {
            throw new MarketplaceException('Pencairan ini sudah tercatat — muat ulang halaman agar tidak ganda.');
        }

        $pdo->prepare(
            "INSERT INTO payments
                (doc_type, doc_id, pay_date, amount_minor, direction, method, account_id,
                 reference, note, dedupe_key, status, created_by, created_at)
             VALUES ('SETTLEMENT', :doc, :date, :amount, 'IN', :method, :account,
                     :reference, :note, :dedupe, 'POSTED', :by, :at)"
        )->execute([
            ':doc' => $settlementId, ':date' => $date, ':amount' => $amountMinor,
            ':method' => $method, ':account' => $accountId,
            ':reference' => $reference !== '' ? $reference : (string) $settlement['reference'],
            ':note' => $finalNote !== '' ? $finalNote : null,
            ':dedupe' => $dedupe, ':by' => $actor['id'] ?? null, ':at' => $now,
        ]);
        $paymentId = (int) $pdo->lastInsertId();

        $tx = finance_post_transaction($pdo, [
            'trx_date' => $date,
            'type' => 'SETTLEMENT',
            'amount_minor' => $amountMinor,
            'account_id' => $accountId,
            'party_name' => marketplace_channel_label((string) $settlement['channel']),
            'source_type' => 'SETTLEMENT',
            'source_id' => $paymentId,
            'dedupe_key' => 'SETTLEPAY-' . $paymentId,
            'reference' => (string) $settlement['number'],
            'note' => 'Pencairan ' . $settlement['reference'] . ' (' . fmt_minor($amountMinor) . ')',
            'actor' => $actor,
        ]);

        $pdo->prepare("UPDATE payments SET finance_tx_id = :tx WHERE id = :id")
            ->execute([':tx' => $tx['id'], ':id' => $paymentId]);

        return ['payment_id' => $paymentId, 'tx_id' => (int) $tx['id'],
            'tx_number' => (string) $tx['number'], 'received' => $received + $amountMinor,
            'remaining' => $remaining - $amountMinor];
    });

    $status = $result['remaining'] <= 0 ? 'RECEIVED' : 'PARTIAL';

    audit_log('MARKETPLACE_SETTLEMENT_PAYOUT', 'finance.income', (string) $settlementId,
        'Pencairan ' . fmt_minor($amountMinor) . ' untuk settlement ' . $settlement['number']
        . ' (' . $settlement['reference'] . ') · ' . $result['tx_number']
        . ' · status ' . $status
        . ($override !== '' ? ' · penyesuaian: ' . $override : ''));

    return $result + ['status' => $status];
}

// --- Daftar & ringkasan ---------------------------------------------------

function marketplace_settlement_list(array $filters, int $limit = 20, int $offset = 0): array
{
    $where = ['1 = 1'];
    $params = [];
    if (marketplace_channel_valid($filters['channel'] ?? null)) {
        $where[] = 's.channel = :ch';
        $params[':ch'] = (string) $filters['channel'];
    }
    $from = (string) ($filters['from'] ?? '');
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
        $where[] = 's.settlement_date >= :from';
        $params[':from'] = $from;
    }
    $to = (string) ($filters['to'] ?? '');
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
        $where[] = 's.settlement_date <= :to';
        $params[':to'] = $to;
    }

    $limit = max(1, min(100, $limit));
    $offset = max(0, $offset);

    return db_all(
        "SELECT s.*,
                COALESCE((SELECT SUM(p.amount_minor) FROM payments p
                           WHERE p.doc_type = 'SETTLEMENT' AND p.doc_id = s.id
                             AND p.status = 'POSTED'), 0) AS received_minor,
                (SELECT COUNT(*) FROM marketplace_settlement_lines l WHERE l.settlement_id = s.id) AS line_count
           FROM marketplace_settlements s
          WHERE " . implode(' AND ', $where) . "
          ORDER BY s.settlement_date DESC, s.id DESC
          LIMIT " . $limit . ' OFFSET ' . $offset,
        $params
    );
}

function marketplace_settlement_count(array $filters): int
{
    $where = ['1 = 1'];
    $params = [];
    if (marketplace_channel_valid($filters['channel'] ?? null)) {
        $where[] = 'channel = :ch';
        $params[':ch'] = (string) $filters['channel'];
    }
    $from = (string) ($filters['from'] ?? '');
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
        $where[] = 'settlement_date >= :from';
        $params[':from'] = $from;
    }
    $to = (string) ($filters['to'] ?? '');
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
        $where[] = 'settlement_date <= :to';
        $params[':to'] = $to;
    }

    return (int) db_value("SELECT COUNT(*) FROM marketplace_settlements WHERE " . implode(' AND ', $where), $params);
}

/** Ringkasan pesanan marketplace pada periode (basis tanggal pesanan). */
function marketplace_order_summary(?string $channel, string $from, string $to): array
{
    $params = [':from' => $from, ':to' => $to];
    $channelSql = '';
    if (marketplace_channel_valid($channel)) {
        $channelSql = ' AND o.channel = :ch';
        $params[':ch'] = (string) $channel;
    }

    $row = db_one(
        "SELECT COUNT(*) AS orders,
                COALESCE(SUM(CASE WHEN o.status <> 'CANCELLED'
                                  THEN o.subtotal_minor - o.discount_minor ELSE 0 END), 0) AS order_value,
                COALESCE(SUM(CASE WHEN o.status IN ('SHIPPED','DELIVERED','COMPLETED')
                                  THEN o.subtotal_minor - o.discount_minor ELSE 0 END), 0) AS revenue,
                COALESCE(SUM(CASE WHEN o.status <> 'CANCELLED' THEN o.qty_total ELSE 0 END), 0) AS qty,
                SUM(CASE WHEN o.status = 'PROCESSING' THEN 1 ELSE 0 END) AS processing,
                SUM(CASE WHEN o.status IN ('SHIPPED','DELIVERED','COMPLETED') THEN 1 ELSE 0 END) AS shipped,
                SUM(CASE WHEN o.status = 'CANCELLED' THEN 1 ELSE 0 END) AS cancelled,
                SUM(CASE WHEN o.status = 'REFUNDED' THEN 1 ELSE 0 END) AS refunded
           FROM sales_orders o
          WHERE o.channel IN ('SHOPEE', 'TIKTOKSHOP')
            AND o.order_date >= :from AND o.order_date <= :to" . $channelSql,
        $params
    );

    $unmapped = 0;
    foreach (marketplace_unmapped_skus($channel) as $sku) {
        $unmapped++;
    }

    return [
        'orders' => (int) ($row['orders'] ?? 0),
        'order_value_minor' => (int) ($row['order_value'] ?? 0),
        'revenue_minor' => (int) ($row['revenue'] ?? 0),
        'qty' => (int) ($row['qty'] ?? 0),
        'processing' => (int) ($row['processing'] ?? 0),
        'shipped' => (int) ($row['shipped'] ?? 0),
        'cancelled' => (int) ($row['cancelled'] ?? 0),
        'refunded' => (int) ($row['refunded'] ?? 0),
        'unmapped_skus' => $unmapped,
    ];
}

/** Ringkasan settlement pada periode. */
function marketplace_settlement_summary(?string $channel, string $from, string $to): array
{
    $params = [':from' => $from, ':to' => $to];
    $channelSql = '';
    if (marketplace_channel_valid($channel)) {
        $channelSql = ' AND s.channel = :ch';
        $params[':ch'] = (string) $channel;
    }

    $rows = db_all(
        "SELECT s.*,
                COALESCE((SELECT SUM(p.amount_minor) FROM payments p
                           WHERE p.doc_type = 'SETTLEMENT' AND p.doc_id = s.id
                             AND p.status = 'POSTED'), 0) AS received_minor
           FROM marketplace_settlements s
          WHERE s.settlement_date >= :from AND s.settlement_date <= :to" . $channelSql,
        $params
    );

    $out = ['count' => 0, 'gross' => 0, 'deductions' => 0, 'net' => 0, 'received' => 0,
        'outstanding' => 0, 'pending' => 0, 'partial' => 0, 'received_count' => 0];

    foreach ($rows as $row) {
        $out['count']++;
        $out['gross'] += (int) $row['gross_sales_minor'];
        $out['deductions'] += (int) $row['voucher_discount_minor'] + (int) $row['admin_fee_minor']
            + (int) $row['service_fee_minor'] + (int) $row['promo_fee_minor']
            + (int) $row['affiliate_fee_minor'] + (int) $row['other_deduction_minor']
            + (int) $row['refund_minor'] - (int) $row['adjustment_minor'];
        $out['net'] += (int) $row['net_settlement_minor'];
        $out['received'] += (int) $row['received_minor'];
        $out['outstanding'] += max(0, (int) $row['net_settlement_minor'] - (int) $row['received_minor']);
        $status = marketplace_settlement_status($row);
        if ($status === 'PENDING') {
            $out['pending']++;
        } elseif ($status === 'PARTIAL') {
            $out['partial']++;
        } else {
            $out['received_count']++;
        }
    }

    return $out;
}

/** Daftar pesanan marketplace (satu tabel penjualan — tanpa duplikasi). */
function marketplace_order_where(array $filters): array
{
    $sql = " WHERE o.channel IN ('SHOPEE', 'TIKTOKSHOP')";
    $params = [];

    if (marketplace_channel_valid($filters['channel'] ?? null)) {
        $sql .= ' AND o.channel = :ch';
        $params[':ch'] = (string) $filters['channel'];
    }

    $q = trim((string) ($filters['q'] ?? ''));
    if ($q !== '') {
        $sql .= " AND (o.number LIKE :q1 OR o.external_order_id LIKE :q2
                       OR COALESCE(o.customer_name, '') LIKE :q3)";
        $like = '%' . $q . '%';
        $params[':q1'] = $like;
        $params[':q2'] = $like;
        $params[':q3'] = $like;
    }

    $status = strtoupper(trim((string) ($filters['status'] ?? '')));
    if (isset(sales_statuses()[$status])) {
        $sql .= ' AND o.status = :status';
        $params[':status'] = $status;
    }

    $from = (string) ($filters['from'] ?? '');
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
        $sql .= ' AND o.order_date >= :from';
        $params[':from'] = $from;
    }
    $to = (string) ($filters['to'] ?? '');
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
        $sql .= ' AND o.order_date <= :to';
        $params[':to'] = $to;
    }

    return ['sql' => $sql, 'params' => $params];
}

function marketplace_order_count(array $filters): int
{
    $where = marketplace_order_where($filters);

    return (int) db_value('SELECT COUNT(*) FROM sales_orders o' . $where['sql'], $where['params']);
}

function marketplace_order_list(array $filters, int $limit = 20, int $offset = 0): array
{
    $where = marketplace_order_where($filters);
    $limit = max(1, min(100, $limit));
    $offset = max(0, $offset);

    return db_all(
        "SELECT o.*, c.name AS category_name,
                (SELECT COUNT(*) FROM sales_returns r WHERE r.order_id = o.id
                  AND r.status NOT IN ('REJECTED','CANCELLED')) AS return_count,
                COALESCE((SELECT SUM(f.amount_minor) FROM sales_refunds f
                           WHERE f.order_id = o.id AND f.status = 'COMPLETED'), 0) AS refunded_minor
           FROM sales_orders o
           LEFT JOIN offline_categories c ON c.id = o.offline_category_id"
        . $where['sql'] .
        " ORDER BY o.order_date DESC, o.id DESC
          LIMIT " . $limit . ' OFFSET ' . $offset,
        $where['params']
    );
}

/** Ringkasan gabungan Shopee + TikTok untuk dashboard (satu sumber, tanpa duplikat). */
function marketplace_combined_summary(string $from, string $to): array
{
    $perChannel = [];
    foreach (array_keys(marketplace_channels()) as $channel) {
        $perChannel[$channel] = [
            'orders' => marketplace_order_summary($channel, $from, $to),
            'settlement' => marketplace_settlement_summary($channel, $from, $to),
        ];
    }

    return [
        'per_channel' => $perChannel,
        'orders' => marketplace_order_summary(null, $from, $to),
        'settlement' => marketplace_settlement_summary(null, $from, $to),
    ];
}

// ===========================================================================
// KOREKSI DATA PESANAN MARKETPLACE — TAHAP A (FONDASI, BELUM AKTIF)
//
// Isi bagian ini: pembacaan data asli vs operasional, pemeriksaan keamanan,
// dan perencanaan koreksi (dry-run). BELUM ada jalur yang mengubah pesanan.
//
// ATURAN KEAMANAN (dijaga fungsi di bawah + trigger database):
//   · Data asli marketplace (raw_json, harga, diskon, tanggal, nomor, status
//     asli) TIDAK PERNAH ditulis oleh fitur ini — hanya dibaca.
//   · Koreksi tidak menulis stock_ledger / payments / finance_transactions.
//   · Pesanan yang sudah punya pergerakan stok / snapshot HPP / pembayaran
//     tidak bisa dikoreksi SKU/qty.
// ===========================================================================

/** Tolak dengan pesan jelas bila fitur koreksi belum diaktifkan. */
function marketplace_correction_require_enabled(): void
{
    if (!marketplace_correction_enabled()) {
        throw new MarketplaceException(
            'Fitur koreksi data pesanan belum diaktifkan. Panel ini masih mode baca saja.'
        );
    }
}

/** Apakah pesanan sudah mengeluarkan stok (ada baris ledger SALE)? */
function marketplace_correction_has_stock_movement(int $orderId): bool
{
    return (int) db_value(
        "SELECT COUNT(*) FROM stock_ledger WHERE source_type = 'SALES' AND source_id = :id",
        [':id' => $orderId]
    ) > 0;
}

/** Apakah item pesanan sudah punya snapshot HPP per batch? */
function marketplace_correction_has_hpp_snapshot(int $itemId): bool
{
    return (int) db_value(
        'SELECT COUNT(*) FROM sales_order_item_batches WHERE order_item_id = :id',
        [':id' => $itemId]
    ) > 0;
}

/**
 * Status pesanan yang masih boleh dikoreksi.
 * Di luar daftar ini → STATUS_LOCKED.
 */
function marketplace_correction_allowed_statuses(): array
{
    return ['DRAFT', 'CONFIRMED', 'PROCESSING'];
}

/**
 * Pemeriksaan keamanan satu perubahan (TANPA menulis apa pun).
 *
 * `result` adalah hasil pemeriksaan KEAMANAN yang sebenarnya (tidak ditutupi
 * oleh status fitur), sehingga aturan bisa diuji sekarang walau fitur belum aktif:
 *   1. STATUS_LOCKED     — status pesanan final
 *   2. STOCK_MOVED       — sudah ada pergerakan stok
 *   3. HPP_SNAPSHOT      — sudah ada snapshot HPP per batch
 *   4. PAYMENT_LOCKED    — koreksi QTY padahal pesanan sudah dibayar
 *   5. UNIQUE_CONFLICT   — SKU tujuan sudah dipakai baris lain di pesanan itu
 *   6. SAFE
 *
 * `feature_enabled` dipisah, dan `write_allowed` = feature_enabled && SAFE.
 * Jadi selama Tahap A/B: write_allowed SELALU false.
 *
 * @param array<string,mixed> $order baris sales_orders
 * @param array<string,mixed>|null $item baris sales_order_items (null untuk koreksi baru)
 * @return array{result:string,reasons:array<int,string>,details:array<string,mixed>}
 */
function marketplace_correction_guard(array $order, ?array $item, string $field, array $changes = []): array
{
    $field = strtoupper($field);
    $reasons = [];
    $details = [];

    $orderId = (int) $order['id'];
    $status = (string) $order['status'];
    $paid = (int) $order['paid_minor'];

    $details['order_id'] = $orderId;
    $details['order_number'] = (string) $order['number'];
    $details['status'] = $status;
    $details['paid_minor'] = $paid;

    $result = 'SAFE';
    $set = static function (string $code, string $reason) use (&$result, &$reasons): void {
        if ($result === 'SAFE') {
            $result = $code;
        }
        $reasons[] = $reason;
    };

    // Status pesanan
    if (!in_array($status, marketplace_correction_allowed_statuses(), true)) {
        $set('STATUS_LOCKED', 'Status pesanan "' . sales_status_label($status)
            . '" sudah final — tidak bisa dikoreksi.');
    }

    // 3. Pergerakan stok
    $stockMoved = marketplace_correction_has_stock_movement($orderId);
    $details['stock_moved'] = $stockMoved;
    if ($stockMoved) {
        $set('STOCK_MOVED', 'Pesanan ini sudah mengeluarkan stok (Pengiriman). '
            . 'Perbaikan barang yang sudah keluar harus lewat Retur & Refund.');
    }

    // 4. Snapshot HPP
    if ($item !== null) {
        $hasHpp = marketplace_correction_has_hpp_snapshot((int) $item['id']);
        $details['hpp_snapshot'] = $hasHpp;
        if ($hasHpp) {
            $set('HPP_SNAPSHOT', 'Baris ini sudah punya snapshot HPP per batch — '
                . 'snapshot tidak boleh dibongkar oleh koreksi.');
        }
    } else {
        $details['hpp_snapshot'] = false;
    }

    // 5. Koreksi QTY setelah ada pembayaran → DITOLAK (keputusan pemilik)
    if ($field === 'QTY' && $paid > 0) {
        $set('PAYMENT_LOCKED', 'Pesanan ini sudah menerima pembayaran '
            . fmt_minor($paid) . '. Koreksi jumlah tidak diizinkan setelah ada pembayaran. '
            . 'Batalkan pembayaran lebih dulu lewat modul Keuangan.');
    }

    // 6. Bentrok SKU dalam satu pesanan (UNIQUE order_id, sku_id)
    if ($field === 'SKU' && $item !== null && isset($changes['sku_id'])) {
        $newSku = (int) $changes['sku_id'];
        if ($newSku > 0 && $newSku !== (int) $item['sku_id']) {
            $taken = (int) db_value(
                'SELECT COUNT(*) FROM sales_order_items WHERE order_id = :o AND sku_id = :s AND id <> :i',
                [':o' => $orderId, ':s' => $newSku, ':i' => (int) $item['id']]
            );
            $details['unique_conflict'] = $taken > 0;
            if ($taken > 0) {
                $set('UNIQUE_CONFLICT', 'SKU tujuan sudah dipakai baris lain pada pesanan ini. '
                    . 'Gabungkan barisnya lewat koreksi jumlah, bukan memindahkan SKU.');
            }
        }
    }

    $featureEnabled = marketplace_correction_enabled();
    if (!$featureEnabled) {
        $reasons[] = 'Fitur koreksi belum diaktifkan — panel masih mode baca saja.';
    }

    $details['reasons'] = $reasons;
    $details['feature_enabled'] = $featureEnabled;

    return [
        'result' => $result,                    // hasil keamanan murni
        'reasons' => $reasons,
        'feature_enabled' => $featureEnabled,
        'write_allowed' => $featureEnabled && $result === 'SAFE',
        'details' => $details,
    ];
}

/**
 * Dampak yang HARUS diperlihatkan sebelum koreksi disetujui (dry-run, read-only).
 *
 * @param array<string,mixed> $order
 * @param array<string,mixed>|null $item
 * @return array<string,mixed>
 */
function marketplace_correction_impact(array $order, ?array $item, string $field, array $changes = []): array
{
    $orderId = (int) $order['id'];
    $field = strtoupper($field);
    $impact = [
        'field' => $field,
        'stock' => [
            'movement_rows' => (int) db_value(
                "SELECT COUNT(*) FROM stock_ledger WHERE source_type='SALES' AND source_id=:id",
                [':id' => $orderId]
            ),
            'moved' => marketplace_correction_has_stock_movement($orderId),
        ],
        'hpp' => [
            'snapshot_rows' => $item !== null
                ? (int) db_value('SELECT COUNT(*) FROM sales_order_item_batches WHERE order_item_id=:i',
                    [':i' => (int) $item['id']])
                : 0,
            'order_hpp_total_minor' => (int) $order['hpp_total_minor'],
            'order_hpp_available' => (int) $order['hpp_available'],
        ],
        'payment' => [
            'paid_minor' => (int) $order['paid_minor'],
            'payment_rows' => (int) db_value(
                "SELECT COUNT(*) FROM payments WHERE doc_type='SALE' AND doc_id=:id AND status='POSTED'",
                [':id' => $orderId]
            ),
            'payment_status' => (string) $order['payment_status'],
        ],
        'totals' => [
            'before' => [
                'subtotal_minor' => (int) $order['subtotal_minor'],
                'total_minor' => (int) $order['total_minor'],
                'qty_total' => (int) $order['qty_total'],
                'item_count' => (int) $order['item_count'],
            ],
            'after' => null,   // diisi di bawah bila memungkinkan
        ],
        'finance' => [
            'finance_transactions' => (int) db_value(
                "SELECT COUNT(*) FROM finance_transactions
                  WHERE source_type = 'SALES' AND source_id = :id", [':id' => $orderId]
            ),
        ],
        'reports_affected' => ['Penjualan', 'Stok', 'Produksi (HPP)', 'Keuangan', 'Marketplace'],
    ];

    // Hitung perkiraan total SETELAH koreksi (tanpa menulis apa pun).
    $items = sales_order_items($orderId);
    $subtotal = 0;
    $qty = 0;
    foreach ($items as $row) {
        $rowId = (int) $row['id'];
        $rowQty = (int) $row['qty'];
        $line = (int) $row['line_total_minor'];

        if ($item !== null && $rowId === (int) $item['id'] && $field === 'QTY' && isset($changes['qty'])) {
            $newQty = (int) $changes['qty'];
            $unit = $rowQty > 0 ? ((int) $row['line_total_minor'] + (int) $row['discount_minor']) / $rowQty : 0;
            $line = (int) round($newQty * $unit) - (int) $row['discount_minor'];
            $rowQty = $newQty;
        }
        $subtotal += $line;
        $qty += $rowQty;
    }
    $afterTotal = $subtotal - (int) $order['discount_minor']
        + (int) $order['shipping_minor'] + (int) $order['other_minor'];

    $impact['totals']['after'] = [
        'subtotal_minor' => $subtotal,
        'total_minor' => $afterTotal,
        'qty_total' => $qty,
        'item_count' => count($items),
    ];
    $impact['totals']['delta_total_minor'] = $afterTotal - (int) $order['total_minor'];
    $impact['totals']['delta_qty'] = $qty - (int) $order['qty_total'];
    $impact['totals']['total_below_paid'] = $afterTotal < (int) $order['paid_minor'];

    return $impact;
}

/**
 * RENCANA koreksi (dry-run lengkap) — pemeriksaan + dampak, TIDAK menulis.
 *
 * Dipakai panel baca-saja dan (kelak) pratinjau Tahap C.
 *
 * @return array{ok:bool,guard:array,impact:array,plan:array,error:?string}
 */
function marketplace_correction_plan(int $orderId, int $itemId, string $field, array $changes): array
{
    $order = sales_order_find($orderId);
    if (!$order) {
        return ['ok' => false, 'guard' => [], 'impact' => [], 'plan' => [],
            'error' => 'Pesanan tidak ditemukan.'];
    }

    $item = null;
    foreach (sales_order_items($orderId) as $row) {
        if ((int) $row['id'] === $itemId) {
            $item = $row;
            break;
        }
    }
    if ($item === null) {
        return ['ok' => false, 'guard' => [], 'impact' => [], 'plan' => [],
            'error' => 'Baris pesanan tidak ditemukan pada pesanan ini.'];
    }

    $field = strtoupper($field);
    $guard = marketplace_correction_guard($order, $item, $field, $changes);
    $impact = marketplace_correction_impact($order, $item, $field, $changes);

    $plan = [
        'order_id' => $orderId,
        'order_number' => (string) $order['number'],
        'item_id' => $itemId,
        'field' => $field,
        'before' => $field === 'QTY' ? (int) $item['qty'] : (string) $item['sku_code'],
        'after' => $field === 'QTY' ? (int) ($changes['qty'] ?? 0)
            : (string) ($changes['sku_code'] ?? ''),
        'write_allowed' => false,   // Tahap A: tidak ada jalur tulis
    ];

    return [
        'ok' => $guard['write_allowed'],
        'guard' => $guard, 'impact' => $impact, 'plan' => $plan, 'error' => null,
    ];
}

/** Riwayat koreksi satu pesanan (urut terbaru dulu). */
function marketplace_correction_history(int $orderId): array
{
    return db_all(
        "SELECT c.*, i.sku_id AS item_sku_id, s.code AS item_sku_code,
                b.number AS batch_number
           FROM marketplace_order_corrections c
           LEFT JOIN sales_order_items i ON i.id = c.sales_order_item_id
           LEFT JOIN skus s ON s.id = i.sku_id
           LEFT JOIN marketplace_import_batches b ON b.id = c.batch_id
          WHERE c.sales_order_id = :id
          ORDER BY c.created_at DESC, c.id DESC",
        [':id' => $orderId]
    );
}

/** Ringkasan jumlah koreksi per pesanan (untuk badge di daftar). */
function marketplace_correction_count(int $orderId): int
{
    return (int) db_value(
        'SELECT COUNT(*) FROM marketplace_order_corrections WHERE sales_order_id = :id',
        [':id' => $orderId]
    );
}

/**
 * DATA ASLI MARKETPLACE untuk sebuah pesanan (read-only).
 *
 * Sumber: marketplace_import_rows (raw_json + kolom hasil parse) yang tertaut
 * ke pesanan ini. Bila tautan belum ada (impor lama), dicari lewat
 * (channel, external_order_id) sebagai cadangan — tetap hanya membaca.
 */
function marketplace_order_source_rows(int $orderId): array
{
    $order = sales_order_find($orderId);
    if (!$order) {
        return [];
    }

    $rows = db_all(
        "SELECT r.*, b.number AS batch_number, b.file_name, b.channel AS batch_channel,
                b.created_at AS batch_created_at
           FROM marketplace_import_rows r
           JOIN marketplace_import_batches b ON b.id = r.batch_id
          WHERE r.sales_order_id = :id
          ORDER BY r.row_no, r.id",
        [':id' => $orderId]
    );

    if ($rows) {
        return $rows;
    }

    $ext = trim((string) ($order['external_order_id'] ?? ''));
    $channel = (string) $order['channel'];
    if ($ext === '' || !in_array($channel, ['SHOPEE', 'TIKTOKSHOP'], true)) {
        return [];
    }

    return db_all(
        "SELECT r.*, b.number AS batch_number, b.file_name, b.channel AS batch_channel,
                b.created_at AS batch_created_at
           FROM marketplace_import_rows r
           JOIN marketplace_import_batches b ON b.id = r.batch_id
          WHERE r.external_order_id = :ext AND b.channel = :ch
          ORDER BY r.row_no, r.id",
        [':ext' => $ext, ':ch' => $channel]
    );
}

/**
 * Pasangan DATA ASLI ↔ DATA OPERASIONAL untuk panel baca-saja.
 *
 * @return array<int,array{source:array,items:array<int,array>}>
 */
function marketplace_order_comparison(int $orderId): array
{
    if (!sales_order_find($orderId)) {
        return [];
    }

    $sources = marketplace_order_source_rows($orderId);
    $items = sales_order_items($orderId);

    // Pasangkan baris sumber ke item operasional menurut urutan (row_no vs id).
    // Sisa baris di salah satu sisi tetap ditampilkan supaya tidak ada yang
    // tersembunyi dari operator.
    $pairs = [];
    $count = max(count($sources), count($items));
    for ($i = 0; $i < $count; $i++) {
        $pairs[] = [
            'source' => $sources[$i] ?? null,
            'item' => $items[$i] ?? null,
        ];
    }

    return $pairs;
}

// ===========================================================================
// TAHAP C (STAGING) — PENGECUALIAN BARIS + PEMETAAN PRODUK/VARIASI + KOREKSI
// ===========================================================================

/** Apakah fitur koreksi aktif? (per-database, diset lewat meta) */
function marketplace_correction_enabled(): bool
{
    return (string) db_value("SELECT value FROM meta WHERE key = 'marketplace_correction_enabled'") === '1';
}

// --- A. PENGECUALIAN BARIS SUMBER -----------------------------------------

/** Normalisasi kunci produk: huruf kecil, tanpa tanda baca, spasi tunggal. */
function marketplace_key_normalize(string $text): string
{
    $text = mb_strtolower(trim($text));
    $text = preg_replace('/[^a-z0-9 ]+/u', ' ', $text) ?? $text;
    $text = preg_replace('/\s+/', ' ', $text) ?? $text;

    return trim($text);
}

/** Normalisasi ukuran (MEDIUM→M, LARGE→L, EXTRA LARGE→XL). */
function marketplace_size_normalize(string $raw): string
{
    $key = strtoupper(trim($raw));
    $key = preg_replace('/\s+/', ' ', $key) ?? $key;
    $map = ['S' => 'S', 'SMALL' => 'S', 'M' => 'M', 'MEDIUM' => 'M', 'L' => 'L', 'LARGE' => 'L',
        'XL' => 'XL', 'EXTRA LARGE' => 'XL', 'X LARGE' => 'XL', 'XXL' => 'XXL', '2XL' => 'XXL'];

    return $map[$key] ?? $key;
}

/** Kunci produk+variansi sebuah baris (dipakai pemetaan). */
function marketplace_row_keys(array $row): array
{
    return [
        'product_key' => marketplace_key_normalize((string) ($row['product_name'] ?? '')),
        'variant_key' => marketplace_size_normalize((string) ($row['variant_name'] ?? '')),
    ];
}

/** Baris ini dikecualikan (status EXCLUDED)? */
function marketplace_row_is_excluded(int $rowId): bool
{
    return (int) db_value(
        "SELECT COUNT(*) FROM marketplace_row_exclusions WHERE row_id = :r AND status = 'EXCLUDED'",
        [':r' => $rowId]
    ) > 0;
}

/** Kecualikan satu baris sumber (data asli tetap utuh). */
function marketplace_row_exclude(int $rowId, string $reason, string $kind = 'PRODUCT_RETIRED'): int
{
    $reason = trim($reason);
    if (mb_strlen($reason) < 5) {
        throw new MarketplaceException('Alasan pengecualian wajib (minimal 5 karakter).');
    }
    if (!in_array($kind, ['PRODUCT_RETIRED', 'OTHER'], true)) {
        throw new MarketplaceException('Jenis pengecualian tidak dikenal.');
    }
    $row = db_one('SELECT * FROM marketplace_import_rows WHERE id = :id', [':id' => $rowId]);
    if (!$row) {
        throw new MarketplaceException('Baris impor tidak ditemukan.');
    }
    if (marketplace_row_is_excluded($rowId)) {
        throw new MarketplaceException('Baris ini sudah dikecualikan.');
    }

    $actor = current_user();

    return db_transaction(function (PDO $pdo) use ($rowId, $row, $reason, $kind, $actor): int {
        $pdo->prepare(
            "INSERT INTO marketplace_row_exclusions
                (row_id, batch_id, external_order_id, kind, reason, status,
                 created_by, created_by_name, created_at)
             VALUES (:row, :batch, :ext, :kind, :reason, 'EXCLUDED', :by, :byName, :at)"
        )->execute([
            ':row' => $rowId, ':batch' => (int) $row['batch_id'],
            ':ext' => (string) ($row['external_order_id'] ?? ''),
            ':kind' => $kind, ':reason' => $reason,
            ':by' => $actor['id'] ?? null, ':byName' => $actor['name'] ?? 'system',
            ':at' => now(),
        ]);
        $id = (int) $pdo->lastInsertId();

        // Baris yang sudah ada di batch berjalan ditandai agar tidak diimpor,
        // TANPA menghapus data aslinya.
        $pdo->prepare(
            "UPDATE marketplace_import_rows
                SET match_status = 'SKIPPED', message = :msg
              WHERE id = :id AND match_status NOT IN ('IMPORTED')"
        )->execute([':msg' => 'Dikecualikan: ' . $reason, ':id' => $rowId]);

        return $id;
    });
}

/** Batalkan pengecualian (final). */
function marketplace_row_exclusion_revoke(int $exclusionId, string $reason): void
{
    $reason = trim($reason);
    if (mb_strlen($reason) < 5) {
        throw new MarketplaceException('Alasan pembatalan wajib (minimal 5 karakter).');
    }
    $row = db_one('SELECT * FROM marketplace_row_exclusions WHERE id = :id', [':id' => $exclusionId]);
    if (!$row) {
        throw new MarketplaceException('Pengecualian tidak ditemukan.');
    }
    if ((string) $row['status'] !== 'EXCLUDED') {
        throw new MarketplaceException('Pengecualian ini sudah dibatalkan (final).');
    }
    $actor = current_user();

    audit_log('MARKETPLACE_EXCLUSION_REVOKED', 'sales.marketplace', (string) $exclusionId,
        'Pengecualian baris #' . (int) $row['row_id'] . ' dibatalkan: ' . $reason
        . ' · pelaku ' . ($actor['name'] ?? 'system'));
}

/** Daftar pengecualian (untuk UI). */
function marketplace_row_exclusions(?int $batchId = null): array
{
    $sql = "SELECT e.*, r.row_no, r.product_name, r.variant_name, r.external_order_id AS row_ext,
                   b.number AS batch_number
              FROM marketplace_row_exclusions e
              JOIN marketplace_import_rows r ON r.id = e.row_id
              LEFT JOIN marketplace_import_batches b ON b.id = e.batch_id";
    $params = [];
    if ($batchId !== null) {
        $sql .= ' WHERE e.batch_id = :b';
        $params[':b'] = $batchId;
    }
    $sql .= ' ORDER BY e.created_at DESC, e.id DESC';

    return db_all($sql, $params);
}

// --- B. PEMETAAN PRODUK/VARIASI → SKU -------------------------------------

/**
 * Resolusi SKU untuk satu baris impor.
 * Urutan: SKU marketplace (jika ada) → pemetaan produk+variansi APPROVED → null.
 */
function marketplace_resolve_row_sku(string $channel, array $row): ?int
{
    $sku = trim((string) ($row['marketplace_sku'] ?? ''));
    if ($sku !== '') {
        // Hanya pemetaan berstatus ACTIVE yang dipakai (v17).
        $id = db_value(
            "SELECT sku_id FROM marketplace_sku_maps
              WHERE channel = :ch AND marketplace_sku = :sku
                AND COALESCE(status, 'ACTIVE') = 'ACTIVE'",
            [':ch' => $channel, ':sku' => $sku]
        );
        if ($id !== null && $id !== '') {
            return (int) $id;
        }
    }

    $keys = marketplace_row_keys($row);
    if ($keys['product_key'] === '') {
        return null;
    }

    $mapped = db_value(
        "SELECT sku_id FROM marketplace_product_maps
          WHERE channel = :ch AND product_key = :p AND variant_key = :v AND status = 'APPROVED'",
        [':ch' => $channel, ':p' => $keys['product_key'], ':v' => $keys['variant_key']]
    );

    return $mapped !== null && $mapped !== '' ? (int) $mapped : null;
}

/** Simpan USULAN pemetaan (tidak aktif sampai disetujui). */
function marketplace_product_map_propose(string $channel, string $productLabel, string $variantLabel,
    ?int $skuId, string $confidence = 'SEDANG', string $note = ''): int
{
    if (!marketplace_channel_valid($channel)) {
        throw new MarketplaceException('Platform tidak dikenal.');
    }
    $productKey = marketplace_key_normalize($productLabel);
    $variantKey = marketplace_size_normalize($variantLabel);
    if ($productKey === '') {
        throw new MarketplaceException('Nama produk marketplace wajib diisi.');
    }

    db()->prepare(
        "INSERT INTO marketplace_product_maps
            (channel, product_key, variant_key, product_label, variant_label, sku_id,
             status, confidence, note, created_by, created_at)
         VALUES (:ch, :p, :v, :pl, :vl, :sku, 'PROPOSED', :conf, :note, :by, :at)
         ON CONFLICT(channel, product_key, variant_key) DO UPDATE SET
            sku_id = excluded.sku_id, product_label = excluded.product_label,
            variant_label = excluded.variant_label, confidence = excluded.confidence,
            note = excluded.note, status = 'PROPOSED'"
    )->execute([
        ':ch' => $channel, ':p' => $productKey, ':v' => $variantKey,
        ':pl' => $productLabel, ':vl' => $variantLabel, ':sku' => $skuId,
        ':conf' => in_array($confidence, ['TINGGI', 'SEDANG', 'RENDAH'], true) ? $confidence : 'SEDANG',
        ':note' => $note !== '' ? $note : null,
        ':by' => current_user()['id'] ?? null, ':at' => now(),
    ]);

    return (int) db_value(
        "SELECT id FROM marketplace_product_maps
          WHERE channel = :ch AND product_key = :p AND variant_key = :v",
        [':ch' => $channel, ':p' => $productKey, ':v' => $variantKey]
    );
}

/** Setujui / tolak pemetaan (hanya OWNER/ADMIN — diperiksa pemanggil). */
function marketplace_product_map_decide(int $id, string $decision, ?int $skuId = null, string $note = ''): void
{
    // Satu jalur untuk semua keputusan agar riwayat (v17) selalu tercatat.
    marketplace_product_map_set_status($id, strtoupper($decision), $skuId, $note);
}

/** Daftar pemetaan (opsional per channel/status). */
function marketplace_product_maps(?string $channel = null, ?string $status = null): array
{
    $sql = "SELECT m.*, s.code AS sku_code, p.name AS product_name, v.color, v.size
              FROM marketplace_product_maps m
              LEFT JOIN skus s ON s.id = m.sku_id
              LEFT JOIN products p ON p.id = s.product_id
              LEFT JOIN product_variants v ON v.id = s.variant_id";
    $where = [];
    $params = [];
    if ($channel !== null && marketplace_channel_valid($channel)) {
        $where[] = 'm.channel = :ch';
        $params[':ch'] = $channel;
    }
    if ($status !== null) {
        $where[] = 'm.status = :st';
        $params[':st'] = strtoupper($status);
    }
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= " ORDER BY (m.status = 'PROPOSED') DESC, m.product_key, m.variant_key";

    return db_all($sql, $params);
}

// --- C. TERAPKAN KOREKSI (Tahap C, staging) -------------------------------

/**
 * Terapkan koreksi data pesanan — SATU transaksi, dengan guard di dalamnya.
 *
 * Keamanan (semua diperiksa di dalam transaksi tulis):
 *  · fitur harus aktif; status pesanan harus DRAFT/CONFIRMED/PROCESSING
 *  · tidak boleh ada stock_ledger untuk pesanan itu
 *  · tidak boleh ada snapshot HPP untuk baris itu
 *  · koreksi QTY ditolak bila paid_minor > 0
 *  · SKU tujuan tidak boleh bentrok (UNIQUE order_id, sku_id)
 *  · TIDAK menulis stock_ledger / payments / finance_transactions
 *  · data asli marketplace (raw_json, harga, tanggal, nomor) tidak disentuh
 *
 * @return array{id:int,field:string,before:mixed,after:mixed,impact:array}
 */
function marketplace_correction_apply(int $orderId, int $itemId, string $field, array $changes, string $reason): array
{
    marketplace_correction_require_enabled();

    $reason = trim($reason);
    if (mb_strlen($reason) < 5) {
        throw new MarketplaceException('Alasan koreksi wajib diisi (minimal 5 karakter).');
    }
    if (mb_strlen($reason) > 200) {
        throw new MarketplaceException('Alasan koreksi maksimal 200 karakter.');
    }

    $field = strtoupper($field);
    if (!in_array($field, ['SKU', 'QTY'], true)) {
        throw new MarketplaceException('Kolom koreksi hanya SKU atau QTY.');
    }

    $actor = current_user();

    return db_transaction(function (PDO $pdo) use ($orderId, $itemId, $field, $changes, $reason, $actor): array {
        // --- guard di DALAM transaksi (write lock sudah diambil) ----------
        $stmt = $pdo->prepare('SELECT * FROM sales_orders WHERE id = :id');
        $stmt->execute([':id' => $orderId]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$order) {
            throw new MarketplaceException('Pesanan tidak ditemukan.');
        }

        $stmt = $pdo->prepare('SELECT * FROM sales_order_items WHERE id = :id AND order_id = :o');
        $stmt->execute([':id' => $itemId, ':o' => $orderId]);
        $item = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$item) {
            throw new MarketplaceException('Baris pesanan tidak ditemukan pada pesanan ini.');
        }

        $guard = marketplace_correction_guard($order, $item, $field, $changes);
        if ($guard['result'] !== 'SAFE') {
            throw new MarketplaceException('Koreksi ditolak: ' . implode(' ', array_slice($guard['reasons'], 0, 3)));
        }
        if (marketplace_correction_has_stock_movement($orderId)) {
            throw new MarketplaceException('Pesanan ini sudah mengeluarkan stok — koreksi dibatalkan.');
        }
        if (marketplace_correction_has_hpp_snapshot($itemId)) {
            throw new MarketplaceException('Baris ini sudah punya snapshot HPP — koreksi dibatalkan.');
        }
        if ($field === 'QTY' && (int) $order['paid_minor'] > 0) {
            throw new MarketplaceException('Pesanan sudah menerima pembayaran — koreksi jumlah ditolak.');
        }

        $impact = marketplace_correction_impact($order, $item, $field, $changes);

        // --- terapkan -----------------------------------------------------
        if ($field === 'SKU') {
            $newSku = (int) ($changes['sku_id'] ?? 0);
            if ($newSku <= 0) {
                throw new MarketplaceException('SKU tujuan wajib dipilih.');
            }
            if ((int) $newSku === (int) $item['sku_id']) {
                throw new MarketplaceException('SKU tujuan sama dengan SKU sekarang.');
            }
            $exists = $pdo->prepare("SELECT id FROM skus WHERE id = :id AND status = 'ACTIVE'");
            $exists->execute([':id' => $newSku]);
            if (!$exists->fetchColumn()) {
                throw new MarketplaceException('SKU tujuan tidak ditemukan / tidak aktif.');
            }

            // Grant: satu-satunya jalan menembus penguncian (dihapus lagi setelah UPDATE).
            $pdo->prepare("INSERT INTO marketplace_correction_grants
                    (order_item_id, field, new_sku_id, created_at)
                 VALUES (:i, 'SKU', :s, :at)
                 ON CONFLICT(order_item_id) DO UPDATE SET field='SKU', new_sku_id=excluded.new_sku_id")
                ->execute([':i' => $itemId, ':s' => $newSku, ':at' => now()]);

            $upd = $pdo->prepare(
                'UPDATE sales_order_items SET sku_id = :s WHERE id = :id AND sku_id = :old'
            );
            $upd->execute([':s' => $newSku, ':id' => $itemId, ':old' => (int) $item['sku_id']]);
            if ($upd->rowCount() !== 1) {
                throw new MarketplaceException('Baris sudah berubah. Muat ulang halaman.');
            }

            $before = (string) db_value('SELECT code FROM skus WHERE id = :id', [':id' => (int) $item['sku_id']]);
            $after = (string) db_value('SELECT code FROM skus WHERE id = :id', [':id' => $newSku]);
            $valueBefore = $before;
            $valueAfter = $after;
            $qtyBefore = null;
            $qtyAfter = null;
        } else {
            $newQty = (int) ($changes['qty'] ?? 0);
            if ($newQty <= 0) {
                throw new MarketplaceException('Jumlah harus lebih besar dari 0.');
            }
            if ($newQty === (int) $item['qty']) {
                throw new MarketplaceException('Jumlah baru sama dengan jumlah sekarang.');
            }

            // line_total WAJIB dihitung ulang dalam UPDATE yang sama (CHECK database).
            $oldQty = (int) $item['qty'];
            $unit = $oldQty > 0
                ? ((int) $item['line_total_minor'] + (int) $item['discount_minor']) / $oldQty
                : (int) $item['price_minor'];
            $newLine = (int) round($newQty * $unit) - (int) $item['discount_minor'];
            if ($newLine < 0) {
                throw new MarketplaceException('Diskon baris melebihi nilai baru — koreksi ditolak.');
            }

            $pdo->prepare("INSERT INTO marketplace_correction_grants
                    (order_item_id, field, new_qty, created_at)
                 VALUES (:i, 'QTY', :q, :at)
                 ON CONFLICT(order_item_id) DO UPDATE SET field='QTY', new_qty=excluded.new_qty")
                ->execute([':i' => $itemId, ':q' => $newQty, ':at' => now()]);

            $upd = $pdo->prepare(
                'UPDATE sales_order_items SET qty = :q, line_total_minor = :l WHERE id = :id AND qty = :old'
            );
            $upd->execute([':q' => $newQty, ':l' => $newLine, ':id' => $itemId, ':old' => $oldQty]);
            if ($upd->rowCount() !== 1) {
                throw new MarketplaceException('Baris sudah berubah. Muat ulang halaman.');
            }

            $valueBefore = (string) $oldQty;
            $valueAfter = (string) $newQty;
            $qtyBefore = $oldQty;
            $qtyAfter = $newQty;

            // Total pesanan dihitung ulang oleh fungsi yang SUDAH ADA (tidak duplikat).
            // Grant total dibutuhkan karena header pesanan terkunci setelah DRAFT.
            $expect = $pdo->prepare(
                "SELECT COALESCE(SUM(line_total_minor),0) AS sub FROM sales_order_items WHERE order_id = :o"
            );
            $expect->execute([':o' => $orderId]);
            $newSubtotal = (int) $expect->fetchColumn();
            $newTotal = $newSubtotal - (int) $order['discount_minor']
                + (int) $order['shipping_minor'] + (int) $order['other_minor'];
            if ($newTotal < 0) {
                throw new MarketplaceException('Total pesanan menjadi negatif — koreksi ditolak.');
            }
            $pdo->prepare("INSERT INTO marketplace_order_total_grants
                    (order_id, subtotal_minor, total_minor, created_at)
                 VALUES (:o, :s, :t, :at)
                 ON CONFLICT(order_id) DO UPDATE SET subtotal_minor=excluded.subtotal_minor,
                    total_minor=excluded.total_minor")
                ->execute([':o' => $orderId, ':s' => $newSubtotal, ':t' => $newTotal, ':at' => now()]);

            sales_recalc_totals($pdo, $orderId);

            $pdo->prepare('DELETE FROM marketplace_order_total_grants WHERE order_id = :o')
                ->execute([':o' => $orderId]);
        }

        // UPDATE selesai → grant dicabut kembali (penguncian aktif lagi).
        $pdo->prepare('DELETE FROM marketplace_correction_grants WHERE order_item_id = :i')
            ->execute([':i' => $itemId]);

        // --- catat riwayat (append-only) ----------------------------------
        $pdo->prepare(
            "INSERT INTO marketplace_order_corrections
                (sales_order_id, sales_order_item_id, field, value_before, value_after,
                 qty_before, qty_after, source, reason, status, impact_json, guard_result,
                 created_by, created_by_name, created_at)
             VALUES (:o, :i, :f, :vb, :va, :qb, :qa, 'MANUAL', :reason, 'APPLIED', :impact, 'SAFE',
                     :by, :byName, :at)"
        )->execute([
            ':o' => $orderId, ':i' => $itemId, ':f' => $field,
            ':vb' => $valueBefore, ':va' => $valueAfter,
            ':qb' => $qtyBefore, ':qa' => $qtyAfter,
            ':reason' => $reason,
            ':impact' => json_encode($impact, JSON_UNESCAPED_UNICODE),
            ':by' => $actor['id'] ?? null, ':byName' => $actor['name'] ?? 'system',
            ':at' => now(),
        ]);
        $corrId = (int) $pdo->lastInsertId();

        return ['id' => $corrId, 'field' => $field,
            'before' => $valueBefore, 'after' => $valueAfter, 'impact' => $impact];
    });
}

/** Hak akses koreksi: hanya OWNER & ADMIN (keputusan pemilik, Tahap C). */
function marketplace_correction_can_write(?array $user = null): bool
{
    $user = $user ?? current_user();
    if (!$user) {
        return false;
    }
    $roles = array_map('strtoupper', (array) ($user['roles'] ?? []));
    if (!array_intersect($roles, ['OWNER', 'ADMIN'])) {
        return false;
    }

    return can('sales.offline', 'EDIT') || can('sales.offline', 'CREATE');
}

/** Pratinjau koreksi tanpa menulis (dipakai form sebelum simpan). */
function marketplace_correction_preview(int $orderId, int $itemId, string $field, array $changes): array
{
    $plan = marketplace_correction_plan($orderId, $itemId, $field, $changes);
    $plan['can_write'] = marketplace_correction_can_write();

    return $plan;
}

/** Opsi SKU untuk form pemetaan (semua SKU aktif). */
function marketplace_sku_options_for_mapping(): array
{
    return db_all(
        "SELECT s.id, s.code, p.name AS product_name, v.color, v.size
           FROM skus s
           JOIN products p ON p.id = s.product_id
           JOIN product_variants v ON v.id = s.variant_id
          WHERE s.status = 'ACTIVE'
          ORDER BY p.name COLLATE NOCASE, v.size, v.color"
    );
}

// ===========================================================================
// PUSAT PEMETAAN SKU (v17) — status aktif/nonaktif + riwayat + deteksi gap
// ===========================================================================

/** Catat satu perubahan pemetaan ke riwayat (append-only). */
function marketplace_mapping_history_add(string $channel, string $targetKind, int $targetId,
    ?string $identity, ?string $oldStatus, ?string $newStatus, ?int $oldSkuId, ?int $newSkuId,
    string $reason): int
{
    $actor = current_user();
    db()->prepare(
        "INSERT INTO marketplace_mapping_history
            (channel, target_kind, target_id, identity, old_status, new_status,
             old_sku_id, new_sku_id, reason, actor_id, actor_name, created_at)
         VALUES (:ch, :kind, :tid, :ident, :old, :new, :osku, :nsku, :reason, :aid, :aname, :at)"
    )->execute([
        ':ch' => $channel, ':kind' => $targetKind, ':tid' => $targetId, ':ident' => $identity,
        ':old' => $oldStatus, ':new' => $newStatus,
        ':osku' => $oldSkuId, ':nsku' => $newSkuId,
        ':reason' => trim($reason) !== '' ? trim($reason) : '-',
        ':aid' => $actor['id'] ?? null, ':aname' => $actor['name'] ?? 'system',
        ':at' => now(),
    ]);

    return (int) db()->lastInsertId();
}

/** Riwayat pemetaan (terbaru dulu). */
function marketplace_mapping_history_list(?string $channel = null, int $limit = 50): array
{
    $sql = "SELECT h.*, os.code AS old_sku_code, ns.code AS new_sku_code
              FROM marketplace_mapping_history h
              LEFT JOIN skus os ON os.id = h.old_sku_id
              LEFT JOIN skus ns ON ns.id = h.new_sku_id";
    $params = [];
    if ($channel !== null && marketplace_channel_valid($channel)) {
        $sql .= ' WHERE h.channel = :ch';
        $params[':ch'] = $channel;
    }
    $sql .= ' ORDER BY h.created_at DESC, h.id DESC LIMIT ' . max(1, min(500, $limit));

    return db_all($sql, $params);
}

/**
 * Aktifkan / nonaktifkan pemetaan berbasis SKU marketplace.
 * Nonaktif = berhenti dipakai resolusi, TANPA menghapus baris.
 */
function marketplace_sku_map_set_status(int $id, string $status, string $reason = ''): void
{
    $status = strtoupper(trim($status));
    if (!in_array($status, ['ACTIVE', 'INACTIVE'], true)) {
        throw new MarketplaceException('Status pemetaan harus ACTIVE atau INACTIVE.');
    }
    $row = db_one('SELECT * FROM marketplace_sku_maps WHERE id = :id', [':id' => $id]);
    if (!$row) {
        throw new MarketplaceException('Pemetaan SKU tidak ditemukan.');
    }
    $old = (string) ($row['status'] ?? 'ACTIVE');
    if ($old === $status) {
        throw new MarketplaceException('Status pemetaan sudah ' . $status . '.');
    }
    if ($status === 'ACTIVE') {
        $sku = db_one('SELECT code, status FROM skus WHERE id = :id', [':id' => (int) $row['sku_id']]);
        if (!$sku || (string) $sku['status'] !== 'ACTIVE') {
            throw new MarketplaceException('SKU tujuan tidak aktif — aktifkan SKU dulu.');
        }
    }

    $actor = current_user();
    db_transaction(function (PDO $pdo) use ($id, $status, $row, $reason, $actor): void {
        $pdo->prepare('UPDATE marketplace_sku_maps SET status = :s, updated_at = :at, updated_by = :by WHERE id = :id')
            ->execute([':s' => $status, ':at' => now(), ':by' => $actor['id'] ?? null, ':id' => $id]);
    });

    marketplace_mapping_history_add((string) $row['channel'], 'SKU_MAP', $id,
        (string) $row['marketplace_sku'], (string) ($row['status'] ?? 'ACTIVE'), $status,
        (int) $row['sku_id'], (int) $row['sku_id'],
        $reason !== '' ? $reason : ($status === 'ACTIVE' ? 'Diaktifkan' : 'Dinonaktifkan'));

    audit_log('MARKETPLACE_MAPPING_STATUS', 'sales.' . ($row['channel'] === 'SHOPEE' ? 'shopee' : 'tiktok'),
        (string) $id, 'Pemetaan SKU "' . $row['marketplace_sku'] . '" → ' . $status
        . ($reason !== '' ? ' · alasan: ' . $reason : ''));
}

/**
 * Aktifkan / nonaktifkan / setujui pemetaan produk+variansi.
 * Status: PROPOSED (menunggu), APPROVED (aktif), REJECTED (ditolak), INACTIVE (nonaktif).
 */
function marketplace_product_map_set_status(int $id, string $status, ?int $skuId = null, string $reason = ''): void
{
    $status = strtoupper(trim($status));
    if (!in_array($status, ['PROPOSED', 'APPROVED', 'REJECTED', 'INACTIVE'], true)) {
        throw new MarketplaceException('Status pemetaan tidak dikenal.');
    }
    $row = db_one('SELECT * FROM marketplace_product_maps WHERE id = :id', [':id' => $id]);
    if (!$row) {
        throw new MarketplaceException('Pemetaan tidak ditemukan.');
    }
    $old = (string) $row['status'];
    $finalSku = $skuId !== null && $skuId > 0 ? $skuId : ($row['sku_id'] !== null ? (int) $row['sku_id'] : null);

    if ($status === 'APPROVED') {
        if ($finalSku === null) {
            throw new MarketplaceException('Pemetaan tidak bisa diaktifkan tanpa SKU tujuan.');
        }
        $sku = db_one('SELECT code, status FROM skus WHERE id = :id', [':id' => $finalSku]);
        if (!$sku) { throw new MarketplaceException('SKU tujuan tidak ditemukan.'); }
        if ((string) $sku['status'] !== 'ACTIVE') {
            throw new MarketplaceException('SKU "' . $sku['code'] . '" tidak aktif.');
        }
    }
    if ($old === $status && ($skuId === null || $skuId === (int) $row['sku_id'])) {
        throw new MarketplaceException('Status pemetaan sudah ' . $status . '.');
    }

    $actor = current_user();
    db()->prepare(
        "UPDATE marketplace_product_maps
            SET status = :st, sku_id = :sku, note = :note,
                decided_by = :by, decided_by_name = :byName, decided_at = :at
          WHERE id = :id"
    )->execute([
        ':st' => $status, ':sku' => $finalSku,
        ':note' => $reason !== '' ? mb_substr($reason, 0, 200) : $row['note'],
        ':by' => $actor['id'] ?? null, ':byName' => $actor['name'] ?? 'system',
        ':at' => now(), ':id' => $id,
    ]);

    marketplace_mapping_history_add((string) $row['channel'], 'PRODUCT_MAP', $id,
        (string) $row['product_label'] . ' / ' . $row['variant_label'],
        $old, $status, $row['sku_id'] !== null ? (int) $row['sku_id'] : null, $finalSku,
        $reason !== '' ? $reason : $status);
}

/**
 * Daftar pemetaan GABUNGAN (Shopee + TikTok) untuk pusat pemetaan.
 * @return array<int,array{kind:string,id:int,channel:string,identity:string,detail:string,
 *                         sku_code:string,status:string,note:string,updated_at:string}>
 */
function marketplace_mapping_unified(?string $channel = null, ?string $status = null): array
{
    $out = [];

    // 1) Pemetaan berbasis SKU marketplace
    $sql = "SELECT m.*, s.code AS sku_code, p.name AS product_name, v.color, v.size
              FROM marketplace_sku_maps m
              JOIN skus s ON s.id = m.sku_id
              JOIN products p ON p.id = s.product_id
              JOIN product_variants v ON v.id = s.variant_id";
    $where = [];
    $params = [];
    if ($channel !== null && marketplace_channel_valid($channel)) { $where[] = 'm.channel = :ch'; $params[':ch'] = $channel; }
    if ($status !== null && in_array(strtoupper($status), ['ACTIVE', 'INACTIVE'], true)) {
        $where[] = 'COALESCE(m.status, \'ACTIVE\') = :st';
        $params[':st'] = strtoupper($status);
    }
    if ($where) { $sql .= ' WHERE ' . implode(' AND ', $where); }
    foreach (db_all($sql, $params) as $r) {
        $out[] = [
            'kind' => 'SKU_MAP', 'id' => (int) $r['id'], 'channel' => (string) $r['channel'],
            'identity' => (string) $r['marketplace_sku'],
            'detail' => 'SKU marketplace',
            'sku_code' => (string) $r['sku_code'],
            'sku_detail' => (string) $r['product_name'] . ' / ' . $r['color'] . ' / ' . $r['size'],
            'status' => (string) ($r['status'] ?? 'ACTIVE'),
            'note' => (string) ($r['note'] ?? ''),
            'updated_at' => (string) ($r['updated_at'] ?? $r['created_at']),
        ];
    }

    // 2) Pemetaan berbasis produk + variasi
    $sql = "SELECT m.*, s.code AS sku_code, p.name AS product_name, v.color, v.size
              FROM marketplace_product_maps m
              LEFT JOIN skus s ON s.id = m.sku_id
              LEFT JOIN products p ON p.id = s.product_id
              LEFT JOIN product_variants v ON v.id = s.variant_id";
    $where = [];
    $params = [];
    if ($channel !== null && marketplace_channel_valid($channel)) { $where[] = 'm.channel = :ch'; $params[':ch'] = $channel; }
    if ($status !== null) { $where[] = 'm.status = :st'; $params[':st'] = strtoupper($status); }
    if ($where) { $sql .= ' WHERE ' . implode(' AND ', $where); }
    foreach (db_all($sql, $params) as $r) {
        $out[] = [
            'kind' => 'PRODUCT_MAP', 'id' => (int) $r['id'], 'channel' => (string) $r['channel'],
            'identity' => (string) ($r['product_label'] ?? $r['product_key']) . ' / '
                . (string) ($r['variant_label'] ?? $r['variant_key']),
            'detail' => 'Produk + variasi',
            'sku_code' => (string) ($r['sku_code'] ?? ''),
            'sku_detail' => $r['sku_code'] !== null
                ? (string) $r['product_name'] . ' / ' . $r['color'] . ' / ' . $r['size'] : '— belum dipilih —',
            'status' => (string) $r['status'],
            'note' => (string) ($r['note'] ?? ''),
            'updated_at' => (string) ($r['decided_at'] ?? $r['created_at']),
        ];
    }

    usort($out, static function (array $a, array $b): int {
        $rank = ['PROPOSED' => 0, 'APPROVED' => 1, 'INACTIVE' => 2, 'REJECTED' => 3, 'ACTIVE' => 1];
        $ra = $rank[$a['status']] ?? 9;
        $rb = $rank[$b['status']] ?? 9;
        return $ra <=> $rb ?: strcmp($a['identity'], $b['identity']);
    });

    return $out;
}

/**
 * Produk + variasi yang BELUM dikenali pada batch impor (termasuk saat SKU kosong).
 * Inilah daftar yang harus terlihat pemilik di Pusat Pemetaan.
 */
function marketplace_unmapped_product_variants(?string $channel = null): array
{
    $sql = "SELECT b.channel, r.product_name, r.variant_name,
                   COUNT(*) AS occurrences,
                   COUNT(DISTINCT r.external_order_id) AS orders,
                   MAX(r.created_at) AS last_seen
              FROM marketplace_import_rows r
              JOIN marketplace_import_batches b ON b.id = r.batch_id
             WHERE b.kind = 'ORDER' AND r.match_status = 'NEED_MAPPING'
               AND TRIM(COALESCE(r.product_name, '')) <> ''";
    $params = [];
    if ($channel !== null && marketplace_channel_valid($channel)) {
        $sql .= ' AND b.channel = :ch';
        $params[':ch'] = $channel;
    }
    $sql .= ' GROUP BY b.channel, r.product_name, r.variant_name
              ORDER BY occurrences DESC, r.product_name COLLATE NOCASE';

    // v19: baris NEED_MAPPING lama yang SUDAH bisa dipetakan dengan pemetaan
    // produk+variansi aktif TIDAK ditampilkan lagi sebagai "belum dikenali".
    $rows = db_all($sql, $params);
    $out = [];
    foreach ($rows as $r) {
        $sample = ['marketplace_sku' => '', 'product_name' => (string) $r['product_name'],
            'variant_name' => (string) $r['variant_name']];
        if (marketplace_resolve_row_sku((string) $r['channel'], $sample) !== null) { continue; }
        $out[] = $r;
    }

    return $out;
}

/** Opsi produk (master) untuk pemilihan bertingkat. */
function marketplace_product_options(): array
{
    return db_all("SELECT id, code, name FROM products WHERE status = 'ACTIVE' ORDER BY name COLLATE NOCASE");
}

/** Varian + SKU milik satu produk (untuk pemilihan bertingkat). */
function marketplace_variant_options(int $productId): array
{
    return db_all(
        "SELECT s.id AS sku_id, s.code AS sku_code, s.status AS sku_status,
                v.id AS variant_id, v.color, v.size,
                (SELECT COUNT(*) FROM marketplace_sku_maps m WHERE m.sku_id = s.id) AS mapped_sku,
                (SELECT COUNT(*) FROM marketplace_product_maps pm WHERE pm.sku_id = s.id) AS mapped_pm
           FROM skus s
           JOIN product_variants v ON v.id = s.variant_id
          WHERE s.product_id = :p
          ORDER BY v.size, v.color",
        [':p' => $productId]
    );
}

// ---------------------------------------------------------------------------
// IMPOR PENJUALAN HISTORIS (v18)
//
// Latar: impor pesanan marketplace menetapkan semua pesanan PROCESSING dengan
// sumber stok yang dipilih operator. Pesanan historis (status Shopee "Selesai")
// tidak boleh diposting lewat tombol Pengiriman biasa — tanggal kirim/selesai
// dan tanggal ledger HARUS tanggal peristiwa asli Shopee.
//
// Prinsip yang dipegang fungsi di bawah ini:
//  · TIDAK menebak lokasi sumber stok (wajib dipilih operator).
//  · TIDAK mengarang HPP (snapshot memakai tanggal peristiwa; tanpa entri HPP
//    yang berlaku, hpp_available = 0 — laporan tetap "belum final").
//  · TIDAK menulis payments / finance_transactions / stock_transfers.
//  · Memakai jalur FIFO penjualan yang sama (`sales_ship_order_in` +
//    `stock_consume_fifo_in`) — tidak ada ledger kedua.
//  · Atribusi batch = REKONSTRUKSI FIFO (lapisan tertua yang tersedia saat ini);
//    produksi baru tercatat Nov–Des 2026. Dicatat di note ledger & audit.
//  · ALL-OR-NOTHING: satu pesanan gagal → seluruh transaksi di-rollback.
//  · Idempoten: pesanan yang sudah diserahkan / sudah punya ledger ditolak.
// ---------------------------------------------------------------------------

/** Hanya OWNER/ADMIN (punya izin tulis penjualan/marketplace) yang boleh posting historis. */
function marketplace_historical_can_write(?array $user = null): bool
{
    $user = $user ?? current_user();
    if (!$user) {
        return false;
    }
    $roles = array_map('strtoupper', (array) ($user['roles'] ?? []));
    if (!array_intersect($roles, ['OWNER', 'ADMIN'])) {
        return false;
    }

    return can('sales.offline', 'EDIT', $user)
        || can('sales.offline', 'CREATE', $user)
        || can('sales.shopee', 'CREATE', $user)
        || can('sales.tiktok', 'CREATE', $user);
}

/**
 * Daftar pesanan pada batch impor historis yang memenuhi syarat posting +
 * daftar yang dilewati beserta alasannya. READ-ONLY.
 *
 * @param array<int,int|string>|null $onlyIds null = semua pesanan di batch
 * @return array{orders:array<int,array>,skipped:array<int,array>}
 */
function marketplace_historical_candidates(int $batchId, ?array $onlyIds = null): array
{
    $batch = marketplace_batch_find($batchId);
    if (!$batch) {
        throw new MarketplaceException('Batch impor tidak ditemukan.');
    }
    if ((string) $batch['kind'] !== 'ORDER') {
        throw new MarketplaceException('Batch ini bukan impor pesanan.');
    }
    if ((string) ($batch['import_mode'] ?? 'LIVE') !== 'HISTORICAL') {
        throw new MarketplaceException('Batch ini bukan impor historis — posting historis tidak diizinkan.');
    }

    $channel = (string) $batch['channel'];
    $rows = db_all(
        "SELECT * FROM marketplace_import_rows
          WHERE batch_id = :b AND sales_order_id IS NOT NULL
          ORDER BY row_no, id",
        [':b' => $batchId]
    );

    $byOrder = [];
    foreach ($rows as $row) {
        $byOrder[(int) $row['sales_order_id']][] = $row;
    }

    $wanted = null;
    if ($onlyIds !== null) {
        $wanted = [];
        foreach ($onlyIds as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $wanted[$id] = $id;
            }
        }
    }

    $orders = [];
    $skipped = [];

    foreach ($byOrder as $orderId => $orderRows) {
        if ($wanted !== null && !isset($wanted[$orderId])) {
            continue;
        }
        $order = sales_order_find($orderId);
        $number = (string) ($order['number'] ?? ('#' . $orderId));
        $reason = '';

        if (!$order) {
            $reason = 'Pesanan tidak ditemukan';
        } elseif ((string) $order['channel'] !== $channel) {
            $reason = 'Channel pesanan tidak sesuai batch';
        } elseif ($order['shipped_at'] !== null) {
            $reason = 'Sudah diserahkan — tidak boleh keluar stok dua kali';
        } elseif ((string) $order['status'] !== 'PROCESSING') {
            $reason = 'Status ' . sales_status_label((string) $order['status']) . ' — bukan Diproses';
        } elseif (!sales_source_location_editable($order)) {
            $reason = 'Sudah ada pergerakan stok — dilewati';
        } elseif (!isset(stock_locations()[(string) $order['source_location']])) {
            $reason = 'Lokasi sumber stok tidak dikenal';
        }

        $ship = null;
        $complete = null;
        $returned = 0;
        $statuses = [];
        foreach ($orderRows as $row) {
            $statuses[(string) $row['mapped_status']] = true;
            $returned += (int) ($row['returned_qty'] ?? 0);
            if ($ship === null && !empty($row['ship_date'])) {
                $ship = (string) $row['ship_date'];
            }
            if ($complete === null && !empty($row['complete_date'])) {
                $complete = (string) $row['complete_date'];
            }
        }
        if ($reason === '') {
            if ($returned > 0) {
                $reason = 'Ada retur disetujui di Shopee — tangani lewat Retur & Refund';
            } elseif (isset($statuses['CANCELLED'])) {
                $reason = 'Dibatalkan di marketplace';
            } elseif (!isset($statuses['COMPLETED']) || count($statuses) > 1) {
                $reason = 'Status Shopee bukan Selesai';
            } elseif ($ship === null || $complete === null) {
                $reason = 'Tanggal kirim/selesai Shopee tidak tersedia di file';
            } else {
                $shipDate = substr($ship, 0, 10);
                $completeDate = substr($complete, 0, 10);
                $orderDate = substr((string) $order['order_date'], 0, 10);
                if ($shipDate < $orderDate) {
                    $reason = 'Tanggal kirim sebelum tanggal pesanan';
                } elseif ($completeDate < $shipDate) {
                    $reason = 'Tanggal selesai sebelum tanggal kirim';
                } elseif ($completeDate > hpp_today()) {
                    $reason = 'Tanggal selesai di masa depan';
                }
            }
        }

        if ($reason !== '') {
            $skipped[] = ['id' => $orderId, 'number' => $number, 'reason' => $reason];
            continue;
        }

        $items = sales_order_items($orderId);
        if (!$items) {
            $skipped[] = ['id' => $orderId, 'number' => $number, 'reason' => 'Pesanan tanpa produk'];
            continue;
        }

        $orders[] = [
            'id' => $orderId,
            'number' => $number,
            'external_order_id' => (string) ($order['external_order_id'] ?? ''),
            'location' => (string) $order['source_location'],
            'ship_date' => $ship,
            'complete_date' => $complete,
            'qty' => (int) $order['qty_total'],
            'items' => array_map(static fn(array $it): array => [
                'sku_id' => (int) $it['sku_id'],
                'sku' => (string) $it['sku_code'],
                'product' => (string) $it['product_name'],
                'size' => (string) $it['size'],
                'qty' => (int) $it['qty'],
            ], $items),
        ];
    }

    // Urut kronologis (tanggal kirim terlama lebih dulu) — FIFO konsisten.
    usort($orders, static function (array $a, array $b): int {
        $c = strcmp($a['ship_date'], $b['ship_date']);

        return $c !== 0 ? $c : ($a['id'] <=> $b['id']);
    });

    return ['orders' => $orders, 'skipped' => $skipped];
}

/**
 * Pratinjau posting historis — READ-ONLY, tidak menulis apa pun.
 *
 * @param array<int,int|string>|null $orderIds null = semua pesanan memenuhi syarat di batch
 * @return array{orders:array<int,array>,skipped:array<int,array>,skus:array<int,array>,
 *               total_orders:int,total_qty:int,enough:bool,can_apply:bool,reason:string,
 *               short:array<int,string>}
 */
function marketplace_historical_preview(int $batchId, ?array $orderIds = null): array
{
    $cand = marketplace_historical_candidates($batchId, $orderIds);
    $orders = $cand['orders'];
    $skipped = $cand['skipped'];

    $need = [];
    foreach ($orders as $o) {
        foreach ($o['items'] as $it) {
            $key = $it['sku_id'] . '|' . $o['location'];
            if (!isset($need[$key])) {
                $need[$key] = ['sku_id' => $it['sku_id'], 'sku' => $it['sku'],
                    'product' => $it['product'], 'size' => $it['size'],
                    'location' => $o['location'], 'qty' => 0];
            }
            $need[$key]['qty'] += $it['qty'];
        }
    }

    $skus = [];
    $short = [];
    foreach ($need as $row) {
        $available = stock_balance($row['sku_id'], $row['location']);
        $plan = stock_plan_fifo($row['sku_id'], $row['qty'], $row['location']);
        $row['available'] = $available;
        $row['enough'] = $available >= $row['qty'];
        $row['fifo'] = $plan['taken'];
        if (!$row['enough']) {
            $short[] = $row['sku'] . ' @ ' . stock_location_label($row['location'])
                . ' (butuh ' . $row['qty'] . ', tersedia ' . $available . ')';
        }
        $skus[] = $row;
    }
    usort($skus, static function (array $a, array $b): int {
        $c = strcmp($a['sku'], $b['sku']);

        return $c !== 0 ? $c : strcmp($a['location'], $b['location']);
    });

    $totalQty = (int) array_sum(array_column($skus, 'qty'));
    $enough = $orders !== [] && $short === [];

    $reason = '';
    if ($orders === []) {
        $reason = 'Tidak ada pesanan yang memenuhi syarat posting historis.';
    } elseif (!$enough) {
        $reason = 'Stok lokasi tujuan tidak cukup: ' . implode('; ', $short)
            . '. Tidak ada pesanan yang diubah.';
    }

    return [
        'orders' => $orders,
        'skipped' => $skipped,
        'skus' => $skus,
        'total_orders' => count($orders),
        'total_qty' => $totalQty,
        'enough' => $enough,
        'can_apply' => $orders !== [] && $enough,
        'reason' => $reason,
        'short' => $short,
    ];
}

/**
 * Terapkan posting penjualan historis — SATU transaksi untuk semua pesanan terpilih.
 *
 * ALL-OR-NOTHING. Tanggal peristiwa asli Shopee dipakai untuk:
 *   shipped_at  ← Waktu Pengiriman Diatur
 *   completed_at ← Waktu Pesanan Selesai
 *   stock_ledger.created_at ← tanggal kirim (waktu peristiwa)
 *   acuan snapshot HPP ← tanggal kirim
 * Tidak menulis payments / finance_transactions / stock_transfers.
 *
 * @param array<int,int|string> $orderIds
 * @return array{orders:int,qty:int,numbers:array<int,string>,skus:array<int,array>}
 */
function marketplace_historical_post(int $batchId, array $orderIds, string $reason): array
{
    $reason = trim($reason);
    if (mb_strlen($reason) < 5) {
        throw new MarketplaceException('Alasan posting historis wajib diisi (minimal 5 karakter).');
    }
    if (mb_strlen($reason) > 200) {
        throw new MarketplaceException('Alasan posting historis maksimal 200 karakter.');
    }

    $ids = [];
    foreach ($orderIds as $id) {
        $id = (int) $id;
        if ($id > 0) {
            $ids[$id] = $id;
        }
    }
    if (!$ids) {
        throw new MarketplaceException('Pilih minimal satu pesanan untuk diposting.');
    }

    $batch = marketplace_batch_find($batchId);
    if (!$batch) {
        throw new MarketplaceException('Batch impor tidak ditemukan.');
    }
    $channel = (string) $batch['channel'];
    $batchNumber = (string) $batch['number'];

    $result = db_transaction(function (PDO $pdo) use (
        $batchId, $ids, $reason, $channel, $batchNumber
    ): array {
        // Pemeriksaan ulang DI DALAM transaksi (write-lock sudah diambil).
        $preview = marketplace_historical_preview($batchId, array_values($ids));

        if ($preview['orders'] === []) {
            $first = $preview['skipped'][0] ?? null;
            throw new MarketplaceException('Tidak ada pesanan yang bisa diposting'
                . ($first ? ' (' . $first['number'] . ': ' . $first['reason'] . ')' : '') . '.');
        }
        if (count($preview['orders']) !== count($ids)) {
            $ok = array_column($preview['orders'], 'id');
            $bad = [];
            foreach ($preview['skipped'] as $sk) {
                $bad[] = $sk['number'] . ' (' . $sk['reason'] . ')';
            }
            foreach (array_diff($ids, $ok) as $missingId) {
                if (!array_filter($preview['skipped'], static fn(array $s): bool => (int) $s['id'] === (int) $missingId)) {
                    $bad[] = '#' . $missingId;
                }
            }
            throw new MarketplaceException('Pesanan yang dipilih tidak memenuhi syarat: '
                . implode('; ', $bad) . '. Tidak ada pesanan yang diubah.');
        }
        if (!$preview['enough']) {
            throw new MarketplaceException($preview['reason']);
        }

        $posted = [];
        $totalQty = 0;
        $module = 'sales.' . ($channel === 'SHOPEE' ? 'shopee' : 'tiktok');
        $channelLabel = marketplace_channel_label($channel);

        foreach ($preview['orders'] as $o) {
            $orderId = (int) $o['id'];
            $shipAt = (string) $o['ship_date'];
            $completeAt = (string) $o['complete_date'];
            $recordedAt = now();

            // 1. Penyerahan barang: status SHIPPED + shipped_at peristiwa + FIFO
            //    (ledger bertanggal peristiwa) + snapshot HPP tanggal peristiwa.
            $ledgerNote = 'Penjualan historis ' . $o['number']
                . ' · ' . $channelLabel . ' ' . $o['external_order_id']
                . ' · kirim ' . $shipAt . ' · selesai ' . $completeAt
                . ' · dicatat ' . $recordedAt . ' · ' . $batchNumber
                . ' · batch = rekonstruksi FIFO · ' . $reason;
            sales_ship_order_in($pdo, $orderId, [
                'shipped_at' => $shipAt,
                'historical' => true,
                'ledger_note' => $ledgerNote,
            ]);

            // 2. Diterima → Selesai dengan tanggal selesai asli marketplace.
            sales_set_status($orderId, 'DELIVERED', ['at' => $completeAt]);
            sales_set_status($orderId, 'COMPLETED', ['at' => $completeAt]);

            // 3. Penanda historis + catatan jejak (note boleh berubah; identitas terkunci).
            db_exec(
                "UPDATE sales_orders
                    SET historical_flag = 1,
                        note = TRIM(COALESCE(note, '') || :suffix)
                  WHERE id = :id",
                [':suffix' => ' · Historis ' . $channelLabel . ' ' . $o['external_order_id']
                    . ' · kirim ' . substr($shipAt, 0, 16)
                    . ' · selesai ' . substr($completeAt, 0, 16)
                    . ' · batch rekonstruksi FIFO · ' . $reason,
                    ':id' => $orderId]
            );

            audit_log('SALES_ORDER_HISTORICAL_POSTED', $module, (string) $orderId,
                'Pesanan ' . $o['number'] . ' (' . $channelLabel . ' ' . $o['external_order_id']
                . ') diposting historis: ' . stock_location_label($o['location'])
                . ' · ' . $o['qty'] . ' pcs · kirim ' . $shipAt . ' · selesai ' . $completeAt
                . ' · alasan: ' . $reason
                . ' · atribusi batch = rekonstruksi FIFO lapisan tertua yang tersedia');

            $posted[] = ['id' => $orderId, 'number' => $o['number'], 'qty' => (int) $o['qty']];
            $totalQty += (int) $o['qty'];
        }

        audit_log('MARKETPLACE_HISTORICAL_BATCH_POSTED', $module, (string) $batchId,
            'Posting historis ' . $batchNumber . ': ' . count($posted) . ' pesanan · '
            . $totalQty . ' pcs · ledger bertanggal peristiwa · tanpa pembayaran/keuangan · alasan: ' . $reason);

        return [
            'orders' => count($posted),
            'qty' => $totalQty,
            'numbers' => array_column($posted, 'number'),
            'skus' => $preview['skus'],
        ];
    });

    return $result;
}

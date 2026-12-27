<?php
/**
 * Domain master produk (S2): Series → Produk → Varian → SKU.
 *
 * ATURAN YANG DITEGAKKAN
 *  - 1 varian = 1 SKU. SKU dibuat bersama variannya dalam SATU transaksi, dan database
 *    menegakkannya lewat unique index `idx_skus_one_per_variant`.
 *  - SKU wajib memakai varian milik produk yang sama (trigger database + cek aplikasi).
 *  - Kode series/produk/SKU unik. Kode SKU dibuat otomatis dari kode produk + warna + ukuran.
 *  - Master yang sudah dipakai TIDAK dihapus, hanya dinonaktifkan (trigger database).
 *  - Uang disimpan sebagai INTEGER minor unit (`price_minor`), format lewat fmt_minor().
 *  - Tidak ada stok, HPP, atau nilai turunan lain yang disimpan di master.
 */
declare(strict_types=1);

class ProductsException extends RuntimeException
{
}

/** Status master (ACTIVE/INACTIVE) — satu peta untuk semua tabel master. */
function product_statuses(): array
{
    return [
        'ACTIVE'   => ['label' => 'Aktif',     'tone' => 'ok'],
        'INACTIVE' => ['label' => 'Nonaktif',  'tone' => 'muted'],
    ];
}

function product_status_label(?string $status): string
{
    $map = product_statuses();

    return $map[(string) $status]['label'] ?? (string) $status;
}

function product_status_badge(?string $status): string
{
    $map  = product_statuses();
    $meta = $map[(string) $status] ?? ['label' => (string) $status, 'tone' => 'muted'];

    return badge($meta['label'], $meta['tone']);
}

/** Normalisasi kode master: huruf besar, hanya A-Z 0-9 - _ . */
function product_normalize_code(?string $value): string
{
    $value = strtoupper(trim((string) $value));
    $value = preg_replace('/[^A-Z0-9._-]+/', '-', $value) ?? '';
    $value = preg_replace('/-{2,}/', '-', $value) ?? '';

    return trim($value, '-_.');
}

/** Normalisasi teks identitas varian (warna/ukuran): huruf besar, spasi tunggal. */
function product_normalize_variant_text(?string $value): string
{
    $value = strtoupper(trim((string) $value));
    $value = preg_replace('/\s+/', ' ', $value) ?? '';

    return mb_substr($value, 0, 40);
}

/**
 * Parse nominal rupiah menjadi INTEGER minor unit (sen).
 *
 * Menerima format Indonesia & internasional:
 *   "199000"      → 19.900.000 minor (Rp 199.000)
 *   "199.000"     → 19.900.000 minor
 *   "199,000"     → 19.900.000 minor  (tiga digit di belakang = pemisah ribuan)
 *   "199000.00"   → 19.900.000 minor
 *   "199.000,50"  → 19.900.050 minor
 *   "Rp 1.500.000"→ 150.000.000 minor
 *
 * @return array{ok:bool,minor:int,error:?string}
 */
function money_minor_parse(?string $raw, bool $allowEmpty = true): array
{
    $text = (string) ($raw ?? '');
    $text = str_replace(["\xC2\xA0", ' ', "\t"], '', $text);
    $text = preg_replace('/^rp\.?/i', '', $text) ?? $text;

    if ($text === '') {
        return $allowEmpty
            ? ['ok' => true, 'minor' => 0, 'error' => null]
            : ['ok' => false, 'minor' => 0, 'error' => 'Nominal wajib diisi.'];
    }
    if (!preg_match('/^[0-9.,]+$/', $text)) {
        return ['ok' => false, 'minor' => 0, 'error' => 'Nominal hanya boleh berisi angka (contoh: 199000 atau 199.000).'];
    }

    $lastDot   = strrpos($text, '.');
    $lastComma = strrpos($text, ',');

    $decimalSep = null;
    if ($lastDot !== false && $lastComma !== false) {
        $decimalSep = $lastDot > $lastComma ? '.' : ',';
    } elseif ($lastDot !== false) {
        if (substr_count($text, '.') === 1 && strlen(substr($text, $lastDot + 1)) !== 3) {
            $decimalSep = '.';
        }
    } elseif ($lastComma !== false) {
        if (substr_count($text, ',') === 1 && strlen(substr($text, $lastComma + 1)) !== 3) {
            $decimalSep = ',';
        }
    }

    if ($decimalSep === null) {
        // Tanpa desimal: harus angka polos atau kelompok ribuan yang konsisten (1.500.000 / 1,500,000).
        if (!preg_match('/^[0-9]+$/', $text)
            && !preg_match('/^[0-9]{1,3}(([.,])[0-9]{3})(\2[0-9]{3})*$/', $text)) {
            return ['ok' => false, 'minor' => 0,
                'error' => 'Format nominal tidak konsisten (contoh benar: 199000 atau 199.000).'];
        }
        $digits = str_replace(['.', ','], '', $text);
        if ($digits === '' || !preg_match('/^[0-9]+$/', $digits)) {
            return ['ok' => false, 'minor' => 0, 'error' => 'Nominal tidak valid.'];
        }
        $minor = (int) $digits * 100;
    } else {
        $pos     = $decimalSep === '.' ? $lastDot : $lastComma;
        $intRaw  = substr($text, 0, $pos);
        $intPart = str_replace(['.', ','], '', $intRaw);
        $decPart = substr($text, $pos + 1);
        $intPart = $intPart === '' ? '0' : $intPart;

        if ($intRaw !== ''
            && !preg_match('/^[0-9]+$/', $intRaw)
            && !preg_match('/^[0-9]{1,3}(([.,])[0-9]{3})(\2[0-9]{3})*$/', $intRaw)) {
            return ['ok' => false, 'minor' => 0,
                'error' => 'Format nominal tidak konsisten (contoh benar: 199.000,00).'];
        }
        if (!preg_match('/^[0-9]+$/', $intPart) || !preg_match('/^[0-9]+$/', $decPart)) {
            return ['ok' => false, 'minor' => 0, 'error' => 'Nominal tidak valid.'];
        }
        if (strlen($decPart) > 2) {
            return ['ok' => false, 'minor' => 0, 'error' => 'Nominal maksimal 2 angka desimal.'];
        }
        $minor = (int) $intPart * 100 + (int) str_pad($decPart, 2, '0');
    }

    if ($minor > 1_000_000_000_000_00) {
        return ['ok' => false, 'minor' => 0, 'error' => 'Nominal terlalu besar.'];
    }

    return ['ok' => true, 'minor' => $minor, 'error' => null];
}

// --- Series --------------------------------------------------------------

function series_find(int $id): ?array
{
    return db_one("SELECT * FROM product_series WHERE id = :id", [':id' => $id]);
}

function series_by_code(string $code): ?array
{
    return db_one("SELECT * FROM product_series WHERE code = :code", [':code' => product_normalize_code($code)]);
}

/**
 * Validasi input series. Mengembalikan errors + data ternormalisasi.
 * @return array{errors:array<int,string>,data:array<string,mixed>}
 */
function series_validate(array $input, ?int $editId = null): array
{
    $errors = [];
    $data   = [
        'code'        => product_normalize_code($input['code'] ?? ''),
        'name'        => trim((string) ($input['name'] ?? '')),
        'description' => trim((string) ($input['description'] ?? '')),
        'status'      => strtoupper(trim((string) ($input['status'] ?? 'ACTIVE'))),
    ];

    if ($data['code'] === '') {
        $errors[] = 'Kode series wajib diisi (huruf/angka, contoh: SER-0001).';
    } elseif (mb_strlen($data['code']) > 32) {
        $errors[] = 'Kode series maksimal 32 karakter.';
    }
    if (mb_strlen($data['name']) < 2) {
        $errors[] = 'Nama series minimal 2 karakter.';
    } elseif (mb_strlen($data['name']) > 80) {
        $errors[] = 'Nama series maksimal 80 karakter.';
    }
    if (!array_key_exists($data['status'], product_statuses())) {
        $errors[] = 'Status series tidak dikenal.';
    }

    if ($data['code'] !== '') {
        $existing = series_by_code($data['code']);
        if ($existing && (int) $existing['id'] !== (int) ($editId ?? 0)) {
            $errors[] = 'Kode series "' . $data['code'] . '" sudah dipakai.';
        }
    }

    return ['errors' => $errors, 'data' => $data];
}

/** Simpan (buat/ubah) series. $editId null = baru. */
function series_save(array $input, ?int $editId = null, ?int $actorId = null): int
{
    $validated = series_validate($input, $editId);
    if ($validated['errors']) {
        throw new ProductsException(implode(' ', $validated['errors']));
    }
    $data = $validated['data'];

    if ($editId === null) {
        $id = db_transaction(function (PDO $pdo) use ($data, $actorId): int {
            $now = now();
            $st  = $pdo->prepare(
                "INSERT INTO product_series (code, name, description, status, created_at, updated_at)
                 VALUES (:code, :name, :description, :status, :created, :updated)"
            );
            $st->execute([
                ':code' => $data['code'], ':name' => $data['name'],
                ':description' => $data['description'] !== '' ? $data['description'] : null,
                ':status' => $data['status'], ':created' => $now, ':updated' => $now,
            ]);

            return (int) $pdo->lastInsertId();
        });

        audit_log('SERIES_CREATED', 'product.series', (string) $id,
            'Membuat series ' . $data['code'] . ' — ' . $data['name']);

        return $id;
    }

    $before = series_find($editId);
    if (!$before) {
        throw new ProductsException('Series tidak ditemukan.');
    }

    db_transaction(function (PDO $pdo) use ($data, $editId): void {
        $pdo->prepare(
            "UPDATE product_series
                SET code = :code, name = :name, description = :description,
                    status = :status, updated_at = :updated
              WHERE id = :id"
        )->execute([
            ':code' => $data['code'], ':name' => $data['name'],
            ':description' => $data['description'] !== '' ? $data['description'] : null,
            ':status' => $data['status'], ':updated' => now(), ':id' => $editId,
        ]);
    });

    audit_log('SERIES_UPDATED', 'product.series', (string) $editId,
        'Mengubah series ' . $before['code'] . ' → ' . $data['code']
        . ' · nama "…' . $before['name'] . '" → "' . $data['name'] . '"'
        . ' · status ' . $before['status'] . ' → ' . $data['status']);

    return $editId;
}

/** Aktifkan/nonaktifkan series. */
function series_toggle(int $id): string
{
    $row = series_find($id);
    if (!$row) {
        throw new ProductsException('Series tidak ditemukan.');
    }
    $next = $row['status'] === 'ACTIVE' ? 'INACTIVE' : 'ACTIVE';

    db_exec("UPDATE product_series SET status = :s, updated_at = :at WHERE id = :id",
        [':s' => $next, ':at' => now(), ':id' => $id]);

    audit_log('SERIES_STATUS', 'product.series', (string) $id,
        'Status series ' . $row['code'] . ': ' . $row['status'] . ' → ' . $next);

    return $next;
}

/**
 * Hapus series — hanya bila belum punya produk.
 *
 * Sejak v13 data tidak hilang: dipindahkan ke Sampah Data (bisa dipulihkan
 * dengan ID asli selama 30 hari). Alasan penghapusan opsional.
 */
function series_delete(int $id, string $reason = ''): void
{
    $row = series_find($id);
    if (!$row) {
        throw new ProductsException('Series tidak ditemukan.');
    }
    $used = (int) db_value("SELECT COUNT(*) FROM products WHERE series_id = :id", [':id' => $id]);
    if ($used > 0) {
        throw new ProductsException('Series ini sudah dipakai ' . $used . ' produk. Nonaktifkan saja, jangan dihapus.');
    }

    trash_move('product_series', $id, $reason);
}

/** Daftar series untuk dropdown: id => label. */
function series_options(bool $activeOnly = false): array
{
    $sql = "SELECT id, code, name, status FROM product_series"
        . ($activeOnly ? " WHERE status = 'ACTIVE'" : '')
        . " ORDER BY name COLLATE NOCASE";

    $options = [];
    foreach (db_all($sql) as $row) {
        $options[(int) $row['id']] = $row['name'] . ' (' . $row['code'] . ')'
            . ($row['status'] === 'ACTIVE' ? '' : ' · nonaktif');
    }

    return $options;
}

// --- Produk --------------------------------------------------------------

function product_find(int $id): ?array
{
    return db_one(
        "SELECT p.*, s.name AS series_name, s.code AS series_code, s.status AS series_status
           FROM products p
           LEFT JOIN product_series s ON s.id = p.series_id
          WHERE p.id = :id",
        [':id' => $id]
    );
}

function product_by_code(string $code): ?array
{
    return db_one("SELECT * FROM products WHERE code = :code", [':code' => product_normalize_code($code)]);
}

/**
 * Validasi input produk.
 * @return array{errors:array<int,string>,data:array<string,mixed>}
 */
function product_validate(array $input, ?int $editId = null): array
{
    $errors = [];
    $data   = [
        'code'        => product_normalize_code($input['code'] ?? ''),
        'series_id'   => (int) ($input['series_id'] ?? 0),
        'name'        => trim((string) ($input['name'] ?? '')),
        'category'    => trim((string) ($input['category'] ?? '')),
        'description' => trim((string) ($input['description'] ?? '')),
        'status'      => strtoupper(trim((string) ($input['status'] ?? 'ACTIVE'))),
    ];

    if ($data['code'] === '') {
        $errors[] = 'Kode produk wajib diisi (contoh: MC-001).';
    } elseif (mb_strlen($data['code']) > 32) {
        $errors[] = 'Kode produk maksimal 32 karakter.';
    }
    if (mb_strlen($data['name']) < 2) {
        $errors[] = 'Nama produk minimal 2 karakter.';
    } elseif (mb_strlen($data['name']) > 120) {
        $errors[] = 'Nama produk maksimal 120 karakter.';
    }
    if ($data['series_id'] <= 0 || !series_find($data['series_id'])) {
        $errors[] = 'Series wajib dipilih dan harus terdaftar.';
    }
    if (mb_strlen($data['category']) > 60) {
        $errors[] = 'Kategori maksimal 60 karakter.';
    }
    if (mb_strlen($data['description']) > 500) {
        $errors[] = 'Deskripsi maksimal 500 karakter.';
    }
    if (!array_key_exists($data['status'], product_statuses())) {
        $errors[] = 'Status produk tidak dikenal.';
    }

    if ($data['code'] !== '') {
        $existing = product_by_code($data['code']);
        if ($existing && (int) $existing['id'] !== (int) ($editId ?? 0)) {
            $errors[] = 'Kode produk "' . $data['code'] . '" sudah dipakai.';
        }
    }

    return ['errors' => $errors, 'data' => $data];
}

/** Simpan (buat/ubah) produk. $editId null = baru. */
function product_save(array $input, ?int $editId = null): int
{
    $validated = product_validate($input, $editId);
    if ($validated['errors']) {
        throw new ProductsException(implode(' ', $validated['errors']));
    }
    $data = $validated['data'];

    if ($editId === null) {
        $id = db_transaction(function (PDO $pdo) use ($data): int {
            $now = now();
            $pdo->prepare(
                "INSERT INTO products (code, series_id, name, category, description, status, created_at, updated_at)
                 VALUES (:code, :series, :name, :category, :description, :status, :created, :updated)"
            )->execute([
                ':code' => $data['code'], ':series' => $data['series_id'], ':name' => $data['name'],
                ':category' => $data['category'] !== '' ? $data['category'] : null,
                ':description' => $data['description'] !== '' ? $data['description'] : null,
                ':status' => $data['status'], ':created' => $now, ':updated' => $now,
            ]);

            return (int) $pdo->lastInsertId();
        });

        audit_log('PRODUCT_CREATED', 'product.products', (string) $id,
            'Membuat produk ' . $data['code'] . ' — ' . $data['name']);

        return $id;
    }

    $before = product_find($editId);
    if (!$before) {
        throw new ProductsException('Produk tidak ditemukan.');
    }

    db_transaction(function (PDO $pdo) use ($data, $editId): void {
        $pdo->prepare(
            "UPDATE products
                SET code = :code, series_id = :series, name = :name, category = :category,
                    description = :description, status = :status, updated_at = :updated
              WHERE id = :id"
        )->execute([
            ':code' => $data['code'], ':series' => $data['series_id'], ':name' => $data['name'],
            ':category' => $data['category'] !== '' ? $data['category'] : null,
            ':description' => $data['description'] !== '' ? $data['description'] : null,
            ':status' => $data['status'], ':updated' => now(), ':id' => $editId,
        ]);
    });

    audit_log('PRODUCT_UPDATED', 'product.products', (string) $editId,
        'Mengubah produk ' . $before['code'] . ' → ' . $data['code']
        . ' · nama "' . $before['name'] . '" → "' . $data['name'] . '"'
        . ' · series #' . (int) $before['series_id'] . ' → #' . $data['series_id']
        . ' · status ' . $before['status'] . ' → ' . $data['status']);

    return $editId;
}

function product_toggle(int $id): string
{
    $row = product_find($id);
    if (!$row) {
        throw new ProductsException('Produk tidak ditemukan.');
    }
    $next = $row['status'] === 'ACTIVE' ? 'INACTIVE' : 'ACTIVE';

    db_exec("UPDATE products SET status = :s, updated_at = :at WHERE id = :id",
        [':s' => $next, ':at' => now(), ':id' => $id]);

    audit_log('PRODUCT_STATUS', 'product.products', (string) $id,
        'Status produk ' . $row['code'] . ': ' . $row['status'] . ' → ' . $next);

    return $next;
}

/**
 * Hapus produk — hanya bila belum punya varian (tanpa varian tidak ada SKU).
 * Sejak v13: dipindahkan ke Sampah Data, bukan dihapus permanen.
 */
function product_delete(int $id, string $reason = ''): void
{
    $row = product_find($id);
    if (!$row) {
        throw new ProductsException('Produk tidak ditemukan.');
    }
    $variants = (int) db_value("SELECT COUNT(*) FROM product_variants WHERE product_id = :id", [':id' => $id]);
    if ($variants > 0) {
        throw new ProductsException('Produk ini sudah punya ' . $variants
            . ' varian/SKU. Nonaktifkan saja, jangan dihapus.');
    }

    trash_move('product', $id, $reason);
}

/** Daftar kategori yang pernah dipakai (saran isian, bukan master baru). */
function product_categories(): array
{
    return array_column(
        db_all("SELECT DISTINCT category FROM products
                 WHERE category IS NOT NULL AND TRIM(category) <> ''
                 ORDER BY category COLLATE NOCASE"),
        'category'
    );
}

// --- Varian & SKU --------------------------------------------------------

function variant_find(int $id): ?array
{
    return db_one(
        "SELECT v.*, s.id AS sku_id, s.code AS sku_code, s.price_minor, s.status AS sku_status
           FROM product_variants v
           LEFT JOIN skus s ON s.variant_id = v.id
          WHERE v.id = :id",
        [':id' => $id]
    );
}

function product_variants(int $productId): array
{
    return db_all(
        "SELECT v.*, s.id AS sku_id, s.code AS sku_code, s.price_minor, s.status AS sku_status
           FROM product_variants v
           LEFT JOIN skus s ON s.variant_id = v.id
          WHERE v.product_id = :id
          ORDER BY v.color COLLATE NOCASE, v.size COLLATE NOCASE",
        [':id' => $productId]
    );
}

/**
 * Buat kode SKU unik dari kode produk + warna (3 huruf) + ukuran.
 * Contoh: MC-001 / BLACK / M → MC-001-BLA-M.
 */
function sku_code_generate(string $productCode, string $color, string $size, ?int $skipSkuId = null): string
{
    $productCode = product_normalize_code($productCode);
    $colorPart   = substr(preg_replace('/[^A-Z0-9]/', '', product_normalize_variant_text($color)) ?? '', 0, 3);
    $sizePart    = substr(preg_replace('/[^A-Z0-9]/', '', product_normalize_variant_text($size)) ?? '', 0, 6);

    $base = $productCode;
    if ($colorPart !== '') {
        $base .= '-' . $colorPart;
    }
    if ($sizePart !== '') {
        $base .= '-' . $sizePart;
    }

    $candidate = $base;
    $n         = 2;
    while (true) {
        $sql    = "SELECT id FROM skus WHERE code = :code" . ($skipSkuId ? ' AND id <> :skip' : '');
        $params = [':code' => $candidate];
        if ($skipSkuId) {
            $params[':skip'] = $skipSkuId;
        }
        if (!db_value($sql, $params)) {
            return $candidate;
        }
        $candidate = $base . '-' . $n;
        $n++;
    }
}

/**
 * Validasi satu varian (warna/ukuran/harga).
 * @return array{errors:array<int,string>,data:array<string,mixed>}
 */
function variant_validate(array $input, int $productId, ?int $editVariantId = null): array
{
    $errors = [];
    $data   = [
        'color' => product_normalize_variant_text($input['color'] ?? ''),
        'size'  => product_normalize_variant_text($input['size'] ?? ''),
        'price_minor' => money_minor_parse($input['price'] ?? ''),
        'status' => strtoupper(trim((string) ($input['status'] ?? 'ACTIVE'))),
    ];

    if ($data['color'] === '' && $data['size'] === '') {
        $errors[] = 'Isi minimal salah satu: warna atau ukuran.';
    }
    if (!array_key_exists($data['status'], product_statuses())) {
        $errors[] = 'Status varian tidak dikenal.';
    }
    if (!$data['price_minor']['ok']) {
        $errors[] = (string) $data['price_minor']['error'];
    }

    if (!$errors) {
        $existing = db_one(
            "SELECT id FROM product_variants
              WHERE product_id = :p AND color = :c AND size = :s
                AND (:skip IS NULL OR id <> :skip)",
            [':p' => $productId, ':c' => $data['color'], ':s' => $data['size'],
             ':skip' => $editVariantId]
        );
        if ($existing) {
            $errors[] = 'Varian ' . ($data['color'] !== '' ? $data['color'] : '—')
                . ' / ' . ($data['size'] !== '' ? $data['size'] : '—') . ' sudah ada pada produk ini.';
        }
    }

    return ['errors' => $errors, 'data' => $data];
}

/**
 * Tambah varian + SKU-nya (1 varian = 1 SKU) dalam SATU transaksi.
 * @return array{variant_id:int,sku_id:int,sku_code:string}
 */
function variant_create(int $productId, array $input): array
{
    $product = product_find($productId);
    if (!$product) {
        throw new ProductsException('Produk tidak ditemukan.');
    }

    $validated = variant_validate($input, $productId);
    if ($validated['errors']) {
        throw new ProductsException(implode(' ', $validated['errors']));
    }
    $data = $validated['data'];
    $code = sku_code_generate((string) $product['code'], (string) $data['color'], (string) $data['size']);

    $created = db_transaction(function (PDO $pdo) use ($productId, $data, $code): array {
        $now = now();

        $pdo->prepare(
            "INSERT INTO product_variants (product_id, color, size, status, created_at, updated_at)
             VALUES (:product, :color, :size, :status, :created, :updated)"
        )->execute([
            ':product' => $productId, ':color' => $data['color'], ':size' => $data['size'],
            ':status' => $data['status'], ':created' => $now, ':updated' => $now,
        ]);
        $variantId = (int) $pdo->lastInsertId();

        $pdo->prepare(
            "INSERT INTO skus (code, product_id, variant_id, price_minor, status, created_at, updated_at)
             VALUES (:code, :product, :variant, :price, :status, :created, :updated)"
        )->execute([
            ':code' => $code, ':product' => $productId, ':variant' => $variantId,
            ':price' => (int) $data['price_minor']['minor'], ':status' => $data['status'],
            ':created' => $now, ':updated' => $now,
        ]);

        return ['variant_id' => $variantId, 'sku_id' => (int) $pdo->lastInsertId(), 'sku_code' => $code];
    });

    audit_log('VARIANT_CREATED', 'product.products', (string) $created['variant_id'],
        'Menambah varian ' . ($data['color'] !== '' ? $data['color'] : '—') . ' / '
        . ($data['size'] !== '' ? $data['size'] : '—') . ' pada produk ' . $product['code']
        . ' → SKU ' . $code . ' ' . fmt_minor((int) $data['price_minor']['minor']));

    return $created;
}

/** Ubah harga & status varian/SKU (satu baris master). */
function variant_update(int $variantId, array $input): void
{
    $variant = variant_find($variantId);
    if (!$variant) {
        throw new ProductsException('Varian tidak ditemukan.');
    }
    $validated = variant_validate($input, (int) $variant['product_id'], $variantId);
    if ($validated['errors']) {
        throw new ProductsException(implode(' ', $validated['errors']));
    }
    $data = $validated['data'];
    if ((int) ($variant['sku_id'] ?? 0) <= 0) {
        throw new ProductsException('Varian ini belum punya SKU. Hapus lalu tambahkan ulang.');
    }

    db_transaction(function (PDO $pdo) use ($variant, $variantId, $data): void {
        $now = now();
        $pdo->prepare(
            "UPDATE product_variants SET color = :color, size = :size, status = :status, updated_at = :at
              WHERE id = :id"
        )->execute([
            ':color' => $data['color'], ':size' => $data['size'],
            ':status' => $data['status'], ':at' => $now, ':id' => $variantId,
        ]);

        $pdo->prepare(
            "UPDATE skus SET price_minor = :price, status = :status, updated_at = :at WHERE id = :id"
        )->execute([
            ':price' => (int) $data['price_minor']['minor'], ':status' => $data['status'],
            ':at' => $now, ':id' => (int) $variant['sku_id'],
        ]);
    });

    audit_log('VARIANT_UPDATED', 'product.products', (string) $variantId,
        'Mengubah varian ' . $variant['sku_code'] . ': '
        . ($variant['color'] !== '' ? $variant['color'] : '—') . '/' . ($variant['size'] !== '' ? $variant['size'] : '—')
        . ' → ' . ($data['color'] !== '' ? $data['color'] : '—') . '/' . ($data['size'] !== '' ? $data['size'] : '—')
        . ' · harga ' . fmt_minor((int) ($variant['price_minor'] ?? 0)) . ' → ' . fmt_minor((int) $data['price_minor']['minor'])
        . ' · status ' . $variant['status'] . ' → ' . $data['status']);
}

/** Aktifkan/nonaktifkan varian beserta SKU-nya. */
function variant_toggle(int $variantId): string
{
    $variant = variant_find($variantId);
    if (!$variant) {
        throw new ProductsException('Varian tidak ditemukan.');
    }
    $next = $variant['status'] === 'ACTIVE' ? 'INACTIVE' : 'ACTIVE';

    db_transaction(function (PDO $pdo) use ($variant, $variantId, $next): void {
        $now = now();
        $pdo->prepare("UPDATE product_variants SET status = :s, updated_at = :at WHERE id = :id")
            ->execute([':s' => $next, ':at' => $now, ':id' => $variantId]);
        if ((int) ($variant['sku_id'] ?? 0) > 0) {
            $pdo->prepare("UPDATE skus SET status = :s, updated_at = :at WHERE id = :id")
                ->execute([':s' => $next, ':at' => $now, ':id' => (int) $variant['sku_id']]);
        }
    });

    audit_log('VARIANT_STATUS', 'product.products', (string) $variantId,
        'Status varian ' . $variant['sku_code'] . ': ' . $variant['status'] . ' → ' . $next
        . ' (SKU ikut berubah)');

    return $next;
}

/** Keadaan master produk ringkas (KPI & dashboard). */
function product_master_summary(): array
{
    $counts = master_counts();

    return $counts + [
        'products_active' => (int) db_value("SELECT COUNT(*) FROM products WHERE status = 'ACTIVE'"),
        'series_active'   => (int) db_value("SELECT COUNT(*) FROM product_series WHERE status = 'ACTIVE'"),
        'skus_active'     => (int) db_value("SELECT COUNT(*) FROM skus WHERE status = 'ACTIVE'"),
        'variants_without_sku' => (int) db_value(
            "SELECT COUNT(*) FROM product_variants v
              WHERE NOT EXISTS (SELECT 1 FROM skus s WHERE s.variant_id = v.id)"
        ),
        'skus_without_price' => (int) db_value("SELECT COUNT(*) FROM skus WHERE price_minor <= 0"),
    ];
}

/** Harga SKU per produk: [min,max] atau null bila belum ada SKU. */
function product_price_range(int $productId): ?array
{
    $row = db_one(
        "SELECT MIN(price_minor) AS min_price, MAX(price_minor) AS max_price, COUNT(*) AS total
           FROM skus WHERE product_id = :id",
        [':id' => $productId]
    );

    if (!$row || (int) $row['total'] === 0) {
        return null;
    }

    return ['min' => (int) $row['min_price'], 'max' => (int) $row['max_price']];
}

<?php
/**
 * Impor master (S2): Series → Produk → Varian → SKU dari file CSV/XLSX.
 *
 * ALUR WAJIB: unggah → baca → petakan kolom → validasi → PRATINJAU → konfirmasi → simpan.
 *
 * ATURAN
 *  - Impor hanya MEMBUAT yang belum ada. Baris yang sudah ada dilaporkan "sudah ada"
 *    dan TIDAK diubah (harga/nama lama tidak ditimpa) — jadi impor ulang selalu aman.
 *  - Satu baris file = satu varian (warna/ukuran) = satu SKU.
 *  - SKU tak dikenal tidak membuat produk baru di luar file; semua identitas berasal dari file.
 *  - Kolom yang tidak dikenal diabaikan; kolom wajib yang hilang = impor ditolak.
 *  - Tidak ada data contoh/dummy yang dibuat di sini.
 */
declare(strict_types=1);

/** Definisi kolom impor: kunci internal + label + alias judul + wajib/tidak. */
function master_import_columns(): array
{
    return [
        'series_code' => [
            'label' => 'Kode series', 'required' => true,
            'aliases' => ['kode series', 'kode_series', 'series code', 'series_code', 'kode seri',
                'seri', 'series', 'seri kode'],
        ],
        'series_name' => [
            'label' => 'Nama series', 'required' => false,
            'aliases' => ['nama series', 'nama_series', 'series name', 'series_name', 'nama seri'],
        ],
        'product_code' => [
            'label' => 'Kode produk', 'required' => true,
            'aliases' => ['kode produk', 'kode_produk', 'product code', 'product_code', 'sku produk', 'artikel'],
        ],
        'product_name' => [
            'label' => 'Nama produk', 'required' => true,
            'aliases' => ['nama produk', 'nama_produk', 'product name', 'product_name', 'produk'],
        ],
        'category' => [
            'label' => 'Kategori', 'required' => false,
            'aliases' => ['kategori', 'category', 'kategori produk'],
        ],
        'color' => [
            'label' => 'Warna', 'required' => false,
            'aliases' => ['warna', 'color', 'colour', 'warna produk'],
        ],
        'size' => [
            'label' => 'Ukuran', 'required' => false,
            'aliases' => ['ukuran', 'size', 'ukuran produk'],
        ],
        'sku_code' => [
            'label' => 'Kode SKU (opsional)', 'required' => false,
            'aliases' => ['kode sku', 'kode_sku', 'sku code', 'sku_code', 'sku', 'kode barang'],
        ],
        'price' => [
            'label' => 'Harga jual', 'required' => false,
            'aliases' => ['harga jual', 'harga_jual', 'harga', 'price', 'selling price',
                'selling_price', 'harga referensi'],
        ],
        'status' => [
            'label' => 'Status produk (opsional)', 'required' => false,
            'aliases' => ['status', 'status produk', 'status master', 'aktif nonaktif', 'active'],
        ],
        'series_status' => [
            'label' => 'Status series (opsional)', 'required' => false,
            'aliases' => ['status series', 'series status', 'status seri'],
        ],
    ];
}

/**
 * Status dari file: ACTIVE / INACTIVE (menerima AKTIF / NONAKTIF).
 * Kosong = ACTIVE. Nilai tak dikenal → null (baris ditolak, tidak ditebak).
 */
function master_import_status_value(string $raw): ?string
{
    $value = strtoupper(trim($raw));
    if ($value === '' || $value === 'ACTIVE' || $value === 'AKTIF' || $value === '1') {
        return 'ACTIVE';
    }
    if ($value === 'INACTIVE' || $value === 'NONAKTIF' || $value === 'NON-AKTIF'
        || $value === 'TIDAK AKTIF' || $value === '0') {
        return 'INACTIVE';
    }

    return null;
}

/** Kunci pembanding judul kolom: huruf kecil, hanya huruf/angka. */
function master_import_header_key(string $value): string
{
    $value = mb_strtolower(trim($value));
    $value = preg_replace('/[^a-z0-9]+/u', '', $value) ?? '';

    return $value;
}

/**
 * Petakan judul kolom file ke kolom internal.
 * @return array{map:array<string,string>,missing:array<int,string>,unknown:array<int,string>,ok:bool,error:?string}
 */
function master_import_map_headers(array $headers): array
{
    $map     = [];
    $unknown = [];
    $byKey   = [];

    foreach ($headers as $header) {
        $byKey[master_import_header_key((string) $header)] = (string) $header;
    }

    foreach (master_import_columns() as $key => $column) {
        foreach ($column['aliases'] as $alias) {
            $aliasKey = master_import_header_key($alias);
            if (isset($byKey[$aliasKey])) {
                $map[$key] = $byKey[$aliasKey];
                break;
            }
        }
    }

    $used = array_flip(array_map('master_import_header_key', array_values($map)));
    foreach ($headers as $header) {
        if (!isset($used[master_import_header_key((string) $header)])) {
            $unknown[] = (string) $header;
        }
    }

    $missing = [];
    foreach (master_import_columns() as $key => $column) {
        if ($column['required'] && !isset($map[$key])) {
            $missing[] = $column['label'];
        }
    }
    if (!isset($map['color']) && !isset($map['size'])) {
        $missing[] = 'Warna atau Ukuran';
    }

    return [
        'map'     => $map,
        'missing' => $missing,
        'unknown' => $unknown,
        'ok'      => !$missing,
        'error'   => $missing
            ? 'Kolom wajib tidak ditemukan: ' . implode(', ', $missing) . '.'
            : null,
    ];
}

function master_import_value(array $row, array $map, string $key): string
{
    $header = $map[$key] ?? null;
    if ($header === null) {
        return '';
    }

    return trim((string) ($row[$header] ?? ''));
}

/** Daftar baris contoh untuk template unduhan (bukan data bisnis). */
function master_import_template_rows(): array
{
    $rows   = [];
    $rows[] = ['Kode Series', 'Nama Series', 'Kode Produk', 'Nama Produk', 'Kategori',
        'Warna', 'Ukuran', 'Kode SKU (opsional)', 'Harga Jual', 'Status'];

    foreach ([
        ['SER-0001', 'Contoh Series', 'MC-0001', 'Contoh Produk', 'Atasan', 'HITAM', 'M', 'MC-0001-HIT-M', '199000', 'ACTIVE'],
        ['SER-0001', 'Contoh Series', 'MC-0001', 'Contoh Produk', 'Atasan', 'HITAM', 'L', '', '209000', 'ACTIVE'],
    ] as $row) {
        $rows[] = $row;
    }

    return $rows;
}

/**
 * Validasi seluruh baris file dan hasilkan pratinjau.
 *
 * @param array<int,array<string,string>> $rows baris asosiatif dari sheet_read()
 * @return array{rows:array<int,array<string,mixed>>,summary:array<string,int>,
 *               errors:array<int,string>,notes:array<int,string>}
 */
function master_import_validate(array $rows, array $map): array
{
    $dbSeries = [];
    foreach (db_all("SELECT code, name, status FROM product_series") as $row) {
        $dbSeries[(string) $row['code']] = $row;
    }

    $dbProducts = [];
    foreach (db_all("SELECT id, code, series_id, name FROM products") as $row) {
        $dbProducts[(string) $row['code']] = $row;
    }

    // Varian & SKU yang sudah ada, di-key dengan kode produk + warna + ukuran.
    $dbVariants    = [];
    $dbSkuVariant  = [];   // kode SKU => variant key
    foreach (db_all(
        "SELECT p.code AS product_code, v.color, v.size, s.code AS sku_code, s.price_minor
           FROM product_variants v
           JOIN products p ON p.id = v.product_id
           LEFT JOIN skus s ON s.variant_id = v.id"
    ) as $row) {
        $key = $row['product_code'] . '|' . $row['color'] . '|' . $row['size'];
        $dbVariants[$key] = ['sku_code' => $row['sku_code'], 'price_minor' => (int) ($row['price_minor'] ?? 0)];
        if (!empty($row['sku_code'])) {
            $dbSkuVariant[(string) $row['sku_code']] = $key;
        }
    }

    $pendingSeries   = [];   // code => name
    $pendingProducts = [];   // code => true
    $pendingVariants = [];   // variant key => sku code
    $pendingSkuCodes = [];   // sku code => variant key

    $validated = [];
    $errors    = [];
    $notes     = [];
    $summary   = ['total' => 0, 'new' => 0, 'existing' => 0, 'error' => 0,
        'series_new' => 0, 'products_new' => 0, 'variants_new' => 0, 'skus_new' => 0];

    $line = 1;
    foreach ($rows as $row) {
        $line++;
        $summary['total']++;

        $seriesCode = product_normalize_code(master_import_value($row, $map, 'series_code'));
        $seriesName = trim(master_import_value($row, $map, 'series_name'));
        $productCode = product_normalize_code(master_import_value($row, $map, 'product_code'));
        $productName = trim(master_import_value($row, $map, 'product_name'));
        $category    = trim(master_import_value($row, $map, 'category'));
        $color       = product_normalize_variant_text(master_import_value($row, $map, 'color'));
        $size        = product_normalize_variant_text(master_import_value($row, $map, 'size'));
        $skuCodeRaw  = product_normalize_code(master_import_value($row, $map, 'sku_code'));
        $priceRaw    = master_import_value($row, $map, 'price');
        $statusRaw   = master_import_value($row, $map, 'status');
        $statusValue = master_import_status_value($statusRaw);
        $statusOut   = $statusValue ?? 'ACTIVE';
        $seriesStatusRaw = master_import_value($row, $map, 'series_status');
        $seriesStatusValue = master_import_status_value($seriesStatusRaw);

        $messages = [];
        $rowErrors = [];

        if ($seriesCode === '' && $productCode === '' && $productName === '' && $color === '' && $size === '') {
            $summary['total']--;
            continue;   // baris kosong
        }

        if ($seriesCode === '') {
            $rowErrors[] = 'Kode series kosong.';
        }
        if ($productCode === '') {
            $rowErrors[] = 'Kode produk kosong.';
        }
        if ($color === '' && $size === '') {
            $rowErrors[] = 'Warna dan ukuran kosong (minimal satu wajib diisi).';
        }
        if ($priceRaw !== '' && !money_minor_parse($priceRaw)['ok']) {
            $rowErrors[] = (string) money_minor_parse($priceRaw)['error'];
        }
        if ($statusValue === null) {
            $rowErrors[] = 'Status "' . $statusRaw . '" tidak dikenal (pakai ACTIVE/INACTIVE).';
        }
        if ($seriesStatusValue === null) {
            $rowErrors[] = 'Status series "' . $seriesStatusRaw . '" tidak dikenal (pakai ACTIVE/INACTIVE).';
        }

        $priceParsed = money_minor_parse($priceRaw);
        $priceMinor  = $priceParsed['ok'] ? (int) $priceParsed['minor'] : 0;

        $variantKey   = $productCode . '|' . $color . '|' . $size;
        $seriesNew    = $seriesCode !== '' && !isset($dbSeries[$seriesCode]) && !isset($pendingSeries[$seriesCode]);
        $productNew   = $productCode !== '' && !isset($dbProducts[$productCode]) && !isset($pendingProducts[$productCode]);
        $variantNew   = $variantKey !== '|' && !isset($dbVariants[$variantKey]) && !isset($pendingVariants[$variantKey]);
        $skuNew       = isset($dbVariants[$variantKey]) && empty($dbVariants[$variantKey]['sku_code']);

        // Produk baru wajib punya nama & series yang bisa dibuat.
        if ($productNew && $productName === '') {
            $rowErrors[] = 'Nama produk wajib diisi untuk produk baru.';
        }
        if ($productNew && $seriesCode !== '' && !isset($dbSeries[$seriesCode])
            && !isset($pendingSeries[$seriesCode]) && $seriesName === '') {
            $rowErrors[] = 'Nama series wajib diisi karena series "' . $seriesCode . '" belum ada.';
        }

        // Duplikat di dalam file.
        if (!$rowErrors && isset($pendingVariants[$variantKey]) && !isset($dbVariants[$variantKey])) {
            $rowErrors[] = 'Baris duplikat: varian ' . $productCode . ' / ' . ($color !== '' ? $color : '—')
                . ' / ' . ($size !== '' ? $size : '—') . ' sudah muncul di baris sebelumnya.';
        }
        if (!$rowErrors && isset($dbVariants[$variantKey])) {
            $messages[] = $skuNew
                ? 'Varian sudah ada tanpa SKU — SKU akan dibuat.'
                : 'Varian sudah ada — data lama tidak diubah.';
        }

        // Kode SKU manual: harus bebas, atau memang milik varian ini.
        $skuCode = '';
        if ($skuCodeRaw !== '') {
            if (isset($dbSkuVariant[$skuCodeRaw])) {
                if ($dbSkuVariant[$skuCodeRaw] !== $variantKey) {
                    $rowErrors[] = 'Kode SKU "' . $skuCodeRaw . '" sudah dipakai varian lain.';
                }
            } elseif (isset($pendingSkuCodes[$skuCodeRaw]) && $pendingSkuCodes[$skuCodeRaw] !== $variantKey) {
                $rowErrors[] = 'Kode SKU "' . $skuCodeRaw . '" duplikat di dalam file.';
            }
            $skuCode = $skuCodeRaw;
        }

        // Kategori yang berbeda dari data lama hanya dicatat (tidak menimpa).
        if (!$rowErrors && isset($dbProducts[$productCode]) && $productName !== ''
            && $dbProducts[$productCode]['name'] !== $productName) {
            $messages[] = 'Produk sudah ada dengan nama "' . $dbProducts[$productCode]['name']
                . '" — nama tidak diubah.';
        }

        $status = 'NEW';
        if ($rowErrors) {
            $status = 'ERROR';
            $summary['error']++;
            if (count($errors) < 20) {
                $errors[] = 'Baris ' . $line . ': ' . implode(' ', $rowErrors);
            }
        } elseif (!$seriesNew && !$productNew && !$variantNew && !$skuNew) {
            $status = 'EXISTING';
            $summary['existing']++;
            if (!$messages) {
                $messages[] = 'Sudah ada — dilewati.';
            }
        } else {
            $summary['new']++;
            if ($seriesNew) {
                $summary['series_new']++;
                $pendingSeries[$seriesCode] = $seriesName !== '' ? $seriesName : $seriesCode;
            }
            if ($productNew) {
                $summary['products_new']++;
                $pendingProducts[$productCode] = true;
            }
            if ($variantNew) {
                $summary['variants_new']++;
                $pendingVariants[$variantKey] = $skuCode;
            }
            if ($variantNew || $skuNew) {
                $summary['skus_new']++;
                if ($skuCode !== '') {
                    $pendingSkuCodes[$skuCode] = $variantKey;
                }
            }
        }

        if ($messages && count($notes) < 20) {
            $notes[] = 'Baris ' . $line . ': ' . implode(' ', $messages);
        }

        $validated[] = [
            'line'         => $line,
            'series_code'  => $seriesCode,
            'series_name'  => $seriesName,
            'product_code' => $productCode,
            'product_name' => $productName,
            'category'     => $category,
            'color'        => $color,
            'size'         => $size,
            'sku_code'     => $skuCode,
            'price_minor'  => $priceMinor,
            'master_status'       => $statusOut,
            'master_series_status' => $seriesStatusValue ?? $statusOut,
            'status'       => $status,
            'messages'     => array_merge($rowErrors, $messages),
            'series_new'   => $seriesNew,
            'product_new'  => $productNew,
            'variant_new'  => $variantNew,
            'sku_new'      => $skuNew,
        ];
    }

    return ['rows' => $validated, 'summary' => $summary, 'errors' => $errors, 'notes' => $notes];
}

/**
 * Terapkan pratinjau yang sudah divalidasi (hanya status NEW).
 *
 * Idempoten: baris yang sudah ada dilewati, sehingga menekan konfirmasi dua kali
 * atau mengimpor file yang sama lagi tidak menggandakan data.
 *
 * @return array{ok:bool,created:array<string,int>,skipped:int,error:?string}
 */
function master_import_apply(array $previewRows): array
{
    $created = ['series' => 0, 'products' => 0, 'variants' => 0, 'skus' => 0];

    try {
        db_transaction(function (PDO $pdo) use ($previewRows, &$created): void {
            $now = now();

            foreach ($previewRows as $row) {
                if (($row['status'] ?? '') !== 'NEW') {
                    continue;
                }

                $seriesCode = (string) $row['series_code'];
                $seriesId   = (int) db_value("SELECT id FROM product_series WHERE code = :c",
                    [':c' => $seriesCode]);
                if ($seriesId <= 0) {
                    $name = trim((string) $row['series_name']);
                    $pdo->prepare(
                        "INSERT INTO product_series (code, name, status, created_at, updated_at)
                         VALUES (:code, :name, :status, :created, :updated)"
                    )->execute([
                        ':code' => $seriesCode,
                        ':name' => $name !== '' ? $name : $seriesCode,
                        ':status' => (string) ($row['master_series_status'] ?? $row['master_status'] ?? 'ACTIVE'),
                        ':created' => $now, ':updated' => $now,
                    ]);
                    $seriesId = (int) $pdo->lastInsertId();
                    $created['series']++;
                }

                $productCode = (string) $row['product_code'];
                $productId   = (int) db_value("SELECT id FROM products WHERE code = :c",
                    [':c' => $productCode]);
                if ($productId <= 0) {
                    $productStatus = (string) ($row['master_status'] ?? 'ACTIVE');
                    $pdo->prepare(
                        "INSERT INTO products (code, series_id, name, category, status, created_at, updated_at)
                         VALUES (:code, :series, :name, :category, :status, :created, :updated)"
                    )->execute([
                        ':code' => $productCode, ':series' => $seriesId,
                        ':name' => (string) $row['product_name'],
                        ':category' => trim((string) $row['category']) !== '' ? trim((string) $row['category']) : null,
                        ':status' => $productStatus,
                        ':created' => $now, ':updated' => $now,
                    ]);
                    $productId = (int) $pdo->lastInsertId();
                    $created['products']++;
                }

                $variantId = (int) db_value(
                    "SELECT id FROM product_variants WHERE product_id = :p AND color = :c AND size = :s",
                    [':p' => $productId, ':c' => (string) $row['color'], ':s' => (string) $row['size']]
                );
                if ($variantId <= 0) {
                    $pdo->prepare(
                        "INSERT INTO product_variants (product_id, color, size, status, created_at, updated_at)
                         VALUES (:product, :color, :size, :status, :created, :updated)"
                    )->execute([
                        ':product' => $productId, ':color' => (string) $row['color'],
                        ':size' => (string) $row['size'],
                        ':status' => (string) ($row['master_status'] ?? 'ACTIVE'),
                        ':created' => $now, ':updated' => $now,
                    ]);
                    $variantId = (int) $pdo->lastInsertId();
                    $created['variants']++;
                }

                $skuExists = (int) db_value("SELECT id FROM skus WHERE variant_id = :v", [':v' => $variantId]);
                if ($skuExists <= 0) {
                    $skuCode = trim((string) $row['sku_code']);
                    if ($skuCode === '' || db_value("SELECT id FROM skus WHERE code = :c", [':c' => $skuCode])) {
                        $skuCode = sku_code_generate($productCode, (string) $row['color'], (string) $row['size']);
                    }
                    $pdo->prepare(
                        "INSERT INTO skus (code, product_id, variant_id, price_minor, status, created_at, updated_at)
                         VALUES (:code, :product, :variant, :price, :status, :created, :updated)"
                    )->execute([
                        ':code' => $skuCode, ':product' => $productId, ':variant' => $variantId,
                        ':price' => (int) $row['price_minor'],
                        ':status' => (string) ($row['master_status'] ?? 'ACTIVE'),
                        ':created' => $now, ':updated' => $now,
                    ]);
                    $created['skus']++;
                }
            }
        });
    } catch (Throwable $e) {
        error_log('[MOONCALLS NEXT] master import: ' . $e->getMessage());

        return ['ok' => false, 'created' => $created, 'skipped' => 0,
            'error' => 'Impor gagal dan dibatalkan seluruhnya: ' . $e->getMessage()];
    }

    $skipped = 0;
    foreach ($previewRows as $row) {
        if (($row['status'] ?? '') !== 'NEW') {
            $skipped++;
        }
    }

    return ['ok' => true, 'created' => $created, 'skipped' => $skipped, 'error' => null];
}

// --- Berkas pratinjau (disimpan sementara di folder data) -----------------

function master_import_dir(): string
{
    $dir = data_dir() . '/imports';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }

    return $dir;
}

/**
 * Simpan file unggahan ke folder data (di luar docroot) dengan nama acak.
 * @return array{ok:bool,path?:string,name?:string,error?:string}
 */
function master_import_store_upload(array $file): array
{
    if (!isset($file['tmp_name']) || !is_string($file['tmp_name'])) {
        return ['ok' => false, 'error' => 'Tidak ada file yang diunggah.'];
    }
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $messages = [
            UPLOAD_ERR_INI_SIZE   => 'Ukuran file melebihi batas server.',
            UPLOAD_ERR_FORM_SIZE  => 'Ukuran file melebihi batas formulir.',
            UPLOAD_ERR_PARTIAL    => 'File hanya terunggah sebagian. Coba lagi.',
            UPLOAD_ERR_NO_FILE    => 'Tidak ada file yang diunggah.',
            UPLOAD_ERR_NO_TMP_DIR => 'Folder sementara server tidak tersedia.',
            UPLOAD_ERR_CANT_WRITE => 'Server gagal menulis file sementara.',
        ];

        return ['ok' => false, 'error' => $messages[(int) $file['error']] ?? 'Berkas gagal diunggah.'];
    }
    if (!is_uploaded_file((string) $file['tmp_name'])) {
        return ['ok' => false, 'error' => 'Berkas unggahan tidak sah.'];
    }

    $original = sheet_safe_filename((string) ($file['name'] ?? 'file'));
    $detected = sheet_detect_type((string) $file['tmp_name'], $original);
    if (!$detected['ok']) {
        return ['ok' => false, 'error' => (string) $detected['error']];
    }

    // Bersihkan berkas pratinjau lama (mis. sesi kedaluwarsa sebelum konfirmasi).
    foreach (glob(master_import_dir() . '/master-*.{csv,xlsx}', GLOB_BRACE) ?: [] as $old) {
        $stamp = @filemtime($old);
        if ($stamp !== false && $stamp < time() - 86400) {
            @unlink($old);
        }
    }

    $dir  = master_import_dir();
    $name = 'master-' . date('Ymd-His') . '-' . bin2hex(random_bytes(6)) . '.' . $detected['ext'];
    $path = $dir . '/' . $name;

    if (!move_uploaded_file((string) $file['tmp_name'], $path)) {
        return ['ok' => false, 'error' => 'Berkas gagal disimpan di server.'];
    }
    @chmod($path, 0640);

    return ['ok' => true, 'path' => $path, 'name' => $original, 'type' => $detected['type']];
}

/** Pastikan path pratinjau benar-benar berada di folder impor aplikasi ini. */
function master_import_resolve(string $storedName): ?string
{
    $storedName = basename($storedName);
    // Hanya berkas yang benar-benar dibuat oleh master_import_store_upload().
    if (!preg_match('/^master-\d{8}-\d{6}-[a-f0-9]{12}\.(csv|xlsx)$/', $storedName)) {
        return null;
    }
    $path = master_import_dir() . '/' . $storedName;

    return is_file($path) ? $path : null;
}

/**
 * Baca + validasi file yang sudah disimpan (dipakai saat pratinjau dan saat konfirmasi,
 * supaya yang diterapkan persis sama dengan yang dilihat).
 *
 * @return array{ok:bool,error:?string,preview?:array,headers?:array,map?:array,warnings?:array}
 */
function master_import_build_preview(string $path, string $type): array
{
    $read = sheet_read($path, $type);
    if (!($read['ok'] ?? false)) {
        return ['ok' => false, 'error' => (string) ($read['error'] ?? 'File tidak dapat dibaca.')];
    }

    $mapped = master_import_map_headers($read['headers']);
    if (!$mapped['ok']) {
        return ['ok' => false, 'error' => (string) $mapped['error'],
            'headers' => $read['headers'], 'map' => $mapped];
    }

    $preview = master_import_validate($read['rows'], $mapped['map']);

    return ['ok' => true, 'error' => null, 'preview' => $preview,
        'headers' => $read['headers'], 'map' => $mapped, 'warnings' => $read['warnings']];
}

/** Hapus file pratinjau (dipanggil setelah konfirmasi/batal). */
function master_import_forget(?string $storedName): void
{
    if ($storedName === null || $storedName === '') {
        return;
    }
    $path = master_import_resolve($storedName);
    if ($path !== null) {
        @unlink($path);
    }
}

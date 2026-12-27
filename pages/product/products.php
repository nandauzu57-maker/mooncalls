<?php
/**
 * Produk (S2) — daftar, form, detail varian & SKU, dan impor master.
 *
 * Satu produk menaungi banyak varian (warna/ukuran); setiap varian punya TEPAT SATU SKU
 * yang dibuat otomatis. Tidak ada angka stok/HPP di halaman ini: master hanya identitas
 * dan harga jual referensi.
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

$canCreate = can('product.products', 'CREATE');
$canEdit   = can('product.products', 'EDIT');
$canDelete = can('product.products', 'DELETE');

$importSessionKey = 'master_import';

/** Pratinjau aktif dari sesi (dibangun ulang dari file tersimpan agar = yang diterapkan). */
$currentImport = static function () use ($importSessionKey): ?array {
    $meta = $_SESSION[$importSessionKey] ?? null;
    if (!is_array($meta) || empty($meta['file'])) {
        return null;
    }
    $path = master_import_resolve((string) $meta['file']);
    if ($path === null) {
        unset($_SESSION[$importSessionKey]);

        return null;
    }
    $preview = master_import_build_preview($path, (string) ($meta['type'] ?? 'CSV'));
    if (!($preview['ok'] ?? false)) {
        return ['meta' => $meta, 'error' => (string) ($preview['error'] ?? 'File tidak dapat dibaca.')];
    }

    return ['meta' => $meta] + $preview;
};

// --- POST ----------------------------------------------------------------
if (is_post()) {
    csrf_guard();
    $action = (string) input('action', '');

    try {
        // ---- Produk -----------------------------------------------------
        if ($action === 'create' || $action === 'update') {
            require_permission('product.products', $action === 'create' ? 'CREATE' : 'EDIT');
            $editId = $action === 'update' ? (int) input('product_id', '0') : null;

            $id = product_save([
                'code'        => input('code', ''),
                'series_id'   => input_int('series_id'),
                'name'        => input('name', ''),
                'category'    => input('category', ''),
                'description' => input('description', ''),
                'status'      => input('status', 'ACTIVE'),
            ], $editId);

            flash('success', $editId === null
                ? 'Produk dibuat. Tambahkan varian & SKU di halaman detail produk.'
                : 'Produk diperbarui.');
            redirect_to('product.products', ['view' => $id]);
        }

        if ($action === 'toggle') {
            require_permission('product.products', 'EDIT');
            $id   = (int) input('product_id', '0');
            $next = product_toggle($id);
            flash('success', 'Status produk diubah menjadi ' . product_status_label($next) . '.');
            redirect_to('product.products', ['view' => $id]);
        }

        if ($action === 'delete') {
            require_permission('product.products', 'DELETE');
            $id = (int) input('product_id', '0');
            product_delete($id, (string) input('delete_reason', ''));
            flash('success', 'Produk dipindahkan ke Sampah Data. Bisa dipulihkan dalam '
                . TRASH_RETENTION_DAYS . ' hari lewat Data & Pengaturan → Sampah Data.');
            redirect_to('product.products');
        }

        // ---- Varian & SKU -----------------------------------------------
        if ($action === 'variant_create') {
            require_permission('product.products', 'EDIT');
            $productId = (int) input('product_id', '0');
            $created   = variant_create($productId, [
                'color' => input('color', ''),
                'size'  => input('size', ''),
                'price' => input('price', ''),
            ]);
            flash('success', 'Varian ditambahkan dengan SKU ' . $created['sku_code'] . '.');
            redirect_to('product.products', ['view' => $productId]);
        }

        if ($action === 'variant_update') {
            require_permission('product.products', 'EDIT');
            $variantId = (int) input('variant_id', '0');
            $variant   = variant_find($variantId);
            variant_update($variantId, [
                'color'  => input('color', ''),
                'size'   => input('size', ''),
                'price'  => input('price', ''),
                'status' => input('status', 'ACTIVE'),
            ]);
            flash('success', 'Varian/SKU diperbarui.');
            redirect_to('product.products', ['view' => (int) ($variant['product_id'] ?? 0)]);
        }

        if ($action === 'variant_toggle') {
            require_permission('product.products', 'EDIT');
            $variantId = (int) input('variant_id', '0');
            $variant   = variant_find($variantId);
            $next      = variant_toggle($variantId);
            flash('success', 'Status varian & SKU diubah menjadi ' . product_status_label($next) . '.');
            redirect_to('product.products', ['view' => (int) ($variant['product_id'] ?? 0)]);
        }

        // ---- Impor master -----------------------------------------------
        if ($action === 'import_upload') {
            require_permission('product.products', 'CREATE');

            $stored = master_import_store_upload($_FILES['file'] ?? []);
            if (!($stored['ok'] ?? false)) {
                flash('error', (string) ($stored['error'] ?? 'Berkas gagal diunggah.'));
                redirect_to('product.products', ['tab' => 'import']);
            }

            $preview = master_import_build_preview((string) $stored['path'], (string) $stored['type']);
            if (!($preview['ok'] ?? false)) {
                @unlink((string) $stored['path']);
                flash('error', (string) ($preview['error'] ?? 'File tidak dapat dibaca.'));
                redirect_to('product.products', ['tab' => 'import']);
            }

            $_SESSION[$importSessionKey] = [
                'file' => basename((string) $stored['path']),
                'type' => (string) $stored['type'],
                'name' => (string) $stored['name'],
                'at'   => time(),
            ];

            $summary = $preview['preview']['summary'];
            audit_log('MASTER_IMPORT_PREVIEWED', 'product.products', null,
                'Membaca file master "' . $stored['name'] . '": ' . $summary['total'] . ' baris, '
                . $summary['new'] . ' baru, ' . $summary['existing'] . ' sudah ada, '
                . $summary['error'] . ' error');

            flash('success', 'File dibaca: ' . $summary['total'] . ' baris. Periksa pratinjau sebelum konfirmasi.');
            redirect_to('product.products', ['tab' => 'import']);
        }

        if ($action === 'import_apply') {
            require_permission('product.products', 'CREATE');

            $current = $currentImport();
            if (!$current || isset($current['error'])) {
                flash('error', 'Tidak ada pratinjau impor yang aktif. Unggah file terlebih dahulu.');
                redirect_to('product.products', ['tab' => 'import']);
            }

            $preview = $current['preview'];
            if ($preview['summary']['new'] <= 0) {
                master_import_forget((string) $current['meta']['file']);
                unset($_SESSION[$importSessionKey]);
                flash('error', 'Tidak ada baris baru untuk diimpor. Semua baris sudah ada atau error.');
                redirect_to('product.products', ['tab' => 'import']);
            }

            $result = master_import_apply($preview['rows']);
            if (!($result['ok'] ?? false)) {
                flash('error', (string) ($result['error'] ?? 'Impor gagal.'));
                redirect_to('product.products', ['tab' => 'import']);
            }

            $c = $result['created'];
            audit_log('MASTER_IMPORTED', 'product.products', null,
                'Impor master "' . $current['meta']['name'] . '": '
                . $c['series'] . ' series, ' . $c['products'] . ' produk, '
                . $c['variants'] . ' varian, ' . $c['skus'] . ' SKU dibuat · '
                . $result['skipped'] . ' baris dilewati');

            master_import_forget((string) $current['meta']['file']);
            unset($_SESSION[$importSessionKey]);

            flash('success', 'Impor selesai: ' . $c['series'] . ' series, ' . $c['products']
                . ' produk, ' . $c['variants'] . ' varian, ' . $c['skus'] . ' SKU dibuat. '
                . $result['skipped'] . ' baris dilewati (sudah ada/error).');
            redirect_to('product.products', ['tab' => 'import']);
        }

        if ($action === 'import_cancel') {
            $meta = $_SESSION[$importSessionKey] ?? null;
            if (is_array($meta) && !empty($meta['file'])) {
                master_import_forget((string) $meta['file']);
            }
            unset($_SESSION[$importSessionKey]);
            flash('success', 'Pratinjau impor dibatalkan; tidak ada data yang ditulis.');
            redirect_to('product.products', ['tab' => 'import']);
        }
    } catch (TrashException $e) {
        flash('error', $e->getMessage());
        redirect_to('settings.trash');
    } catch (ProductsException $e) {
        flash('error', $e->getMessage());
        redirect_to('product.products', array_filter([
            'tab'   => input('tab', '') ?: null,
            'view'  => input('view', '') ?: null,
            'edit'  => input('edit', '') ?: null,
        ]));
    } catch (Throwable $e) {
        error_log('[MOONCALLS NEXT] products: ' . $e->getMessage());
        flash('error', 'Data gagal disimpan. Coba lagi atau periksa isian Anda.');
        redirect_to('product.products');
    }

    flash('error', 'Aksi tidak dikenali.');
    redirect_to('product.products');
}

// --- Unduh template CSV (sebelum ada output HTML) ------------------------
if (($_GET['template'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="template-master-produk.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    foreach (master_import_template_rows() as $row) {
        fputcsv($out, $row);
    }
    fclose($out);
    exit;
}

// --- Data daftar ---------------------------------------------------------
$tab = (string) filter_value('tab', ['products', 'import']);
if ($tab === '' || !$canCreate) {
    $tab = 'products';
}

$filters = [
    'q'  => filter_value('q'),
    'sr' => (string) input_int('sr'),
    'st' => filter_value('st', array_keys(product_statuses())),
];

$where  = [];
$params = [];
if ($filters['q'] !== '') {
    $where[] = '(p.code LIKE :q OR p.name LIKE :q OR s.name LIKE :q)';
    $params[':q'] = '%' . $filters['q'] . '%';
}
if ($filters['sr'] !== '' && (int) $filters['sr'] > 0) {
    $where[] = 'p.series_id = :sr';
    $params[':sr'] = (int) $filters['sr'];
}
if ($filters['st'] !== '') {
    $where[] = 'p.status = :st';
    $params[':st'] = $filters['st'];
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$total = (int) db_value(
    "SELECT COUNT(*) FROM products p LEFT JOIN product_series s ON s.id = p.series_id $whereSql",
    $params
);
$pager = paginate($total, 20);
$products = db_all(
    "SELECT p.*, s.name AS series_name, s.code AS series_code,
            (SELECT COUNT(*) FROM product_variants v WHERE v.product_id = p.id) AS variant_count,
            (SELECT COUNT(*) FROM skus k WHERE k.product_id = p.id) AS sku_count,
            (SELECT COUNT(*) FROM skus k WHERE k.product_id = p.id AND k.status = 'ACTIVE') AS sku_active
       FROM products p
       LEFT JOIN product_series s ON s.id = p.series_id
       $whereSql
      ORDER BY p.name COLLATE NOCASE
      LIMIT {$pager['perPage']} OFFSET {$pager['offset']}",
    $params
);

foreach ($products as $index => $row) {
    $products[$index]['price_range'] = product_price_range((int) $row['id']);
}

$viewId = (int) input('view', '0');
$view   = $viewId > 0 ? product_find($viewId) : null;
$editId = (int) input('edit', '0');
$edit   = $editId > 0 ? product_find($editId) : null;
$editVariantId = (int) input('edit_variant', '0');
$editVariant   = $editVariantId > 0 ? variant_find($editVariantId) : null;

$summary  = product_master_summary();
$import   = $tab === 'import' ? $currentImport() : null;
$seriesList = series_options();

$pageTitle    = 'Produk';
$pageSubtitle = 'Produk & Inventory';
layout_app_start($pageTitle, $pageSubtitle);
?>
<div class="page-intro">
    <span class="section-label">Produk &amp; Inventory</span>
    <h1>Produk</h1>
    <p>Master produk, varian (warna/ukuran), dan SKU. Satu varian = satu SKU, dan kode SKU
        dibuat otomatis. Harga di sini adalah <strong>harga jual referensi</strong>; stok dan HPP
        tidak disimpan di master.</p>
</div>

<div class="kpi-grid">
    <?php
    stat_card('Produk', (string) $summary['products'], $summary['products_active'] . ' aktif', 'brand', 'box');
    stat_card('Varian', (string) $summary['variants'], 'warna/ukuran', 'info', 'grid');
    stat_card('SKU', (string) $summary['skus'], $summary['skus_active'] . ' aktif', 'ok', 'check');
    stat_card('SKU tanpa harga', (string) $summary['skus_without_price'], 'harga referensi 0', 'warn', 'warn');
    ?>
</div>

<?php if ($canCreate): ?>
<div class="tabs">
    <a class="tabs__link <?= $tab === 'products' ? 'is-active' : '' ?>"
       href="<?= e(url('product.products')) ?>">Daftar produk</a>
    <a class="tabs__link <?= $tab === 'import' ? 'is-active' : '' ?>"
       href="<?= e(url('product.products', ['tab' => 'import'])) ?>">Impor master</a>
</div>
<?php endif; ?>

<?php if ($tab === 'import'): ?>
    <?php if ($import === null): ?>
        <div class="grid grid--sidebar">
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Unggah file master</div>
                        <div class="panel__sub">CSV atau XLSX · satu baris = satu varian/SKU</div>
                    </div>
                </div>
                <div class="panel__body stack">
                    <form method="post" action="<?= e(url('product.products', ['tab' => 'import'])) ?>"
                          enctype="multipart/form-data" class="stack">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="import_upload">
                        <div class="field">
                            <label for="imp-file">File master <span class="text-danger">*</span></label>
                            <input class="input" type="file" id="imp-file" name="file" required
                                   accept=".csv,.txt,.xlsx">
                            <span class="hint">Isi kolom: <?= e(implode(' · ', array_map(
                                fn($c) => $c['label'], master_import_columns()))) ?></span>
                        </div>
                        <button class="btn btn--primary" type="submit">
                            <?= icon('plus', 15) ?> Unggah &amp; baca
                        </button>
                    </form>

                    <div class="divider"></div>
                    <div class="row row--between row--wrap">
                        <div class="small muted">Belum punya file? Unduh template, isi, lalu unggah.</div>
                        <a class="btn btn--ghost btn--sm" href="<?= e(url('product.products', ['template' => 'csv'])) ?>">
                            Unduh template CSV
                        </a>
                    </div>
                </div>
            </section>

            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Cara kerja impor</div>
                        <div class="panel__sub">Aman diulang</div>
                    </div>
                </div>
                <div class="panel__body stack stack--sm">
                    <div class="alert alert--info">
                        <?= icon('info', 16) ?>
                        <div>Impor hanya <strong>membuat data yang belum ada</strong>. Baris yang sudah ada
                            (kode sama) dilewati dan data lama <strong>tidak diubah</strong>, sehingga
                            mengimpor file yang sama dua kali tidak menggandakan apa pun.</div>
                    </div>
                    <div class="section-label">Batasan pembaca file</div>
                    <ul class="small">
                        <?php foreach (sheet_limitations() as $note): ?>
                            <li><?= e($note) ?></li>
                        <?php endforeach; ?>
                    </ul>
                    <div class="auth-note">
                        <?= icon('shield', 16) ?>
                        <div>File disimpan sementara di folder data aplikasi (di luar folder publik),
                            hanya dibaca sebagai data, lalu dihapus setelah dikonfirmasi atau dibatalkan.</div>
                    </div>
                </div>
            </section>
        </div>
    <?php elseif (isset($import['error'])): ?>
        <section class="panel">
            <div class="panel__body">
                <div class="alert alert--danger"><?= icon('warn', 16) ?>
                    <div><?= e((string) $import['error']) ?></div></div>
                <form method="post" action="<?= e(url('product.products', ['tab' => 'import'])) ?>" class="inline-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="import_cancel">
                    <button class="btn btn--ghost" type="submit">Batalkan &amp; unggah file lain</button>
                </form>
            </div>
        </section>
    <?php else: ?>
        <?php
        $pv      = $import['preview'];
        $sum     = $pv['summary'];
        $mapInfo = $import['map'];
        $rows    = $pv['rows'];
        ?>
        <section class="panel">
            <div class="panel__head">
                <div>
                    <div class="panel__title">Pratinjau impor</div>
                    <div class="panel__sub"><?= e((string) $import['meta']['name']) ?> ·
                        pratinjau tidak menulis data apa pun</div>
                </div>
                <div class="panel__actions">
                    <form method="post" action="<?= e(url('product.products', ['tab' => 'import'])) ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="import_cancel">
                        <button class="btn btn--ghost btn--sm" type="submit">Batalkan</button>
                    </form>
                    <form method="post" action="<?= e(url('product.products', ['tab' => 'import'])) ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="import_apply">
                        <button class="btn btn--primary btn--sm" type="submit"
                                data-confirm="Impor <?= (int) $sum['new'] ?> baris baru sekarang?">
                            <?= icon('check', 15) ?> Konfirmasi impor (<?= (int) $sum['new'] ?>)
                        </button>
                    </form>
                </div>
            </div>

            <div class="panel__body stack">
                <div class="kpi-grid">
                    <?php
                    stat_card('Baris dibaca', (string) $sum['total'], 'dari file', 'brand', 'grid');
                    stat_card('Baru', (string) $sum['new'], 'akan dibuat', 'ok', 'plus');
                    stat_card('Sudah ada', (string) $sum['existing'], 'dilewati, tidak diubah', 'info', 'check');
                    stat_card('Error', (string) $sum['error'], 'perlu diperbaiki', 'danger', 'warn');
                    ?>
                </div>

                <div class="metrics">
                    <?php
                    metric('Series baru', (string) $sum['series_new']);
                    metric('Produk baru', (string) $sum['products_new']);
                    metric('Varian baru', (string) $sum['variants_new']);
                    metric('SKU baru', (string) $sum['skus_new']);
                    ?>
                </div>

                <?php if ($mapInfo['unknown']): ?>
                    <div class="alert alert--warning"><?= icon('info', 16) ?>
                        <div>Kolom tidak dikenali dan diabaikan:
                            <?= e(implode(', ', $mapInfo['unknown'])) ?></div></div>
                <?php endif; ?>
                <?php if (!empty($import['warnings'])): ?>
                    <div class="alert alert--warning"><?= icon('info', 16) ?>
                        <div><?= e(implode(' ', array_slice($import['warnings'], 0, 3))) ?></div></div>
                <?php endif; ?>
                <?php if ($pv['errors']): ?>
                    <div class="alert alert--danger"><?= icon('warn', 16) ?>
                        <div>
                            <strong>Baris yang tidak akan diimpor:</strong>
                            <ul class="small">
                                <?php foreach ($pv['errors'] as $message): ?><li><?= e($message) ?></li><?php endforeach; ?>
                            </ul>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="section-label">Rincian baris (maksimal 200 ditampilkan)</div>
                <div class="table-wrap">
                    <table class="table table--compact">
                        <thead>
                            <tr>
                                <th>Baris</th><th>Series</th><th>Produk</th><th>Varian</th>
                                <th class="cell-actions">Harga</th><th>Status</th><th>Keterangan</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach (array_slice($rows, 0, 200) as $row): ?>
                            <?php
                            $tone = match ($row['status']) {
                                'NEW'      => 'ok',
                                'EXISTING' => 'info',
                                default    => 'danger',
                            };
                            $label = match ($row['status']) {
                                'NEW'      => 'Baru',
                                'EXISTING' => 'Sudah ada',
                                default    => 'Error',
                            };
                            ?>
                            <tr>
                                <td class="small mono"><?= (int) $row['line'] ?></td>
                                <td class="small"><code><?= e((string) $row['series_code']) ?></code>
                                    <div class="muted"><?= e((string) $row['series_name']) ?></div></td>
                                <td class="small"><code><?= e((string) $row['product_code']) ?></code>
                                    <div class="muted"><?= e((string) $row['product_name']) ?></div>
                                    <?php if (($row['master_status'] ?? 'ACTIVE') !== 'ACTIVE'): ?>
                                        <?= badge('Nonaktif', 'muted') ?>
                                    <?php endif; ?></td>
                                <td class="small"><?= e($row['color'] !== '' ? $row['color'] : '—') ?>
                                    / <?= e($row['size'] !== '' ? $row['size'] : '—') ?>
                                    <div class="muted mono"><?= e((string) ($row['sku_code'] ?: 'SKU otomatis')) ?></div></td>
                                <td class="small"><?= e(fmt_minor((int) $row['price_minor'])) ?></td>
                                <td><?= badge($label, $tone) ?></td>
                                <td class="small muted"><?= e(implode(' ', $row['messages'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if (count($rows) === 0): ?>
                    <div class="empty">
                        <div class="empty__title">File tidak berisi baris data</div>
                        <div>Pastikan baris pertama adalah judul kolom dan baris berikutnya berisi data.</div>
                    </div>
                <?php endif; ?>
            </div>
        </section>
    <?php endif; ?>

<?php else: ?>
<div class="grid grid--sidebar">
    <section class="panel">
        <div class="panel__head">
            <div>
                <div class="panel__title">Daftar produk</div>
                <div class="panel__sub"><?= $total ?> produk<?= array_filter($filters) ? ' (terfilter)' : '' ?></div>
            </div>
            <?php if ($canCreate): ?>
                <div class="panel__actions">
                    <a class="btn btn--primary btn--sm" href="<?= e(url('product.products', ['new' => 1])) ?>">
                        <?= icon('plus', 15) ?> Produk baru
                    </a>
                </div>
            <?php endif; ?>
        </div>
        <div class="panel__body panel__body--tight" style="border-bottom:1px solid var(--border);">
            <?php
            render_filters('product.products', [
                ['key' => 'q', 'label' => 'Cari', 'placeholder' => 'Kode / nama produk / series'],
                ['key' => 'sr', 'label' => 'Series', 'type' => 'select', 'empty' => 'Semua series',
                    'options' => $seriesList],
                ['key' => 'st', 'label' => 'Status', 'type' => 'select', 'empty' => 'Semua status',
                    'options' => array_map(fn($s) => $s['label'], product_statuses())],
            ], $filters);
            ?>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Kode</th><th>Produk</th><th>Series</th>
                        <th class="cell-actions">Varian / SKU</th><th class="cell-actions">Harga referensi</th>
                        <th>Status</th><th class="cell-actions"></th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$products): ?>
                    <?php render_empty_row(7, 'Belum ada produk',
                        $canCreate ? 'Tambahkan produk baru, atau impor master lewat tab “Impor master”.'
                            : 'Minta pemilik menambahkan produk atau mengimpor master.'); ?>
                <?php endif; ?>
                <?php foreach ($products as $row): ?>
                    <tr>
                        <td><code><?= e((string) $row['code']) ?></code></td>
                        <td>
                            <strong><?= e((string) $row['name']) ?></strong>
                            <?php if (!empty($row['category'])): ?>
                                <div class="small muted"><?= e((string) $row['category']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="small"><?= e((string) ($row['series_name'] ?? '—')) ?></td>
                        <td class="small"><?= (int) $row['variant_count'] ?> varian ·
                            <?= (int) $row['sku_active'] ?>/<?= (int) $row['sku_count'] ?> SKU aktif</td>
                        <td class="small">
                            <?php if ($row['price_range'] === null): ?>
                                <span class="muted">belum ada SKU</span>
                            <?php elseif ($row['price_range']['min'] === $row['price_range']['max']): ?>
                                <?= e(fmt_minor($row['price_range']['min'])) ?>
                            <?php else: ?>
                                <?= e(fmt_minor($row['price_range']['min'])) ?> –
                                <?= e(fmt_minor($row['price_range']['max'])) ?>
                            <?php endif; ?>
                        </td>
                        <td><?= product_status_badge((string) $row['status']) ?></td>
                        <td class="cell-actions">
                            <a class="btn btn--ghost btn--sm"
                               href="<?= e(url('product.products', ['view' => $row['id']])) ?>">Buka</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php render_pagination('product.products', $pager['page'], $pager['pages'], $total, $filters); ?>
    </section>

    <div class="stack">
        <?php if ($canCreate && !$edit && !$view): ?>
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Tambah produk</div>
                        <div class="panel__sub">Varian &amp; SKU ditambahkan setelah produk dibuat</div>
                    </div>
                </div>
                <div class="panel__body">
                    <?php if (!$seriesList): ?>
                        <div class="alert alert--warning"><?= icon('warn', 16) ?>
                            <div>Belum ada series. <a href="<?= e(url('product.series', ['new' => 1])) ?>">Buat series
                                terlebih dahulu</a> — produk wajib punya series.</div></div>
                    <?php endif; ?>
                    <form method="post" action="<?= e(url('product.products')) ?>" class="stack" novalidate>
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="create">

                        <div class="field">
                            <label for="p-code">Kode produk <span class="text-danger">*</span></label>
                            <input class="input" type="text" id="p-code" name="code" required maxlength="32"
                                   placeholder="MC-0001" value="<?= e(old('code')) ?>">
                        </div>
                        <div class="field">
                            <label for="p-name">Nama produk <span class="text-danger">*</span></label>
                            <input class="input" type="text" id="p-name" name="name" required maxlength="120"
                                   value="<?= e(old('name')) ?>">
                        </div>
                        <div class="field">
                            <label for="p-series">Series <span class="text-danger">*</span></label>
                            <select class="select" id="p-series" name="series_id" required>
                                <option value="">— pilih series —</option>
                                <?php foreach ($seriesList as $id => $label): ?>
                                    <option value="<?= (int) $id ?>"
                                        <?= (int) old('series_id', '0') === (int) $id ? 'selected' : '' ?>>
                                        <?= e($label) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field">
                            <label for="p-category">Kategori (opsional)</label>
                            <input class="input" type="text" id="p-category" name="category" maxlength="60"
                                   list="p-category-list" value="<?= e(old('category')) ?>">
                            <datalist id="p-category-list">
                                <?php foreach (product_categories() as $category): ?>
                                    <option value="<?= e((string) $category) ?>"></option>
                                <?php endforeach; ?>
                            </datalist>
                        </div>
                        <div class="field">
                            <label for="p-status">Status</label>
                            <select class="select" id="p-status" name="status">
                                <?php foreach (product_statuses() as $code => $meta): ?>
                                    <option value="<?= e($code) ?>" <?= old('status', 'ACTIVE') === $code ? 'selected' : '' ?>>
                                        <?= e($meta['label']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <button class="btn btn--primary" type="submit"><?= icon('plus', 15) ?> Tambah produk</button>
                    </form>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($edit): ?>
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Ubah produk</div>
                        <div class="panel__sub"><code><?= e((string) $edit['code']) ?></code></div>
                    </div>
                    <div class="panel__actions">
                        <a class="btn btn--ghost btn--sm"
                           href="<?= e(url('product.products', ['view' => $edit['id']])) ?>">Batal</a>
                    </div>
                </div>
                <div class="panel__body">
                    <form method="post" action="<?= e(url('product.products')) ?>" class="stack" novalidate>
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="update">
                        <input type="hidden" name="product_id" value="<?= (int) $edit['id'] ?>">

                        <div class="field">
                            <label for="e-code">Kode produk <span class="text-danger">*</span></label>
                            <input class="input" type="text" id="e-code" name="code" required maxlength="32"
                                   value="<?= e((string) $edit['code']) ?>">
                            <span class="hint">Mengubah kode tidak mengubah kode SKU yang sudah ada.</span>
                        </div>
                        <div class="field">
                            <label for="e-name">Nama produk <span class="text-danger">*</span></label>
                            <input class="input" type="text" id="e-name" name="name" required maxlength="120"
                                   value="<?= e((string) $edit['name']) ?>">
                        </div>
                        <div class="field">
                            <label for="e-series">Series <span class="text-danger">*</span></label>
                            <select class="select" id="e-series" name="series_id" required>
                                <?php foreach ($seriesList as $id => $label): ?>
                                    <option value="<?= (int) $id ?>"
                                        <?= (int) $edit['series_id'] === (int) $id ? 'selected' : '' ?>>
                                        <?= e($label) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field">
                            <label for="e-category">Kategori (opsional)</label>
                            <input class="input" type="text" id="e-category" name="category" maxlength="60"
                                   value="<?= e((string) ($edit['category'] ?? '')) ?>">
                        </div>
                        <div class="field">
                            <label for="e-desc">Deskripsi (opsional)</label>
                            <textarea class="textarea" id="e-desc" name="description" rows="2"
                                      maxlength="500"><?= e((string) ($edit['description'] ?? '')) ?></textarea>
                        </div>
                        <div class="field">
                            <label for="e-status">Status</label>
                            <select class="select" id="e-status" name="status">
                                <?php foreach (product_statuses() as $code => $meta): ?>
                                    <option value="<?= e($code) ?>"
                                        <?= (string) $edit['status'] === $code ? 'selected' : '' ?>>
                                        <?= e($meta['label']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <button class="btn btn--primary" type="submit"><?= icon('check', 15) ?> Simpan perubahan</button>
                    </form>
                </div>
            </section>
        <?php endif; ?>

        <?php if (!$view && !$edit): ?>
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Ringkasan master</div>
                        <div class="panel__sub">Sumber: tabel master (bukan angka turunan)</div>
                    </div>
                </div>
                <div class="panel__body">
                    <div class="metrics">
                        <?php
                        metric('Series', (string) $summary['series'], $summary['series_active'] . ' aktif');
                        metric('Produk', (string) $summary['products'], $summary['products_active'] . ' aktif');
                        metric('Varian', (string) $summary['variants']);
                        metric('SKU', (string) $summary['skus'], $summary['skus_active'] . ' aktif');
                        metric('Varian tanpa SKU', (string) $summary['variants_without_sku'],
                            'harus 0 (1 varian = 1 SKU)');
                        ?>
                    </div>
                </div>
            </section>
        <?php endif; ?>
    </div>
</div>

<?php if ($view): ?>
    <?php
    $variants = product_variants((int) $view['id']);
    $price    = product_price_range((int) $view['id']);
    ?>
    <section class="panel" style="margin-top:18px;">
        <div class="panel__head">
            <div>
                <div class="panel__title"><?= e((string) $view['name']) ?></div>
                <div class="panel__sub">
                    <code><?= e((string) $view['code']) ?></code> ·
                    <?= e((string) ($view['series_name'] ?? '—')) ?> ·
                    <?= product_status_badge((string) $view['status']) ?>
                </div>
            </div>
            <div class="panel__actions">
                <?php if ($canEdit): ?>
                    <a class="btn btn--ghost btn--sm"
                       href="<?= e(url('product.products', ['edit' => $view['id']])) ?>">Ubah produk</a>
                <?php endif; ?>
                <?php if ($canDelete): ?>
                    <?php trash_delete_form('product.products', [], ['action' => 'delete', 'product_id' => (int) $view['id']],
                        'Hapus produk ini? Data akan masuk Sampah Data dan bisa dipulihkan.',
                        'Hapus',
                        'Produk tanpa varian dipindahkan ke Sampah Data. Bisa dipulihkan '
                        . TRASH_RETENTION_DAYS . ' hari.'); ?>
                <?php endif; ?>
                <a class="btn btn--ghost btn--sm" href="<?= e(url('product.products')) ?>">Tutup</a>
            </div>
        </div>
        <div class="panel__body stack">
            <div class="metrics">
                <?php
                metric('Varian', (string) count($variants), 'warna/ukuran');
                metric('SKU', (string) count($variants), '1 varian = 1 SKU');
                metric('Kategori', (string) ($view['category'] ?: '—'));
                metric('Harga referensi', $price === null ? '—'
                    : ($price['min'] === $price['max'] ? fmt_minor($price['min'])
                        : fmt_minor($price['min']) . ' – ' . fmt_minor($price['max'])));
                ?>
            </div>
            <?php if (!empty($view['description'])): ?>
                <div class="small muted"><?= e((string) $view['description']) ?></div>
            <?php endif; ?>

            <div class="section-label">Varian &amp; SKU (<?= count($variants) ?>)</div>
            <div class="table-wrap">
                <table class="table table--compact">
                    <thead>
                        <tr>
                            <th>Warna</th><th>Ukuran</th><th>SKU</th>
                            <th class="cell-actions">Harga referensi</th><th>Status</th>
                            <th class="cell-actions"></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (!$variants): ?>
                        <?php render_empty_row(6, 'Belum ada varian',
                            $canEdit ? 'Tambahkan varian pertama di formulir bawah — SKU dibuat otomatis.'
                                : 'Minta pemilik menambahkan varian.'); ?>
                    <?php endif; ?>
                    <?php foreach ($variants as $variant): ?>
                        <tr>
                            <td><?= e($variant['color'] !== '' ? (string) $variant['color'] : '—') ?></td>
                            <td><?= e($variant['size'] !== '' ? (string) $variant['size'] : '—') ?></td>
                            <td><code><?= e((string) ($variant['sku_code'] ?? '—')) ?></code></td>
                            <td class="small"><?= e(fmt_minor((int) ($variant['price_minor'] ?? 0))) ?></td>
                            <td><?= product_status_badge((string) $variant['status']) ?></td>
                            <td class="cell-actions">
                                <?php if ($canEdit): ?>
                                    <a class="btn btn--ghost btn--sm"
                                       href="<?= e(url('product.products', ['view' => $view['id'], 'edit_variant' => $variant['id']])) ?>">
                                        Ubah</a>
                                    <form method="post" action="<?= e(url('product.products')) ?>" class="inline-form">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="variant_toggle">
                                        <input type="hidden" name="variant_id" value="<?= (int) $variant['id'] ?>">
                                        <button class="btn btn--link btn--sm" type="submit">
                                            <?= $variant['status'] === 'ACTIVE' ? 'Nonaktifkan' : 'Aktifkan' ?>
                                        </button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($canEdit && $editVariant && (int) $editVariant['product_id'] === (int) $view['id']): ?>
                <div class="divider"></div>
                <form method="post" action="<?= e(url('product.products')) ?>" class="stack">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="variant_update">
                    <input type="hidden" name="variant_id" value="<?= (int) $editVariant['id'] ?>">
                    <input type="hidden" name="view" value="<?= (int) $view['id'] ?>">
                    <div class="section-label">Ubah varian <code><?= e((string) $editVariant['sku_code']) ?></code></div>
                    <div class="form-grid">
                        <div class="field">
                            <label for="ev-color">Warna</label>
                            <input class="input" type="text" id="ev-color" name="color" maxlength="40"
                                   value="<?= e((string) $editVariant['color']) ?>">
                        </div>
                        <div class="field">
                            <label for="ev-size">Ukuran</label>
                            <input class="input" type="text" id="ev-size" name="size" maxlength="40"
                                   value="<?= e((string) $editVariant['size']) ?>">
                        </div>
                        <div class="field">
                            <label for="ev-price">Harga jual referensi</label>
                            <input class="input" type="text" id="ev-price" name="price" inputmode="numeric"
                                   value="<?= e((string) round(((int) ($editVariant['price_minor'] ?? 0)) / 100)) ?>">
                            <span class="hint">Rupiah, contoh: 199000 atau 199.000</span>
                        </div>
                        <div class="field">
                            <label for="ev-status">Status</label>
                            <select class="select" id="ev-status" name="status">
                                <?php foreach (product_statuses() as $code => $meta): ?>
                                    <option value="<?= e($code) ?>"
                                        <?= (string) $editVariant['status'] === $code ? 'selected' : '' ?>>
                                        <?= e($meta['label']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="row">
                        <button class="btn btn--primary" type="submit"><?= icon('check', 15) ?> Simpan varian</button>
                        <a class="btn btn--link" href="<?= e(url('product.products', ['view' => $view['id']])) ?>">Batal</a>
                    </div>
                </form>
            <?php endif; ?>

            <?php if ($canEdit): ?>
                <div class="divider"></div>
                <form method="post" action="<?= e(url('product.products')) ?>" class="stack">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="variant_create">
                    <input type="hidden" name="product_id" value="<?= (int) $view['id'] ?>">
                    <input type="hidden" name="view" value="<?= (int) $view['id'] ?>">
                    <div class="section-label">Tambah varian</div>
                    <div class="form-grid form-grid--3">
                        <div class="field">
                            <label for="nv-color">Warna</label>
                            <input class="input" type="text" id="nv-color" name="color" maxlength="40"
                                   placeholder="HITAM" value="<?= e(old('color')) ?>">
                        </div>
                        <div class="field">
                            <label for="nv-size">Ukuran</label>
                            <input class="input" type="text" id="nv-size" name="size" maxlength="40"
                                   placeholder="M" value="<?= e(old('size')) ?>">
                        </div>
                        <div class="field">
                            <label for="nv-price">Harga jual referensi</label>
                            <input class="input" type="text" id="nv-price" name="price" inputmode="numeric"
                                   placeholder="199000" value="<?= e(old('price')) ?>">
                        </div>
                    </div>
                    <p class="small muted">Isi minimal salah satu warna/ukuran. Kode SKU dibuat otomatis
                        (mis. <code><?= e((string) $view['code']) ?>-HIT-M</code>).</p>
                    <button class="btn btn--primary" type="submit"><?= icon('plus', 15) ?> Tambah varian &amp; SKU</button>
                </form>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>
<?php endif; ?>
<?php
layout_app_end();

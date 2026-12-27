<?php
/**
 * Produksi (S3) — batch per produk, banyak SKU, penerimaan bertahap.
 *
 * Halaman ini HANYA mencatat hasil produksi (bagus/cacat/ditolak).
 * Tidak ada mutasi stok (modul Stok = S4) dan tidak ada transaksi keuangan
 * (biaya produksi dicatat di Keuangan → Pengeluaran).
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

$canCreate = can('production.batches', 'CREATE');
$canEdit   = can('production.batches', 'EDIT');
$canDelete = can('production.batches', 'DELETE');

$backTo = static function (array $params) {
    redirect_to('production.batches', $params);
};

// --- POST ----------------------------------------------------------------
if (is_post()) {
    csrf_guard();
    $action = (string) input('action', '');
    $batchId = (int) input('batch_id', '0');
    $keep    = $batchId > 0 ? ['view' => $batchId] : [];

    try {
        if ($action === 'create') {
            require_permission('production.batches', 'CREATE');
            $id = production_batch_create([
                'product_id'  => input_int('product_id'),
                'batch_date'  => input('batch_date', ''),
                'vendor_name' => input('vendor_name', ''),
                'target_qty'  => input('target_qty', ''),
                'note'        => input('note', ''),
                'targets'     => $_POST['targets'] ?? [],
            ], (string) input('start_now', '') === '1');

            flash('success', 'Batch produksi dibuat' . (input('start_now', '') === '1'
                ? ' dan langsung dimulai.' : ' (DRAF).'));
            $backTo(['view' => $id]);
        }

        if ($action === 'update') {
            require_permission('production.batches', 'EDIT');
            production_batch_update($batchId, [
                'product_id'  => input_int('product_id'),
                'batch_date'  => input('batch_date', ''),
                'vendor_name' => input('vendor_name', ''),
                'target_qty'  => input('target_qty', ''),
                'note'        => input('note', ''),
                'targets'     => $_POST['targets'] ?? [],
            ]);
            flash('success', 'Batch diperbarui.');
            $backTo($keep);
        }

        if ($action === 'start') {
            require_permission('production.batches', 'EDIT');
            production_batch_start($batchId);
            flash('success', 'Produksi dimulai. Penerimaan hasil sekarang bisa dicatat.');
            $backTo($keep);
        }

        if ($action === 'receive') {
            require_permission('production.batches', 'CREATE');
            $result = production_receipt_create($batchId, [
                'receipt_date' => input('receipt_date', ''),
                'note'         => input('note', ''),
                'items'        => $_POST['items'] ?? [],
            ]);
            flash('success', 'Penerimaan ' . $result['code'] . ' dicatat: ' . $result['total']
                . ' pcs. Stok belum berubah — stok dihitung di modul Stok.');
            $backTo($keep);
        }

        if ($action === 'delete_receipt') {
            require_permission('production.batches', 'DELETE');
            $receiptId = (int) input('receipt_id', '0');
            production_receipt_delete($receiptId, (string) input('delete_reason', ''));
            flash('success', 'Penerimaan dipindahkan ke Sampah Data (bisa dipulihkan selama batch '
                . 'masih berjalan). Stok tidak berubah.');
            $backTo($keep);
        }

        if ($action === 'complete') {
            require_permission('production.batches', 'EDIT');
            production_batch_complete($batchId);
            $hppPosted = false;
            if (input('post_auto_hpp', '') === '1') {
                $result = hpp_post_automatic_batch_cost($batchId);
                $hppPosted = count($result) > 0;
            }
            flash('success', 'Batch diselesaikan & terkunci.'
                . ($hppPosted ? ' HPP otomatis diposting per SKU.' : ''));
            $backTo($keep);
        }

        if ($action === 'save_cost') {
            require_permission('production.batches', 'EDIT');
            production_batch_cost_save($batchId, [
                'material' => (string) input('cost_material', ''),
                'labor' => (string) input('cost_labor', ''),
                'overhead' => (string) input('cost_overhead', ''),
                'shipping' => (string) input('cost_shipping', ''),
                'other' => (string) input('cost_other', ''),
                'note' => (string) input('cost_note', ''),
            ]);
            flash('success', 'Biaya batch disimpan untuk perhitungan HPP otomatis.');
            $backTo($keep);
        }

        if ($action === 'cancel') {
            require_permission('production.batches', 'EDIT');
            production_batch_cancel($batchId);
            flash('success', 'Batch dibatalkan.');
            $backTo($keep);
        }

        if ($action === 'delete') {
            require_permission('production.batches', 'DELETE');
            production_batch_delete($batchId, (string) input('delete_reason', ''));
            flash('success', 'Batch draf dipindahkan ke Sampah Data. Bisa dipulihkan dalam '
                . TRASH_RETENTION_DAYS . ' hari.');
            $backTo([]);
        }
    } catch (TrashException $e) {
        flash('error', $e->getMessage());
        redirect_to('settings.trash');
    } catch (ProductionException $e) {
        flash('error', $e->getMessage());
        $backTo($keep);
    } catch (Throwable $e) {
        error_log('[MOONCALLS NEXT] production: ' . $e->getMessage());
        flash('error', 'Data produksi gagal disimpan. Coba lagi.');
        $backTo($keep);
    }

    flash('error', 'Aksi tidak dikenali.');
    $backTo([]);
}

// --- Endpoint kecil: daftar SKU satu produk untuk form target batch --------
// (dipanggil JS saat produk dipilih; hanya membaca, tetap lewat pemeriksaan izin VIEW)
if (($_GET['skus_for'] ?? '') !== '') {
    $productId = (int) ($_GET['skus_for'] ?? 0);
    $product   = $productId > 0 ? product_find($productId) : null;

    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');

    if (!$product) {
        echo json_encode(['ok' => false, 'error' => 'Produk tidak ditemukan.', 'skus' => []]);
        exit;
    }

    $skus = [];
    foreach (production_sku_options($productId) as $skuId => $label) {
        $sku  = db_one("SELECT code FROM skus WHERE id = :id", [':id' => $skuId]);
        $vars = db_one(
            "SELECT v.color, v.size FROM skus s JOIN product_variants v ON v.id = s.variant_id WHERE s.id = :id",
            [':id' => $skuId]
        );
        $skus[] = [
            'id'     => (int) $skuId,
            'label'  => (string) $label,
            'code'   => (string) ($sku['code'] ?? ''),
            'variant' => trim(($vars['color'] ?? '') !== '' ? $vars['color'] : '—')
                . ' / ' . (($vars['size'] ?? '') !== '' ? $vars['size'] : '—'),
        ];
    }

    echo json_encode(['ok' => true, 'skus' => $skus]);
    exit;
}

// --- Data ----------------------------------------------------------------
$filters = [
    'q'  => filter_value('q'),
    'pr' => (string) input_int('pr'),
    'st' => filter_value('st', array_keys(production_statuses())),
];

// Daftar utama hanya menampilkan batch DRAF, BERJALAN, dan SELESAI.
// Batch DIBATALKAN tidak dihapus — datanya tetap di database dan tetap bisa dibuka
// lewat filter Status → "Dibatalkan (riwayat)" atau tautan langsung ?view=<id>.
$showCancelled = $filters['st'] === 'CANCELLED';

$where  = [];
$params = [];
if ($filters['q'] !== '') {
    $where[] = '(b.code LIKE :q OR b.vendor_name LIKE :q OR p.name LIKE :q OR p.code LIKE :q)';
    $params[':q'] = '%' . $filters['q'] . '%';
}
if ($filters['pr'] !== '' && (int) $filters['pr'] > 0) {
    $where[] = 'b.product_id = :pr';
    $params[':pr'] = (int) $filters['pr'];
}
if ($filters['st'] !== '') {
    $where[] = 'b.status = :st';
    $params[':st'] = $filters['st'];
} else {
    // Filter status kosong = daftar utama (tanpa batch dibatalkan).
    $where[] = "b.status <> 'CANCELLED'";
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$total = (int) db_value(
    "SELECT COUNT(*) FROM production_batches b JOIN products p ON p.id = b.product_id $whereSql",
    $params
);
$pager  = paginate($total, 20);
$batches = db_all(
    "SELECT b.*, p.code AS product_code, p.name AS product_name,
            (SELECT COALESCE(SUM(i.qty_good),0) FROM production_receipt_items i
                JOIN production_receipts r ON r.id = i.receipt_id
               WHERE r.batch_id = b.id) AS qty_good,
            (SELECT COALESCE(SUM(i.qty_defective),0) FROM production_receipt_items i
                JOIN production_receipts r ON r.id = i.receipt_id
               WHERE r.batch_id = b.id) AS qty_defective,
            (SELECT COALESCE(SUM(i.qty_rejected),0) FROM production_receipt_items i
                JOIN production_receipts r ON r.id = i.receipt_id
               WHERE r.batch_id = b.id) AS qty_rejected,
            (SELECT COUNT(*) FROM production_receipts r2 WHERE r2.batch_id = b.id) AS receipt_count
       FROM production_batches b
       JOIN products p ON p.id = b.product_id
       $whereSql
      ORDER BY b.batch_date DESC, b.id DESC
      LIMIT {$pager['perPage']} OFFSET {$pager['offset']}",
    $params
);

$viewId = (int) input('view', '0');
$view   = $viewId > 0 ? production_batch_find($viewId) : null;
$editId = (int) input('edit', '0');
$edit   = $editId > 0 ? production_batch_find($editId) : null;

$viewLines    = $view ? production_batch_lines($viewId) : [];
$viewSummary  = $view ? production_batch_summary($viewId) : null;
$viewReceipts = $view ? production_receipts($viewId) : [];
$viewTargets  = [];
if ($view) {
    foreach ($viewLines as $line) {
        if ((int) $line['target_qty'] > 0) {
            $viewTargets[(int) $line['sku_id']] = (int) $line['target_qty'];
        }
    }
}

$overview   = production_overview();
$counts     = master_counts();
$productOpts = production_product_options(true);

// SKU untuk form detail (hanya produk batch tersebut).
$skuOptions = $view ? production_sku_options((int) $view['product_id']) : [];

$pageTitle    = 'Produksi';
$pageSubtitle = 'Produk & Inventory';
layout_app_start($pageTitle, $pageSubtitle);
?>
<div class="page-intro">
    <span class="section-label">Produk &amp; Inventory</span>
    <h1>Produksi</h1>
    <p>Satu batch = satu produk, boleh berisi banyak SKU. Catat hasil secara bertahap:
        <strong>bagus</strong>, <strong>cacat</strong>, dan <strong>ditolak</strong>.
        Hanya barang bagus yang nantinya masuk stok jual; cacat &amp; ditolak tetap
        tercatat sebagai riwayat. Halaman ini <strong>tidak</strong> membuat transaksi
        keuangan — biaya produksi dicatat di Keuangan → Pengeluaran.</p>
</div>

<div class="kpi-grid">
    <?php
    $activeBatchTotal = (int) $overview['draft'] + (int) $overview['running'] + (int) $overview['completed'];
    stat_card('Batch produksi', (string) $activeBatchTotal,
        $overview['running'] . ' sedang berjalan'
            . ($overview['cancelled'] > 0 ? ' · ' . $overview['cancelled'] . ' dibatalkan' : ''),
        'brand', 'box');
    stat_card('Bagus (layak jual)', (string) $overview['good'], 'pcs dari seluruh penerimaan', 'ok', 'check');
    stat_card('Cacat', (string) $overview['defective'], 'pcs · tidak masuk stok jual', 'warn', 'warn');
    stat_card('Ditolak', (string) $overview['rejected'], 'pcs · tidak masuk stok jual', 'danger', 'close');
    ?>
</div>

<?php if ($counts['products'] === 0): ?>
    <div class="alert alert--info">
        <?= icon('info', 16) ?>
        <div>Belum ada produk di master. Produksi memakai master Produk/Varian/SKU —
            tambahkan produk dulu di <a href="<?= e(url('product.products')) ?>">Produk</a>
            (atau lewat impor master). Tidak ada data contoh yang dibuat otomatis.</div>
    </div>
<?php elseif (!$productOpts): ?>
    <div class="alert alert--warning">
        <?= icon('warn', 16) ?>
        <div>Tidak ada produk aktif yang punya SKU. Tambahkan varian/SKU pada
            <a href="<?= e(url('product.products')) ?>">Produk</a> sebelum membuat batch produksi.</div>
    </div>
<?php endif; ?>

<div class="grid grid--sidebar">
    <section class="panel">
        <div class="panel__head">
            <div>
                <div class="panel__title">Daftar batch</div>
                <div class="panel__sub"><?= $total ?> batch<?= array_filter($filters) ? ' (terfilter)' : '' ?><?= (!$showCancelled && $filters['st'] === '' && $overview['cancelled'] > 0) ? ' · ' . (int) $overview['cancelled'] . ' dibatalkan disembunyikan' : '' ?></div>
            </div>
        </div>
        <div class="panel__body panel__body--tight" style="border-bottom:1px solid var(--border);">
            <?php
            $statusFilterOptions = array_map(fn($s) => $s['label'], production_statuses());
            $statusFilterOptions['CANCELLED'] = 'Dibatalkan (riwayat)';
            render_filters('production.batches', [
                ['key' => 'q', 'label' => 'Cari', 'placeholder' => 'Kode batch / vendor / produk'],
                ['key' => 'pr', 'label' => 'Produk', 'type' => 'select', 'empty' => 'Semua produk',
                    'options' => $productOpts],
                ['key' => 'st', 'label' => 'Status', 'type' => 'select',
                    'empty' => 'Aktif (Draf / Berjalan / Selesai)',
                    'options' => $statusFilterOptions],
            ], $filters);
            ?>
            <?php if ($showCancelled): ?>
                <div class="small muted" style="margin:10px 0 0;">
                    Menampilkan batch berstatus <strong>Dibatalkan</strong> (riwayat) — tidak termasuk daftar utama.
                    <a href="<?= e(url('production.batches')) ?>">Kembali ke daftar utama</a>
                </div>
            <?php elseif ($filters['st'] === '' && $overview['cancelled'] > 0): ?>
                <div class="small muted" style="margin:10px 0 0;">
                    <?= (int) $overview['cancelled'] ?> batch berstatus dibatalkan tidak ditampilkan —
                    <a href="<?= e(url('production.batches', ['st' => 'CANCELLED'])) ?>">lihat riwayat batch dibatalkan</a>.
                </div>
            <?php endif; ?>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Batch</th><th>Produk</th><th>Tanggal</th>
                        <th class="cell-actions">Target</th>
                        <th class="cell-actions">Bagus / Cacat / Ditolak</th>
                        <th>Status</th><th class="cell-actions"></th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$batches): ?>
                    <?php
                    $emptyTitle = ($filters['st'] === '' && $overview['cancelled'] > 0)
                        ? 'Tidak ada batch aktif' : 'Belum ada batch produksi';
                    $emptyText = ($filters['st'] === '' && $overview['cancelled'] > 0)
                        ? 'Semua batch yang ada berstatus dibatalkan — buka lewat filter Status → "Dibatalkan (riwayat)".'
                        : ($productOpts ? 'Buat batch pertama pada panel di samping.' : 'Tambahkan produk & SKU lebih dulu.');
                    render_empty_row(7, $emptyTitle, $emptyText);
                    ?>
                <?php endif; ?>
                <?php foreach ($batches as $row): ?>
                    <tr>
                        <td><code><?= e((string) $row['code']) ?></code>
                            <?php if ((int) $row['receipt_count'] > 0): ?>
                                <div class="small muted"><?= (int) $row['receipt_count'] ?> penerimaan</div>
                            <?php endif; ?></td>
                        <td>
                            <strong><?= e((string) $row['product_name']) ?></strong>
                            <div class="small muted"><code><?= e((string) $row['product_code']) ?></code></div>
                        </td>
                        <td class="small"><?= e(fmt_date($row['batch_date'])) ?>
                            <?php if (!empty($row['vendor_name'])): ?>
                                <div class="muted"><?= e((string) $row['vendor_name']) ?></div>
                            <?php endif; ?></td>
                        <td class="small cell-actions"><?= (int) $row['target_qty'] ?> pcs</td>
                        <td class="small cell-actions">
                            <strong><?= (int) $row['qty_good'] ?></strong> bagus ·
                            <?= (int) $row['qty_defective'] ?> cacat ·
                            <?= (int) $row['qty_rejected'] ?> ditolak
                        </td>
                        <td><?= production_status_badge((string) $row['status']) ?></td>
                        <td class="cell-actions">
                            <a class="btn btn--ghost btn--sm"
                               href="<?= e(url('production.batches', ['view' => $row['id']])) ?>">Buka</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php render_pagination('production.batches', $pager['page'], $pager['pages'], $total, $filters); ?>
    </section>

    <div class="stack">
        <?php if ($edit): ?>
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Ubah batch</div>
                        <div class="panel__sub"><code><?= e((string) $edit['code']) ?></code> · masih DRAF</div>
                    </div>
                    <div class="panel__actions">
                        <a class="btn btn--ghost btn--sm"
                           href="<?= e(url('production.batches', ['view' => $edit['id']])) ?>">Batal</a>
                    </div>
                </div>
                <div class="panel__body">
                    <?php
                    $formAction = 'update';
                    $formBatch  = $edit;
                    $formSkuOptions = production_sku_options((int) $edit['product_id'], false);
                    $formTargets = [];
                    foreach (db_all("SELECT sku_id, target_qty FROM production_batch_targets WHERE batch_id = :b",
                        [':b' => (int) $edit['id']]) as $row) {
                        $formTargets[(int) $row['sku_id']] = (int) $row['target_qty'];
                    }
                    $productsLocked = true;
                    require APP_ROOT . '/pages/production/_form.php';
                    ?>
                </div>
            </section>
        <?php elseif ($canCreate): ?>
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Buat batch produksi</div>
                        <div class="panel__sub">Satu produk · target per SKU opsional</div>
                    </div>
                </div>
                <div class="panel__body">
                    <?php if (!$productOpts): ?>
                        <div class="empty">
                            <div class="empty__title">Belum bisa membuat batch</div>
                            <div>Butuh minimal satu produk aktif dengan SKU.</div>
                        </div>
                    <?php else: ?>
                        <?php
                        $formAction = 'create';
                        $formBatch  = null;
                        $formSkuOptions = [];
                        $formTargets = [];
                        $productsLocked = false;
                        require APP_ROOT . '/pages/production/_form.php';
                        ?>
                    <?php endif; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if (!$view): ?>
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Ringkasan produksi</div>
                        <div class="panel__sub">Semua angka dihitung dari penerimaan</div>
                    </div>
                </div>
                <div class="panel__body">
                    <div class="metrics">
                        <?php
                        metric('Draf', (string) $overview['draft'], 'belum dimulai');
                        metric('Berjalan', (string) $overview['running'], 'bisa menerima hasil');
                        metric('Selesai', (string) $overview['completed'], 'terkunci');
                        metric('Dibatalkan', (string) $overview['cancelled'], 'riwayat · tidak di daftar utama');
                        metric('Total bagus', (string) $overview['good'], 'layak jual');
                        metric('Total cacat + ditolak',
                            (string) ($overview['defective'] + $overview['rejected']), 'tidak masuk stok jual');
                        ?>
                    </div>
                </div>
            </section>
        <?php endif; ?>
    </div>
</div>

<?php if ($view): ?>
    <?php
    $isDraft   = $view['status'] === 'DRAFT';
    $isRunning = $view['status'] === 'IN_PROGRESS';
    $isDone    = $view['status'] === 'COMPLETED';
    $overTarget = $viewSummary['qty_total'] > (int) $view['target_qty'];
    ?>
    <section class="panel" style="margin-top:18px;">
        <div class="panel__head">
            <div>
                <div class="panel__title">Batch <?= e((string) $view['code']) ?></div>
                <div class="panel__sub">
                    <?= e((string) $view['product_name']) ?> ·
                    <code><?= e((string) $view['product_code']) ?></code> ·
                    <?= production_status_badge((string) $view['status']) ?>
                </div>
            </div>
            <div class="panel__actions">
                <?php if ($isDraft && $canEdit): ?>
                    <a class="btn btn--ghost btn--sm"
                       href="<?= e(url('production.batches', ['edit' => $view['id']])) ?>">Ubah</a>
                    <form method="post" action="<?= e(url('production.batches', ['view' => $view['id']])) ?>" class="inline-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="start">
                        <input type="hidden" name="batch_id" value="<?= (int) $view['id'] ?>">
                        <button class="btn btn--primary btn--sm" type="submit">
                            <?= icon('check', 15) ?> Mulai produksi
                        </button>
                    </form>
                <?php endif; ?>
                <?php if ($isRunning && $canEdit): ?>
                    <form method="post" action="<?= e(url('production.batches', ['view' => $view['id']])) ?>" class="inline-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="complete">
                        <input type="hidden" name="batch_id" value="<?= (int) $view['id'] ?>">
                        <label class="small"><input type="checkbox" name="post_auto_hpp" value="1" checked>
                            Posting HPP otomatis dari biaya batch</label>
                        <button class="btn btn--primary btn--sm" type="submit"
                                data-confirm="Selesaikan batch ini? Setelah selesai, batch terkunci dan tidak bisa diubah lagi.">
                            <?= icon('check', 15) ?> Selesaikan &amp; kunci
                        </button>
                    </form>
                <?php endif; ?>
                <?php if (($isDraft || $isRunning) && $canEdit && $viewSummary['receipt_count'] === 0): ?>
                    <form method="post" action="<?= e(url('production.batches', ['view' => $view['id']])) ?>" class="inline-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="cancel">
                        <input type="hidden" name="batch_id" value="<?= (int) $view['id'] ?>">
                        <button class="btn btn--ghost btn--sm" type="submit"
                                data-confirm="Batalkan batch ini?">Batalkan</button>
                    </form>
                <?php endif; ?>
                <?php if ($isDraft && $canDelete): ?>
                    <?php trash_delete_form('production.batches', ['view' => (int) $view['id']],
                        ['action' => 'delete', 'batch_id' => (int) $view['id']],
                        'Hapus batch draf ini? Data akan masuk Sampah Data dan bisa dipulihkan.',
                        'Hapus',
                        'Batch draf dipindahkan ke Sampah Data beserta target per SKU. '
                        . 'Bisa dipulihkan ' . TRASH_RETENTION_DAYS . ' hari.'); ?>
                <?php endif; ?>
                <a class="btn btn--ghost btn--sm" href="<?= e(url('production.batches')) ?>">Tutup</a>
            </div>
        </div>
        <div class="panel__body stack">
            <div class="metrics">
                <?php
                metric('Tanggal', fmt_date((string) $view['batch_date']));
                metric('Vendor / konveksi', (string) ($view['vendor_name'] ?: '—'));
                metric('Target produksi', (int) $view['target_qty'] . ' pcs',
                    $viewSummary['target_sku'] > 0 ? 'target per SKU ' . $viewSummary['target_sku'] . ' pcs' : '');
                metric('Diterima (bagus)', (string) $viewSummary['qty_good'] . ' pcs', 'layak jual');
                metric('Cacat', (string) $viewSummary['qty_defective'] . ' pcs', 'tidak masuk stok jual');
                metric('Ditolak', (string) $viewSummary['qty_rejected'] . ' pcs', 'tidak masuk stok jual');
                metric('Penerimaan', (string) $viewSummary['receipt_count'] . '×',
                    $isDone ? 'batch terkunci' : 'boleh bertahap');
                ?>
            </div>

            <?php if ($overTarget): ?>
                <div class="alert alert--warning">
                    <?= icon('warn', 16) ?>
                    <div>Hasil diterima (<?= $viewSummary['qty_total'] ?> pcs) melebihi target
                        (<?= (int) $view['target_qty'] ?> pcs). Ini diizinkan (kenyataan produksi),
                        hanya ditandai agar terlihat.</div>
                </div>
            <?php endif; ?>

            <?php if ($isDone): ?>
                <div class="alert alert--success">
                    <?= icon('check', 16) ?>
                    <div>Batch <strong>selesai &amp; terkunci</strong>. Hanya
                        <strong><?= $viewSummary['qty_good'] ?> pcs bagus</strong> yang layak jual;
                        cacat &amp; ditolak tercatat sebagai riwayat dan tidak menambah stok.</div>
                </div>
            <?php elseif ($isDraft): ?>
                <div class="alert alert--info">
                    <?= icon('info', 16) ?>
                    <div>Batch masih <strong>draf</strong>. Target per SKU masih bisa diubah.
                        Tekan <strong>Mulai produksi</strong> untuk mulai mencatat hasil.</div>
                </div>
            <?php endif; ?>

            <?php $batchCost = production_batch_cost_find((int) $view['id']); ?>
            <?php if (!$isDone): ?>
                <section class="panel" style="margin-top:12px;">
                    <div class="panel__head"><div>
                        <div class="panel__title">Biaya batch untuk HPP otomatis</div>
                        <div class="panel__sub">Total biaya dialokasikan proporsional terhadap qty bagus per SKU.</div>
                    </div></div>
                    <div class="panel__body">
                        <form method="post" action="<?= e(url('production.batches', ['view' => $view['id']])) ?>" class="form-grid">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="save_cost">
                            <input type="hidden" name="batch_id" value="<?= (int) $view['id'] ?>">
                            <?php
                            $costFields = [
                                'cost_material' => 'material_minor',
                                'cost_labor' => 'labor_minor',
                                'cost_overhead' => 'overhead_minor',
                                'cost_shipping' => 'shipping_minor',
                                'cost_other' => 'other_minor',
                            ];
                            $costLabels = [
                                'cost_material' => 'Bahan baku',
                                'cost_labor' => 'Tenaga kerja',
                                'cost_overhead' => 'Overhead',
                                'cost_shipping' => 'Pengiriman bahan',
                                'cost_other' => 'Biaya lain',
                            ];
                            foreach ($costFields as $field => $column):
                                $minor = (int) (($batchCost[$column] ?? 0));
                            ?>
                                <div class="field">
                                    <label for="<?= e($field) ?>"><?= e($costLabels[$field]) ?> (Rp)</label>
                                    <input class="input" id="<?= e($field) ?>" name="<?= e($field) ?>" type="text"
                                           value="<?= e((string) ($minor / 100)) ?>">
                                </div>
                            <?php endforeach; ?>
                            <div class="field">
                                <label for="cost-note">Catatan</label>
                                <input class="input" id="cost-note" name="cost_note" type="text"
                                       value="<?= e((string) ($batchCost['note'] ?? '')) ?>">
                            </div>
                            <button class="btn btn--primary" type="submit">Simpan biaya batch</button>
                        </form>
                    </div>
                </section>
            <?php endif; ?>

            <div class="section-label">Target &amp; hasil per SKU</div>
            <div class="table-wrap">
                <table class="table table--compact">
                    <thead>
                        <tr>
                            <th>SKU</th><th>Warna / Ukuran</th>
                            <th class="cell-actions">Target</th>
                            <th class="cell-actions">Bagus</th>
                            <th class="cell-actions">Cacat</th>
                            <th class="cell-actions">Ditolak</th>
                            <th class="cell-actions">Sisa target</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (!$viewLines): ?>
                        <?php render_empty_row(7, 'Belum ada SKU target',
                            $isDraft ? 'Isi target per SKU lewat tombol Ubah, atau langsung catat hasil saat produksi berjalan.'
                                : 'Belum ada hasil yang dicatat untuk batch ini.'); ?>
                    <?php endif; ?>
                    <?php foreach ($viewLines as $line): ?>
                        <?php
                        $target = (int) $line['target_qty'];
                        $good   = (int) $line['qty_good'];
                        $remain = $target > 0 ? max(0, $target - $good) : 0;
                        ?>
                        <tr>
                            <td><code><?= e((string) $line['sku_code']) ?></code></td>
                            <td class="small"><?= e($line['color'] !== '' ? (string) $line['color'] : '—') ?>
                                / <?= e($line['size'] !== '' ? (string) $line['size'] : '—') ?></td>
                            <td class="small cell-actions"><?= $target > 0 ? $target : '—' ?></td>
                            <td class="small cell-actions"><strong><?= $good ?></strong></td>
                            <td class="small cell-actions"><?= (int) $line['qty_defective'] ?></td>
                            <td class="small cell-actions"><?= (int) $line['qty_rejected'] ?></td>
                            <td class="small cell-actions"><?= $target > 0 ? $remain : '—' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                    <?php if ($viewLines): ?>
                        <tfoot>
                            <tr>
                                <th colspan="2">Total</th>
                                <th class="cell-actions"><?= $viewSummary['target_sku'] > 0 ? $viewSummary['target_sku'] : '—' ?></th>
                                <th class="cell-actions"><?= $viewSummary['qty_good'] ?></th>
                                <th class="cell-actions"><?= $viewSummary['qty_defective'] ?></th>
                                <th class="cell-actions"><?= $viewSummary['qty_rejected'] ?></th>
                                <th class="cell-actions">—</th>
                            </tr>
                        </tfoot>
                    <?php endif; ?>
                </table>
            </div>

            <?php if ($isRunning && $canCreate): ?>
                <div class="divider"></div>
                <form method="post" action="<?= e(url('production.batches', ['view' => $view['id']])) ?>" class="stack">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="receive">
                    <input type="hidden" name="batch_id" value="<?= (int) $view['id'] ?>">
                    <div class="section-label">Catat penerimaan hasil</div>
                    <div class="form-grid form-grid--3">
                        <div class="field">
                            <label for="rc-date">Tanggal terima <span class="text-danger">*</span></label>
                            <input class="input" type="date" id="rc-date" name="receipt_date" required
                                   value="<?= e(date('Y-m-d')) ?>">
                        </div>
                        <div class="field field--full">
                            <label for="rc-note">Catatan (opsional)</label>
                            <input class="input" type="text" id="rc-note" name="note" maxlength="500"
                                   placeholder="mis. kiriman kedua dari konveksi">
                        </div>
                    </div>
                    <div class="table-wrap">
                        <table class="table table--compact">
                            <thead>
                                <tr>
                                    <th>SKU</th><th>Warna / Ukuran</th>
                                    <th class="cell-actions">Bagus</th>
                                    <th class="cell-actions">Cacat</th>
                                    <th class="cell-actions">Ditolak</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($skuOptions as $skuId => $skuLabel): ?>
                                <?php
                                $line = null;
                                foreach ($viewLines as $candidate) {
                                    if ((int) $candidate['sku_id'] === (int) $skuId) {
                                        $line = $candidate;
                                        break;
                                    }
                                }
                                ?>
                                <tr>
                                    <td><code><?= e((string) ($line['sku_code'] ?? '')) ?></code></td>
                                    <td class="small"><?= e((string) $skuLabel) ?></td>
                                    <td class="cell-actions">
                                        <input class="input" type="number" min="0" step="1" inputmode="numeric"
                                               style="width:88px;text-align:right"
                                               name="items[<?= (int) $skuId ?>][good]" value="0"
                                               aria-label="Bagus <?= e((string) $skuLabel) ?>">
                                    </td>
                                    <td class="cell-actions">
                                        <input class="input" type="number" min="0" step="1" inputmode="numeric"
                                               style="width:88px;text-align:right"
                                               name="items[<?= (int) $skuId ?>][defective]" value="0"
                                               aria-label="Cacat <?= e((string) $skuLabel) ?>">
                                    </td>
                                    <td class="cell-actions">
                                        <input class="input" type="number" min="0" step="1" inputmode="numeric"
                                               style="width:88px;text-align:right"
                                               name="items[<?= (int) $skuId ?>][rejected]" value="0"
                                               aria-label="Ditolak <?= e((string) $skuLabel) ?>">
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <p class="small muted">Isi minimal satu angka. Baris yang semua 0 diabaikan.
                        Jumlah bagus = yang nantinya layak jual; cacat &amp; ditolak hanya menjadi riwayat.</p>
                    <button class="btn btn--primary" type="submit">
                        <?= icon('plus', 15) ?> Simpan penerimaan
                    </button>
                </form>
            <?php endif; ?>

            <div class="divider"></div>
            <div class="section-label">Riwayat penerimaan (<?= count($viewReceipts) ?>)</div>
            <?php if (!$viewReceipts): ?>
                <div class="empty">
                    <div class="empty__title">Belum ada penerimaan</div>
                    <div><?= $isDraft ? 'Mulai produksi dulu untuk mencatat hasil.'
                        : 'Catat penerimaan pertama lewat formulir di atas.' ?></div>
                </div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table table--compact">
                        <thead>
                            <tr><th>Penerimaan</th><th>Tanggal</th><th>Rincian</th>
                                <th class="cell-actions">Total</th><th class="cell-actions"></th></tr>
                        </thead>
                        <tbody>
                        <?php foreach ($viewReceipts as $receipt): ?>
                            <tr>
                                <td><code><?= e((string) $receipt['code']) ?></code>
                                    <?php if (!empty($receipt['note'])): ?>
                                        <div class="small muted"><?= e((string) $receipt['note']) ?></div>
                                    <?php endif; ?></td>
                                <td class="small"><?= e(fmt_date((string) $receipt['receipt_date'])) ?></td>
                                <td class="small">
                                    <?php foreach ($receipt['items'] as $item): ?>
                                        <div>
                                            <code><?= e((string) $item['sku_code']) ?></code>:
                                            <?= (int) $item['qty_good'] ?> bagus,
                                            <?= (int) $item['qty_defective'] ?> cacat,
                                            <?= (int) $item['qty_rejected'] ?> ditolak
                                        </div>
                                    <?php endforeach; ?>
                                </td>
                                <td class="small cell-actions"><?= (int) $receipt['total'] ?> pcs</td>
                                <td class="cell-actions">
                                    <?php if ($isRunning && $canDelete): ?>
                                        <?php trash_delete_form('production.batches', ['view' => (int) $view['id']],
                                            ['action' => 'delete_receipt', 'batch_id' => (int) $view['id'],
                                             'receipt_id' => (int) $receipt['id']],
                                            'Batalkan penerimaan ini? Data masuk Sampah Data dan bisa dipulihkan.',
                                            'Batalkan',
                                            'Penerimaan dipindahkan ke Sampah Data. Stok tidak pernah tersentuh '
                                            . 'oleh pembatalan ini.', 'link'); ?>
                                    <?php elseif ($isDone): ?>
                                        <span class="small muted">terkunci</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <?php if (!empty($view['note'])): ?>
                <div class="auth-note">
                    <?= icon('info', 16) ?>
                    <div><?= e((string) $view['note']) ?></div>
                </div>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>
<?php
layout_app_end();

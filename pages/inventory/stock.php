<?php
/**
 * Stok (S4) — saldo per SKU & per batch produksi, FIFO, riwayat, penyesuaian.
 *
 * Semua angka di halaman ini DITURUNKAN dari stock_ledger (tidak ada stok tersimpan).
 * Stok masuk hanya dari penerimaan produksi GOOD; halaman ini tidak pernah menambah
 * stok sendiri kecuali lewat dokumen penyesuaian beralasan.
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

$canAdjust = can('inventory.stock', 'EDIT');
$canSync   = can('inventory.stock', 'CREATE');

// Tab "Transfer HomeStore" (S5) punya halaman sendiri; navigasi tetap 5 item (§22).
if (filter_value('tab', ['transfer']) === 'transfer') {
    require APP_ROOT . '/pages/inventory/_transfer.php';
    exit;
}

$backTo = static function (array $params = []): never {
    redirect_to('inventory.stock', $params);
};

// --- POST ----------------------------------------------------------------
if (is_post()) {
    csrf_guard();
    $action = (string) input('action', '');
    $keep   = array_filter([
        'loc'  => filter_value('loc', array_keys(stock_locations())) ?: null,
        'view' => input('view', '') ?: null,
        'q'    => input('q', '') ?: null,
        'pr'   => input('pr', '') ?: null,
        'st'   => input('st', '') ?: null,
        'from' => input('from', '') ?: null,
        'to'   => input('to', '') ?: null,
    ]);

    try {
        if ($action === 'adjust') {
            require_permission('inventory.stock', 'EDIT');
            $result = stock_adjustment_create([
                'sku_id'          => input_int('sku_id'),
                'location'        => input('location',
                    (string) (filter_value('loc', array_keys(stock_locations())) ?: 'WAREHOUSE')),
                'direction'       => input('direction', 'REMOVE'),
                'batch_id'        => input_int('batch_id'),
                'reason'          => input('reason', ''),
                'qty'             => input('qty', ''),
                'adjustment_date' => input('adjustment_date', ''),
                'note'            => input('note', ''),
            ]);

            $detail = $result['direction'] === 'ADD'
                ? 'ditambah ke batch asal'
                : 'diambil FIFO dari ' . count($result['consumed']) . ' batch ('
                    . implode(', ', array_map(
                        fn($c) => ($c['batch_code'] ?? ('#' . $c['batch_id'])) . ' ' . $c['qty'] . ' pcs',
                        $result['consumed']
                    )) . ')';

            flash('success', 'Penyesuaian ' . $result['code'] . ' dicatat: '
                . ($result['direction'] === 'ADD' ? '+' : '−') . $result['qty'] . ' pcs — ' . $detail . '.');
            $backTo($keep);
        }

        if ($action === 'sync') {
            require_permission('inventory.stock', 'CREATE');
            $pending = stock_unposted_batches();
            if (!$pending) {
                flash('success', 'Semua penerimaan produksi GOOD sudah tercatat di stok.');
                $backTo($keep);
            }

            $totalPosted = 0;
            $totalQty    = 0;
            foreach ($pending as $batch) {
                $result = stock_post_production_batch((int) $batch['id']);
                $totalPosted += $result['posted'];
                $totalQty    += array_sum(array_map(fn($r) => (int) $r['qty'], $result['rows']));
            }

            audit_log('STOCK_SYNC_PRODUCTION', 'inventory.stock', null,
                'Sinkronisasi stok dari ' . count($pending) . ' batch selesai: '
                . $totalPosted . ' baris, ' . $totalQty . ' pcs GOOD');

            flash('success', 'Sinkronisasi selesai: ' . $totalPosted . ' SKU, ' . $totalQty
                . ' pcs dari ' . count($pending) . ' batch.');
            $backTo($keep);
        }
    } catch (StockException $e) {
        flash('error', $e->getMessage());
        $backTo($keep);
    } catch (ProductionException $e) {
        flash('error', $e->getMessage());
        $backTo($keep);
    } catch (Throwable $e) {
        error_log('[MOONCALLS NEXT] stock: ' . $e->getMessage());
        flash('error', 'Data stok gagal disimpan. Coba lagi.');
        $backTo($keep);
    }

    flash('error', 'Aksi tidak dikenali.');
    $backTo($keep);
}

// --- Filter & data -------------------------------------------------------
$location = (string) filter_value('loc', array_keys(stock_locations()));
if ($location === '') {
    $location = 'WAREHOUSE';
}

$filters = [
    'q'          => filter_value('q'),
    'product_id' => (int) input('pr', '0'),
    'stock'      => filter_value('st', ['available', 'empty']),
    'location'   => $location,
];

$skuRows   = array_values(array_filter(stock_sku_rows($filters), fn($r) => true));
$overview  = stock_overview($location);
$unposted  = $canSync ? stock_unposted_batches() : [];

// Produk yang boleh dipilih di filter (hanya yang punya riwayat stok).
$filterProducts = [];
foreach ($skuRows as $row) {
    $filterProducts[(int) $row['product_id']] = $row['product_name'];
}
asort($filterProducts);

$viewSkuId = (int) input('view', '0');
$viewSku   = null;
if ($viewSkuId > 0) {
    $viewSku = db_one(
        "SELECT s.*, s.code AS sku_code, p.name AS product_name, p.code AS product_code,
                ps.name AS series_name,
                v.color, v.size
           FROM skus s
           JOIN products p ON p.id = s.product_id
           JOIN product_variants v ON v.id = s.variant_id
           LEFT JOIN product_series ps ON ps.id = p.series_id
          WHERE s.id = :id",
        [':id' => $viewSkuId]
    );
}

$batchRows  = $viewSku ? stock_batch_balances($viewSkuId, $location) : [];
$skuStock   = $viewSku ? stock_balance($viewSkuId, $location) : 0;

// Riwayat: satu panel untuk semua SKU (bisa juga difokuskan ke satu SKU).
$period = stock_period_filters();
$historyFilters = [
    'q'        => filter_value('hq'),
    'sku_id'   => $viewSkuId > 0 ? $viewSkuId : 0,
    'movement' => filter_value('mv', array_keys(stock_movement_types())),
    'from'     => $period['from'],
    'to'       => $period['to'],
    'location' => $location,
];

$historyTotal = stock_movement_count($historyFilters);
$historyPager = paginate($historyTotal, 25);
$historyRows  = stock_movements($historyFilters, $historyPager['perPage'], $historyPager['offset']);

$adjustmentOptions = $canAdjust ? stock_sku_options(false, $location) : [];
$batchOptions      = $viewSku && $canAdjust ? stock_batch_options($viewSkuId) : [];

$pageTitle    = 'Stok';
$pageSubtitle = 'Produk & Inventory';
layout_app_start($pageTitle, $pageSubtitle);
?>
<div class="page-intro">
    <span class="section-label">Produk &amp; Inventory</span>
    <h1>Stok</h1>
    <p>Stok dihitung dari <strong>ledger pergerakan</strong>, bukan angka yang bisa diedit:
        saldo = total masuk − total keluar. Stok hanya bertambah dari
        <strong>penerimaan produksi berkondisi bagus</strong>; cacat &amp; ditolak tidak pernah
        masuk stok. Pengeluaran memakai <strong>FIFO</strong> (batch tertua lebih dulu).</p>
</div>

<div class="tabs">
    <a class="tabs__link is-active" href="<?= e(url('inventory.stock', ['loc' => $location])) ?>">
        Saldo &amp; Riwayat</a>
    <?php if (can('inventory.stock', 'VIEW')): ?>
        <a class="tabs__link" href="<?= e(url('inventory.stock', ['tab' => 'transfer'])) ?>">
            Transfer HomeStore</a>
    <?php endif; ?>
</div>

<div class="kpi-grid">
    <?php
    stat_card('Stok tersedia', fmt_number((float) $overview['on_hand']) . ' pcs',
        'seluruh SKU di ' . stock_location_label($location), 'brand', 'box');
    stat_card('SKU berstok', (string) $overview['skus_with_stock'],
        'dari ' . $overview['skus'] . ' SKU punya riwayat', 'ok', 'check');
    stat_card('Total masuk / keluar',
        fmt_number((float) $overview['qty_in']) . ' / ' . fmt_number((float) $overview['qty_out']),
        'sejak awal', 'info', 'history');
    stat_card('Batch & penyesuaian',
        (string) $overview['batches'] . ' / ' . (string) $overview['adjustments'],
        'batch asal · dokumen koreksi', 'warn', 'warn');
    ?>
</div>

<?php if ($unposted): ?>
    <div class="alert alert--warning">
        <?= icon('warn', 16) ?>
        <div class="row row--between row--wrap" style="gap:10px;width:100%;">
            <span><?= count($unposted) ?> batch sudah selesai tetapi hasil bagusnya belum tercatat di stok
                (<?= (int) array_sum(array_column($unposted, 'qty_good')) ?> pcs).
                Ini hanya pemulihan untuk data lama — bukan sumber stok baru.</span>
            <form method="post" action="<?= e(url('inventory.stock')) ?>" class="inline-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="sync">
                <button class="btn btn--ghost btn--sm" type="submit"
                        data-confirm="Sinkronkan penerimaan GOOD dari batch yang sudah selesai ke stok?">
                    Sinkronkan
                </button>
            </form>
        </div>
    </div>
<?php endif; ?>

<?php if ($overview['movements'] === 0): ?>
    <div class="alert alert--info">
        <?= icon('info', 16) ?>
        <div>Belum ada pergerakan stok. Stok akan muncul otomatis setelah batch produksi
            <strong>diselesaikan</strong> dengan hasil bagus. Tidak ada data contoh yang dibuat.</div>
    </div>
<?php endif; ?>

<div class="grid grid--sidebar">
    <section class="panel">
        <div class="panel__head">
            <div>
                <div class="panel__title">Stok per SKU · <?= e(stock_location_label($location)) ?></div>
                <div class="panel__sub"><?= count($skuRows) ?> SKU punya riwayat pergerakan</div>
            </div>
        </div>
        <div class="panel__body panel__body--tight" style="border-bottom:1px solid var(--border);">
            <?php
            render_filters('inventory.stock', [
                ['key' => 'loc', 'label' => 'Lokasi', 'type' => 'select',
                    'empty' => stock_location_label('WAREHOUSE'),
                    'options' => ['HOMESTORE' => stock_location_label('HOMESTORE')]],
                ['key' => 'q', 'label' => 'Cari', 'placeholder' => 'Produk / SKU / series / warna'],
                ['key' => 'pr', 'label' => 'Produk', 'type' => 'select', 'empty' => 'Semua produk',
                    'options' => $filterProducts],
                ['key' => 'st', 'label' => 'Stok', 'type' => 'select', 'empty' => 'Semua',
                    'options' => ['available' => 'Ada stok', 'empty' => 'Stok habis']],
            ], ['loc' => $location, 'q' => $filters['q'], 'pr' => $filters['product_id'] ?: '',
                'st' => $filters['stock']],
                $viewSkuId > 0 ? ['view' => $viewSkuId] : []);
            ?>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Produk</th><th>SKU</th><th>Warna / Ukuran</th>
                        <th class="cell-actions">Stok</th><th class="cell-actions">Batch</th>
                        <th class="cell-actions"></th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$skuRows): ?>
                    <?php render_empty_row(6, 'Belum ada stok',
                        'Selesaikan batch produksi dengan hasil bagus, atau ubah filter pencarian.'); ?>
                <?php endif; ?>
                <?php foreach ($skuRows as $row): ?>
                    <tr>
                        <td>
                            <strong><?= e((string) $row['product_name']) ?></strong>
                            <div class="small muted"><?= e((string) ($row['series_name'] ?? '—')) ?></div>
                        </td>
                        <td><code><?= e((string) $row['sku_code']) ?></code></td>
                        <td class="small"><?= e($row['color'] !== '' ? (string) $row['color'] : '—') ?>
                            / <?= e($row['size'] !== '' ? (string) $row['size'] : '—') ?></td>
                        <td class="cell-actions">
                            <strong><?= fmt_number((float) $row['qty_on_hand']) ?></strong> pcs
                        </td>
                        <td class="small cell-actions"><?= (int) $row['batch_count'] ?></td>
                        <td class="cell-actions">
                            <a class="btn btn--ghost btn--sm"
                               href="<?= e(url('inventory.stock', ['view' => $row['sku_id'], 'loc' => $location]
                                   + array_filter([
                                       'q' => $filters['q'] ?: null,
                                       'pr' => $filters['product_id'] ?: null,
                                       'st' => $filters['stock'] ?: null,
                                   ]))) ?>">Rincian</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <div class="stack">
        <?php if ($viewSku): ?>
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title"><?= e((string) $viewSku['product_name']) ?></div>
                        <div class="panel__sub"><code><?= e((string) $viewSku['sku_code']) ?></code> ·
                            <?= e(stock_location_label($location)) ?> ·
                            <?= e($viewSku['color'] !== '' ? (string) $viewSku['color'] : '—') ?>
                            / <?= e($viewSku['size'] !== '' ? (string) $viewSku['size'] : '—') ?></div>
                    </div>
                    <div class="panel__actions">
                        <a class="btn btn--ghost btn--sm"
                           href="<?= e(url('inventory.stock', ['loc' => $location])) ?>">Tutup</a>
                    </div>
                </div>
                <div class="panel__body stack stack--sm">
                    <div class="metrics">
                        <?php
                        metric('Stok tersedia', fmt_number((float) $skuStock) . ' pcs',
                            stock_location_label($location));
                        metric('Batch', (string) count($batchRows), 'asal barang');
                        metric('Series', (string) ($viewSku['series_name'] ?? '—'));
                        metric('Status SKU', product_status_label((string) $viewSku['status']));
                        ?>
                    </div>

                    <div class="section-label">Rincian per batch (urutan FIFO)</div>
                    <div class="table-wrap">
                        <table class="table table--compact">
                            <thead>
                                <tr>
                                    <th class="cell-actions">FIFO</th><th>Batch</th><th>Selesai</th>
                                    <th class="cell-actions">Masuk</th><th class="cell-actions">Keluar</th>
                                    <th class="cell-actions">Sisa</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php if (!$batchRows): ?>
                                <?php render_empty_row(6, 'Belum ada batch',
                                    'Stok SKU ini belum pernah masuk.'); ?>
                            <?php endif; ?>
                            <?php foreach ($batchRows as $batch): ?>
                                <tr>
                                    <td class="cell-actions small">
                                        <?= $batch['fifo_rank'] !== null ? '#' . (int) $batch['fifo_rank'] : '—' ?>
                                    </td>
                                    <td><code><?= e((string) ($batch['batch_code'] ?? '—')) ?></code></td>
                                    <td class="small"><?= e(fmt_date($batch['completed_at'] ?? $batch['batch_date'])) ?></td>
                                    <td class="small cell-actions"><?= (int) $batch['qty_in'] ?></td>
                                    <td class="small cell-actions"><?= (int) $batch['qty_out'] ?></td>
                                    <td class="cell-actions"><strong><?= (int) $batch['qty_on_hand'] ?></strong></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <p class="small muted">FIFO #1 akan dipakai lebih dulu saat stok keluar.
                        Baris dengan sisa 0 sudah habis terpakai.</p>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($canAdjust && $adjustmentOptions): ?>
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Penyesuaian stok</div>
                        <div class="panel__sub">Satu-satunya cara mengoreksi saldo</div>
                    </div>
                </div>
                <div class="panel__body">
                    <p class="small muted">Ledger tidak bisa diubah atau dihapus. Koreksi dicatat sebagai
                        dokumen beralasan dan masuk audit.</p>
                    <form method="post" action="<?= e(url('inventory.stock')) ?>" class="stack" novalidate>
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="adjust">
                        <?php if ($viewSkuId > 0): ?>
                            <input type="hidden" name="view" value="<?= $viewSkuId ?>">
                        <?php endif; ?>

                        <div class="field">
                            <label for="adj-sku">SKU <span class="text-danger">*</span></label>
                            <select class="select" id="adj-sku" name="sku_id" required>
                                <option value="">— pilih SKU —</option>
                                <?php foreach ($adjustmentOptions as $id => $label): ?>
                                    <option value="<?= (int) $id ?>"
                                        <?= $viewSkuId === (int) $id ? 'selected' : '' ?>>
                                        <?= e($label) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="form-grid form-grid--3">
                            <div class="field">
                                <label for="adj-loc">Lokasi</label>
                                <select class="select" id="adj-loc" name="location">
                                    <?php foreach (stock_locations() as $locCode => $locLabel): ?>
                                        <option value="<?= e($locCode) ?>"
                                            <?= $location === $locCode ? 'selected' : '' ?>>
                                            <?= e($locLabel) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="field">
                                <label for="adj-dir">Arah</label>
                                <select class="select" id="adj-dir" name="direction">
                                    <option value="REMOVE">Kurangi stok (FIFO)</option>
                                    <option value="ADD">Tambah stok (ke batch asal)</option>
                                </select>
                            </div>
                            <div class="field">
                                <label for="adj-qty">Jumlah (pcs) <span class="text-danger">*</span></label>
                                <input class="input" type="number" id="adj-qty" name="qty" min="1" step="1"
                                       inputmode="numeric" required>
                            </div>
                        </div>

                        <div class="field">
                            <label for="adj-batch">Batch asal (wajib untuk menambah)</label>
                            <select class="select" id="adj-batch" name="batch_id">
                                <option value="">— tidak perlu untuk pengurangan —</option>
                                <?php foreach ($batchOptions as $id => $label): ?>
                                    <option value="<?= (int) $id ?>"><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <span class="hint">Pengurangan otomatis memakai batch tertua (FIFO) —
                                tidak perlu memilih batch.</span>
                        </div>

                        <div class="form-grid">
                            <div class="field">
                                <label for="adj-date">Tanggal <span class="text-danger">*</span></label>
                                <input class="input" type="date" id="adj-date" name="adjustment_date"
                                       required value="<?= e(date('Y-m-d')) ?>">
                            </div>
                            <div class="field">
                                <label for="adj-reason">Alasan <span class="text-danger">*</span></label>
                                <select class="select" id="adj-reason" name="reason" required>
                                    <?php foreach (stock_adjustment_reasons() as $code => $label): ?>
                                        <option value="<?= e($code) ?>"><?= e($label) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="field">
                            <label for="adj-note">Catatan (wajib untuk "Lainnya")</label>
                            <input class="input" type="text" id="adj-note" name="note" maxlength="500"
                                   placeholder="mis. hasil hitung fisik 12 pcs">
                        </div>

                        <button class="btn btn--primary" type="submit"
                                data-confirm="Simpan penyesuaian stok ini? Ledger tidak bisa diubah setelahnya.">
                            <?= icon('check', 15) ?> Simpan penyesuaian
                        </button>
                    </form>
                </div>
            </section>
        <?php elseif (!$canAdjust): ?>
            <section class="panel">
                <div class="panel__body">
                    <div class="auth-note"><?= icon('shield', 16) ?>
                        <div>Role Anda hanya dapat melihat stok. Penyesuaian stok memerlukan izin
                            Ubah pada modul Stok.</div>
                    </div>
                </div>
            </section>
        <?php endif; ?>
    </div>
</div>

<section class="panel" style="margin-top:18px;">
    <div class="panel__head">
        <div>
            <div class="panel__title">Riwayat pergerakan stok</div>
            <div class="panel__sub">
                <?= $historyTotal ?> baris<?= $viewSku ? ' · difokuskan ke ' . e((string) $viewSku['sku_code']) : '' ?>
                · ledger tidak bisa dihapus
            </div>
        </div>
        <?php if ($viewSku): ?>
            <div class="panel__actions">
                <a class="btn btn--ghost btn--sm"
                   href="<?= e(url('inventory.stock', ['loc' => $location])) ?>">Semua SKU</a>
            </div>
        <?php endif; ?>
    </div>
    <div class="panel__body panel__body--tight" style="border-bottom:1px solid var(--border);">
        <form method="get" action="index.php" class="filter-bar">
            <input type="hidden" name="r" value="inventory.stock">
            <input type="hidden" name="loc" value="<?= e($location) ?>">
            <?php if ($viewSku): ?>
                <input type="hidden" name="view" value="<?= (int) $viewSkuId ?>">
            <?php endif; ?>
            <div class="field">
                <label for="h-q">Cari</label>
                <input class="input" type="text" id="h-q" name="hq"
                       value="<?= e($historyFilters['q']) ?>" placeholder="SKU / batch / referensi">
            </div>
            <div class="field">
                <label for="h-mv">Jenis</label>
                <select class="select" id="h-mv" name="mv">
                    <option value="">Semua jenis</option>
                    <?php foreach (stock_movement_types() as $code => $meta): ?>
                        <option value="<?= e($code) ?>" <?= $historyFilters['movement'] === $code ? 'selected' : '' ?>>
                            <?= e($meta['label']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="h-from">Dari tanggal</label>
                <input class="input" type="date" id="h-from" name="from" value="<?= e($period['from']) ?>">
            </div>
            <div class="field">
                <label for="h-to">Sampai tanggal</label>
                <input class="input" type="date" id="h-to" name="to" value="<?= e($period['to']) ?>">
            </div>
            <button class="btn btn--ghost" type="submit"><?= icon('search', 15) ?> Terapkan</button>
            <?php if (array_filter([$historyFilters['q'], $historyFilters['movement'], $period['from'], $period['to']])): ?>
                <a class="btn btn--link" href="<?= e(url('inventory.stock',
                    ['loc' => $location] + ($viewSku ? ['view' => $viewSkuId] : []))) ?>">Reset</a>
            <?php endif; ?>
        </form>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th>Waktu</th><th>SKU</th><th>Jenis</th><th>Batch</th>
                    <th>Referensi</th><th class="cell-actions">Masuk</th><th class="cell-actions">Keluar</th>
                    <th>Oleh</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$historyRows): ?>
                <?php render_empty_row(8, 'Belum ada pergerakan',
                    'Pergerakan stok tercatat saat produksi selesai atau saat penyesuaian dibuat.'); ?>
            <?php endif; ?>
            <?php foreach ($historyRows as $row): ?>
                <tr>
                    <td class="small"><?= e(fmt_datetime((string) $row['created_at'])) ?></td>
                    <td><code><?= e((string) $row['sku_code']) ?></code>
                        <div class="small muted"><?= e((string) $row['product_name']) ?></div></td>
                    <td><?= stock_movement_badge((string) $row['movement_type']) ?></td>
                    <td class="small"><code><?= e((string) ($row['batch_code'] ?? '—')) ?></code></td>
                    <td class="small">
                        <?= e((string) ($row['ref_no'] ?? '—')) ?>
                        <?php if (!empty($row['note'])): ?>
                            <div class="muted"><?= e((string) $row['note']) ?></div>
                        <?php endif; ?>
                    </td>
                    <td class="cell-actions small">
                        <?= $row['direction'] === 'IN' ? '<strong>+' . (int) $row['qty'] . '</strong>' : '—' ?>
                    </td>
                    <td class="cell-actions small">
                        <?= $row['direction'] === 'OUT' ? '<strong>−' . (int) $row['qty'] . '</strong>' : '—' ?>
                    </td>
                    <td class="small muted"><?= e((string) ($row['created_by_name'] ?? '—')) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php
    render_pagination('inventory.stock', $historyPager['page'], $historyPager['pages'], $historyTotal,
        array_filter([
            'loc'  => $location,
            'view' => $viewSkuId ?: null,
            'hq'   => $historyFilters['q'] ?: null,
            'mv'   => $historyFilters['movement'] ?: null,
            'from' => $period['from'] ?: null,
            'to'   => $period['to'] ?: null,
        ]));
    ?>
</section>
<?php
layout_app_end();

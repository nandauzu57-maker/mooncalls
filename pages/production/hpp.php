<?php
/**
 * HPP (S6) — HPP manual / referensi.
 *
 * Halaman ini hanya mencatat ANGKA REFERENSI. Tidak ada perhitungan bahan/BOM,
 * tidak ada perubahan stok, dan tidak ada transaksi keuangan.
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

$canCreate = can('production.hpp', 'CREATE');
$canEdit   = can('production.hpp', 'EDIT');

$backTo = static function (array $params = []): never {
    redirect_to('production.hpp', $params);
};

// --- POST ----------------------------------------------------------------
if (is_post()) {
    csrf_guard();
    $action = (string) input('action', '');

    try {
        if ($action === 'create') {
            require_permission('production.hpp', 'CREATE');

            $id = hpp_entry_create([
                'product_id'     => input_int('product_id'),
                'scope'          => input('scope', 'PRODUCT'),
                'sku_id'         => input_int('sku_id'),
                'batch_id'       => input_int('batch_id'),
                'hpp'            => input('hpp', ''),
                'effective_date' => input('effective_date', ''),
                'note'           => input('note', ''),
            ]);

            flash('success', 'HPP baru dicatat. Riwayat lama tetap tersimpan.');
            $backTo(['view' => input('sku_id', '') !== '' ? (int) input('sku_id') : null,
                'entry' => $id]);
        }
    } catch (HppException $e) {
        flash('error', $e->getMessage());
        remember_input([
            'product_id'     => (string) input('product_id', ''),
            'scope'          => (string) input('scope', 'PRODUCT'),
            'sku_id'         => (string) input('sku_id', ''),
            'batch_id'       => (string) input('batch_id', ''),
            'hpp'            => (string) input('hpp', ''),
            'effective_date' => (string) input('effective_date', ''),
            'note'           => (string) input('note', ''),
        ]);
        $backTo(['form' => 1]);
    } catch (Throwable $e) {
        error_log('[MOONCALLS NEXT] hpp: ' . $e->getMessage());
        flash('error', 'HPP gagal disimpan. Coba lagi.');
        $backTo(['form' => 1]);
    }

    flash('error', 'Aksi tidak dikenali.');
    $backTo([]);
}

// --- Endpoint kecil: pilihan SKU & batch satu produk untuk form HPP --------
// (dipanggil JS saat produk dipilih; hanya membaca, tetap lewat izin VIEW modul)
if (($_GET['options_for'] ?? '') !== '') {
    $productId = (int) ($_GET['options_for'] ?? 0);
    $product   = $productId > 0 ? product_find($productId) : null;

    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');

    if (!$product) {
        echo json_encode(['ok' => false, 'error' => 'Produk tidak ditemukan.', 'skus' => [], 'batches' => []]);
        exit;
    }

    $skus = [];
    foreach (hpp_sku_options($productId) as $id => $label) {
        $skus[] = ['id' => (int) $id, 'label' => (string) $label];
    }

    $batches = [];
    foreach (hpp_batch_options($productId) as $id => $label) {
        $batches[] = ['id' => (int) $id, 'label' => (string) $label];
    }

    echo json_encode(['ok' => true, 'skus' => $skus, 'batches' => $batches]);
    exit;
}

// --- Filter --------------------------------------------------------------
$period = stock_period_filters();
$filters = [
    'q'          => filter_value('q'),
    'series_id'  => (int) input('sr', '0'),
    'product_id' => (int) input('pr', '0'),
    'status'     => filter_value('st', ['available', 'missing']),
];

$skuRows  = hpp_sku_rows($filters);
$overview = hpp_overview();

// Penanda: SKU yang punya entri HPP tingkat batch (dihitung sekali per produk).
$batchHppProducts = [];
foreach (db_all("SELECT DISTINCT product_id FROM hpp_entries WHERE scope = 'BATCH'") as $row) {
    $batchHppProducts[(int) $row['product_id']] = true;
}
foreach ($skuRows as $index => $row) {
    $skuRows[$index]['has_batch_hpp'] = isset($batchHppProducts[(int) $row['product_id']]);
}

// Histori: bisa difokuskan ke satu SKU (lewat ?view=) atau menampilkan semua.
$viewSkuId = (int) input('view', '0');
$viewSku   = null;
if ($viewSkuId > 0) {
    $viewSku = db_one(
        "SELECT s.*, s.code AS sku_code, p.id AS product_id, p.code AS product_code,
                p.name AS product_name, ps.name AS series_name,
                v.color, v.size
           FROM skus s
           JOIN products p ON p.id = s.product_id
           JOIN product_variants v ON v.id = s.variant_id
           LEFT JOIN product_series ps ON ps.id = p.series_id
          WHERE s.id = :id",
        [':id' => $viewSkuId]
    );
}

$historyFilters = [
    'sku_id'     => $viewSkuId > 0 ? $viewSkuId : 0,
    'product_id' => $viewSkuId > 0 ? 0 : (int) ($filters['product_id'] ?? 0),
    'q'          => filter_value('hq'),
    'from'       => $period['from'],
    'to'         => $period['to'],
];

$historyTotal = hpp_history_count($historyFilters);
$historyPager = paginate($historyTotal, 20);
$historyRows  = hpp_history($historyFilters, $historyPager['perPage'], $historyPager['offset']);

$viewResolved = $viewSku ? hpp_resolve($viewSkuId) : null;

// Form (dibuka lewat ?form=1 atau tombol "Catat HPP" dari baris SKU).
$showForm    = (string) input('form', '') === '1';
$formProduct = input_int('product_id') ?: ($viewSku ? (int) $viewSku['product_id'] : (int) old('product_id', '0'));
$formScope   = strtoupper((string) (old('scope', 'PRODUCT')));
$formSkuId   = $viewSku ? $viewSkuId : input_int('sku_id');
$formSkuOptions   = hpp_sku_options($formProduct);
$formBatchOptions = hpp_batch_options($formProduct);

$productOptions = hpp_product_options();
$seriesOptions  = hpp_series_options();
$filterProducts = hpp_filter_product_options();

$pageTitle    = 'HPP';
$pageSubtitle = 'Produk & Inventory';
layout_app_start($pageTitle, $pageSubtitle);
?>
<div class="page-intro">
    <span class="section-label">Produk &amp; Inventory</span>
    <h1>HPP — Harga Pokok Referensi</h1>
    <p>HPP di sini adalah <strong>angka referensi manual</strong> untuk melihat estimasi biaya pokok,
        membantu menentukan harga jual, dan (nanti) menghitung estimasi laba kotor.
        Nilainya <strong>bukan</strong> perhitungan bahan/BOM dan <strong>bukan</strong> transaksi
        keuangan: mencatat HPP tidak mengubah stok maupun kas. Perubahan HPP disimpan sebagai
        riwayat baru — nilai lama tidak pernah hilang.</p>
</div>

<div class="kpi-grid">
    <?php
    stat_card('SKU terdaftar', (string) $overview['skus'], 'seluruh master produk', 'brand', 'box');
    stat_card('Sudah punya HPP', (string) $overview['with_value'],
        $overview['skus'] > 0 ? fmt_percent($overview['skus'] > 0 ? $overview['with_value'] / $overview['skus'] : 0) . ' dari SKU' : 'belum ada SKU',
        'ok', 'check');
    stat_card('Belum tersedia', (string) $overview['missing'], 'perlu dicatat manual', 'warn', 'warn');
    stat_card('Entri HPP', (string) $overview['entries'],
        $overview['batch_entries'] . ' entri per batch', 'info', 'history');
    ?>
</div>

<?php if ($overview['skus'] === 0): ?>
    <div class="alert alert--info">
        <?= icon('info', 16) ?>
        <div>Belum ada SKU di master produk. HPP dicatat per SKU (dan opsional per batch
            produksi) setelah <a href="<?= e(url('product.products')) ?>">produk dibuat</a>.
            Tidak ada nilai HPP contoh yang dibuat otomatis.</div>
    </div>
<?php endif; ?>

<div class="grid grid--sidebar">
    <section class="panel">
        <div class="panel__head">
            <div>
                <div class="panel__title">HPP per SKU</div>
                <div class="panel__sub"><?= count($skuRows) ?> SKU<?= array_filter($filters) ? ' (terfilter)' : '' ?>
                    · nilai berlaku hari ini</div>
            </div>
            <?php if ($canCreate && $productOptions): ?>
                <div class="panel__actions">
                    <a class="btn btn--primary btn--sm" href="<?= e(url('production.hpp', ['form' => 1])) ?>">
                        <?= icon('plus', 15) ?> Catat HPP
                    </a>
                </div>
            <?php endif; ?>
        </div>
        <div class="panel__body panel__body--tight" style="border-bottom:1px solid var(--border);">
            <?php
            render_filters('production.hpp', [
                ['key' => 'q', 'label' => 'Cari', 'placeholder' => 'Produk / SKU / series / warna'],
                ['key' => 'sr', 'label' => 'Series', 'type' => 'select', 'empty' => 'Semua series',
                    'options' => $seriesOptions],
                ['key' => 'pr', 'label' => 'Produk', 'type' => 'select', 'empty' => 'Semua produk',
                    'options' => $filterProducts],
                ['key' => 'st', 'label' => 'Status HPP', 'type' => 'select', 'empty' => 'Semua',
                    'options' => ['available' => 'Sudah ada HPP', 'missing' => 'Belum tersedia']],
            ], [
                'q'  => $filters['q'],
                'sr' => $filters['series_id'] ?: '',
                'pr' => $filters['product_id'] ?: '',
                'st' => $filters['status'],
            ], $viewSkuId > 0 ? ['view' => $viewSkuId] : []);
            ?>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Series</th><th>Produk</th><th>SKU</th>
                        <th>Warna / Ukuran</th>
                        <th class="cell-actions">HPP saat ini</th>
                        <th>Sumber</th>
                        <th>Berlaku</th>
                        <th class="cell-actions"></th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$skuRows): ?>
                    <?php render_empty_row(8, 'Tidak ada SKU yang cocok',
                        'Ubah filter pencarian, atau tambahkan SKU lebih dulu di menu Produk.'); ?>
                <?php endif; ?>
                <?php foreach ($skuRows as $row): ?>
                    <?php $hpp = $row['hpp']; ?>
                    <tr>
                        <td class="small"><?= e((string) ($row['series_name'] ?? '—')) ?></td>
                        <td>
                            <strong><?= e((string) $row['product_name']) ?></strong>
                            <div class="small muted"><code><?= e((string) $row['product_code']) ?></code></div>
                        </td>
                        <td><code><?= e((string) $row['sku_code']) ?></code></td>
                        <td class="small"><?= e($row['color'] !== '' ? (string) $row['color'] : '—') ?>
                            / <?= e($row['size'] !== '' ? (string) $row['size'] : '—') ?></td>
                        <td class="cell-actions">
                            <?php if ($hpp['available']): ?>
                                <strong><?= e(hpp_display((int) $hpp['hpp_minor'])) ?></strong>
                            <?php else: ?>
                                <span class="badge badge--warn">Belum tersedia</span>
                            <?php endif; ?>
                        </td>
                        <td class="small">
                            <?php if ($hpp['entry_id'] === null): ?>
                                <span class="muted">—</span>
                            <?php else: ?>
                                <?= hpp_scope_badge((string) $hpp['scope']) ?>
                                <?php if (!empty($hpp['batch_code'])): ?>
                                    <div class="muted mono"><?= e((string) $hpp['batch_code']) ?></div>
                                <?php endif; ?>
                                <?php if (!empty($hpp['is_sku_specific'])): ?>
                                    <div class="muted">khusus SKU</div>
                                <?php endif; ?>
                                <?php if (!empty($row['has_batch_hpp'])): ?>
                                    <div class="muted">+ HPP per batch</div>
                                <?php endif; ?>
                            <?php endif; ?>
                            <?php if ($hpp['entry_id'] === null && !empty($row['has_batch_hpp'])): ?>
                                <span class="small muted">ada HPP per batch</span>
                            <?php endif; ?>
                        </td>
                        <td class="small"><?= $hpp['effective_date'] ? e(fmt_date((string) $hpp['effective_date'])) : '—' ?></td>
                        <td class="cell-actions">
                            <a class="btn btn--ghost btn--sm"
                               href="<?= e(url('production.hpp', ['view' => $row['sku_id']])) ?>">Riwayat</a>
                            <?php if ($canCreate): ?>
                                <a class="btn btn--link btn--sm"
                                   href="<?= e(url('production.hpp', ['form' => 1, 'product_id' => $row['product_id'], 'sku_id' => $row['sku_id']])) ?>">
                                    Catat</a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <div class="stack">
        <?php if ($showForm && $canCreate): ?>
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Catat HPP baru</div>
                        <div class="panel__sub">Nilai lama tetap tersimpan sebagai riwayat</div>
                    </div>
                    <div class="panel__actions">
                        <a class="btn btn--ghost btn--sm" href="<?= e(url('production.hpp')) ?>">Batal</a>
                    </div>
                </div>
                <div class="panel__body">
                    <?php if (!$productOptions): ?>
                        <div class="empty">
                            <div class="empty__title">Belum ada produk</div>
                            <div>Tambahkan produk &amp; SKU lebih dulu di menu Produk.</div>
                        </div>
                    <?php else: ?>
                        <form method="post" action="<?= e(url('production.hpp')) ?>" class="stack" novalidate
                              data-hpp-form
                              data-hpp-options="<?= e(url('production.hpp', ['options_for' => '__ID__'])) ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="create">

                            <div class="field">
                                <label for="hpp-product">Produk <span class="text-danger">*</span></label>
                                <select class="select" id="hpp-product" name="product_id" required
                                        data-hpp-product>
                                    <option value="">— pilih produk —</option>
                                    <?php foreach ($productOptions as $id => $label): ?>
                                        <option value="<?= (int) $id ?>"
                                            <?= $formProduct === (int) $id ? 'selected' : '' ?>>
                                            <?= e($label) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="field">
                                <label for="hpp-scope">Dasar HPP</label>
                                <select class="select" id="hpp-scope" name="scope" data-hpp-scope>
                                    <?php foreach (hpp_scopes() as $code => $meta): ?>
                                        <option value="<?= e($code) ?>"
                                            <?= $formScope === $code ? 'selected' : '' ?>>
                                            <?= e($meta['label']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <span class="hint">Per batch dipakai bila HPP batch tertentu berbeda
                                    dari HPP produk.</span>
                            </div>

                            <div class="field" data-hpp-batch-wrap
                                <?= $formScope === 'BATCH' ? '' : 'hidden' ?>>
                                <label for="hpp-batch">Batch produksi <span class="text-danger">*</span></label>
                                <select class="select" id="hpp-batch" name="batch_id"
                                        data-hpp-batch data-product="<?= (int) $formProduct ?>">
                                    <option value="">— pilih batch —</option>
                                    <?php foreach ($formBatchOptions as $id => $label): ?>
                                        <option value="<?= (int) $id ?>"
                                            <?= (int) old('batch_id', '0') === (int) $id ? 'selected' : '' ?>>
                                            <?= e($label) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="field">
                                <label for="hpp-sku">Berlaku untuk</label>
                                <select class="select" id="hpp-sku" name="sku_id"
                                        data-hpp-sku data-product="<?= (int) $formProduct ?>">
                                    <option value="0">Semua SKU produk ini</option>
                                    <?php foreach ($formSkuOptions as $id => $label): ?>
                                        <option value="<?= (int) $id ?>"
                                            <?= $formSkuId === (int) $id ? 'selected' : '' ?>>
                                            <?= e($label) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <span class="hint">Pilih satu SKU bila HPP berbeda antar warna/ukuran.</span>
                            </div>

                            <div class="form-grid">
                                <div class="field">
                                    <label for="hpp-value">HPP per unit (Rp) <span class="text-danger">*</span></label>
                                    <input class="input" type="text" id="hpp-value" name="hpp" required
                                           inputmode="numeric" placeholder="150000"
                                           value="<?= e(old('hpp')) ?>">
                                    <span class="hint">Angka rupiah. Boleh 0 bila memang belum bernilai
                                        (ditampilkan "Belum tersedia").</span>
                                </div>
                                <div class="field">
                                    <label for="hpp-date">Tanggal berlaku <span class="text-danger">*</span></label>
                                    <input class="input" type="date" id="hpp-date" name="effective_date" required
                                           max="<?= e(hpp_today()) ?>"
                                           value="<?= e(old('effective_date', hpp_today())) ?>">
                                </div>
                            </div>

                            <div class="field">
                                <label for="hpp-note">Catatan (opsional)</label>
                                <input class="input" type="text" id="hpp-note" name="note" maxlength="500"
                                       placeholder="mis. estimasi bahan + konveksi" value="<?= e(old('note')) ?>">
                            </div>

                            <button class="btn btn--primary" type="submit"
                                    data-confirm="Simpan nilai HPP ini? Nilai lama tetap tersimpan di riwayat.">
                                <?= icon('check', 15) ?> Simpan HPP
                            </button>
                        </form>
                    <?php endif; ?>
                </div>
            </section>
        <?php elseif (!$canCreate): ?>
            <section class="panel">
                <div class="panel__body">
                    <div class="auth-note"><?= icon('shield', 16) ?>
                        <div>Role Anda hanya dapat melihat HPP. Mencatat HPP memerlukan izin Tambah
                            pada modul HPP.</div>
                    </div>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($viewSku && $viewResolved): ?>
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title"><?= e((string) $viewSku['product_name']) ?></div>
                        <div class="panel__sub"><code><?= e((string) $viewSku['sku_code']) ?></code> ·
                            <?= e($viewSku['color'] !== '' ? (string) $viewSku['color'] : '—') ?>
                            / <?= e($viewSku['size'] !== '' ? (string) $viewSku['size'] : '—') ?></div>
                    </div>
                    <div class="panel__actions">
                        <a class="btn btn--ghost btn--sm" href="<?= e(url('production.hpp')) ?>">Tutup</a>
                    </div>
                </div>
                <div class="panel__body stack stack--sm">
                    <div class="metrics">
                        <?php
                        metric('HPP berlaku', hpp_display($viewResolved['hpp_minor']));
                        metric('Sumber', $viewResolved['entry_id'] === null
                            ? '—' : hpp_scope_label((string) $viewResolved['scope'])
                                . (!empty($viewResolved['batch_code']) ? ' · ' . $viewResolved['batch_code'] : ''));
                        metric('Berlaku sejak', $viewResolved['effective_date']
                            ? fmt_date((string) $viewResolved['effective_date']) : '—');
                        metric('Cakupan', $viewResolved['entry_id'] === null ? '—'
                            : (!empty($viewResolved['is_sku_specific']) ? 'SKU ini' : 'Semua SKU produk'));
                        ?>
                    </div>
                    <?php if (!$viewResolved['available']): ?>
                        <div class="alert alert--warning"><?= icon('warn', 16) ?>
                            <div>HPP untuk SKU ini <strong>belum tersedia</strong>. Nilai 0 atau belum
                                diisi tidak dianggap sebagai biaya nol; laba kotor nanti akan ditandai
                                belum final sampai HPP dicatat.</div>
                        </div>
                    <?php endif; ?>
                    <?php
                    $skuBatches = hpp_batches_for_sku($viewSkuId);
                    ?>
                    <?php if ($skuBatches): ?>
                        <div class="section-label">HPP per batch produksi (<?= count($skuBatches) ?>)</div>
                        <div class="table-wrap">
                            <table class="table table--compact">
                                <thead>
                                    <tr><th>Batch</th><th>Selesai</th><th>Status batch</th>
                                        <th class="cell-actions">HPP batch</th><th>Sumber nilai</th></tr>
                                </thead>
                                <tbody>
                                <?php foreach ($skuBatches as $batch): ?>
                                    <tr>
                                        <td><code><?= e((string) $batch['code']) ?></code></td>
                                        <td class="small"><?= e(fmt_date($batch['completed_at'] ?? $batch['batch_date'])) ?></td>
                                        <td><?= production_status_badge((string) $batch['status']) ?></td>
                                        <td class="cell-actions">
                                            <?php if ($batch['available']): ?>
                                                <strong><?= e(hpp_display((int) $batch['hpp_minor'])) ?></strong>
                                            <?php else: ?>
                                                <span class="badge badge--warn">Belum tersedia</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="small muted">
                                            <?= $batch['entry_id'] === null ? '—'
                                                : ($batch['batch_specific'] ? 'HPP batch ini' : 'HPP produk') ?>
                                            <?php if (!empty($batch['is_sku_specific']) && $batch['entry_id'] !== null): ?>
                                                · khusus SKU
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <p class="small muted">HPP batch dipakai bila barang keluar dari batch tersebut;
                            bila tidak ada HPP khusus batch, nilai mengikuti HPP produk.</p>
                    <?php endif; ?>

                    <p class="small muted">HPP hanya angka referensi. Perubahan berikutnya dicatat sebagai
                        baris riwayat baru; baris lama tidak pernah diubah atau dihapus.</p>
                </div>
            </section>
        <?php endif; ?>
    </div>
</div>

<section class="panel" style="margin-top:18px;">
    <div class="panel__head">
        <div>
            <div class="panel__title">Riwayat HPP</div>
            <div class="panel__sub">
                <?= $historyTotal ?> entri<?= $viewSku ? ' · untuk ' . e((string) $viewSku['sku_code']) : '' ?>
                · append-only (tidak bisa diubah/dihapus)
            </div>
        </div>
        <?php if ($viewSku): ?>
            <div class="panel__actions">
                <a class="btn btn--ghost btn--sm" href="<?= e(url('production.hpp')) ?>">Semua riwayat</a>
            </div>
        <?php endif; ?>
    </div>
    <div class="panel__body panel__body--tight" style="border-bottom:1px solid var(--border);">
        <form method="get" action="index.php" class="filter-bar">
            <input type="hidden" name="r" value="production.hpp">
            <?php if ($viewSku): ?>
                <input type="hidden" name="view" value="<?= (int) $viewSkuId ?>">
            <?php endif; ?>
            <div class="field">
                <label for="h-q">Cari</label>
                <input class="input" type="text" id="h-q" name="hq" value="<?= e($historyFilters['q']) ?>"
                       placeholder="Produk / SKU / batch / catatan">
            </div>
            <div class="field">
                <label for="h-from">Berlaku dari</label>
                <input class="input" type="date" id="h-from" name="from" value="<?= e($period['from']) ?>">
            </div>
            <div class="field">
                <label for="h-to">Sampai</label>
                <input class="input" type="date" id="h-to" name="to" value="<?= e($period['to']) ?>">
            </div>
            <button class="btn btn--ghost" type="submit"><?= icon('search', 15) ?> Terapkan</button>
            <?php if (array_filter([$historyFilters['q'], $period['from'], $period['to']])): ?>
                <a class="btn btn--link" href="<?= e(url('production.hpp', $viewSku ? ['view' => $viewSkuId] : [])) ?>">Reset</a>
            <?php endif; ?>
        </form>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th>Berlaku</th><th>Produk</th><th>Cakupan</th><th>Batch</th>
                    <th class="cell-actions">HPP</th><th>Dicatat</th><th>Oleh</th><th>Catatan</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$historyRows): ?>
                <?php render_empty_row(8, 'Belum ada riwayat HPP',
                    $canCreate ? 'Catat nilai HPP pertama lewat formulir di samping.'
                        : 'Belum ada nilai HPP yang dicatat.'); ?>
            <?php endif; ?>
            <?php foreach ($historyRows as $row): ?>
                <tr>
                    <td class="small"><?= e(fmt_date((string) $row['effective_date'])) ?></td>
                    <td class="small">
                        <strong><?= e((string) $row['product_name']) ?></strong>
                        <div class="muted"><code><?= e((string) $row['product_code']) ?></code></div>
                    </td>
                    <td class="small">
                        <?= hpp_scope_badge((string) $row['scope']) ?>
                        <div class="muted">
                            <?= $row['sku_code'] !== null
                                ? '<code>' . e((string) $row['sku_code']) . '</code>'
                                : 'semua SKU produk' ?>
                        </div>
                    </td>
                    <td class="small"><code><?= e((string) ($row['batch_code'] ?? '—')) ?></code></td>
                    <td class="cell-actions"><?= e(hpp_display((int) $row['hpp_per_unit_minor'])) ?></td>
                    <td class="small"><?= e(fmt_datetime((string) $row['created_at'])) ?></td>
                    <td class="small muted"><?= e((string) ($row['created_by_name'] ?? '—')) ?></td>
                    <td class="small muted"><?= e((string) ($row['note'] ?? '—')) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php
    render_pagination('production.hpp', $historyPager['page'], $historyPager['pages'], $historyTotal,
        array_filter([
            'view' => $viewSkuId ?: null,
            'hq'   => $historyFilters['q'] ?: null,
            'from' => $period['from'] ?: null,
            'to'   => $period['to'] ?: null,
        ]));
    ?>
</section>
<?php
layout_app_end();

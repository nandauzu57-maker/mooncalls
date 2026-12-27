<?php
/**
 * Laporan → Stok (S12). READ-ONLY.
 *
 * Saldo selalu diturunkan dari `stock_ledger` (ΣIN − ΣOUT). Tidak ada angka
 * stok tersimpan, sehingga laporan ini tidak bisa "menjadi kebenaran kedua".
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

report_guard_readonly('reports.stock');
require_once __DIR__ . '/_shared.php';

$period = report_period();
$from = $period['from'];
$to = $period['to'];

$filters = [
    'product_id' => (int) input('product', '0'),
    'series_id' => (int) input('series', '0'),
    'q' => filter_value('q'),
    'with_stock' => input('stok', '') === '1',
];

$summary = report_stock_summary($from, $to);
$rows = report_stock_rows($from, $to, $filters);
$flow = report_stock_flow($from, $to);

$moveFilters = [
    'movement_type' => filter_value('move', array_keys(stock_movement_types())),
    'location' => filter_value('loc', array_keys(stock_locations())),
    'sku_id' => (int) input('sku', '0'),
];
$moveTotal = report_stock_movement_count($from, $to, $moveFilters);
$movePager = paginate($moveTotal, 20);
$movements = report_stock_movements($from, $to, $moveFilters, $movePager['perPage'], $movePager['offset']);

$productOptions = [];
foreach (report_product_options() as $row) {
    $productOptions[(int) $row['id']] = (string) $row['name'];
}
$seriesOptions = [];
foreach (report_series_options() as $row) {
    $seriesOptions[(int) $row['id']] = (string) $row['name'];
}
$moveOptions = [];
foreach (stock_movement_types() as $code => $meta) {
    $moveOptions[$code] = $meta['label'];
}
$locationOptions = stock_locations();

$totalValueSkus = 0;
$withStock = 0;
foreach ($rows as $row) {
    if ((float) $row['total_qty'] > 0) {
        $withStock++;
    }
    $totalValueSkus++;
}

$pageTitle = 'Laporan Stok';
$pageSubtitle = 'Laporan';
layout_app_start($pageTitle, $pageSubtitle);
?>
<div class="page-intro">
    <span class="section-label">Laporan</span>
    <h1>Laporan Stok</h1>
    <p>Saldo per SKU di <strong>Gudang</strong> dan <strong>HomeStore</strong>, arus barang masuk/keluar,
        serta riwayat pergerakan per batch. Semua saldo dihitung dari ledger stok — tidak ada angka
        stok yang bisa diedit.</p>
</div>

<?php
report_filter_bar('reports.stock', $period, [], [
    ['key' => 'series', 'label' => 'Series', 'type' => 'select',
        'options' => $seriesOptions, 'value' => $filters['series_id'] ?: '', 'empty' => 'Semua series'],
    ['key' => 'product', 'label' => 'Produk', 'type' => 'select',
        'options' => $productOptions, 'value' => $filters['product_id'] ?: '', 'empty' => 'Semua produk'],
    ['key' => 'q', 'label' => 'Cari', 'type' => 'text', 'value' => $filters['q'],
        'placeholder' => 'kode SKU / produk / warna'],
    ['key' => 'stok', 'label' => 'Hanya berstok', 'type' => 'select', 'value' => $filters['with_stock'] ? '1' : '',
        'options' => ['1' => 'Ya (pernah bergerak)'], 'empty' => 'Semua SKU'],
]);
report_period_note($period, 'Saldo = Σ masuk − Σ keluar dari ledger');
?>

<div class="kpi-grid">
    <?php
    stat_card('Stok Gudang', fmt_number((float) $summary['warehouse_qty']) . ' pcs',
        'lokasi WAREHOUSE', 'brand', 'box');
    stat_card('Stok HomeStore', fmt_number((float) $summary['homestore_qty']) . ' pcs',
        'lokasi HOMESTORE', 'info', 'box');
    stat_card('Total persediaan', fmt_number((float) $summary['total_qty']) . ' pcs',
        'Gudang + HomeStore', 'ok', 'check');
    stat_card('SKU berstok', (string) $summary['skus_with_stock'],
        'dari ' . $totalValueSkus . ' SKU', 'warn', 'grid');
    ?>
</div>

<div class="metrics" style="margin-bottom:18px;">
    <?php
    metric('Barang masuk (periode)', fmt_number((float) $summary['qty_in']) . ' pcs');
    metric('Barang keluar (periode)', fmt_number((float) $summary['qty_out']) . ' pcs');
    metric('Pergerakan tercatat', (string) $summary['movements']);
    foreach (stock_movement_types() as $code => $meta):
        $row = $flow[$code] ?? null;
        if (!$row) {
            continue;
        }
        $qty = $meta['direction'] === 'IN' ? (float) $row['qty_in'] : (float) $row['qty_out'];
        metric($meta['label'], fmt_number($qty) . ' pcs', (int) $row['movements'] . ' pergerakan');
    endforeach;
    ?>
</div>

<section class="panel">
    <div class="panel__head">
        <div>
            <div class="panel__title">Stok per SKU</div>
            <div class="panel__sub"><?= count($rows) ?> SKU · <?= e(fmt_date($from)) ?> – <?= e(fmt_date($to)) ?></div>
        </div>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr><th>SKU</th><th>Produk / Variasi</th><th>Series</th>
                    <th class="cell-actions">Gudang</th><th class="cell-actions">HomeStore</th>
                    <th class="cell-actions">Total</th><th class="cell-actions">Masuk</th>
                    <th class="cell-actions">Keluar</th><th class="cell-actions">Batch</th></tr>
            </thead>
            <tbody>
            <?php if (!$rows): ?>
                <?php render_empty_row(9, 'Belum ada SKU', 'Buat produk & SKU lebih dulu di menu Produk.'); ?>
            <?php endif; ?>
            <?php foreach ($rows as $row): ?>
                <tr>
                    <td class="small"><code><?= e((string) $row['sku_code']) ?></code></td>
                    <td class="small"><strong><?= e((string) $row['product_name']) ?></strong>
                        <span class="muted">/ <?= e((string) $row['color']) ?> / <?= e((string) $row['size']) ?></span></td>
                    <td class="small muted"><?= e((string) ($row['series_name'] ?? '—')) ?></td>
                    <td class="cell-actions small"><?= e(fmt_number((float) $row['warehouse_qty'])) ?></td>
                    <td class="cell-actions small"><?= e(fmt_number((float) $row['homestore_qty'])) ?></td>
                    <td class="cell-actions"><strong><?= e(fmt_number((float) $row['total_qty'])) ?></strong></td>
                    <td class="cell-actions small text-green"><?= (float) $row['qty_in'] > 0
                        ? '+' . e(fmt_number((float) $row['qty_in'])) : '—' ?></td>
                    <td class="cell-actions small"><?= (float) $row['qty_out'] > 0
                        ? '−' . e(fmt_number((float) $row['qty_out'])) : '—' ?></td>
                    <td class="cell-actions small muted"><?= (int) $row['batch_count'] ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<section class="panel" style="margin-top:18px;">
    <div class="panel__head">
        <div>
            <div class="panel__title">Riwayat pergerakan stok</div>
            <div class="panel__sub"><?= $moveTotal ?> baris ledger · tidak bisa diubah/dihapus</div>
        </div>
    </div>
    <div class="panel__body panel__body--tight" style="border-bottom:1px solid var(--border);">
        <form method="get" action="index.php" class="filter-bar">
            <input type="hidden" name="r" value="reports.stock">
            <input type="hidden" name="period" value="<?= e($period['key']) ?>">
            <input type="hidden" name="from" value="<?= e($from) ?>">
            <input type="hidden" name="to" value="<?= e($to) ?>">
            <div class="field">
                <label for="m-type">Jenis</label>
                <select class="select" id="m-type" name="move">
                    <option value="">Semua jenis</option>
                    <?php foreach ($moveOptions as $code => $label): ?>
                        <option value="<?= e($code) ?>" <?= $moveFilters['movement_type'] === $code ? 'selected' : '' ?>>
                            <?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="m-loc">Lokasi</label>
                <select class="select" id="m-loc" name="loc">
                    <option value="">Semua lokasi</option>
                    <?php foreach ($locationOptions as $code => $label): ?>
                        <option value="<?= e($code) ?>" <?= $moveFilters['location'] === $code ? 'selected' : '' ?>>
                            <?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button class="btn btn--ghost" type="submit"><?= icon('search', 15) ?> Terapkan</button>
        </form>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr><th>Waktu</th><th>SKU</th><th>Jenis</th><th>Lokasi</th>
                    <th class="cell-actions">Qty</th><th>Batch</th><th>Dokumen</th><th>Oleh</th></tr>
            </thead>
            <tbody>
            <?php if (!$movements): ?>
                <?php render_empty_row(8, 'Belum ada pergerakan stok pada periode ini'); ?>
            <?php endif; ?>
            <?php foreach ($movements as $move): ?>
                <tr>
                    <td class="small"><?= e(fmt_datetime((string) $move['created_at'])) ?></td>
                    <td class="small"><code><?= e((string) $move['sku_code']) ?></code>
                        <div class="small muted"><?= e((string) $move['product_name']) ?></div></td>
                    <td class="small"><?= e(stock_movement_label((string) $move['movement_type'])) ?></td>
                    <td class="small"><?= e(stock_location_label((string) $move['location'])) ?></td>
                    <td class="cell-actions small">
                        <strong><?= $move['direction'] === 'IN' ? '+' : '−' ?><?= e(fmt_number((float) $move['qty'])) ?></strong>
                    </td>
                    <td class="small muted"><?= e((string) ($move['batch_code'] ?? '—')) ?></td>
                    <td class="small muted"><?= e((string) ($move['reference_no'] ?? '—')) ?></td>
                    <td class="small muted"><?= e((string) ($move['created_by_name'] ?? '—')) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php render_pagination('reports.stock', $movePager['page'], $movePager['pages'], $moveTotal, array_filter([
        'period' => $period['key'], 'from' => $from, 'to' => $to,
        'series' => $filters['series_id'] ?: null,
        'product' => $filters['product_id'] ?: null,
        'q' => $filters['q'] ?: null,
        'stok' => $filters['with_stock'] ? '1' : null,
        'move' => $moveFilters['movement_type'] ?: null,
        'loc' => $moveFilters['location'] ?: null,
    ])); ?>
</section>
<?php
layout_app_end();

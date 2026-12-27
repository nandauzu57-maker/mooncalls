<?php
/**
 * Laporan → Produksi (S12). READ-ONLY.
 *
 * Sumber: production_batches + production_batch_targets + production_receipt_items.
 * Hanya barang GOOD yang masuk stok — cacat/ditolak tetap dilaporkan di sini
 * tetapi tidak pernah menambah stok.
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

report_guard_readonly('reports.production');
require_once __DIR__ . '/_shared.php';

$period = report_period();
$from = $period['from'];
$to = $period['to'];

$summary = report_production_summary($from, $to);
$byProduct = report_production_by_product($from, $to);
$byVendor = report_production_by_vendor($from, $to);

$batchTotal = report_production_batch_count($from, $to);
$pager = paginate($batchTotal, 20);
$batches = report_production_batches($from, $to, $pager['perPage'], $pager['offset']);

$pageTitle = 'Laporan Produksi';
$pageSubtitle = 'Laporan';
layout_app_start($pageTitle, $pageSubtitle);
?>
<div class="page-intro">
    <span class="section-label">Laporan</span>
    <h1>Laporan Produksi</h1>
    <p>Target dan hasil produksi per batch: <strong>bagus</strong>, cacat, dan ditolak. Hanya barang
        bagus yang masuk stok jual; cacat dan ditolak tetap tercatat sebagai riwayat.</p>
</div>

<?php
report_filter_bar('reports.production', $period);
report_period_note($period, 'Basis tanggal batch produksi');
?>

<div class="kpi-grid">
    <?php
    stat_card('Batch produksi', (string) $summary['batches'],
        $summary['completed'] . ' selesai · ' . $summary['running'] . ' berjalan', 'brand', 'grid');
    stat_card('Target produksi', fmt_number((float) $summary['target_qty']) . ' pcs',
        'seluruh target SKU', 'info', 'box');
    stat_card('Hasil bagus', fmt_number((float) $summary['good']) . ' pcs',
        $summary['yield_ratio'] !== null ? 'yield ' . fmt_percent($summary['yield_ratio']) : 'yield belum tersedia',
        'ok', 'check');
    stat_card('Cacat + ditolak', fmt_number((float) ($summary['defective'] + $summary['rejected'])) . ' pcs',
        $summary['defect_ratio'] !== null ? fmt_percent($summary['defect_ratio']) . ' dari hasil' : 'tidak masuk stok',
        'warn', 'warn');
    ?>
</div>

<div class="metrics" style="margin-bottom:18px;">
    <?php
    metric('Bagus (GOOD)', fmt_number((float) $summary['good']) . ' pcs');
    metric('Cacat (DEFECTIVE)', fmt_number((float) $summary['defective']) . ' pcs');
    metric('Ditolak (REJECTED)', fmt_number((float) $summary['rejected']) . ' pcs');
    metric('Draf', (string) $summary['draft'], 'belum mulai');
    metric('Dibatalkan', (string) $summary['cancelled']);
    ?>
</div>

<div class="grid grid--sidebar">
    <section class="panel">
        <div class="panel__head">
            <div>
                <div class="panel__title">Per produk</div>
                <div class="panel__sub">Target vs hasil bagus</div>
            </div>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr><th>Produk</th><th>Series</th><th class="cell-actions">Batch</th>
                        <th class="cell-actions">Target</th><th class="cell-actions">Bagus</th>
                        <th class="cell-actions">Cacat</th><th class="cell-actions">Ditolak</th><th class="cell-actions">Yield</th></tr>
                </thead>
                <tbody>
                <?php if (!$byProduct): ?>
                    <?php render_empty_row(8, 'Belum ada produksi pada periode ini'); ?>
                <?php endif; ?>
                <?php foreach ($byProduct as $row):
                    $target = (int) $row['target_qty'];
                    $good = (int) $row['qty_good']; ?>
                    <tr>
                        <td class="small"><strong><?= e((string) $row['product_name']) ?></strong></td>
                        <td class="small muted"><?= e((string) ($row['series_name'] ?? '—')) ?></td>
                        <td class="cell-actions small"><?= (int) $row['batches'] ?></td>
                        <td class="cell-actions small"><?= e(fmt_number((float) $target)) ?></td>
                        <td class="cell-actions small"><?= e(fmt_number((float) $good)) ?></td>
                        <td class="cell-actions small"><?= e(fmt_number((float) $row['qty_defective'])) ?></td>
                        <td class="cell-actions small"><?= e(fmt_number((float) $row['qty_rejected'])) ?></td>
                        <td class="cell-actions small"><?= $target > 0 ? fmt_percent($good / $target) : '—' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel__head">
            <div>
                <div class="panel__title">Per vendor / konveksi</div>
                <div class="panel__sub">Bila vendor diisi pada batch</div>
            </div>
        </div>
        <div class="table-wrap">
            <table class="table table--compact">
                <thead>
                    <tr><th>Vendor</th><th class="cell-actions">Batch</th><th class="cell-actions">Target</th></tr>
                </thead>
                <tbody>
                <?php if (!$byVendor): ?>
                    <?php render_empty_row(3, 'Belum ada data vendor'); ?>
                <?php endif; ?>
                <?php foreach ($byVendor as $row): ?>
                    <tr>
                        <td class="small"><?= e((string) $row['vendor_name']) ?></td>
                        <td class="cell-actions small"><?= (int) $row['batches'] ?></td>
                        <td class="cell-actions small"><?= e(fmt_number((float) $row['target_qty'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>

<section class="panel" style="margin-top:18px;">
    <div class="panel__head">
        <div>
            <div class="panel__title">Riwayat batch</div>
            <div class="panel__sub"><?= $batchTotal ?> batch · klik untuk membuka detail</div>
        </div>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr><th>Batch</th><th>Tanggal</th><th>Produk</th><th>Vendor</th>
                    <th class="cell-actions">Target</th><th class="cell-actions">Bagus</th>
                    <th class="cell-actions">Cacat</th><th class="cell-actions">Ditolak</th>
                    <th class="cell-actions">Penerimaan</th><th>Status</th></tr>
            </thead>
            <tbody>
            <?php if (!$batches): ?>
                <?php render_empty_row(10, 'Belum ada batch produksi pada periode ini'); ?>
            <?php endif; ?>
            <?php foreach ($batches as $batch): ?>
                <tr>
                    <td class="small"><code><?= e((string) $batch['code']) ?></code></td>
                    <td class="small"><?= e(fmt_date((string) $batch['batch_date'])) ?></td>
                    <td class="small"><?= e((string) $batch['product_name']) ?></td>
                    <td class="small muted"><?= e((string) ($batch['vendor_name'] ?? '—')) ?></td>
                    <td class="cell-actions small"><?= e(fmt_number((float) $batch['target_qty'])) ?></td>
                    <td class="cell-actions small"><?= e(fmt_number((float) $batch['qty_good'])) ?></td>
                    <td class="cell-actions small"><?= e(fmt_number((float) $batch['qty_defective'])) ?></td>
                    <td class="cell-actions small"><?= e(fmt_number((float) $batch['qty_rejected'])) ?></td>
                    <td class="cell-actions small muted"><?= (int) $batch['receipts'] ?>×</td>
                    <td><?= production_status_badge((string) $batch['status']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php render_pagination('reports.production', $pager['page'], $pager['pages'], $batchTotal, array_filter([
        'period' => $period['key'], 'from' => $from, 'to' => $to,
    ])); ?>
</section>
<?php
layout_app_end();

<?php
/**
 * Laporan → Penjualan (S12).
 *
 * READ-ONLY. Semua angka berasal dari Sales (S7), Retur & Refund (S8), dan
 * snapshot HPP per batch (S7/S6).
 *
 * Rumus (master v2.4):
 *   revenue_kotor = subtotal − diskon header
 *   revenue_net   = revenue_kotor − refund COMPLETED
 *   hpp_net       = HPP snapshot − HPP yang dibalik retur GOOD
 *   laba_kotor    = revenue_net − hpp_net   (HPP referensi, bukan laba akuntansi)
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

report_guard_readonly('reports.sales');
require_once __DIR__ . '/_shared.php';

$period = report_period();
$from = $period['from'];
$to = $period['to'];

$filters = [
    'channel' => report_channel_filter(),
    'series_id' => (int) input('series', '0'),
    'product_id' => (int) input('product', '0'),
    'sku_id' => (int) input('sku', '0'),
];

$view = filter_value('view', ['channel', 'product', 'sku']);
$view = $view === '' ? 'channel' : $view;

$summary = report_sales_summary($from, $to, $filters);
$byChannel = report_sales_by_channel($from, $to, $filters);
$byProduct = report_sales_by_product($from, $to, $filters);
$bySku = report_sales_by_sku($from, $to, $filters);
$trend = report_sales_trend($from, $to, $filters);

$orderTotal = report_sales_order_count($from, $to, $filters);
$pager = paginate($orderTotal, 15);
$orders = report_sales_orders($from, $to, $filters, $pager['perPage'], $pager['offset']);

$channelOptions = [];
foreach (sales_channels() as $code => $meta) {
    $channelOptions[$code] = $meta['label'];
}
$seriesOptions = [];
foreach (report_series_options() as $row) {
    $seriesOptions[(int) $row['id']] = (string) $row['name'];
}
$productOptions = [];
foreach (report_product_options() as $row) {
    $productOptions[(int) $row['id']] = (string) $row['name'];
}
$skuOptions = [];
foreach (report_sku_options() as $row) {
    $skuOptions[(int) $row['id']] = (string) $row['code'] . ' · ' . $row['product_name']
        . ' / ' . $row['color'] . ' / ' . $row['size'];
}

$pageTitle = 'Laporan Penjualan';
$pageSubtitle = 'Laporan';
layout_app_start($pageTitle, $pageSubtitle);
?>
<div class="page-intro">
    <span class="section-label">Laporan</span>
    <h1>Laporan Penjualan</h1>
    <p>Penjualan offline, Shopee, dan TikTok Shop dalam satu laporan. Pendapatan diakui saat
        barang <strong>diserahkan</strong>; refund yang sudah selesai mengurangi pendapatan, dan
        HPP memakai <strong>snapshot saat transaksi</strong> — bukan HPP terbaru.</p>
</div>

<?php
report_filter_bar('reports.sales', $period, [], [
    ['key' => 'channel', 'label' => 'Kanal', 'type' => 'select',
        'options' => $channelOptions, 'value' => $filters['channel'], 'empty' => 'Semua kanal'],
    ['key' => 'series', 'label' => 'Series', 'type' => 'select',
        'options' => $seriesOptions, 'value' => $filters['series_id'] ?: '', 'empty' => 'Semua series'],
    ['key' => 'product', 'label' => 'Produk', 'type' => 'select',
        'options' => $productOptions, 'value' => $filters['product_id'] ?: '', 'empty' => 'Semua produk'],
    ['key' => 'sku', 'label' => 'SKU', 'type' => 'select',
        'options' => $skuOptions, 'value' => $filters['sku_id'] ?: '', 'empty' => 'Semua SKU'],
]);
report_period_note($period, 'HPP = HPP referensi (snapshot batch), bukan laporan laba akuntansi');
?>

<div class="kpi-grid">
    <?php
    stat_card('Pendapatan bersih', fmt_minor($summary['revenue_net_minor']),
        $summary['orders'] . ' pesanan · ' . $summary['units'] . ' pcs', 'brand', 'cart');
    stat_card('Refund selesai', fmt_minor($summary['refund_completed_minor']),
        $summary['refund_completed_docs'] . ' dokumen', 'warn', 'history');
    stat_card('HPP bersih', fmt_minor($summary['hpp_net_minor']),
        'snapshot − retur GOOD ' . $summary['qty_good_returned'] . ' pcs', 'info', 'box');
    stat_card('Laba kotor', fmt_minor($summary['gross_profit_minor']),
        $summary['gross_margin'] !== null
            ? 'margin ' . fmt_percent($summary['gross_margin'])
            : 'margin belum tersedia',
        $summary['final'] ? 'ok' : 'warn', 'chart');
    ?>
</div>

<?php report_final_alert($summary['final'], $summary['final_reasons'], 'sales.returns', 'Buka Retur & Refund'); ?>

<?php if ($summary['item_filter']): ?>
    <div class="alert alert--info">
        <?= icon('info', 16) ?>
        <div>Filter produk/Series/SKU aktif. Angka ringkasan di atas memakai <strong>baris yang
            cocok</strong>; refund tidak dialokasikan per produk sehingga laba kotor tampil
            <strong>sebelum refund</strong>. Hapus filter untuk angka resmi per pesanan.</div>
    </div>
<?php endif; ?>

<div class="metrics" style="margin-bottom:18px;">
    <?php
    metric('Penjualan bruto (subtotal)', fmt_minor($summary['subtotal_minor']));
    metric('Diskon', fmt_minor($summary['discount_minor']));
    metric('Pendapatan kotor', fmt_minor($summary['revenue_gross_minor']));
    metric('Refund COMPLETED', fmt_minor($summary['refund_completed_minor']));
    metric('Refund PENDING', fmt_minor($summary['refund_pending_minor']),
        $summary['refund_pending_minor'] > 0 ? 'laporan belum final' : 'tidak ada');
    metric('HPP snapshot', fmt_minor($summary['hpp_gross_minor']));
    metric('HPP dibalik (retur GOOD)', fmt_minor($summary['hpp_reversed_minor']),
        $summary['qty_good_returned'] . ' pcs GOOD');
    metric('Retur cacat/ditolak', $summary['qty_bad_returned'] . ' pcs',
        'tidak membalik HPP');
    ?>
</div>

<div class="grid grid--sidebar">
    <section class="panel">
        <div class="panel__head">
            <div>
                <div class="panel__title">Tren pendapatan &amp; laba kotor</div>
                <div class="panel__sub">Harian bila periode ≤ 31 hari, bulanan bila lebih panjang</div>
            </div>
        </div>
        <div class="panel__body">
            <?php
            $chartRows = [];
            foreach ($trend as $bucket) {
                $chartRows[] = ['label' => $bucket['label'], 'value' => $bucket['revenue_minor']];
            }
            report_bar_chart($chartRows, 'Batang = pendapatan bersih per periode (pendapatan setelah refund).');
            ?>
            <div class="table-wrap" style="margin-top:14px;">
                <table class="table table--compact">
                    <thead>
                        <tr><th>Periode</th><th class="cell-actions">Pendapatan</th>
                            <th class="cell-actions">HPP</th><th class="cell-actions">Laba kotor</th>
                            <th>Status</th></tr>
                    </thead>
                    <tbody>
                    <?php if (!$trend): ?>
                        <?php render_empty_row(5, 'Belum ada data'); ?>
                    <?php endif; ?>
                    <?php foreach ($trend as $bucket): ?>
                        <tr>
                            <td class="small"><?= e((string) $bucket['label']) ?></td>
                            <td class="cell-actions small"><?= e(fmt_minor((int) $bucket['revenue_minor'])) ?></td>
                            <td class="cell-actions small"><?= e(fmt_minor((int) $bucket['hpp_minor'])) ?></td>
                            <td class="cell-actions small"><strong><?= e(fmt_minor((int) $bucket['profit_minor'])) ?></strong></td>
                            <td><?= $bucket['final'] ? badge('Final', 'ok') : badge('Belum final', 'warn') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    <div class="stack">
        <section class="panel">
            <div class="panel__head">
                <div>
                    <div class="panel__title">Per kanal</div>
                    <div class="panel__sub">Offline · Shopee · TikTok · Website</div>
                </div>
            </div>
            <div class="table-wrap">
                <table class="table table--compact">
                    <thead>
                        <tr><th>Kanal</th><th class="cell-actions">Pesanan</th>
                            <th class="cell-actions">Pendapatan</th><th class="cell-actions">Laba kotor</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($byChannel as $channel => $data): ?>
                        <tr>
                            <td class="small"><?= e((string) $data['label']) ?>
                                <?= $data['final'] ? '' : badge('Belum final', 'warn') ?></td>
                            <td class="cell-actions small"><?= (int) $data['orders'] ?></td>
                            <td class="cell-actions small"><?= e(fmt_minor((int) $data['revenue_net_minor'])) ?></td>
                            <td class="cell-actions small"><?= e(fmt_minor((int) $data['gross_profit_minor'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="panel__body">
                <p class="small muted" style="margin:0;">Kanal Owner/Endorse/Giveaway bukan transaksi
                    pemasukan sehingga tidak pernah masuk omzet.</p>
            </div>
        </section>

        <section class="panel">
            <div class="panel__head">
                <div>
                    <div class="panel__title">Catatan metode</div>
                </div>
            </div>
            <div class="panel__body">
                <ul class="small muted" style="margin:0;padding-left:18px;">
                    <li>Pendapatan diakui saat <strong>diserahkan</strong> (SHIPPED/DITERIMA/SELESAI).</li>
                    <li>Refund <strong>PENDING</strong> belum mengurangi pendapatan, tetapi membuat status
                        laporan belum final.</li>
                    <li>HPP dibalik hanya untuk barang retur <strong>GOOD</strong>; cacat/ditolak tidak.</li>
                    <li>Laba kotor memakai HPP referensi — bukan laporan laba akuntansi lengkap dan
                        belum memasukkan biaya iklan/biaya marketplace.</li>
                </ul>
            </div>
        </section>
    </div>
</div>

<section class="panel" style="margin-top:18px;">
    <div class="panel__head">
        <div>
            <div class="panel__title">Detail per <?= $view === 'sku' ? 'SKU' : ($view === 'product' ? 'produk' : 'kanal') ?></div>
            <div class="panel__sub">Diskon header dialokasikan pro-rata per baris · sebelum refund</div>
        </div>
        <div class="panel__actions">
            <?php foreach (['channel' => 'Per kanal', 'product' => 'Per produk', 'sku' => 'Per SKU'] as $key => $label): ?>
                <a class="btn btn--ghost btn--sm <?= $view === $key ? 'is-active' : '' ?>"
                   href="<?= e(url('reports.sales', array_filter([
                       'period' => $period['key'], 'from' => $from, 'to' => $to,
                       'channel' => $filters['channel'] ?: null,
                       'series' => $filters['series_id'] ?: null,
                       'product' => $filters['product_id'] ?: null,
                       'sku' => $filters['sku_id'] ?: null,
                       'view' => $key,
                   ]))) ?>"><?= e($label) ?></a>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="table-wrap">
        <table class="table">
            <thead>
                <?php if ($view === 'channel'): ?>
                    <tr><th>Kanal</th><th class="cell-actions">Pesanan</th><th class="cell-actions">Unit</th>
                        <th class="cell-actions">Pendapatan kotor</th><th class="cell-actions">Refund</th>
                        <th class="cell-actions">Pendapatan bersih</th><th class="cell-actions">HPP net</th>
                        <th class="cell-actions">Laba kotor</th><th>Status</th></tr>
                <?php elseif ($view === 'product'): ?>
                    <tr><th>Produk</th><th>Series</th><th class="cell-actions">Unit</th>
                        <th class="cell-actions">Diskon (pro-rata)</th><th class="cell-actions">Pendapatan</th>
                        <th class="cell-actions">HPP</th><th class="cell-actions">Laba kotor</th><th>Status</th></tr>
                <?php else: ?>
                    <tr><th>SKU</th><th>Produk / Variasi</th><th class="cell-actions">Unit</th>
                        <th class="cell-actions">Pendapatan</th><th class="cell-actions">HPP</th>
                        <th class="cell-actions">Laba kotor</th><th>Status</th></tr>
                <?php endif; ?>
            </thead>
            <tbody>
            <?php if ($view === 'channel'): ?>
                <?php foreach ($byChannel as $channel => $data): ?>
                    <tr>
                        <td><strong><?= e((string) $data['label']) ?></strong></td>
                        <td class="cell-actions small"><?= (int) $data['orders'] ?></td>
                        <td class="cell-actions small"><?= (int) $data['units'] ?></td>
                        <td class="cell-actions small"><?= e(fmt_minor((int) $data['revenue_gross_minor'])) ?></td>
                        <td class="cell-actions small"><?= e(fmt_minor((int) $data['refund_completed_minor'])) ?></td>
                        <td class="cell-actions small"><?= e(fmt_minor((int) $data['revenue_net_minor'])) ?></td>
                        <td class="cell-actions small"><?= e(fmt_minor((int) $data['hpp_net_minor'])) ?></td>
                        <td class="cell-actions"><strong><?= e(fmt_minor((int) $data['gross_profit_minor'])) ?></strong></td>
                        <td><?= $data['final'] ? badge('Final', 'ok') : badge('Belum final', 'warn') ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php elseif ($view === 'product'): ?>
                <?php if (!$byProduct): ?>
                    <?php render_empty_row(8, 'Belum ada penjualan pada periode ini'); ?>
                <?php endif; ?>
                <?php foreach ($byProduct as $row): ?>
                    <tr>
                        <td class="small"><strong><?= e((string) $row['product_name']) ?></strong></td>
                        <td class="small muted"><?= e((string) ($row['series_name'] ?? '—')) ?></td>
                        <td class="cell-actions small"><?= (int) $row['units'] ?></td>
                        <td class="cell-actions small"><?= e(fmt_minor((int) $row['discount_share_minor'])) ?></td>
                        <td class="cell-actions small"><?= e(fmt_minor((int) $row['revenue_minor'])) ?></td>
                        <td class="cell-actions small"><?= e(fmt_minor((int) $row['hpp_minor'])) ?></td>
                        <td class="cell-actions small"><strong><?= e(fmt_minor((int) $row['profit_minor'])) ?></strong></td>
                        <td><?= $row['final'] ? badge('Final', 'ok') : badge('HPP kurang', 'warn') ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <?php if (!$bySku): ?>
                    <?php render_empty_row(7, 'Belum ada penjualan pada periode ini'); ?>
                <?php endif; ?>
                <?php foreach ($bySku as $row): ?>
                    <tr>
                        <td class="small"><code><?= e((string) $row['sku_code']) ?></code></td>
                        <td class="small"><?= e((string) $row['product_name']) ?>
                            <span class="muted">/ <?= e((string) $row['color']) ?> / <?= e((string) $row['size']) ?></span></td>
                        <td class="cell-actions small"><?= (int) $row['units'] ?></td>
                        <td class="cell-actions small"><?= e(fmt_minor((int) $row['revenue_minor'])) ?></td>
                        <td class="cell-actions small"><?= e(fmt_minor((int) $row['hpp_minor'])) ?></td>
                        <td class="cell-actions small"><strong><?= e(fmt_minor((int) $row['profit_minor'])) ?></strong></td>
                        <td><?= $row['final'] ? badge('Final', 'ok') : badge('HPP kurang', 'warn') ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<section class="panel" style="margin-top:18px;">
    <div class="panel__head">
        <div>
            <div class="panel__title">Pesanan dalam laporan</div>
            <div class="panel__sub"><?= $orderTotal ?> pesanan diakui · klik untuk membuka detail</div>
        </div>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr><th>Nomor</th><th>Kanal</th><th>Tanggal kirim</th><th class="cell-actions">Unit</th>
                    <th class="cell-actions">Pendapatan</th><th class="cell-actions">Refund</th>
                    <th class="cell-actions">HPP net</th><th class="cell-actions">Laba kotor</th><th></th></tr>
            </thead>
            <tbody>
            <?php if (!$orders): ?>
                <?php render_empty_row(9, 'Belum ada pesanan diakui pada periode ini',
                    'Pesanan dihitung setelah barang diserahkan (halaman Pengiriman).'); ?>
            <?php endif; ?>
            <?php foreach ($orders as $order):
                $gross = (int) $order['subtotal_minor'] - (int) $order['discount_minor'];
                $refunded = (int) $order['refund_minor'];
                $net = $gross - $refunded;
                $hppNet = (int) $order['hpp_total_minor'] - (int) $order['hpp_reversed_minor'];
                $available = (int) $order['hpp_available'] === 1;
                $pending = (int) $order['refund_pending_minor'] > 0; ?>
                <tr>
                    <td><code><?= e((string) $order['number']) ?></code></td>
                    <td class="small"><?= e(sales_channel_label((string) $order['channel'])) ?></td>
                    <td class="small"><?= e(fmt_date(substr((string) $order['shipped_at'], 0, 10))) ?></td>
                    <td class="cell-actions small"><?= (int) $order['qty_total'] ?></td>
                    <td class="cell-actions small"><?= e(fmt_minor($net)) ?></td>
                    <td class="cell-actions small"><?= $refunded > 0 ? e(fmt_minor($refunded)) : '—' ?></td>
                    <td class="cell-actions small"><?= $available ? e(fmt_minor($hppNet)) : '—' ?></td>
                    <td class="cell-actions small"><?= $available && !$pending
                        ? '<strong>' . e(fmt_minor($net - $hppNet)) . '</strong>'
                        : '<span class="muted">belum final</span>' ?></td>
                    <td class="cell-actions">
                        <a class="btn btn--ghost btn--sm"
                           href="<?= e(url('sales.offline', ['view' => $order['id']])) ?>">Buka</a>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php render_pagination('reports.sales', $pager['page'], $pager['pages'], $orderTotal, array_filter([
        'period' => $period['key'], 'from' => $from, 'to' => $to,
        'channel' => $filters['channel'] ?: null,
        'series' => $filters['series_id'] ?: null,
        'product' => $filters['product_id'] ?: null,
        'sku' => $filters['sku_id'] ?: null,
        'view' => $view,
    ])); ?>
</section>
<?php
layout_app_end();

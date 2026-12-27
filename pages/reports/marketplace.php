<?php
/**
 * Laporan → Marketplace (S12). READ-ONLY.
 *
 * Sumber: sales_orders (kanal SHOPEE/TIKTOKSHOP), marketplace_settlements,
 * marketplace_settlement_lines, payments (SETTLEMENT), sales_refunds, serta
 * riwayat impor. Nilai pesanan BUKAN uang masuk; hanya pencairan yang masuk kas.
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

report_guard_readonly('reports.marketplace');
require_once __DIR__ . '/_shared.php';

$period = report_period();
$from = $period['from'];
$to = $period['to'];

$data = report_marketplace_summary($from, $to);
$settlements = report_marketplace_settlements($from, $to);
$imports = report_marketplace_imports($from, $to);

$pageTitle = 'Laporan Marketplace';
$pageSubtitle = 'Laporan';
layout_app_start($pageTitle, $pageSubtitle);
?>
<div class="page-intro">
    <span class="section-label">Laporan</span>
    <h1>Laporan Marketplace</h1>
    <p>Shopee dan TikTok Shop terpisah beserta ringkasan gabungan: pesanan, pembatalan, refund,
        settlement, potongan, dan pencairan bertahap. <strong>Nilai bersih settlement bukan uang
        masuk</strong> — hanya pencairan yang benar-benar diterima yang menambah Kas &amp; Bank.</p>
</div>

<?php
report_filter_bar('reports.marketplace', $period);
report_period_note($period, 'Pesanan: tanggal pesanan · Settlement: tanggal settlement · Pencairan: tanggal masuk');
?>

<div class="kpi-grid">
    <?php
    stat_card('Pesanan marketplace', (string) $data['total']['orders'],
        $data['total']['cancelled'] . ' dibatalkan · ' . $data['total']['processing'] . ' diproses',
        'brand', 'cart');
    stat_card('Nilai pesanan', fmt_minor($data['total']['order_value']),
        'bukan uang masuk', 'info', 'wallet');
    stat_card('Nilai bersih settlement', fmt_minor($data['total']['net']),
        'potongan ' . fmt_minor($data['total']['deductions']), 'ok', 'check');
    stat_card('Sudah dicairkan', fmt_minor($data['total']['received']),
        'sisa ' . fmt_minor($data['total']['outstanding']),
        $data['total']['outstanding'] > 0 ? 'warn' : 'ok', 'history');
    ?>
</div>

<div class="grid grid--sidebar">
    <section class="panel">
        <div class="panel__head">
            <div>
                <div class="panel__title">Per platform</div>
                <div class="panel__sub">Shopee &amp; TikTok Shop</div>
            </div>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr><th>Platform</th><th class="cell-actions">Pesanan</th>
                        <th class="cell-actions">Dibatalkan</th><th class="cell-actions">Diskon/refund</th>
                        <th class="cell-actions">Penjualan (dikirim)</th><th class="cell-actions">Net settlement</th>
                        <th class="cell-actions">Diterima</th><th class="cell-actions">Sisa</th></tr>
                </thead>
                <tbody>
                <?php foreach ($data['per_channel'] as $channel => $row): ?>
                    <tr>
                        <td><strong><?= e((string) $row['label']) ?></strong></td>
                        <td class="cell-actions small"><?= (int) $row['orders']['orders'] ?></td>
                        <td class="cell-actions small"><?= (int) $row['orders']['cancelled'] ?></td>
                        <td class="cell-actions small"><?= e(fmt_minor((int) $row['refund_minor'])) ?></td>
                        <td class="cell-actions small"><?= e(fmt_minor((int) $row['orders']['revenue_minor'])) ?></td>
                        <td class="cell-actions small"><?= e(fmt_minor((int) $row['settlement']['net'])) ?></td>
                        <td class="cell-actions small"><?= e(fmt_minor((int) $row['settlement']['received'])) ?></td>
                        <td class="cell-actions small"><?= e(fmt_minor((int) $row['settlement']['outstanding'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                <tr>
                    <th>Total</th>
                    <th class="cell-actions"><?= (int) $data['total']['orders'] ?></th>
                    <th class="cell-actions"><?= (int) $data['total']['cancelled'] ?></th>
                    <th class="cell-actions"><?= e(fmt_minor($data['total']['refund_minor'])) ?></th>
                    <th class="cell-actions"><?= e(fmt_minor($data['total']['revenue'])) ?></th>
                    <th class="cell-actions"><?= e(fmt_minor($data['total']['net'])) ?></th>
                    <th class="cell-actions"><?= e(fmt_minor($data['total']['received'])) ?></th>
                    <th class="cell-actions"><?= e(fmt_minor($data['total']['outstanding'])) ?></th>
                </tr>
                </tbody>
            </table>
        </div>
    </section>

    <div class="stack">
        <section class="panel">
            <div class="panel__head">
                <div>
                    <div class="panel__title">Status dapat dicairkan</div>
                </div>
            </div>
            <div class="panel__body">
                <div class="metrics">
                    <?php
                    metric('Belum dicairkan', (string) $data['total']['pending'], 'settlement');
                    metric('Dicairkan sebagian', (string) $data['total']['partial']);
                    metric('Sudah diterima', (string) ($data['total']['pending'] + $data['total']['partial'] > 0
                        ? '—' : 'semua'), 'status per dokumen');
                    metric('Pencairan diterima', fmt_minor($data['total']['payout_minor']),
                        $data['total']['payout_docs'] . ' penerimaan');
                    ?>
                </div>
                <div class="alert alert--info" style="margin-top:12px;">
                    <?= icon('info', 16) ?>
                    <div>Potongan marketplace hanya untuk analisis — <strong>bukan pengeluaran</strong>.
                        Biaya yang benar-benar keluar dicatat di Pengeluaran.</div>
                </div>
            </div>
        </section>

        <section class="panel">
            <div class="panel__head">
                <div>
                    <div class="panel__title">Pesanan &amp; pembatalan</div>
                </div>
            </div>
            <div class="panel__body">
                <div class="metrics">
                    <?php
                    metric('Diproses (belum dikirim)', (string) $data['total']['processing']);
                    metric('Sudah diserahkan', (string) $data['total']['shipped']);
                    metric('Dibatalkan', (string) $data['total']['cancelled']);
                    metric('Dikembalikan', (string) $data['total']['refunded']);
                    ?>
                </div>
            </div>
        </section>
    </div>
</div>

<section class="panel" style="margin-top:18px;">
    <div class="panel__head">
        <div>
            <div class="panel__title">Settlement &amp; pencairan</div>
            <div class="panel__sub"><?= count($settlements) ?> dokumen pada periode</div>
        </div>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr><th>Nomor</th><th>Platform</th><th>Referensi</th><th>Tanggal</th>
                    <th class="cell-actions">Penjualan</th><th class="cell-actions">Potongan</th>
                    <th class="cell-actions">Bersih</th><th class="cell-actions">Diterima</th>
                    <th class="cell-actions">Pencairan</th><th>Status</th></tr>
            </thead>
            <tbody>
            <?php if (!$settlements): ?>
                <?php render_empty_row(10, 'Belum ada settlement pada periode ini',
                    'Impor file settlement di halaman Shopee/TikTok.'); ?>
            <?php endif; ?>
            <?php foreach ($settlements as $row):
                $status = marketplace_settlement_status($row);
                $meta = marketplace_settlement_status_meta($status);
                $deduction = (int) $row['voucher_discount_minor'] + (int) $row['admin_fee_minor']
                    + (int) $row['service_fee_minor'] + (int) $row['promo_fee_minor']
                    + (int) $row['affiliate_fee_minor'] + (int) $row['other_deduction_minor']
                    + (int) $row['refund_minor'] - (int) $row['adjustment_minor']; ?>
                <tr>
                    <td><code><?= e((string) $row['number']) ?></code></td>
                    <td class="small"><?= e(marketplace_channel_label((string) $row['channel'])) ?></td>
                    <td class="small"><?= e((string) $row['reference']) ?></td>
                    <td class="small"><?= e(fmt_date((string) $row['settlement_date'])) ?></td>
                    <td class="cell-actions small"><?= e(fmt_minor((int) $row['gross_sales_minor'])) ?></td>
                    <td class="cell-actions small"><?= e(fmt_minor($deduction)) ?></td>
                    <td class="cell-actions small"><strong><?= e(fmt_minor((int) $row['net_settlement_minor'])) ?></strong></td>
                    <td class="cell-actions small"><?= e(fmt_minor((int) $row['received_minor'])) ?></td>
                    <td class="cell-actions small muted"><?= (int) $row['payout_count'] ?>×</td>
                    <td><?= badge($meta['label'], $meta['tone']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<?php
$finSummary = mf_finance_summary('TIKTOKSHOP');
$finPeriods = mf_period_list('TIKTOKSHOP');
?>
<section class="panel" style="margin-top:18px;">
    <div class="panel__head">
        <div>
            <div class="panel__title">Keuangan TikTok Shop — laporan periode</div>
            <div class="panel__sub">Net settlement (masih saldo TikTok) ≠ uang di rekening (penarikan berhasil) ·
                jumlah penarikan tercatat ke Kas &amp; Bank: <?= e(fmt_minor((int) $finSummary['withdrawn_recorded_minor'])) ?></div>
        </div>
    </div>
    <div class="panel__body">
        <div class="metrics" style="margin-bottom:12px;">
            <?php
            metric('Pendapatan (laporan)', fmt_minor((int) $finSummary['income_minor']));
            metric('Biaya marketplace', fmt_minor((int) $finSummary['cost_minor']));
            metric('Penyesuaian', fmt_minor((int) $finSummary['adjustment_minor']));
            metric('Net settlement', fmt_minor((int) $finSummary['net_settlement_minor']));
            metric('Penarikan ke bank', fmt_minor((int) $finSummary['withdrawn_minor']));
            metric('Belum ditarik', fmt_minor((int) $finSummary['not_yet_withdrawn_minor']));
            ?>
        </div>
        <div class="table-wrap">
            <table class="table table--compact">
                <thead><tr><th>Periode</th><th class="cell-actions">Pendapatan</th><th class="cell-actions">Biaya</th>
                    <th class="cell-actions">Penyesuaian</th><th class="cell-actions">Net settlement</th><th>Rekonsiliasi</th></tr></thead>
                <tbody>
                <?php if (!$finPeriods): ?>
                    <?php render_empty_row(6, 'Belum ada laporan keuangan TikTok diimpor'); ?>
                <?php endif; ?>
                <?php foreach ($finPeriods as $fp): ?>
                    <tr>
                        <td class="small"><strong><?= e((string) $fp['period_start']) ?></strong> – <?= e((string) $fp['period_end']) ?></td>
                        <td class="cell-actions small"><?= e(fmt_minor((int) $fp['income_minor'])) ?></td>
                        <td class="cell-actions small"><?= e(fmt_minor((int) $fp['cost_minor'])) ?></td>
                        <td class="cell-actions small"><?= e(fmt_minor((int) $fp['adjustment_minor'])) ?></td>
                        <td class="cell-actions"><strong><?= e(fmt_minor((int) $fp['net_minor'])) ?></strong></td>
                        <td class="small"><?= $fp['recon_status'] === 'MATCHED' ? badge('Cocok', 'ok') : badge('Beda', 'danger') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>

<section class="panel" style="margin-top:18px;">
    <div class="panel__head">
        <div>
            <div class="panel__title">Riwayat impor</div>
            <div class="panel__sub"><?= count($imports) ?> batch pada periode</div>
        </div>
    </div>
    <div class="table-wrap">
        <table class="table table--compact">
            <thead>
                <tr><th>Nomor</th><th>Platform</th><th>Jenis</th><th>File</th>
                    <th class="cell-actions">Baris</th><th class="cell-actions">Siap</th>
                    <th class="cell-actions">Bermasalah</th><th>Status</th><th>Waktu</th></tr>
            </thead>
            <tbody>
            <?php if (!$imports): ?>
                <?php render_empty_row(9, 'Belum ada impor marketplace pada periode ini'); ?>
            <?php endif; ?>
            <?php foreach ($imports as $batch): ?>
                <tr>
                    <td class="small"><code><?= e((string) $batch['number']) ?></code></td>
                    <td class="small"><?= e(marketplace_channel_label((string) $batch['channel'])) ?></td>
                    <td class="small"><?= e(marketplace_kind_label((string) $batch['kind'])) ?></td>
                    <td class="small muted"><?= e((string) $batch['file_name']) ?></td>
                    <td class="cell-actions small"><?= (int) $batch['row_count'] ?></td>
                    <td class="cell-actions small"><?= (int) $batch['ready_count'] ?></td>
                    <td class="cell-actions small"><?= (int) $batch['error_count'] + (int) $batch['need_mapping_count'] ?></td>
                    <td><?= badge((string) $batch['status'], (string) $batch['status'] === 'IMPORTED' ? 'ok'
                        : ((string) $batch['status'] === 'PARTIAL' ? 'warn' : 'info')) ?></td>
                    <td class="small muted"><?= e(fmt_datetime((string) $batch['created_at'])) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php
layout_app_end();

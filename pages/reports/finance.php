<?php
/**
 * Laporan → Keuangan (S12). READ-ONLY.
 *
 * Sumber: finance_transactions (POSTED), finance_accounts, finance_expenses,
 * finance_capital, finance_loans. Transfer antar-akun TIDAK dihitung sebagai
 * pemasukan/pengeluaran (dipisah dan hanya informasi).
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

report_guard_readonly('reports.finance');
require_once __DIR__ . '/_shared.php';

$period = report_period();
$from = $period['from'];
$to = $period['to'];

$summary = report_finance_summary($from, $to);
$byType = report_finance_by_type($from, $to);
$flow = report_finance_flow($from, $to);

$pageTitle = 'Laporan Keuangan';
$pageSubtitle = 'Laporan';
layout_app_start($pageTitle, $pageSubtitle);
?>
<div class="page-intro">
    <span class="section-label">Laporan</span>
    <h1>Laporan Keuangan</h1>
    <p>Pemasukan operasional, pendanaan, pengeluaran, saldo kas &amp; bank, dan arus kas per periode.
        <strong>Transfer antar-akun bukan pemasukan dan bukan pengeluaran</strong> — hanya
        memindahkan uang antar akun.</p>
</div>

<?php
report_filter_bar('reports.finance', $period);
report_period_note($period, 'Hanya transaksi POSTED (yang dibatalkan tidak dihitung)');
?>

<div class="kpi-grid">
    <?php
    stat_card('Pemasukan operasional', fmt_minor($summary['operating_in']),
        'penjualan & pencairan yang uangnya diterima', 'brand', 'wallet');
    stat_card('Pengeluaran', fmt_minor($summary['expense_out_minor']),
        $summary['expense_operating'] > 0
            ? 'beban ' . fmt_minor($summary['expense_operating']) : 'kas keluar', 'warn', 'cart');
    stat_card('Arus kas bersih', fmt_minor($summary['net_cash_minor']),
        'masuk − keluar (tanpa transfer)', $summary['net_cash_minor'] >= 0 ? 'ok' : 'danger', 'history');
    stat_card('Saldo Kas & Bank', fmt_minor($summary['cash_total_minor']),
        'saldo saat ini (bukan periode)', 'info', 'check');
    ?>
</div>

<div class="metrics" style="margin-bottom:18px;">
    <?php
    metric('Pemasukan operasional', fmt_minor($summary['operating_in']));
    metric('Pendanaan masuk', fmt_minor($summary['funding_in']), 'modal & pinjaman');
    metric('Lain-lain masuk', fmt_minor($summary['other_in']), 'penyesuaian kas');
    metric('Total uang masuk', fmt_minor($summary['total_in']));
    metric('Pengeluaran', fmt_minor($summary['expense_out_minor']), 'beban & aset');
    metric('Refund pembeli', fmt_minor($summary['refund_out_minor']));
    metric('Pembayaran pinjaman', fmt_minor($summary['loan_payment_minor']));
    metric('Lain-lain keluar', fmt_minor($summary['other_out']));
    metric('Total uang keluar', fmt_minor($summary['total_out']));
    metric('Transfer (info)', fmt_minor($summary['transfer_in']), 'bukan masuk/keluar');
    ?>
</div>

<div class="grid grid--sidebar">
    <section class="panel">
        <div class="panel__head">
            <div>
                <div class="panel__title">Arus kas per periode</div>
                <div class="panel__sub">Transfer antar-akun tidak dihitung</div>
            </div>
        </div>
        <div class="panel__body">
            <?php
            $chart = [];
            foreach ($flow as $bucket) {
                $chart[] = ['label' => $bucket['label'], 'value' => (int) $bucket['net_minor']];
            }
            report_bar_chart($chart, 'Batang = arus kas bersih (uang masuk − uang keluar) per periode.');
            ?>
            <div class="table-wrap" style="margin-top:14px;">
                <table class="table table--compact">
                    <thead>
                        <tr><th>Periode</th><th class="cell-actions">Uang masuk</th>
                            <th class="cell-actions">Uang keluar</th><th class="cell-actions">Bersih</th></tr>
                    </thead>
                    <tbody>
                    <?php if (!$flow): ?>
                        <?php render_empty_row(4, 'Belum ada arus kas'); ?>
                    <?php endif; ?>
                    <?php foreach ($flow as $bucket): ?>
                        <tr>
                            <td class="small"><?= e((string) $bucket['label']) ?></td>
                            <td class="cell-actions small"><?= e(fmt_minor((int) $bucket['cash_in_minor'])) ?></td>
                            <td class="cell-actions small"><?= e(fmt_minor((int) $bucket['cash_out_minor'])) ?></td>
                            <td class="cell-actions small"><strong><?= e(fmt_minor((int) $bucket['net_minor'])) ?></strong></td>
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
                    <div class="panel__title">Saldo per akun</div>
                    <div class="panel__sub">Saldo saat ini</div>
                </div>
            </div>
            <div class="panel__body stack stack--sm">
                <?php foreach ($summary['cash_accounts'] as $account): ?>
                    <div class="meta-row">
                        <span class="meta-row__key"><?= e((string) $account['name']) ?>
                            <span class="small muted"><?= e(finance_account_type_label((string) $account['type'])) ?></span></span>
                        <span class="meta-row__val"><strong><?= e(fmt_minor((int) $account['balance_minor'])) ?></strong></span>
                    </div>
                <?php endforeach; ?>
                <div class="divider"></div>
                <div class="meta-row">
                    <span class="meta-row__key">Total</span>
                    <span class="meta-row__val"><strong><?= e(fmt_minor($summary['cash_total_minor'])) ?></strong></span>
                </div>
            </div>
        </section>

        <section class="panel">
            <div class="panel__head">
                <div>
                    <div class="panel__title">Modal &amp; pinjaman</div>
                    <div class="panel__sub">Bukan pendapatan usaha</div>
                </div>
            </div>
            <div class="panel__body">
                <div class="metrics">
                    <?php
                    metric('Modal pemilik (periode)', fmt_minor($summary['capital_minor']));
                    metric('Penarikan pemilik', fmt_minor($summary['withdrawal_minor']));
                    metric('Pinjaman diterima', fmt_minor($summary['loan_accepted_minor']), 'total');
                    metric('Sisa pinjaman', fmt_minor($summary['loan_remaining_minor']));
                    ?>
                </div>
            </div>
        </section>

        <section class="panel">
            <div class="panel__head">
                <div>
                    <div class="panel__title">Pengeluaran</div>
                    <div class="panel__sub">Nilai dokumen vs kas keluar</div>
                </div>
            </div>
            <div class="panel__body">
                <div class="metrics">
                    <?php
                    metric('Beban operasional', fmt_minor($summary['expense_operating']));
                    metric('Pembelian aset', fmt_minor($summary['expense_capex']));
                    metric('Dibayar di muka', fmt_minor($summary['expense_prepaid']));
                    metric('Sudah dibayar', fmt_minor($summary['expense_paid']));
                    metric('Sisa belum dibayar', fmt_minor($summary['expense_remaining']));
                    ?>
                </div>
            </div>
        </section>
    </div>
</div>

<section class="panel" style="margin-top:18px;">
    <div class="panel__head">
        <div>
            <div class="panel__title">Rincian per jenis transaksi</div>
            <div class="panel__sub"><?= $summary['transactions'] ?> transaksi POSTED pada periode</div>
        </div>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr><th>Jenis</th><th>Arah</th><th>Kelas</th>
                    <th class="cell-actions">Transaksi</th><th class="cell-actions">Nominal</th></tr>
            </thead>
            <tbody>
            <?php if (!$byType): ?>
                <?php render_empty_row(5, 'Belum ada transaksi pada periode ini'); ?>
            <?php endif; ?>
            <?php foreach ($byType as $row):
                $type = (string) $row['type'];
                $isTransfer = $type === 'TRANSFER'; ?>
                <tr>
                    <td class="small"><?= e(finance_type_label($type)) ?>
                        <?= $isTransfer ? badge('Bukan masuk/keluar', 'muted') : '' ?></td>
                    <td class="small"><?= $row['direction'] === 'IN' ? 'Masuk' : 'Keluar' ?></td>
                    <td class="small muted"><?= e(finance_type_class($type)) ?></td>
                    <td class="cell-actions small"><?= (int) $row['transactions'] ?></td>
                    <td class="cell-actions small"><strong><?= e(fmt_minor((int) $row['amount_minor'])) ?></strong></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="panel__body">
        <p class="small muted" style="margin:0;">Modal, pinjaman, dan pengembalian piutang menambah kas
            tetapi <strong>bukan pendapatan usaha</strong>. Transfer hanya memindahkan uang antar akun.</p>
    </div>
</section>
<?php
layout_app_end();

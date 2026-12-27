<?php
/**
 * Keuangan → Ringkasan (S9).
 *
 * Bahasa awam, bukan tampilan akuntansi: kartu saldo, pemasukan operasional,
 * pendanaan (modal/pinjaman), dan arus kas periode.
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

$period = stock_period_filters();
$from = $period['from'] !== '' ? $period['from'] : date('Y-m-01');
$to = $period['to'] !== '' ? $period['to'] : hpp_today();
if ($from > $to) {
    [$from, $to] = [$to, $from];
}

$cash = finance_cash_summary();
$summary = finance_period_summary($from, $to);
$loan = finance_loan_summary();
$owners = finance_owner_summaries();

$totalCapital = 0;
$totalWithdraw = 0;
$totalTarget = 0;
foreach ($owners as $owner) {
    $totalCapital += $owner['capital_minor'];
    $totalWithdraw += $owner['withdrawn_minor'];
    $totalTarget += $owner['target_minor'];
}

$recent = finance_transaction_list(['from' => $from, 'to' => $to], 12, 0);
$recentCount = finance_transaction_count(['from' => $from, 'to' => $to]);
$expenseOut = finance_out_by_type($from, $to);

$pageTitle = 'Ringkasan Keuangan';
$pageSubtitle = 'Keuangan';
layout_app_start($pageTitle, $pageSubtitle);
?>
<div class="page-intro">
    <span class="section-label">Keuangan</span>
    <h1>Ringkasan Keuangan</h1>
    <p>Gambaran uang yang benar-benar ada: saldo Kas &amp; Bank, pemasukan operasional,
        dan pendanaan (modal pemilik &amp; pinjaman). <strong>Modal dan pinjaman bukan
        pendapatan usaha</strong> — keduanya hanya menambah kas.</p>
</div>

<form method="get" action="index.php" class="filter-bar" style="margin-bottom:16px;">
    <input type="hidden" name="r" value="finance.overview">
    <div class="field">
        <label for="ov-from">Dari tanggal</label>
        <input class="input" type="date" id="ov-from" name="from" value="<?= e($from) ?>">
    </div>
    <div class="field">
        <label for="ov-to">Sampai tanggal</label>
        <input class="input" type="date" id="ov-to" name="to" value="<?= e($to) ?>">
    </div>
    <button class="btn btn--ghost" type="submit"><?= icon('search', 15) ?> Terapkan</button>
    <a class="btn btn--link" href="<?= e(url('finance.overview')) ?>">Bulan ini</a>
</form>

<div class="kpi-grid">
    <?php
    stat_card('Total saldo Kas & Bank', fmt_minor($cash['total_minor']),
        count($cash['accounts']) . ' akun', 'brand', 'wallet');
    stat_card('Pemasukan operasional', fmt_minor($summary['operating_in']),
        'penjualan yang uangnya diterima', 'ok', 'check');
    stat_card('Pengeluaran', fmt_minor($expenseOut['EXPENSE']),
        'uang keluar periode ini', 'warn', 'cart');
    stat_card('Dana pemilik (modal − penarikan)',
        fmt_minor($totalCapital - $totalWithdraw),
        'bukan pendapatan usaha', 'info', 'shield');
    ?>
</div>

<div class="grid grid--sidebar">
    <section class="panel">
        <div class="panel__head">
            <div>
                <div class="panel__title">Arus kas <?= e(fmt_date($from)) ?> – <?= e(fmt_date($to)) ?></div>
                <div class="panel__sub">Transfer antar-akun tidak dihitung sebagai pemasukan/pengeluaran</div>
            </div>
        </div>
        <div class="panel__body stack">
            <div class="metrics">
                <?php
                metric('Pemasukan operasional', fmt_minor($summary['operating_in']), 'penjualan');
                metric('Pendanaan masuk', fmt_minor($summary['funding_in']), 'modal & pinjaman');
                metric('Lain-lain masuk', fmt_minor($summary['other_in']), 'penyesuaian kas');
                metric('Total uang masuk', fmt_minor($summary['total_in']));
                metric('Pengeluaran', fmt_minor($expenseOut['EXPENSE']),
                    'uang keluar untuk beban & aset');
                metric('Refund pembeli', fmt_minor($expenseOut['REFUND']));
                metric('Pembayaran pinjaman', fmt_minor($summary['funding_out']), 'cicilan pokok');
                metric('Lain-lain keluar', fmt_minor($summary['other_out']), 'penyesuaian kas');
                metric('Total uang keluar', fmt_minor($summary['total_out']));
                ?>
            </div>
            <?php if ($summary['transfer_in'] > 0 || $summary['transfer_out'] > 0): ?>
                <div class="alert alert--info"><?= icon('info', 16) ?>
                    <div>Ada transfer antar-akun sebesar <?= e(fmt_minor($summary['transfer_in'])) ?>.
                        Transfer hanya memindahkan uang antar akun — <strong>tidak</strong> menambah
                        atau mengurangi total kekayaan usaha.</div></div>
            <?php endif; ?>
            <?php if ($summary['count'] === 0): ?>
                <div class="empty"><div class="empty__title">Belum ada pergerakan kas</div>
                    <div>Catat modal, pinjaman, atau hubungkan pembayaran penjualan ke kas.</div></div>
            <?php endif; ?>
        </div>
    </section>

    <div class="stack">
        <section class="panel">
            <div class="panel__head">
                <div>
                    <div class="panel__title">Saldo per akun</div>
                    <div class="panel__sub">Saldo dihitung dari riwayat transaksi</div>
                </div>
                <div class="panel__actions">
                    <a class="btn btn--ghost btn--sm" href="<?= e(url('finance.cash')) ?>">Kelola</a>
                </div>
            </div>
            <div class="panel__body stack stack--sm">
                <?php if (!$cash['accounts']): ?>
                    <div class="empty"><div class="empty__title">Belum ada akun</div>
                        <div>Tambahkan akun kas atau rekening di menu Kas &amp; Bank.</div></div>
                <?php endif; ?>
                <?php foreach ($cash['accounts'] as $account): ?>
                    <div class="meta-row">
                        <span class="meta-row__key"><?= e((string) $account['name']) ?>
                            <span class="small muted"><?= e(finance_account_type_label((string) $account['type'])) ?></span>
                        </span>
                        <span class="meta-row__val"><strong><?= e(fmt_minor((int) $account['balance_minor'])) ?></strong></span>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>

        <section class="panel">
            <div class="panel__head">
                <div>
                    <div class="panel__title">Modal pemilik</div>
                    <div class="panel__sub">Target, setoran, dan penarikan</div>
                </div>
                <div class="panel__actions">
                    <a class="btn btn--ghost btn--sm" href="<?= e(url('finance.funds')) ?>">Buka</a>
                </div>
            </div>
            <div class="panel__body stack stack--sm">
                <div class="metrics">
                    <?php
                    metric('Total modal disetor', fmt_minor($totalCapital));
                    metric('Total penarikan', fmt_minor($totalWithdraw));
                    metric('Saldo modal', fmt_minor($totalCapital - $totalWithdraw));
                    metric('Target gabungan', fmt_minor($totalTarget));
                    ?>
                </div>
                <?php foreach ($owners as $owner): ?>
                    <div class="meta-row">
                        <span class="meta-row__key"><?= e($owner['owner_name']) ?></span>
                        <span class="meta-row__val"><?= e(fmt_minor($owner['balance_minor'])) ?>
                            <span class="small muted">dari target
                                <?= e(fmt_minor($owner['target_minor'])) ?></span></span>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>

        <section class="panel">
            <div class="panel__head">
                <div>
                    <div class="panel__title">Pinjaman</div>
                    <div class="panel__sub">Kewajiban yang harus dibayar</div>
                </div>
                <div class="panel__actions">
                    <a class="btn btn--ghost btn--sm" href="<?= e(url('finance.funds')) ?>">Buka</a>
                </div>
            </div>
            <div class="panel__body stack stack--sm">
                <div class="metrics">
                    <?php
                    metric('Diterima', fmt_minor($loan['accepted_minor']), $loan['count'] . ' pinjaman');
                    metric('Sudah dibayar', fmt_minor($loan['paid_minor']));
                    metric('Sisa kewajiban', fmt_minor($loan['remaining_minor']), 'belum dibayar');
                    ?>
                </div>
                <p class="small muted">Pinjaman menambah kas sekaligus kewajiban — tidak dihitung
                    sebagai pendapatan usaha.</p>
            </div>
        </section>
    </div>
</div>

<section class="panel" style="margin-top:18px;">
    <div class="panel__head">
        <div>
            <div class="panel__title">Pergerakan kas terakhir</div>
            <div class="panel__sub"><?= $recentCount ?> transaksi pada periode ini</div>
        </div>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr><th>Tanggal</th><th>Nomor</th><th>Jenis</th><th>Akun</th>
                    <th class="cell-actions">Masuk</th><th class="cell-actions">Keluar</th>
                    <th>Keterangan</th></tr>
            </thead>
            <tbody>
            <?php if (!$recent): ?>
                <?php render_empty_row(7, 'Belum ada transaksi', 'Pergerakan kas akan tampil di sini.'); ?>
            <?php endif; ?>
            <?php foreach ($recent as $tx): ?>
                <tr>
                    <td class="small"><?= e(fmt_date((string) $tx['trx_date'])) ?></td>
                    <td><code><?= e((string) $tx['number']) ?></code></td>
                    <td class="small"><?= e(finance_type_label((string) $tx['type'])) ?></td>
                    <td class="small"><?= e((string) $tx['account_name']) ?></td>
                    <td class="cell-actions small">
                        <?= $tx['direction'] === 'IN' ? '<strong>' . e(fmt_minor((int) $tx['amount_minor'])) . '</strong>' : '—' ?>
                    </td>
                    <td class="cell-actions small">
                        <?= $tx['direction'] === 'OUT' ? '<strong>' . e(fmt_minor((int) $tx['amount_minor'])) . '</strong>' : '—' ?>
                    </td>
                    <td class="small muted"><?= e((string) ($tx['note'] ?? $tx['reference'] ?? '—')) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php
layout_app_end();

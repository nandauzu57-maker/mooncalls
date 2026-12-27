<?php
/**
 * Keuangan → Pemasukan (S9).
 *
 * Pusat data uang masuk: pemasukan operasional (pembayaran penjualan), pendanaan
 * (modal & pinjaman), serta panel untuk menghubungkan pembayaran penjualan (S7) dan
 * refund (S8) ke kas — satu dokumen tepat satu transaksi.
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

$canPost = can('finance.income', 'EDIT');

$backTo = static function (array $params = []): never {
    redirect_to('finance.income', $params);
};

if (is_post()) {
    csrf_guard();
    $action = (string) input('action', '');

    try {
        if ($action === 'post_payments') {
            require_permission('finance.income', 'EDIT');
            $accountId = input_int('account_id');
            $pending = finance_unposted_sales_payments();
            if (!$pending) {
                flash('success', 'Tidak ada pembayaran penjualan yang menunggu dicatat ke kas.');
                $backTo();
            }

            $posted = 0;
            $total = 0;
            $failed = [];
            foreach ($pending as $payment) {
                try {
                    $result = finance_post_sales_payment((int) $payment['id'], $accountId ?: null);
                    if ($result['posted']) {
                        $posted++;
                        $total += $result['amount_minor'];
                    }
                } catch (Throwable $e) {
                    $failed[] = $payment['order_number'] . ': ' . $e->getMessage();
                }
            }

            if ($posted > 0) {
                flash('success', $posted . ' pembayaran penjualan dicatat ke kas (total '
                    . fmt_minor($total) . ').');
            }
            if ($failed) {
                flash('error', 'Sebagian gagal: ' . implode(' · ', array_slice($failed, 0, 3)));
            }
            $backTo();
        }

        if ($action === 'post_refunds') {
            require_permission('finance.income', 'EDIT');
            $accountId = input_int('account_id');
            $pending = finance_unposted_refunds();
            if (!$pending) {
                flash('success', 'Tidak ada refund selesai yang menunggu dicatat ke kas.');
                $backTo();
            }

            $posted = 0;
            $total = 0;
            $failed = [];
            foreach ($pending as $refund) {
                try {
                    $result = finance_post_refund((int) $refund['id'], $accountId ?: null);
                    if ($result['posted']) {
                        $posted++;
                        $total += (int) $refund['amount_minor'];
                    }
                } catch (Throwable $e) {
                    $failed[] = $refund['number'] . ': ' . $e->getMessage();
                }
            }

            if ($posted > 0) {
                flash('success', $posted . ' refund dicatat sebagai kas keluar (total '
                    . fmt_minor($total) . ').');
            }
            if ($failed) {
                flash('error', 'Sebagian gagal: ' . implode(' · ', array_slice($failed, 0, 3)));
            }
            $backTo();
        }
    } catch (FinanceException $e) {
        flash('error', $e->getMessage());
        $backTo();
    } catch (Throwable $e) {
        error_log('[MOONCALLS NEXT] income: ' . $e->getMessage());
        flash('error', 'Data gagal disimpan. Coba lagi.');
        $backTo();
    }

    flash('error', 'Aksi tidak dikenali.');
    $backTo();
}

$period = stock_period_filters();
$from = $period['from'] !== '' ? $period['from'] : date('Y-m-01');
$to = $period['to'] !== '' ? $period['to'] : hpp_today();
if ($from > $to) {
    [$from, $to] = [$to, $from];
}

$filters = [
    'q' => filter_value('q'),
    'account_id' => (int) input('acc', '0'),
    'type' => filter_value('tp', array_keys(finance_transaction_types())),
    'direction' => 'IN',
    'from' => $from,
    'to' => $to,
];

$rows = db_all(
    "SELECT t.*, a.name AS account_name, u.name AS created_by_name
       FROM finance_transactions t
       JOIN finance_accounts a ON a.id = t.account_id
       LEFT JOIN users u ON u.id = t.created_by
      WHERE t.status = 'POSTED' AND t.direction = 'IN'
        AND t.trx_date >= :from AND t.trx_date <= :to
        AND t.type <> 'TRANSFER'
        " . ($filters['q'] !== '' ? "AND (t.number LIKE :q OR t.reference LIKE :q OR t.party_name LIKE :q OR t.note LIKE :q)" : '')
        . ($filters['account_id'] > 0 ? " AND t.account_id = :acc" : '')
        . ($filters['type'] !== '' ? " AND t.type = :tp" : '')
        . " ORDER BY t.trx_date DESC, t.id DESC LIMIT 200",
    array_filter([
        ':from' => $from, ':to' => $to,
        ':q' => $filters['q'] !== '' ? '%' . $filters['q'] . '%' : null,
        ':acc' => $filters['account_id'] > 0 ? $filters['account_id'] : null,
        ':tp' => $filters['type'] !== '' ? $filters['type'] : null,
    ], static fn($v) => $v !== null)
);

// Pengelompokan per kelas pemasukan.
$byClass = ['OPERATING' => 0, 'FUNDING' => 0, 'OTHER' => 0];
foreach (db_all(
    "SELECT type, COALESCE(SUM(amount_minor), 0) AS total
       FROM finance_transactions
      WHERE status = 'POSTED' AND direction = 'IN' AND type <> 'TRANSFER'
        AND trx_date >= :from AND trx_date <= :to
      GROUP BY type",
    [':from' => $from, ':to' => $to]
) as $row) {
    $class = finance_type_class((string) $row['type']);
    $byClass[$class] = ($byClass[$class] ?? 0) + (int) $row['total'];
}

$unpostedPayments = finance_unposted_sales_payments();
$unpostedRefunds = finance_unposted_refunds();
$accounts = finance_account_options();

$pageTitle = 'Pemasukan';
$pageSubtitle = 'Keuangan';
layout_app_start($pageTitle, $pageSubtitle);
?>
<div class="page-intro">
    <span class="section-label">Keuangan</span>
    <h1>Pemasukan</h1>
    <p>Semua uang yang <strong>benar-benar masuk</strong>. Pemasukan operasional berasal dari
        pembayaran penjualan yang diterima; modal &amp; pinjaman masuk sebagai
        <strong>pendanaan</strong> dan tidak dihitung sebagai pendapatan usaha. Transfer
        antar-akun tidak termasuk pemasukan.</p>
</div>

<form method="get" action="index.php" class="filter-bar" style="margin-bottom:16px;">
    <input type="hidden" name="r" value="finance.income">
    <div class="field">
        <label for="in-from">Dari</label>
        <input class="input" type="date" id="in-from" name="from" value="<?= e($from) ?>">
    </div>
    <div class="field">
        <label for="in-to">Sampai</label>
        <input class="input" type="date" id="in-to" name="to" value="<?= e($to) ?>">
    </div>
    <div class="field">
        <label for="in-q">Cari</label>
        <input class="input" type="text" id="in-q" name="q" value="<?= e($filters['q']) ?>"
               placeholder="Nomor / referensi / keterangan">
    </div>
    <div class="field">
        <label for="in-acc">Akun</label>
        <select class="select" id="in-acc" name="acc">
            <option value="">Semua akun</option>
            <?php foreach ($accounts as $id => $label): ?>
                <option value="<?= (int) $id ?>" <?= $filters['account_id'] === (int) $id ? 'selected' : '' ?>>
                    <?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="field">
        <label for="in-tp">Jenis</label>
        <select class="select" id="in-tp" name="tp">
            <option value="">Semua jenis</option>
            <?php foreach (finance_transaction_types() as $code => $meta): ?>
                <?php if ($meta['direction'] !== 'IN' || $code === 'TRANSFER') { continue; } ?>
                <option value="<?= e($code) ?>" <?= $filters['type'] === $code ? 'selected' : '' ?>>
                    <?= e($meta['label']) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <button class="btn btn--ghost" type="submit"><?= icon('search', 15) ?> Terapkan</button>
</form>

<div class="kpi-grid">
    <?php
    stat_card('Pemasukan operasional', fmt_minor($byClass['OPERATING']),
        'penjualan diterima', 'ok', 'cart');
    stat_card('Pendanaan', fmt_minor($byClass['FUNDING']),
        'modal &amp; pinjaman (bukan pendapatan)', 'info', 'shield');
    stat_card('Lain-lain', fmt_minor($byClass['OTHER']), 'penyesuaian kas', 'muted', 'info');
    stat_card('Total uang masuk', fmt_minor(array_sum($byClass)),
        'periode ini', 'brand', 'wallet');
    ?>
</div>

<?php if ($canPost && ($unpostedPayments || $unpostedRefunds)): ?>
    <div class="grid grid--2" style="margin-bottom:18px;">
        <?php if ($unpostedPayments): ?>
            <?php
            $pendingTotal = 0;
            foreach ($unpostedPayments as $p) {
                $pendingTotal += (int) $p['amount_minor'];
            }
            ?>
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Pembayaran penjualan belum masuk kas</div>
                        <div class="panel__sub"><?= count($unpostedPayments) ?> pembayaran ·
                            <?= e(fmt_minor($pendingTotal)) ?></div>
                    </div>
                </div>
                <div class="panel__body stack stack--sm">
                    <p class="small muted">Pembayaran ini sudah diterima dari pembeli. Catat ke kas
                        sekali saja — satu pembayaran menjadi satu transaksi.</p>
                    <div class="table-wrap">
                        <table class="table table--compact">
                            <thead><tr><th>Tanggal</th><th>Pesanan</th>
                                <th class="cell-actions">Nominal</th></tr></thead>
                            <tbody>
                            <?php foreach (array_slice($unpostedPayments, 0, 5) as $p): ?>
                                <tr>
                                    <td class="small"><?= e(fmt_date((string) $p['pay_date'])) ?></td>
                                    <td class="small"><code><?= e((string) $p['order_number']) ?></code>
                                        <div class="muted"><?= e((string) ($p['customer_name'] ?? '—')) ?></div></td>
                                    <td class="cell-actions"><?= e(fmt_minor((int) $p['amount_minor'])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <form method="post" action="<?= e(url('finance.income')) ?>" class="stack stack--sm">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="post_payments">
                        <div class="field">
                            <label for="pay-acc">Masuk ke akun</label>
                            <select class="select" id="pay-acc" name="account_id" required>
                                <?php foreach ($accounts as $id => $label): ?>
                                    <option value="<?= (int) $id ?>"><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <button class="btn btn--primary btn--sm" type="submit"
                                data-confirm="Catat semua pembayaran penjualan ini ke kas?">
                            <?= icon('check', 15) ?> Catat ke kas (<?= count($unpostedPayments) ?>)
                        </button>
                    </form>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($unpostedRefunds): ?>
            <?php
            $refundTotal = 0;
            foreach ($unpostedRefunds as $r) {
                $refundTotal += (int) $r['amount_minor'];
            }
            ?>
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Refund selesai belum dicatat ke kas</div>
                        <div class="panel__sub"><?= count($unpostedRefunds) ?> refund ·
                            <?= e(fmt_minor($refundTotal)) ?></div>
                    </div>
                </div>
                <div class="panel__body stack stack--sm">
                    <p class="small muted">Hanya refund <strong>SELESAI</strong> dengan metode non-marketplace.
                        Refund marketplace tidak membuat kas keluar (potongannya sudah ada pada
                        pencairan — S11).</p>
                    <div class="table-wrap">
                        <table class="table table--compact">
                            <thead><tr><th>Tanggal</th><th>Refund</th>
                                <th class="cell-actions">Nominal</th></tr></thead>
                            <tbody>
                            <?php foreach (array_slice($unpostedRefunds, 0, 5) as $r): ?>
                                <tr>
                                    <td class="small"><?= e(fmt_date((string) $r['refund_date'])) ?></td>
                                    <td class="small"><code><?= e((string) $r['number']) ?></code>
                                        <div class="muted"><?= e((string) $r['order_number']) ?></div></td>
                                    <td class="cell-actions"><?= e(fmt_minor((int) $r['amount_minor'])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <form method="post" action="<?= e(url('finance.income')) ?>" class="stack stack--sm">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="post_refunds">
                        <div class="field">
                            <label for="ref-acc">Keluar dari akun</label>
                            <select class="select" id="ref-acc" name="account_id" required>
                                <?php foreach ($accounts as $id => $label): ?>
                                    <option value="<?= (int) $id ?>"><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <button class="btn btn--ghost btn--sm" type="submit"
                                data-confirm="Catat refund ini sebagai kas keluar?">
                            <?= icon('check', 15) ?> Catat kas keluar (<?= count($unpostedRefunds) ?>)
                        </button>
                    </form>
                </div>
            </section>
        <?php endif; ?>
    </div>
<?php endif; ?>

<section class="panel">
    <div class="panel__head">
        <div>
            <div class="panel__title">Riwayat pemasukan</div>
            <div class="panel__sub"><?= count($rows) ?> transaksi · transfer antar-akun tidak dihitung</div>
        </div>
        <div class="panel__actions">
            <a class="btn btn--ghost btn--sm" href="<?= e(url('finance.cash')) ?>">Kas &amp; Bank</a>
        </div>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr><th>Tanggal</th><th>Nomor</th><th>Sumber</th><th>Keterangan</th>
                    <th>Akun</th><th class="cell-actions">Nominal</th><th>Kelas</th></tr>
            </thead>
            <tbody>
            <?php if (!$rows): ?>
                <?php render_empty_row(7, 'Belum ada pemasukan',
                    'Uang masuk dari penjualan, modal, atau pinjaman akan tampil di sini.'); ?>
            <?php endif; ?>
            <?php foreach ($rows as $tx): ?>
                <?php $class = finance_type_class((string) $tx['type']); ?>
                <tr>
                    <td class="small"><?= e(fmt_date((string) $tx['trx_date'])) ?></td>
                    <td><code><?= e((string) $tx['number']) ?></code></td>
                    <td class="small"><?= e(finance_type_label((string) $tx['type'])) ?>
                        <div class="muted"><?= e((string) ($tx['party_name'] ?? '—')) ?></div></td>
                    <td class="small muted"><?= e((string) ($tx['note'] ?? '—')) ?></td>
                    <td class="small"><?= e((string) $tx['account_name']) ?></td>
                    <td class="cell-actions"><strong><?= e(fmt_minor((int) $tx['amount_minor'])) ?></strong></td>
                    <td class="small"><?= badge(finance_inflow_classes()[$class]['label'] ?? $class,
                        finance_inflow_classes()[$class]['tone'] ?? 'muted') ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php
layout_app_end();

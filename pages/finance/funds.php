<?php
/**
 * Keuangan → Modal, Pinjaman & Penarikan (S9).
 *
 * Satu halaman untuk: target modal per pemilik, setoran modal, penarikan,
 * pinjaman diterima, dan pembayaran pinjaman. Setiap dokumen = tepat satu
 * transaksi kas.
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

$canEdit = can('finance.funds', 'EDIT');
$canCreate = can('finance.funds', 'CREATE');

$backTo = static function (array $params = []): never {
    redirect_to('finance.funds', $params);
};

if (is_post()) {
    csrf_guard();
    $action = (string) input('action', '');

    try {
        if ($action === 'target_save') {
            require_permission('finance.funds', 'EDIT');
            finance_owner_target_set((string) input('owner_name', ''), input('target', ''));
            flash('success', 'Target modal diperbarui.');
            $backTo();
        }

        if ($action === 'capital') {
            require_permission('finance.funds', 'CREATE');
            $result = finance_capital_create([
                'kind'       => input('kind', 'CAPITAL'),
                'owner_name' => input('owner_name', ''),
                'entry_date' => input('entry_date', ''),
                'amount'     => input('amount', ''),
                'account_id' => input_int('account_id'),
                'reason'     => input('reason', ''),
                'note'       => input('note', ''),
            ]);
            flash('success', (input('kind') === 'WITHDRAWAL' ? 'Penarikan ' : 'Modal ')
                . $result['number'] . ' tercatat · transaksi kas ' . $result['tx_number'] . '.');
            $backTo();
        }

        if ($action === 'capital_void') {
            require_permission('finance.funds', 'EDIT');
            finance_capital_void(input_int('capital_id'), (string) input('void_reason', ''));
            flash('success', 'Dokumen dibatalkan beserta transaksi kasnya.');
            $backTo();
        }

        if ($action === 'loan') {
            require_permission('finance.funds', 'CREATE');
            $result = finance_loan_create([
                'lender_name' => input('lender_name', ''),
                'loan_date'   => input('loan_date', ''),
                'principal'   => input('principal', ''),
                'account_id'  => input_int('account_id'),
                'note'        => input('note', ''),
            ]);
            flash('success', 'Pinjaman ' . $result['number'] . ' tercatat · transaksi kas '
                . $result['tx_number'] . '.');
            $backTo(['loan' => input('after_loan', '') ?: null]);
        }

        if ($action === 'loan_payment') {
            require_permission('finance.funds', 'CREATE');
            $loanId = input_int('loan_id');
            $result = finance_loan_payment_create($loanId, [
                'pay_date'   => input('pay_date', ''),
                'amount'     => input('amount', ''),
                'account_id' => input_int('account_id'),
                'note'       => input('note', ''),
            ]);
            flash('success', 'Pembayaran ' . $result['number'] . ' tercatat · sisa pinjaman '
                . fmt_minor((int) $result['remaining_minor']) . '.');
            $backTo(['loan' => $loanId]);
        }
    } catch (FinanceException $e) {
        flash('error', $e->getMessage());
        $backTo();
    } catch (Throwable $e) {
        error_log('[MOONCALLS NEXT] funds: ' . $e->getMessage());
        flash('error', 'Data gagal disimpan. Coba lagi.');
        $backTo();
    }

    flash('error', 'Aksi tidak dikenali.');
    $backTo();
}

$owners = finance_owner_summaries();
$loans = finance_loans();
$loanSummary = finance_loan_summary();
$accounts = finance_account_options();
$cash = finance_cash_summary();

$totalCapital = 0;
$totalWithdraw = 0;
foreach ($owners as $owner) {
    $totalCapital += $owner['capital_minor'];
    $totalWithdraw += $owner['withdrawn_minor'];
}

$history = db_all(
    "SELECT c.*, a.name AS account_name, f.number AS tx_number, u.name AS created_by_name
       FROM finance_capital c
       LEFT JOIN finance_accounts a ON a.id = c.account_id
       LEFT JOIN finance_transactions f ON f.id = c.finance_tx_id
       LEFT JOIN users u ON u.id = c.created_by
      ORDER BY c.entry_date DESC, c.id DESC LIMIT 25"
);

$viewLoanId = (int) input('loan', '0');
$viewLoan = $viewLoanId > 0 ? finance_loan_find($viewLoanId) : null;
$viewLoanPayments = $viewLoan ? finance_loan_payments($viewLoanId) : [];

$pageTitle = 'Modal, Pinjaman & Penarikan';
$pageSubtitle = 'Keuangan';
layout_app_start($pageTitle, $pageSubtitle);
?>
<div class="page-intro">
    <span class="section-label">Keuangan</span>
    <h1>Modal, Pinjaman &amp; Penarikan</h1>
    <p>Uang pemilik dan pinjaman <strong>bukan pendapatan usaha</strong>: keduanya menambah
        kas sekaligus menambah ekuitas/kewajiban. Penarikan pemilik mengurangi saldo modal —
        tidak dicatat sebagai pengeluaran operasional.</p>
</div>

<div class="kpi-grid">
    <?php
    stat_card('Total saldo kas', fmt_minor($cash['total_minor']), 'semua akun', 'brand', 'wallet');
    stat_card('Modal disetor', fmt_minor($totalCapital),
        'penarikan ' . fmt_minor($totalWithdraw), 'ok', 'check');
    stat_card('Saldo modal pemilik', fmt_minor($totalCapital - $totalWithdraw),
        'modal − penarikan', 'info', 'shield');
    stat_card('Sisa pinjaman', fmt_minor($loanSummary['remaining_minor']),
        'dari ' . fmt_minor($loanSummary['accepted_minor']) . ' diterima', 'warn', 'clock');
    ?>
</div>

<div class="grid grid--sidebar">
    <section class="panel">
        <div class="panel__head">
            <div>
                <div class="panel__title">Modal pemilik</div>
                <div class="panel__sub">Target, setoran, penarikan, dan saldo</div>
            </div>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr><th>Pemilik</th><th class="cell-actions">Target</th>
                        <th class="cell-actions">Disetor</th><th class="cell-actions">Penarikan</th>
                        <th class="cell-actions">Saldo modal</th>
                        <th class="cell-actions">Sisa target</th>
                        <th class="cell-actions"></th></tr>
                </thead>
                <tbody>
                <?php foreach ($owners as $owner): ?>
                    <tr>
                        <td><strong><?= e($owner['owner_name']) ?></strong></td>
                        <td class="cell-actions small"><?= e(fmt_minor($owner['target_minor'])) ?></td>
                        <td class="cell-actions small"><?= e(fmt_minor($owner['capital_minor'])) ?></td>
                        <td class="cell-actions small"><?= e(fmt_minor($owner['withdrawn_minor'])) ?></td>
                        <td class="cell-actions"><strong><?= e(fmt_minor($owner['balance_minor'])) ?></strong></td>
                        <td class="cell-actions small"><?= e(fmt_minor($owner['remaining_target_minor'])) ?></td>
                        <td class="cell-actions">
                            <?php if ($canEdit): ?>
                                <form method="post" action="<?= e(url('finance.funds')) ?>"
                                      class="inline-form" style="gap:6px;align-items:center;">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="target_save">
                                    <input type="hidden" name="owner_name" value="<?= e($owner['owner_name']) ?>">
                                    <input class="input" type="text" name="target" inputmode="numeric"
                                           style="width:110px" value="<?= (int) round($owner['target_minor'] / 100) ?>"
                                           aria-label="Target modal <?= e($owner['owner_name']) ?>">
                                    <button class="btn btn--ghost btn--sm" type="submit">Ubah</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <div class="stack">
        <?php if ($canCreate && $accounts): ?>
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Catat modal / penarikan</div>
                        <div class="panel__sub">Satu dokumen = satu transaksi kas</div>
                    </div>
                </div>
                <div class="panel__body">
                    <form method="post" action="<?= e(url('finance.funds')) ?>" class="stack" novalidate>
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="capital">

                        <div class="field">
                            <label for="f-kind">Jenis</label>
                            <select class="select" id="f-kind" name="kind" data-funds-kind>
                                <option value="CAPITAL">Setoran modal pemilik</option>
                                <option value="WITHDRAWAL">Penarikan pemilik</option>
                            </select>
                        </div>
                        <div class="field">
                            <label for="f-owner">Pemilik</label>
                            <select class="select" id="f-owner" name="owner_name">
                                <?php foreach ($owners as $owner): ?>
                                    <option value="<?= e($owner['owner_name']) ?>"><?= e($owner['owner_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-grid">
                            <div class="field">
                                <label for="f-amount">Nominal (Rp) <span class="text-danger">*</span></label>
                                <input class="input" type="text" id="f-amount" name="amount" required
                                       inputmode="numeric" placeholder="1000000">
                            </div>
                            <div class="field">
                                <label for="f-date">Tanggal <span class="text-danger">*</span></label>
                                <input class="input" type="date" id="f-date" name="entry_date" required
                                       value="<?= e(hpp_today()) ?>">
                            </div>
                        </div>
                        <div class="field">
                            <label for="f-account">Akun kas <span class="text-danger">*</span></label>
                            <select class="select" id="f-account" name="account_id" required>
                                <?php foreach ($accounts as $id => $label): ?>
                                    <option value="<?= (int) $id ?>"><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field">
                            <label for="f-reason">Alasan (wajib untuk penarikan)</label>
                            <input class="input" type="text" id="f-reason" name="reason" maxlength="200"
                                   placeholder="mis. kebutuhan pribadi">
                        </div>
                        <div class="field">
                            <label for="f-note">Catatan (opsional)</label>
                            <input class="input" type="text" id="f-note" name="note" maxlength="300">
                        </div>

                        <button class="btn btn--primary" type="submit">
                            <?= icon('check', 15) ?> Simpan
                        </button>
                    </form>
                </div>
            </section>

            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Catat pinjaman diterima</div>
                        <div class="panel__sub">Menambah kas &amp; kewajiban (bukan pendapatan)</div>
                    </div>
                </div>
                <div class="panel__body">
                    <form method="post" action="<?= e(url('finance.funds')) ?>" class="stack" novalidate>
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="loan">

                        <div class="field">
                            <label for="l-name">Pemberi pinjaman <span class="text-danger">*</span></label>
                            <input class="input" type="text" id="l-name" name="lender_name" required
                                   maxlength="120" placeholder="mis. Bank BCA / Pak Budi">
                        </div>
                        <div class="form-grid">
                            <div class="field">
                                <label for="l-amount">Nominal (Rp) <span class="text-danger">*</span></label>
                                <input class="input" type="text" id="l-amount" name="principal" required
                                       inputmode="numeric">
                            </div>
                            <div class="field">
                                <label for="l-date">Tanggal <span class="text-danger">*</span></label>
                                <input class="input" type="date" id="l-date" name="loan_date" required
                                       value="<?= e(hpp_today()) ?>">
                            </div>
                        </div>
                        <div class="field">
                            <label for="l-account">Masuk ke akun <span class="text-danger">*</span></label>
                            <select class="select" id="l-account" name="account_id" required>
                                <?php foreach ($accounts as $id => $label): ?>
                                    <option value="<?= (int) $id ?>"><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field">
                            <label for="l-note">Catatan (opsional)</label>
                            <input class="input" type="text" id="l-note" name="note" maxlength="300">
                        </div>

                        <button class="btn btn--primary" type="submit">
                            <?= icon('check', 15) ?> Simpan pinjaman
                        </button>
                    </form>
                </div>
            </section>
        <?php else: ?>
            <section class="panel"><div class="panel__body">
                <div class="auth-note"><?= icon('info', 16) ?>
                    <div><?= $accounts ? 'Role Anda hanya dapat melihat data keuangan.'
                        : 'Belum ada akun kas aktif. Tambahkan akun di menu Kas &amp; Bank.' ?></div></div>
            </div></section>
        <?php endif; ?>
    </div>
</div>

<section class="panel" style="margin-top:18px;">
    <div class="panel__head">
        <div>
            <div class="panel__title">Pinjaman &amp; pembayaran</div>
            <div class="panel__sub"><?= $loanSummary['count'] ?> pinjaman aktif · sisa
                <?= e(fmt_minor($loanSummary['remaining_minor'])) ?></div>
        </div>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr><th>Nomor</th><th>Pemberi</th><th>Tanggal</th>
                    <th class="cell-actions">Pokok</th><th class="cell-actions">Dibayar</th>
                    <th class="cell-actions">Sisa</th><th class="cell-actions"></th></tr>
            </thead>
            <tbody>
            <?php if (!$loans): ?>
                <?php render_empty_row(7, 'Belum ada pinjaman', 'Pinjaman yang diterima akan tampil di sini.'); ?>
            <?php endif; ?>
            <?php foreach ($loans as $loan): ?>
                <tr>
                    <td><code><?= e((string) $loan['number']) ?></code></td>
                    <td><?= e((string) $loan['lender_name']) ?></td>
                    <td class="small"><?= e(fmt_date((string) $loan['loan_date'])) ?></td>
                    <td class="cell-actions small"><?= e(fmt_minor((int) $loan['principal_minor'])) ?></td>
                    <td class="cell-actions small"><?= e(fmt_minor((int) $loan['paid_minor'])) ?></td>
                    <td class="cell-actions"><strong><?= e(fmt_minor((int) $loan['remaining_minor'])) ?></strong></td>
                    <td class="cell-actions">
                        <a class="btn btn--ghost btn--sm"
                           href="<?= e(url('finance.funds', ['loan' => $loan['id']])) ?>">Detail</a>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<?php if ($viewLoan): ?>
    <section class="panel" style="margin-top:18px;">
        <div class="panel__head">
            <div>
                <div class="panel__title">Pinjaman <?= e((string) $viewLoan['number']) ?></div>
                <div class="panel__sub"><?= e((string) $viewLoan['lender_name']) ?> ·
                    <?= e(fmt_date((string) $viewLoan['loan_date'])) ?></div>
            </div>
            <div class="panel__actions">
                <a class="btn btn--ghost btn--sm" href="<?= e(url('finance.funds')) ?>">Tutup</a>
            </div>
        </div>
        <div class="panel__body stack">
            <div class="metrics">
                <?php
                $loanPaid = finance_loan_paid((int) $viewLoan['id']);
                metric('Pokok', fmt_minor((int) $viewLoan['principal_minor']));
                metric('Sudah dibayar', fmt_minor($loanPaid));
                metric('Sisa', fmt_minor(finance_loan_remaining($viewLoan)));
                metric('Akun penerima', (string) $viewLoan['account_name']);
                ?>
            </div>

            <?php if ($canCreate && $accounts && finance_loan_remaining($viewLoan) > 0): ?>
                <form method="post" action="<?= e(url('finance.funds', ['loan' => $viewLoan['id']])) ?>"
                      class="stack">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="loan_payment">
                    <input type="hidden" name="loan_id" value="<?= (int) $viewLoan['id'] ?>">
                    <div class="section-label">Catat pembayaran pinjaman</div>
                    <div class="form-grid form-grid--3">
                        <div class="field">
                            <label for="lp-amount">Nominal (Rp) <span class="text-danger">*</span></label>
                            <input class="input" type="text" id="lp-amount" name="amount" required inputmode="numeric">
                        </div>
                        <div class="field">
                            <label for="lp-date">Tanggal <span class="text-danger">*</span></label>
                            <input class="input" type="date" id="lp-date" name="pay_date" required
                                   value="<?= e(hpp_today()) ?>">
                        </div>
                        <div class="field">
                            <label for="lp-account">Dari akun <span class="text-danger">*</span></label>
                            <select class="select" id="lp-account" name="account_id" required>
                                <?php foreach ($accounts as $id => $label): ?>
                                    <option value="<?= (int) $id ?>"><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="field">
                        <label for="lp-note">Catatan (opsional)</label>
                        <input class="input" type="text" id="lp-note" name="note" maxlength="300">
                    </div>
                    <button class="btn btn--primary" type="submit">
                        <?= icon('check', 15) ?> Simpan pembayaran
                    </button>
                </form>
            <?php elseif (finance_loan_remaining($viewLoan) === 0): ?>
                <div class="alert alert--success"><?= icon('check', 16) ?>
                    <div>Pinjaman ini sudah lunas.</div></div>
            <?php endif; ?>

            <div class="divider"></div>
            <div class="section-label">Riwayat pembayaran (<?= count($viewLoanPayments) ?>)</div>
            <div class="table-wrap">
                <table class="table table--compact">
                    <thead><tr><th>Nomor</th><th>Tanggal</th><th class="cell-actions">Nominal</th>
                        <th>Akun</th><th>Catatan</th></tr></thead>
                    <tbody>
                    <?php if (!$viewLoanPayments): ?>
                        <?php render_empty_row(5, 'Belum ada pembayaran', 'Pembayaran pinjaman akan tercatat di sini.'); ?>
                    <?php endif; ?>
                    <?php foreach ($viewLoanPayments as $pay): ?>
                        <tr>
                            <td><code><?= e((string) $pay['number']) ?></code></td>
                            <td class="small"><?= e(fmt_date((string) $pay['pay_date'])) ?></td>
                            <td class="cell-actions"><?= e(fmt_minor((int) $pay['amount_minor'])) ?></td>
                            <td class="small"><?= e((string) ($pay['account_name'] ?? '—')) ?></td>
                            <td class="small muted"><?= e((string) ($pay['note'] ?? '—')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
<?php endif; ?>

<section class="panel" style="margin-top:18px;">
    <div class="panel__head">
        <div>
            <div class="panel__title">Riwayat modal &amp; penarikan</div>
            <div class="panel__sub">Dokumen POSTED terkunci; koreksi = pembatalan beralasan</div>
        </div>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr><th>Nomor</th><th>Tanggal</th><th>Jenis</th><th>Pemilik</th>
                    <th class="cell-actions">Nominal</th><th>Akun</th><th>Alasan/catatan</th>
                    <th>Status</th><th class="cell-actions"></th></tr>
            </thead>
            <tbody>
            <?php if (!$history): ?>
                <?php render_empty_row(9, 'Belum ada riwayat', 'Setoran modal & penarikan akan tampil di sini.'); ?>
            <?php endif; ?>
            <?php foreach ($history as $row): ?>
                <tr>
                    <td><code><?= e((string) $row['number']) ?></code></td>
                    <td class="small"><?= e(fmt_date((string) $row['entry_date'])) ?></td>
                    <td><?= $row['kind'] === 'CAPITAL' ? badge('Modal', 'ok') : badge('Penarikan', 'warn') ?></td>
                    <td class="small"><?= e((string) $row['owner_name']) ?></td>
                    <td class="cell-actions"><?= e(fmt_minor((int) $row['amount_minor'])) ?></td>
                    <td class="small"><?= e((string) ($row['account_name'] ?? '—')) ?></td>
                    <td class="small muted"><?= e((string) ($row['reason'] ?? $row['note'] ?? '—')) ?></td>
                    <td><?= $row['status'] === 'POSTED' ? badge('Tercatat', 'ok') : badge('Dibatalkan', 'danger') ?></td>
                    <td class="cell-actions">
                        <?php if ($row['status'] === 'POSTED' && $canEdit): ?>
                            <form method="post" action="<?= e(url('finance.funds')) ?>" class="inline-form">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="capital_void">
                                <input type="hidden" name="capital_id" value="<?= (int) $row['id'] ?>">
                                <input type="hidden" name="void_reason" value="Koreksi dokumen">
                                <button class="btn btn--link btn--sm" type="submit"
                                        data-confirm="Batalkan dokumen ini beserta transaksi kasnya?">
                                    Batalkan
                                </button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php
layout_app_end();

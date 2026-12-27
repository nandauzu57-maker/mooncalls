<?php
/**
 * Keuangan → Kas & Bank (S9).
 *
 * Akun, saldo (diturunkan dari transaksi), riwayat, transfer antar-akun, dan
 * penyesuaian saldo beralasan. Tidak ada angka saldo yang bisa diedit langsung.
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

$canEdit = can('finance.cash', 'EDIT');
$canCreate = can('finance.cash', 'CREATE');

$backTo = static function (array $params = []): never {
    redirect_to('finance.cash', $params);
};

if (is_post()) {
    csrf_guard();
    $action = (string) input('action', '');

    try {
        if ($action === 'account_save') {
            require_permission('finance.cash', 'EDIT');
            $editId = input_int('account_id') ?: null;
            finance_account_save([
                'code' => input('code', ''),
                'name' => input('name', ''),
                'type' => input('type', 'CASH'),
                'opening_balance' => input('opening_balance', ''),
                'opening_date' => input('opening_date', ''),
                'sort_order' => input('sort_order', '50'),
                'status' => input('status', 'ACTIVE'),
            ], $editId);
            flash('success', 'Akun disimpan.');
            $backTo();
        }

        if ($action === 'transfer') {
            require_permission('finance.cash', 'CREATE');
            $result = finance_transfer([
                'from_account_id' => input_int('from_account_id'),
                'to_account_id' => input_int('to_account_id'),
                'amount' => input('amount', ''),
                'transfer_date' => input('transfer_date', ''),
                'note' => input('note', ''),
            ]);
            flash('success', 'Transfer tercatat (' . $result['group'] . '). Total saldo tidak berubah.');
            $backTo();
        }

        if ($action === 'adjustment') {
            require_permission('finance.cash', 'CREATE');
            $result = finance_adjustment_create([
                'account_id' => input_int('account_id'),
                'direction' => input('direction', 'IN'),
                'amount' => input('amount', ''),
                'adjustment_date' => input('adjustment_date', ''),
                'reason' => input('reason', ''),
                'note' => input('note', ''),
            ]);
            flash('success', 'Penyesuaian ' . $result['number'] . ' tercatat.');
            $backTo();
        }

        if ($action === 'bank_statement_upload') {
            require_permission('finance.cash', 'CREATE');
            $result = bank_statement_upload(
                $_FILES['statement_file'] ?? [],
                input_int('statement_account_id'),
                (string) input('statement_bank', 'BRI')
            );
            flash('success', 'Mutasi ' . input('statement_bank', 'BRI') . ' dibaca: '
                . $result['rows'] . ' baris (' . $result['number'] . '). Periksa pratinjau sebelum posting.');
            $backTo(['statement_batch' => $result['id']]);
        }

        if ($action === 'bank_statement_confirm') {
            require_permission('finance.cash', 'CREATE');
            $result = bank_statement_confirm(input_int('statement_batch_id'));
            flash('success', $result['posted'] . ' transaksi mutasi dicatat ke Kas & Bank.');
            $backTo();
        }

        if ($action === 'bank_statement_cancel') {
            require_permission('finance.cash', 'CREATE');
            bank_statement_cancel_staging(input_int('statement_batch_id'));
            flash('success', 'Batch mutasi STAGING dihapus.');
            $backTo();
        }
    } catch (FinanceException | BankStatementException $e) {
        flash('error', $e->getMessage());
        $backTo();
    } catch (Throwable $e) {
        error_log('[MOONCALLS NEXT] cash: ' . $e->getMessage());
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

$cash = finance_cash_summary();
$accountOptions = finance_account_options();
$statementBatchId = (int) input('statement_batch', '0');
$statementBatch = $statementBatchId > 0 ? bank_statement_batch_find($statementBatchId) : null;
$statementRows = $statementBatch ? bank_statement_batch_rows($statementBatchId) : [];
$statementBatches = bank_statement_batches(10);

$filters = [
    'q' => filter_value('q'),
    'account_id' => (int) input('acc', '0'),
    'type' => filter_value('tp', array_keys(finance_transaction_types())),
    'direction' => filter_value('dir', ['IN', 'OUT']),
    'from' => $from,
    'to' => $to,
];

$total = finance_transaction_count($filters);
$pager = paginate($total, 25);
$rows = finance_transaction_list($filters, $pager['perPage'], $pager['offset']);

$periodSummary = finance_period_summary($from, $to);
$unpostedRefunds = $canEdit ? finance_unposted_refunds() : [];

$editAccountId = (int) input('acc_edit', '0');
$editAccount = $editAccountId > 0 ? finance_account_find($editAccountId) : null;

$pageTitle = 'Kas & Bank';
$pageSubtitle = 'Keuangan';
layout_app_start($pageTitle, $pageSubtitle);
?>
<div class="page-intro">
    <span class="section-label">Keuangan</span>
    <h1>Kas &amp; Bank</h1>
    <p>Saldo setiap akun dihitung dari <strong>riwayat transaksi</strong> (saldo awal + uang masuk −
        uang keluar), bukan angka yang bisa diubah langsung. Transfer hanya memindahkan uang
        antar akun; total saldo seluruh akun tidak berubah.</p>
</div>

<div class="kpi-grid">
    <?php
    stat_card('Total saldo', fmt_minor($cash['total_minor']),
        count($cash['accounts']) . ' akun', 'brand', 'wallet');
    stat_card('Uang masuk', fmt_minor($periodSummary['total_in']),
        'periode ini · tanpa transfer', 'ok', 'check');
    stat_card('Uang keluar', fmt_minor($periodSummary['total_out']),
        'periode ini · tanpa transfer', 'warn', 'cart');
    stat_card('Transfer', fmt_minor($periodSummary['transfer_in']),
        'tidak mengubah total', 'info', 'history');
    ?>
</div>

<div class="grid grid--sidebar">
    <section class="panel">
        <div class="panel__head">
            <div>
                <div class="panel__title">Akun kas &amp; bank</div>
                <div class="panel__sub">Saldo dari riwayat transaksi</div>
            </div>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr><th>Akun</th><th>Jenis</th><th class="cell-actions">Saldo awal</th>
                        <th class="cell-actions">Saldo sekarang</th><th>Status</th>
                        <th class="cell-actions"></th></tr>
                </thead>
                <tbody>
                <?php if (!$cash['accounts']): ?>
                    <?php render_empty_row(6, 'Belum ada akun',
                        'Tambahkan akun kas atau rekening pada panel di samping.'); ?>
                <?php endif; ?>
                <?php foreach ($cash['accounts'] as $account): ?>
                    <tr>
                        <td><strong><?= e((string) $account['name']) ?></strong>
                            <div class="small muted"><code><?= e((string) $account['code']) ?></code></div></td>
                        <td class="small"><?= e(finance_account_type_label((string) $account['type'])) ?></td>
                        <td class="cell-actions small"><?= e(fmt_minor((int) $account['opening_balance_minor'])) ?></td>
                        <td class="cell-actions"><strong><?= e(fmt_minor((int) $account['balance_minor'])) ?></strong></td>
                        <td><?= $account['status'] === 'ACTIVE' ? badge('Aktif', 'ok') : badge('Nonaktif', 'muted') ?></td>
                        <td class="cell-actions">
                            <?php if ($canEdit): ?>
                                <a class="btn btn--ghost btn--sm"
                                   href="<?= e(url('finance.cash', ['acc_edit' => $account['id']])) ?>">Ubah</a>
                            <?php endif; ?>
                            <a class="btn btn--ghost btn--sm"
                               href="<?= e(url('finance.cash', ['acc' => $account['id'], 'from' => $from, 'to' => $to])) ?>">Riwayat</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <div class="stack">
        <?php if ($canEdit): ?>
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title"><?= $editAccount ? 'Ubah akun' : 'Tambah akun' ?></div>
                        <div class="panel__sub">Saldo awal hanya saat akun baru</div>
                    </div>
                    <?php if ($editAccount): ?>
                        <div class="panel__actions">
                            <a class="btn btn--ghost btn--sm" href="<?= e(url('finance.cash')) ?>">Batal</a>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="panel__body">
                    <form method="post" action="<?= e(url('finance.cash')) ?>" class="stack" novalidate>
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="account_save">
                        <?php if ($editAccount): ?>
                            <input type="hidden" name="account_id" value="<?= (int) $editAccount['id'] ?>">
                        <?php endif; ?>

                        <div class="form-grid">
                            <div class="field">
                                <label for="a-code">Kode <span class="text-danger">*</span></label>
                                <input class="input" type="text" id="a-code" name="code" required maxlength="24"
                                       placeholder="BCA-1" value="<?= e((string) ($editAccount['code'] ?? '')) ?>">
                            </div>
                            <div class="field">
                                <label for="a-name">Nama akun <span class="text-danger">*</span></label>
                                <input class="input" type="text" id="a-name" name="name" required maxlength="60"
                                       value="<?= e((string) ($editAccount['name'] ?? '')) ?>">
                            </div>
                            <div class="field">
                                <label for="a-type">Jenis</label>
                                <select class="select" id="a-type" name="type">
                                    <?php foreach (finance_account_types() as $code => $meta): ?>
                                        <option value="<?= e($code) ?>"
                                            <?= (string) ($editAccount['type'] ?? 'CASH') === $code ? 'selected' : '' ?>>
                                            <?= e($meta['label']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="field">
                                <label for="a-status">Status</label>
                                <select class="select" id="a-status" name="status">
                                    <option value="ACTIVE" <?= (string) ($editAccount['status'] ?? 'ACTIVE') === 'ACTIVE' ? 'selected' : '' ?>>Aktif</option>
                                    <option value="INACTIVE" <?= (string) ($editAccount['status'] ?? 'ACTIVE') === 'INACTIVE' ? 'selected' : '' ?>>Nonaktif</option>
                                </select>
                            </div>
                            <div class="field">
                                <label for="a-opening">Saldo awal (Rp)</label>
                                <input class="input" type="text" id="a-opening" name="opening_balance"
                                       inputmode="numeric" placeholder="0"
                                       value="<?= (int) round((int) ($editAccount['opening_balance_minor'] ?? 0) / 100) ?>">
                                <span class="hint">Hanya bisa diubah sebelum akun punya transaksi.</span>
                            </div>
                            <div class="field">
                                <label for="a-odate">Tanggal saldo awal</label>
                                <input class="input" type="date" id="a-odate" name="opening_date"
                                       value="<?= e((string) substr((string) ($editAccount['opening_date'] ?? hpp_today()), 0, 10)) ?>">
                            </div>
                        </div>

                        <button class="btn btn--primary" type="submit">
                            <?= icon('check', 15) ?> <?= $editAccount ? 'Simpan perubahan' : 'Tambah akun' ?>
                        </button>
                    </form>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($canCreate && count($accountOptions) >= 2): ?>
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Transfer antar-akun</div>
                        <div class="panel__sub">Bukan pemasukan/pengeluaran</div>
                    </div>
                </div>
                <div class="panel__body">
                    <form method="post" action="<?= e(url('finance.cash')) ?>" class="stack" novalidate>
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="transfer">
                        <div class="form-grid">
                            <div class="field">
                                <label for="t-from">Dari akun</label>
                                <select class="select" id="t-from" name="from_account_id" required>
                                    <?php foreach ($accountOptions as $id => $label): ?>
                                        <option value="<?= (int) $id ?>"><?= e($label) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="field">
                                <label for="t-to">Ke akun</label>
                                <select class="select" id="t-to" name="to_account_id" required>
                                    <?php foreach ($accountOptions as $id => $label): ?>
                                        <option value="<?= (int) $id ?>"><?= e($label) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="field">
                                <label for="t-amount">Nominal (Rp) <span class="text-danger">*</span></label>
                                <input class="input" type="text" id="t-amount" name="amount" required inputmode="numeric">
                            </div>
                            <div class="field">
                                <label for="t-date">Tanggal <span class="text-danger">*</span></label>
                                <input class="input" type="date" id="t-date" name="transfer_date" required
                                       value="<?= e(hpp_today()) ?>">
                            </div>
                        </div>
                        <div class="field">
                            <label for="t-note">Catatan (opsional)</label>
                            <input class="input" type="text" id="t-note" name="note" maxlength="300">
                        </div>
                        <button class="btn btn--primary" type="submit">
                            <?= icon('check', 15) ?> Simpan transfer
                        </button>
                    </form>
                </div>
            </section>

            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Penyesuaian saldo</div>
                        <div class="panel__sub">Wajib alasan · tercatat di audit</div>
                    </div>
                </div>
                <div class="panel__body">
                    <form method="post" action="<?= e(url('finance.cash')) ?>" class="stack" novalidate>
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="adjustment">
                        <div class="form-grid">
                            <div class="field">
                                <label for="j-acc">Akun</label>
                                <select class="select" id="j-acc" name="account_id" required>
                                    <?php foreach ($accountOptions as $id => $label): ?>
                                        <option value="<?= (int) $id ?>"><?= e($label) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="field">
                                <label for="j-dir">Arah</label>
                                <select class="select" id="j-dir" name="direction">
                                    <option value="IN">Tambah saldo</option>
                                    <option value="OUT">Kurangi saldo</option>
                                </select>
                            </div>
                            <div class="field">
                                <label for="j-amount">Nominal (Rp) <span class="text-danger">*</span></label>
                                <input class="input" type="text" id="j-amount" name="amount" required inputmode="numeric">
                            </div>
                            <div class="field">
                                <label for="j-date">Tanggal <span class="text-danger">*</span></label>
                                <input class="input" type="date" id="j-date" name="adjustment_date" required
                                       value="<?= e(hpp_today()) ?>">
                            </div>
                        </div>
                        <div class="field">
                            <label for="j-reason">Alasan <span class="text-danger">*</span></label>
                            <input class="input" type="text" id="j-reason" name="reason" required maxlength="200"
                                   placeholder="mis. selisih hitung kas fisik">
                        </div>
                        <button class="btn btn--ghost" type="submit"
                                data-confirm="Simpan penyesuaian saldo? Tindakan ini tercatat permanen.">
                            <?= icon('check', 15) ?> Simpan penyesuaian
                        </button>
                    </form>
                </div>
            </section>
        <?php endif; ?>
    </div>
</div>

<?php if ($unpostedRefunds): ?>
    <div class="alert alert--info" style="margin-top:16px;">
        <?= icon('info', 16) ?>
        <div><?= count($unpostedRefunds) ?> refund <strong>SELESAI</strong> belum dicatat sebagai kas keluar.
            <a href="<?= e(url('finance.income')) ?>">Buka Pemasukan</a> untuk mencatatnya.</div>
    </div>
<?php endif; ?>

<section class="panel" style="margin-top:18px;">
    <div class="panel__head">
        <div>
            <div class="panel__title">Impor mutasi rekening bank</div>
            <div class="panel__sub">e-Statement CSV · bank lain dapat dipilih setelah formatnya ditambahkan</div>
        </div>
    </div>
    <div class="panel__body stack">
        <form method="post" action="<?= e(url('finance.cash')) ?>" enctype="multipart/form-data" class="form-grid">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="bank_statement_upload">
            <div class="field">
                <label for="statement-bank">Bank</label>
                <select class="select" id="statement-bank" name="statement_bank" required>
                    <?php foreach (bank_statement_supported_banks() as $code => $bank):
                        $label = $bank['label'] . ($bank['supported'] ? '' : ' (belum didukung)');
                    ?>
                        <option value="<?= e($code) ?>" <?= $code === 'BRI' ? 'selected' : '' ?>
                                <?= $bank['supported'] ? '' : 'disabled' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
                <span class="hint">Saat ini format mutasi otomatis baru tersedia untuk BRI.</span>
            </div>
            <div class="field">
                <label for="statement-account">Akun bank tujuan</label>
                <select class="select" id="statement-account" name="statement_account_id" required>
                    <?php foreach ($accountOptions as $id => $label):
                        $account = finance_account_find((int) $id);
                        if (!$account || (string) $account['type'] !== 'BANK') continue; ?>
                        <option value="<?= (int) $id ?>"><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="statement-file">CSV e-Statement bank</label>
                <input class="input" id="statement-file" type="file" name="statement_file" accept=".csv,text/csv" required>
            </div>
            <button class="btn btn--primary" type="submit">Unggah &amp; pratinjau</button>
        </form>

        <?php if ($statementBatch): ?>
            <div class="divider"></div>
            <div class="panel__title">Pratinjau <?= e((string) $statementBatch['number']) ?>
                · <?= e((string) $statementBatch['account_name']) ?></div>
            <div class="table-wrap">
                <table class="table table--compact">
                    <thead><tr><th>Tanggal</th><th>Referensi</th><th>Keterangan</th>
                        <th class="cell-actions">Masuk</th><th class="cell-actions">Keluar</th><th class="cell-actions">Saldo</th></tr></thead>
                    <tbody>
                    <?php foreach ($statementRows as $row): ?>
                        <tr>
                            <td class="small"><?= e(fmt_date((string) $row['transaction_date'])) ?></td>
                            <td class="small"><code><?= e((string) $row['reference']) ?></code></td>
                            <td class="small"><?= e((string) $row['description']) ?></td>
                            <td class="cell-actions small"><?= (int) $row['credit_minor'] > 0 ? e(fmt_minor((int) $row['credit_minor'])) : '—' ?></td>
                            <td class="cell-actions small"><?= (int) $row['debit_minor'] > 0 ? e(fmt_minor((int) $row['debit_minor'])) : '—' ?></td>
                            <td class="cell-actions small"><?= e(fmt_minor((int) $row['balance_minor'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($statementBatch['status'] === 'STAGING'): ?>
                <form method="post" action="<?= e(url('finance.cash')) ?>" class="inline-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="bank_statement_confirm">
                    <input type="hidden" name="statement_batch_id" value="<?= (int) $statementBatch['id'] ?>">
                    <button class="btn btn--primary" type="submit"
                            data-confirm="Catat seluruh baris mutasi ini sebagai transaksi Kas & Bank?">Konfirmasi &amp; posting</button>
                </form>
                <form method="post" action="<?= e(url('finance.cash')) ?>" class="inline-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="bank_statement_cancel">
                    <input type="hidden" name="statement_batch_id" value="<?= (int) $statementBatch['id'] ?>">
                    <button class="btn btn--danger" type="submit"
                            data-confirm="Hapus batch mutasi STAGING ini beserta seluruh barisnya?">Hapus batch STAGING</button>
                </form>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($statementBatches): ?>
            <div class="divider"></div>
            <div class="panel__sub">Batch mutasi terakhir</div>
            <div class="table-wrap">
                <table class="table table--compact">
                    <thead><tr><th>Nomor</th><th>Bank</th><th>Akun</th><th>File</th><th>Baris</th><th>Status</th></tr></thead>
                    <tbody>
                    <?php foreach ($statementBatches as $batch): ?>
                        <tr>
                            <td><a href="<?= e(url('finance.cash', ['statement_batch' => (int) $batch['id']])) ?>"><code><?= e((string) $batch['number']) ?></code></a></td>
                            <td><?= e((string) $batch['bank']) ?></td>
                            <td><?= e((string) $batch['account_name']) ?></td>
                            <td class="small"><?= e((string) $batch['file_name']) ?></td>
                            <td class="cell-actions"><?= (int) $batch['rows_count'] ?></td>
                            <td><?= e((string) $batch['status']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>

<section class="panel" style="margin-top:18px;">
    <div class="panel__head">
        <div>
            <div class="panel__title">Riwayat uang masuk &amp; keluar</div>
            <div class="panel__sub"><?= $total ?> transaksi · <?= e(fmt_date($from)) ?> –
                <?= e(fmt_date($to)) ?></div>
        </div>
    </div>
    <div class="panel__body panel__body--tight" style="border-bottom:1px solid var(--border);">
        <form method="get" action="index.php" class="filter-bar">
            <input type="hidden" name="r" value="finance.cash">
            <div class="field">
                <label for="c-acc">Akun</label>
                <select class="select" id="c-acc" name="acc">
                    <option value="">Semua akun</option>
                    <?php foreach ($accountOptions as $id => $label): ?>
                        <option value="<?= (int) $id ?>" <?= $filters['account_id'] === (int) $id ? 'selected' : '' ?>>
                            <?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="c-dir">Arah</label>
                <select class="select" id="c-dir" name="dir">
                    <option value="">Semua</option>
                    <option value="IN" <?= $filters['direction'] === 'IN' ? 'selected' : '' ?>>Uang masuk</option>
                    <option value="OUT" <?= $filters['direction'] === 'OUT' ? 'selected' : '' ?>>Uang keluar</option>
                </select>
            </div>
            <div class="field">
                <label for="c-q">Cari</label>
                <input class="input" type="text" id="c-q" name="q" value="<?= e($filters['q']) ?>"
                       placeholder="Nomor / referensi / keterangan">
            </div>
            <div class="field">
                <label for="c-from">Dari</label>
                <input class="input" type="date" id="c-from" name="from" value="<?= e($from) ?>">
            </div>
            <div class="field">
                <label for="c-to">Sampai</label>
                <input class="input" type="date" id="c-to" name="to" value="<?= e($to) ?>">
            </div>
            <button class="btn btn--ghost" type="submit"><?= icon('search', 15) ?> Terapkan</button>
        </form>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr><th>Tanggal</th><th>Nomor</th><th>Jenis</th><th>Akun</th>
                    <th class="cell-actions">Masuk</th><th class="cell-actions">Keluar</th>
                    <th>Keterangan</th><th>Oleh</th></tr>
            </thead>
            <tbody>
            <?php if (!$rows): ?>
                <?php render_empty_row(8, 'Belum ada transaksi',
                    'Pergerakan kas akan tampil di sini setelah ada modal, penjualan, atau transfer.'); ?>
            <?php endif; ?>
            <?php foreach ($rows as $tx): ?>
                <tr>
                    <td class="small"><?= e(fmt_date((string) $tx['trx_date'])) ?></td>
                    <td><code><?= e((string) $tx['number']) ?></code>
                        <?php if ($tx['type'] === 'TRANSFER'): ?>
                            <div class="small muted">transfer</div>
                        <?php endif; ?></td>
                    <td class="small"><?= e(finance_type_label((string) $tx['type'])) ?></td>
                    <td class="small"><?= e((string) $tx['account_name']) ?></td>
                    <td class="cell-actions small">
                        <?= $tx['direction'] === 'IN' ? '<strong>' . e(fmt_minor((int) $tx['amount_minor'])) . '</strong>' : '—' ?>
                    </td>
                    <td class="cell-actions small">
                        <?= $tx['direction'] === 'OUT' ? '<strong>' . e(fmt_minor((int) $tx['amount_minor'])) . '</strong>' : '—' ?>
                    </td>
                    <td class="small muted"><?= e((string) ($tx['note'] ?? '—')) ?></td>
                    <td class="small muted"><?= e((string) ($tx['created_by_name'] ?? '—')) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php render_pagination('finance.cash', $pager['page'], $pager['pages'], $total, array_filter([
        'acc' => $filters['account_id'] ?: null,
        'dir' => $filters['direction'] ?: null,
        'q' => $filters['q'] ?: null,
        'from' => $from, 'to' => $to,
    ])); ?>
</section>
<?php
layout_app_end();

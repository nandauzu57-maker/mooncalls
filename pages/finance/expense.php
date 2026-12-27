<?php
/**
 * Keuangan → Pengeluaran (S10, schema v10).
 *
 * Satu dokumen = satu nilai transaksi pada satu tanggal. Kas HANYA berkurang
 * sebesar pembayaran aktual (DP / cicilan / pelunasan). Dokumen ber-rincian
 * memakai kategori per item ("Multi-kategori"); dokumen sederhana memakai satu
 * kategori di header. POSTED immutable → koreksi = void + dokumen baru.
 *
 * Tab: Daftar (default) · Dashboard · Kategori.
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

$canCreate = can('finance.expense', 'CREATE');
$canEdit   = can('finance.expense', 'EDIT');

/** Tujuan kembali setelah POST (halaman detail bila ada). */
$back = static function (int $viewId = 0, array $extra = []): never {
    if ($viewId > 0) {
        redirect_to('finance.expense', ['view' => $viewId] + $extra);
    }
    redirect_to('finance.expense', $extra);
};

if (is_post()) {
    csrf_guard();

    $action = (string) input('action', '');
    $returnView = input_int('return_view');

    try {
        if ($action === 'expense_create') {
            require_permission('finance.expense', 'CREATE');

            $rawItems = $_POST['items'] ?? [];
            $result = expense_create([
                'expense_date'   => (string) input('expense_date', ''),
                'description'    => (string) input('description', ''),
                'amount'         => (string) input('amount', ''),
                'expense_class'  => (string) input('expense_class', 'OPERATING'),
                'is_itemized'    => input('is_itemized', '') === '1',
                'account_id'     => input_int('account_id'),
                'category_id'    => input_int('category_id'),
                'subcategory_id' => input_int('subcategory_id'),
                'party_name'     => (string) input('party_name', ''),
                'reference'      => (string) input('reference', ''),
                'notes'          => (string) input('notes', ''),
                'pay_now'        => (string) input('pay_now', ''),
                'method'         => (string) input('method', 'CASH'),
                'pay_date'       => (string) input('pay_date', ''),
                'items'          => is_array($rawItems) ? $rawItems : [],
                'submit_token'   => (string) input('submit_token', ''),
            ]);

            flash('success', 'Pengeluaran ' . $result['number'] . ' tersimpan'
                . ($result['paid_minor'] > 0 ? ' dan pembayaran ' . fmt_minor($result['paid_minor'])
                    . ' dicatat ke kas.' : ' (belum dibayar).'));
            $back($result['id']);
        }

        if ($action === 'payment_add') {
            require_permission('finance.expense', 'EDIT');
            $result = expense_add_payment($returnView, [
                'amount'    => (string) input('amount', ''),
                'method'    => (string) input('method', 'CASH'),
                'account_id' => input_int('account_id'),
                'pay_date'  => (string) input('pay_date', ''),
                'reference' => (string) input('reference', ''),
                'note'      => (string) input('note', ''),
                'pay_token' => (string) input('pay_token', ''),
            ]);
            // Pesan memakai nominal yang benar-benar tersimpan.
            $paidNow = (int) db_value(
                "SELECT amount_minor FROM payments WHERE id = :id", [':id' => $result['payment_id']]
            );
            flash('success', 'Pembayaran ' . fmt_minor($paidNow) . ' tercatat (' . $result['tx_number']
                . '). Sisa ' . fmt_minor($result['remaining_minor']) . '.');
            $back($returnView);
        }

        if ($action === 'payment_void') {
            require_permission('finance.expense', 'EDIT');
            $paymentId = input_int('payment_id');
            expense_void_payment($paymentId, (string) input('reason', ''));
            flash('success', 'Pembayaran dibatalkan — uang kembali ke saldo akun.');
            $back($returnView);
        }

        if ($action === 'expense_void') {
            require_permission('finance.expense', 'EDIT');
            expense_void($returnView, (string) input('reason', ''));
            flash('success', 'Dokumen pengeluaran dibatalkan (void).');
            $back($returnView);
        }

        if ($action === 'category_save') {
            require_permission('finance.expense', 'EDIT');
            $editId = input_int('category_id') ?: null;
            $newId = expense_category_save([
                'name'        => (string) input('name', ''),
                'parent_id'   => input_int('parent_id'),
                'sort_order'  => input_int('sort_order', 50),
                'status'      => (string) input('status', 'ACTIVE'),
            ], $editId);

            flash('success', 'Kategori disimpan.');
            redirect_to('finance.expense', ['tab' => 'kategori', 'cat' => $newId]);
        }

        throw new ExpenseException('Aksi tidak dikenali.');
    } catch (ExpenseException | FinanceException $e) {
        flash('error', $e->getMessage());
        $back($returnView, ['tab' => (string) input('return_tab', '')]);
    } catch (Throwable $e) {
        error_log('[MOONCALLS NEXT] expense: ' . $e->getMessage());
        flash('error', 'Data gagal disimpan. Coba lagi.');
        $back($returnView, ['tab' => (string) input('return_tab', '')]);
    }
}

$tab = filter_value('tab', ['dashboard', 'kategori']);
$viewId = (int) input('view', '0');

$parents = expense_category_parents(true);
$allSubs = expense_subcategory_rows(null, true);
$accountOptions = finance_account_options();
$methods = expense_payment_methods();
$classes = expense_classes();

/** Opsi subkategori (membawa induk untuk penyaringan JS & validasi server). */
$subOptions = static function (int $selected = 0) use ($allSubs): void {
    echo '<option value="">— tanpa subkategori —</option>';
    foreach ($allSubs as $sub) {
        echo '<option value="' . (int) $sub['id'] . '" data-parent="' . (int) $sub['parent_id'] . '"'
            . ((int) $selected === (int) $sub['id'] ? ' selected' : '') . '>'
            . e((string) $sub['parent_name'] . ' · ' . $sub['name']) . '</option>';
    }
};

/** Opsi kategori utama. */
$parentOptions = static function (int $selected = 0, bool $withEmpty = false) use ($parents): void {
    if ($withEmpty) {
        echo '<option value="">— pilih kategori —</option>';
    }
    foreach ($parents as $parent) {
        echo '<option value="' . (int) $parent['id'] . '"'
            . ((int) $selected === (int) $parent['id'] ? ' selected' : '') . '>'
            . e((string) $parent['name']) . '</option>';
    }
};

$statusBadge = static function (array $figures): string {
    return badge($figures['label'], expense_payment_status_tone($figures['status']));
};

// =====================================================================
// DETAIL DOKUMEN
// =====================================================================
if ($viewId > 0) {
    $expense = expense_find($viewId);
    if (!$expense) {
        flash('error', 'Pengeluaran tidak ditemukan.');
        redirect_to('finance.expense');
    }

    $figures = expense_figures($expense);
    $items = expense_items($viewId);
    $payments = expense_payments($viewId);
    $isVoid = $expense['status'] === 'VOIDED';
    $postedPayments = array_values(array_filter(
        $payments, static fn(array $p): bool => $p['status'] === 'POSTED'
    ));

    $pageTitle = 'Pengeluaran ' . $expense['number'];
    $pageSubtitle = 'Keuangan';
    layout_app_start($pageTitle, $pageSubtitle);
    ?>
    <div class="page-intro">
        <span class="section-label">Keuangan · Pengeluaran</span>
        <h1><?= e((string) $expense['number']) ?> <?= $statusBadge($figures) ?></h1>
        <p><?= e((string) $expense['description']) ?></p>
    </div>

    <div class="row row--wrap" style="margin-bottom:16px;">
        <a class="btn btn--ghost btn--sm" href="<?= e(url('finance.expense')) ?>">
            <?= icon('chevron', 14) ?> Daftar pengeluaran</a>
        <span class="small muted">Nilai transaksi bukan uang keluar — kas berkurang hanya
            sebesar pembayaran yang tercatat.</span>
    </div>

    <div class="kpi-grid">
        <?php
        stat_card('Nilai transaksi', fmt_minor($figures['amount_minor']),
            expense_class_label((string) $expense['expense_class']), 'brand', 'wallet');
        stat_card('Sudah dibayar', fmt_minor($figures['paid_minor']),
            count($postedPayments) . ' pembayaran', 'ok', 'check');
        stat_card('Sisa', fmt_minor($figures['remaining_minor']),
            $isVoid ? 'dokumen dibatalkan' : 'belum dibayar',
            $figures['remaining_minor'] > 0 ? 'warn' : 'muted', 'clock');
        stat_card('Akun', (string) $expense['account_name'],
            'akun pembayaran', 'info', 'wallet');
        ?>
    </div>

    <div class="grid grid--sidebar">
        <div class="stack">
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Informasi dokumen</div>
                        <div class="panel__sub">Satu tanggal transaksi untuk seluruh rincian</div>
                    </div>
                </div>
                <div class="panel__body stack stack--sm">
                    <div class="meta-row">
                        <span class="meta-row__key">Tanggal transaksi</span>
                        <span class="meta-row__val"><?= e(fmt_date((string) $expense['expense_date'])) ?></span>
                    </div>
                    <div class="meta-row">
                        <span class="meta-row__key">Kategori</span>
                        <span class="meta-row__val">
                            <?php if ((int) $expense['is_itemized'] === 1): ?>
                                <strong>Multi-kategori</strong>
                                <span class="small muted">(<?= count($items) ?> rincian, kategori per item)</span>
                            <?php else: ?>
                                <?= e(expense_category_label(
                                    $expense['category_id'] !== null ? (int) $expense['category_id'] : null,
                                    $expense['subcategory_id'] !== null ? (int) $expense['subcategory_id'] : null
                                )) ?>
                            <?php endif; ?>
                        </span>
                    </div>
                    <div class="meta-row">
                        <span class="meta-row__key">Akun</span>
                        <span class="meta-row__val"><?= e((string) $expense['account_name']) ?></span>
                    </div>
                    <div class="meta-row">
                        <span class="meta-row__key">Vendor</span>
                        <span class="meta-row__val"><?= e((string) ($expense['party_name'] ?? '—')) ?></span>
                    </div>
                    <div class="meta-row">
                        <span class="meta-row__key">Referensi</span>
                        <span class="meta-row__val"><?= e((string) ($expense['reference'] ?? '—')) ?></span>
                    </div>
                    <div class="meta-row">
                        <span class="meta-row__key">Dicatat</span>
                        <span class="meta-row__val small"><?= e(fmt_datetime((string) $expense['created_at'])) ?>
                            · <?= e((string) ($expense['created_by_name'] ?? '—')) ?></span>
                    </div>
                    <?php if (!empty($expense['notes'])): ?>
                        <div class="divider"></div>
                        <p class="small"><?= nl2br(e((string) $expense['notes'])) ?></p>
                    <?php endif; ?>
                    <?php if ($isVoid): ?>
                        <div class="alert alert--warning" style="margin:0;">
                            <?= icon('warn', 16) ?>
                            <div>Dokumen ini <strong>dibatalkan</strong>
                                <?= e(fmt_datetime((string) $expense['voided_at'])) ?> oleh
                                <?= e((string) ($expense['voided_by_name'] ?? '—')) ?>.<br>
                                Alasan: <?= e((string) $expense['void_reason']) ?></div>
                        </div>
                    <?php endif; ?>
                </div>
            </section>

            <?php if ($items): ?>
                <section class="panel">
                    <div class="panel__head">
                        <div>
                            <div class="panel__title">Rincian pengeluaran</div>
                            <div class="panel__sub">Setiap baris punya kategori sendiri · total = nilai transaksi</div>
                        </div>
                    </div>
                    <div class="table-wrap">
                        <table class="table">
                            <thead>
                                <tr><th>#</th><th>Kategori</th><th>Keterangan</th>
                                    <th class="cell-actions">Nominal</th></tr>
                            </thead>
                            <tbody>
                            <?php foreach ($items as $index => $item): ?>
                                <tr>
                                    <td class="small muted"><?= $index + 1 ?></td>
                                    <td><?= e(expense_category_label(
                                        (int) $item['category_id'],
                                        $item['subcategory_id'] !== null ? (int) $item['subcategory_id'] : null
                                    )) ?></td>
                                    <td class="small"><?= e((string) ($item['description'] ?? '—')) ?></td>
                                    <td class="cell-actions"><?= e(fmt_minor((int) $item['amount_minor'])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                            <tfoot>
                                <tr><th colspan="3">Total rincian</th>
                                    <th class="cell-actions"><?= e(fmt_minor($figures['amount_minor'])) ?></th></tr>
                            </tfoot>
                        </table>
                    </div>
                </section>
            <?php endif; ?>

            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Riwayat pembayaran</div>
                        <div class="panel__sub">Setiap pembayaran = satu transaksi kas keluar</div>
                    </div>
                </div>
                <div class="table-wrap">
                    <table class="table">
                        <thead>
                            <tr><th>Tanggal</th><th>Nominal</th><th>Metode</th><th>Akun</th>
                                <th>Transaksi</th><th>Status</th><th></th></tr>
                        </thead>
                        <tbody>
                        <?php if (!$payments): ?>
                            <?php render_empty_row(7, 'Belum ada pembayaran',
                                'Catat pembayaran di panel samping saat uang benar-benar keluar.'); ?>
                        <?php endif; ?>
                        <?php foreach ($payments as $payment): ?>
                            <tr>
                                <td class="small"><?= e(fmt_date((string) $payment['pay_date'])) ?></td>
                                <td><strong><?= e(fmt_minor((int) $payment['amount_minor'])) ?></strong></td>
                                <td class="small"><?= e(expense_payment_method_label((string) $payment['method'])) ?></td>
                                <td class="small"><?= e((string) ($payment['account_name'] ?? '—')) ?></td>
                                <td class="small"><code><?= e((string) ($payment['tx_number'] ?? '—')) ?></code></td>
                                <td><?= $payment['status'] === 'POSTED'
                                    ? badge('Tercatat', 'ok') : badge('Dibatalkan', 'muted') ?></td>
                                <td class="cell-actions">
                                    <?php if ($canEdit && !$isVoid && $payment['status'] === 'POSTED'): ?>
                                        <details class="inline-details">
                                            <summary class="small">Batalkan</summary>
                                            <form method="post" action="<?= e(url('finance.expense')) ?>"
                                                  class="stack stack--sm" style="margin-top:8px;min-width:220px;"
                                                  novalidate>
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="payment_void">
                                                <input type="hidden" name="payment_id" value="<?= (int) $payment['id'] ?>">
                                                <input type="hidden" name="return_view" value="<?= (int) $expense['id'] ?>">
                                                <input class="input" type="text" name="reason" required
                                                       maxlength="300" placeholder="Alasan pembatalan">
                                                <button class="btn btn--danger btn--sm" type="submit"
                                                        data-confirm="Batalkan pembayaran ini? Uang kembali ke saldo akun.">
                                                    Batalkan pembayaran
                                                </button>
                                            </form>
                                        </details>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>

        <div class="stack">
            <?php if ($canEdit && !$isVoid && $figures['remaining_minor'] > 0): ?>
                <section class="panel">
                    <div class="panel__head">
                        <div>
                            <div class="panel__title">Catat pembayaran</div>
                            <div class="panel__sub">Sisa <?= e(fmt_minor($figures['remaining_minor'])) ?></div>
                        </div>
                    </div>
                    <div class="panel__body">
                        <form method="post" action="<?= e(url('finance.expense')) ?>" class="stack" novalidate>
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="payment_add">
                            <input type="hidden" name="return_view" value="<?= (int) $expense['id'] ?>">
                            <input type="hidden" name="pay_token" value="<?= e(bin2hex(random_bytes(16))) ?>">

                            <div class="form-grid">
                                <div class="field">
                                    <label for="pay-amount">Nominal (Rp) <span class="text-danger">*</span></label>
                                    <input class="input" type="text" id="pay-amount" name="amount" required
                                           inputmode="numeric"
                                           value="<?= (int) round($figures['remaining_minor'] / 100) ?>">
                                    <span class="hint">Tidak boleh melebihi sisa.</span>
                                </div>
                                <div class="field">
                                    <label for="pay-date">Tanggal bayar <span class="text-danger">*</span></label>
                                    <input class="input" type="date" id="pay-date" name="pay_date" required
                                           value="<?= e(hpp_today()) ?>">
                                </div>
                                <div class="field">
                                    <label for="pay-method">Metode</label>
                                    <select class="select" id="pay-method" name="method">
                                        <?php foreach ($methods as $code => $label): ?>
                                            <option value="<?= e($code) ?>"><?= e($label) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="field">
                                    <label for="pay-account">Akun</label>
                                    <select class="select" id="pay-account" name="account_id">
                                        <?php foreach ($accountOptions as $id => $label): ?>
                                            <option value="<?= (int) $id ?>"
                                                <?= (int) $expense['account_id'] === (int) $id ? 'selected' : '' ?>>
                                                <?= e($label) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                            <div class="field">
                                <label for="pay-ref">Referensi (opsional)</label>
                                <input class="input" type="text" id="pay-ref" name="reference" maxlength="80"
                                       placeholder="No. transfer / bukti">
                            </div>
                            <div class="field">
                                <label for="pay-note">Catatan (opsional)</label>
                                <input class="input" type="text" id="pay-note" name="note" maxlength="300">
                            </div>
                            <button class="btn btn--primary" type="submit">
                                <?= icon('check', 15) ?> Simpan pembayaran
                            </button>
                            <p class="small muted">Saldo akun harus mencukupi — pembayaran ditolak bila
                                kas tidak cukup.</p>
                        </form>
                    </div>
                </section>
            <?php endif; ?>

            <?php if ($canEdit && !$isVoid): ?>
                <section class="panel">
                    <div class="panel__head">
                        <div>
                            <div class="panel__title">Batalkan dokumen</div>
                            <div class="panel__sub">Koreksi = void + dokumen baru</div>
                        </div>
                    </div>
                    <div class="panel__body">
                        <?php if ($postedPayments): ?>
                            <div class="alert alert--warning" style="margin:0;">
                                <?= icon('warn', 16) ?>
                                <div>Dokumen ini sudah punya pembayaran. Batalkan pembayarannya dulu
                                    supaya kas dan dokumen tidak berbeda.</div>
                            </div>
                        <?php else: ?>
                            <form method="post" action="<?= e(url('finance.expense')) ?>" class="stack" novalidate>
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="expense_void">
                                <input type="hidden" name="return_view" value="<?= (int) $expense['id'] ?>">
                                <div class="field">
                                    <label for="void-reason">Alasan pembatalan <span class="text-danger">*</span></label>
                                    <input class="input" type="text" id="void-reason" name="reason" required
                                           maxlength="300" placeholder="mis. salah input nominal">
                                </div>
                                <button class="btn btn--danger" type="submit"
                                        data-confirm="Batalkan dokumen pengeluaran ini? Dokumen tetap tersimpan sebagai riwayat.">
                                    <?= icon('close', 15) ?> Batalkan dokumen
                                </button>
                            </form>
                        <?php endif; ?>
                    </div>
                </section>
            <?php endif; ?>
        </div>
    </div>
    <?php
    layout_app_end();
    exit;
}

// =====================================================================
// TAB DASHBOARD
// =====================================================================
$period = stock_period_filters();
$from = $period['from'] !== '' ? $period['from'] : date('Y-m-01');
$to = $period['to'] !== '' ? $period['to'] : hpp_today();
if ($from > $to) {
    [$from, $to] = [$to, $from];
}

if ($tab === 'dashboard') {
    $summary = expense_summary($from, $to);
    $breakdown = [];
    foreach (expense_category_breakdown($from, $to) as $row) {
        $breakdown[(int) $row['id']] = $row;
    }
    $trend = expense_monthly_trend(12);
    $trendMax = 0;
    foreach ($trend as $month) {
        $trendMax = max($trendMax, (int) $month['total_minor']);
    }

    $categoryRows = [];
    foreach (expense_category_parents(false) as $parent) {
        $row = $breakdown[(int) $parent['id']] ?? null;
        $total = $row ? (int) $row['total_minor'] : 0;
        if ($total === 0 && $parent['status'] !== 'ACTIVE') {
            continue;   // kategori nonaktif tanpa data tidak perlu ditampilkan
        }
        $categoryRows[] = [
            'name' => (string) $parent['name'],
            'status' => (string) $parent['status'],
            'total' => $total,
            'lines' => $row ? (int) $row['lines'] : 0,
        ];
    }
    // Kategori lain yang punya data tetapi bukan kategori utama aktif (mis. subkategori yatim).
    foreach ($breakdown as $id => $row) {
        $known = false;
        foreach ($categoryRows as $existing) {
            if ($existing['name'] === (string) $row['name']) {
                $known = true;
            }
        }
        if (!$known) {
            $categoryRows[] = ['name' => (string) $row['name'], 'status' => 'ACTIVE',
                'total' => (int) $row['total_minor'], 'lines' => (int) $row['lines']];
        }
    }

    $pageTitle = 'Dashboard Pengeluaran';
    $pageSubtitle = 'Keuangan';
    layout_app_start($pageTitle, $pageSubtitle);
    ?>
    <div class="page-intro">
        <span class="section-label">Keuangan · Pengeluaran</span>
        <h1>Dashboard Pengeluaran</h1>
        <p>Nilai dokumen dipisahkan dari uang yang benar-benar keluar. Tujuh kategori dihitung
            <strong>per item</strong> untuk dokumen ber-rincian dan dari header untuk dokumen sederhana —
            totalnya selalu sama dengan nilai dokumen.</p>
    </div>

    <div class="tabs">
        <a class="tabs__link" href="<?= e(url('finance.expense')) ?>">Daftar</a>
        <a class="tabs__link is-active"
           href="<?= e(url('finance.expense', ['tab' => 'dashboard', 'from' => $from, 'to' => $to])) ?>">
            Dashboard</a>
        <a class="tabs__link"
           href="<?= e(url('finance.expense', ['tab' => 'kategori'])) ?>">Kategori</a>
    </div>

    <form method="get" action="index.php" class="filter-bar" style="margin-bottom:16px;">
        <input type="hidden" name="r" value="finance.expense">
        <input type="hidden" name="tab" value="dashboard">
        <div class="field">
            <label for="d-from">Dari tanggal</label>
            <input class="input" type="date" id="d-from" name="from" value="<?= e($from) ?>">
        </div>
        <div class="field">
            <label for="d-to">Sampai tanggal</label>
            <input class="input" type="date" id="d-to" name="to" value="<?= e($to) ?>">
        </div>
        <button class="btn btn--ghost" type="submit"><?= icon('search', 15) ?> Terapkan</button>
        <a class="btn btn--link" href="<?= e(url('finance.expense', ['tab' => 'dashboard'])) ?>">Bulan ini</a>
    </form>

    <div class="kpi-grid">
        <?php
        stat_card('Nilai pengeluaran', fmt_minor($summary['amount_all']),
            $summary['docs'] . ' dokumen', 'brand', 'wallet');
        stat_card('Sudah dibayar', fmt_minor($summary['paid']),
            'kas benar-benar keluar', 'ok', 'check');
        stat_card('Sisa', fmt_minor($summary['remaining']),
            $summary['unpaid_docs'] . ' dokumen belum lunas',
            $summary['remaining'] > 0 ? 'warn' : 'muted', 'clock');
        stat_card('Pembelian aset (CAPEX)', fmt_minor($summary['capex']),
            'bukan beban bulanan', 'info', 'box');
        ?>
    </div>

    <div class="grid grid--sidebar">
        <section class="panel">
            <div class="panel__head">
                <div>
                    <div class="panel__title">Pengeluaran per kategori</div>
                    <div class="panel__sub"><?= e(fmt_date($from)) ?> – <?= e(fmt_date($to)) ?>
                        · dokumen ber-rincian dihitung per item</div>
                </div>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr><th>Kategori</th><th class="cell-actions">Nilai</th>
                            <th>Porsi</th><th class="cell-actions">Baris</th></tr>
                    </thead>
                    <tbody>
                    <?php if (!$categoryRows): ?>
                        <?php render_empty_row(4, 'Belum ada pengeluaran pada periode ini'); ?>
                    <?php endif; ?>
                    <?php foreach ($categoryRows as $row):
                        $share = $summary['amount_all'] > 0
                            ? (int) round($row['total'] / $summary['amount_all'] * 100) : 0; ?>
                        <tr>
                            <td><?= e($row['name']) ?>
                                <?= $row['status'] !== 'ACTIVE' ? badge('Nonaktif', 'muted') : '' ?></td>
                            <td class="cell-actions"><?= e(fmt_minor($row['total'])) ?></td>
                            <td>
                                <span class="exp-bar">
                                    <span class="exp-bar__fill" style="width:<?= max(0, min(100, $share)) ?>%"></span>
                                </span>
                                <span class="small muted"><?= $share ?>%</span>
                            </td>
                            <td class="cell-actions small muted"><?= $row['lines'] ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr><th>Total</th><th class="cell-actions"><?= e(fmt_minor($summary['amount_all'])) ?></th>
                            <th colspan="2"></th></tr>
                    </tfoot>
                </table>
            </div>
        </section>

        <div class="stack">
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Tiga angka</div>
                        <div class="panel__sub">Nilai ≠ dibayar ≠ sisa</div>
                    </div>
                </div>
                <div class="panel__body">
                    <div class="metrics">
                        <?php
                        metric('Beban operasional', fmt_minor($summary['operating']), 'mengurangi hasil usaha');
                        metric('Pembelian aset', fmt_minor($summary['capex']), 'CAPEX');
                        metric('Dibayar di muka', fmt_minor($summary['prepaid']), 'PREPAID');
                        metric('Dokumen ber-rincian', (string) $summary['itemized_docs'], 'multi-kategori');
                        ?>
                    </div>
                </div>
            </section>

            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Tren 12 bulan</div>
                        <div class="panel__sub">Nilai dokumen per bulan</div>
                    </div>
                </div>
                <div class="panel__body">
                    <div class="exp-chart">
                        <?php foreach ($trend as $month):
                            $height = $trendMax > 0 ? (int) round((int) $month['total_minor'] / $trendMax * 100) : 0; ?>
                            <div class="exp-chart__col"
                                 title="<?= e($month['label'] . ': ' . fmt_minor((int) $month['total_minor'])) ?>">
                                <span class="exp-chart__bar" style="height:<?= max(2, $height) ?>%"></span>
                                <span class="exp-chart__label"><?= e($month['label']) ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <p class="small muted" style="margin-top:10px;">Arahkan kursor ke batang untuk melihat
                        nominal. Biaya iklan (Advertising) dicatat manual di sini — impor advertising
                        hanya untuk analisis.</p>
                </div>
            </section>
        </div>
    </div>
    <?php
    layout_app_end();
    exit;
}

// =====================================================================
// TAB KATEGORI
// =====================================================================
if ($tab === 'kategori') {
    $rows = expense_category_rows(false);
    $editId = (int) input('cat', '0');
    $editing = $editId > 0 ? expense_category_find($editId) : null;

    $tree = [];
    foreach ($rows as $row) {
        if ($row['parent_id'] === null) {
            $tree[(int) $row['id']] = ['row' => $row, 'subs' => []];
        }
    }
    foreach ($rows as $row) {
        if ($row['parent_id'] !== null && isset($tree[(int) $row['parent_id']])) {
            $tree[(int) $row['parent_id']]['subs'][] = $row;
        }
    }

    $pageTitle = 'Kategori Pengeluaran';
    $pageSubtitle = 'Keuangan';
    layout_app_start($pageTitle, $pageSubtitle);
    ?>
    <div class="page-intro">
        <span class="section-label">Keuangan · Pengeluaran</span>
        <h1>Kategori Pengeluaran</h1>
        <p>Tujuh kategori utama (Produksi · Packaging · Marketing · Operasional · Peralatan ·
            Utilitas · Transportasi) ditambah <strong>Pengeluaran Lainnya</strong>. Kategori dan
            subkategori bisa ditambah, diubah namanya, dan dinonaktifkan — kategori yang sudah dipakai
            transaksi tidak bisa dihapus agar riwayat tetap utuh.</p>
    </div>

    <div class="tabs">
        <a class="tabs__link" href="<?= e(url('finance.expense')) ?>">Daftar</a>
        <a class="tabs__link"
           href="<?= e(url('finance.expense', ['tab' => 'dashboard'])) ?>">Dashboard</a>
        <a class="tabs__link is-active"
           href="<?= e(url('finance.expense', ['tab' => 'kategori'])) ?>">Kategori</a>
    </div>

    <div class="kpi-grid">
        <?php
        $mainCount = count($tree);
        $subCount = count($rows) - $mainCount;
        $activeCount = 0;
        foreach ($rows as $row) {
            if ($row['status'] === 'ACTIVE') {
                $activeCount++;
            }
        }
        stat_card('Kategori utama', (string) $mainCount, 'termasuk Pengeluaran Lainnya', 'brand', 'grid');
        stat_card('Subkategori', (string) $subCount, 'rincian kategori utama', 'info', 'box');
        stat_card('Aktif', (string) $activeCount, 'bisa dipilih transaksi baru', 'ok', 'check');
        stat_card('Nonaktif', (string) (count($rows) - $activeCount), 'riwayat tetap utuh', 'muted', 'clock');
        ?>
    </div>

    <div class="grid grid--sidebar">
        <section class="panel">
            <div class="panel__head">
                <div>
                    <div class="panel__title">Daftar kategori</div>
                    <div class="panel__sub">Urut sesuai tampilan dropdown</div>
                </div>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr><th>Kategori</th><th>Kode</th><th class="cell-actions">Dipakai</th>
                            <th>Status</th><th class="cell-actions"></th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($tree as $node):
                        $parent = $node['row']; ?>
                        <tr>
                            <td><strong><?= e((string) $parent['name']) ?></strong></td>
                            <td class="small"><code><?= e((string) $parent['code']) ?></code></td>
                            <td class="cell-actions small"><?= expense_category_usage((int) $parent['id']) ?></td>
                            <td><?= $parent['status'] === 'ACTIVE' ? badge('Aktif', 'ok') : badge('Nonaktif', 'muted') ?></td>
                            <td class="cell-actions">
                                <?php if ($canEdit): ?>
                                    <a class="btn btn--ghost btn--sm"
                                       href="<?= e(url('finance.expense', ['tab' => 'kategori', 'cat' => $parent['id']])) ?>">Ubah</a>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php foreach ($node['subs'] as $sub): ?>
                            <tr>
                                <td class="small" style="padding-left:32px;">↳ <?= e((string) $sub['name']) ?></td>
                                <td class="small"><code><?= e((string) $sub['code']) ?></code></td>
                                <td class="cell-actions small"><?= expense_category_usage((int) $sub['id']) ?></td>
                                <td><?= $sub['status'] === 'ACTIVE' ? badge('Aktif', 'ok') : badge('Nonaktif', 'muted') ?></td>
                                <td class="cell-actions">
                                    <?php if ($canEdit): ?>
                                        <a class="btn btn--ghost btn--sm"
                                           href="<?= e(url('finance.expense', ['tab' => 'kategori', 'cat' => $sub['id']])) ?>">Ubah</a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <div class="stack">
            <?php if (!$canEdit): ?>
                <section class="panel">
                    <div class="panel__body">
                        <p class="small muted">Anda hanya dapat melihat kategori. Perubahan kategori
                            memerlukan izin EDIT pada modul Pengeluaran.</p>
                    </div>
                </section>
            <?php else: ?>
                <section class="panel">
                    <div class="panel__head">
                        <div>
                            <div class="panel__title"><?= $editing ? 'Ubah kategori' : 'Tambah kategori' ?></div>
                            <div class="panel__sub"><?= $editing
                                ? 'Kode kategori tidak berubah'
                                : 'Subkategori dipilih dari induk yang sudah ada' ?></div>
                        </div>
                        <?php if ($editing): ?>
                            <div class="panel__actions">
                                <a class="btn btn--ghost btn--sm"
                                   href="<?= e(url('finance.expense', ['tab' => 'kategori'])) ?>">Batal</a>
                            </div>
                        <?php endif; ?>
                    </div>
                    <div class="panel__body">
                        <form method="post" action="<?= e(url('finance.expense')) ?>" class="stack" novalidate>
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="category_save">
                            <?php if ($editing): ?>
                                <input type="hidden" name="category_id" value="<?= (int) $editing['id'] ?>">
                            <?php endif; ?>

                            <div class="field">
                                <label for="c-name">Nama <span class="text-danger">*</span></label>
                                <input class="input" type="text" id="c-name" name="name" required
                                       maxlength="60" value="<?= e((string) ($editing['name'] ?? '')) ?>">
                            </div>
                            <div class="field">
                                <label for="c-parent">Induk</label>
                                <select class="select" id="c-parent" name="parent_id">
                                    <?php if (!$editing || $editing['parent_id'] === null): ?>
                                        <option value="0">— kategori utama —</option>
                                    <?php endif; ?>
                                    <?php foreach ($tree as $node):
                                        $parent = $node['row'];
                                        if ($editing && (int) $parent['id'] === (int) $editing['id']) {
                                            continue;
                                        } ?>
                                        <option value="<?= (int) $parent['id'] ?>"
                                            <?= $editing && (int) ($editing['parent_id'] ?? 0) === (int) $parent['id'] ? 'selected' : '' ?>>
                                            <?= e((string) $parent['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <span class="hint">Pilih induk untuk menjadikannya subkategori.
                                    Induk tidak bisa diubah bila kategori sudah dipakai.</span>
                            </div>
                            <div class="form-grid">
                                <div class="field">
                                    <label for="c-sort">Urutan</label>
                                    <input class="input" type="number" id="c-sort" name="sort_order"
                                           min="0" max="999" value="<?= (int) ($editing['sort_order'] ?? 50) ?>">
                                </div>
                                <div class="field">
                                    <label for="c-status">Status</label>
                                    <select class="select" id="c-status" name="status">
                                        <option value="ACTIVE" <?= (string) ($editing['status'] ?? 'ACTIVE') === 'ACTIVE' ? 'selected' : '' ?>>Aktif</option>
                                        <option value="INACTIVE" <?= (string) ($editing['status'] ?? 'ACTIVE') === 'INACTIVE' ? 'selected' : '' ?>>Nonaktif</option>
                                    </select>
                                </div>
                            </div>
                            <button class="btn btn--primary" type="submit">
                                <?= icon('check', 15) ?> <?= $editing ? 'Simpan perubahan' : 'Tambah kategori' ?>
                            </button>
                        </form>
                    </div>
                </section>
            <?php endif; ?>

            <section class="panel">
                <div class="panel__body">
                    <p class="small muted" style="margin:0;">Kategori <strong>Marketplace</strong> disiapkan
                        nonaktif: di MOONCALLS NEXT potongan marketplace bukan pengeluaran (net pencairan
                        sudah memperhitungkannya). Aktifkan hanya bila memang ingin mencatatnya manual.</p>
                </div>
            </section>
        </div>
    </div>
    <?php
    layout_app_end();
    exit;
}

// =====================================================================
// TAB DAFTAR (default) + FORM TAMBAH
// =====================================================================
$filters = [
    'q' => filter_value('q'),
    'category_id' => (int) input('cat', '0'),
    'class' => filter_value('cls', array_keys($classes)),
    'status' => filter_value('st', ['UNPAID', 'PARTIAL', 'PAID', 'VOIDED']),
    'from' => $from,
    'to' => $to,
];

$total = expense_count($filters);
$pager = paginate($total, 20);
$rows = expense_list($filters, $pager['perPage'], $pager['offset']);
$summary = expense_summary($from, $to);

$pageTitle = 'Pengeluaran';
$pageSubtitle = 'Keuangan';
layout_app_start($pageTitle, $pageSubtitle);
?>
<div class="page-intro">
    <span class="section-label">Keuangan · Pengeluaran</span>
    <h1>Pengeluaran</h1>
    <p>Satu dokumen boleh memuat banyak rincian dengan kategori berbeda. <strong>Kas hanya berkurang
        sebesar pembayaran</strong> — DP, cicilan, dan pelunasan dicatat terpisah, dan satu pembayaran
        selalu menjadi tepat satu transaksi kas keluar.</p>
</div>

<div class="tabs">
    <a class="tabs__link is-active" href="<?= e(url('finance.expense')) ?>">Daftar</a>
    <a class="tabs__link"
       href="<?= e(url('finance.expense', ['tab' => 'dashboard'])) ?>">Dashboard</a>
    <a class="tabs__link"
       href="<?= e(url('finance.expense', ['tab' => 'kategori'])) ?>">Kategori</a>
</div>

<div class="kpi-grid">
    <?php
    stat_card('Nilai pengeluaran', fmt_minor($summary['amount_all']),
        'periode ' . fmt_date($from) . ' – ' . fmt_date($to), 'brand', 'wallet');
    stat_card('Sudah dibayar', fmt_minor($summary['paid']), 'kas keluar', 'ok', 'check');
    stat_card('Sisa', fmt_minor($summary['remaining']),
        $summary['unpaid_docs'] . ' belum lunas', $summary['remaining'] > 0 ? 'warn' : 'muted', 'clock');
    stat_card('Dokumen', (string) $summary['docs'], $summary['itemized_docs'] . ' ber-rincian', 'info', 'grid');
    ?>
</div>

<?php if ($canCreate): ?>
    <section class="panel" style="margin-bottom:18px;">
        <div class="panel__head">
            <div>
                <div class="panel__title">Tambah pengeluaran</div>
                <div class="panel__sub">Satu tanggal transaksi · kategori per item bila ber-rincian</div>
            </div>
        </div>
        <div class="panel__body">
            <form method="post" action="<?= e(url('finance.expense')) ?>" class="stack" novalidate
                  data-expense-form>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="expense_create">
                <input type="hidden" name="submit_token" value="<?= e(bin2hex(random_bytes(16))) ?>">

                <div class="form-grid">
                    <div class="field">
                        <label for="e-date">Tanggal transaksi <span class="text-danger">*</span></label>
                        <input class="input" type="date" id="e-date" name="expense_date" required
                               value="<?= e(hpp_today()) ?>">
                    </div>
                    <div class="field">
                        <label for="e-class">Jenis</label>
                        <select class="select" id="e-class" name="expense_class">
                            <?php foreach ($classes as $code => $meta): ?>
                                <option value="<?= e($code) ?>" <?= 'OPERATING' === $code ? 'selected' : '' ?>>
                                    <?= e($meta['label']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <span class="hint">CAPEX/prepaid hanya klasifikasi — tidak menambah kas keluar.</span>
                    </div>
                    <div class="field">
                        <label for="e-account">Akun kas/bank <span class="text-danger">*</span></label>
                        <select class="select" id="e-account" name="account_id" required>
                            <?php foreach ($accountOptions as $id => $label): ?>
                                <option value="<?= (int) $id ?>"><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label for="e-party">Vendor (opsional)</label>
                        <input class="input" type="text" id="e-party" name="party_name" maxlength="120"
                               value="" placeholder="nama toko / konveksi">
                    </div>
                </div>

                <div class="field">
                    <label for="e-desc">Keterangan <span class="text-danger">*</span></label>
                    <input class="input" type="text" id="e-desc" name="description" required maxlength="300"
                           value=""
                           placeholder="mis. beli kain & jasa konveksi batch November">
                </div>

                <div class="field">
                    <label for="e-ref">Referensi (opsional)</label>
                    <input class="input" type="text" id="e-ref" name="reference" maxlength="80"
                           value="" placeholder="no. nota / transfer">
                </div>

                <label class="check-row">
                    <input type="checkbox" name="is_itemized" value="1" data-expense-itemized>
                    <span>Ber-rincian (kategori per item) — header menjadi <strong>Multi-kategori</strong></span>
                </label>

                <div data-expense-simple>
                    <div class="form-grid">
                        <div class="field">
                            <label for="e-cat">Kategori <span class="text-danger">*</span></label>
                            <select class="select" id="e-cat" name="category_id" data-expense-cat>
                                <?php $parentOptions(); ?>
                            </select>
                        </div>
                        <div class="field">
                            <label for="e-sub">Subkategori (opsional)</label>
                            <select class="select" id="e-sub" name="subcategory_id" data-expense-sub>
                                <?php $subOptions(); ?>
                            </select>
                        </div>
                    </div>
                </div>

                <div data-expense-items hidden>
                    <div class="alert alert--info">
                        <?= icon('info', 16) ?>
                        <div>Setiap baris <strong>wajib</strong> punya kategori. Total rincian harus sama
                            dengan nilai transaksi.</div>
                    </div>
                    <div class="table-wrap">
                        <table class="table table--compact" data-expense-rows>
                            <thead>
                                <tr><th style="min-width:150px;">Kategori</th><th style="min-width:170px;">Subkategori</th>
                                    <th style="min-width:160px;">Keterangan</th>
                                    <th class="cell-actions" style="min-width:130px;">Nominal</th>
                                    <th class="cell-actions"></th></tr>
                            </thead>
                            <tbody>
                            <?php for ($i = 0; $i < 3; $i++): ?>
                                <tr data-expense-row>
                                    <td>
                                        <select class="select" name="items[<?= $i ?>][category_id]"
                                                data-expense-cat aria-label="Kategori rincian <?= $i + 1 ?>">
                                            <?php $parentOptions(0, true); ?>
                                        </select>
                                    </td>
                                    <td>
                                        <select class="select" name="items[<?= $i ?>][subcategory_id]"
                                                data-expense-sub aria-label="Subkategori rincian <?= $i + 1 ?>">
                                            <?php $subOptions(); ?>
                                        </select>
                                    </td>
                                    <td><input class="input" type="text"
                                               name="items[<?= $i ?>][description]" maxlength="160"
                                               aria-label="Keterangan rincian <?= $i + 1 ?>"
                                               placeholder="opsional"></td>
                                    <td class="cell-actions"><input class="input" type="text"
                                               name="items[<?= $i ?>][amount]" inputmode="numeric"
                                               aria-label="Nominal rincian <?= $i + 1 ?>"
                                               placeholder="0" data-expense-row-amount></td>
                                    <td class="cell-actions">
                                        <button class="btn btn--ghost btn--sm" type="button"
                                                data-expense-remove aria-label="Hapus baris <?= $i + 1 ?>">×</button>
                                    </td>
                                </tr>
                            <?php endfor; ?>
                            </tbody>
                            <tfoot>
                                <tr><th colspan="3">Total rincian</th>
                                    <th class="cell-actions" data-expense-total>Rp 0</th><th></th></tr>
                            </tfoot>
                        </table>
                    </div>
                    <button class="btn btn--ghost btn--sm" type="button" data-expense-add
                            style="margin-top:8px;">
                        <?= icon('plus', 14) ?> Tambah baris
                    </button>
                </div>

                <div class="form-grid">
                    <div class="field">
                        <label for="e-amount">Nilai transaksi (Rp) <span class="text-danger">*</span></label>
                        <input class="input" type="text" id="e-amount" name="amount" required
                               inputmode="numeric" value="" data-expense-amount>
                        <span class="hint">Total nilai dokumen — bukan uang yang keluar.</span>
                    </div>
                    <div class="field">
                        <label for="e-paynow">Dibayar sekarang (Rp)</label>
                        <input class="input" type="text" id="e-paynow" name="pay_now"
                               inputmode="numeric" value=""
                               placeholder="kosong = lunas">
                        <span class="hint">Kosong = lunas · 0 = belum dibayar · sebagian = DP.</span>
                    </div>
                    <div class="field">
                        <label for="e-method">Metode pembayaran</label>
                        <select class="select" id="e-method" name="method">
                            <?php foreach ($methods as $code => $label): ?>
                                <option value="<?= e($code) ?>"><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label for="e-paydate">Tanggal pembayaran</label>
                        <input class="input" type="date" id="e-paydate" name="pay_date"
                               value="<?= e(hpp_today()) ?>">
                        <span class="hint">Default sama dengan tanggal transaksi.</span>
                    </div>
                </div>

                <div class="field">
                    <label for="e-notes">Catatan (opsional)</label>
                    <textarea class="input" id="e-notes" name="notes" rows="2"
                              maxlength="500"></textarea>
                </div>

                <button class="btn btn--primary" type="submit">
                    <?= icon('check', 15) ?> Simpan pengeluaran
                </button>
                <p class="small muted">Dokumen yang sudah disimpan bersifat tetap (POSTED). Koreksi
                    dilakukan dengan membatalkan lalu membuat dokumen baru.</p>
            </form>
        </div>
    </section>
<?php endif; ?>

<section class="panel">
    <div class="panel__head">
        <div>
            <div class="panel__title">Daftar pengeluaran</div>
            <div class="panel__sub"><?= $total ?> dokumen · <?= e(fmt_date($from)) ?> –
                <?= e(fmt_date($to)) ?></div>
        </div>
    </div>
    <div class="panel__body panel__body--tight" style="border-bottom:1px solid var(--border);">
        <form method="get" action="index.php" class="filter-bar">
            <input type="hidden" name="r" value="finance.expense">
            <div class="field">
                <label for="f-q">Cari</label>
                <input class="input" type="text" id="f-q" name="q" value="<?= e($filters['q']) ?>"
                       placeholder="Nomor / keterangan / vendor">
            </div>
            <div class="field">
                <label for="f-cat">Kategori</label>
                <select class="select" id="f-cat" name="cat">
                    <option value="">Semua kategori</option>
                    <?php foreach ($parents as $parent): ?>
                        <option value="<?= (int) $parent['id'] ?>"
                            <?= $filters['category_id'] === (int) $parent['id'] ? 'selected' : '' ?>>
                            <?= e((string) $parent['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="f-cls">Jenis</label>
                <select class="select" id="f-cls" name="cls">
                    <option value="">Semua jenis</option>
                    <?php foreach ($classes as $code => $meta): ?>
                        <option value="<?= e($code) ?>" <?= $filters['class'] === $code ? 'selected' : '' ?>>
                            <?= e($meta['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="f-st">Status bayar</label>
                <select class="select" id="f-st" name="st">
                    <option value="">Semua status</option>
                    <?php foreach (expense_payment_statuses() as $code => $meta): ?>
                        <option value="<?= e($code) ?>" <?= $filters['status'] === $code ? 'selected' : '' ?>>
                            <?= e($meta['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="f-from">Dari</label>
                <input class="input" type="date" id="f-from" name="from" value="<?= e($from) ?>">
            </div>
            <div class="field">
                <label for="f-to">Sampai</label>
                <input class="input" type="date" id="f-to" name="to" value="<?= e($to) ?>">
            </div>
            <button class="btn btn--ghost" type="submit"><?= icon('search', 15) ?> Terapkan</button>
        </form>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr><th>Nomor</th><th>Tanggal</th><th>Kategori</th><th>Keterangan</th>
                    <th class="cell-actions">Nilai</th><th class="cell-actions">Dibayar</th>
                    <th class="cell-actions">Sisa</th><th>Status</th><th class="cell-actions"></th></tr>
            </thead>
            <tbody>
            <?php if (!$rows): ?>
                <?php render_empty_row(9, 'Belum ada pengeluaran',
                    'Dokumen baru akan tampil di sini setelah disimpan.'); ?>
            <?php endif; ?>
            <?php foreach ($rows as $row):
                $figures = expense_figures($row);
                $categoryText = (int) $row['is_itemized'] === 1
                    ? 'Multi-kategori (' . (int) $row['item_count'] . ')'
                    : expense_category_label(
                        $row['category_id'] !== null ? (int) $row['category_id'] : null,
                        $row['subcategory_id'] !== null ? (int) $row['subcategory_id'] : null
                    ); ?>
                <tr>
                    <td><code><?= e((string) $row['number']) ?></code></td>
                    <td class="small"><?= e(fmt_date((string) $row['expense_date'])) ?></td>
                    <td class="small"><?= e($categoryText) ?></td>
                    <td class="small"><?= e((string) $row['description']) ?>
                        <?php if (!empty($row['party_name'])): ?>
                            <div class="small muted"><?= e((string) $row['party_name']) ?></div>
                        <?php endif; ?></td>
                    <td class="cell-actions"><?= e(fmt_minor($figures['amount_minor'])) ?></td>
                    <td class="cell-actions small"><?= e(fmt_minor($figures['paid_minor'])) ?></td>
                    <td class="cell-actions small"><?= e(fmt_minor($figures['remaining_minor'])) ?></td>
                    <td><?= $statusBadge($figures) ?>
                        <?php if ($row['expense_class'] !== 'OPERATING'): ?>
                            <div><?= badge(expense_class_label((string) $row['expense_class']),
                                expense_class_tone((string) $row['expense_class'])) ?></div>
                        <?php endif; ?></td>
                    <td class="cell-actions">
                        <a class="btn btn--ghost btn--sm"
                           href="<?= e(url('finance.expense', ['view' => $row['id']])) ?>">Buka</a>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php render_pagination('finance.expense', $pager['page'], $pager['pages'], $total, array_filter([
        'q' => $filters['q'] ?: null,
        'cat' => $filters['category_id'] ?: null,
        'cls' => $filters['class'] ?: null,
        'st' => $filters['status'] ?: null,
        'from' => $from, 'to' => $to,
    ])); ?>
</section>
<?php
layout_app_end();

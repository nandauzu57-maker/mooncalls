<?php
/**
 * Retur & Refund (S8).
 *
 * Dua tab: Retur (barang) dan Refund (uang). Keduanya terpisah tetapi bisa saling
 * terhubung. Stok hanya bertambah dari inspeksi GOOD, memakai batch asal penjualan
 * (snapshot FIFO) dan HPP snapshot penjualan asli.
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

$canCreate = can('sales.returns', 'CREATE');
$canEdit   = can('sales.returns', 'EDIT');
$canDelete = can('sales.returns', 'DELETE');

$backTo = static function (array $params = []): never {
    redirect_to('sales.returns', $params);
};

// --- POST ----------------------------------------------------------------
if (is_post()) {
    csrf_guard();
    $action  = (string) input('action', '');
    $returnId = (int) input('return_id', '0');
    $refundId = (int) input('refund_id', '0');
    $orderId  = (int) input('order_id', '0');
    $keep = array_filter([
        'tab'    => input('tab', '') ?: null,
        'view'   => $returnId > 0 ? $returnId : null,
        'rview'  => $refundId > 0 ? $refundId : null,
        'order'  => $orderId > 0 ? $orderId : null,
    ]);

    try {
        if ($action === 'return_create') {
            require_permission('sales.returns', 'CREATE');
            $result = sales_return_create([
                'order_id'    => $orderId,
                'return_date' => input('return_date', ''),
                'reason'      => input('reason', ''),
                'note'        => input('note', ''),
                'items'       => $_POST['items'] ?? [],
            ], (string) input('submit_token', ''));

            flash('success', 'Retur ' . $result['number'] . ' dibuat (DIMINTA). '
                . 'Barang belum masuk stok — stok bertambah setelah diterima & diperiksa.');
            $backTo(['tab' => 'returns', 'view' => $result['id']]);
        }

        if ($action === 'return_status') {
            require_permission('sales.returns', 'EDIT');
            sales_return_set_status($returnId, (string) input('to', ''));
            flash('success', 'Status retur diperbarui.');
            $backTo(['tab' => 'returns', 'view' => $returnId]);
        }

        if ($action === 'return_receive') {
            require_permission('sales.returns', 'EDIT');
            sales_return_receive($returnId, $_POST['received'] ?? []);
            flash('success', 'Barang retur diterima. Stok belum bertambah — lanjutkan pemeriksaan kondisi.');
            $backTo(['tab' => 'returns', 'view' => $returnId]);
        }

        if ($action === 'return_inspect') {
            require_permission('sales.returns', 'EDIT');
            $result = sales_return_inspect($returnId, ['items' => $_POST['inspect'] ?? []]);

            flash('success', 'Pemeriksaan tersimpan: GOOD ' . $result['qty_good']
                . ', CACAT ' . $result['qty_defective'] . ', DITOLAK ' . $result['qty_rejected']
                . '. Stok masuk ' . $result['posted'] . ' baris (hanya GOOD), HPP dibalik '
                . ($result['hpp_available'] ? fmt_minor($result['hpp_reversed_minor']) : 'BELUM TERSEDIA') . '.');
            $backTo(['tab' => 'returns', 'view' => $returnId]);
        }

        if ($action === 'return_complete') {
            require_permission('sales.returns', 'EDIT');
            sales_return_complete($returnId);
            flash('success', 'Retur diselesaikan.');
            $backTo(['tab' => 'returns', 'view' => $returnId]);
        }

        if ($action === 'return_delete') {
            require_permission('sales.returns', 'DELETE');
            sales_return_delete($returnId, (string) input('delete_reason', ''));
            flash('success', 'Retur dipindahkan ke Sampah Data (stok tidak pernah tersentuh). '
                . 'Bisa dipulihkan dalam ' . TRASH_RETENTION_DAYS . ' hari.');
            $backTo(['tab' => 'returns']);
        }

        if ($action === 'refund_create') {
            require_permission('sales.returns', 'CREATE');
            $result = sales_refund_create([
                'order_id'    => $orderId,
                'return_id'   => (int) input('return_ref', '0'),
                'refund_date' => input('refund_date', ''),
                'amount'      => input('amount', ''),
                'method'      => input('method', 'CASH'),
                'status'      => input('status', 'PENDING'),
                'reason'      => input('reason', ''),
                'note'        => input('note', ''),
            ], (string) input('submit_token', ''));

            flash('success', 'Refund ' . $result['number'] . ' dibuat. '
                . 'Sisa batas refund: ' . fmt_minor((int) $result['remaining_minor']) . '.');
            $backTo(['tab' => 'refunds', 'rview' => $result['id']]);
        }

        if ($action === 'refund_complete') {
            require_permission('sales.returns', 'EDIT');
            sales_refund_complete($refundId);
            flash('success', 'Refund diselesaikan — mulai mengurangi pendapatan.');
            $backTo(['tab' => 'refunds', 'rview' => $refundId]);
        }

        if ($action === 'refund_cancel') {
            require_permission('sales.returns', 'EDIT');
            sales_refund_cancel($refundId, (string) input('cancel_reason', ''));
            flash('success', 'Refund dibatalkan.');
            $backTo(['tab' => 'refunds', 'rview' => $refundId]);
        }
    } catch (TrashException $e) {
        flash('error', $e->getMessage());
        redirect_to('settings.trash');
    } catch (ReturnException $e) {
        flash('error', $e->getMessage());
        $backTo($keep ?: ['tab' => 'returns']);
    } catch (StockException $e) {
        flash('error', $e->getMessage());
        $backTo($keep ?: ['tab' => 'returns']);
    } catch (Throwable $e) {
        error_log('[MOONCALLS NEXT] returns: ' . $e->getMessage());
        flash('error', 'Data retur/refund gagal disimpan. Coba lagi.');
        $backTo($keep ?: ['tab' => 'returns']);
    }

    flash('error', 'Aksi tidak dikenali.');
    $backTo(['tab' => 'returns']);
}

// --- Endpoint kecil: batas refund & retur terkait satu pesanan ------------
if (($_GET['limits_for'] ?? '') !== '') {
    $orderId = (int) ($_GET['limits_for'] ?? 0);
    $order   = $orderId > 0 ? sales_order_find($orderId) : null;

    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');

    if (!$order) {
        echo json_encode(['ok' => false, 'error' => 'Pesanan tidak ditemukan.']);
        exit;
    }

    $limits = refund_limits($orderId);
    $returns = [];
    foreach (db_all(
        "SELECT r.id, r.number, r.status,
                (SELECT COALESCE(SUM(ri.qty_good),0) FROM sales_return_items ri
                  WHERE ri.return_id = r.id) AS qty_good
           FROM sales_returns r
          WHERE r.order_id = :id AND r.status NOT IN ('CANCELLED','REJECTED')
          ORDER BY r.id DESC",
        [':id' => $orderId]
    ) as $row) {
        $returns[] = [
            'id' => (int) $row['id'],
            'label' => $row['number'] . ' · ' . return_status_label((string) $row['status'])
                . ' · GOOD ' . (int) $row['qty_good'] . ' pcs',
        ];
    }

    echo json_encode(['ok' => true, 'limits' => $limits, 'returns' => $returns]);
    exit;
}

// --- Tab & filter -------------------------------------------------------
$tab = (string) filter_value('tab', ['returns', 'refunds']);
if ($tab === '') {
    $tab = 'returns';
}

$period = stock_period_filters();
$filters = [
    'q'      => filter_value('q'),
    'status' => filter_value('st', array_keys(return_statuses())),
    'from'   => $period['from'],
    'to'     => $period['to'],
];
$refundFilters = [
    'q'             => filter_value('q'),
    'refund_status' => filter_value('rst', array_keys(refund_statuses())),
    'from'          => $period['from'],
    'to'            => $period['to'],
];

$overview = returns_overview();

$returnTotal = sales_return_count($filters);
$returnPager = paginate($returnTotal, 12);
$returnRows  = sales_return_list($filters, $returnPager['perPage'], $returnPager['offset']);

$refundTotal = sales_refund_count($refundFilters);
$refundPager = paginate($refundTotal, 12);
$refundRows  = sales_refund_list($refundFilters, $refundPager['perPage'], $refundPager['offset']);

// Detail retur
$viewId = (int) input('view', '0');
$view   = $viewId > 0 ? sales_return_find($viewId) : null;
$viewItems = $view ? sales_return_items($viewId) : [];
$viewInspections = [];
foreach ($viewItems as $item) {
    $viewInspections[(int) $item['id']] = sales_return_inspections((int) $item['id']);
}
$viewBatches = [];
foreach ($viewItems as $item) {
    $viewBatches[(int) $item['id']] = return_item_batches((int) $item['order_item_id']);
}

// Detail refund
$refundViewId = (int) input('rview', '0');
$refundView = $refundViewId > 0 ? sales_refund_find($refundViewId) : null;

// Form retur baru (dari pesanan tertentu)
$formOrderId = (int) input('order', '0');
$formOrder = $formOrderId > 0 ? sales_order_find($formOrderId) : null;
$formLines = $formOrder ? return_order_lines($formOrderId) : [];
$showReturnForm = $formOrder !== null && $canCreate;

// Data pesanan untuk panel konteks (dipakai retur & refund)
$contextOrder = null;
if ($view) {
    $contextOrder = sales_order_find((int) $view['order_id']);
} elseif ($refundView) {
    $contextOrder = sales_order_find((int) $refundView['order_id']);
} elseif ($formOrder) {
    $contextOrder = $formOrder;
}
$contextLines = $contextOrder ? return_order_lines((int) $contextOrder['id']) : [];
$contextLimits = $contextOrder ? refund_limits((int) $contextOrder['id']) : null;
$contextProfit = $contextOrder ? sales_order_profit_with_returns($contextOrder) : null;
$contextRefunds = $contextOrder ? sales_refunds_for_order((int) $contextOrder['id']) : [];

$orderOptions = $canCreate ? return_order_options() : [];

$pageTitle    = 'Retur & Refund';
$pageSubtitle = 'Penjualan & Marketplace';
layout_app_start($pageTitle, $pageSubtitle);
?>
<div class="page-intro">
    <span class="section-label">Penjualan &amp; Marketplace</span>
    <h1>Retur &amp; Refund</h1>
    <p>Retur adalah pergerakan <strong>barang</strong>; refund adalah pergerakan <strong>uang</strong>.
        Keduanya dokumen terpisah. Stok bertambah <strong>hanya</strong> dari barang yang
        diperiksa <strong>Bagus</strong> — memakai batch asal penjualan dan HPP snapshot aslinya.
        Barang cacat/ditolak tidak menambah stok dan tidak membalik HPP.</p>
</div>

<div class="kpi-grid">
    <?php
    stat_card('Dokumen retur', (string) $overview['returns'],
        $overview['returns_running'] . ' berjalan', 'brand', 'box');
    stat_card('Barang bagus kembali', (string) $overview['qty_good'] . ' pcs',
        'cacat ' . $overview['qty_defective'] . ' · ditolak ' . $overview['qty_rejected'], 'ok', 'check');
    stat_card('Refund selesai', fmt_minor($overview['refund_completed_minor']),
        'mengurangi pendapatan', 'warn', 'wallet');
    stat_card('Refund menunggu', fmt_minor($overview['refund_pending_minor']),
        'belum mengurangi pendapatan', 'info', 'clock');
    ?>
</div>

<div class="tabs">
    <a class="tabs__link <?= $tab === 'returns' ? 'is-active' : '' ?>"
       href="<?= e(url('sales.returns', ['tab' => 'returns'])) ?>">Retur barang</a>
    <a class="tabs__link <?= $tab === 'refunds' ? 'is-active' : '' ?>"
       href="<?= e(url('sales.returns', ['tab' => 'refunds'])) ?>">Refund uang</a>
</div>

<?php if ($tab === 'refunds'): ?>
    <!-- ============================ REFUND ============================ -->
    <div class="grid grid--sidebar">
        <section class="panel">
            <div class="panel__head">
                <div>
                    <div class="panel__title">Daftar refund</div>
                    <div class="panel__sub"><?= $refundTotal ?> dokumen · hanya SELESAI yang mengurangi pendapatan</div>
                </div>
            </div>
            <div class="panel__body panel__body--tight" style="border-bottom:1px solid var(--border);">
                <?php render_filters('sales.returns', [
                    ['key' => 'q', 'label' => 'Cari', 'placeholder' => 'Nomor refund / pesanan / pembeli'],
                    ['key' => 'rst', 'label' => 'Status', 'type' => 'select', 'empty' => 'Semua status',
                        'options' => array_map(fn($s) => $s['label'], refund_statuses())],
                    ['key' => 'from', 'label' => 'Dari', 'type' => 'date'],
                    ['key' => 'to', 'label' => 'Sampai', 'type' => 'date'],
                ], [
                    'q' => $refundFilters['q'], 'rst' => $refundFilters['refund_status'],
                    'from' => $period['from'], 'to' => $period['to'],
                ], ['tab' => 'refunds']); ?>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr><th>Nomor</th><th>Tanggal</th><th>Pesanan</th>
                            <th class="cell-actions">Nominal</th><th>Metode</th>
                            <th>Status</th><th class="cell-actions"></th></tr>
                    </thead>
                    <tbody>
                    <?php if (!$refundRows): ?>
                        <?php render_empty_row(7, 'Belum ada refund',
                            $canCreate ? 'Buat refund dari panel di samping.' : 'Belum ada dokumen refund.'); ?>
                    <?php endif; ?>
                    <?php foreach ($refundRows as $row): ?>
                        <tr>
                            <td><code><?= e((string) $row['number']) ?></code>
                                <?php if ($row['return_number'] !== null): ?>
                                    <div class="small muted">retur <?= e((string) $row['return_number']) ?></div>
                                <?php else: ?>
                                    <div class="small muted">tanpa retur</div>
                                <?php endif; ?></td>
                            <td class="small"><?= e(fmt_date((string) $row['refund_date'])) ?></td>
                            <td class="small"><code><?= e((string) $row['order_number']) ?></code>
                                <div class="muted"><?= e((string) ($row['customer_name'] ?? '—')) ?></div></td>
                            <td class="cell-actions"><?= e(fmt_minor((int) $row['amount_minor'])) ?></td>
                            <td class="small"><?= e(refund_method_label((string) $row['method'])) ?></td>
                            <td><?= refund_status_badge((string) $row['status']) ?></td>
                            <td class="cell-actions">
                                <a class="btn btn--ghost btn--sm"
                                   href="<?= e(url('sales.returns', ['tab' => 'refunds', 'rview' => $row['id']])) ?>">Buka</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php render_pagination('sales.returns', $refundPager['page'], $refundPager['pages'], $refundTotal,
                array_filter(['tab' => 'refunds', 'q' => $refundFilters['q'] ?: null,
                    'rst' => $refundFilters['refund_status'] ?: null,
                    'from' => $period['from'] ?: null, 'to' => $period['to'] ?: null])); ?>
        </section>

        <div class="stack">
            <?php if ($refundView): ?>
                <section class="panel">
                    <div class="panel__head">
                        <div>
                            <div class="panel__title">Refund <?= e((string) $refundView['number']) ?></div>
                            <div class="panel__sub">
                                <?= e(fmt_date((string) $refundView['refund_date'])) ?> ·
                                <?= e((string) ($refundView['order_number'] ?? '')) ?> ·
                                <?= refund_status_badge((string) $refundView['status']) ?>
                            </div>
                        </div>
                        <div class="panel__actions">
                            <a class="btn btn--ghost btn--sm"
                               href="<?= e(url('sales.returns', ['tab' => 'refunds'])) ?>">Tutup</a>
                        </div>
                    </div>
                    <div class="panel__body stack stack--sm">
                        <div class="metrics">
                            <?php
                            metric('Nominal', fmt_minor((int) $refundView['amount_minor']));
                            metric('Metode', refund_method_label((string) $refundView['method']));
                            metric('Terkait retur', (string) ($refundView['return_number'] ?? 'tanpa retur'));
                            metric('Selesai', $refundView['completed_at'] ? fmt_datetime((string) $refundView['completed_at']) : '—');
                            ?>
                        </div>
                        <?php if ($refundView['status'] === 'PENDING'): ?>
                            <div class="alert alert--warning"><?= icon('info', 16) ?>
                                <div>Refund ini masih <strong>MENUNGGU</strong>; pendapatan belum dikurangi
                                    sampai diselesaikan.</div></div>
                        <?php endif; ?>

                        <?php if ($refundView['status'] === 'PENDING' && $canEdit): ?>
                            <div class="row row--wrap">
                                <form method="post" action="<?= e(url('sales.returns', ['tab' => 'refunds', 'rview' => $refundView['id']])) ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="refund_complete">
                                    <input type="hidden" name="refund_id" value="<?= (int) $refundView['id'] ?>">
                                    <button class="btn btn--primary btn--sm" type="submit"
                                            data-confirm="Selesaikan refund ini? Setelah selesai, pendapatan berkurang dan tidak bisa diubah.">
                                        <?= icon('check', 15) ?> Selesaikan refund
                                    </button>
                                </form>
                            </div>
                            <form method="post" action="<?= e(url('sales.returns', ['tab' => 'refunds', 'rview' => $refundView['id']])) ?>"
                                  class="stack stack--sm">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="refund_cancel">
                                <input type="hidden" name="refund_id" value="<?= (int) $refundView['id'] ?>">
                                <div class="field">
                                    <label for="rc-reason">Batalkan refund — alasan wajib</label>
                                    <input class="input" type="text" id="rc-reason" name="cancel_reason"
                                           maxlength="200" required>
                                </div>
                                <button class="btn btn--ghost btn--sm" type="submit">Batalkan refund</button>
                            </form>
                        <?php endif; ?>

                        <?php if (!empty($refundView['note'])): ?>
                            <div class="auth-note"><?= icon('info', 16) ?><div><?= e((string) $refundView['note']) ?></div></div>
                        <?php endif; ?>
                        <p class="small muted">Pembayaran kas keluar dicatat modul Keuangan (S9) melalui
                            tautan <code>finance_tx_id</code> — tidak ada transaksi kas di tahap ini.</p>
                    </div>
                </section>
            <?php endif; ?>

            <?php if ($canCreate && $orderOptions): ?>
                <section class="panel">
                    <div class="panel__head">
                        <div>
                            <div class="panel__title">Buat refund</div>
                            <div class="panel__sub">Nomor otomatis <?= e(refund_number_preview()) ?></div>
                        </div>
                    </div>
                    <div class="panel__body">
                        <form method="post" action="<?= e(url('sales.returns', ['tab' => 'refunds'])) ?>"
                              class="stack" novalidate data-refund-form
                              data-refund-url="<?= e(url('sales.returns', ['tab' => 'refunds', 'limits_for' => '__ID__'])) ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="refund_create">
                            <input type="hidden" name="submit_token" value="<?= e(bin2hex(random_bytes(16))) ?>">

                            <div class="field">
                                <label for="rf-order">Pesanan <span class="text-danger">*</span></label>
                                <select class="select" id="rf-order" name="order_id" required data-refund-order>
                                    <option value="">— pilih pesanan —</option>
                                    <?php foreach ($orderOptions as $id => $label): ?>
                                        <option value="<?= (int) $id ?>"
                                            <?= $refundView && (int) $refundView['order_id'] === (int) $id ? 'selected' : '' ?>>
                                            <?= e($label) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div data-refund-limits>
                                <p class="small muted">Pilih pesanan untuk melihat batas refund
                                    (pembayaran diterima − refund sebelumnya).</p>
                            </div>

                            <div class="form-grid">
                                <div class="field">
                                    <label for="rf-amount">Nominal refund (Rp) <span class="text-danger">*</span></label>
                                    <input class="input" type="text" id="rf-amount" name="amount" required
                                           inputmode="numeric" placeholder="0">
                                </div>
                                <div class="field">
                                    <label for="rf-date">Tanggal refund <span class="text-danger">*</span></label>
                                    <input class="input" type="date" id="rf-date" name="refund_date" required
                                           value="<?= e(hpp_today()) ?>">
                                </div>
                                <div class="field">
                                    <label for="rf-method">Metode</label>
                                    <select class="select" id="rf-method" name="method">
                                        <?php foreach (refund_methods() as $code => $label): ?>
                                            <option value="<?= e($code) ?>"><?= e($label) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="field">
                                    <label for="rf-status">Status awal</label>
                                    <select class="select" id="rf-status" name="status">
                                        <option value="PENDING">Menunggu (belum mengurangi pendapatan)</option>
                                        <option value="COMPLETED">Selesai (langsung mengurangi pendapatan)</option>
                                    </select>
                                </div>
                            </div>

                            <div class="field">
                                <label for="rf-return">Terkait retur (opsional)</label>
                                <select class="select" id="rf-return" name="return_ref" data-refund-returns>
                                    <option value="0">Tanpa retur (kompensasi)</option>
                                </select>
                                <span class="hint">Refund tanpa barang kembali diperbolehkan.</span>
                            </div>

                            <div class="field">
                                <label for="rf-reason">Alasan / catatan</label>
                                <input class="input" type="text" id="rf-reason" name="reason" maxlength="200"
                                       placeholder="mis. kompensasi keterlambatan">
                            </div>

                            <button class="btn btn--primary" type="submit">
                                <?= icon('plus', 15) ?> Buat refund
                            </button>
                        </form>
                    </div>
                </section>
            <?php endif; ?>
        </div>
    </div>

<?php else: ?>
    <!-- ============================ RETUR ============================= -->
    <div class="grid grid--sidebar">
        <section class="panel">
            <div class="panel__head">
                <div>
                    <div class="panel__title">Daftar retur</div>
                    <div class="panel__sub"><?= $returnTotal ?> dokumen</div>
                </div>
            </div>
            <div class="panel__body panel__body--tight" style="border-bottom:1px solid var(--border);">
                <?php render_filters('sales.returns', [
                    ['key' => 'q', 'label' => 'Cari', 'placeholder' => 'Nomor retur / pesanan / pembeli'],
                    ['key' => 'st', 'label' => 'Status', 'type' => 'select', 'empty' => 'Semua status',
                        'options' => array_map(fn($s) => $s['label'], return_statuses())],
                    ['key' => 'from', 'label' => 'Dari', 'type' => 'date'],
                    ['key' => 'to', 'label' => 'Sampai', 'type' => 'date'],
                ], [
                    'q' => $filters['q'], 'st' => $filters['status'],
                    'from' => $period['from'], 'to' => $period['to'],
                ], ['tab' => 'returns']); ?>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr><th>Nomor</th><th>Tanggal</th><th>Pesanan</th>
                            <th class="cell-actions">Diminta</th>
                            <th class="cell-actions">B / C / T</th>
                            <th>Status</th><th class="cell-actions"></th></tr>
                    </thead>
                    <tbody>
                    <?php if (!$returnRows): ?>
                        <?php render_empty_row(7, 'Belum ada retur',
                            $canCreate && $orderOptions ? 'Buat retur dari panel di samping.' : 'Belum ada dokumen retur.'); ?>
                    <?php endif; ?>
                    <?php foreach ($returnRows as $row): ?>
                        <tr>
                            <td><code><?= e((string) $row['number']) ?></code></td>
                            <td class="small"><?= e(fmt_date((string) $row['return_date'])) ?></td>
                            <td class="small"><code><?= e((string) $row['order_number']) ?></code>
                                <div class="muted"><?= e((string) ($row['customer_name'] ?? '—')) ?></div></td>
                            <td class="cell-actions small"><?= (int) $row['qty_requested'] ?> pcs</td>
                            <td class="cell-actions small">
                                <?= (int) $row['qty_good'] ?> / <?= (int) $row['qty_defective'] ?> /
                                <?= (int) $row['qty_rejected'] ?>
                            </td>
                            <td><?= return_status_badge((string) $row['status']) ?></td>
                            <td class="cell-actions">
                                <a class="btn btn--ghost btn--sm"
                                   href="<?= e(url('sales.returns', ['tab' => 'returns', 'view' => $row['id']])) ?>">Buka</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php render_pagination('sales.returns', $returnPager['page'], $returnPager['pages'], $returnTotal,
                array_filter(['tab' => 'returns', 'q' => $filters['q'] ?: null,
                    'st' => $filters['status'] ?: null,
                    'from' => $period['from'] ?: null, 'to' => $period['to'] ?: null])); ?>
        </section>

        <div class="stack">
            <?php if ($showReturnForm): ?>
                <section class="panel">
                    <div class="panel__head">
                        <div>
                            <div class="panel__title">Buat retur</div>
                            <div class="panel__sub">Pesanan <?= e((string) $formOrder['number']) ?> ·
                                nomor <?= e(return_number_preview()) ?></div>
                        </div>
                        <div class="panel__actions">
                            <a class="btn btn--ghost btn--sm" href="<?= e(url('sales.returns')) ?>">Batal</a>
                        </div>
                    </div>
                    <div class="panel__body">
                        <form method="post" action="<?= e(url('sales.returns', ['tab' => 'returns'])) ?>"
                              class="stack" novalidate>
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="return_create">
                            <input type="hidden" name="order_id" value="<?= (int) $formOrder['id'] ?>">
                            <input type="hidden" name="submit_token" value="<?= e(bin2hex(random_bytes(16))) ?>">

                            <div class="form-grid">
                                <div class="field">
                                    <label for="rt-date">Tanggal retur <span class="text-danger">*</span></label>
                                    <input class="input" type="date" id="rt-date" name="return_date" required
                                           value="<?= e(hpp_today()) ?>">
                                </div>
                                <div class="field">
                                    <label for="rt-reason">Alasan (opsional)</label>
                                    <input class="input" type="text" id="rt-reason" name="reason" maxlength="200"
                                           placeholder="mis. ukuran tidak sesuai">
                                </div>
                            </div>

                            <div class="section-label">Barang yang diretur</div>
                            <div class="table-wrap">
                                <table class="table table--compact">
                                    <thead>
                                        <tr><th>Produk</th><th>SKU</th><th>Warna / Ukuran</th>
                                            <th class="cell-actions">Dibeli</th>
                                            <th class="cell-actions">Sudah retur</th>
                                            <th class="cell-actions">Bisa retur</th>
                                            <th class="cell-actions">Jumlah retur</th></tr>
                                    </thead>
                                    <tbody>
                                    <?php foreach ($formLines as $line): ?>
                                        <tr>
                                            <td class="small"><strong><?= e((string) $line['product_name']) ?></strong></td>
                                            <td><code><?= e((string) $line['sku_code']) ?></code></td>
                                            <td class="small"><?= e($line['color'] !== '' ? (string) $line['color'] : '—') ?>
                                                / <?= e($line['size'] !== '' ? (string) $line['size'] : '—') ?></td>
                                            <td class="cell-actions small"><?= (int) $line['qty'] ?></td>
                                            <td class="cell-actions small"><?= (int) $line['qty_returned'] ?></td>
                                            <td class="cell-actions small"><strong><?= (int) $line['qty_available'] ?></strong></td>
                                            <td class="cell-actions">
                                                <input class="input" type="number" min="0" step="1"
                                                       max="<?= (int) $line['qty_available'] ?>"
                                                       inputmode="numeric" style="width:86px;text-align:right"
                                                       name="items[<?= (int) $line['order_item_id'] ?>]"
                                                       value="0"
                                                       aria-label="Qty retur <?= e((string) $line['sku_code']) ?>"
                                                       <?= (int) $line['qty_available'] === 0 ? 'disabled' : '' ?>>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>

                            <div class="field">
                                <label for="rt-note">Catatan (opsional)</label>
                                <input class="input" type="text" id="rt-note" name="note" maxlength="500">
                            </div>

                            <button class="btn btn--primary" type="submit">
                                <?= icon('plus', 15) ?> Buat retur (DIMINTA)
                            </button>
                            <p class="small muted">Barang belum masuk stok. Stok hanya bertambah setelah
                                diterima dan diperiksa dengan kondisi Bagus.</p>
                        </form>
                    </div>
                </section>
            <?php elseif ($canCreate && !$orderOptions): ?>
                <div class="alert alert--info"><?= icon('info', 16) ?>
                    <div>Belum ada pesanan yang sudah diserahkan. Retur hanya bisa dibuat untuk
                        pesanan yang barangnya sudah dikirim.</div></div>
            <?php endif; ?>

            <?php if (!$showReturnForm && $canCreate && $orderOptions): ?>
                <section class="panel">
                    <div class="panel__head">
                        <div>
                            <div class="panel__title">Mulai retur</div>
                            <div class="panel__sub">Pilih pesanan yang sudah diserahkan</div>
                        </div>
                    </div>
                    <div class="panel__body">
                        <form method="get" action="index.php" class="stack stack--sm">
                            <input type="hidden" name="r" value="sales.returns">
                            <input type="hidden" name="tab" value="returns">
                            <div class="field">
                                <label for="rt-order">Pesanan</label>
                                <select class="select" id="rt-order" name="order" required>
                                    <option value="">— pilih pesanan —</option>
                                    <?php foreach ($orderOptions as $id => $label): ?>
                                        <option value="<?= (int) $id ?>"><?= e($label) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <button class="btn btn--ghost" type="submit">
                                <?= icon('search', 15) ?> Buka form retur
                            </button>
                        </form>
                    </div>
                </section>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($view): ?>
        <?php
        $isRequested = $view['status'] === 'REQUESTED';
        $nextStatuses = return_transitions()[(string) $view['status']] ?? [];
        $alreadyInspected = $view['stock_posted_at'] !== null;
        ?>
        <section class="panel" style="margin-top:18px;">
            <div class="panel__head">
                <div>
                    <div class="panel__title">Retur <?= e((string) $view['number']) ?></div>
                    <div class="panel__sub">
                        <?= e(fmt_date((string) $view['return_date'])) ?> ·
                        pesanan <code><?= e((string) $view['order_number']) ?></code> ·
                        <?= return_status_badge((string) $view['status']) ?>
                    </div>
                </div>
                <div class="panel__actions">
                    <?php foreach ($nextStatuses as $to): ?>
                        <?php if (in_array($to, ['INSPECTED'], true)) { continue; } ?>
                        <form method="post"
                              action="<?= e(url('sales.returns', ['tab' => 'returns', 'view' => $view['id']])) ?>"
                              class="inline-form">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="return_status">
                            <input type="hidden" name="return_id" value="<?= (int) $view['id'] ?>">
                            <input type="hidden" name="to" value="<?= e($to) ?>">
                            <button class="btn btn--ghost btn--sm" type="submit"><?= e(return_status_label($to)) ?></button>
                        </form>
                    <?php endforeach; ?>
                    <?php if ($view['status'] === 'INSPECTED' && $canEdit): ?>
                        <form method="post"
                              action="<?= e(url('sales.returns', ['tab' => 'returns', 'view' => $view['id']])) ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="return_complete">
                            <input type="hidden" name="return_id" value="<?= (int) $view['id'] ?>">
                            <button class="btn btn--primary btn--sm" type="submit"
                                    data-confirm="Selesaikan retur ini?">
                                <?= icon('check', 15) ?> Selesaikan retur
                            </button>
                        </form>
                    <?php endif; ?>
                    <?php if ($isRequested && $canDelete): ?>
                        <?php trash_delete_form('sales.returns', ['tab' => 'returns', 'view' => (int) $view['id']],
                            ['action' => 'return_delete', 'return_id' => (int) $view['id']],
                            'Hapus retur ini? Data akan masuk Sampah Data dan bisa dipulihkan.',
                            'Hapus',
                            'Retur DIMINTA dipindahkan ke Sampah Data (stok belum tersentuh). '
                            . 'Bisa dipulihkan ' . TRASH_RETENTION_DAYS . ' hari.'); ?>
                    <?php endif; ?>
                    <a class="btn btn--ghost btn--sm" href="<?= e(url('sales.returns', ['tab' => 'returns'])) ?>">Tutup</a>
                </div>
            </div>
            <div class="panel__body stack">
                <div class="metrics">
                    <?php
                    metric('Status', return_status_label((string) $view['status']));
                    metric('Alasan', (string) ($view['reason'] ?: '—'));
                    metric('Diterima', $view['received_at'] ? fmt_datetime((string) $view['received_at']) : '—');
                    metric('Stok diposting', $alreadyInspected
                        ? fmt_datetime((string) $view['stock_posted_at']) : 'belum');
                    ?>
                </div>

                <?php if ($alreadyInspected): ?>
                    <div class="alert alert--success"><?= icon('check', 16) ?>
                        <div>Pemeriksaan sudah diposting: barang <strong>Bagus</strong> sudah masuk stok
                            pada batch asal, dan HPP dibalik sesuai snapshot penjualan. Tidak bisa diulang.</div></div>
                <?php elseif ($view['status'] === 'RECEIVED'): ?>
                    <div class="alert alert--info"><?= icon('info', 16) ?>
                        <div>Barang sudah diterima tetapi <strong>belum masuk stok</strong>.
                            Isi hasil pemeriksaan di bawah.</div></div>
                <?php endif; ?>

                <div class="section-label">Barang diretur</div>
                <div class="table-wrap">
                    <table class="table table--compact">
                        <thead>
                            <tr><th>Produk</th><th>SKU</th><th>Warna / Ukuran</th>
                                <th class="cell-actions">Diminta</th>
                                <th class="cell-actions">Diterima</th>
                                <th class="cell-actions">Bagus</th>
                                <th class="cell-actions">Cacat</th>
                                <th class="cell-actions">Ditolak</th></tr>
                        </thead>
                        <tbody>
                        <?php foreach ($viewItems as $item): ?>
                            <tr>
                                <td class="small"><strong><?= e((string) $item['product_name']) ?></strong></td>
                                <td><code><?= e((string) $item['sku_code']) ?></code></td>
                                <td class="small"><?= e($item['color'] !== '' ? (string) $item['color'] : '—') ?>
                                    / <?= e($item['size'] !== '' ? (string) $item['size'] : '—') ?></td>
                                <td class="cell-actions"><?= (int) $item['qty_requested'] ?></td>
                                <td class="cell-actions"><?= $item['qty_received'] !== null ? (int) $item['qty_received'] : '—' ?></td>
                                <td class="cell-actions"><?= (int) $item['qty_good'] ?></td>
                                <td class="cell-actions"><?= (int) $item['qty_defective'] ?></td>
                                <td class="cell-actions"><?= (int) $item['qty_rejected'] ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <?php if ($view['status'] === 'IN_TRANSIT' && $canEdit && !$alreadyInspected): ?>
                    <div class="divider"></div>
                    <form method="post" action="<?= e(url('sales.returns', ['tab' => 'returns', 'view' => $view['id']])) ?>"
                          class="stack">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="return_receive">
                        <input type="hidden" name="return_id" value="<?= (int) $view['id'] ?>">
                        <div class="section-label">Terima barang (kuantitas aktual)</div>
                        <div class="table-wrap">
                            <table class="table table--compact">
                                <thead><tr><th>SKU</th><th class="cell-actions">Diminta</th>
                                    <th class="cell-actions">Diterima</th></tr></thead>
                                <tbody>
                                <?php foreach ($viewItems as $item): ?>
                                    <tr>
                                        <td><code><?= e((string) $item['sku_code']) ?></code></td>
                                        <td class="cell-actions small"><?= (int) $item['qty_requested'] ?></td>
                                        <td class="cell-actions">
                                            <input class="input" type="number" min="0" step="1" inputmode="numeric"
                                                   style="width:86px;text-align:right"
                                                   name="received[<?= (int) $item['id'] ?>]"
                                                   value="<?= (int) $item['qty_requested'] ?>"
                                                   max="<?= (int) $item['qty_requested'] ?>">
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <button class="btn btn--primary" type="submit">
                            <?= icon('check', 15) ?> Simpan penerimaan
                        </button>
                        <p class="small muted">Stok belum bertambah — lanjutkan pemeriksaan kondisi.</p>
                    </form>
                <?php endif; ?>

                <?php if ($view['status'] === 'RECEIVED' && $canEdit && !$alreadyInspected): ?>
                    <div class="divider"></div>
                    <form method="post" action="<?= e(url('sales.returns', ['tab' => 'returns', 'view' => $view['id']])) ?>"
                          class="stack">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="return_inspect">
                        <input type="hidden" name="return_id" value="<?= (int) $view['id'] ?>">
                        <div class="section-label">Pemeriksaan kondisi (jumlah harus sama dengan diterima)</div>
                        <div class="table-wrap">
                            <table class="table table--compact">
                                <thead><tr><th>SKU</th><th class="cell-actions">Diterima</th>
                                    <th class="cell-actions">Bagus</th><th class="cell-actions">Cacat</th>
                                    <th class="cell-actions">Ditolak</th></tr></thead>
                                <tbody>
                                <?php foreach ($viewItems as $item): ?>
                                    <?php $received = (int) ($item['qty_received'] ?? 0); ?>
                                    <tr>
                                        <td><code><?= e((string) $item['sku_code']) ?></code></td>
                                        <td class="cell-actions small"><?= $received ?></td>
                                        <td class="cell-actions">
                                            <input class="input" type="number" min="0" step="1" inputmode="numeric"
                                                   style="width:78px;text-align:right"
                                                   name="inspect[<?= (int) $item['id'] ?>][good]"
                                                   value="<?= $received ?>" max="<?= $received ?>">
                                        </td>
                                        <td class="cell-actions">
                                            <input class="input" type="number" min="0" step="1" inputmode="numeric"
                                                   style="width:78px;text-align:right"
                                                   name="inspect[<?= (int) $item['id'] ?>][defective]"
                                                   value="0" max="<?= $received ?>">
                                        </td>
                                        <td class="cell-actions">
                                            <input class="input" type="number" min="0" step="1" inputmode="numeric"
                                                   style="width:78px;text-align:right"
                                                   name="inspect[<?= (int) $item['id'] ?>][rejected]"
                                                   value="0" max="<?= $received ?>">
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <p class="small muted">Hanya <strong>Bagus</strong> yang masuk stok jual dan membalik HPP.
                            Cacat &amp; ditolak tetap tercatat tetapi tidak menambah stok.</p>
                        <button class="btn btn--primary" type="submit"
                                data-confirm="Simpan hasil pemeriksaan? Stok Bagus langsung masuk dan HPP dibalik. Tidak bisa diulang.">
                            <?= icon('check', 15) ?> Simpan pemeriksaan &amp; posting stok
                        </button>
                    </form>
                <?php endif; ?>

                <?php if ($alreadyInspected): ?>
                    <div class="divider"></div>
                    <div class="section-label">Rincian batch asal &amp; HPP yang dibalik</div>
                    <div class="table-wrap">
                        <table class="table table--compact">
                            <thead><tr><th>SKU</th><th>Batch</th><th>Kondisi</th>
                                <th class="cell-actions">Qty</th><th class="cell-actions">HPP/pcs</th>
                                <th class="cell-actions">HPP dibalik</th><th>Sumber HPP</th></tr></thead>
                            <tbody>
                            <?php foreach ($viewItems as $item): ?>
                                <?php foreach (($viewInspections[(int) $item['id']] ?? []) as $ins): ?>
                                    <tr>
                                        <td><code><?= e((string) $item['sku_code']) ?></code></td>
                                        <td><code><?= e((string) $ins['batch_code']) ?></code></td>
                                        <td><?= return_condition_badge((string) $ins['condition_code']) ?></td>
                                        <td class="cell-actions"><?= (int) $ins['qty'] ?></td>
                                        <td class="small cell-actions">
                                            <?= (int) $ins['hpp_available'] === 1
                                                ? e(fmt_minor((int) $ins['hpp_unit_minor'])) : '—' ?></td>
                                        <td class="small cell-actions">
                                            <?= (int) $ins['hpp_available'] === 1 && $ins['condition_code'] === 'GOOD'
                                                ? e(fmt_minor((int) $ins['hpp_total_minor']))
                                                : ((string) $ins['condition_code'] === 'GOOD' ? 'Belum tersedia' : 'tidak dibalik') ?>
                                        </td>
                                        <td class="small muted">
                                            <?= $ins['hpp_entry_id'] !== null ? '#' . (int) $ins['hpp_entry_id'] : '—' ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <p class="small muted">HPP yang dibalik memakai <strong>snapshot HPP penjualan asli</strong>
                        per batch — bukan HPP saat ini.</p>
                <?php endif; ?>

                <?php if (!empty($view['note'])): ?>
                    <div class="auth-note"><?= icon('info', 16) ?><div><?= e((string) $view['note']) ?></div></div>
                <?php endif; ?>
            </div>
        </section>
    <?php endif; ?>
<?php endif; ?>

<?php if ($contextOrder): ?>
    <section class="panel" style="margin-top:18px;">
        <div class="panel__head">
            <div>
                <div class="panel__title">Konteks pesanan <?= e((string) $contextOrder['number']) ?></div>
                <div class="panel__sub">Kuota retur, batas refund, dan dampak pendapatan</div>
            </div>
            <div class="panel__actions">
                <a class="btn btn--ghost btn--sm"
                   href="<?= e(url('sales.offline', ['view' => $contextOrder['id']])) ?>">Lihat pesanan</a>
            </div>
        </div>
        <div class="panel__body stack">
            <div class="metrics">
                <?php
                metric('Dibayar pembeli', fmt_minor((int) $contextLimits['received_minor']));
                metric('Refund selesai', fmt_minor((int) $contextLimits['completed_minor']),
                    'mengurangi pendapatan');
                metric('Refund menunggu', fmt_minor((int) $contextLimits['pending_minor']),
                    'belum mengurangi');
                metric('Sisa batas refund', fmt_minor((int) $contextLimits['remaining_minor']));
                ?>
            </div>

            <div class="table-wrap">
                <table class="table table--compact">
                    <thead><tr><th>SKU</th><th class="cell-actions">Dibeli</th>
                        <th class="cell-actions">Sudah retur</th><th class="cell-actions">Bisa retur</th></tr></thead>
                    <tbody>
                    <?php foreach ($contextLines as $line): ?>
                        <tr>
                            <td><code><?= e((string) $line['sku_code']) ?></code>
                                <div class="small muted"><?= e((string) $line['product_name']) ?></div></td>
                            <td class="cell-actions"><?= (int) $line['qty'] ?></td>
                            <td class="cell-actions"><?= (int) $line['qty_returned'] ?></td>
                            <td class="cell-actions"><strong><?= (int) $line['qty_available'] ?></strong></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="divider"></div>
            <div class="metrics">
                <?php
                metric('Pendapatan kotor', fmt_minor((int) $contextProfit['revenue_gross_minor']),
                    'subtotal − diskon');
                metric('Dikurangi refund', '−' . fmt_minor((int) $contextProfit['refund_completed_minor']),
                    'hanya yang SELESAI');
                metric('Pendapatan net', fmt_minor((int) $contextProfit['revenue_net_minor']));
                metric('HPP dibalik', fmt_minor((int) $contextProfit['hpp_reversed_minor']),
                    'hanya barang BAGUS');
                metric('Laba kotor', $contextProfit['gross_profit_minor'] === null
                    ? 'Belum final' : fmt_minor((int) $contextProfit['gross_profit_minor']),
                    $contextProfit['final'] ? 'final' : (string) $contextProfit['reason']);
                ?>
            </div>
            <?php if (!$contextProfit['final']): ?>
                <div class="alert alert--warning"><?= icon('warn', 16) ?>
                    <div>Laba kotor <strong>belum final</strong>: <?= e((string) $contextProfit['reason']) ?>.</div></div>
            <?php endif; ?>

            <?php if ($contextRefunds): ?>
                <div class="section-label">Riwayat refund pesanan ini</div>
                <div class="table-wrap">
                    <table class="table table--compact">
                        <thead><tr><th>Nomor</th><th>Tanggal</th><th class="cell-actions">Nominal</th>
                            <th>Status</th><th>Terkait retur</th></tr></thead>
                        <tbody>
                        <?php foreach ($contextRefunds as $rf): ?>
                            <tr>
                                <td><code><?= e((string) $rf['number']) ?></code></td>
                                <td class="small"><?= e(fmt_date((string) $rf['refund_date'])) ?></td>
                                <td class="cell-actions"><?= e(fmt_minor((int) $rf['amount_minor'])) ?></td>
                                <td><?= refund_status_badge((string) $rf['status']) ?></td>
                                <td class="small"><?= e((string) ($rf['return_number'] ?? '—')) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>
<?php
layout_app_end();

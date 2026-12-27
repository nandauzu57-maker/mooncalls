<?php
/**
 * Penjualan Offline (S7) — daftar, form, detail, pembayaran, kategori.
 *
 * Satu tabel penjualan untuk semua channel (marketplace memakai tabel yang sama di S11).
 * Stok hanya keluar saat status DISERAHKAN (lihat pages/sales/fulfillment.php).
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

$canCreate = can('sales.offline', 'CREATE');
$canEdit   = can('sales.offline', 'EDIT');
$canDelete = can('sales.offline', 'DELETE');
$canPay    = can('sales.offline', 'EDIT');

$backTo = static function (array $params = []): never {
    redirect_to('sales.offline', $params);
};

// --- POST ----------------------------------------------------------------
if (is_post()) {
    csrf_guard();
    $action = (string) input('action', '');
    $orderId = (int) input('order_id', '0');
    $keep = $orderId > 0 ? ['view' => $orderId] : [];

    try {
        if ($action === 'create' || $action === 'update') {
            require_permission('sales.offline', $action === 'create' ? 'CREATE' : 'EDIT');

            $payload = [
                'offline_category_id' => input_int('offline_category_id'),
                'order_date'          => input('order_date', ''),
                'due_date'            => input('due_date', ''),
                'customer_name'       => input('customer_name', ''),
                'customer_phone'      => input('customer_phone', ''),
                'discount'            => input('discount', ''),
                'shipping'            => input('shipping', ''),
                'other'               => input('other', ''),
                'note'                => input('note', ''),
                'items'               => $_POST['items'] ?? [],
            ];

            if ($action === 'create') {
                $result = sales_create_order($payload, (string) input('submit_token', ''));
                flash('success', 'Pesanan ' . $result['number'] . ' dibuat (DRAF). Stok belum berkurang — '
                    . 'stok keluar saat barang diserahkan.');
                $backTo(['view' => $result['id']]);
            }

            sales_update_order($orderId, $payload);
            flash('success', 'Draf pesanan diperbarui.');
            $backTo($keep);
        }

        if ($action === 'mkt_correct') {
            require_permission('sales.offline', 'EDIT');
            if (!marketplace_correction_can_write()) {
                throw new SalesException('Koreksi data marketplace hanya untuk OWNER/ADMIN.');
            }

            $itemId = (int) input('item_id', '0');
            $field  = strtoupper((string) input('field', ''));
            $reason = (string) input('reason', '');

            // Pratinjau: hitung saja, JANGAN tulis.
            if ((string) input('mkt_preview', '') === '1') {
                $changes = $field === 'QTY'
                    ? ['qty' => (int) input('qty', '0')]
                    : ['sku_id' => (int) input('sku_id', '0')];
                $pv = marketplace_correction_preview($orderId, $itemId, $field, $changes);
                $msg = 'Pratinjau: ' . ($pv['guard']['result'] ?? '—')
                    . ' · total ' . fmt_minor((int) ($pv['impact']['totals']['after']['total_minor'] ?? 0));
                flash(($pv['ok'] ?? false) ? 'info' : 'error', $msg);
                $backTo($keep);
            }

            $changes = $field === 'QTY'
                ? ['qty' => (int) input('qty', '0')]
                : ['sku_id' => (int) input('sku_id', '0')];

            $result = marketplace_correction_apply($orderId, $itemId, $field, $changes, $reason);
            flash('success', 'Koreksi tersimpan (#' . $result['id'] . '): ' . $field . ' '
                . $result['before'] . ' → ' . $result['after']
                . '. Stok, HPP, dan keuangan tidak berubah.');
            $backTo($keep);
        }

        if ($action === 'status') {
            require_permission('sales.offline', 'EDIT');
            $to = strtoupper((string) input('to', ''));
            sales_set_status($orderId, $to);
            flash('success', 'Status pesanan diubah menjadi ' . sales_status_label($to) . '.');
            $backTo($keep);
        }

        if ($action === 'pay') {
            require_permission('sales.offline', 'EDIT');
            $result = sales_record_payment($orderId, [
                'amount'    => input('amount', ''),
                'pay_date'  => input('pay_date', ''),
                'method'    => input('method', 'CASH'),
                'reference' => input('reference', ''),
                'note'      => input('note', ''),
            ]);

            flash('success', 'Pembayaran ' . fmt_minor($result['amount_minor']) . ' dicatat. '
                . 'Sudah dibayar ' . fmt_minor($result['paid_minor']) . ' · sisa '
                . fmt_minor($result['remaining_minor']) . ' · ' . sales_payment_label($result['payment_status']) . '.');
            $backTo($keep);
        }

        if ($action === 'delete') {
            require_permission('sales.offline', 'DELETE');
            sales_delete_order($orderId, (string) input('delete_reason', ''));
            flash('success', 'Draf pesanan dipindahkan ke Sampah Data. Bisa dipulihkan dalam '
                . TRASH_RETENTION_DAYS . ' hari.');
            $backTo([]);
        }

        // --- Kategori offline (tab khusus) -------------------------------
        if ($action === 'category_save') {
            require_permission('sales.offline', 'EDIT');
            $cid = offset_get_int('category_id');
            offline_category_save([
                'code'            => input('code', ''),
                'name'            => input('name', ''),
                'is_income'       => input('is_income', '1'),
                'source_location' => input('source_location', 'WAREHOUSE'),
                'sort_order'      => input('sort_order', '60'),
                'status'          => input('status', 'ACTIVE'),
            ], $cid > 0 ? $cid : null);
            flash('success', 'Kategori penjualan disimpan.');
            redirect_to('sales.offline', ['tab' => 'categories']);
        }
    } catch (TrashException $e) {
        flash('error', $e->getMessage());
        redirect_to('settings.trash');
    } catch (MarketplaceException $e) {
        flash('error', $e->getMessage());
        $backTo($keep);
    } catch (SalesException $e) {
        flash('error', $e->getMessage());
        $backTo($keep ?: (input('tab', '') !== '' ? ['tab' => (string) input('tab', '')] : []));
    } catch (StockException $e) {
        flash('error', $e->getMessage());
        $backTo($keep);
    } catch (Throwable $e) {
        error_log('[MOONCALLS NEXT] sales: ' . $e->getMessage());
        flash('error', 'Data penjualan gagal disimpan. Coba lagi.');
        $backTo($keep);
    }

    flash('error', 'Aksi tidak dikenali.');
    $backTo([]);
}

/** Angka dari POST/GET (offset_get_int: hanya $_POST, dipakai tombol kategori). */
function offset_get_int(string $key, int $default = 0): int
{
    $value = $_POST[$key] ?? $_GET[$key] ?? null;
    if (is_array($value)) {
        return $default;
    }

    return (int) preg_replace('/[^0-9\-]/', '', (string) $value);
}

// --- Tab ----------------------------------------------------------------
$tab = (string) filter_value('tab', ['orders', 'categories']);
if ($tab === '') {
    $tab = 'orders';
}

// --- Data ----------------------------------------------------------------
$period = stock_period_filters();
$filters = [
    'q'        => filter_value('q'),
    'category_id' => (int) input('ct', '0'),
    'status'   => filter_value('st', array_keys(sales_statuses())),
    'payment'  => filter_value('pay', array_keys(sales_payment_statuses())),
    'income'   => filter_value('inc', ['1', '0']),
    'from'     => $period['from'],
    'to'       => $period['to'],
];

$total = sales_order_count($filters);
$pager = paginate($total, 15);
$orders = sales_order_list($filters, $pager['perPage'], $pager['offset']);
$overview = sales_overview();
$categories = offline_categories();

$viewId = (int) input('view', '0');
$view = $viewId > 0 ? sales_order_find($viewId) : null;
$viewItems = $view ? sales_order_items($viewId) : [];
$viewPayments = $view ? sales_payments($viewId) : [];
$viewSummary = $view ? sales_payment_summary($view) : null;
$viewProfit = $view ? sales_gross_profit($view) : null;
$editId = (int) input('edit', '0');
$edit = $editId > 0 ? sales_order_find($editId) : null;

$showForm = (string) input('new', '') === '1' || $edit !== null;

$editCategoryId = $edit ? (int) $edit['offline_category_id'] : (int) old('offline_category_id', '0');
$editLocation = 'WAREHOUSE';
if ($editCategoryId > 0) {
    $cat = offline_category_find($editCategoryId);
    $editLocation = $cat ? (string) $cat['source_location'] : 'WAREHOUSE';
}
$skuOptions = $canCreate ? sales_sku_options($editLocation) : [];
$categoryOptions = offline_category_options();

$categoryEditId = (int) input('cat', '0');
$categoryEdit = $categoryEditId > 0 ? offline_category_find($categoryEditId) : null;

$pageTitle    = 'Penjualan Offline';
$pageSubtitle = 'Penjualan & Marketplace';
layout_app_start($pageTitle, $pageSubtitle);
?>
<div class="page-intro">
    <span class="section-label">Penjualan &amp; Marketplace</span>
    <h1>Penjualan Offline</h1>
    <p>Satu tabel penjualan untuk semua channel. Stok <strong>hanya</strong> berkurang saat barang
        benar-benar <strong>diserahkan</strong> (bukan saat pesanan dibuat). HomeStore mengambil stok
        dari <strong>HomeStore</strong>; kategori lain dari lokasi yang diatur di kategorinya.
        Pembayaran dicatat per penerimaan uang — DP tidak dianggap lunas.</p>
</div>

<div class="kpi-grid">
    <?php
    stat_card('Nilai penjualan', fmt_minor($overview['sales_total']), 'kategori pemasukan', 'brand', 'cart');
    stat_card('Sudah dibayar', fmt_minor($overview['paid_total']), 'uang diterima', 'ok', 'check');
    stat_card('Sisa tagihan', fmt_minor($overview['remaining_total']),
        $overview['overdue'] . ' lewat jatuh tempo', 'warn', 'clock');
    stat_card('Pesanan', (string) $overview['total'],
        $overview['running'] . ' berjalan · ' . $overview['shipped'] . ' diserahkan', 'info', 'box');
    ?>
</div>

<?php if ($overview['non_income'] > 0): ?>
    <div class="alert alert--info">
        <?= icon('info', 16) ?>
        <div><?= (int) $overview['non_income'] ?> transaksi <strong>non-pemasukan</strong>
            (Owner/Endorse/Giveaway/kategori khusus): barang tetap keluar dari stok, tetapi
            nilainya tidak dihitung sebagai penjualan dan tidak membuat tagihan.</div>
    </div>
<?php endif; ?>

<div class="tabs">
    <a class="tabs__link <?= $tab === 'orders' ? 'is-active' : '' ?>"
       href="<?= e(url('sales.offline')) ?>">Pesanan</a>
    <?php if ($canEdit): ?>
        <a class="tabs__link <?= $tab === 'categories' ? 'is-active' : '' ?>"
           href="<?= e(url('sales.offline', ['tab' => 'categories'])) ?>">Kategori</a>
    <?php endif; ?>
</div>

<?php if ($tab === 'categories'): ?>
    <div class="grid grid--sidebar">
        <section class="panel">
            <div class="panel__head">
                <div>
                    <div class="panel__title">Kategori penjualan</div>
                    <div class="panel__sub">Menentukan pemasukan &amp; lokasi sumber stok</div>
                </div>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr><th>Kode</th><th>Nama</th><th>Pemasukan</th><th>Stok dari</th>
                            <th>Status</th><th class="cell-actions"></th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($categories as $cat): ?>
                        <tr>
                            <td><code><?= e((string) $cat['code']) ?></code></td>
                            <td><strong><?= e((string) $cat['name']) ?></strong></td>
                            <td><?= (int) $cat['is_income'] === 1
                                ? badge('Pemasukan', 'ok') : badge('Non-pemasukan', 'muted') ?></td>
                            <td class="small"><?= e(stock_location_label((string) $cat['source_location'])) ?></td>
                            <td><?= (string) $cat['status'] === 'ACTIVE'
                                ? badge('Aktif', 'ok') : badge('Nonaktif', 'muted') ?></td>
                            <td class="cell-actions">
                                <a class="btn btn--ghost btn--sm"
                                   href="<?= e(url('sales.offline', ['tab' => 'categories', 'cat' => $cat['id']])) ?>">Ubah</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel__head">
                <div>
                    <div class="panel__title"><?= $categoryEdit ? 'Ubah kategori' : 'Tambah kategori' ?></div>
                    <div class="panel__sub">Kategori sendiri boleh punya pengaturan sendiri</div>
                </div>
                <?php if ($categoryEdit): ?>
                    <div class="panel__actions">
                        <a class="btn btn--ghost btn--sm"
                           href="<?= e(url('sales.offline', ['tab' => 'categories'])) ?>">Batal</a>
                    </div>
                <?php endif; ?>
            </div>
            <div class="panel__body">
                <form method="post" action="<?= e(url('sales.offline', ['tab' => 'categories'])) ?>" class="stack">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="category_save">
                    <?php if ($categoryEdit): ?>
                        <input type="hidden" name="category_id" value="<?= (int) $categoryEdit['id'] ?>">
                    <?php endif; ?>

                    <div class="field">
                        <label for="cat-code">Kode <span class="text-danger">*</span></label>
                        <input class="input" type="text" id="cat-code" name="code" required maxlength="24"
                               placeholder="EVENT" value="<?= e((string) ($categoryEdit['code'] ?? '')) ?>">
                    </div>
                    <div class="field">
                        <label for="cat-name">Nama <span class="text-danger">*</span></label>
                        <input class="input" type="text" id="cat-name" name="name" required maxlength="60"
                               value="<?= e((string) ($categoryEdit['name'] ?? '')) ?>">
                    </div>
                    <div class="field">
                        <label for="cat-income">Menghasilkan pemasukan?</label>
                        <select class="select" id="cat-income" name="is_income">
                            <option value="1" <?= (int) ($categoryEdit['is_income'] ?? 1) === 1 ? 'selected' : '' ?>>
                                Ya — ada tagihan &amp; pembayaran
                            </option>
                            <option value="0" <?= (int) ($categoryEdit['is_income'] ?? 1) === 0 ? 'selected' : '' ?>>
                                Tidak — barang keluar tanpa tagihan
                            </option>
                        </select>
                    </div>
                    <div class="field">
                        <label for="cat-loc">Sumber stok</label>
                        <select class="select" id="cat-loc" name="source_location">
                            <?php foreach (stock_locations() as $code => $label): ?>
                                <option value="<?= e($code) ?>"
                                    <?= (string) ($categoryEdit['source_location'] ?? 'WAREHOUSE') === $code ? 'selected' : '' ?>>
                                    <?= e($label) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <span class="hint">HomeStore hanya boleh dijual dari stok HomeStore.</span>
                    </div>
                    <div class="form-grid">
                        <div class="field">
                            <label for="cat-sort">Urutan</label>
                            <input class="input" type="number" id="cat-sort" name="sort_order" min="1" step="1"
                                   value="<?= (int) ($categoryEdit['sort_order'] ?? 60) ?>">
                        </div>
                        <div class="field">
                            <label for="cat-status">Status</label>
                            <select class="select" id="cat-status" name="status">
                                <option value="ACTIVE" <?= (string) ($categoryEdit['status'] ?? 'ACTIVE') === 'ACTIVE' ? 'selected' : '' ?>>Aktif</option>
                                <option value="INACTIVE" <?= (string) ($categoryEdit['status'] ?? 'ACTIVE') === 'INACTIVE' ? 'selected' : '' ?>>Nonaktif</option>
                            </select>
                        </div>
                    </div>

                    <button class="btn btn--primary" type="submit">
                        <?= icon('check', 15) ?> <?= $categoryEdit ? 'Simpan perubahan' : 'Tambah kategori' ?>
                    </button>
                </form>
            </div>
        </section>
    </div>

<?php else: ?>
<div class="grid grid--sidebar">
    <section class="panel">
        <div class="panel__head">
            <div>
                <div class="panel__title">Daftar pesanan</div>
                <div class="panel__sub"><?= $total ?> pesanan<?= array_filter($filters) ? ' (terfilter)' : '' ?></div>
            </div>
            <div class="panel__actions">
                <?php if ($canCreate): ?>
                    <a class="btn btn--primary btn--sm" href="<?= e(url('sales.offline', ['new' => 1])) ?>">
                        <?= icon('plus', 15) ?> Pesanan baru
                    </a>
                <?php endif; ?>
                <a class="btn btn--ghost btn--sm" href="<?= e(url('sales.fulfillment')) ?>">Pengiriman</a>
            </div>
        </div>
        <div class="panel__body panel__body--tight" style="border-bottom:1px solid var(--border);">
            <?php
            render_filters('sales.offline', [
                ['key' => 'q', 'label' => 'Cari', 'placeholder' => 'Nomor / pembeli / SKU / produk'],
                ['key' => 'ct', 'label' => 'Kategori', 'type' => 'select', 'empty' => 'Semua kategori',
                    'options' => array_column($categories, 'name', 'id')],
                ['key' => 'st', 'label' => 'Pemenuhan', 'type' => 'select', 'empty' => 'Semua status',
                    'options' => array_map(fn($s) => $s['label'], sales_statuses())],
                ['key' => 'pay', 'label' => 'Pembayaran', 'type' => 'select', 'empty' => 'Semua',
                    'options' => array_map(fn($s) => $s['label'], sales_payment_statuses())],
                ['key' => 'from', 'label' => 'Dari', 'type' => 'date'],
                ['key' => 'to', 'label' => 'Sampai', 'type' => 'date'],
            ], [
                'q' => $filters['q'], 'ct' => $filters['category_id'] ?: '',
                'st' => $filters['status'], 'pay' => $filters['payment'],
                'from' => $period['from'], 'to' => $period['to'],
            ]);
            ?>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Nomor</th><th>Tanggal</th><th>Kategori</th><th>Pembeli</th>
                        <th class="cell-actions">Total</th><th class="cell-actions">Sisa</th>
                        <th>Pemenuhan</th><th>Pembayaran</th><th class="cell-actions"></th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$orders): ?>
                    <?php render_empty_row(9, 'Belum ada pesanan',
                        $canCreate ? 'Buat pesanan pertama lewat panel di samping.' : 'Belum ada data penjualan.'); ?>
                <?php endif; ?>
                <?php foreach ($orders as $row): ?>
                    <tr>
                        <td><code><?= e((string) $row['number']) ?></code></td>
                        <td class="small"><?= e(fmt_date((string) $row['order_date'])) ?>
                            <?php if (!empty($row['due_date'])): ?>
                                <div class="muted">tempo <?= e(fmt_date((string) $row['due_date'])) ?></div>
                            <?php endif; ?></td>
                        <td class="small"><?= e((string) ($row['category_name'] ?? '—')) ?>
                            <?php if ((int) $row['is_income'] === 0): ?>
                                <div><?= badge('Non-pemasukan', 'muted') ?></div>
                            <?php endif; ?></td>
                        <td class="small"><?= e((string) ($row['customer_name'] ?? '—')) ?></td>
                        <td class="small cell-actions"><?= e(fmt_minor((int) $row['total_minor'])) ?></td>
                        <td class="small cell-actions">
                            <?= e(fmt_minor(max(0, (int) $row['total_minor'] - (int) $row['paid_minor']))) ?>
                        </td>
                        <td><?= sales_status_badge((string) $row['status']) ?></td>
                        <td><?= sales_payment_badge((string) $row['payment_status']) ?></td>
                        <td class="cell-actions">
                            <a class="btn btn--ghost btn--sm"
                               href="<?= e(url('sales.offline', ['view' => $row['id']])) ?>">Buka</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php render_pagination('sales.offline', $pager['page'], $pager['pages'], $total, array_filter([
            'q' => $filters['q'] ?: null, 'ct' => $filters['category_id'] ?: null,
            'st' => $filters['status'] ?: null, 'pay' => $filters['payment'] ?: null,
            'from' => $period['from'] ?: null, 'to' => $period['to'] ?: null,
        ])); ?>
    </section>

    <div class="stack">
        <?php if ($showForm && ($canCreate || $edit) && $categoryOptions): ?>
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title"><?= $edit ? 'Ubah draf pesanan' : 'Pesanan baru' ?></div>
                        <div class="panel__sub">Nomor otomatis <?= e(sales_number_preview()) ?></div>
                    </div>
                    <div class="panel__actions">
                        <a class="btn btn--ghost btn--sm"
                           href="<?= e(url('sales.offline', $edit ? ['view' => $edit['id']] : [])) ?>">Batal</a>
                    </div>
                </div>
                <div class="panel__body">
                    <?php
                    $formOrder = $edit;
                    $formItems = $edit ? $viewItems : [];
                    $formCategories = $categoryOptions;
                    $formSkus = $skuOptions;
                    $formCategories = $categoryOptions;
                    require APP_ROOT . '/pages/sales/_form.php';
                    ?>
                </div>
            </section>
        <?php elseif ($showForm && !$categoryOptions): ?>
            <div class="alert alert--warning"><?= icon('warn', 16) ?>
                <div>Belum ada kategori penjualan aktif. Tambahkan kategori lebih dulu di tab
                    <strong>Kategori</strong>.</div></div>
        <?php endif; ?>
    </div>
</div>

<?php if ($view): ?>
    <?php
    $isIncome = (int) $view['is_income'] === 1;
    $isDraft = $view['status'] === 'DRAFT';
    $nextStatuses = sales_transitions()[(string) $view['status']] ?? [];
    ?>
    <section class="panel" style="margin-top:18px;">
        <div class="panel__head">
            <div>
                <div class="panel__title">Pesanan <?= e((string) $view['number']) ?></div>
                <div class="panel__sub">
                    <?= e(fmt_date((string) $view['order_date'])) ?> ·
                    <?= e((string) ($view['category_name'] ?? '—')) ?> ·
                    stok dari <?= e(stock_location_label((string) $view['source_location'])) ?>
                    · <?= sales_status_badge((string) $view['status']) ?>
                    <?= sales_payment_badge((string) $view['payment_status']) ?>
                </div>
            </div>
            <div class="panel__actions">
                <?php if ($isDraft && $canEdit): ?>
                    <a class="btn btn--ghost btn--sm"
                       href="<?= e(url('sales.offline', ['edit' => $view['id']])) ?>">Ubah</a>
                <?php endif; ?>
                <?php foreach ($nextStatuses as $to): ?>
                    <?php if ($to === 'SHIPPED') { continue; } ?>
                    <form method="post" action="<?= e(url('sales.offline', ['view' => $view['id']])) ?>"
                          class="inline-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="status">
                        <input type="hidden" name="order_id" value="<?= (int) $view['id'] ?>">
                        <input type="hidden" name="to" value="<?= e($to) ?>">
                        <button class="btn <?= $to === 'CANCELLED' ? 'btn--ghost' : 'btn--primary' ?> btn--sm"
                                type="submit"
                                <?= $to === 'CANCELLED' ? 'data-confirm="Batalkan pesanan ini? Stok tidak berkurang karena barang belum diserahkan."' : '' ?>>
                            <?= $to === 'CANCELLED' ? 'Batalkan' : e(sales_status_label($to)) ?>
                        </button>
                    </form>
                <?php endforeach; ?>
                <?php if ($view['status'] === 'PROCESSING'): ?>
                    <a class="btn btn--primary btn--sm"
                       href="<?= e(url('sales.fulfillment', ['view' => $view['id']])) ?>">
                        <?= icon('check', 15) ?> Serahkan barang
                    </a>
                <?php endif; ?>
                <?php if ($isDraft && $canDelete): ?>
                    <?php trash_delete_form('sales.offline', ['view' => (int) $view['id']],
                        ['action' => 'delete', 'order_id' => (int) $view['id']],
                        'Hapus draf pesanan ini? Data akan masuk Sampah Data dan bisa dipulihkan.',
                        'Hapus',
                        'Draf pesanan dipindahkan ke Sampah Data beserta barisnya. Pesanan yang '
                        . 'sudah dibayar atau mengeluarkan stok tidak bisa dihapus.'); ?>
                <?php endif; ?>
                <a class="btn btn--ghost btn--sm" href="<?= e(url('sales.offline')) ?>">Tutup</a>
            </div>
        </div>
        <div class="panel__body stack">
            <div class="metrics">
                <?php
                metric('Total transaksi', fmt_minor((int) $view['total_minor']));
                metric('Sudah dibayar', fmt_minor((int) $view['paid_minor']));
                metric('Sisa', fmt_minor((int) $viewSummary['remaining_minor']),
                    $viewSummary['is_overdue'] ? 'lewat jatuh tempo' : '');
                metric('Jatuh tempo', $view['due_date'] ? fmt_date((string) $view['due_date']) : '—');
                metric('HPP (snapshot)', (int) $view['hpp_available'] === 1
                    ? fmt_minor((int) $view['hpp_total_minor'])
                    : 'Belum tersedia');
                ?>
            </div>

            <?php if (!$isIncome): ?>
                <div class="alert alert--info"><?= icon('info', 16) ?>
                    <div>Kategori <strong>non-pemasukan</strong>: tidak ada tagihan/pembayaran.
                        Barang tetap keluar dari stok saat diserahkan, dan nilainya <strong>tidak</strong>
                        masuk nilai penjualan. Bila ada uang yang benar-benar keluar/masuk, catat
                        sebagai transaksi keuangan terpisah (tidak otomatis).</div></div>
            <?php endif; ?>

            <?php if ($viewProfit && !$viewProfit['final'] && $view['shipped_at'] !== null): ?>
                <div class="alert alert--warning"><?= icon('warn', 16) ?>
                    <div>Laba kotor <strong>belum final</strong>: <?= e((string) $viewProfit['reason']) ?>.</div></div>
            <?php endif; ?>

            <div class="section-label">Produk</div>
            <div class="table-wrap">
                <table class="table table--compact">
                    <thead>
                        <tr>
                            <th>Produk</th><th>SKU</th><th>Warna / Ukuran</th>
                            <th class="cell-actions">Qty</th><th class="cell-actions">Harga</th>
                            <th class="cell-actions">Diskon</th><th class="cell-actions">Subtotal</th>
                            <th class="cell-actions">HPP baris</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (!$viewItems): ?>
                        <?php render_empty_row(8, 'Belum ada produk', 'Tambahkan produk pada draf pesanan.'); ?>
                    <?php endif; ?>
                    <?php foreach ($viewItems as $item): ?>
                        <tr>
                            <td><strong><?= e((string) $item['product_name']) ?></strong>
                                <div class="small muted"><?= e((string) ($item['series_name'] ?? '—')) ?></div></td>
                            <td><code><?= e((string) $item['sku_code']) ?></code></td>
                            <td class="small"><?= e($item['color'] !== '' ? (string) $item['color'] : '—') ?>
                                / <?= e($item['size'] !== '' ? (string) $item['size'] : '—') ?></td>
                            <td class="cell-actions"><?= (int) $item['qty'] ?></td>
                            <td class="small cell-actions"><?= e(fmt_minor((int) $item['price_minor'])) ?></td>
                            <td class="small cell-actions"><?= e(fmt_minor((int) $item['discount_minor'])) ?></td>
                            <td class="cell-actions"><?= e(fmt_minor((int) $item['line_total_minor'])) ?></td>
                            <td class="small cell-actions">
                                <?php if ((int) $item['hpp_available'] === 1): ?>
                                    <?= e(fmt_minor((int) $item['hpp_total_minor'])) ?>
                                    <div class="muted"><?= e(fmt_minor((int) $item['hpp_unit_minor'])) ?>/pcs</div>
                                <?php elseif ($view['shipped_at'] !== null): ?>
                                    <?= badge('Belum tersedia', 'warn') ?>
                                <?php else: ?>
                                    <span class="muted">—</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <th colspan="6">Subtotal</th>
                            <th class="cell-actions"><?= e(fmt_minor((int) $view['subtotal_minor'])) ?></th>
                            <th></th>
                        </tr>
                        <?php if ((int) $view['discount_minor'] > 0): ?>
                            <tr><th colspan="6">Diskon transaksi</th>
                                <th class="cell-actions">−<?= e(fmt_minor((int) $view['discount_minor'])) ?></th>
                                <th></th></tr>
                        <?php endif; ?>
                        <?php if ((int) $view['shipping_minor'] > 0 || (int) $view['other_minor'] > 0): ?>
                            <tr><th colspan="6">Ongkir + biaya lain</th>
                                <th class="cell-actions">+<?= e(fmt_minor((int) $view['shipping_minor'] + (int) $view['other_minor'])) ?></th>
                                <th></th></tr>
                        <?php endif; ?>
                        <tr><th colspan="6">Total</th>
                            <th class="cell-actions"><?= e(fmt_minor((int) $view['total_minor'])) ?></th>
                            <th></th></tr>
                    </tfoot>
                </table>
            </div>

            <?php
            // ---------------------------------------------------------------
            // Tahap B: panel BACA-SAJA membandingkan data asli marketplace dengan
            // data operasional (hanya untuk pesanan Shopee/TikTok).
            // ---------------------------------------------------------------
            require APP_ROOT . '/pages/sales/_marketplace_compare.php';
            ?>

            <?php
            // Rincian batch (FIFO) + HPP snapshot per batch.
            $batchRows = [];
            foreach ($viewItems as $item) {
                foreach (sales_item_batches((int) $item['id']) as $row) {
                    $row['sku_code'] = $item['sku_code'];
                    $batchRows[] = $row;
                }
            }
            ?>
            <?php if ($batchRows): ?>
                <div class="section-label">Rincian batch (FIFO) &amp; HPP snapshot</div>
                <div class="table-wrap">
                    <table class="table table--compact">
                        <thead>
                            <tr><th>SKU</th><th>Batch</th><th class="cell-actions">Qty</th>
                                <th class="cell-actions">HPP/pcs</th><th class="cell-actions">HPP total</th>
                                <th>Sumber HPP</th></tr>
                        </thead>
                        <tbody>
                        <?php foreach ($batchRows as $row): ?>
                            <tr>
                                <td><code><?= e((string) $row['sku_code']) ?></code></td>
                                <td><code><?= e((string) $row['batch_code']) ?></code>
                                    <div class="small muted"><?= e(fmt_date($row['completed_at'] ?? $row['batch_date'])) ?></div></td>
                                <td class="cell-actions"><?= (int) $row['qty'] ?></td>
                                <td class="small cell-actions">
                                    <?= (int) $row['hpp_available'] === 1
                                        ? e(fmt_minor((int) $row['hpp_unit_minor'])) : '—' ?></td>
                                <td class="small cell-actions">
                                    <?= (int) $row['hpp_available'] === 1
                                        ? e(fmt_minor((int) $row['hpp_total_minor'])) : 'Belum tersedia' ?></td>
                                <td class="small muted">
                                    <?= $row['hpp_entry_id'] !== null
                                        ? '#' . (int) $row['hpp_entry_id'] . ' · ' . e((string) ($row['hpp_scope'] ?? ''))
                                            . ' · ' . e(fmt_date($row['hpp_effective_date'] ?? null))
                                        : '—' ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p class="small muted">Snapshot diambil saat barang diserahkan. Perubahan HPP setelahnya
                    tidak mengubah nilai pesanan ini.</p>
            <?php endif; ?>

            <?php if ($viewProfit): ?>
                <div class="divider"></div>
                <div class="metrics">
                    <?php
                    metric('Nilai penjualan bersih', fmt_minor((int) $viewProfit['revenue_minor']),
                        'subtotal − diskon transaksi');
                    metric('HPP snapshot', $viewProfit['hpp_minor'] === null
                        ? 'Belum tersedia' : fmt_minor((int) $viewProfit['hpp_minor']));
                    metric('Laba kotor', $viewProfit['gross_profit_minor'] === null
                        ? 'Belum final' : fmt_minor((int) $viewProfit['gross_profit_minor']),
                        $viewProfit['final'] ? 'berdasarkan HPP snapshot' : 'belum final');
                    ?>
                </div>
            <?php endif; ?>

            <?php if ($isIncome && !in_array($view['status'], ['CANCELLED'], true) && $canPay
                && (int) $viewSummary['remaining_minor'] > 0): ?>
                <div class="divider"></div>
                <form method="post" action="<?= e(url('sales.offline', ['view' => $view['id']])) ?>" class="stack">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="pay">
                    <input type="hidden" name="order_id" value="<?= (int) $view['id'] ?>">
                    <div class="section-label">Catat pembayaran (sisa <?= e(fmt_minor((int) $viewSummary['remaining_minor'])) ?>)</div>
                    <div class="form-grid form-grid--3">
                        <div class="field">
                            <label for="pay-amount">Nominal (Rp) <span class="text-danger">*</span></label>
                            <input class="input" type="text" id="pay-amount" name="amount" required
                                   inputmode="numeric" placeholder="<?= (int) round($viewSummary['remaining_minor'] / 100) ?>">
                        </div>
                        <div class="field">
                            <label for="pay-date">Tanggal</label>
                            <input class="input" type="date" id="pay-date" name="pay_date"
                                   value="<?= e(hpp_today()) ?>">
                        </div>
                        <div class="field">
                            <label for="pay-method">Metode</label>
                            <select class="select" id="pay-method" name="method">
                                <?php foreach (sales_payment_methods() as $code => $label): ?>
                                    <option value="<?= e($code) ?>"><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field field--full">
                            <label for="pay-ref">Referensi / catatan (opsional)</label>
                            <input class="input" type="text" id="pay-ref" name="reference" maxlength="100"
                                   placeholder="mis. transfer BCA 12 Nov">
                        </div>
                    </div>
                    <button class="btn btn--primary" type="submit">
                        <?= icon('check', 15) ?> Simpan pembayaran
                    </button>
                </form>
            <?php endif; ?>

            <div class="divider"></div>
            <div class="section-label">Riwayat pembayaran (<?= count($viewPayments) ?>)</div>
            <?php if (!$viewPayments): ?>
                <div class="empty"><div class="empty__title">Belum ada pembayaran</div>
                    <div><?= $isIncome ? 'Pembayaran dicatat saat uang benar-benar diterima.'
                        : 'Kategori non-pemasukan tidak punya tagihan.' ?></div></div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table table--compact">
                        <thead><tr><th>Tanggal</th><th class="cell-actions">Nominal</th><th>Metode</th>
                            <th>Referensi</th><th>Dicatat</th><th>Oleh</th></tr></thead>
                        <tbody>
                        <?php foreach ($viewPayments as $pay): ?>
                            <tr>
                                <td class="small"><?= e(fmt_date((string) $pay['pay_date'])) ?></td>
                                <td class="cell-actions"><strong><?= e(fmt_minor((int) $pay['amount_minor'])) ?></strong></td>
                                <td class="small"><?= e(sales_payment_method_label((string) $pay['method'])) ?></td>
                                <td class="small muted"><?= e((string) ($pay['reference'] ?? '—')) ?></td>
                                <td class="small"><?= e(fmt_datetime((string) $pay['created_at'])) ?></td>
                                <td class="small muted"><?= e((string) ($pay['created_by_name'] ?? '—')) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                        <tfoot><tr><th>Total dibayar</th>
                            <th class="cell-actions"><?= e(fmt_minor((int) $view['paid_minor'])) ?></th>
                            <th colspan="4"></th></tr></tfoot>
                    </table>
                </div>
            <?php endif; ?>

            <?php if (!empty($view['note'])): ?>
                <div class="auth-note"><?= icon('info', 16) ?><div><?= e((string) $view['note']) ?></div></div>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>
<?php endif; ?>
<?php
layout_app_end();

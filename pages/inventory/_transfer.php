<?php
/**
 * Transfer HomeStore (S5) — tampilan di dalam modul Stok.
 *
 * Route tetap `inventory.stock` (navigasi 5 item sesuai rancangan §22); halaman ini
 * dibuka dengan `?r=inventory.stock&tab=transfer`.
 *
 * Alur: isi form → PRATINJAU (tidak menulis) → konfirmasi (satu transaksi).
 * Hanya Gudang → HomeStore. Tidak membuat penjualan, pemasukan, atau pengeluaran.
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

$canCreate = can('inventory.stock', 'CREATE');
$canEdit   = can('inventory.stock', 'EDIT');

$draftKey = 'transfer_draft';
$backTo   = static function (array $params = []): never {
    redirect_to('inventory.stock', ['tab' => 'transfer'] + $params);
};

/** Ambil draft pratinjau dari sesi (token → input). */
$draftTake = static function () use ($draftKey): ?array {
    $token = (string) input('token', '');
    if ($token === '' || !isset($_SESSION[$draftKey][$token])) {
        return null;
    }

    return ['token' => $token, 'data' => $_SESSION[$draftKey][$token]];
};
$draftDrop = static function (?string $token) use ($draftKey): void {
    if ($token !== null && isset($_SESSION[$draftKey][$token])) {
        unset($_SESSION[$draftKey][$token]);
    }
    // Jaga sesi tetap ringan.
    if (isset($_SESSION[$draftKey]) && is_array($_SESSION[$draftKey]) && count($_SESSION[$draftKey]) > 5) {
        $_SESSION[$draftKey] = array_slice($_SESSION[$draftKey], -5, null, true);
    }
};

// --- POST ----------------------------------------------------------------
if (is_post()) {
    csrf_guard();
    $action = (string) input('action', '');

    try {
        if ($action === 'preview') {
            require_permission('inventory.stock', 'CREATE');

            $input = [
                'route'         => input('route', 'WAREHOUSE>HOMESTORE'),
                'transfer_date' => input('transfer_date', ''),
                'note'          => input('note', ''),
                'lines'         => $_POST['lines'] ?? [],
            ];

            $preview = transfer_preview($input);
            if (!$preview['ok']) {
                flash('error', (string) $preview['error']);
                remember_input([
                    'transfer_date' => (string) $input['transfer_date'],
                    'note'          => (string) $input['note'],
                ]);
                $backTo();
            }

            $token = bin2hex(random_bytes(16));
            $_SESSION[$draftKey][$token] = $input;
            $backTo(['preview' => $token]);
        }

        if ($action === 'confirm') {
            require_permission('inventory.stock', 'CREATE');

            $draft = $draftTake();
            if ($draft === null) {
                flash('error', 'Pratinjau transfer sudah kedaluwarsa. Isi formulir dan pratinjau ulang.');
                $backTo();
            }

            // Re-validasi di sisi server: harga/stok bisa berubah sejak pratinjau.
            $preview = transfer_preview($draft['data']);
            if (!$preview['ok']) {
                $draftDrop($draft['token']);
                flash('error', (string) $preview['error']);
                $backTo();
            }

            $submitToken = (string) input('submit_token', '');
            if ($submitToken === '' || $submitToken !== $draft['token']) {
                flash('error', 'Token konfirmasi tidak cocok. Muat ulang halaman pratinjau.');
                $backTo();
            }

            $result = transfer_create($draft['data'], $submitToken);
            $draftDrop($draft['token']);

            flash('success', 'Transfer ' . $result['code'] . ' tersimpan: ' . $result['lines']
                . ' SKU, ' . $result['total_qty'] . ' pcs dipindahkan ke HomeStore. '
                . 'Total stok perusahaan tidak berubah.');
            $backTo(['view' => $result['id']]);
        }

        if ($action === 'discard') {
            $draftDrop(input('token', null));
            flash('success', 'Pratinjau dibatalkan; tidak ada stok yang dipindahkan.');
            $backTo();
        }
    } catch (TransferException $e) {
        flash('error', $e->getMessage());
        $backTo();
    } catch (StockException $e) {
        flash('error', $e->getMessage());
        $backTo();
    } catch (Throwable $e) {
        error_log('[MOONCALLS NEXT] transfer: ' . $e->getMessage());
        flash('error', 'Transfer gagal disimpan. Tidak ada stok yang dipindahkan.');
        $backTo();
    }

    flash('error', 'Aksi tidak dikenali.');
    $backTo();
}

// --- Data ----------------------------------------------------------------
$overview = transfer_overview();
$route    = transfer_routes()['WAREHOUSE>HOMESTORE'];

$previewToken = (string) input('preview', '');
$draft        = null;
if ($previewToken !== '' && isset($_SESSION[$draftKey][$previewToken])) {
    $preview = transfer_preview($_SESSION[$draftKey][$previewToken]);
    $draft   = ['token' => $previewToken, 'preview' => $preview,
        'data' => $_SESSION[$draftKey][$previewToken]];
}

$viewId = (int) input('view', '0');
$view   = $viewId > 0 ? transfer_find($viewId) : null;

$period = stock_period_filters();
$filters = [
    'q'    => filter_value('tq'),
    'from' => $period['from'],
    'to'   => $period['to'],
];
$total    = transfer_count($filters);
$pager    = paginate($total, 15);
$transfers = transfer_list($filters, $pager['perPage'], $pager['offset']);

$skuOptions  = $canCreate ? transfer_sku_options($route['from']) : [];
$whStock     = stock_overview($route['from']);
$hsStock     = stock_overview($route['to']);

$pageTitle    = 'Stok — Transfer HomeStore';
$pageSubtitle = 'Produk & Inventory';
layout_app_start($pageTitle, $pageSubtitle);
?>
<div class="page-intro">
    <span class="section-label">Produk &amp; Inventory · Stok</span>
    <h1>Transfer HomeStore</h1>
    <p>Pindahkan barang dari <strong>Gudang</strong> ke <strong>HomeStore</strong>. Keduanya lokasi
        persediaan yang sama — transfer <strong>tidak mengubah total stok perusahaan</strong>,
        tidak membuat penjualan, pemasukan, atau pengeluaran. Stok diambil
        <strong>FIFO</strong> dari batch yang paling dahulu masuk, dan batch asal tetap tercatat.</p>
</div>

<div class="tabs">
    <a class="tabs__link" href="<?= e(url('inventory.stock')) ?>">Saldo &amp; Riwayat</a>
    <a class="tabs__link is-active" href="<?= e(url('inventory.stock', ['tab' => 'transfer'])) ?>">
        Transfer HomeStore</a>
</div>

<div class="kpi-grid">
    <?php
    stat_card('Stok Gudang', fmt_number((float) $whStock['on_hand']) . ' pcs', 'sumber transfer', 'brand', 'box');
    stat_card('Stok HomeStore', fmt_number((float) $hsStock['on_hand']) . ' pcs',
        $hsStock['skus_with_stock'] . ' SKU', 'ok', 'check');
    stat_card('Total persediaan', fmt_number((float) ($whStock['on_hand'] + $hsStock['on_hand'])) . ' pcs',
        'gudang + HomeStore', 'info', 'shield');
    stat_card('Dokumen transfer', (string) $overview['transfers'],
        $overview['last_code'] ? 'terakhir ' . $overview['last_code'] : 'belum ada', 'warn', 'history');
    ?>
</div>

<?php if (!$canCreate): ?>
    <div class="alert alert--info">
        <?= icon('info', 16) ?>
        <div>Role Anda dapat melihat transfer, tetapi <strong>tidak boleh membuatnya</strong>.
            Transfer stok memerlukan izin Tambah pada modul Stok.</div>
    </div>
<?php endif; ?>

<?php if ($draft !== null): ?>
    <?php $pv = $draft['preview']; ?>
    <section class="panel">
        <div class="panel__head">
            <div>
                <div class="panel__title">Pratinjau transfer</div>
                <div class="panel__sub">Belum ada stok yang dipindahkan — periksa dulu, lalu konfirmasi</div>
            </div>
            <div class="panel__actions">
                <form method="post" action="<?= e(url('inventory.stock', ['tab' => 'transfer'])) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="discard">
                    <input type="hidden" name="token" value="<?= e($draft['token']) ?>">
                    <button class="btn btn--ghost btn--sm" type="submit">Batal</button>
                </form>
                <form method="post" action="<?= e(url('inventory.stock', ['tab' => 'transfer'])) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="confirm">
                    <input type="hidden" name="token" value="<?= e($draft['token']) ?>">
                    <input type="hidden" name="submit_token" value="<?= e($draft['token']) ?>">
                    <button class="btn btn--primary btn--sm" type="submit"
                            data-confirm="Konfirmasi transfer ini? Stok Gudang berkurang dan HomeStore bertambah.">
                        <?= icon('check', 15) ?> Konfirmasi transfer (<?= (int) $pv['total_qty'] ?> pcs)
                    </button>
                </form>
            </div>
        </div>
        <div class="panel__body stack">
            <?php if (!$pv['ok']): ?>
                <div class="alert alert--danger"><?= icon('warn', 16) ?>
                    <div><?= e((string) $pv['error']) ?></div></div>
            <?php endif; ?>

            <div class="metrics">
                <?php
                metric('Tanggal transfer', fmt_date((string) ($draft['data']['transfer_date'] ?? '')));
                metric('Dari', stock_location_label($pv['from']));
                metric('Ke', stock_location_label($pv['to']));
                metric('SKU', (string) (int) $pv['total_skus']);
                metric('Total pcs', (string) (int) $pv['total_qty']);
                ?>
            </div>

            <div class="section-label">Rencana FIFO per SKU</div>
            <div class="table-wrap">
                <table class="table table--compact">
                    <thead>
                        <tr>
                            <th>Produk / SKU</th>
                            <th class="cell-actions">Diminta</th>
                            <th>Batch asal (FIFO)</th>
                            <th class="cell-actions">Gudang sesudah</th>
                            <th class="cell-actions">HomeStore sesudah</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($pv['lines'] as $line): ?>
                        <tr>
                            <td>
                                <strong><?= e($line['product_name']) ?></strong>
                                <div class="small muted"><code><?= e($line['sku_code']) ?></code> ·
                                    <?= e($line['color'] !== '' ? $line['color'] : '—') ?> /
                                    <?= e($line['size'] !== '' ? $line['size'] : '—') ?></div>
                            </td>
                            <td class="cell-actions"><strong><?= (int) $line['qty'] ?></strong>
                                <div class="small muted">dari <?= (int) $line['available'] ?></div></td>
                            <td class="small">
                                <?php foreach ($line['allocations'] as $alloc): ?>
                                    <div><code><?= e((string) ($alloc['batch_code'] ?? '—')) ?></code>
                                        → <?= (int) $alloc['qty'] ?> pcs</div>
                                <?php endforeach; ?>
                                <?php if (!$line['allocations']): ?><span class="muted">tidak ada</span><?php endif; ?>
                            </td>
                            <td class="small cell-actions"><?= (int) $line['from_after'] ?> pcs</td>
                            <td class="small cell-actions"><?= (int) $line['to_after'] ?> pcs</td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if (!empty($draft['data']['note'])): ?>
                <div class="auth-note"><?= icon('info', 16) ?>
                    <div>Catatan: <?= e((string) $draft['data']['note']) ?></div></div>
            <?php endif; ?>
            <p class="small muted">Rincian batch di atas akan disimpan pada baris ledger:
                setiap batch tercatat sebagai keluar dari Gudang dan masuk ke HomeStore.</p>
        </div>
    </section>
<?php elseif ($canCreate && $skuOptions): ?>
    <section class="panel">
        <div class="panel__head">
            <div>
                <div class="panel__title">Buat transfer</div>
                <div class="panel__sub">Nomor otomatis <?= e(transfer_next_code_preview()) ?> ·
                    hanya Gudang → HomeStore</div>
            </div>
        </div>
        <div class="panel__body">
            <form method="post" action="<?= e(url('inventory.stock', ['tab' => 'transfer'])) ?>"
                  class="stack" novalidate data-transfer-form>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="preview">
                <input type="hidden" name="route" value="WAREHOUSE>HOMESTORE">

                <div class="form-grid form-grid--3">
                    <div class="field">
                        <label for="tr-nomor">Nomor transfer</label>
                        <input class="input" type="text" id="tr-nomor" disabled
                               value="<?= e(transfer_next_code_preview()) ?>">
                        <span class="hint">Dibuat otomatis saat konfirmasi.</span>
                    </div>
                    <div class="field">
                        <label for="tr-date">Tanggal transfer <span class="text-danger">*</span></label>
                        <input class="input" type="date" id="tr-date" name="transfer_date" required
                               value="<?= e(old('transfer_date', date('Y-m-d'))) ?>">
                    </div>
                    <div class="field">
                        <label for="tr-route">Arah</label>
                        <input class="input" type="text" id="tr-route" disabled value="<?= e($route['label']) ?>">
                    </div>
                </div>

                <div class="divider"></div>
                <div class="section-label">SKU yang dipindahkan</div>
                <p class="small muted">Isi jumlah pada SKU yang ingin dipindahkan. Baris dengan
                    jumlah 0 diabaikan. Stok Gudang ditampilkan agar mudah diperiksa.</p>

                <div class="table-wrap">
                    <table class="table table--compact">
                        <thead>
                            <tr>
                                <th>Produk</th><th>SKU</th><th>Warna / Ukuran</th>
                                <th class="cell-actions">Stok Gudang</th>
                                <th class="cell-actions">Jumlah transfer</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($skuOptions as $skuId => $label): ?>
                            <?php
                            $row = db_one(
                                "SELECT s.code, p.name AS product_name, v.color, v.size
                                   FROM skus s
                                   JOIN products p ON p.id = s.product_id
                                   JOIN product_variants v ON v.id = s.variant_id
                                  WHERE s.id = :id",
                                [':id' => $skuId]
                            );
                            $available = stock_balance((int) $skuId, $route['from']);
                            ?>
                            <tr>
                                <td><strong><?= e((string) ($row['product_name'] ?? '')) ?></strong></td>
                                <td><code><?= e((string) ($row['code'] ?? '')) ?></code></td>
                                <td class="small"><?= e(($row['color'] ?? '') !== '' ? (string) $row['color'] : '—') ?>
                                    / <?= e(($row['size'] ?? '') !== '' ? (string) $row['size'] : '—') ?></td>
                                <td class="cell-actions small"><strong><?= $available ?></strong> pcs</td>
                                <td class="cell-actions">
                                    <input class="input" type="number" min="0" step="1"
                                           max="<?= $available ?>" inputmode="numeric"
                                           style="width:96px;text-align:right"
                                           name="lines[<?= (int) $skuId ?>]"
                                           value="<?= (int) old('line_' . $skuId, '0') ?>"
                                           aria-label="Jumlah transfer <?= e((string) ($row['sku'] ?? $label)) ?>">
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <div class="field">
                    <label for="tr-note">Catatan (opsional)</label>
                    <input class="input" type="text" id="tr-note" name="note" maxlength="500"
                           placeholder="mis. kiriman untuk toko cabang" value="<?= e(old('note')) ?>">
                </div>

                <button class="btn btn--primary" type="submit">
                    <?= icon('search', 15) ?> Pratinjau transfer
                </button>
            </form>
        </div>
    </section>
<?php elseif ($canCreate): ?>
    <div class="alert alert--info">
        <?= icon('info', 16) ?>
        <div>Belum ada SKU dengan stok di Gudang. Transfer hanya bisa dibuat setelah ada stok
            (stok masuk dari batch produksi yang selesai dengan hasil bagus).</div>
    </div>
<?php endif; ?>

<?php if ($view): ?>
    <?php
    $items    = transfer_items((int) $view['id']);
    $batches  = transfer_batches((int) $view['id']);
    ?>
    <section class="panel" style="margin-top:18px;">
        <div class="panel__head">
            <div>
                <div class="panel__title">Transfer <?= e((string) $view['code']) ?></div>
                <div class="panel__sub">
                    <?= e(fmt_date((string) $view['transfer_date'])) ?> ·
                    <?= e(stock_location_label((string) $view['from_location'])) ?> →
                    <?= e(stock_location_label((string) $view['to_location'])) ?> ·
                    <?= e((string) ($view['created_by_name'] ?? '—')) ?>
                </div>
            </div>
            <div class="panel__actions">
                <a class="btn btn--ghost btn--sm" href="<?= e(url('inventory.stock', ['tab' => 'transfer'])) ?>">Tutup</a>
            </div>
        </div>
        <div class="panel__body stack">
            <div class="metrics">
                <?php
                metric('SKU', (string) count($items));
                metric('Total pcs', (string) array_sum(array_map(fn($i) => (int) $i['qty'], $items)));
                metric('Batch asal', (string) count(array_filter($batches, fn($b) => $b['direction'] === 'OUT')));
                metric('Dicatat', fmt_datetime((string) $view['created_at']));
                ?>
            </div>

            <div class="section-label">Rincian SKU</div>
            <div class="table-wrap">
                <table class="table table--compact">
                    <thead>
                        <tr><th>SKU</th><th>Produk</th><th class="cell-actions">Jumlah</th>
                            <th class="cell-actions">Keluar Gudang</th><th class="cell-actions">Masuk HomeStore</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($items as $item): ?>
                        <tr>
                            <td><code><?= e((string) $item['sku_code']) ?></code></td>
                            <td class="small"><?= e((string) $item['product_name']) ?>
                                <div class="muted"><?= e($item['color'] !== '' ? (string) $item['color'] : '—') ?>
                                    / <?= e($item['size'] !== '' ? (string) $item['size'] : '—') ?></div></td>
                            <td class="cell-actions"><strong><?= (int) $item['qty'] ?></strong></td>
                            <td class="cell-actions small"><?= (int) $item['qty_out'] ?></td>
                            <td class="cell-actions small"><?= (int) $item['qty_in'] ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="section-label">Rincian batch asal (FIFO)</div>
            <div class="table-wrap">
                <table class="table table--compact">
                    <thead>
                        <tr><th>SKU</th><th>Batch</th><th>Selesai</th>
                            <th>Lokasi</th><th class="cell-actions">Arah</th><th class="cell-actions">Qty</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($batches as $batch): ?>
                        <tr>
                            <td><code><?= e((string) $batch['sku_code']) ?></code></td>
                            <td><code><?= e((string) ($batch['batch_code'] ?? '—')) ?></code></td>
                            <td class="small"><?= e(fmt_date($batch['completed_at'] ?? $batch['batch_date'])) ?></td>
                            <td class="small"><?= e(stock_location_label((string) $batch['location'])) ?></td>
                            <td class="cell-actions small"><?= stock_movement_badge(
                                $batch['direction'] === 'OUT' ? 'TRANSFER_OUT' : 'TRANSFER_IN') ?></td>
                            <td class="cell-actions"><strong><?= (int) $batch['qty'] ?></strong></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if (!empty($view['note'])): ?>
                <div class="auth-note"><?= icon('info', 16) ?><div><?= e((string) $view['note']) ?></div></div>
            <?php endif; ?>
            <p class="small muted">Dokumen transfer tidak bisa diubah atau dihapus. Bila ada kekeliruan,
                koreksi dilakukan lewat <a href="<?= e(url('inventory.stock')) ?>">Penyesuaian Stok</a>
                di lokasi yang salah, dengan alasan dan tercatat di audit.</p>
        </div>
    </section>
<?php endif; ?>

<section class="panel" style="margin-top:18px;">
    <div class="panel__head">
        <div>
            <div class="panel__title">Riwayat transfer</div>
            <div class="panel__sub"><?= $total ?> dokumen · tidak bisa dihapus</div>
        </div>
    </div>
    <div class="panel__body panel__body--tight" style="border-bottom:1px solid var(--border);">
        <form method="get" action="index.php" class="filter-bar">
            <input type="hidden" name="r" value="inventory.stock">
            <input type="hidden" name="tab" value="transfer">
            <div class="field">
                <label for="t-q">Cari</label>
                <input class="input" type="text" id="t-q" name="tq" value="<?= e($filters['q']) ?>"
                       placeholder="Nomor transfer / SKU / produk">
            </div>
            <div class="field">
                <label for="t-from">Dari tanggal</label>
                <input class="input" type="date" id="t-from" name="from" value="<?= e($period['from']) ?>">
            </div>
            <div class="field">
                <label for="t-to">Sampai tanggal</label>
                <input class="input" type="date" id="t-to" name="to" value="<?= e($period['to']) ?>">
            </div>
            <button class="btn btn--ghost" type="submit"><?= icon('search', 15) ?> Terapkan</button>
            <?php if (array_filter($filters)): ?>
                <a class="btn btn--link" href="<?= e(url('inventory.stock', ['tab' => 'transfer'])) ?>">Reset</a>
            <?php endif; ?>
        </form>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th>Nomor</th><th>Tanggal</th><th>Lokasi</th>
                    <th class="cell-actions">SKU</th><th class="cell-actions">Total pcs</th>
                    <th>Oleh</th><th class="cell-actions"></th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$transfers): ?>
                <?php render_empty_row(7, 'Belum ada transfer',
                    $canCreate ? 'Buat transfer pertama lewat formulir di atas.' : 'Belum ada dokumen transfer.'); ?>
            <?php endif; ?>
            <?php foreach ($transfers as $row): ?>
                <tr>
                    <td><code><?= e((string) $row['code']) ?></code>
                        <?php if (!empty($row['note'])): ?>
                            <div class="small muted"><?= e((string) $row['note']) ?></div>
                        <?php endif; ?></td>
                    <td class="small"><?= e(fmt_date((string) $row['transfer_date'])) ?></td>
                    <td class="small"><?= e(stock_location_label((string) $row['from_location'])) ?> →
                        <?= e(stock_location_label((string) $row['to_location'])) ?></td>
                    <td class="cell-actions small"><?= (int) $row['sku_count'] ?></td>
                    <td class="cell-actions small"><strong><?= (int) $row['total_qty'] ?></strong></td>
                    <td class="small muted"><?= e((string) ($row['created_by_name'] ?? '—')) ?></td>
                    <td class="cell-actions">
                        <a class="btn btn--ghost btn--sm"
                           href="<?= e(url('inventory.stock', ['tab' => 'transfer', 'view' => $row['id']])) ?>">Detail</a>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php
    render_pagination('inventory.stock', $pager['page'], $pager['pages'], $total,
        array_filter(['tab' => 'transfer', 'tq' => $filters['q'] ?: null,
            'from' => $period['from'] ?: null, 'to' => $period['to'] ?: null]));
    ?>
</section>
<?php
layout_app_end();

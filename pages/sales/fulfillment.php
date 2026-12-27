<?php
/**
 * Pengiriman / Penyerahan (S7) — antrean + aksi serah barang.
 *
 * Halaman ini SATU-SATUNYA tempat stok keluar untuk penjualan: `sales_ship_order()`
 * memakai FIFO per lokasi sumber pesanan dan menyimpan snapshot HPP per batch.
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

$canShip = can('sales.fulfillment', 'EDIT') || can('sales.fulfillment', 'CREATE');
$canBulk = sales_source_bulk_can_write();
$bulkPreview = null;   // diisi bila operator menekan "Pratinjau" (tidak menulis apa pun)
$bulkForm = ['order_ids' => [], 'location' => '', 'reason' => ''];

$backTo = static function (array $params = []): never {
    redirect_to('sales.fulfillment', $params);
};

if (is_post()) {
    csrf_guard();
    $action = (string) input('action', '');
    $orderId = (int) input('order_id', '0');
    $keep = $orderId > 0 ? ['view' => $orderId] : [];

    try {
        if ($action === 'ship') {
            require_permission('sales.fulfillment', 'EDIT');
            $result = sales_ship_order($orderId);

            flash('success', 'Barang diserahkan: ' . $result['consumed'] . ' SKU, '
                . $result['batches'] . ' batch (FIFO). HPP '
                . ($result['hpp_available'] ? fmt_minor($result['hpp_total_minor']) : 'BELUM TERSEDIA')
                . '. Stok sudah berkurang, pesanan tidak bisa dikirim ulang.');
            $backTo($keep);
        }

        if ($action === 'status') {
            require_permission('sales.fulfillment', 'EDIT');
            $to = strtoupper((string) input('to', ''));
            sales_set_status($orderId, $to);
            flash('success', 'Status diubah menjadi ' . sales_status_label($to) . '.');
            $backTo($keep);
        }

        if ($action === 'bulk_location_preview' || $action === 'bulk_location_apply') {
            require_permission('sales.fulfillment', 'EDIT');
            if (!sales_source_bulk_can_write()) {
                throw new SalesException('Koreksi sumber stok massal hanya untuk OWNER/ADMIN.');
            }
            $ids = $_POST['order_ids'] ?? [];
            $ids = is_array($ids) ? $ids : [];
            $loc = (string) input('location', '');
            $rsn = (string) input('reason', '');

            if ($action === 'bulk_location_preview') {
                // READ-ONLY: hanya menghitung — halaman tetap dirender dengan panel pratinjau.
                $bulkPreview = sales_source_bulk_preview($ids, $loc);
                $bulkForm = ['order_ids' => $ids, 'location' => $loc, 'reason' => $rsn];
            } else {
                $result = sales_source_bulk_correct($ids, $loc, $rsn);
                flash('success', 'Koreksi sumber stok massal: ' . $result['affected']
                    . ' pesanan → ' . $result['label'] . ' (' . count($result['skus']) . ' SKU). '
                    . 'Tidak ada stok yang bergerak — stok berkurang nanti saat barang diserahkan.');
                $backTo([]);
            }
        }

        if ($action === 'correct_location') {
            require_permission('sales.fulfillment', 'EDIT');
            $result = sales_correct_source_location(
                $orderId,
                (string) input('location', ''),
                (string) input('reason', '')
            );
            flash('success', 'Sumber stok pesanan dikoreksi: '
                . stock_location_label($result['from']) . ' → ' . stock_location_label($result['to'])
                . '. Tidak ada stok yang bergerak — stok berkurang nanti saat barang diserahkan.'
                . ($result['preview']['enough'] ? ''
                    : ' Perhatian: stok ' . stock_location_label($result['to']) . ' belum cukup untuk SKU '
                      . implode(', ', $result['preview']['short_skus']) . '.'));
            $backTo($keep);
        }
    } catch (SalesException $e) {
        flash('error', $e->getMessage());
        $backTo($keep);
    } catch (StockException $e) {
        flash('error', $e->getMessage());
        $backTo($keep);
    } catch (Throwable $e) {
        error_log('[MOONCALLS NEXT] fulfillment: ' . $e->getMessage());
        flash('error', 'Penyerahan gagal diproses. Tidak ada stok yang keluar.');
        $backTo($keep);
    }

    if ($bulkPreview === null) {
        flash('error', 'Aksi tidak dikenali.');
        $backTo([]);
    }
}

$filters = ['q' => filter_value('q')];
$queueTotal = (int) sales_fulfillment_queue($filters, 1, 0)['total'];
$queuePager = paginate($queueTotal, 30);
$queue = sales_fulfillment_queue($filters, $queuePager['perPage'], $queuePager['offset']);

$viewId = (int) input('view', '0');
$view = $viewId > 0 ? sales_order_find($viewId) : null;
$viewItems = $view ? sales_order_items($viewId) : [];

// Ketersediaan stok per SKU pada lokasi sumber pesanan (informasi, bukan reservasi).
$availability = [];
foreach ($viewItems as $item) {
    $availability[(int) $item['sku_id']] = stock_balance(
        (int) $item['sku_id'],
        (string) $view['source_location']
    );
}

$pageTitle    = 'Pengiriman';
$pageSubtitle = 'Penjualan & Marketplace';
layout_app_start($pageTitle, $pageSubtitle);
?>
<div class="page-intro">
    <span class="section-label">Penjualan &amp; Marketplace</span>
    <h1>Pengiriman / Penyerahan</h1>
    <p>Di sinilah stok <strong>benar-benar keluar</strong>. Pengeluaran memakai FIFO dari batch
        tertua pada <strong>lokasi sumber</strong> pesanan (HomeStore hanya dari stok HomeStore),
        dan HPP setiap batch di-<em>snapshot</em> saat itu juga. Tidak ada reservasi stok:
        stok baru berkurang ketika barang diserahkan.</p>
</div>

<?php if (!$canShip): ?>
    <div class="alert alert--info"><?= icon('info', 16) ?>
        <div>Role Anda hanya dapat melihat antrean pengiriman. Penyerahan barang memerlukan izin
            Ubah pada modul Pengiriman.</div></div>
<?php endif; ?>

<div class="kpi-grid">
    <?php
    $overview = sales_overview();
    stat_card('Antrean', (string) $queue['total'], 'dikonfirmasi / diproses', 'brand', 'box');
    stat_card('Sudah diserahkan', (string) $overview['shipped'], 'stok sudah keluar', 'ok', 'check');
    stat_card('Belum dibayar', fmt_minor($overview['remaining_total']), 'sisa tagihan', 'warn', 'cart');
    stat_card('Lewat tempo', (string) $overview['overdue'], 'reseller tempo', 'danger', 'clock');
    ?>
</div>


<?php if ($bulkPreview !== null): ?>
    <?php $bp = $bulkPreview; ?>
    <section class="panel" id="panel-bulk-preview" style="margin-bottom:18px;">
        <div class="panel__head">
            <div>
                <div class="panel__title">Pratinjau koreksi sumber stok massal
                    <?= $bp['can_apply'] ? badge('Siap diterapkan', 'ok') : badge('Tidak bisa diterapkan', 'danger') ?>
                </div>
                <div class="panel__sub">Belum ada yang diubah — periksa dulu, lalu tekan Terapkan.</div>
            </div>
        </div>
        <div class="panel__body stack stack--sm">
            <?php if ($bp['reason'] !== ''): ?>
                <div class="alert <?= $bp['enough'] ? 'alert--info' : 'alert--danger' ?>">
                    <?= icon('warn', 16) ?><div><?= e($bp['reason']) ?></div></div>
            <?php endif; ?>

            <div class="metrics">
                <?php
                metric('Pesanan dipilih', (string) $bp['total_selected']);
                metric('Akan diubah', (string) count($bp['affected']), '→ ' . $bp['label']);
                metric('Dilewati', (string) count($bp['skipped']), 'tidak memenuhi syarat');
                metric('SKU terdampak', (string) count($bp['skus']));
                metric('Total qty', (string) $bp['total_qty'] . ' pcs');
                ?>
            </div>

            <?php if ($bp['skus']): ?>
                <div class="table-wrap">
                    <table class="table table--compact">
                        <thead><tr><th>SKU</th><th>Produk</th>
                            <th class="cell-actions">Butuh</th>
                            <th class="cell-actions">Stok <?= e($bp['label']) ?></th>
                            <th>Kecukupan</th></tr></thead>
                        <tbody>
                        <?php foreach ($bp['skus'] as $sk): ?>
                            <tr>
                                <td><code><?= e((string) $sk['sku']) ?></code></td>
                                <td class="small"><?= e((string) $sk['product']) ?></td>
                                <td class="cell-actions"><?= (int) $sk['qty'] ?></td>
                                <td class="cell-actions"><?= (int) $sk['available'] ?></td>
                                <td><?= $sk['enough'] ? badge('Cukup', 'ok') : badge('Kurang', 'danger') ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <?php if ($bp['skipped']): ?>
                <details class="inline-details">
                    <summary><?= count($bp['skipped']) ?> pesanan dilewati — lihat daftar</summary>
                    <div class="table-wrap" style="margin-top:8px;">
                        <table class="table table--compact">
                            <thead><tr><th>Nomor</th><th>Alasan</th></tr></thead>
                            <tbody>
                            <?php foreach ($bp['skipped'] as $sk): ?>
                                <tr><td class="small"><code><?= e((string) $sk['number']) ?></code></td>
                                    <td class="small"><?= e((string) $sk['reason']) ?></td></tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </details>
            <?php endif; ?>

            <?php if ($bp['can_apply']): ?>
                <form method="post" action="<?= e(url('sales.fulfillment')) ?>" class="row row--wrap"
                      style="margin:0;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="bulk_location_apply">
                    <input type="hidden" name="location" value="<?= e((string) $bp['location']) ?>">
                    <input type="hidden" name="reason" value="<?= e((string) $bulkForm['reason']) ?>">
                    <?php foreach ($bp['affected'] as $af): ?>
                        <input type="hidden" name="order_ids[]" value="<?= (int) $af['id'] ?>">
                    <?php endforeach; ?>
                    <button class="btn btn--primary" type="submit"
                            data-confirm="Terapkan koreksi sumber stok ke <?= count($bp['affected']) ?> pesanan? Tidak ada stok yang bergerak — hanya lokasi sumber yang berubah dan dicatat di log aktivitas.">
                        <?= icon('check', 15) ?> Terapkan ke <?= count($bp['affected']) ?> pesanan
                    </button>
                    <a class="btn btn--ghost" href="<?= e(url('sales.fulfillment')) ?>">Batal</a>
                </form>
            <?php else: ?>
                <div class="row row--wrap">
                    <a class="btn btn--ghost" href="<?= e(url('sales.fulfillment')) ?>">Kembali</a>
                </div>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>

<div class="grid grid--sidebar">
    <section class="panel">
        <div class="panel__head">
            <div>
                <div class="panel__title">Antrean pengiriman</div>
                <div class="panel__sub"><?= $queue['total'] ?> pesanan menunggu penyerahan</div>
            </div>
        </div>
        <div class="panel__body panel__body--tight" style="border-bottom:1px solid var(--border);">
            <?php render_filters('sales.fulfillment', [
                ['key' => 'q', 'label' => 'Cari', 'placeholder' => 'Nomor pesanan / pembeli'],
            ], $filters); ?>
        </div>
        <?php if ($canBulk): ?>
        <form method="post" action="<?= e(url('sales.fulfillment')) ?>" id="bulk-location-form" novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="bulk_location_preview">
        <?php endif; ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <?php if ($canBulk): ?>
                            <th style="width:34px;"><input type="checkbox" data-check-all
                                    aria-label="Pilih semua pesanan yang bisa dikoreksi"></th>
                        <?php endif; ?>
                        <th>Nomor</th><th>Tanggal</th><th>Kategori</th><th>Pembeli</th>
                        <th class="cell-actions">Qty</th><th>Status</th><th>Stok dari</th>
                        <th class="cell-actions"></th></tr>
                </thead>
                <tbody>
                <?php if (!$queue['rows']): ?>
                    <?php render_empty_row($canBulk ? 9 : 8, 'Tidak ada pesanan menunggu',
                        'Konfirmasi pesanan di Penjualan Offline agar masuk antrean pengiriman.'); ?>
                <?php endif; ?>
                <?php foreach ($queue['rows'] as $row): ?>
                    <?php $editableLoc = sales_source_location_editable($row); ?>
                    <tr>
                        <?php if ($canBulk): ?>
                            <td>
                                <?php if ($editableLoc): ?>
                                    <input type="checkbox" name="order_ids[]"
                                           value="<?= (int) $row['id'] ?>"
                                           aria-label="Pilih <?= e((string) $row['number']) ?>">
                                <?php else: ?>
                                    <span class="muted" title="Sudah diserahkan / ada pergerakan stok">—</span>
                                <?php endif; ?>
                            </td>
                        <?php endif; ?>
                        <td><code><?= e((string) $row['number']) ?></code></td>
                        <td class="small"><?= e(fmt_date((string) $row['order_date'])) ?></td>
                        <td class="small"><?= e((string) ($row['category_name'] ?? '—')) ?></td>
                        <td class="small"><?= e((string) ($row['customer_name'] ?? '—')) ?></td>
                        <td class="cell-actions"><?= (int) $row['qty_total'] ?></td>
                        <td><?= sales_status_badge((string) $row['status']) ?></td>
                        <td class="small"><?= e(stock_location_label((string) $row['source_location'])) ?></td>
                        <td class="cell-actions">
                            <a class="btn btn--ghost btn--sm"
                               href="<?= e(url('sales.fulfillment', ['view' => $row['id']])) ?>">Buka</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php render_pagination('sales.fulfillment', $queuePager['page'], $queuePager['pages'],
            $queueTotal, array_filter(['q' => $filters['q'] ?: null])); ?>

        <?php if ($canBulk): ?>
            <div class="panel__body" style="border-top:1px solid var(--border);">
                <div class="section-label">Koreksi sumber stok massal (OWNER/ADMIN)</div>
                <p class="small muted" style="margin:0 0 10px;">
                    Centang pesanan yang belum diserahkan, lalu pilih lokasi tujuan. Pratinjau
                    memeriksa kecukupan stok <strong>gabungan</strong> seluruh pesanan terpilih —
                    bila ada SKU yang kurang, perubahan tidak diizinkan.
                </p>
                <div class="filter-bar" style="margin:0;">
                    <div class="field">
                        <label for="bulk-loc">Lokasi sumber baru</label>
                        <select class="select" id="bulk-loc" name="location">
                            <?php foreach (stock_locations() as $code => $labelText): ?>
                                <option value="<?= e($code) ?>"><?= e($labelText) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field" style="flex:2 1 260px;">
                        <label for="bulk-reason">Alasan koreksi <span class="text-danger">*</span></label>
                        <input class="input" type="text" id="bulk-reason" name="reason" maxlength="200"
                               value="<?= e((string) $bulkForm['reason']) ?>"
                               placeholder="mis. stok fisik berada di HomeStore" required>
                    </div>
                    <button class="btn btn--ghost" type="submit">
                        <?= icon('search', 15) ?> Pratinjau dampak
                    </button>
                </div>
            </div>
        </form>
        <?php endif; ?>
    </section>

    <div class="stack">
        <section class="panel">
            <div class="panel__head">
                <div>
                    <div class="panel__title">Cara kerja</div>
                    <div class="panel__sub">Agar stok tidak keluar dua kali</div>
                </div>
            </div>
            <div class="panel__body stack stack--sm">
                <div class="alert alert--info"><?= icon('info', 16) ?>
                    <div>Status <strong>Diproses → Diserahkan</strong> hanya bisa sekali. Bila stok
                        kurang, penyerahan ditolak dan <strong>tidak ada</strong> barang yang keluar
                        (tidak ada pengeluaran sebagian).</div></div>
                <ul class="small muted">
                    <li>HomeStore → hanya stok HomeStore. Transfer dulu dari Gudang bila kurang.</li>
                    <li>Kategori lain → stok Gudang (atau lokasi yang diatur di kategorinya).</li>
                    <li>Pembayaran tidak memengaruhi stok; pengiriman tidak memengaruhi status bayar.</li>
                </ul>
            </div>
        </section>
    </div>
</div>

<?php if ($view): ?>
    <?php
    $isProcessing = $view['status'] === 'PROCESSING';
    $isShipped = $view['shipped_at'] !== null;
    $shortage = false;
    $shortSkus = [];
    $shortSkusAvailableElsewhere = [];
    $location = (string) $view['source_location'];
    $otherSide = $location === 'HOMESTORE' ? 'WAREHOUSE' : 'HOMESTORE';
    foreach ($viewItems as $item) {
        $available = $availability[(int) $item['sku_id']] ?? 0;
        if ($available < (int) $item['qty']) {
            $shortage = true;
            $shortSkus[] = (string) $item['sku_code'];
            if (stock_balance((int) $item['sku_id'], $otherSide) > 0) {
                $shortSkusAvailableElsewhere[] = (string) $item['sku_code'];
            }
        }
    }
    ?>
    <section class="panel" style="margin-top:18px;">
        <div class="panel__head">
            <div>
                <div class="panel__title">Pesanan <?= e((string) $view['number']) ?></div>
                <div class="panel__sub">
                    <?= e(fmt_date((string) $view['order_date'])) ?> ·
                    <?= e((string) ($view['category_name'] ?? '—')) ?> ·
                    stok dari <strong><?= e(stock_location_label($location)) ?></strong> ·
                    <?= sales_status_badge((string) $view['status']) ?>
                </div>
            </div>
            <div class="panel__actions">
                <?php if ($isProcessing && $canShip): ?>
                    <form method="post" action="<?= e(url('sales.fulfillment', ['view' => $view['id']])) ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="ship">
                        <input type="hidden" name="order_id" value="<?= (int) $view['id'] ?>">
                        <button class="btn btn--primary btn--sm" type="submit"
                                data-confirm="Serahkan barang sekarang? Stok akan berkurang (FIFO) dan HPP di-snapshot. Tindakan ini tidak bisa diulang.">
                            <?= icon('check', 15) ?> Serahkan / Kirim barang
                        </button>
                    </form>
                <?php endif; ?>
                <?php if ($view['status'] === 'CONFIRMED' && $canShip): ?>
                    <form method="post" action="<?= e(url('sales.fulfillment', ['view' => $view['id']])) ?>"
                          class="inline-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="status">
                        <input type="hidden" name="order_id" value="<?= (int) $view['id'] ?>">
                        <input type="hidden" name="to" value="PROCESSING">
                        <button class="btn btn--ghost btn--sm" type="submit">Tandai diproses</button>
                    </form>
                <?php endif; ?>
                <?php if ($isShipped && $view['status'] === 'SHIPPED' && $canShip): ?>
                    <form method="post" action="<?= e(url('sales.fulfillment', ['view' => $view['id']])) ?>"
                          class="inline-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="status">
                        <input type="hidden" name="order_id" value="<?= (int) $view['id'] ?>">
                        <input type="hidden" name="to" value="DELIVERED">
                        <button class="btn btn--ghost btn--sm" type="submit">Tandai diterima</button>
                    </form>
                <?php endif; ?>
                <a class="btn btn--ghost btn--sm"
                   href="<?= e(url('sales.offline', ['view' => $view['id']])) ?>">Lihat pesanan</a>
                <a class="btn btn--ghost btn--sm" href="<?= e(url('sales.fulfillment')) ?>">Tutup</a>
            </div>
        </div>
        <div class="panel__body stack">
            <?php if ($isShipped): ?>
                <div class="alert alert--success"><?= icon('check', 16) ?>
                    <div>Barang sudah diserahkan pada <?= e(fmt_datetime((string) $view['shipped_at'])) ?>.
                        Stok sudah berkurang dan tidak akan berkurang lagi. HPP snapshot:
                        <strong><?= (int) $view['hpp_available'] === 1
                            ? e(fmt_minor((int) $view['hpp_total_minor'])) : 'Belum tersedia' ?></strong>.
                    </div></div>
            <?php elseif ($shortage): ?>
                <div class="alert alert--danger"><?= icon('warn', 16) ?>
                    <div>Stok <strong><?= e(stock_location_label($location)) ?></strong> tidak mencukupi
                        untuk: <?= e(implode(', ', $shortSkus)) ?>. Penyerahan akan ditolak sampai
                        stoknya cukup.
                        <?php if ($shortSkusAvailableElsewhere): ?>
                            SKU <?= e(implode(', ', $shortSkusAvailableElsewhere)) ?> masih ada di
                            <?= e(stock_location_label($otherSide)) ?> — pindahkan lebih dulu lewat
                            menu <strong>Stok</strong> (atau koreksi sumber stok pesanan di bawah).
                        <?php endif; ?>
                        <?php
                        $nowhere = array_values(array_diff($shortSkus, $shortSkusAvailableElsewhere));
                        if ($nowhere):
                            ?>
                            SKU <?= e(implode(', ', $nowhere)) ?> <strong>tidak tersedia di kedua
                            lokasi</strong> — perlu produksi/pembelian baru; stok tidak dikarang
                            oleh sistem.
                        <?php endif; ?>
                    </div></div>
            <?php elseif (!$isProcessing): ?>
                <div class="alert alert--info"><?= icon('info', 16) ?>
                    <div>Pesanan masih <strong><?= e(sales_status_label((string) $view['status'])) ?></strong>.
                        Tandai <strong>Diproses</strong> dulu, baru barang bisa diserahkan.</div></div>
            <?php endif; ?>

            <div class="section-label">Barang yang akan keluar</div>
            <div class="table-wrap">
                <table class="table table--compact">
                    <thead>
                        <tr><th>SKU</th><th>Produk</th><th>Warna / Ukuran</th>
                            <th class="cell-actions">Diminta</th>
                            <th class="cell-actions">Stok <?= e(stock_location_label($location)) ?></th>
                            <th>Kecukupan</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($viewItems as $item): ?>
                        <?php
                        $available = $availability[(int) $item['sku_id']] ?? 0;
                        $enough = $available >= (int) $item['qty'];
                        ?>
                        <tr>
                            <td><code><?= e((string) $item['sku_code']) ?></code></td>
                            <td class="small"><?= e((string) $item['product_name']) ?></td>
                            <td class="small"><?= e($item['color'] !== '' ? (string) $item['color'] : '—') ?>
                                / <?= e($item['size'] !== '' ? (string) $item['size'] : '—') ?></td>
                            <td class="cell-actions"><?= (int) $item['qty'] ?></td>
                            <td class="cell-actions"><strong><?= $available ?></strong></td>
                            <td><?= $enough ? badge('Cukup', 'ok') : badge('Kurang', 'danger') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="small muted">Angka stok di atas hanya informasi — tidak ada reservasi.
                Pengurangan terjadi di dalam satu transaksi saat tombol serah ditekan.</p>

            <?php
            // Koreksi sumber stok: HANYA untuk pesanan yang belum menyerahkan barang.
            $correctionAllowed = sales_source_location_editable($view);
            $otherLocation = $location === 'HOMESTORE' ? 'WAREHOUSE' : 'HOMESTORE';
            $otherPreview = sales_source_correction_preview($view, $otherLocation);
            ?>
            <?php if ($canShip && $correctionAllowed): ?>
                <div class="divider"></div>
                <div class="section-label">Koreksi sumber stok</div>
                <p class="small muted" style="margin:0;">
                    Pesanan ini belum menyerahkan barang, jadi lokasi sumbernya masih bisa
                    diselaraskan dengan lokasi stok yang sebenarnya. Koreksi
                    <strong>tidak menggerakkan stok</strong> dan tidak mengubah nominal atau
                    pembayaran — stok tetap berkurang saat barang diserahkan.
                </p>
                <form method="post" action="<?= e(url('sales.fulfillment', ['view' => $view['id']])) ?>"
                      class="filter-bar" style="margin:0;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="correct_location">
                    <input type="hidden" name="order_id" value="<?= (int) $view['id'] ?>">
                    <div class="field">
                        <label for="corr-loc">Sumber stok baru</label>
                        <select class="select" id="corr-loc" name="location">
                            <?php foreach (stock_locations() as $code => $labelText): ?>
                                <?php if ($code === $location) { continue; } ?>
                                <option value="<?= e($code) ?>" <?= $code === $otherLocation ? 'selected' : '' ?>>
                                    <?= e($labelText) ?><?= $code === $otherLocation
                                        ? ' — tersedia ' . count(array_filter($otherPreview['items'], fn($i) => $i['enough']))
                                          . '/' . count($otherPreview['items']) . ' SKU' : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field" style="flex:2 1 260px;">
                        <label for="corr-reason">Alasan koreksi <span class="text-danger">*</span></label>
                        <input class="input" type="text" id="corr-reason" name="reason" maxlength="200"
                               placeholder="mis. stok sudah dipindah ke HomeStore" required>
                    </div>
                    <button class="btn btn--ghost" type="submit"
                            data-confirm="Koreksi sumber stok pesanan ini? Tidak ada stok yang bergerak; hanya lokasi sumber yang berubah dan tercatat di log aktivitas.">
                        <?= icon('check', 15) ?> Koreksi sumber stok
                    </button>
                </form>
                <?php if (!$otherPreview['enough']): ?>
                    <div class="alert alert--warning" style="margin:0;">
                        <?= icon('warn', 16) ?>
                        <div>Setelah dikoreksi ke <?= e($otherPreview['label']) ?>, SKU berikut belum
                            tercukupi sehingga penyerahan masih akan ditolak:
                            <strong><?= e(implode(', ', $otherPreview['short_skus'])) ?></strong>.
                            Stoknya tidak dikarang — perlu transfer/produksi, atau pesanan ini
                            dibatalkan/disesuaikan.</div>
                    </div>
                <?php endif; ?>
            <?php elseif ($canShip && !$correctionAllowed && !$isShipped): ?>
                <p class="small muted">Sumber stok terkunci karena pesanan ini sudah memiliki
                    pergerakan stok.</p>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>
<?php
layout_app_end();

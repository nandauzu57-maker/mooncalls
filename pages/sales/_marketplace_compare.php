<?php
/**
 * PANEL KOREKSI (Tahap C — STAGING).
 * Menampilkan data asli vs operasional + form koreksi + riwayat.
 *
 * Variabel: $view (sales_orders), $viewItems (sales_order_items)
 *
 * Keamanan: form hanya dirender bila fitur aktif DAN pengguna OWNER/ADMIN.
 * Setiap penyimpanan lewat marketplace_correction_apply() (satu transaksi + guard).
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

$mktChannel = (string) ($view['channel'] ?? '');
if (!in_array($mktChannel, ['SHOPEE', 'TIKTOKSHOP'], true)) {
    return;
}

$mktOrderId   = (int) $view['id'];
$mktPairs     = marketplace_order_comparison($mktOrderId);
$mktSources   = marketplace_order_source_rows($mktOrderId);
$mktHistory   = marketplace_correction_history($mktOrderId);
$mktFeatureOn = marketplace_correction_enabled();
$mktCanWrite  = $mktFeatureOn && marketplace_correction_can_write();
$mktItems     = sales_order_items($mktOrderId);
$mktStockOut  = marketplace_correction_has_stock_movement($mktOrderId);
$mktChannelLabel = marketplace_channel_label($mktChannel);

// Pratinjau (dari POST ?preview=1) — hanya MENGHITUNG, tidak menulis.
$mktPreview = null;
if ($mktCanWrite && isset($_POST['mkt_preview']) && (string) $_POST['mkt_preview'] === '1') {
    $pvField = strtoupper((string) ($_POST['field'] ?? ''));
    $pvItem  = (int) ($_POST['item_id'] ?? 0);
    $pvChanges = $pvField === 'QTY'
        ? ['qty' => (int) ($_POST['qty'] ?? 0)]
        : ['sku_id' => (int) ($_POST['sku_id'] ?? 0)];
    $mktPreview = marketplace_correction_preview($mktOrderId, $pvItem, $pvField, $pvChanges);
    $mktPreview['item_id'] = $pvItem;
    $mktPreview['changes'] = $pvChanges;
}

$mktShow = static function ($v): string {
    $t = trim((string) $v);
    return $t === '' ? '—' : $t;
};
$mktSrcVal = static function (array $row, string $field): string {
    $direct = trim((string) ($row[$field] ?? ''));
    if ($direct !== '') {
        return $direct;
    }
    $raw = json_decode((string) ($row['raw_json'] ?? ''), true);
    if (!is_array($raw)) {
        return '';
    }
    $aliases = [
        'external_order_id' => ['No. Pesanan', 'Nomor Pesanan', 'Order ID'],
        'product_name' => ['Nama Produk', 'Product Name'],
        'variant_name' => ['Nama Variasi', 'Variasi', 'Variation'],
        'marketplace_sku' => ['SKU Induk', 'Nomor Referensi SKU', 'SKU'],
        'qty' => ['Jumlah', 'Quantity'],
        'price_minor' => ['Harga Awal', 'Harga Satuan'],
        'status_raw' => ['Status Pesanan', 'Status'],
    ];
    foreach ($aliases[$field] ?? [] as $k) {
        if (isset($raw[$k]) && trim((string) $raw[$k]) !== '') {
            return trim((string) $raw[$k]);
        }
    }

    return '';
};
?>
<div class="divider"></div>

<section class="panel" id="panel-koreksi">
    <div class="panel__head">
        <div>
            <div class="panel__title">
                Data Marketplace vs Data Operasional
                <span class="badge badge--muted"><?= e($mktChannelLabel) ?></span>
            </div>
            <div class="panel__sub">
                Data asli tidak pernah ditimpa. Koreksi hanya mengubah data operasional.
            </div>
        </div>
        <div class="panel__actions">
            <?php if (!$mktFeatureOn): ?>
                <span class="badge badge--info"><?= icon('lock', 13) ?> Mode baca saja — koreksi belum diaktifkan</span>
            <?php elseif (!$mktCanWrite): ?>
                <span class="badge badge--warn"><?= icon('lock', 13) ?> Koreksi hanya untuk OWNER/ADMIN</span>
            <?php else: ?>
                <span class="badge badge--ok"><?= icon('check', 13) ?> Koreksi aktif (staging)</span>
            <?php endif; ?>
        </div>
    </div>

    <div class="panel__body stack">

        <?php if ($mktStockOut): ?>
            <div class="alert alert--warning"><?= icon('warn', 16) ?>
                <div>Pesanan ini <strong>sudah mengeluarkan stok</strong>. Koreksi SKU dan jumlah
                    dikunci permanen. Perbaikan barang yang sudah keluar harus lewat
                    <strong>Retur &amp; Refund</strong>.</div></div>
        <?php endif; ?>

        <?php if ($mktPreview !== null): ?>
            <?php $pv = $mktPreview; ?>
            <div class="alert <?= ($pv['ok'] ?? false) ? 'alert--info' : 'alert--danger' ?>">
                <?= icon(($pv['ok'] ?? false) ? 'info' : 'warn', 16) ?>
                <div>
                    <strong>Pratinjau koreksi (belum disimpan)</strong><br>
                    Hasil pemeriksaan: <strong><?= e((string) ($pv['guard']['result'] ?? '—')) ?></strong>
                    <?php if (!empty($pv['guard']['reasons'])): ?>
                        — <?= e(implode(' ', array_slice($pv['guard']['reasons'], 0, 2))) ?>
                    <?php endif; ?>
                    <br>
                    Total pesanan: <?= e(fmt_minor((int) ($pv['impact']['totals']['before']['total_minor'] ?? 0))) ?>
                    → <strong><?= e(fmt_minor((int) ($pv['impact']['totals']['after']['total_minor'] ?? 0))) ?></strong>
                    · Qty: <?= (int) ($pv['impact']['totals']['before']['qty_total'] ?? 0) ?>
                    → <strong><?= (int) ($pv['impact']['totals']['after']['qty_total'] ?? 0) ?></strong>
                    <br>
                    Stok keluar: <?= ($pv['impact']['stock']['moved'] ?? false) ? 'YA (ditolak)' : 'belum' ?>
                    · Snapshot HPP: <?= (int) ($pv['impact']['hpp']['snapshot_rows'] ?? 0) ?>
                    · Pembayaran: <?= e(fmt_minor((int) ($pv['impact']['payment']['paid_minor'] ?? 0))) ?>
                </div>
            </div>
        <?php endif; ?>

        <div class="grid grid--2">
            <!-- DATA ASLI -->
            <section class="panel">
                <div class="panel__head">
                    <div><div class="panel__title">Data asli marketplace</div>
                        <div class="panel__sub">Sesuai file impor — tidak dapat diubah</div></div>
                    <div class="panel__actions"><?= badge('Sumber', 'info') ?></div>
                </div>
                <div class="table-wrap">
                    <table class="table table--compact">
                        <thead><tr><th>#</th><th>Produk asli</th><th>Variasi</th>
                            <th>SKU mkt</th><th class="cell-actions">Qty</th></tr></thead>
                        <tbody>
                        <?php if (!$mktSources): ?>
                            <?php render_empty_row(5, 'Tidak ada baris sumber'); ?>
                        <?php endif; ?>
                        <?php foreach ($mktSources as $i => $src): ?>
                            <?php $srcSku = $mktSrcVal($src, 'marketplace_sku'); ?>
                            <tr>
                                <td class="small muted">#<?= (int) ($i + 1) ?></td>
                                <td class="small"><?= e($mktShow($mktSrcVal($src, 'product_name'))) ?></td>
                                <td class="small"><?= e($mktShow($mktSrcVal($src, 'variant_name'))) ?></td>
                                <td class="small">
                                    <?php if ($srcSku === ''): ?>
                                        <span class="badge badge--warn">kosong</span>
                                    <?php else: ?><code><?= e($srcSku) ?></code><?php endif; ?>
                                </td>
                                <td class="cell-actions"><?= e($mktShow($src['qty'] ?? '')) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- DATA OPERASIONAL + FORM KOREKSI -->
            <section class="panel">
                <div class="panel__head">
                    <div><div class="panel__title">Data operasional MOONCALLS</div>
                        <div class="panel__sub">Yang dipakai stok, HPP, dan laporan</div></div>
                    <div class="panel__actions"><?= badge('Internal', 'purple') ?></div>
                </div>
                <div class="table-wrap">
                    <table class="table table--compact">
                        <thead><tr><th>#</th><th>Produk internal</th><th>SKU</th>
                            <th>Warna/ukuran</th><th class="cell-actions">Qty</th></tr></thead>
                        <tbody>
                        <?php if (!$mktItems): ?>
                            <?php render_empty_row(5, 'Belum ada baris operasional'); ?>
                        <?php endif; ?>
                        <?php foreach ($mktItems as $i => $it): ?>
                            <tr>
                                <td class="small muted">#<?= (int) ($i + 1) ?></td>
                                <td class="small"><?= e((string) $it['product_name']) ?></td>
                                <td class="small"><code><?= e((string) $it['sku_code']) ?></code></td>
                                <td class="small"><?= e($it['color'] ?: '—') ?> / <?= e($it['size'] ?: '—') ?></td>
                                <td class="cell-actions"><?= (int) $it['qty'] ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>

        <?php if ($mktCanWrite && !$mktStockOut && $mktItems): ?>
            <div class="divider"></div>
            <div class="section-label">Koreksi data</div>
            <?php
            $skuOptions = db_all(
                "SELECT s.id, s.code, p.name AS product_name, v.color, v.size
                   FROM skus s JOIN products p ON p.id=s.product_id
                   JOIN product_variants v ON v.id=s.variant_id
                  WHERE s.status='ACTIVE' ORDER BY p.name, v.size"
            );
            ?>
            <?php foreach ($mktItems as $idx => $it): ?>
                <?php $hasHpp = marketplace_correction_has_hpp_snapshot((int) $it['id']); ?>
                <div class="panel" style="margin:0;">
                    <div class="panel__head">
                        <div>
                            <div class="panel__title">Baris #<?= (int) ($idx + 1) ?> ·
                                <code><?= e((string) $it['sku_code']) ?></code> · qty <?= (int) $it['qty'] ?></div>
                            <div class="panel__sub">
                                <?= e((string) $it['product_name']) ?> ·
                                <?= e($it['color'] ?: '—') ?> / <?= e($it['size'] ?: '—') ?>
                                <?php if ($hasHpp): ?> · <?= badge('snapshot HPP', 'warn') ?><?php endif; ?>
                            </div>
                        </div>
                        <div class="panel__actions">
                            <?= $hasHpp ? badge('Terkunci (HPP)', 'warn') : badge('Bisa dikoreksi', 'ok') ?>
                        </div>
                    </div>
                    <?php if (!$hasHpp): ?>
                        <div class="panel__body">
                            <div class="grid grid--2">
                                <!-- Koreksi SKU -->
                                <form method="post" action="<?= e(url('sales.offline', ['view' => $mktOrderId])) ?>"
                                      class="stack stack--sm" style="margin:0;">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="mkt_correct">
                                    <input type="hidden" name="order_id" value="<?= $mktOrderId ?>">
                                    <input type="hidden" name="item_id" value="<?= (int) $it['id'] ?>">
                                    <input type="hidden" name="field" value="SKU">
                                    <div class="field">
                                        <label for="sku-<?= (int) $it['id'] ?>">Koreksi SKU / variasi</label>
                                        <select class="select" id="sku-<?= (int) $it['id'] ?>" name="sku_id">
                                            <option value="0">— pilih SKU tujuan —</option>
                                            <?php foreach ($skuOptions as $opt): ?>
                                                <option value="<?= (int) $opt['id'] ?>"
                                                    <?= (int) $opt['id'] === (int) $it['sku_id'] ? 'selected' : '' ?>>
                                                    <?= e($opt['code']) ?> · <?= e($opt['product_name']) ?>
                                                    · <?= e($opt['color']) ?>/<?= e($opt['size']) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="field">
                                        <label for="rs-<?= (int) $it['id'] ?>">Alasan <span class="text-danger">*</span></label>
                                        <input class="input" type="text" id="rs-<?= (int) $it['id'] ?>" name="reason"
                                               maxlength="200" required placeholder="mis. SKU marketplace kosong">
                                    </div>
                                    <div class="row row--wrap">
                                        <button class="btn btn--ghost btn--sm" type="submit" name="mkt_preview" value="1">
                                            <?= icon('search', 14) ?> Pratinjau</button>
                                        <button class="btn btn--primary btn--sm" type="submit"
                                                data-confirm="Simpan koreksi SKU? Riwayat lama tidak dihapus.">
                                            <?= icon('check', 14) ?> Simpan koreksi SKU</button>
                                    </div>
                                </form>

                                <!-- Koreksi QTY -->
                                <form method="post" action="<?= e(url('sales.offline', ['view' => $mktOrderId])) ?>"
                                      class="stack stack--sm" style="margin:0;">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="mkt_correct">
                                    <input type="hidden" name="order_id" value="<?= $mktOrderId ?>">
                                    <input type="hidden" name="item_id" value="<?= (int) $it['id'] ?>">
                                    <input type="hidden" name="field" value="QTY">
                                    <div class="field">
                                        <label for="q-<?= (int) $it['id'] ?>">Koreksi jumlah (sekarang <?= (int) $it['qty'] ?>)</label>
                                        <input class="input" type="number" min="1" step="1"
                                               id="q-<?= (int) $it['id'] ?>" name="qty"
                                               value="<?= (int) $it['qty'] ?>">
                                    </div>
                                    <div class="field">
                                        <label for="rq-<?= (int) $it['id'] ?>">Alasan <span class="text-danger">*</span></label>
                                        <input class="input" type="text" id="rq-<?= (int) $it['id'] ?>" name="reason"
                                               maxlength="200" required placeholder="mis. salah input jumlah">
                                    </div>
                                    <div class="row row--wrap">
                                        <button class="btn btn--ghost btn--sm" type="submit" name="mkt_preview" value="1">
                                            <?= icon('search', 14) ?> Pratinjau</button>
                                        <button class="btn btn--primary btn--sm" type="submit"
                                                data-confirm="Simpan koreksi jumlah? Ditolak bila sudah ada pembayaran.">
                                            <?= icon('check', 14) ?> Simpan koreksi jumlah</button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>

        <!-- RIWAYAT -->
        <div class="divider"></div>
        <div class="section-label">Riwayat koreksi</div>
        <?php if (!$mktHistory): ?>
            <div class="empty">
                <div class="empty__title">Belum ada koreksi</div>
                <div>Setiap koreksi tercatat permanen dan tidak bisa dihapus.</div>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table table--compact">
                    <thead><tr><th>Waktu</th><th>Oleh</th><th>Kolom</th>
                        <th>Sebelum</th><th>Sesudah</th><th>Alasan</th><th>Status</th></tr></thead>
                    <tbody>
                    <?php foreach ($mktHistory as $h): ?>
                        <tr>
                            <td class="small"><?= e(fmt_datetime((string) $h['created_at'])) ?></td>
                            <td class="small"><?= e($mktShow($h['created_by_name'] ?? 'sistem')) ?></td>
                            <td><code><?= e((string) $h['field']) ?></code></td>
                            <td class="small"><?= e($mktShow($h['value_before'])) ?></td>
                            <td class="small"><?= e($mktShow($h['value_after'])) ?></td>
                            <td class="small"><?= e((string) $h['reason']) ?></td>
                            <td><?= $h['status'] === 'REVERTED' ? badge('Dibatalkan', 'muted') : badge('Diterapkan', 'ok') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>

<?php
/**
 * PUSAT PEMETAAN SKU (v17) — satu halaman untuk OWNER/ADMIN.
 *
 * Menggantikan panel pemetaan lama (bukan halaman baru). Semua aksi lewat
 * fungsi domain resmi: marketplace_sku_map_save / _set_status,
 * marketplace_product_map_propose / _set_status.
 *
 * Tidak menebak pemetaan, tidak membuat SKU baru, tidak menyentuh data sumber.
 */
declare(strict_types=1);
if (!defined('APP_ROOT')) { http_response_code(404); exit; }

$mpChannel   = $marketplaceChannel;
$mpCanAct    = marketplace_correction_can_write();
$mpFilterCh  = (string) input('mch', '');
$mpFilterSt  = strtoupper((string) input('mst', ''));

$mpUnified   = marketplace_mapping_unified($mpFilterCh !== '' ? $mpFilterCh : null,
    $mpFilterSt !== '' ? $mpFilterSt : null);
$mpUnmapped  = marketplace_unmapped_product_variants($mpFilterCh !== '' ? $mpFilterCh : null);
$mpUnmappedSku = marketplace_unmapped_skus(null);
$mpHistory   = marketplace_mapping_history_list($mpFilterCh !== '' ? $mpFilterCh : null, 40);
$mpProducts  = marketplace_product_options();

$mpCounts = ['ACTIVE' => 0, 'PROPOSED' => 0, 'INACTIVE' => 0, 'OTHER' => 0];
foreach ($mpUnified as $m) {
    $st = $m['status'];
    if ($st === 'APPROVED' || $st === 'ACTIVE') { $mpCounts['ACTIVE']++; }
    elseif ($st === 'PROPOSED') { $mpCounts['PROPOSED']++; }
    elseif ($st === 'INACTIVE') { $mpCounts['INACTIVE']++; }
    else { $mpCounts['OTHER']++; }
}

/** Label & tone status. */
$mpStatusMeta = static function (string $status): array {
    return match ($status) {
        'APPROVED', 'ACTIVE' => ['Aktif', 'ok'],
        'PROPOSED'           => ['Menunggu persetujuan', 'warn'],
        'INACTIVE'           => ['Nonaktif', 'muted'],
        'REJECTED'           => ['Ditolak', 'danger'],
        default              => [$status, 'muted'],
    };
};
$mpChannelMeta = static function (string $ch): array {
    return $ch === 'SHOPEE'
        ? ['Shopee', 'info']
        : ['TikTok Shop', 'purple'];
};
?>
<div class="kpi-grid">
    <?php
    stat_card('Pemetaan aktif', (string) $mpCounts['ACTIVE'], 'dipakai saat impor', 'ok', 'check');
    stat_card('Menunggu persetujuan', (string) $mpCounts['PROPOSED'], 'belum dipakai', 'warn', 'clock');
    stat_card('Nonaktif', (string) $mpCounts['INACTIVE'], 'tidak dipakai, riwayat tetap', 'muted', 'close');
    stat_card('Belum dikenali', (string) count($mpUnmapped), 'produk+variasi di file impor', 'danger', 'warn');
    ?>
</div>

<?php if (!$mpCanAct): ?>
    <div class="alert alert--info"><?= icon('info', 16) ?>
        <div>Hanya <strong>OWNER</strong> dan <strong>ADMIN</strong> yang dapat mengubah pemetaan.
            Anda dapat melihat daftar dan statusnya.</div></div>
<?php endif; ?>

<!-- ============ 1. TAMBAH PEMETAAN ============ -->
<?php if ($mpCanAct): ?>
<section class="panel" id="panel-add-map">
    <div class="panel__head">
        <div>
            <div class="panel__title">Tambah pemetaan</div>
            <div class="panel__sub">Pilih marketplace → produk → varian. SKU internal terisi otomatis.</div>
        </div>
    </div>
    <div class="panel__body">
        <form method="post" action="<?= e(url($route, ['tab' => 'mapping'])) ?>" class="stack stack--sm" novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="map_add">

            <div class="form-grid form-grid--3">
                <div class="field">
                    <label for="ma-ch">Marketplace <span class="text-danger">*</span></label>
                    <select class="select" id="ma-ch" name="channel" required>
                        <option value="SHOPEE" <?= $mpChannel === 'SHOPEE' ? 'selected' : '' ?>>Shopee</option>
                        <option value="TIKTOKSHOP" <?= $mpChannel === 'TIKTOKSHOP' ? 'selected' : '' ?>>TikTok Shop</option>
                    </select>
                </div>
                <div class="field">
                    <label for="ma-mode">Identitas marketplace <span class="text-danger">*</span></label>
                    <select class="select" id="ma-mode" name="mode" data-map-mode>
                        <option value="SKU">Saya punya SKU marketplace (paling akurat)</option>
                        <option value="PRODUCT">File tanpa SKU → pakai produk + variasi</option>
                    </select>
                </div>
                <div class="field" data-map-sku-box>
                    <label for="ma-sku">SKU marketplace <span class="text-danger">*</span></label>
                    <input class="input" type="text" id="ma-sku" name="marketplace_sku" maxlength="120"
                           placeholder="mis. MC-PIN-002-HIT-M">
                </div>
            </div>

            <div class="form-grid form-grid--3" data-map-product-box hidden>
                <div class="field">
                    <label for="ma-prod">Nama produk di file marketplace <span class="text-danger">*</span></label>
                    <input class="input" type="text" id="ma-prod" name="product_label" maxlength="200"
                           placeholder="tempel persis seperti di file">
                </div>
                <div class="field">
                    <label for="ma-var">Variasi di file marketplace <span class="text-danger">*</span></label>
                    <input class="input" type="text" id="ma-var" name="variant_label" maxlength="60"
                           placeholder="MEDIUM / LARGE / XL">
                </div>
                <div class="field">
                    <label for="ma-conf">Kepastian</label>
                    <select class="select" id="ma-conf" name="confidence">
                        <option value="TINGGI">TINGGI</option>
                        <option value="SEDANG" selected>SEDANG</option>
                        <option value="RENDAH">RENDAH</option>
                    </select>
                </div>
            </div>

            <div class="form-grid form-grid--2">
                <div class="field">
                    <label for="ma-product">Produk internal MOONCALLS <span class="text-danger">*</span></label>
                    <select class="select" id="ma-product" name="product_id" data-map-product required>
                        <option value="">— pilih produk —</option>
                        <?php foreach ($mpProducts as $p): ?>
                            <option value="<?= (int) $p['id'] ?>"><?= e($p['name']) ?>
                                (<?= e($p['code']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label for="ma-skuid">Varian / SKU internal <span class="text-danger">*</span></label>
                    <select class="select" id="ma-skuid" name="sku_id" data-map-sku required
                            data-options-url="<?= e(url($route, ['tab' => 'mapping', 'variants_for' => '__ID__'])) ?>">
                        <option value="">— pilih produk dulu —</option>
                    </select>
                    <span class="hint" data-map-sku-hint>Memuat varian…</span>
                </div>
            </div>

            <div class="field">
                <label for="ma-note">Catatan (opsional)</label>
                <input class="input" type="text" id="ma-note" name="note" maxlength="200"
                       placeholder="mis. produk baru launching Desember">
            </div>

            <div class="row row--wrap">
                <button class="btn btn--primary" type="submit">
                    <?= icon('plus', 15) ?> Simpan sebagai menunggu persetujuan
                </button>
                <span class="small muted">Pemetaan baru <strong>belum aktif</strong> sampai disetujui.</span>
            </div>
        </form>
    </div>
</section>
<?php endif; ?>

<!-- ============ 2. DAFTAR PEMETAAN (Shopee + TikTok) ============ -->
<section class="panel" id="panel-map-list">
    <div class="panel__head">
        <div>
            <div class="panel__title">Daftar pemetaan
                <span class="badge badge--info"><?= count($mpUnified) ?></span></div>
            <div class="panel__sub">Shopee + TikTok Shop dalam satu daftar</div>
        </div>
    </div>
    <div class="panel__body panel__body--tight" style="border-bottom:1px solid var(--border);">
        <form method="get" action="index.php" class="filter-bar" style="margin:0;">
            <input type="hidden" name="r" value="<?= e($route) ?>">
            <input type="hidden" name="tab" value="mapping">
            <div class="field">
                <label for="mf-ch">Marketplace</label>
                <select class="select" id="mf-ch" name="mch">
                    <option value="">Semua</option>
                    <option value="SHOPEE" <?= $mpFilterCh === 'SHOPEE' ? 'selected' : '' ?>>Shopee</option>
                    <option value="TIKTOKSHOP" <?= $mpFilterCh === 'TIKTOKSHOP' ? 'selected' : '' ?>>TikTok Shop</option>
                </select>
            </div>
            <div class="field">
                <label for="mf-st">Status</label>
                <select class="select" id="mf-st" name="mst">
                    <option value="">Semua</option>
                    <?php foreach (['APPROVED' => 'Aktif', 'PROPOSED' => 'Menunggu',
                                        'INACTIVE' => 'Nonaktif', 'REJECTED' => 'Ditolak'] as $k => $v): ?>
                        <option value="<?= e($k) ?>" <?= $mpFilterSt === $k ? 'selected' : '' ?>><?= e($v) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button class="btn btn--ghost" type="submit"><?= icon('search', 15) ?> Terapkan</button>
            <?php if ($mpFilterCh !== '' || $mpFilterSt !== ''): ?>
                <a class="btn btn--link" href="<?= e(url($route, ['tab' => 'mapping'])) ?>">Reset</a>
            <?php endif; ?>
        </form>
    </div>
    <div class="table-wrap">
        <table class="table table--compact">
            <thead>
                <tr>
                    <th>Marketplace</th><th>Jenis</th><th>Identitas marketplace</th>
                    <th>SKU internal</th><th>Status</th><th class="cell-actions">Aksi</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$mpUnified): ?>
                <?php render_empty_row(6, 'Belum ada pemetaan',
                    'Tambahkan lewat form di atas. Pemetaan baru menunggu persetujuan.'); ?>
            <?php endif; ?>
            <?php foreach ($mpUnified as $m): ?>
                <?php
                [$stLabel, $stTone] = $mpStatusMeta((string) $m['status']);
                [$chLabel, $chTone] = $mpChannelMeta((string) $m['channel']);
                $isPending = $m['status'] === 'PROPOSED';
                $isActive  = in_array($m['status'], ['APPROVED', 'ACTIVE'], true);
                $isInactive = $m['status'] === 'INACTIVE';
                ?>
                <tr>
                    <td><?= badge($chLabel, $chTone) ?></td>
                    <td class="small muted"><?= e((string) $m['detail']) ?></td>
                    <td class="small"><code><?= e((string) $m['identity']) ?></code></td>
                    <td class="small">
                        <?php if ($m['sku_code'] !== ''): ?>
                            <code><?= e((string) $m['sku_code']) ?></code>
                            <div class="muted"><?= e((string) $m['sku_detail']) ?></div>
                        <?php else: ?>
                            <span class="muted">— belum dipilih —</span>
                        <?php endif; ?>
                    </td>
                    <td><?= badge($stLabel, $stTone) ?></td>
                    <td class="cell-actions">
                        <?php if (!$mpCanAct): ?>
                            <span class="muted small">—</span>
                        <?php else: ?>
                            <?php if ($isPending): ?>
                                <form method="post" action="<?= e(url($route, ['tab' => 'mapping'])) ?>" class="inline-form">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="map_decide">
                                    <input type="hidden" name="kind" value="<?= e((string) $m['kind']) ?>">
                                    <input type="hidden" name="map_id" value="<?= (int) $m['id'] ?>">
                                    <input type="hidden" name="decision" value="APPROVED">
                                    <button class="btn btn--primary btn--sm" type="submit"
                                            data-confirm="Setujui pemetaan ini? Setelah disetujui, baris impor akan memakainya.">
                                        Setujui</button>
                                </form>
                                <form method="post" action="<?= e(url($route, ['tab' => 'mapping'])) ?>" class="inline-form">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="map_decide">
                                    <input type="hidden" name="kind" value="<?= e((string) $m['kind']) ?>">
                                    <input type="hidden" name="map_id" value="<?= (int) $m['id'] ?>">
                                    <input type="hidden" name="decision" value="REJECTED">
                                    <button class="btn btn--ghost btn--sm" type="submit">Tolak</button>
                                </form>
                            <?php elseif ($isActive): ?>
                                <form method="post" action="<?= e(url($route, ['tab' => 'mapping'])) ?>" class="inline-form">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="map_decide">
                                    <input type="hidden" name="kind" value="<?= e((string) $m['kind']) ?>">
                                    <input type="hidden" name="map_id" value="<?= (int) $m['id'] ?>">
                                    <input type="hidden" name="decision" value="INACTIVE">
                                    <input type="hidden" name="note" value="Dinonaktifkan dari Pusat Pemetaan">
                                    <button class="btn btn--ghost btn--sm" type="submit"
                                            data-confirm="Nonaktifkan pemetaan ini? Riwayat tetap tersimpan dan bisa diaktifkan lagi.">
                                        Nonaktifkan</button>
                                </form>
                            <?php elseif ($isInactive): ?>
                                <form method="post" action="<?= e(url($route, ['tab' => 'mapping'])) ?>" class="inline-form">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="map_decide">
                                    <input type="hidden" name="kind" value="<?= e((string) $m['kind']) ?>">
                                    <input type="hidden" name="map_id" value="<?= (int) $m['id'] ?>">
                                    <input type="hidden" name="decision" value="APPROVED">
                                    <button class="btn btn--primary btn--sm" type="submit">Aktifkan lagi</button>
                                </form>
                            <?php else: ?>
                                <span class="muted small">—</span>
                            <?php endif; ?>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<!-- ============ 3. BELUM DIKENALI ============ -->
<section class="panel" id="panel-unmapped">
    <div class="panel__head">
        <div>
            <div class="panel__title">Produk + variasi belum dikenali
                <span class="badge badge--warn"><?= count($mpUnmapped) ?></span></div>
            <div class="panel__sub">Muncul dari file impor. Tidak ada SKU yang dibuat otomatis.</div>
        </div>
    </div>
    <div class="table-wrap">
        <table class="table table--compact">
            <thead>
                <tr><th>Marketplace</th><th>Produk di file</th><th>Variasi</th>
                    <th class="cell-actions">Baris</th><th class="cell-actions">Pesanan</th>
                    <th class="cell-actions">Aksi</th></tr>
            </thead>
            <tbody>
            <?php if (!$mpUnmapped): ?>
                <?php render_empty_row(6, 'Semua produk sudah dikenali',
                    'Tidak ada baris impor berstatus belum dipetakan.'); ?>
            <?php endif; ?>
            <?php foreach ($mpUnmapped as $u): ?>
                <?php [$chLabel, $chTone] = $mpChannelMeta((string) $u['channel']); ?>
                <tr>
                    <td><?= badge($chLabel, $chTone) ?></td>
                    <td class="small"><?= e((string) $u['product_name']) ?></td>
                    <td class="small"><?= e((string) $u['variant_name']) ?></td>
                    <td class="cell-actions"><?= (int) $u['occurrences'] ?></td>
                    <td class="cell-actions"><?= (int) $u['orders'] ?></td>
                    <td class="cell-actions">
                        <?php if ($mpCanAct): ?>
                            <button class="btn btn--ghost btn--sm" type="button"
                                    data-map-fill
                                    data-product="<?= e((string) $u['product_name']) ?>"
                                    data-variant="<?= e((string) $u['variant_name']) ?>">
                                Petakan</button>
                        <?php else: ?><span class="muted small">—</span><?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php if ($mpUnmappedSku): ?>
        <div class="panel__body" style="border-top:1px solid var(--border);">
            <div class="section-label">SKU marketplace belum dipetakan (file yang memuat SKU)</div>
            <div class="table-wrap">
                <table class="table table--compact">
                    <thead><tr><th>SKU marketplace</th><th>Produk di file</th>
                        <th class="cell-actions">Muncul</th></tr></thead>
                    <tbody>
                    <?php foreach (array_slice($mpUnmappedSku, 0, 20) as $u): ?>
                        <tr>
                            <td class="small"><code><?= e((string) $u['marketplace_sku']) ?></code></td>
                            <td class="small"><?= e((string) ($u['product_name'] ?? '—')) ?></td>
                            <td class="cell-actions"><?= (int) $u['occurrences'] ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>
</section>

<!-- ============ 4. RIWAYAT ============ -->
<section class="panel" id="panel-map-history">
    <div class="panel__head">
        <div>
            <div class="panel__title">Riwayat perubahan &amp; persetujuan</div>
            <div class="panel__sub">Tidak bisa dihapus atau diubah</div>
        </div>
    </div>
    <div class="table-wrap">
        <table class="table table--compact">
            <thead>
                <tr><th>Waktu</th><th>Marketplace</th><th>Identitas</th>
                    <th>Perubahan</th><th>SKU</th><th>Oleh</th><th>Alasan</th></tr>
            </thead>
            <tbody>
            <?php if (!$mpHistory): ?>
                <?php render_empty_row(7, 'Belum ada riwayat',
                    'Setiap penambahan, persetujuan, dan penonaktifan akan tercatat di sini.'); ?>
            <?php endif; ?>
            <?php foreach ($mpHistory as $h): ?>
                <?php [$chLabel, $chTone] = $mpChannelMeta((string) $h['channel']); ?>
                <tr>
                    <td class="small"><?= e(fmt_datetime((string) $h['created_at'])) ?></td>
                    <td><?= badge($chLabel, $chTone) ?></td>
                    <td class="small"><?= e((string) ($h['identity'] ?? '—')) ?></td>
                    <td class="small">
                        <?php
                        [$oldLabel] = $mpStatusMeta((string) ($h['old_status'] ?? ''));
                        [$newLabel] = $mpStatusMeta((string) ($h['new_status'] ?? ''));
                        ?>
                        <?= e($oldLabel ?: '—') ?> → <strong><?= e($newLabel ?: '—') ?></strong>
                    </td>
                    <td class="small">
                        <?php if (!empty($h['new_sku_code'])): ?>
                            <code><?= e((string) $h['new_sku_code']) ?></code>
                        <?php else: ?><span class="muted">—</span><?php endif; ?>
                    </td>
                    <td class="small"><?= e((string) ($h['actor_name'] ?? 'sistem')) ?></td>
                    <td class="small muted"><?= e((string) ($h['reason'] ?? '—')) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="panel__body" style="border-top:1px solid var(--border);">
        <p class="small muted" style="margin:0;">
            <?= icon('lock', 13) ?>
            Pusat ini tidak membuat SKU internal baru, tidak menebak pemetaan, dan tidak mengubah
            data sumber marketplace. Pemetaan baru berstatus <strong>menunggu persetujuan</strong>
            sampai OWNER/ADMIN menyetujuinya.
        </p>
    </div>
</section>

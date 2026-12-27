<?php
/**
 * Penjualan & Marketplace — TAB PERBAIKAN ID PESANAN (v19).
 *
 * ID pesanan yang tersimpan sebagai angka Excel (notasi ilmiah) tidak dapat
 * dipakai untuk mencocokkan transaksi keuangan. Perbaikan dilakukan lewat:
 *   1. Usulan (PROPOSED) — kandidat ID penuh dari bukti impor keuangan
 *      (prefix digit, nominal, tanggal, harga sebelum diskon);
 *   2. Persetujuan OWNER/ADMIN (APPROVED / REJECTED);
 *   3. Penerapan (APPLIED) — ID pada sales_orders diganti, ID lama tetap
 *      tersimpan di tabel pemetaan perbaikan + audit log.
 *
 * Tidak pernah menebak ID, tidak membuat/menghapus pesanan.
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

$canRepair = marketplace_correction_can_write();
$candidates = marketplace_repair_candidates($channel);
$repairs = marketplace_repair_list($channel);
$repairByOrder = [];
foreach ($repairs as $r) { $repairByOrder[(int) $r['sales_order_id']][] = $r; }

$statusMeta = static fn(string $s): array => [
    'PROPOSED' => ['Menunggu persetujuan', 'warn'],
    'APPROVED' => ['Disetujui — siap diterapkan', 'info'],
    'REJECTED' => ['Ditolak', 'muted'],
    'APPLIED' => ['Diterapkan', 'ok'],
][$s] ?? [$s, 'muted'];
?>

<div class="panel__head" style="margin-bottom:10px;">
    <div>
        <div class="panel__title">Perbaikan ID pesanan
            <span class="badge badge--warning"><?= count($candidates) ?></span></div>
        <div class="panel__sub">ID yang tersimpan sebagai notasi ilmiah (presisi hilang) — diperbaiki lewat bukti &amp;
            persetujuan, bukan ditebak</div>
    </div>
</div>

<?php if (!$canRepair): ?>
    <div class="alert alert--info"><?= icon('info', 16) ?>
        <div>Perbaikan ID hanya dapat dilakukan OWNER/ADMIN. Anda dapat melihat daftar kandidat di bawah.</div></div>
<?php endif; ?>

<section class="panel">
    <div class="panel__head">
        <div>
            <div class="panel__title">Pesanan dengan ID berisiko</div>
            <div class="panel__sub">Kandidat ID penuh berasal dari baris impor keuangan (Detail pesanan) yang sudah tersimpan</div>
        </div>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Pesanan</th><th>ID tersimpan (rusak)</th><th>Kandidat ID penuh + bukti</th>
                <th>Status pemetaan</th><th></th></tr></thead>
            <tbody>
            <?php if (!$candidates): ?>
                <?php render_empty_row(5, 'Tidak ada ID pesanan yang perlu diperbaiki',
                    'Semua ID pesanan ' . $channelLabel . ' sudah utuh.'); ?>
            <?php endif; ?>
            <?php foreach ($candidates as $c): ?>
                <tr>
                    <td class="small">
                        <strong><?= e((string) $c['order_number']) ?></strong>
                        <div class="muted"><?= e((string) $c['order_date']) ?> · <?= e((string) $c['sku_code']) ?></div>
                    </td>
                    <td class="small"><code><?= e((string) $c['old_external_id']) ?></code>
                        <div class="muted">mantissa: <?= e((string) $c['mantissa']) ?></div></td>
                    <td class="small">
                        <?php if (!$c['candidates']): ?>
                            <span class="muted">Belum ada kandidat (butuh bukti dari impor keuangan).</span>
                        <?php endif; ?>
                        <?php foreach ($c['candidates'] as $cand): ?>
                            <div class="meta-row" style="gap:8px;align-items:center;">
                                <code><?= e((string) $cand['new_external_id']) ?></code>
                                <span class="muted"><?= e((string) $cand['note']) ?> · skor <?= (int) $cand['score'] ?></span>
                                <?php if ($canRepair): ?>
                                    <form method="post" action="<?= e(url($route)) ?>" class="inline-form">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="idrep_propose">
                                        <input type="hidden" name="sales_order_id" value="<?= (int) $c['sales_order_id'] ?>">
                                        <input type="hidden" name="new_external_id" value="<?= e((string) $cand['new_external_id']) ?>">
                                        <input type="hidden" name="note" value="<?= e((string) $cand['note']) ?>">
                                        <button class="btn btn--ghost btn--sm" type="submit">Usulkan</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </td>
                    <td class="small">
                        <?php foreach (($repairByOrder[(int) $c['sales_order_id']] ?? []) as $rp): ?>
                            <?php [$sl, $st] = $statusMeta((string) $rp['status']); ?>
                            <div><?= badge($sl, $st) ?>
                                <code class="small"><?= e((string) $rp['new_external_id']) ?></code></div>
                        <?php endforeach; ?>
                        <?php if (empty($repairByOrder[(int) $c['sales_order_id']])): ?>
                            <span class="muted">Belum ada usulan</span>
                        <?php endif; ?>
                    </td>
                    <td class="cell-actions">
                        <?php foreach (($repairByOrder[(int) $c['sales_order_id']] ?? []) as $rp): ?>
                            <?php if (!$canRepair) { continue; } ?>
                            <?php if ((string) $rp['status'] === 'PROPOSED'): ?>
                                <form method="post" action="<?= e(url($route)) ?>" class="inline-form">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="idrep_decide">
                                    <input type="hidden" name="repair_id" value="<?= (int) $rp['id'] ?>">
                                    <input type="hidden" name="decision" value="APPROVED">
                                    <button class="btn btn--primary btn--sm" type="submit"
                                            data-confirm="Setujui usulan perbaikan ID ini? ID belum berubah sampai diterapkan.">Setujui</button>
                                </form>
                                <form method="post" action="<?= e(url($route)) ?>" class="inline-form">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="idrep_decide">
                                    <input type="hidden" name="repair_id" value="<?= (int) $rp['id'] ?>">
                                    <input type="hidden" name="decision" value="REJECTED">
                                    <button class="btn btn--ghost btn--sm" type="submit">Tolak</button>
                                </form>
                            <?php elseif ((string) $rp['status'] === 'APPROVED'): ?>
                                <form method="post" action="<?= e(url($route)) ?>" class="inline-form">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="idrep_apply">
                                    <input type="hidden" name="repair_id" value="<?= (int) $rp['id'] ?>">
                                    <button class="btn btn--primary btn--sm" type="submit"
                                            data-confirm="Terapkan perbaikan ID pada pesanan ini? ID lama tetap tersimpan di riwayat pemetaan.">
                                        Terapkan</button>
                                </form>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<section class="panel" style="margin-top:18px;">
    <div class="panel__head">
        <div>
            <div class="panel__title">Riwayat pemetaan perbaikan ID
                <span class="badge badge--info"><?= count($repairs) ?></span></div>
            <div class="panel__sub">Tidak dapat dihapus — ID lama selalu tersimpan</div>
        </div>
    </div>
    <div class="table-wrap">
        <table class="table table--compact">
            <thead><tr><th>Waktu</th><th>Pesanan</th><th>ID lama</th><th>ID baru</th><th>Status</th><th>Bukti / catatan</th></tr></thead>
            <tbody>
            <?php if (!$repairs): ?>
                <?php render_empty_row(6, 'Belum ada perbaikan ID'); ?>
            <?php endif; ?>
            <?php foreach ($repairs as $r): ?>
                <?php [$sl, $st] = $statusMeta((string) $r['status']); ?>
                <tr>
                    <td class="small"><?= e(fmt_datetime((string) $r['created_at'])) ?><?php if ($r['applied_at']): ?>
                        <div class="muted">diterapkan <?= e(fmt_datetime((string) $r['applied_at'])) ?></div><?php endif; ?></td>
                    <td class="small"><strong><?= e((string) $r['order_number']) ?></strong></td>
                    <td class="small"><code><?= e((string) $r['old_external_id']) ?></code></td>
                    <td class="small"><code><?= e((string) $r['new_external_id']) ?></code></td>
                    <td><?= badge($sl, $st) ?></td>
                    <td class="small muted"><?= e((string) ($r['note'] ?? '—')) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

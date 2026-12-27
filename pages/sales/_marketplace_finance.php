<?php
/**
 * Penjualan & Marketplace — TAB KEUANGAN (v19).
 *
 * Menampilkan laporan keuangan hasil impor (TikTok Shop):
 *  - pratinjau batch STAGING sebelum konfirmasi (periode, detail, penarikan,
 *    rekonsiliasi, kolom belum dikenal) + tombol konfirmasi;
 *  - ringkasan periode (net settlement), rincian biaya, transaksi detail,
 *    riwayat penarikan + pencatatan penarikan berhasil ke Kas & Bank;
 *  - riwayat impor keuangan + form unggah workbook.
 *
 * TIGA KONSEP DIPISAH: nilai penjualan (tab Pesanan) ≠ net settlement (tab ini)
 * ≠ uang yang benar-benar masuk rekening (Riwayat penarikan → Kas & Bank).
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

$isTikTok = $channel === 'TIKTOKSHOP';
$canFinPost = $canCreate;
$canCash = can('finance.cash', 'CREATE');
$accounts = $canCash ? finance_account_options(true) : [];

$fbatchId = (int) input('fbatch', '0');
$fbatch = $fbatchId > 0 ? mf_batch_find($fbatchId) : null;
if ($fbatch && (string) $fbatch['channel'] !== $channel) { $fbatch = null; }
if ($fbatch && (string) $fbatch['status'] === 'IMPORTED') {
    redirect_to($route, ['tab' => 'keuangan']);
}

$kindLabel = static function (?string $kind): string {
    if ($kind === null || $kind === '') { return '—'; }
    foreach (marketplace_report_kinds() as $kinds) {
        if (isset($kinds[$kind])) { return (string) $kinds[$kind]['label']; }
    }
    return (string) $kind;
};
?>

<?php if ($fbatch): ?>
    <?php
    $p = $fbatch['payload'];
    $statusLabels = [
        'STAGING' => ['Pratinjau', 'warn'],
        'VALIDATED' => ['Siap Dikonfirmasi', 'info'],
        'IMPORTED' => ['Terimpor', 'ok'],
        'CANCELLED' => ['Dibatalkan', 'muted'],
    ];
    [$fbLabel, $fbTone] = $statusLabels[(string) $fbatch['status']] ?? [(string) $fbatch['status'], 'muted'];
    $unknownCount = (int) $fbatch['unknown_count'];
    ?>
    <div class="panel__head" style="margin-bottom:10px;">
        <div>
            <div class="panel__title">Pratinjau impor keuangan <?= e((string) $fbatch['number']) ?>
                <?= badge($fbLabel, $fbTone) ?></div>
            <div class="panel__sub"><?= e((string) $fbatch['file_name']) ?> ·
                <?= (int) $fbatch['period_count'] ?> periode · <?= (int) $fbatch['detail_count'] ?> transaksi detail ·
                <?= (int) $fbatch['withdrawal_count'] ?> baris penarikan · belum ada data tersimpan</div>
        </div>
        <div class="panel__actions">
            <a class="btn btn--ghost btn--sm" href="<?= e(url($route, ['tab' => 'keuangan'])) ?>">Tutup pratinjau</a>
        </div>
    </div>

    <div class="kpi-grid" style="margin-bottom:18px;">
        <?php
        stat_card('Cocok pesanan', (string) (int) $fbatch['matched_count'], 'transaksi Pesanan ↔ pesanan sistem', 'ok', 'check');
        stat_card('Belum cocok', (string) (int) $fbatch['unmatched_count'], 'di luar pesanan / belum teridentifikasi', (int) $fbatch['unmatched_count'] > 0 ? 'warn' : 'muted', 'clock');
        stat_card('Belum dikenali', (string) $unknownCount, 'jenis transaksi belum dikenali', $unknownCount > 0 ? 'danger' : 'muted', 'warn');
        stat_card('Duplikat', (string) (int) $fbatch['duplicate_count'], 'sudah pernah diimpor — dilewati', 'muted', 'history');
        ?>
    </div>

    <?php if (!empty($p['duplicate_file_of'])): ?>
        <div class="alert alert--warning">
            <?= icon('warn', 16) ?>
            <div>File identik (sha256 sama) pernah diimpor pada batch
                <strong><?= e((string) $p['duplicate_file_of']['number']) ?></strong>
                (<?= e(fmt_datetime((string) $p['duplicate_file_of']['created_at'])) ?>).
                Transaksi yang sudah ada akan dilewati sebagai duplikat.</div>
        </div>
    <?php endif; ?>

    <?php if (!empty($p['blocking'])): ?>
        <div class="alert alert--danger">
            <?= icon('warn', 16) ?>
            <div><strong>Impor dihentikan — format belum dikenali.</strong>
                <?php foreach ((array) $p['blocking'] as $w): ?><div><?= e((string) $w) ?></div><?php endforeach; ?>
                Tidak ada data yang dapat dikonfirmasi dari file ini. Laporkan file ini agar pemetaan formatnya ditambahkan.</div>
        </div>
    <?php endif; ?>

    <?php if (!empty($p['warnings'])): ?>
        <div class="alert alert--info">
            <?= icon('info', 16) ?>
            <div><?php foreach ($p['warnings'] as $w): ?><div><?= e((string) $w) ?></div><?php endforeach; ?></div>
        </div>
    <?php endif; ?>

    <section class="panel">
        <div class="panel__head"><div>
            <div class="panel__title">Sheet yang dikenali</div>
            <div class="panel__sub">Deteksi berdasarkan isi sheet (nama kolom / label), bukan nama file</div>
        </div></div>
        <div class="table-wrap">
            <table class="table table--compact">
                <thead><tr><th>Sheet</th><th>Jenis laporan</th><th class="cell-actions">Baris</th><th>Alasan deteksi</th></tr></thead>
                <tbody>
                <?php foreach ($p['sheets'] as $sh): ?>
                    <tr>
                        <td class="small"><strong><?= e((string) $sh['name']) ?></strong></td>
                        <td class="small"><?= $sh['kind'] ? e($kindLabel((string) $sh['kind'])) : badge('Belum dikenali', 'warn') ?></td>
                        <td class="cell-actions small"><?= (int) $sh['rows'] ?></td>
                        <td class="small muted"><?= e((string) $sh['reason']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php foreach (($p['format'] ?? []) as $fk => $fmt): ?>
            <?php
            $fmtProfile = null;
            if (!empty($fmt['headers_hash'])) {
                try {
                    $fmtProfile = marketplace_format_profile_get($channel, (string) $fk, (string) $fmt['headers_hash']);
                } catch (Throwable $e) {
                    $fmtProfile = null;
                }
            }
            ?>
            <div class="panel__body" style="border-top:1px solid var(--border);">
                <div class="section-label">Profil format — <?= e($kindLabel((string) $fk)) ?> (<?= e((string) ($fmt['sheet'] ?? '')) ?>)</div>
                <div class="row row--wrap" style="gap:10px;align-items:center;margin-top:6px;">
                    <?php if ($fmtProfile): ?>
                        <?php if ((string) $fmtProfile['status'] === 'APPROVED'): ?>
                            <?= badge('Disetujui', 'ok') ?>
                            <span class="small muted">disetujui <?= e((string) ($fmtProfile['approved_at'] ?? '—')) ?>
                                · dipakai <?= (int) $fmtProfile['used_count'] ?>×</span>
                        <?php else: ?>
                            <?= badge('Belum disetujui (otomatis)', 'warn') ?>
                            <span class="small muted">dipakai <?= (int) $fmtProfile['used_count'] ?>× ·
                                header <?= e(substr((string) $fmt['headers_hash'], 0, 10)) ?>…</span>
                            <?php if ($canFinPost): ?>
                                <form method="post" action="<?= e(url($route)) ?>" class="inline-form">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="fmt_approve">
                                    <input type="hidden" name="profile_id" value="<?= (int) $fmtProfile['id'] ?>">
                                    <input type="hidden" name="note" value="Disetujui dari pratinjau impor">
                                    <button class="btn btn--ghost btn--sm" type="submit"
                                            data-confirm="Setujui profil format ini? Pemetaan kolomnya disimpan sebagai format resmi untuk impor berikutnya.">
                                        Setujui profil format</button>
                                </form>
                            <?php endif; ?>
                        <?php endif; ?>
                    <?php else: ?>
                        <?= badge('Profil belum tercatat', 'muted') ?>
                    <?php endif; ?>
                </div>
                <?php if (!empty($fmt['unknown'])): ?>
                    <p class="small" style="margin-top:6px;">Kolom belum dikenali (diabaikan / tidak dipetakan):
                        <code><?= e(implode('</code>, <code>', array_slice((array) $fmt['unknown'], 0, 20))) ?></code>
                        <?= count((array) $fmt['unknown']) > 20 ? ' …' : '' ?>. Kolom baru TIDAK menghentikan impor,
                        tetapi tidak dibaca sampai dipetakan.</p>
                <?php endif; ?>
            </div>
            <?php if (!empty($fmt['unknown']) || !empty($fmt['change']['changed']) || !empty($fmt['missing'])): ?>
                <div class="panel__body" style="border-top:1px solid var(--border);">
                    <div class="section-label">Perubahan format — <?= e($kindLabel((string) $fk)) ?> (<?= e((string) $fmt['sheet']) ?>)</div>
                    <?php if (!empty($fmt['missing'])): ?>
                        <div class="alert alert--danger" style="margin-top:8px;"><?= icon('warn', 16) ?>
                            <div>Kolom wajib tidak ditemukan: <?= e(implode(', ', $fmt['missing'])) ?></div></div>
                    <?php endif; ?>
                    <?php if (!empty($fmt['change']['changed'])): ?>
                        <p class="small"><?= e((string) $fmt['change']['note']) ?>
                            <?php if ($fmt['change']['added']): ?><br>Kolom baru: <code><?= e(implode('</code>, <code>', $fmt['change']['added'])) ?></code><?php endif; ?>
                            <?php if ($fmt['change']['removed']): ?><br>Kolom hilang: <code><?= e(implode('</code>, <code>', $fmt['change']['removed'])) ?></code><?php endif; ?>
                        </p>
                    <?php endif; ?>
                    <?php if (!empty($fmt['unknown'])): ?>
                        <p class="small">Kolom belum dikenali (diabaikan / tidak dipetakan):
                            <code><?= e(implode('</code>, <code>', array_slice((array) $fmt['unknown'], 0, 20))) ?></code>
                            <?= count((array) $fmt['unknown']) > 20 ? ' …' : '' ?></p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        <?php endforeach; ?>
    </section>

    <section class="panel" style="margin-top:18px;">
        <div class="panel__head"><div>
            <div class="panel__title">Periode — ringkasan laporan &amp; rekonsiliasi</div>
            <div class="panel__sub">Net settlement = pendapatan + biaya + penyesuaian (bukan uang di rekening)</div>
        </div></div>
        <div class="table-wrap">
            <table class="table table--compact">
                <thead><tr><th>Periode</th><th class="cell-actions">Pendapatan</th><th class="cell-actions">Biaya</th>
                    <th class="cell-actions">Penyesuaian</th><th class="cell-actions">Net settlement</th>
                    <th>Rekonsiliasi</th></tr></thead>
                <tbody>
                <?php if (!$p['periods']): ?>
                    <?php render_empty_row(6, 'Tidak ada sheet Laporan periode dalam file ini'); ?>
                <?php endif; ?>
                <?php foreach ($p['periods'] as $per): ?>
                    <tr>
                        <td class="small"><strong><?= e((string) $per['period_start']) ?></strong> – <?= e((string) $per['period_end']) ?>
                            <?php if (!empty($per['duplicate'])): ?><?= badge('Sudah ada', 'info') ?><?php endif; ?></td>
                        <td class="cell-actions small"><?= e(fmt_minor((int) $per['income_minor'])) ?></td>
                        <td class="cell-actions small"><?= e(fmt_minor((int) $per['cost_minor'])) ?></td>
                        <td class="cell-actions small"><?= e(fmt_minor((int) $per['adjustment_minor'])) ?></td>
                        <td class="cell-actions"><strong><?= e(fmt_minor((int) $per['net_minor'])) ?></strong></td>
                        <td class="small">
                            <?= $per['recon_status'] === 'MATCHED' ? badge('Cocok', 'ok') : badge('Beda', 'danger') ?>
                            <div class="muted"><?= e((string) $per['recon_note']) ?></div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel" style="margin-top:18px;">
        <div class="panel__head"><div>
            <div class="panel__title">Transaksi Detail pesanan
                <span class="badge badge--info"><?= count($p['details']) ?></span></div>
            <div class="panel__sub">Cocok = ID &amp; nominal cocok dengan pesanan di sistem · Non-pesanan = biaya/pajak/penyesuaian</div>
        </div></div>
        <div class="table-wrap">
            <table class="table table--compact">
                <thead><tr><th>ID Pesanan/Penyesuaian</th><th>Jenis transaksi</th><th>Tgl pesan</th><th>Tgl bayar</th>
                    <th class="cell-actions">Pendapatan</th><th class="cell-actions">Biaya</th><th class="cell-actions">Penyesuaian</th>
                    <th class="cell-actions">Net</th><th>Status</th></tr></thead>
                <tbody>
                <?php foreach ($p['details'] as $d): ?>
                    <tr>
                        <td class="small"><code><?= e((string) $d['external_ref']) ?></code></td>
                        <td class="small"><?= e((string) $d['txn_type_raw']) ?></td>
                        <td class="small"><?= e((string) ($d['order_date'] ?? '—')) ?></td>
                        <td class="small"><?= e((string) ($d['pay_date'] ?? '—')) ?></td>
                        <td class="cell-actions small"><?= e(fmt_minor((int) $d['income_minor'])) ?></td>
                        <td class="cell-actions small"><?= e(fmt_minor((int) $d['cost_minor'])) ?></td>
                        <td class="cell-actions small"><?= e(fmt_minor((int) $d['adjustment_minor'])) ?></td>
                        <td class="cell-actions small"><?= e(fmt_minor((int) $d['net_minor'])) ?></td>
                        <td class="small">
                            <?php if (!empty($d['duplicate'])): ?>
                                <?= badge('Duplikat', 'info') ?>
                            <?php elseif ($d['match_status'] === 'MATCHED'): ?>
                                <?= badge('Cocok', 'ok') ?>
                            <?php elseif ($d['match_status'] === 'NON_ORDER'): ?>
                                <?= badge('Non-pesanan', 'muted') ?>
                            <?php elseif ($d['match_status'] === 'UNKNOWN_TYPE'): ?>
                                <?= badge('Belum dikenali', 'danger') ?>
                            <?php else: ?>
                                <?= badge('Belum cocok', 'warn') ?>
                            <?php endif; ?>
                            <div class="muted"><?= e((string) ($d['match_note'] ?? '')) ?></div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <?php if ($p['withdrawals']): ?>
        <section class="panel" style="margin-top:18px;">
            <div class="panel__head"><div>
                <div class="panel__title">Riwayat penarikan
                    <span class="badge badge--info"><?= count($p['withdrawals']) ?></span></div>
                <div class="panel__sub">Penyelesaian = dana masuk saldo; Bayaran = ditarik ke rekening; potongan iklan/pajak</div>
            </div></div>
            <div class="table-wrap">
                <table class="table table--compact">
                    <thead><tr><th>Tanggal</th><th>Jenis</th><th>Referensi</th><th class="cell-actions">Nominal</th>
                        <th>Status</th><th>Berhasil</th><th>Rekening</th></tr></thead>
                    <tbody>
                    <?php foreach ($p['withdrawals'] as $w): ?>
                        <tr>
                            <td class="small"><?= e((string) ($w['request_date'] ?? '—')) ?></td>
                            <td class="small"><?= e((string) $w['txn_kind_raw']) ?></td>
                            <td class="small"><code><?= e((string) $w['withdrawal_ref']) ?></code><?= !empty($w['duplicate']) ? ' ' . badge('Duplikat', 'info') : '' ?></td>
                            <td class="cell-actions small"><?= e(fmt_minor((int) $w['amount_minor'])) ?></td>
                            <td class="small"><?= e((string) $w['status_raw']) ?></td>
                            <td class="small"><?= e((string) ($w['success_date'] ?? '—')) ?></td>
                            <td class="small"><?= e((string) ($w['bank_account'] !== '' ? $w['bank_account'] : '—')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($canFinPost): ?>
        <section class="panel" style="margin-top:18px;">
            <div class="panel__head"><div>
                <div class="panel__title">Konfirmasi impor</div>
                <div class="panel__sub">Satu transaksi — gagal = rollback penuh · tidak menyentuh stok/pesanan</div>
            </div></div>
            <div class="panel__body stack">
                <?php if ($unknownCount > 0): ?>
                    <div class="alert alert--warning"><?= icon('warn', 16) ?>
                        <div>Ada <strong><?= $unknownCount ?></strong> baris dengan jenis transaksi yang belum dikenali.
                            Baris tersebut <strong>tidak akan diimpor</strong>. Periksa dulu, lalu centang persetujuan.</div></div>
                <?php endif; ?>
                <div class="row row--wrap">
                    <form method="post" action="<?= e(url($route)) ?>" class="inline-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="fin_confirm">
                        <input type="hidden" name="fbatch_id" value="<?= (int) $fbatch['id'] ?>">
                        <?php if ($unknownCount > 0): ?>
                            <label class="small"><input type="checkbox" name="allow_partial" value="1">
                                Tetap impor baris yang dikenali (baris belum dikenali dilewati)</label>
                        <?php endif; ?>
                        <button class="btn btn--primary" type="submit"
                                data-confirm="Konfirmasi impor laporan keuangan? Periode, transaksi detail, dan riwayat penarikan akan disimpan. Stok dan pesanan tidak diubah.">
                            <?= icon('check', 15) ?> Konfirmasi impor
                        </button>
                    </form>
                    <form method="post" action="<?= e(url($route)) ?>" class="inline-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="fin_cancel">
                        <input type="hidden" name="fbatch_id" value="<?= (int) $fbatch['id'] ?>">
                        <button class="btn btn--ghost" type="submit"
                                data-confirm="Batalkan batch keuangan ini? Belum ada data yang diimpor.">Batalkan</button>
                    </form>
                    <form method="post" action="<?= e(url($route)) ?>" class="inline-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="fin_revalidate">
                        <input type="hidden" name="fbatch_id" value="<?= (int) $fbatch['id'] ?>">
                        <button class="btn btn--ghost" type="submit">Validasi ulang</button>
                    </form>
                </div>
            </div>
        </section>
    <?php endif; ?>

<?php else: ?>
    <?php
    // ================= TAMPILAN KEUANGAN (bukan pratinjau) =================
    // v22: laporan keuangan ditampilkan untuk KEDUA channel (Shopee & TikTok).
    // Sumber data: unggah workbook (TikTok) atau sinkronisasi API (Shopee & TikTok).
    $summary = mf_finance_summary($channel);
    $periods = mf_period_list($channel);
    $fees = mf_fee_summary($channel);
    $alloc = mf_period_withdrawal_allocation($channel);
    $periodFilter = (int) input('fperiod', '0');
    $details = mf_detail_list($channel, $periodFilter > 0 ? $periodFilter : null, null, 150);
    $withdrawals = mf_withdrawal_list($channel);
    $fbatches = mf_batch_list($channel, 10, 0);
    $bucketLabels = mf_bucket_labels();
    $hasFinData = $periods !== [] || $details !== [] || $withdrawals !== [];
    ?>

    <?php if (!$isTikTok && !$hasFinData): ?>
        <div class="alert alert--info">
            <?= icon('info', 16) ?>
            <div>Belum ada laporan keuangan Shopee. Dua jalur tersedia:
                <strong>Data &amp; Pengaturan → Integrasi API</strong> (tarik settlement &amp; penarikan
                langsung dari API Shopee — tombol <em>Tarik keuangan sekarang</em>), atau
                unggah berkas ekspor keuangan Shopee setelah format aslinya tersedia.
                Struktur kolom tidak dikarang.</div>
        </div>
    <?php endif; ?>

        <?php if ($canFinPost && !$isTikTok): ?>
            <section class="panel" style="margin-top:18px;">
                <div class="panel__head"><div>
                    <div class="panel__title">Sumber laporan keuangan <?= e($channelLabel) ?></div>
                    <div class="panel__sub">Lewat API resmi Shopee</div>
                </div></div>
                <div class="panel__body">
                    <div class="alert alert--info"><?= icon('info', 16) ?>
                        <div>Laporan keuangan Shopee ditarik lewat <strong>Integrasi API</strong>
                            (settlement/escrow per pesanan + riwayat pencairan dompet).
                            Parser unggah berkas untuk ekspor keuangan Shopee belum diaktifkan — struktur
                            kolom aslinya belum diperiksa, jadi tidak dikarang.</div></div>
                    <div class="row" style="margin-top:12px;">
                        <a class="btn btn--primary" href="<?= e(url('settings.integrations')) ?>">Buka Integrasi API</a>
                    </div>
                </div>
            </section>
        <?php endif; ?>
    <?php if ($hasFinData): ?>
        <div class="kpi-grid" style="margin-bottom:18px;">
            <?php
            stat_card('Net settlement', fmt_minor((int) $summary['net_settlement_minor']),
                $summary['periods'] . ' periode laporan', 'brand', 'wallet');
            stat_card('Sudah ditarik ke bank', fmt_minor((int) $summary['withdrawn_minor']),
                $summary['withdrawal_unrecorded'] . ' penarikan belum dicatat ke kas', 'ok', 'history');
            stat_card('Belum ditarik', fmt_minor((int) $summary['not_yet_withdrawn_minor']),
                'net settlement − penarikan berhasil', 'info', 'clock');
            stat_card('Transaksi detail', (string) $summary['detail_rows'],
                $summary['matched'] . ' cocok · ' . $summary['unmatched'] . ' belum cocok', 'warn', 'cart');
            ?>
        </div>

        <div class="alert alert--info">
            <?= icon('info', 16) ?>
            <div><strong>Tiga konsep berbeda:</strong>
                <strong>nilai penjualan</strong> ada di tab Pesanan (akrual, saat barang diserahkan) ·
                <strong>net settlement</strong> = jumlah penyelesaian pembayaran dari laporan <?= e($channelLabel) ?> (masih saldo di <?= e($channelLabel) ?>) ·
                <strong>uang di rekening</strong> = penarikan "Bayaran" berstatus Ditransfer yang dicatat ke Kas &amp; Bank.
                Impor laporan keuangan tidak pernah menambah omzet penjualan atau mengurangi stok.</div>
        </div>

        <section class="panel">
            <div class="panel__head"><div>
                <div class="panel__title">Periode &amp; net settlement</div>
                <div class="panel__sub">Sumber: sheet "Laporan" (ringkasan periode) — direkonsiliasi dengan Detail pesanan.
                    Kolom "Ditarik (FIFO)" dan "Sisa" adalah <strong>tampilan laporan saja</strong> (alokasi FIFO
                    dihitung saat halaman dibuka, tidak disimpan permanen).</div>
            </div></div>
            <div class="table-wrap">
                <table class="table table--compact">
                    <thead><tr><th>Periode</th><th class="cell-actions">Pendapatan</th><th class="cell-actions">Biaya</th>
                        <th class="cell-actions">Penyesuaian</th><th class="cell-actions">Net settlement</th>
                        <th class="cell-actions">Ditarik (FIFO)</th><th class="cell-actions">Sisa</th><th>Rekonsiliasi</th></tr></thead>
                    <tbody>
                    <?php if (!$periods): ?>
                        <?php render_empty_row(8, 'Belum ada laporan keuangan diimpor',
                            'Unggah workbook ekspor keuangan ' . e($channelLabel) . ' (Detail pesanan / Laporan / Riwayat penarikan / Penjelasan tentang biaya), atau tarik lewat Integrasi API.'); ?>
                    <?php endif; ?>
                    <?php foreach ($periods as $i => $per): ?>
                        <tr>
                            <td class="small"><strong><?= e((string) $per['period_start']) ?></strong> – <?= e((string) $per['period_end']) ?></td>
                            <td class="cell-actions small"><?= e(fmt_minor((int) $per['income_minor'])) ?></td>
                            <td class="cell-actions small"><?= e(fmt_minor((int) $per['cost_minor'])) ?></td>
                            <td class="cell-actions small"><?= e(fmt_minor((int) $per['adjustment_minor'])) ?></td>
                            <td class="cell-actions"><strong><?= e(fmt_minor((int) $per['net_minor'])) ?></strong></td>
                            <td class="cell-actions small"><?= e(fmt_minor((int) ($alloc['allocated'][$i] ?? 0))) ?></td>
                            <td class="cell-actions small"><?= e(fmt_minor((int) ($alloc['remaining'][$i] ?? 0))) ?></td>
                            <td class="small"><?= $per['recon_status'] === 'MATCHED' ? badge('Cocok', 'ok') : badge('Beda', 'danger') ?>
                                <div class="muted"><?= e((string) ($per['recon_note'] ?? '')) ?></div></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <div class="grid grid--sidebar" style="margin-top:18px;">
            <section class="panel">
                <div class="panel__head"><div>
                    <div class="panel__title">Biaya marketplace per kategori</div>
                    <div class="panel__sub">Dari rincian biaya sheet Laporan (nilai aktual file)</div>
                </div></div>
                <div class="table-wrap">
                    <table class="table table--compact">
                        <thead><tr><th>Kategori</th><th class="cell-actions">Total</th></tr></thead>
                        <tbody>
                        <?php if (!$fees['rows']): ?>
                            <?php render_empty_row(2, 'Belum ada rincian biaya'); ?>
                        <?php endif; ?>
                        <?php foreach ($bucketLabels as $bk => $bl): ?>
                            <?php if (!isset($fees['by_bucket'][$bk])) { continue; } ?>
                            <tr>
                                <td class="small"><strong><?= e($bl) ?></strong></td>
                                <td class="cell-actions small"><?= e(fmt_minor((int) $fees['by_bucket'][$bk])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="panel">
                <div class="panel__head"><div>
                    <div class="panel__title">Rincian biaya</div>
                    <div class="panel__sub">Label asli dari laporan <?= e($channelLabel) ?></div>
                </div></div>
                <div class="table-wrap">
                    <table class="table table--compact">
                        <thead><tr><th>Nama biaya</th><th>Kategori</th><th class="cell-actions">Total</th></tr></thead>
                        <tbody>
                        <?php if (!$fees['rows']): ?>
                            <?php render_empty_row(3, 'Belum ada rincian biaya'); ?>
                        <?php endif; ?>
                        <?php foreach (array_slice($fees['rows'], 0, 25) as $f): ?>
                            <?php if ((int) $f['amount_minor'] === 0) { continue; } ?>
                            <tr>
                                <td class="small"><?= e((string) $f['fee_label']) ?></td>
                                <td class="small muted"><?= e($bucketLabels[(string) $f['fee_bucket']] ?? (string) $f['fee_bucket']) ?></td>
                                <td class="cell-actions small"><?= e(fmt_minor((int) $f['amount_minor'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>

        <section class="panel" style="margin-top:18px;">
            <div class="panel__head"><div>
                <div class="panel__title">Riwayat penarikan &amp; pencatatan ke Kas/Bank</div>
                <div class="panel__sub">Hanya penarikan bank (jenis "Bayaran") berstatus berhasil yang bisa dicatat ke kas/bank</div>
            </div></div>
            <div class="table-wrap">
                <table class="table table--compact">
                    <thead><tr><th>Tanggal</th><th>Jenis</th><th>Referensi</th><th class="cell-actions">Nominal</th>
                        <th>Status</th><th>Keberhasilan</th><th>Rekening</th><th>Kas/Bank</th></tr></thead>
                    <tbody>
                    <?php if (!$withdrawals): ?>
                        <?php render_empty_row(8, 'Belum ada riwayat penarikan'); ?>
                    <?php endif; ?>
                    <?php foreach ($withdrawals as $w): ?>
                        <?php
                        $isBank = (string) $w['withdrawal_class'] === 'BANK_TRANSFER' && (int) $w['amount_minor'] < 0;
                        $success = mf_withdrawal_is_success($w);
                        ?>
                        <tr>
                            <td class="small"><?= e((string) $w['request_date']) ?></td>
                            <td class="small"><?= e((string) $w['txn_kind_raw']) ?></td>
                            <td class="small"><code><?= e((string) $w['withdrawal_ref']) ?></code></td>
                            <td class="cell-actions small"><?= e(fmt_minor((int) $w['amount_minor'])) ?></td>
                            <td class="small"><?= e((string) $w['status_raw']) ?></td>
                            <td class="small"><?= e((string) ($w['success_date'] ?? '—')) ?></td>
                            <td class="small"><?= e((string) ($w['bank_account'] ?? '—') ?: '—') ?></td>
                            <td class="small">
                                <?php if ($w['finance_tx_id'] !== null): ?>
                                    <?= badge('Tercatat ' . (string) ($w['tx_number'] ?? ''), 'ok') ?>
                                <?php elseif ($isBank && $success && $canCash && $accounts): ?>
                                    <form method="post" action="<?= e(url($route)) ?>" class="inline-form" style="gap:6px;">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="wd_post">
                                        <input type="hidden" name="withdrawal_id" value="<?= (int) $w['id'] ?>">
                                        <select class="select" name="account_id" aria-label="Akun kas/bank" required>
                                            <?php foreach ($accounts as $aid => $alabel): ?>
                                                <option value="<?= (int) $aid ?>"><?= e((string) $alabel) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button class="btn btn--primary btn--sm" type="submit"
                                                data-confirm="Catat penarikan <?= e((string) $w['withdrawal_ref']) ?> sebesar <?= e(fmt_minor(-(int) $w['amount_minor'])) ?> sebagai uang masuk ke Kas/Bank? Ini bukan omzet penjualan.">
                                            <?= icon('check', 14) ?> Catat ke kas
                                        </button>
                                    </form>
                                <?php elseif ($isBank && !$success): ?>
                                    <?= badge('Belum berhasil', 'warn') ?>
                                <?php elseif ($isBank && !$w['withdrawal_class'] === 'BANK_TRANSFER'): ?>
                                    <span class="muted">—</span>
                                <?php else: ?>
                                    <span class="muted">—</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel" style="margin-top:18px;">
            <div class="panel__head"><div>
                <div class="panel__title">Transaksi Detail pesanan <span class="badge badge--info"><?= count($details) ?></span></div>
                <div class="panel__sub">Satu baris = satu transaksi (pesanan / penyesuaian / iklan / pajak)</div>
            </div>
            <div class="panel__actions">
                <form method="get" action="index.php" class="inline-form">
                    <input type="hidden" name="r" value="<?= e($route) ?>">
                    <input type="hidden" name="tab" value="keuangan">
                    <select class="select" name="fperiod" aria-label="Filter periode">
                        <option value="0">Semua periode</option>
                        <?php foreach ($periods as $per): ?>
                            <option value="<?= (int) $per['id'] ?>" <?= $periodFilter === (int) $per['id'] ? 'selected' : '' ?>>
                                <?= e((string) $per['period_start']) ?> – <?= e((string) $per['period_end']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button class="btn btn--ghost btn--sm" type="submit">Terapkan</button>
                </form>
            </div></div>
            <div class="table-wrap">
                <table class="table table--compact">
                    <thead><tr><th>ID</th><th>Jenis</th><th>Tgl bayar</th><th class="cell-actions">Pendapatan</th>
                        <th class="cell-actions">Biaya</th><th class="cell-actions">Penyesuaian</th>
                        <th class="cell-actions">Net</th><th>Status</th></tr></thead>
                    <tbody>
                    <?php if (!$details): ?>
                        <?php render_empty_row(8, 'Belum ada transaksi detail'); ?>
                    <?php endif; ?>
                    <?php foreach ($details as $d): ?>
                        <tr>
                            <td class="small"><code><?= e((string) $d['external_ref']) ?></code></td>
                            <td class="small"><?= e((string) $d['txn_type_raw']) ?></td>
                            <td class="small"><?= e((string) ($d['pay_date'] ?? '—')) ?></td>
                            <td class="cell-actions small"><?= e(fmt_minor((int) $d['income_minor'])) ?></td>
                            <td class="cell-actions small"><?= e(fmt_minor((int) $d['cost_minor'])) ?></td>
                            <td class="cell-actions small"><?= e(fmt_minor((int) $d['adjustment_minor'])) ?></td>
                            <td class="cell-actions small"><?= e(fmt_minor((int) $d['net_minor'])) ?></td>
                            <td class="small">
                                <?php if ($d['match_status'] === 'MATCHED'): ?>
                                    <?= badge('Cocok', 'ok') ?>
                                <?php elseif ($d['match_status'] === 'NON_ORDER'): ?>
                                    <?= badge('Non-pesanan', 'muted') ?>
                                <?php elseif ($d['match_status'] === 'UNKNOWN_TYPE'): ?>
                                    <?= badge('Belum dikenali', 'danger') ?>
                                <?php else: ?>
                                    <?= badge('Belum cocok', 'warn') ?>
                                <?php endif; ?>
                                <div class="muted"><?= e((string) ($d['match_note'] ?? '')) ?></div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <?php if ($canFinPost && $isTikTok): ?>
            <section class="panel" style="margin-top:18px;">
                <div class="panel__head"><div>
                    <div class="panel__title">Impor laporan keuangan <?= e($channelLabel) ?></div>
                    <div class="panel__sub">Satu workbook berisi sheet Detail pesanan / Laporan / Riwayat penarikan / Penjelasan tentang biaya.
                        Juga mendukung workbook gabungan beberapa periode.</div>
                </div></div>
                <div class="panel__body">
                    <form method="post" action="<?= e(url($route)) ?>" enctype="multipart/form-data" class="stack" novalidate>
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="fin_upload">
                        <div class="form-grid">
                            <div class="field">
                                <label for="fin-file">File ekspor keuangan <?= e($channelLabel) ?> (XLSX) <span class="text-danger">*</span></label>
                                <input class="input" type="file" id="fin-file" name="finance_file"
                                       accept=".xlsx,.csv" required>
                                <span class="hint">Sheet dikenali dari isinya (bukan nama file). Tidak ada data yang disimpan sebelum konfirmasi.</span>
                            </div>
                            <div class="field">
                                <label for="fin-note">Catatan (opsional)</label>
                                <input class="input" type="text" id="fin-note" name="note" maxlength="200">
                            </div>
                        </div>
                        <button class="btn btn--primary" type="submit">
                            <?= icon('check', 15) ?> Unggah &amp; baca laporan
                        </button>
                    </form>
                </div>
            </section>
        <?php endif; ?>

        <?php
        $fmtProfiles = $isTikTok ? marketplace_format_profiles_all($channel) : [];
        $fmtApproved = 0; $fmtAuto = 0;
        foreach ($fmtProfiles as $fp) {
            if ((string) $fp['status'] === 'APPROVED') { $fmtApproved++; } else { $fmtAuto++; }
        }
        ?>
        <section class="panel" style="margin-top:18px;">
            <div class="panel__head"><div>
                <div class="panel__title">Profil format impor
                    <span class="badge badge--ok"><?= $fmtApproved ?> disetujui</span>
                    <span class="badge badge--warn"><?= $fmtAuto ?> otomatis</span></div>
                <div class="panel__sub">Format kolom yang pernah dibaca per jenis laporan. Profil "disetujui" = format resmi;
                    profil "otomatis" = tercatat dari file pertama kali dan belum ditinjau OWNER.</div>
            </div></div>
            <div class="table-wrap">
                <table class="table table--compact">
                    <thead><tr><th>Jenis laporan</th><th>Status</th><th>Dipakai</th><th>Terakhir dibaca</th>
                        <th>Kolom belum dikenali</th><th>Disetujui</th><th></th></tr></thead>
                    <tbody>
                    <?php if (!$fmtProfiles): ?>
                        <?php render_empty_row(7, 'Belum ada profil format',
                            'Profil tercatat otomatis saat file laporan keuangan pertama kali dibaca.'); ?>
                    <?php endif; ?>
                    <?php foreach ($fmtProfiles as $fp): ?>
                        <?php
                        $unk = json_decode((string) ($fp['unknown_json'] ?? '[]'), true) ?: [];
                        $isApproved = (string) $fp['status'] === 'APPROVED';
                        ?>
                        <tr>
                            <td class="small"><strong><?= e($kindLabel((string) $fp['report_kind'])) ?></strong>
                                <div class="muted">header <?= e(substr((string) $fp['headers_hash'], 0, 10)) ?>…</div></td>
                            <td><?= $isApproved ? badge('Disetujui', 'ok') : badge('Otomatis (belum ditinjau)', 'warn') ?></td>
                            <td class="cell-actions small"><?= (int) $fp['used_count'] ?>×</td>
                            <td class="small"><?= e(fmt_datetime((string) $fp['last_seen_at'])) ?></td>
                            <td class="small"><?= $unk ? count($unk) . ' kolom' : '—' ?></td>
                            <td class="small"><?= $isApproved
                                ? e((string) ($fp['approved_by_name'] ?? '—')) . ' · ' . e(fmt_datetime((string) $fp['approved_at']))
                                : '—' ?></td>
                            <td class="cell-actions">
                                <?php if (!$isApproved && $canFinPost): ?>
                                    <form method="post" action="<?= e(url($route)) ?>" class="inline-form">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="fmt_approve">
                                        <input type="hidden" name="profile_id" value="<?= (int) $fp['id'] ?>">
                                        <input type="hidden" name="note" value="Disetujui dari daftar profil format">
                                        <button class="btn btn--ghost btn--sm" type="submit">Setujui</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel" style="margin-top:18px;">
            <div class="panel__head"><div>
                <div class="panel__title">Riwayat impor keuangan</div>
                <div class="panel__sub">Nama file · jenis laporan · tanggal · jumlah baris · berhasil · gagal · status</div>
            </div></div>
            <div class="table-wrap">
                <table class="table table--compact">
                    <thead><tr><th>Nomor</th><th>File</th><th>Dibaca</th><th class="cell-actions">Periode</th>
                        <th class="cell-actions">Detail</th><th class="cell-actions">Cocok</th>
                        <th class="cell-actions">Belum cocok</th><th class="cell-actions">Penarikan</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                    <?php if (!$fbatches): ?>
                        <?php render_empty_row(10, 'Belum ada riwayat impor keuangan'); ?>
                    <?php endif; ?>
                    <?php foreach ($fbatches as $b): ?>
                        <?php
                        $st = (string) $b['status'];
                        $stMeta = ['STAGING' => ['Pratinjau', 'warn'], 'VALIDATED' => ['Tervalidasi', 'info'],
                            'IMPORTED' => ['Terimpor', 'ok'], 'CANCELLED' => ['Dibatalkan', 'muted']][$st] ?? [$st, 'muted'];
                        ?>
                        <tr>
                            <td class="small"><strong><?= e((string) $b['number']) ?></strong></td>
                            <td class="small"><?= e((string) $b['file_name']) ?></td>
                            <td class="small"><?= e(fmt_datetime((string) $b['created_at'])) ?></td>
                            <td class="cell-actions small"><?= (int) $b['period_count'] ?></td>
                            <td class="cell-actions small"><?= (int) $b['detail_count'] ?></td>
                            <td class="cell-actions small"><?= (int) $b['matched_count'] ?></td>
                            <td class="cell-actions small"><?= (int) $b['unmatched_count'] ?></td>
                            <td class="cell-actions small"><?= (int) $b['withdrawal_count'] ?></td>
                            <td><?= badge((string) $stMeta[0], (string) $stMeta[1]) ?>
                                <?php if ((int) $b['unknown_count'] > 0): ?><?= badge((int) $b['unknown_count'] . ' belum dikenali', 'danger') ?><?php endif; ?></td>
                            <td class="cell-actions">
                                <?php if (!in_array($st, ['IMPORTED', 'CANCELLED'], true)): ?>
                                    <a class="btn btn--ghost btn--sm" href="<?= e(url($route, ['tab' => 'keuangan', 'fbatch' => (int) $b['id']])) ?>">Buka</a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>
<?php endif; ?>

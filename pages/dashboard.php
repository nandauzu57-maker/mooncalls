<?php
/**
 * Dashboard — S1 (Fondasi).
 *
 * Sengaja TIDAK menampilkan angka bisnis apa pun: modul penjualan/stok/keuangan
 * belum dibangun, sehingga angka apa pun di sini akan menyesatkan. Isi dashboard
 * pada S1 adalah status sistem yang benar-benar terukur (pengguna, role, audit).
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

$user    = current_user();
$company = default_company();

$totalUsers   = (int) db_value("SELECT COUNT(*) FROM users");
$activeUsers  = (int) db_value("SELECT COUNT(*) FROM users WHERE status = 'ACTIVE'");
$totalRoles   = (int) db_value("SELECT COUNT(*) FROM roles");
$totalPerms   = (int) db_value("SELECT COUNT(*) FROM permissions");
$auditToday   = (int) db_value(
    "SELECT COUNT(*) FROM audit_logs WHERE created_at >= :since",
    [':since' => date('Y-m-d') . ' 00:00:00']
);
$lastAudit    = db_one("SELECT * FROM audit_logs ORDER BY id DESC LIMIT 1");
$userRoles    = $user['roles'] ?? [];

$pageTitle    = 'Dashboard';
$pageSubtitle = 'Ringkasan sistem';
layout_app_start($pageTitle, $pageSubtitle);
?>
<div class="page-intro">
    <span class="section-label"><?= e(APP_NAME) ?> · NEXT</span>
    <h1>Selamat datang, <?= e((string) ($user['name'] ?? '')) ?></h1>
    <p>
        <?= e((string) ($company['name'] ?? APP_NAME)) ?> ·
        Anda masuk sebagai <strong><?= e((string) ($user['role_name'] ?? '—')) ?></strong>.
        Aplikasi ini dibangun bertahap; tahap <strong>S1 (fondasi)</strong>,
        <strong>S2 (Series &amp; Produk)</strong>, <strong>S3 (Produksi)</strong>,
        <strong>S4 (Stok &amp; FIFO)</strong>, <strong>S5 (Transfer HomeStore)</strong>,
        <strong>S6 (HPP referensi)</strong>, <strong>S7 (Penjualan Offline)</strong>,
        <strong>S8 (Retur &amp; Refund)</strong>, <strong>S9 (Keuangan Inti)</strong>, dan
        <strong>S10 (Pengeluaran)</strong>, <strong>S11 (Marketplace)</strong>, dan
        <strong>S12 (Laporan &amp; Advertising)</strong>, dan
        <strong>S13 (QA &amp; Cutover)</strong> sudah lulus pengujian.
    </p>
</div>

<?php
// Checklist persiapan operasional — DITURUNKAN dari data yang sudah ada
// (tanpa tabel/tombol simpan baru). Panel hilang sendiri setelah semua
// langkah wajib selesai supaya dashboard tetap ringkas.
$onboarding = onboarding_progress();
?>
<?php if (!$onboarding['complete']): ?>
    <section class="panel" style="margin-bottom:18px;">
        <div class="panel__head">
            <div>
                <div class="panel__title">Persiapan operasional
                    <span class="badge badge--info"><?= (int) $onboarding['required_done'] ?>/<?= (int) $onboarding['required'] ?></span>
                </div>
                <div class="panel__sub">Langkah wajib sebelum aplikasi dipakai berjualan
                    · <?= (int) $onboarding['percent'] ?>% selesai</div>
            </div>
            <div class="panel__actions">
                <a class="btn btn--ghost btn--sm"
                   href="<?= e(url('settings.company', ['tab' => 'persiapan'])) ?>">Buka checklist</a>
            </div>
        </div>
        <div class="panel__body">
            <div class="metrics">
                <?php
                $shown = 0;
                foreach ($onboarding['steps'] as $step) {
                    if (empty($step['required']) || $step['done'] || $shown >= 4) {
                        continue;
                    }
                    $shown++;
                    metric($step['label'], 'Belum', $step['route_label']);
                }
                if ($shown === 0) {
                    metric('Semua langkah wajib selesai', 'Siap', 'lanjut input operasional');
                }
                ?>
            </div>
            <?php if ($onboarding['next'] !== null): ?>
                <div class="alert alert--info" style="margin-top:12px;">
                    <?= icon('info', 16) ?>
                    <div>Langkah berikutnya: <strong><?= e((string) $onboarding['next']['label']) ?></strong> —
                        <?= e((string) $onboarding['next']['hint']) ?>
                        <a href="<?= e(url((string) $onboarding['next']['route'])) ?>">
                            <?= e((string) $onboarding['next']['route_label']) ?></a></div>
                </div>
            <?php endif; ?>
            <p class="small muted" style="margin:10px 0 0;">Panduan lengkap urutan input ada di
                berkas <code>PANDUAN-NEXT-INPUT-DATA-AWAL.md</code> atau tab
                <strong>Persiapan</strong> di halaman Perusahaan.</p>
        </div>
    </section>
<?php endif; ?>

<div class="kpi-grid">
    <?php
    stat_card('Pengguna aktif', (string) $activeUsers, $totalUsers . ' akun terdaftar', 'brand', 'user');
    stat_card('Role tersedia', (string) $totalRoles, $totalPerms . ' izin terdaftar', 'info', 'shield');
    stat_card('Aktivitas hari ini', (string) $auditToday, 'tercatat di log aktivitas', 'ok', 'history');
    stat_card('Modul terpasang', 'S12', 'penjualan · keuangan · laporan', 'warn', 'gear');
    ?>
</div>

<div class="grid grid--sidebar">
    <section class="panel">
        <div class="panel__head">
            <div>
                <div class="panel__title">Status pembangunan</div>
                <div class="panel__sub">Sesuai rancangan MOONCALLS NEXT v2.4</div>
            </div>
        </div>
        <div class="table-wrap">
            <table class="table table--compact">
                <thead>
                    <tr><th>Tahap</th><th>Cakupan</th><th>Status</th></tr>
                </thead>
                <tbody>
                <?php
                $stages = [
                    ['S1', 'Fondasi: login, role &amp; hak akses, audit, navigasi 8 bagian', 'selesai'],
                    ['S2', 'Series &amp; Produk (varian, SKU, impor master)', 'selesai'],
                    ['S3', 'Produksi (batch fleksibel, baik/cacat/ditolak)', 'selesai'],
                    ['S4', 'Stok &amp; FIFO per batch', 'selesai'],
                    ['S5', 'HomeStore (transfer stok)', 'selesai'],
                    ['S6', 'HPP manual (referensi)', 'selesai'],
                    ['S7', 'Penjualan offline &amp; pengiriman', 'selesai'],
                    ['S8', 'Retur &amp; refund', 'selesai'],
                    ['S9', 'Keuangan inti (5 menu)', 'selesai'],
                    ['S10', 'Pengeluaran multi-item, DP &amp; kategori', 'selesai'],
                    ['S11', 'Marketplace (Shopee &amp; TikTok)', 'selesai'],
                    ['S12', 'Laporan &amp; Advertising', 'selesai'],
                    ['S13', 'QA &amp; cutover', 'selesai'],
                ];
                foreach ($stages as [$code, $scope, $status]):
                    $tone = $status === 'selesai' ? 'ok' : ($status === 'berikutnya' ? 'info' : 'muted');
                    $label = $status === 'selesai' ? 'Selesai' : ($status === 'berikutnya' ? 'Berikutnya' : 'Belum');
                    ?>
                    <tr>
                        <td><strong><?= e($code) ?></strong></td>
                        <td class="small"><?= $scope ?></td>
                        <td><?= badge($label, $tone) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <div class="stack">
        <?php if (can('production.batches', 'VIEW')): ?>
            <?php $prod = production_overview(); ?>
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Produksi</div>
                        <div class="panel__sub">Batch &amp; hasil penerimaan</div>
                    </div>
                    <div class="panel__actions">
                        <a class="btn btn--ghost btn--sm" href="<?= e(url('production.batches')) ?>">Buka</a>
                    </div>
                </div>
                <div class="panel__body">
                    <div class="metrics">
                        <?php
                        metric('Batch', (string) $prod['total'], $prod['running'] . ' berjalan');
                        metric('Bagus', (string) $prod['good'], 'pcs layak jual');
                        metric('Cacat', (string) $prod['defective'], 'pcs');
                        metric('Ditolak', (string) $prod['rejected'], 'pcs');
                        ?>
                    </div>
                    <?php if ($prod['total'] === 0): ?>
                        <p class="small muted" style="margin-top:10px;margin-bottom:0;">
                            Belum ada batch produksi. Data produksi diisi setelah master produk siap.
                        </p>
                    <?php endif; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if (can('inventory.stock', 'VIEW')): ?>
            <?php $stockOv = stock_overview('WAREHOUSE'); ?>
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Stok</div>
                        <div class="panel__sub">Saldo diturunkan dari ledger</div>
                    </div>
                    <div class="panel__actions">
                        <a class="btn btn--ghost btn--sm" href="<?= e(url('inventory.stock')) ?>">Buka</a>
                    </div>
                </div>
                <div class="panel__body">
                    <div class="metrics">
                        <?php
                        $homeOv = stock_overview('HOMESTORE');
                        metric('Gudang', fmt_number((float) $stockOv['on_hand']) . ' pcs');
                        metric('HomeStore', fmt_number((float) $homeOv['on_hand']) . ' pcs',
                            $homeOv['skus_with_stock'] . ' SKU');
                        metric('Total persediaan',
                            fmt_number((float) ($stockOv['on_hand'] + $homeOv['on_hand'])) . ' pcs');
                        metric('Masuk / keluar Gudang', $stockOv['qty_in'] . ' / ' . $stockOv['qty_out'], 'pcs');
                        ?>
                    </div>
                    <?php if ($stockOv['movements'] === 0): ?>
                        <p class="small muted" style="margin-top:10px;margin-bottom:0;">
                            Belum ada pergerakan stok. Stok muncul setelah batch produksi diselesaikan.
                        </p>
                    <?php endif; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if (can('finance.overview', 'VIEW')): ?>
            <?php
            $finCash = finance_cash_summary();
            $finOwners = finance_owner_summaries();
            $finLoan = finance_loan_summary();
            $finPeriod = finance_period_summary(date('Y-m-01'), hpp_today());
            $finOut = finance_out_by_type(date('Y-m-01'), hpp_today());
            $finCapital = 0;
            $finWithdraw = 0;
            foreach ($finOwners as $owner) {
                $finCapital += $owner['capital_minor'];
                $finWithdraw += $owner['withdrawn_minor'];
            }
            ?>
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Keuangan</div>
                        <div class="panel__sub">Kas &amp; bank · modal · pinjaman</div>
                    </div>
                    <div class="panel__actions">
                        <a class="btn btn--ghost btn--sm" href="<?= e(url('finance.overview')) ?>">Buka</a>
                    </div>
                </div>
                <div class="panel__body">
                    <div class="metrics">
                        <?php
                        metric('Total saldo', fmt_minor($finCash['total_minor']));
                        metric('Masuk bulan ini', fmt_minor($finPeriod['total_in']),
                            'tanpa transfer');
                        metric('Pengeluaran bulan ini', fmt_minor($finOut['EXPENSE']),
                            'kas keluar');
                        metric('Modal pemilik', fmt_minor($finCapital - $finWithdraw));
                        metric('Sisa pinjaman', fmt_minor($finLoan['remaining_minor']));
                        ?>
                    </div>
                    <?php
                    // Pembayaran penjualan yang belum diposting ke kas (keputusan S9: dua langkah).
                    $unpostedPay = finance_unposted_sales_payments();
                    $unpostedRefund = finance_unposted_refunds();
                    ?>
                    <?php if ($unpostedPay || $unpostedRefund): ?>
                        <div class="alert alert--info" style="margin-top:12px;">
                            <?= icon('info', 16) ?>
                            <div>
                                <?php if ($unpostedPay): ?>
                                    <strong><?= count($unpostedPay) ?></strong> pembayaran penjualan belum masuk kas.
                                <?php endif; ?>
                                <?php if ($unpostedRefund): ?>
                                    <strong><?= count($unpostedRefund) ?></strong> refund selesai belum dicatat sebagai kas keluar.
                                <?php endif; ?>
                                <a href="<?= e(url('finance.income')) ?>">Catat ke kas</a>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if (can('sales.shopee', 'VIEW') || can('sales.tiktok', 'VIEW')): ?>
            <?php
            // Ringkasan GABUNGAN Shopee + TikTok dari satu database penjualan
            // (tidak ada tabel/angka duplikat — query yang sama dengan halaman platform).
            $mkt = marketplace_combined_summary(date('Y-m-01'), hpp_today());
            $mktRoutes = [];
            if (can('sales.shopee', 'VIEW')) {
                $mktRoutes[] = ['route' => 'sales.shopee', 'label' => 'Shopee'];
            }
            if (can('sales.tiktok', 'VIEW')) {
                $mktRoutes[] = ['route' => 'sales.tiktok', 'label' => 'TikTok Shop'];
            }
            ?>
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Marketplace</div>
                        <div class="panel__sub">Shopee + TikTok · bulan ini</div>
                    </div>
                    <div class="panel__actions">
                        <?php foreach ($mktRoutes as $mktRoute): ?>
                            <a class="btn btn--ghost btn--sm"
                               href="<?= e(url($mktRoute['route'])) ?>"><?= e($mktRoute['label']) ?></a>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="panel__body">
                    <div class="metrics">
                        <?php
                        metric('Pesanan', (string) $mkt['orders']['orders'],
                            $mkt['orders']['processing'] . ' belum diserahkan');
                        metric('Nilai pesanan', fmt_minor($mkt['orders']['order_value_minor']),
                            'bukan uang masuk');
                        metric('Nilai bersih settlement', fmt_minor($mkt['settlement']['net']));
                        metric('Belum cair', fmt_minor($mkt['settlement']['outstanding']),
                            $mkt['settlement']['pending'] . ' settlement menunggu');
                        ?>
                    </div>
                    <?php if ($mkt['orders']['unmapped_skus'] > 0): ?>
                        <div class="alert alert--warning" style="margin-top:12px;">
                            <?= icon('warn', 16) ?>
                            <div><?= (int) $mkt['orders']['unmapped_skus'] ?> SKU marketplace belum
                                dipetakan — pesanan dengan SKU itu tidak diimpor.</div>
                        </div>
                    <?php endif; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if (can('sales.offline', 'VIEW')): ?>
            <?php $salesOv = sales_overview(); ?>
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Penjualan</div>
                        <div class="panel__sub">Kategori pemasukan saja</div>
                    </div>
                    <div class="panel__actions">
                        <a class="btn btn--ghost btn--sm" href="<?= e(url('sales.offline')) ?>">Buka</a>
                    </div>
                </div>
                <div class="panel__body">
                    <div class="metrics">
                        <?php
                        metric('Nilai penjualan', fmt_minor($salesOv['sales_total']));
                        metric('Dibayar', fmt_minor($salesOv['paid_total']));
                        metric('Sisa', fmt_minor($salesOv['remaining_total']),
                            $salesOv['overdue'] > 0 ? $salesOv['overdue'] . ' lewat tempo' : '');
                        metric('Pesanan', (string) $salesOv['total'],
                            $salesOv['running'] . ' berjalan');
                        ?>
                    </div>
                    <?php if ($salesOv['total'] === 0): ?>
                        <p class="small muted" style="margin-top:10px;margin-bottom:0;">
                            Belum ada pesanan. Data penjualan diisi setelah master &amp; stok siap.
                        </p>
                    <?php endif; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if (can('production.hpp', 'VIEW')): ?>
            <?php $hppOv = hpp_overview(); ?>
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">HPP referensi</div>
                        <div class="panel__sub">Angka manual, bukan hitungan bahan</div>
                    </div>
                    <div class="panel__actions">
                        <a class="btn btn--ghost btn--sm" href="<?= e(url('production.hpp')) ?>">Buka</a>
                    </div>
                </div>
                <div class="panel__body">
                    <div class="metrics">
                        <?php
                        metric('Sudah punya HPP', (string) $hppOv['with_value'], 'SKU');
                        metric('Belum tersedia', (string) $hppOv['missing'], 'SKU');
                        metric('Rentang HPP', $hppOv['min'] === null ? '—'
                            : fmt_minor((int) $hppOv['min']) . ' – ' . fmt_minor((int) $hppOv['max']));
                        metric('Entri', (string) $hppOv['entries'], $hppOv['batch_entries'] . ' per batch');
                        ?>
                    </div>
                    <?php if ($hppOv['missing'] > 0): ?>
                        <p class="small muted" style="margin-top:10px;margin-bottom:0;">
                            <?= (int) $hppOv['missing'] ?> SKU belum punya HPP — laba kotor nanti
                            ditandai belum final untuk SKU tersebut.
                        </p>
                    <?php endif; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if (can('product.products', 'VIEW')): ?>
            <?php $master = product_master_summary(); ?>
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Master produk</div>
                        <div class="panel__sub">Series · Produk · Varian · SKU</div>
                    </div>
                    <div class="panel__actions">
                        <a class="btn btn--ghost btn--sm" href="<?= e(url('product.products')) ?>">Buka</a>
                    </div>
                </div>
                <div class="panel__body">
                    <div class="metrics">
                        <?php
                        metric('Series', (string) $master['series'], $master['series_active'] . ' aktif');
                        metric('Produk', (string) $master['products'], $master['products_active'] . ' aktif');
                        metric('Varian', (string) $master['variants']);
                        metric('SKU', (string) $master['skus'], $master['skus_active'] . ' aktif');
                        ?>
                    </div>
                    <?php if ($master['variants_without_sku'] > 0): ?>
                        <div class="alert alert--warning" style="margin-top:12px;margin-bottom:0;">
                            <?= icon('warn', 16) ?>
                            <div><?= (int) $master['variants_without_sku'] ?> varian belum punya SKU —
                                buka detail produk untuk memperbaiki.</div>
                        </div>
                    <?php endif; ?>
                </div>
            </section>
        <?php endif; ?>

        <section class="panel">
            <div class="panel__head">
                <div>
                    <div class="panel__title">Akun Anda</div>
                    <div class="panel__sub">Hak akses yang melekat</div>
                </div>
            </div>
            <div class="panel__body stack stack--sm">
                <div class="meta-list">
                    <div class="meta-row">
                        <span class="meta-row__key">Nama</span>
                        <span class="meta-row__val"><strong><?= e((string) $user['name']) ?></strong></span>
                    </div>
                    <div class="meta-row">
                        <span class="meta-row__key">Email</span>
                        <span class="meta-row__val"><?= e((string) $user['email']) ?></span>
                    </div>
                    <div class="meta-row">
                        <span class="meta-row__key">Role</span>
                        <span class="meta-row__val">
                            <?php foreach ($userRoles as $roleCode): ?>
                                <?= badge((string) (app_roles()[$roleCode]['name'] ?? $roleCode), 'info') ?>
                            <?php endforeach; ?>
                            <?php if (!$userRoles): ?><?= badge('Tanpa role', 'warn') ?><?php endif; ?>
                        </span>
                    </div>
                    <div class="meta-row">
                        <span class="meta-row__key">Masuk terakhir</span>
                        <span class="meta-row__val"><?= e(fmt_datetime($user['last_login_at'] ?? null)) ?></span>
                    </div>
                </div>
                <a class="btn btn--ghost btn--block" href="<?= e(url('settings.account')) ?>">
                    <?= icon('user', 15) ?> Buka Akun Saya
                </a>
            </div>
        </section>

        <section class="panel">
            <div class="panel__head">
                <div>
                    <div class="panel__title">Aktivitas terakhir</div>
                    <div class="panel__sub">Dari log audit</div>
                </div>
                <div class="panel__actions">
                    <?php if (can('settings.audit', 'VIEW')): ?>
                        <a class="btn btn--ghost btn--sm" href="<?= e(url('settings.audit')) ?>">Lihat semua</a>
                    <?php endif; ?>
                </div>
            </div>
            <div class="panel__body">
                <?php if (!$lastAudit): ?>
                    <div class="empty">
                        <div class="empty__title">Belum ada aktivitas</div>
                        <div>Setiap tindakan penting akan tercatat di sini.</div>
                    </div>
                <?php else: ?>
                    <div class="timeline">
                        <?php foreach (db_all("SELECT * FROM audit_logs ORDER BY id DESC LIMIT 5") as $row): ?>
                            <div class="timeline__item">
                                <span class="timeline__dot"></span>
                                <div class="timeline__body">
                                    <div class="timeline__title">
                                        <?= badge((string) $row['action'], audit_action_tone((string) $row['action'])) ?>
                                        <span class="small muted"><?= e((string) $row['module']) ?></span>
                                    </div>
                                    <div class="timeline__meta">
                                        <?= e((string) ($row['user_name'] ?? 'system')) ?> ·
                                        <?= e(fmt_datetime((string) $row['created_at'])) ?>
                                    </div>
                                    <?php if (!empty($row['description'])): ?>
                                        <div class="small"><?= e((string) $row['description']) ?></div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </section>
    </div>
</div>
<?php
layout_app_end();

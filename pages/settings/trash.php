<?php
/**
 * Sampah Data (Recycle Bin) — R1.
 *
 * Halaman pemilik untuk melihat, memulihkan, dan menghapus permanen data yang
 * sudah dipindahkan dari modul asalnya. Data disimpan 30 hari; setelah itu
 * dihapus permanen otomatis HANYA bila tidak ada dependensi.
 *
 * Halaman ini TIDAK mengubah angka stok/saldo: yang dipindahkan ke sini hanya
 * data yang belum pernah memengaruhi stok maupun uang.
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

$canRestore = can('settings.trash', 'EDIT');
$canPurge   = can('settings.trash', 'DELETE');

/** Kembali ke halaman sampah dengan filter yang sedang aktif (aman dari nilai liar). */
$backTo = static function (array $overrides = []): never {
    $params = [];
    foreach (['q', 'm', 'st', 'from', 'to', 'page'] as $key) {
        $value = (string) ($_GET[$key] ?? '');
        if ($value !== '') {
            $params[$key] = $value;
        }
    }
    redirect_to('settings.trash', array_merge($params, $overrides));
};

// --- POST ----------------------------------------------------------------
if (is_post()) {
    csrf_guard();
    $action = (string) input('action', '');
    $trashId = (int) input('trash_id', '0');
    $row = $trashId > 0 ? trash_find($trashId) : null;

    try {
        if ($row === null) {
            flash('error', 'Data Sampah tidak ditemukan.');
            $backTo();
        }

        if ($action === 'restore') {
            require_permission('settings.trash', 'EDIT');
            $result = trash_restore($trashId);
            flash($result['ok'] ? 'success' : 'error', $result['message']);
            $backTo($result['ok'] ? [] : ['view' => $trashId]);
        }

        if ($action === 'purge') {
            require_permission('settings.trash', 'DELETE');
            $result = trash_purge($trashId, 'MANUAL', (string) input('purge_reason', ''));
            flash($result['ok'] ? 'success' : 'error', $result['message']);
            $backTo($result['ok'] ? [] : ['view' => $trashId]);
        }

        flash('error', 'Aksi Sampah Data tidak dikenali.');
        $backTo();
    } catch (TrashException $e) {
        flash('error', $e->getMessage());
        $backTo(['view' => $trashId]);
    } catch (Throwable $e) {
        error_log('[MOONCALLS NEXT] trash page: ' . $e->getMessage());
        flash('error', 'Tindakan Sampah Data gagal diproses. Coba lagi.');
        $backTo(['view' => $trashId]);
    }
}

// --- Data ----------------------------------------------------------------
$filters = trash_filters();
$stats   = trash_stats();
$pager   = paginate(trash_count($filters), 20);
$rows    = trash_query($filters, $pager['perPage'], $pager['offset']);

$viewId = (int) input('view', '0');
$view   = $viewId > 0 ? trash_find($viewId) : null;
$checks = $view ? [
    'restore' => trash_restore_check($view),
    'purge'   => trash_purge_check($view),
] : ['restore' => ['ok' => false, 'reason' => ''], 'purge' => ['ok' => false, 'reason' => '']];

$pageTitle    = 'Sampah Data';
$pageSubtitle = 'Data & Pengaturan';
layout_app_start($pageTitle, $pageSubtitle);
?>
<div class="page-intro">
    <span class="section-label">Data &amp; Pengaturan</span>
    <h1>Sampah Data</h1>
    <p>Data yang dihapus dari modul tidak langsung hilang. Data disimpan
        <strong><?= TRASH_RETENTION_DAYS ?> hari</strong> dan dapat dipulihkan dengan ID serta nomor
        referensi yang sama — tanpa membuat transaksi baru dan tanpa mengubah stok, saldo, atau laporan.</p>
</div>

<div class="kpi-grid">
    <?php
    stat_card('Di sampah', (string) $stats['trashed'], 'bisa dipulihkan', 'warn', 'clock');
    stat_card('Dipulihkan', (string) $stats['restored'], 'kembali ke modul asal', 'ok', 'check');
    stat_card('Hapus permanen', (string) $stats['purged'], 'sudah tidak bisa dikembalikan', 'muted', 'history');
    stat_card('Jatuh tempo ≤3 hari', (string) $stats['due_soon'], 'segera dihapus otomatis', 'danger', 'warn');
    ?>
</div>

<?php if ($view === null): ?>
<div class="grid">
    <section class="panel">
        <div class="panel__head">
            <div>
                <div class="panel__title">Daftar data terhapus</div>
                <div class="panel__sub">
                    <?= count($rows) ?> dari <?= trash_count($filters) ?> data
                    <?= array_filter($filters) ? ' (terfilter)' : '' ?>
                </div>
            </div>
            <div class="panel__actions">
                <span class="small muted">
                    Pemeriksaan otomatis terakhir:
                    <?= $stats['last_purge'] !== '' ? e(fmt_datetime($stats['last_purge'])) : 'belum pernah' ?>
                </span>
            </div>
        </div>
        <div class="panel__body panel__body--tight" style="border-bottom:1px solid var(--border);">
            <?php
            render_filters('settings.trash', [
                ['key' => 'q', 'label' => 'Cari', 'placeholder' => 'Nama, nomor, alasan, pengguna'],
                ['key' => 'm', 'label' => 'Jenis data', 'type' => 'select',
                    'options' => trash_module_options(), 'empty' => 'Semua jenis data'],
                ['key' => 'st', 'label' => 'Status', 'type' => 'select',
                    'options' => array_combine(array_keys(trash_statuses()),
                        array_column(trash_statuses(), 'label')), 'empty' => 'Semua status'],
                ['key' => 'from', 'label' => 'Dihapus dari', 'type' => 'date'],
                ['key' => 'to', 'label' => 'Sampai', 'type' => 'date'],
            ], $filters);
            ?>
        </div>
        <div class="table-wrap">
            <table class="table table--compact">
                <thead>
                    <tr>
                        <th>Data</th><th>Modul asal</th><th>Referensi</th>
                        <th>Dibuat</th><th>Dihapus</th><th>Oleh</th>
                        <th>Sisa waktu</th><th>Status</th><th class="cell-actions">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$rows): ?>
                    <?php render_empty_row(9, 'Sampah Data kosong',
                        'Data yang Anda hapus dari modul akan muncul di sini dan bisa dipulihkan.'); ?>
                <?php endif; ?>
                <?php foreach ($rows as $row): ?>
                    <?php
                    $isTrashed = $row['status'] === 'TRASHED';
                    $dueSoon   = $isTrashed && strtotime((string) $row['purge_after']) <= strtotime('+3 days');
                    $detailUrl = url('settings.trash', array_filter([
                        'view' => (int) $row['id'], 'q' => $filters['q'], 'm' => $filters['m'],
                        'st' => $filters['st'], 'from' => $filters['from'], 'to' => $filters['to'],
                        'page' => current_page() > 1 ? current_page() : '',
                    ], static fn($v) => $v !== '' && $v !== null));
                    ?>
                    <tr>
                        <td>
                            <a href="<?= e($detailUrl) ?>"><strong><?= e((string) $row['label']) ?></strong></a>
                            <div class="small muted"><?= e((string) $row['summary']) ?>
                                <?php if ((int) $row['child_count'] > 0): ?>
                                    · <?= (int) $row['child_count'] ?> baris rincian
                                <?php endif; ?>
                            </div>
                            <?php if (!empty($row['reason'])): ?>
                                <div class="small muted">Alasan: <?= e((string) $row['reason']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="small"><?= e(trash_source_label($row)) ?></td>
                        <td class="small"><code><?= e((string) $row['reference']) ?></code>
                            <div class="small muted">ID asli #<?= (int) $row['entity_id'] ?></div>
                        </td>
                        <td class="small"><?= e(fmt_date((string) $row['record_created_at'])) ?></td>
                        <td class="small"><?= e(fmt_datetime((string) $row['deleted_at'])) ?></td>
                        <td class="small"><?= e((string) ($row['deleted_by_name'] ?? '—')) ?></td>
                        <td class="small">
                            <?php if ($isTrashed): ?>
                                <span class="<?= $dueSoon ? 'text-danger' : '' ?>">
                                    <?= e(trash_remaining_label((string) $row['purge_after'])) ?>
                                </span>
                            <?php elseif ($row['status'] === 'PURGED'): ?>
                                <?= e(fmt_date((string) $row['purged_at'])) ?>
                            <?php else: ?>
                                <?= e(fmt_date((string) $row['restored_at'])) ?>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?= trash_status_badge((string) $row['status']) ?>
                            <?php if ($isTrashed && !empty($row['purge_note'])): ?>
                                <div class="small muted">tertunda</div>
                            <?php endif; ?>
                        </td>
                        <td class="cell-actions">
                            <a class="btn btn--ghost btn--sm" href="<?= e($detailUrl) ?>">Detail</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($pager['pages'] > 1): ?>
            <div class="panel__body panel__body--tight">
                <?php render_pagination('settings.trash', $pager['page'], $pager['pages'], $pager['total'],
                    array_filter([
                        'q' => $filters['q'], 'm' => $filters['m'], 'st' => $filters['st'],
                        'from' => $filters['from'], 'to' => $filters['to'],
                    ], static fn($v) => $v !== '')); ?>
            </div>
        <?php endif; ?>
    </section>

    <section class="panel">
        <div class="panel__head">
            <div>
                <div class="panel__title">Aturan Sampah Data</div>
                <div class="panel__sub">Kenapa sebagian data tidak bisa dihapus</div>
            </div>
        </div>
        <div class="panel__body stack">
            <div class="alert alert--info">
                <strong>Yang bisa masuk Sampah Data:</strong> hanya data yang belum pernah memengaruhi
                stok atau uang — series/produk tanpa turunan, batch <em>draf</em>, penerimaan produksi
                pada batch berjalan, pesanan <em>draf</em> tanpa pembayaran, dan retur berstatus
                <em>diminta</em>.
            </div>
            <div class="alert alert--warning">
                <strong>Yang TIDAK dihapus, tetapi dibatalkan:</strong> pesanan yang sudah dibayar atau
                mengirim barang, penerimaan pada batch selesai, pengeluaran/pemasukan yang sudah
                memengaruhi saldo, modal/penarikan, dan seluruh dokumen keuangan. Gunakan tombol
                <em>Batalkan</em> (void) di modul asalnya agar jejak stok &amp; saldo tetap utuh.
            </div>
            <p class="small muted">
                Pemulihan menulis ulang data dengan <strong>ID asli</strong>. Bila induknya sudah tidak
                ada atau nomor referensinya sudah dipakai data lain, pemulihan ditolak dengan alasan
                yang jelas — data tidak pernah dipulihkan separuh jalan.
            </p>
            <p class="small muted">
                <strong>Penghapusan otomatis:</strong> setiap data punya tanggal jatuh tempo
                <?= TRASH_RETENTION_DAYS ?> hari sejak dihapus. Penghapusan permanen dijalankan oleh
                pemeriksaan terjadwal (tugas <code>tasks/purge.php</code>) dan ikut diperiksa otomatis
                setiap jam saat aplikasi dipakai. Data yang masih punya dependensi tidak pernah
                dihapus paksa — statusnya menjadi <em>tertunda</em> beserta alasannya.
            </p>
        </div>
    </section>
</div>

<?php else: ?>
<?php
$payloadRows  = trash_payload_rows($view);
$childSummary = trash_child_summary($view);
$isTrashed    = $view['status'] === 'TRASHED';
?>
<div class="grid">
    <section class="panel">
        <div class="panel__head">
            <div>
                <div class="panel__title"><?= e((string) $view['label']) ?></div>
                <div class="panel__sub">
                    <?= e(trash_source_label($view)) ?> · referensi
                    <code><?= e((string) $view['reference']) ?></code> · ID asli
                    #<?= (int) $view['entity_id'] ?>
                </div>
            </div>
            <div class="panel__actions">
                <?= trash_status_badge((string) $view['status']) ?>
                <a class="btn btn--ghost btn--sm" href="<?= e(url('settings.trash')) ?>">Kembali</a>
            </div>
        </div>
        <div class="panel__body stack">
            <div class="metrics">
                <?php
                metric('Dibuat', fmt_datetime((string) $view['record_created_at']));
                metric('Dihapus', fmt_datetime((string) $view['deleted_at']));
                metric('Oleh', (string) ($view['deleted_by_name'] ?? '—'));
                metric('Sisa waktu', $isTrashed
                    ? trash_remaining_label((string) $view['purge_after'])
                    : trash_status_label((string) $view['status']));
                if ($view['amount_minor'] !== null) {
                    metric('Nilai nominal', fmt_minor((int) $view['amount_minor']));
                }
                ?>
            </div>

            <?php if (!empty($view['reason'])): ?>
                <div class="alert alert--info">
                    <strong>Alasan penghapusan:</strong> <?= e((string) $view['reason']) ?>
                </div>
            <?php endif; ?>

            <?php if ($isTrashed && !empty($view['purge_note'])): ?>
                <div class="alert alert--warning">
                    <strong>Penghapusan permanen tertunda:</strong> <?= e((string) $view['purge_note']) ?>
                </div>
            <?php endif; ?>

            <?php if ($view['status'] === 'PURGED'): ?>
                <div class="alert alert--warning">
                    Data ini sudah <strong>dihapus permanen</strong> pada
                    <?= e(fmt_datetime((string) $view['purged_at'])) ?>
                    (mode <?= e($view['purge_mode'] === 'AUTO' ? 'otomatis' : 'manual') ?>).
                    Isi datanya tidak lagi tersimpan; jejak audit tetap dipertahankan.
                </div>
            <?php elseif ($view['status'] === 'RESTORED'): ?>
                <div class="alert alert--success">
                    Data ini sudah <strong>dipulihkan</strong> pada
                    <?= e(fmt_datetime((string) $view['restored_at'])) ?>
                    oleh <?= e((string) ($view['restored_by_name'] ?? '—')) ?>.
                    Potret hanya disimpan sebagai riwayat.
                </div>
            <?php endif; ?>

            <?php if ($payloadRows): ?>
                <div>
                    <span class="section-label">Isi data (potret)</span>
                    <div class="metrics">
                        <?php foreach ($payloadRows as $label => $value): ?>
                            <?php metric($label, $value); ?>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($childSummary): ?>
                <div>
                    <span class="section-label">Rincian tersimpan</span>
                    <div class="metrics">
                        <?php foreach ($childSummary as $label => $count): ?>
                            <?php metric($label, (string) $count . ' baris'); ?>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($isTrashed): ?>
                <div class="divider"></div>
                <div class="stack stack--sm">
                    <span class="section-label">Tindakan</span>

                    <?php if ($checks['restore']['ok']): ?>
                        <form method="post" action="<?= e(url('settings.trash')) ?>" class="inline-form">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="restore">
                            <input type="hidden" name="trash_id" value="<?= (int) $view['id'] ?>">
                            <button class="btn btn--primary btn--sm" type="submit"
                                    data-confirm="Pulihkan data ini ke modul asal dengan ID yang sama?">
                                <?= icon('check', 15) ?> Pulihkan data
                            </button>
                        </form>
                        <p class="small muted">Data kembali ke daftar aktif dengan ID asli
                            #<?= (int) $view['entity_id'] ?>. Tidak ada duplikasi dan tidak ada
                            perubahan stok/saldo.</p>
                    <?php else: ?>
                        <div class="alert alert--warning">
                            <strong>Tidak bisa dipulihkan:</strong> <?= e($checks['restore']['reason']) ?>
                            <?php if (!empty($checks['restore']['hint'])): ?>
                                <div style="margin-top:8px">
                                    <a class="btn btn--ghost btn--sm"
                                       href="<?= e(url('settings.trash', ['view' => (int) $checks['restore']['hint']])) ?>">
                                        Buka data induk di Sampah Data
                                    </a>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <?php if ($canPurge): ?>
                        <?php if ($checks['purge']['ok']): ?>
                            <details class="inline-details trash-delete">
                                <summary class="btn btn--danger btn--sm">Hapus permanen</summary>
                                <div class="trash-delete__box">
                                    <div class="alert alert--danger">
                                        Data akan dihapus <strong>permanen</strong> dan
                                        <strong>tidak dapat dipulihkan</strong>. Jejak audit tetap tersimpan.
                                    </div>
                                    <form method="post" action="<?= e(url('settings.trash')) ?>" class="stack stack--sm">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="purge">
                                        <input type="hidden" name="trash_id" value="<?= (int) $view['id'] ?>">
                                        <label class="small" for="purge-reason">Alasan penghapusan permanen</label>
                                        <input class="input" type="text" id="purge-reason"
                                               name="purge_reason" maxlength="300" required
                                               placeholder="mis. data uji coba, sudah tidak diperlukan">
                                        <button class="btn btn--danger btn--sm" type="submit"
                                                data-confirm="Hapus permanen? Tindakan ini TIDAK bisa dibatalkan.">
                                            Ya, hapus permanen
                                        </button>
                                    </form>
                                </div>
                            </details>
                        <?php else: ?>
                            <div class="alert alert--warning">
                                <strong>Tidak bisa dihapus permanen:</strong>
                                <?= e($checks['purge']['reason']) ?>
                            </div>
                        <?php endif; ?>
                    <?php else: ?>
                        <p class="small muted">Hapus permanen hanya untuk OWNER atau role yang diberi izin
                            <em>Menghapus</em> pada Sampah Data.</p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <section class="panel">
        <div class="panel__head">
            <div>
                <div class="panel__title">Jejak tindakan</div>
                <div class="panel__sub">Tersimpan di Log Aktivitas (tidak ikut terhapus)</div>
            </div>
        </div>
        <div class="panel__body stack">
            <ol class="timeline">
                <li><?= icon('history', 14) ?> <strong>Dihapus</strong> —
                    <?= e(fmt_datetime((string) $view['deleted_at'])) ?>
                    oleh <?= e((string) ($view['deleted_by_name'] ?? '—')) ?></li>
                <?php if (!empty($view['restored_at'])): ?>
                    <li><?= icon('check', 14) ?> <strong>Dipulihkan</strong> —
                        <?= e(fmt_datetime((string) $view['restored_at'])) ?>
                        oleh <?= e((string) ($view['restored_by_name'] ?? '—')) ?></li>
                <?php endif; ?>
                <?php if (!empty($view['purged_at'])): ?>
                    <li><?= icon('warn', 14) ?> <strong>Dihapus permanen</strong> —
                        <?= e(fmt_datetime((string) $view['purged_at'])) ?>
                        (<?= e($view['purge_mode'] === 'AUTO' ? 'otomatis' : 'manual') ?>)</li>
                <?php endif; ?>
                <li><?= icon('clock', 14) ?> <strong>Jadwal hapus permanen otomatis</strong> —
                    <?= e(fmt_datetime((string) $view['purge_after'])) ?></li>
            </ol>
            <p class="small muted">
                Rincian lengkap setiap tindakan (termasuk penolakan pemulihan) ada di
                <a href="<?= e(url('settings.audit', ['m' => 'settings.trash'])) ?>">Log Aktivitas</a>.
            </p>
        </div>
    </section>
</div>
<?php endif; ?>
<?php
layout_app_end();

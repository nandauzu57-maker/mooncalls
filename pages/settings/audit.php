<?php
/**
 * Log Aktivitas — read-only (audit log append-only).
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

$filters = audit_filters();
$pager   = paginate(audit_count($filters), 30);

$result = audit_query($filters, $pager['perPage'], $pager['offset']);
$options = audit_filter_options();

$pageTitle    = 'Log Aktivitas';
$pageSubtitle = 'Data & Pengaturan';
layout_app_start($pageTitle, $pageSubtitle);
?>
<div class="page-intro">
    <span class="section-label">Data &amp; Pengaturan</span>
    <h1>Log Aktivitas</h1>
    <p>Semua tindakan penting tercatat: siapa, kapan, dan apa yang dilakukan.
        Catatan ini <strong>tidak dapat diubah atau dihapus</strong>.</p>
</div>

<section class="panel">
    <div class="panel__head">
        <div>
            <div class="panel__title">Riwayat aktivitas</div>
            <div class="panel__sub"><?= $result['total'] ?> catatan<?= array_filter($filters) ? ' (terfilter)' : '' ?></div>
        </div>
    </div>
    <div class="panel__body panel__body--tight" style="border-bottom:1px solid var(--border);">
        <?php
        render_filters('settings.audit', [
            ['key' => 'q', 'label' => 'Cari', 'placeholder' => 'Deskripsi / pengguna'],
            ['key' => 'a', 'label' => 'Aksi', 'type' => 'select', 'options' => array_combine($options['actions'], $options['actions']), 'empty' => 'Semua aksi'],
            ['key' => 'm', 'label' => 'Modul', 'type' => 'select', 'options' => array_combine($options['modules'], $options['modules']), 'empty' => 'Semua modul'],
            ['key' => 'from', 'label' => 'Dari', 'type' => 'date'],
            ['key' => 'to', 'label' => 'Sampai', 'type' => 'date'],
        ], $filters);
        ?>
    </div>
    <div class="table-wrap">
        <table class="table table--compact">
            <thead>
                <tr><th>Waktu</th><th>Pengguna</th><th>Aksi</th><th>Modul</th><th>Keterangan</th><th>IP</th></tr>
            </thead>
            <tbody>
            <?php if (!$result['rows']): ?>
                <?php render_empty_row(6, 'Belum ada aktivitas', 'Aktivitas akan muncul setelah ada tindakan di aplikasi.'); ?>
            <?php endif; ?>
            <?php foreach ($result['rows'] as $row): ?>
                <tr>
                    <td class="small">
                        <?= e(fmt_datetime((string) $row['created_at'])) ?>
                        <div class="small muted"><?= e(fmt_relative((string) $row['created_at'])) ?></div>
                    </td>
                    <td class="small"><?= e((string) ($row['user_name'] ?? 'system')) ?></td>
                    <td><?= badge((string) $row['action'], audit_action_tone((string) $row['action'])) ?></td>
                    <td class="small mono"><?= e((string) $row['module']) ?></td>
                    <td class="small"><?= e((string) ($row['description'] ?? '')) ?></td>
                    <td class="small muted"><?= e((string) ($row['ip_address'] ?? '—')) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php render_pagination('settings.audit', $pager['page'], $pager['pages'], $result['total'], $filters); ?>
</section>
<?php
layout_app_end();

<?php
/**
 * Perusahaan (data identitas usaha) — S1.
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

$company = default_company();
if (!$company) {
    flash('error', 'Data perusahaan tidak ditemukan.');
    redirect_to('dashboard');
}

if (is_post()) {
    csrf_guard();
    require_permission('settings.company', 'EDIT');

    $name    = trim((string) input('name', ''));
    $legal   = input('legal_name', '');
    $email   = trim((string) input('email', ''));
    $phone   = input('phone', '');
    $address = input('address', '');
    $city    = input('city', '');

    $errors = [];
    if (mb_strlen($name) < 2) {
        $errors[] = 'Nama perusahaan minimal 2 karakter.';
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Format email perusahaan tidak valid.';
    }
    if ($errors) {
        flash('error', implode(' ', $errors));
        redirect_to('settings.company');
    }

    db_exec(
        "UPDATE companies
            SET name = :name, legal_name = :legal, email = :email, phone = :phone,
                address = :address, city = :city, updated_at = :at
          WHERE id = :id",
        [
            ':name' => $name, ':legal' => $legal, ':email' => $email !== '' ? $email : null,
            ':phone' => $phone, ':address' => $address, ':city' => $city,
            ':at' => now(), ':id' => (int) $company['id'],
        ]
    );

    audit_log('UPDATE', 'settings.company', (string) $company['id'], 'Memperbarui data perusahaan');
    flash('success', 'Data perusahaan diperbarui.');
    redirect_to('settings.company');
}

$canEdit = can('settings.company', 'EDIT');
$company = default_company();

$pageTitle    = 'Perusahaan';
$pageSubtitle = 'Data & Pengaturan';
layout_app_start($pageTitle, $pageSubtitle);
?>
<?php $tab = filter_value('tab', ['persiapan']); ?>

<div class="page-intro">
    <span class="section-label">Data &amp; Pengaturan</span>
    <h1>Perusahaan</h1>
    <p>Identitas usaha yang dipakai pada dokumen dan laporan.</p>
</div>

<div class="tabs">
    <a class="tabs__link <?= $tab === '' ? 'is-active' : '' ?>"
       href="<?= e(url('settings.company')) ?>">Data perusahaan</a>
    <a class="tabs__link <?= $tab === 'persiapan' ? 'is-active' : '' ?>"
       href="<?= e(url('settings.company', ['tab' => 'persiapan'])) ?>">Persiapan operasional</a>
</div>

<?php if ($tab === 'persiapan'): ?>
    <?php
    // Checklist DITURUNKAN dari data yang sudah ada (tanpa tabel/penyimpanan baru).
    $onboarding = onboarding_progress();
    ?>
    <div class="kpi-grid">
        <?php
        stat_card('Langkah wajib', $onboarding['required_done'] . ' / ' . $onboarding['required'],
            $onboarding['percent'] . '% selesai', $onboarding['complete'] ? 'ok' : 'warn', 'check');
        stat_card('Langkah opsional', $onboarding['optional_done'] . ' / ' . $onboarding['optional'],
            'boleh dilewati', 'info', 'grid');
        stat_card('Status', $onboarding['complete'] ? 'Siap operasional' : 'Belum siap',
            $onboarding['complete'] ? 'semua langkah wajib selesai' : 'selesaikan langkah wajib',
            $onboarding['complete'] ? 'ok' : 'warn', 'shield');
        stat_card('Panduan', 'PANDUAN-NEXT-INPUT-DATA-AWAL', 'berkas di root workspace', 'brand', 'info');
        ?>
    </div>

    <?php if ($onboarding['next'] !== null): ?>
        <div class="alert alert--info">
            <?= icon('info', 16) ?>
            <div>Langkah berikutnya: <strong><?= e((string) $onboarding['next']['label']) ?></strong> —
                <?= e((string) $onboarding['next']['hint']) ?>
                <a href="<?= e(url((string) $onboarding['next']['route'])) ?>">
                    <?= e((string) $onboarding['next']['route_label']) ?></a></div>
        </div>
    <?php else: ?>
        <div class="alert alert--success">
            <?= icon('check', 16) ?>
            <div>Semua langkah wajib selesai. Aplikasi siap dipakai untuk operasional harian.</div>
        </div>
    <?php endif; ?>

    <section class="panel">
        <div class="panel__head">
            <div>
                <div class="panel__title">Checklist persiapan</div>
                <div class="panel__sub">Urutan yang disarankan — dari atas ke bawah</div>
            </div>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr><th>#</th><th>Langkah</th><th>Status</th><th>Keterangan</th>
                        <th>Wajib?</th><th></th></tr>
                </thead>
                <tbody>
                <?php foreach ($onboarding['steps'] as $i => $step): ?>
                    <tr>
                        <td class="small muted"><?= $i + 1 ?></td>
                        <td><strong><?= e((string) $step['label']) ?></strong>
                            <div class="small muted"><?= e((string) $step['hint']) ?></div></td>
                        <td><?= $step['done'] ? badge('Selesai', 'ok')
                            : (!empty($step['required']) ? badge('Belum', 'warn') : badge('Opsional', 'muted')) ?></td>
                        <td class="small"><?= e((string) $step['detail']) ?></td>
                        <td class="small"><?= !empty($step['required']) ? 'Wajib' : 'Opsional' ?></td>
                        <td class="cell-actions">
                            <a class="btn btn--ghost btn--sm"
                               href="<?= e(url((string) $step['route'])) ?>"><?= e((string) $step['route_label']) ?></a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="panel__body">
            <p class="small muted" style="margin:0;">Checklist ini hanya menampilkan status — tidak menyimpan
                data apa pun. Semua pengisian dilakukan di halaman modul masing-masing
                (lihat tautan pada setiap baris).</p>
        </div>
    </section>
    <?php layout_app_end(); exit; ?>
<?php endif; ?>

<div class="grid grid--sidebar">
    <section class="panel">
        <div class="panel__head">
            <div>
                <div class="panel__title">Data perusahaan</div>
                <div class="panel__sub">Kode <?= e((string) $company['code']) ?></div>
            </div>
        </div>
        <div class="panel__body">
            <form method="post" action="<?= e(url('settings.company')) ?>" class="form-grid" novalidate>
                <?= csrf_field() ?>

                <div class="field">
                    <label for="co-name">Nama perusahaan <span class="text-danger">*</span></label>
                    <input class="input" type="text" id="co-name" name="name" required maxlength="120"
                           value="<?= e((string) $company['name']) ?>" <?= $canEdit ? '' : 'disabled' ?>>
                </div>
                <div class="field">
                    <label for="co-legal">Nama legal</label>
                    <input class="input" type="text" id="co-legal" name="legal_name" maxlength="160"
                           value="<?= e((string) ($company['legal_name'] ?? '')) ?>" <?= $canEdit ? '' : 'disabled' ?>>
                </div>
                <div class="field">
                    <label for="co-email">Email</label>
                    <input class="input" type="email" id="co-email" name="email"
                           value="<?= e((string) ($company['email'] ?? '')) ?>" <?= $canEdit ? '' : 'disabled' ?>>
                </div>
                <div class="field">
                    <label for="co-phone">Telepon</label>
                    <input class="input" type="text" id="co-phone" name="phone" maxlength="40"
                           value="<?= e((string) ($company['phone'] ?? '')) ?>" <?= $canEdit ? '' : 'disabled' ?>>
                </div>
                <div class="field field--full">
                    <label for="co-address">Alamat</label>
                    <textarea class="textarea" id="co-address" name="address" rows="3"
                              <?= $canEdit ? '' : 'disabled' ?>><?= e((string) ($company['address'] ?? '')) ?></textarea>
                </div>
                <div class="field">
                    <label for="co-city">Kota</label>
                    <input class="input" type="text" id="co-city" name="city" maxlength="80"
                           value="<?= e((string) ($company['city'] ?? '')) ?>" <?= $canEdit ? '' : 'disabled' ?>>
                </div>
                <div class="field">
                    <label>Negara / Mata uang</label>
                    <input class="input" type="text"
                           value="<?= e((string) $company['country']) ?> / <?= e((string) $company['currency']) ?>"
                           disabled>
                    <span class="hint">Nilai tetap pada tahap awal (Rupiah, Indonesia).</span>
                </div>

                <?php if ($canEdit): ?>
                    <div class="field field--full row">
                        <button class="btn btn--primary" type="submit"><?= icon('check', 16) ?> Simpan</button>
                    </div>
                <?php endif; ?>
            </form>
        </div>
    </section>

    <section class="panel">
        <div class="panel__head">
            <div class="panel__title">Informasi</div>
        </div>
        <div class="panel__body stack stack--sm">
            <div class="meta-list">
                <div class="meta-row"><span class="meta-row__key">Kode</span>
                    <span class="meta-row__val mono"><?= e((string) $company['code']) ?></span></div>
                <div class="meta-row"><span class="meta-row__key">Status</span>
                    <span class="meta-row__val"><?= badge((string) $company['status'] === 'ACTIVE' ? 'Aktif' : 'Nonaktif',
                        (string) $company['status'] === 'ACTIVE' ? 'ok' : 'muted') ?></span></div>
                <div class="meta-row"><span class="meta-row__key">Dibuat</span>
                    <span class="meta-row__val"><?= e(fmt_datetime($company['created_at'] ?? null)) ?></span></div>
                <div class="meta-row"><span class="meta-row__key">Diperbarui</span>
                    <span class="meta-row__val"><?= e(fmt_datetime($company['updated_at'] ?? null)) ?></span></div>
            </div>
            <div class="auth-note">
                <?= icon('info', 16) ?>
                <div>Data ini dipakai pada kop dokumen dan laporan. Perubahan dicatat di log aktivitas.</div>
            </div>
        </div>
    </section>
</div>
<?php
layout_app_end();

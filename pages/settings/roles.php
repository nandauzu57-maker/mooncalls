<?php
/**
 * Role & Hak Akses — matrix read-only.
 *
 * Menampilkan permission EFEKTIF setiap role untuk SELURUH modul (bukan hanya
 * modul fondasi) agar pemilik dapat memeriksa siapa boleh apa. Pengubahan grant
 * lewat UI tidak disediakan: role default di-seed dari registry.
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

$roles = db_all("SELECT * FROM roles ORDER BY level DESC, name");

// Permission efektif per role.
$rows = db_all(
    "SELECT r.code AS role_code, p.module, p.action
       FROM role_permissions rp
       JOIN roles r ON r.id = rp.role_id
       JOIN permissions p ON p.id = rp.permission_id"
);
$matrix = [];
foreach ($rows as $row) {
    $matrix[$row['role_code']][$row['module']][$row['action']] = true;
}

// Seluruh modul non-personal (modul bisnis sudah dibangun; matrix harus lengkap).
// "Akun Saya" dikecualikan karena bersifat personal untuk semua pengguna login.
$modules = array_values(array_filter(app_modules(), fn($m) => empty($m['personal'])));
$groupOrder = [];
foreach (app_nav() as $navGroup) {
    $groupOrder[(string) $navGroup['label']] = count($groupOrder);
}
usort($modules, fn($a, $b) => [$groupOrder[$a['group']] ?? 99, strtolower($a['label'])]
    <=> [$groupOrder[$b['group']] ?? 99, strtolower($b['label'])]);

$selectedRole = filter_value('role', array_column($roles, 'code'));

$pageTitle    = 'Role & Hak Akses';
$pageSubtitle = 'Data & Pengaturan';
layout_app_start($pageTitle, $pageSubtitle);
?>
<div class="page-intro">
    <span class="section-label">Data &amp; Pengaturan</span>
    <h1>Role &amp; Hak Akses</h1>
    <p>Ringkasan izin setiap role. Level menentukan siapa boleh mengelola siapa:
        akun hanya dapat mengelola akun dengan level role lebih rendah.</p>
</div>

<section class="panel">
    <div class="panel__head">
        <div>
            <div class="panel__title">Matriks izin</div>
            <div class="panel__sub"><?= count($modules) ?> modul · hanya baca</div>
        </div>
        <div class="panel__actions">
            <form method="get" action="index.php" class="inline-form">
                <input type="hidden" name="r" value="settings.roles">
                <select class="select" name="role" onchange="this.form.submit()">
                    <option value="">Semua role</option>
                    <?php foreach ($roles as $role): ?>
                        <option value="<?= e((string) $role['code']) ?>"
                            <?= $selectedRole === (string) $role['code'] ? 'selected' : '' ?>>
                            <?= e((string) $role['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </form>
        </div>
    </div>

    <div class="panel__body">
        <div class="table-wrap">
            <table class="table table--compact">
                <thead>
                    <tr>
                        <th>Modul</th>
                        <?php foreach ($roles as $role): ?>
                            <?php if ($selectedRole !== '' && $selectedRole !== (string) $role['code']) { continue; } ?>
                            <th style="text-align:center;">
                                <?= e((string) $role['name']) ?>
                                <div class="small muted">level <?= (int) $role['level'] ?></div>
                            </th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($modules as $module): ?>
                    <tr>
                        <td>
                            <strong><?= e($module['label']) ?></strong>
                            <div class="small muted mono"><?= e($module['code']) ?></div>
                        </td>
                        <?php foreach ($roles as $role): ?>
                            <?php if ($selectedRole !== '' && $selectedRole !== (string) $role['code']) { continue; } ?>
                            <?php
                            $granted = $matrix[$role['code']][$module['code']] ?? [];
                            $all = count(array_intersect_key($granted, app_actions())) === count(app_actions());
                            ?>
                            <td style="text-align:center;">
                                <?php if ($all): ?>
                                    <?= badge('penuh', 'ok') ?>
                                <?php elseif ($granted): ?>
                                    <span class="small">
                                        <?php foreach (array_keys($granted) as $action): ?>
                                            <?= badge(strtolower((string) $action), 'info') ?>
                                        <?php endforeach; ?>
                                    </span>
                                <?php else: ?>
                                    <span class="muted small">—</span>
                                <?php endif; ?>
                            </td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <div class="auth-note" style="margin-top:14px;">
            <?= icon('info', 16) ?>
            <div>
                <strong>OWNER</strong> memiliki akses penuh ke semua modul.
                <strong>ADMIN</strong> mengelola operasional tanpa wewenang modal/penarikan pemilik.
                <strong>SALES</strong> dan <strong>WAREHOUSE</strong> tidak diberi akses HPP.
                Modul <em>Akun Saya</em> bersifat personal: setiap pengguna yang login selalu dapat
                mengelola akunnya sendiri tanpa bergantung role.
            </div>
        </div>
    </div>
</section>
<?php
layout_app_end();

<?php
/**
 * Pengguna & Hak Akses (fondasi S1).
 *
 * Aturan yang ditegakkan di server:
 *  - dapat mengelola akun dengan level role STRICTLY LEBIH RENDAH (OWNER boleh semua, kecuali diri sendiri)
 *  - role yang diberikan tidak boleh melebihi level pengelola
 *  - tidak boleh menonaktifkan/menghapus OWNER aktif terakhir
 *  - tidak boleh mengubah role/status akun sendiri
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

$actor = current_user();

if (is_post()) {
    csrf_guard();
    $action = (string) input('action', '');
    $actorId = (int) $actor['id'];

    // --- Tambah pengguna -------------------------------------------------
    if ($action === 'create') {
        require_permission('settings.users', 'CREATE');

        $role = strtoupper((string) input('role', ''));
        if (!can_assign_role($actor, $role)) {
            flash('error', 'Anda tidak boleh memberikan role tersebut.');
            redirect_to('settings.users');
        }

        $result = auth_create_user([
            'name'     => (string) input('name', ''),
            'email'    => (string) input('email', ''),
            'password' => (string) input_raw('password', ''),
            'role'     => $role,
            'status'   => strtoupper((string) input('status', 'ACTIVE')),
        ], $actorId);

        flash($result['ok'] ? 'success' : 'error', $result['ok']
            ? 'Pengguna baru ditambahkan.'
            : (string) ($result['error'] ?? 'Pengguna gagal ditambahkan.'));
        redirect_to('settings.users');
    }

    // --- Ubah role / status ---------------------------------------------
    if ($action === 'update') {
        require_permission('settings.users', 'EDIT');
        $targetId = (int) input('user_id', '0');
        $target   = db_one("SELECT * FROM users WHERE id = :id", [':id' => $targetId]);
        $target['roles'] = $target ? user_role_codes($targetId) : [];

        if (!$target) {
            flash('error', 'Pengguna tidak ditemukan.');
            redirect_to('settings.users');
        }
        if ($targetId === $actorId) {
            flash('error', 'Anda tidak dapat mengubah role/status akun sendiri. Gunakan Akun Saya untuk nama & kata sandi.');
            redirect_to('settings.users');
        }
        if (!can_manage_user($actor, $target)) {
            audit_log('ACCESS_DENIED', 'settings.users', (string) $targetId,
                'Percobaan mengelola akun dengan level role yang setara/lebih tinggi');
            flash('error', 'Anda hanya dapat mengelola akun dengan role di bawah level Anda.');
            redirect_to('settings.users');
        }

        $newRole   = strtoupper((string) input('role', ''));
        $newStatus = strtoupper((string) input('status', ''));
        if (!array_key_exists($newRole, app_roles()) || !array_key_exists($newStatus, user_statuses())) {
            flash('error', 'Role atau status tidak valid.');
            redirect_to('settings.users');
        }
        if (!can_assign_role($actor, $newRole)) {
            flash('error', 'Anda tidak boleh memberikan role tersebut.');
            redirect_to('settings.users');
        }

        $wasOwnerActive = in_array('OWNER', $target['roles'], true) && $target['status'] === 'ACTIVE';
        $losesOwner = $wasOwnerActive && ($newRole !== 'OWNER' || $newStatus !== 'ACTIVE');
        if ($losesOwner && active_owner_count($targetId) < 1) {
            flash('error', 'Tidak dapat mencabut OWNER aktif terakhir. Tambahkan OWNER lain terlebih dahulu.');
            redirect_to('settings.users');
        }

        $company = default_company();
        db_transaction(function (PDO $pdo) use ($targetId, $newRole, $newStatus, $actorId, $company): void {
            $now = now();
            $pdo->prepare("UPDATE users SET status = :s, updated_at = :at WHERE id = :id")
                ->execute([':s' => $newStatus, ':at' => $now, ':id' => $targetId]);

            $pdo->prepare("DELETE FROM user_roles WHERE user_id = :id")->execute([':id' => $targetId]);
            $pdo->prepare(
                "INSERT OR IGNORE INTO user_roles (user_id, role_id, company_id, assigned_by, created_at)
                 SELECT :user, id, :company, :actor, :at FROM roles WHERE code = :role"
            )->execute([
                ':user' => $targetId, ':company' => $company['id'] ?? null,
                ':actor' => $actorId, ':at' => $now, ':role' => $newRole,
            ]);
        });

        audit_log('USER_UPDATED', 'settings.users', (string) $targetId,
            'Mengubah akun ' . $target['email'] . ': role → ' . $newRole . ', status → ' . $newStatus);
        flash('success', 'Data pengguna diperbarui.');
        redirect_to('settings.users');
    }

    // --- Reset kata sandi ------------------------------------------------
    if ($action === 'reset_password') {
        require_permission('settings.users', 'EDIT');
        $targetId = (int) input('user_id', '0');
        $target   = db_one("SELECT * FROM users WHERE id = :id", [':id' => $targetId]);
        $target['roles'] = $target ? user_role_codes($targetId) : [];

        if (!$target) {
            flash('error', 'Pengguna tidak ditemukan.');
            redirect_to('settings.users');
        }
        if ($targetId !== $actorId && !can_manage_user($actor, $target)) {
            flash('error', 'Anda hanya dapat mengatur sandi akun dengan role di bawah level Anda.');
            redirect_to('settings.users');
        }

        $new = (string) input_raw('new_password', '');
        $problems = password_problems($new, (string) $target['email']);
        if ($problems) {
            flash('error', implode(' ', $problems));
            redirect_to('settings.users', ['view' => $targetId]);
        }

        db_exec("UPDATE users SET password_hash = :h, updated_at = :at WHERE id = :id",
            [':h' => password_hash($new, PASSWORD_DEFAULT), ':at' => now(), ':id' => $targetId]);

        audit_log('PASSWORD_CHANGED', 'settings.users', (string) $targetId,
            'Mengatur ulang kata sandi akun ' . $target['email'] . ' (nilai sandi tidak dicatat)');
        flash('success', 'Kata sandi pengguna diperbarui.');
        redirect_to('settings.users', ['view' => $targetId]);
    }

    flash('error', 'Aksi tidak dikenali.');
    redirect_to('settings.users');
}

// --- Data ----------------------------------------------------------------
$filters = [
    'q'      => filter_value('q'),
    'status' => filter_value('st', array_keys(user_statuses())),
    'role'   => filter_value('rl', array_keys(app_roles())),
];

$where  = [];
$params = [];
if ($filters['q'] !== '') {
    $where[] = '(u.name LIKE :q OR u.email LIKE :q)';
    $params[':q'] = '%' . $filters['q'] . '%';
}
if ($filters['status'] !== '') {
    $where[] = 'u.status = :status';
    $params[':status'] = $filters['status'];
}
if ($filters['role'] !== '') {
    $where[] = 'EXISTS (SELECT 1 FROM user_roles ur2 JOIN roles r2 ON r2.id = ur2.role_id
                         WHERE ur2.user_id = u.id AND r2.code = :role)';
    $params[':role'] = $filters['role'];
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$total = (int) db_value("SELECT COUNT(*) FROM users u $whereSql", $params);
$pager = paginate($total, 20);
$users = db_all(
    "SELECT u.* FROM users u $whereSql ORDER BY u.id ASC LIMIT {$pager['perPage']} OFFSET {$pager['offset']}",
    $params
);
$roleMap = [];
foreach (db_all("SELECT user_id, role_id FROM user_roles") as $row) {
    $roleMap[(int) $row['user_id']][] = (int) $row['role_id'];
}
$rolesById = [];
foreach (db_all("SELECT id, code, name FROM roles") as $row) {
    $rolesById[(int) $row['id']] = $row;
}

$canCreate = can('settings.users', 'CREATE');
$canEdit   = can('settings.users', 'EDIT');
$viewId    = (int) input('view', '0');
$viewUser  = $viewId > 0 ? db_one("SELECT * FROM users WHERE id = :id", [':id' => $viewId]) : null;
if ($viewUser) {
    $viewUser['roles'] = user_role_codes($viewId);
}

$pageTitle    = 'Pengguna';
$pageSubtitle = 'Data & Pengaturan';
layout_app_start($pageTitle, $pageSubtitle);
?>
<div class="page-intro">
    <span class="section-label">Data &amp; Pengaturan</span>
    <h1>Pengguna</h1>
    <p>Kelola akun dan role. Anda hanya dapat mengelola akun dengan role <strong>di bawah</strong>
        level Anda, dan tidak dapat mengubah role/status akun sendiri.</p>
</div>

<div class="kpi-grid">
    <?php
    stat_card('Total pengguna', (string) $total, 'terdaftar', 'brand', 'user');
    stat_card('Aktif', (string) db_value("SELECT COUNT(*) FROM users WHERE status = 'ACTIVE'"), 'bisa masuk', 'ok', 'check');
    stat_card('Menunggu aktivasi', (string) db_value("SELECT COUNT(*) FROM users WHERE status = 'PENDING'"), 'belum bisa masuk', 'warn', 'clock');
    stat_card('Role tersedia', (string) count($rolesById), 'level berbeda', 'info', 'shield');
    ?>
</div>

<div class="grid grid--sidebar">
    <section class="panel">
        <div class="panel__head">
            <div>
                <div class="panel__title">Daftar pengguna</div>
                <div class="panel__sub"><?= $total ?> akun<?= array_filter($filters) ? ' (terfilter)' : '' ?></div>
            </div>
        </div>
        <div class="panel__body panel__body--tight" style="border-bottom:1px solid var(--border);">
            <?php
            render_filters('settings.users', [
                ['key' => 'q', 'label' => 'Cari', 'placeholder' => 'Nama atau email'],
                ['key' => 'st', 'label' => 'Status', 'type' => 'select',
                    'options' => array_map(fn($s) => $s['label'], user_statuses()), 'empty' => 'Semua status'],
                ['key' => 'rl', 'label' => 'Role', 'type' => 'select',
                    'options' => array_map(fn($r) => $r['name'], app_roles()), 'empty' => 'Semua role'],
            ], $filters);
            ?>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr><th>Nama</th><th>Role</th><th>Status</th><th>Masuk terakhir</th><th class="cell-actions"></th></tr>
                </thead>
                <tbody>
                <?php if (!$users): ?>
                    <?php render_empty_row(5, 'Belum ada pengguna', 'Tambahkan pengguna baru pada panel di samping.'); ?>
                <?php endif; ?>
                <?php foreach ($users as $row): ?>
                    <tr>
                        <td>
                            <strong><?= e((string) $row['name']) ?></strong>
                            <div class="small muted"><?= e((string) $row['email']) ?></div>
                        </td>
                        <td class="small">
                            <?php foreach (($roleMap[(int) $row['id']] ?? []) as $roleId): ?>
                                <?= badge((string) ($rolesById[$roleId]['name'] ?? '—'), 'info') ?>
                            <?php endforeach; ?>
                        </td>
                        <td><?= status_badge((string) $row['status']) ?></td>
                        <td class="small"><?= e(fmt_relative($row['last_login_at'] ?? null)) ?></td>
                        <td class="cell-actions">
                            <a class="btn btn--ghost btn--sm" href="<?= e(url('settings.users', ['view' => $row['id']])) ?>">Detail</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php render_pagination('settings.users', $pager['page'], $pager['pages'], $total, $filters); ?>
    </section>

    <div class="stack">
        <?php if ($viewUser): ?>
            <?php
            $targetRoles = $viewUser['roles'];
            $manageable  = $viewId !== (int) $actor['id'] && can_manage_user($actor, $viewUser);
            ?>
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Detail pengguna</div>
                        <div class="panel__sub"><?= e((string) $viewUser['email']) ?></div>
                    </div>
                    <div class="panel__actions">
                        <a class="btn btn--ghost btn--sm" href="<?= e(url('settings.users')) ?>">Tutup</a>
                    </div>
                </div>
                <div class="panel__body stack stack--sm">
                    <div class="meta-list">
                        <div class="meta-row"><span class="meta-row__key">Nama</span>
                            <span class="meta-row__val"><strong><?= e((string) $viewUser['name']) ?></strong></span></div>
                        <div class="meta-row"><span class="meta-row__key">Status</span>
                            <span class="meta-row__val"><?= status_badge((string) $viewUser['status']) ?></span></div>
                        <div class="meta-row"><span class="meta-row__key">Role</span>
                            <span class="meta-row__val">
                                <?php foreach ($targetRoles as $code): ?>
                                    <?= badge((string) (app_roles()[$code]['name'] ?? $code), 'info') ?>
                                <?php endforeach; ?>
                            </span></div>
                        <div class="meta-row"><span class="meta-row__key">Dibuat</span>
                            <span class="meta-row__val"><?= e(fmt_datetime($viewUser['created_at'] ?? null)) ?></span></div>
                        <div class="meta-row"><span class="meta-row__key">Masuk terakhir</span>
                            <span class="meta-row__val"><?= e(fmt_datetime($viewUser['last_login_at'] ?? null)) ?></span></div>
                    </div>

                    <?php if ($canEdit && $manageable): ?>
                        <div class="divider"></div>
                        <form method="post" action="<?= e(url('settings.users')) ?>" class="stack stack--sm">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="update">
                            <input type="hidden" name="user_id" value="<?= (int) $viewUser['id'] ?>">
                            <div class="field">
                                <label for="u-role">Role</label>
                                <select class="select" id="u-role" name="role">
                                    <?php foreach (app_roles() as $code => $role): ?>
                                        <?php if (!can_assign_role($actor, $code)) { continue; } ?>
                                        <option value="<?= e($code) ?>" <?= in_array($code, $targetRoles, true) ? 'selected' : '' ?>>
                                            <?= e($role['name']) ?> · level <?= (int) $role['level'] ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="field">
                                <label for="u-status">Status</label>
                                <select class="select" id="u-status" name="status">
                                    <?php foreach (user_statuses() as $code => $meta): ?>
                                        <option value="<?= e($code) ?>" <?= (string) $viewUser['status'] === $code ? 'selected' : '' ?>>
                                            <?= e($meta['label']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <button class="btn btn--primary" type="submit"><?= icon('check', 15) ?> Simpan</button>
                        </form>

                        <div class="divider"></div>
                        <form method="post" action="<?= e(url('settings.users')) ?>" class="stack stack--sm">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="reset_password">
                            <input type="hidden" name="user_id" value="<?= (int) $viewUser['id'] ?>">
                            <div class="field">
                                <label for="u-pass">Atur ulang kata sandi</label>
                                <input class="input" type="password" id="u-pass" name="new_password" minlength="10"
                                       autocomplete="new-password" placeholder="minimal 10 karakter">
                            </div>
                            <button class="btn btn--ghost" type="submit"
                                    data-confirm="Atur ulang kata sandi pengguna ini?">
                                <?= icon('lock', 15) ?> Atur ulang sandi
                            </button>
                        </form>
                    <?php elseif ($canEdit): ?>
                        <div class="auth-note">
                            <?= icon('info', 16) ?>
                            <div>Akun ini tidak dapat dikelola dari sini (akun sendiri atau level role
                                setara/lebih tinggi).</div>
                        </div>
                    <?php endif; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($canCreate): ?>
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Tambah pengguna</div>
                        <div class="panel__sub">Role menentukan hak akses</div>
                    </div>
                </div>
                <div class="panel__body">
                    <form method="post" action="<?= e(url('settings.users')) ?>" class="stack" novalidate>
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="create">

                        <div class="field">
                            <label for="nu-name">Nama <span class="text-danger">*</span></label>
                            <input class="input" type="text" id="nu-name" name="name" required maxlength="120"
                                   value="<?= e(old('name')) ?>">
                        </div>
                        <div class="field">
                            <label for="nu-email">Email <span class="text-danger">*</span></label>
                            <input class="input" type="email" id="nu-email" name="email" required
                                   value="<?= e(old('email')) ?>">
                        </div>
                        <div class="field">
                            <label for="nu-pass">Kata sandi <span class="text-danger">*</span></label>
                            <input class="input" type="password" id="nu-pass" name="password" required minlength="10"
                                   autocomplete="new-password">
                            <span class="hint">Minimal 10 karakter, huruf + angka.</span>
                        </div>
                        <div class="field">
                            <label for="nu-role">Role <span class="text-danger">*</span></label>
                            <select class="select" id="nu-role" name="role" required>
                                <?php foreach (app_roles() as $code => $role): ?>
                                    <?php if (!can_assign_role($actor, $code)) { continue; } ?>
                                    <option value="<?= e($code) ?>" <?= $code === 'SALES' ? 'selected' : '' ?>>
                                        <?= e($role['name']) ?> · level <?= (int) $role['level'] ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field">
                            <label for="nu-status">Status</label>
                            <select class="select" id="nu-status" name="status">
                                <option value="ACTIVE">Aktif</option>
                                <option value="PENDING">Menunggu aktivasi</option>
                            </select>
                        </div>

                        <button class="btn btn--primary" type="submit"><?= icon('plus', 15) ?> Tambah pengguna</button>
                    </form>
                </div>
            </section>
        <?php endif; ?>
    </div>
</div>
<?php
layout_app_end();

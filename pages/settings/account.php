<?php
/**
 * Akun Saya (modul personal).
 *
 * Hanya mengubah nama & kata sandi SENDIRI. Target user selalu diturunkan dari sesi
 * (tidak pernah dari parameter request), sehingga tidak bisa mengubah akun lain,
 * role, atau status.
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

$user = current_user();

if (is_post()) {
    csrf_guard();
    $action = (string) input('action', '');

    if ($action === 'profile') {
        $name = trim((string) input('name', ''));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            flash('error', 'Nama harus 2–120 karakter.');
            redirect_to('settings.account');
        }
        db_exec("UPDATE users SET name = :n, updated_at = :at WHERE id = :id",
            [':n' => $name, ':at' => now(), ':id' => (int) $user['id']]);
        audit_log('UPDATE', 'settings.account', (string) $user['id'],
            'Mengubah nama akun sendiri menjadi "' . $name . '"');
        flash('success', 'Nama diperbarui.');
        redirect_to('settings.account');
    }

    if ($action === 'password') {
        $current = (string) input_raw('current_password', '');
        $new     = (string) input_raw('new_password', '');
        $confirm = (string) input_raw('confirm_password', '');

        if (!password_verify($current, (string) $user['password_hash'])) {
            flash('error', 'Kata sandi saat ini tidak sesuai.');
            redirect_to('settings.account');
        }
        if ($new !== $confirm) {
            flash('error', 'Konfirmasi kata sandi baru tidak sama.');
            redirect_to('settings.account');
        }
        $problems = password_problems($new, (string) $user['email']);
        if ($problems) {
            flash('error', implode(' ', $problems));
            redirect_to('settings.account');
        }
        if (password_verify($new, (string) $user['password_hash'])) {
            flash('error', 'Kata sandi baru tidak boleh sama dengan yang lama.');
            redirect_to('settings.account');
        }

        db_exec("UPDATE users SET password_hash = :h, updated_at = :at WHERE id = :id",
            [':h' => password_hash($new, PASSWORD_DEFAULT), ':at' => now(), ':id' => (int) $user['id']]);

        // Rotasi sesi & token setelah perubahan kredensial.
        if (!headers_sent()) {
            session_regenerate_id(true);
        }
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

        audit_log('PASSWORD_CHANGED', 'settings.account', (string) $user['id'],
            'Mengubah kata sandi akun sendiri');
        flash('success', 'Kata sandi diperbarui.');
        redirect_to('settings.account');
    }

    flash('error', 'Aksi tidak dikenali.');
    redirect_to('settings.account');
}

$pageTitle    = 'Akun Saya';
$pageSubtitle = 'Profil akun';
layout_app_start($pageTitle, $pageSubtitle);
?>
<div class="page-intro">
    <span class="section-label">Profil Akun</span>
    <h1>Akun Saya</h1>
    <p>Ubah nama dan kata sandi Anda sendiri. Role dan status akun hanya dapat diubah
        oleh pemilik melalui menu Pengguna.</p>
</div>

<div class="grid grid--2">
    <section class="panel">
        <div class="panel__head">
            <div>
                <div class="panel__title">Profil</div>
                <div class="panel__sub">Nama tampilan akun</div>
            </div>
        </div>
        <div class="panel__body">
            <form method="post" action="<?= e(url('settings.account')) ?>" class="stack" novalidate>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="profile">

                <div class="field">
                    <label for="ac-name">Nama <span class="text-danger">*</span></label>
                    <input class="input" type="text" id="ac-name" name="name" required
                           maxlength="120" value="<?= e((string) $user['name']) ?>">
                </div>

                <div class="field">
                    <label for="ac-email">Email</label>
                    <input class="input" type="email" id="ac-email" value="<?= e((string) $user['email']) ?>" disabled>
                    <span class="hint">Email hanya dapat diubah oleh pemilik.</span>
                </div>

                <div class="field">
                    <label>Role</label>
                    <div class="row row--wrap">
                        <?php foreach (($user['roles'] ?? []) as $roleCode): ?>
                            <?= badge((string) (app_roles()[$roleCode]['name'] ?? $roleCode), 'info') ?>
                        <?php endforeach; ?>
                    </div>
                </div>

                <button class="btn btn--primary" type="submit"><?= icon('check', 16) ?> Simpan nama</button>
            </form>
        </div>
    </section>

    <section class="panel">
        <div class="panel__head">
            <div>
                <div class="panel__title">Kata sandi</div>
                <div class="panel__sub">Minimal 10 karakter, huruf + angka</div>
            </div>
        </div>
        <div class="panel__body">
            <form method="post" action="<?= e(url('settings.account')) ?>" class="stack" novalidate>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="password">

                <div class="field">
                    <label for="ac-current">Kata sandi saat ini <span class="text-danger">*</span></label>
                    <input class="input" type="password" id="ac-current" name="current_password" required
                           autocomplete="current-password">
                </div>

                <div class="field">
                    <label for="ac-new">Kata sandi baru <span class="text-danger">*</span></label>
                    <input class="input" type="password" id="ac-new" name="new_password" required
                           minlength="10" autocomplete="new-password">
                </div>

                <div class="field">
                    <label for="ac-confirm">Ulangi kata sandi baru <span class="text-danger">*</span></label>
                    <input class="input" type="password" id="ac-confirm" name="confirm_password" required
                           minlength="10" autocomplete="new-password">
                </div>

                <button class="btn btn--primary" type="submit">
                    <?= icon('lock', 16) ?> Ubah kata sandi
                </button>
            </form>
        </div>
    </section>
</div>
<?php
layout_app_end();

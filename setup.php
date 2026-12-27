<?php
/**
 * Pembuatan akun OWNER pertama (hanya sekali).
 *
 * Halaman ini otomatis tidak bisa dipakai lagi setelah ada pengguna di database,
 * sehingga tidak ada jalur pendaftaran publik (sesuai keputusan F3: pengguna awal
 * satu akun OWNER; pengguna lain ditambahkan dari menu Pengguna).
 */
declare(strict_types=1);

require_once __DIR__ . '/lib/bootstrap.php';

if (has_any_user()) {
    redirect(is_logged_in() ? url('dashboard') : 'login.php');
}

$form      = ['name' => '', 'email' => ''];
$formError = '';

if (is_post()) {
    csrf_guard();

    $form['name']  = (string) input('name', '');
    $form['email'] = mb_strtolower((string) input('email', ''));
    $password      = (string) input_raw('password', '');
    $confirm       = (string) input_raw('password_confirm', '');

    if ($password !== $confirm) {
        $formError = 'Konfirmasi kata sandi tidak sama.';
    } else {
        $result = auth_create_user([
            'name'     => $form['name'],
            'email'    => $form['email'],
            'password' => $password,
            'role'     => 'OWNER',
            'status'   => 'ACTIVE',
        ]);

        if (!$result['ok']) {
            $formError = (string) ($result['error'] ?? 'Akun gagal dibuat.');
        } else {
            $login = attempt_login($form['email'], $password);
            if ($login['ok']) {
                flash('success', 'Akun OWNER berhasil dibuat. Selamat datang di MOONCALLS.');
                redirect_to('dashboard');
            }
            flash('success', 'Akun OWNER berhasil dibuat. Silakan masuk.');
            redirect('login.php');
        }
    }
}

layout_auth_start('Buat Akun OWNER');
?>
<div class="auth-card auth-card--wide">
    <div class="auth-card__head"><?= icon('shield', 22) ?></div>
    <h1 class="auth-card__title">Buat akun OWNER</h1>
    <p class="auth-card__sub">
        Ini akun pemilik pertama. Setelah dibuat, halaman ini tidak bisa dipakai lagi —
        pengguna lain ditambahkan dari <strong>Data &amp; Pengaturan → Pengguna</strong>.
    </p>

    <?php if ($formError !== ''): ?>
        <div class="alert alert--danger"><?= icon('warn', 16) ?><div><?= e($formError) ?></div></div>
    <?php endif; ?>

    <form method="post" action="setup.php" class="stack" novalidate>
        <?= csrf_field() ?>

        <div class="field">
            <label for="su-name">Nama pemilik <span class="text-danger">*</span></label>
            <input class="input" type="text" id="su-name" name="name" required
                   value="<?= e($form['name']) ?>" autocomplete="name">
        </div>

        <div class="field">
            <label for="su-email">Email <span class="text-danger">*</span></label>
            <input class="input" type="email" id="su-email" name="email" required
                   value="<?= e($form['email']) ?>" autocomplete="username">
        </div>

        <div class="field">
            <label for="su-pass">Kata sandi <span class="text-danger">*</span></label>
            <input class="input" type="password" id="su-pass" name="password" required
                   autocomplete="new-password" minlength="10">
            <span class="hint">Minimal 10 karakter, mengandung huruf dan angka.</span>
        </div>

        <div class="field">
            <label for="su-pass2">Ulangi kata sandi <span class="text-danger">*</span></label>
            <input class="input" type="password" id="su-pass2" name="password_confirm" required
                   autocomplete="new-password" minlength="10">
        </div>

        <button class="btn btn--primary btn--block" type="submit">
            <?= icon('check', 16) ?> Buat akun &amp; masuk
        </button>
    </form>
</div>
<?php
layout_auth_end();

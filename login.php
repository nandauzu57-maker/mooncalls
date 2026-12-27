<?php
/**
 * Halaman masuk.
 */
declare(strict_types=1);

require_once __DIR__ . '/lib/bootstrap.php';

if (!has_any_user()) {
    redirect('setup.php');
}

if (is_logged_in()) {
    redirect_to('dashboard');
}

$email = '';
$error = '';

if (is_post()) {
    csrf_guard();
    $email    = mb_strtolower((string) input('email', ''));
    $password = (string) input_raw('password', '');

    $result = attempt_login($email, $password);
    if ($result['ok']) {
        $intended = (string) ($_SESSION['intended'] ?? '');
        unset($_SESSION['intended']);
        if ($intended !== '' && str_starts_with($intended, '/') && !str_contains($intended, '//')) {
            redirect($intended);
        }
        redirect_to('dashboard');
    }
    $error = (string) ($result['error'] ?? 'Gagal masuk.');
}

$expired = (string) ($_GET['expired'] ?? '') === '1';

layout_auth_start('Masuk');
?>
<div class="auth-card">
    <div class="auth-card__head"><?= icon('lock', 22) ?></div>
    <h1 class="auth-card__title">Masuk ke <?= e(APP_NAME) ?></h1>
    <p class="auth-card__sub"><?= e(APP_TAGLINE) ?></p>

    <?php if ($expired && $error === ''): ?>
        <div class="alert alert--warning">
            <?= icon('clock', 16) ?>
            <div>Sesi Anda berakhir karena tidak ada aktivitas. Silakan masuk kembali.</div>
        </div>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
        <div class="alert alert--danger"><?= icon('warn', 16) ?><div><?= e($error) ?></div></div>
    <?php endif; ?>

    <form method="post" action="login.php" class="stack" novalidate>
        <?= csrf_field() ?>

        <div class="field">
            <label for="login-email">Email</label>
            <input class="input" type="email" id="login-email" name="email" required
                   value="<?= e($email) ?>" autocomplete="username" autofocus>
        </div>

        <div class="field">
            <label for="login-pass">Kata sandi</label>
            <div class="input-group">
                <input class="input" type="password" id="login-pass" name="password" required
                       autocomplete="current-password">
                <button class="btn btn--ghost btn--sm input-group__btn" type="button" data-toggle-password="login-pass">
                    Lihat
                </button>
            </div>
        </div>

        <button class="btn btn--primary btn--block" type="submit"><?= icon('check', 16) ?> Masuk</button>
    </form>

    <p class="auth-foot">Belum ada akun? Hubungi pemilik untuk dibuatkan akun.</p>
</div>
<?php
layout_auth_end();

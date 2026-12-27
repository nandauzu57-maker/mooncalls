<?php
/**
 * Topbar: tombol sidebar (mobile), judul halaman, dan menu pengguna.
 * Variabel: $pageTitle, $pageSubtitle, $user, $company
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

$initial = strtoupper(mb_substr((string) ($user['name'] ?? '?'), 0, 1));
?>
<div class="topbar">
    <button class="icon-btn topbar__menu" type="button" data-sidebar-toggle aria-label="Buka menu">
        <?= icon('menu', 19) ?>
    </button>

    <div class="topbar__titles">
        <span class="topbar__title"><?= e((string) ($pageTitle ?? 'Dashboard')) ?></span>
        <?php if (!empty($pageSubtitle)): ?>
            <span class="topbar__sub"><?= e((string) $pageSubtitle) ?></span>
        <?php endif; ?>
    </div>

    <div class="topbar__spacer"></div>

    <div class="menu">
        <button class="menu__trigger" type="button" data-menu-toggle aria-haspopup="true" aria-expanded="false">
            <span class="avatar"><?= e($initial) ?></span>
            <span class="menu__trigger-name"><?= e((string) ($user['name'] ?? '—')) ?></span>
        </button>
        <div class="menu__panel">
            <div class="menu__head">
                <span class="menu__head-name"><?= e((string) ($user['name'] ?? '—')) ?></span>
                <span class="menu__head-role"><?= e((string) ($user['role_name'] ?? '—')) ?></span>
                <?php if (!empty($user['company_name'])): ?>
                    <span class="menu__head-mail"><?= e((string) $user['company_name']) ?></span>
                <?php endif; ?>
            </div>
            <div class="menu__sep"></div>
            <a class="menu__item" href="<?= e(url('settings.account')) ?>">
                <?= icon('user', 15) ?> Akun Saya
            </a>
            <form method="post" action="logout.php" class="side-logout-form">
                <?= csrf_field() ?>
                <button class="menu__item menu__item--danger" type="submit"
                        data-confirm="Keluar dari aplikasi?">
                    <?= icon('logout', 15) ?> Keluar
                </button>
            </form>
        </div>
    </div>
</div>

<main class="content">

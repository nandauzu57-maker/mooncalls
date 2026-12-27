<?php
/**
 * Sidebar: 8 bagian navigasi final.
 * Variabel: $route, $user
 *
 * - Modul yang belum dibangun tetap tampil (dengan penanda tahap) agar struktur
 *   navigasi lengkap, dan halamannya adalah halaman "belum aktif".
 * - Item tanpa route ("Segera Hadir") hanya berupa teks + label.
 * - Grup yang memuat halaman aktif selalu terbuka.
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

$activeRoute = (string) ($route ?? 'dashboard');

/** Apakah sebuah grup memuat route aktif? */
$groupHasActive = static function (array $group) use ($activeRoute): bool {
    if (!empty($group['single'])) {
        return ($group['route'] ?? '') === $activeRoute;
    }
    foreach ($group['items'] ?? [] as $item) {
        if (($item['route'] ?? '') === $activeRoute) {
            return true;
        }
    }

    return false;
};

$navItems = app_nav();
?>
<aside class="sidebar" data-sidebar>
    <div class="sidebar__brand">
        <span class="brand-mark">
            <span class="brand-mark__logo"><?= icon('moon', 19) ?></span>
            <span class="brand-mark__text">
                <span class="brand-mark__name"><?= e(APP_NAME) ?></span>
                <span class="brand-mark__sub">NEXT</span>
            </span>
        </span>
    </div>

    <nav class="sidebar__nav" aria-label="Navigasi utama">
        <?php foreach ($navItems as $group): ?>
            <?php if (!empty($group['single'])): ?>
                <?php $isActive = ($group['route'] ?? '') === $activeRoute; ?>
                <a class="nav-link nav-link--single <?= $isActive ? 'is-active' : '' ?>"
                   href="<?= e(url((string) $group['route'])) ?>">
                    <span class="nav-link__icon"><?= icon((string) $group['icon'], 17) ?></span>
                    <span><?= e($group['label']) ?></span>
                </a>
                <?php continue; ?>
            <?php endif; ?>

            <?php
            $hasActive = $groupHasActive($group);
            $isSoon    = ($group['key'] ?? '') === 'soon';

            // Sembunyikan grup yang seluruh itemnya tidak boleh dilihat role ini
            // (kecuali "Segera Hadir" yang memang daftar statis).
            $visibleItems = [];
            foreach ($group['items'] ?? [] as $item) {
                $r = (string) ($item['route'] ?? '');
                if ($r === '' || can($r, 'VIEW')) {
                    $visibleItems[] = $item;
                }
            }
            if (!$visibleItems) {
                continue;
            }
            ?>
            <div class="nav-group <?= $hasActive ? 'is-active' : '' ?>" data-nav-group data-nav-key="<?= e((string) ($group['key'] ?? '')) ?>">
                <button class="nav-group__toggle" type="button" data-nav-toggle
                        aria-expanded="<?= $hasActive ? 'true' : 'false' ?>">
                    <span class="nav-group__icon"><?= icon((string) $group['icon'], 17) ?></span>
                    <span class="nav-group__text"><?= e($group['label']) ?></span>
                    <span class="nav-group__chevron"><?= icon('chevron', 14) ?></span>
                </button>
                <div class="nav-group__items">
                    <?php foreach ($visibleItems as $item): ?>
                        <?php
                        $itemRoute = (string) ($item['route'] ?? '');
                        if ($itemRoute === '') {
                            // "Segera Hadir": daftar saja, tanpa route & tanpa data.
                            ?>
                            <span class="nav-link nav-link--soon">
                                <span class="nav-link__dot"></span>
                                <span><?= e($item['label']) ?></span>
                                <span class="nav-link__flag">Segera</span>
                            </span>
                            <?php
                            continue;
                        }
                        if (!can($itemRoute, 'VIEW')) {
                            continue;   // sembunyikan menu tanpa izin
                        }
                        $module = module_definition($itemRoute);
                        $isActive = $itemRoute === $activeRoute;
                        ?>
                        <a class="nav-link <?= $isActive ? 'is-active' : '' ?>"
                           href="<?= e(url($itemRoute)) ?>">
                            <span class="nav-link__dot"></span>
                            <span><?= e($item['label']) ?></span>
                            <?php if ($module && empty($module['ready']) && ($module['stage'] ?? 'S1') !== 'S1'): ?>
                                <span class="nav-link__stage"><?= e((string) $module['stage']) ?></span>
                            <?php endif; ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </nav>

    <div class="sidebar__foot">
        <span class="sidebar__foot-text">S13 · Lengkap &amp; teruji</span>
    </div>
</aside>

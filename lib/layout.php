<?php
/**
 * Layout renderer: auth shell & app shell (sidebar + topbar + content).
 * Komponen minimalis: kartu statistik, badge, metrik, filter, paginasi, empty state.
 */
declare(strict_types=1);

function layout_app_start(string $title, string $subtitle = ''): void
{
    $user    = current_user();
    $company = default_company();
    $route   = (string) ($_GET['r'] ?? 'dashboard');
    $flashes = take_flashes();

    $pageTitle    = $title;
    $pageSubtitle = $subtitle;

    require APP_ROOT . '/views/partials/app_head.php';
    require APP_ROOT . '/views/partials/sidebar.php';

    // Sidebar dan konten adalah dua anak dari .shell (flex). Konten dibungkus
    // .shell-main agar topbar + isi halaman memakai lebar penuh sisa sidebar.
    echo '<div class="shell-main">';

    require APP_ROOT . '/views/partials/topbar.php';
    require APP_ROOT . '/views/partials/flashes.php';
}

function layout_app_end(): void
{
    echo '</main></div></div>';
    echo '<div class="scrim" data-sidebar-close></div>';
    echo '<script src="assets/js/app.js?v=' . (int) @filemtime(APP_ROOT . '/assets/js/app.js') . '" defer></script>';
    echo '</body></html>';
}

function layout_auth_start(string $title): void
{
    $pageTitle = $title;
    require APP_ROOT . '/views/partials/auth_head.php';
}

function layout_auth_end(): void
{
    echo '</main></div>';
    echo '<script src="assets/js/app.js?v=' . (int) @filemtime(APP_ROOT . '/assets/js/app.js') . '" defer></script>';
    echo '</body></html>';
}

/** Kartu statistik ringkas. */
function stat_card(string $label, string $value, string $hint = '', string $tone = '', string $iconName = ''): void
{
    $toneClass = $tone !== '' ? ' stat-card--' . $tone : '';
    echo '<div class="stat-card' . e($toneClass) . '">';
    if ($iconName !== '') {
        echo '<span class="stat-card__icon">' . icon($iconName, 16) . '</span>';
    }
    echo '<span class="stat-card__label">' . e($label) . '</span>';
    echo '<span class="stat-card__value">' . e($value) . '</span>';
    if ($hint !== '') {
        echo '<span class="stat-card__hint">' . e($hint) . '</span>';
    }
    echo '</div>';
}

/** Badge status. */
function badge(string $text, string $tone = 'muted'): string
{
    return '<span class="badge badge--' . e($tone) . '">' . e($text) . '</span>';
}

/** Baris metrik padat (label + nilai + keterangan). */
function metric(string $label, string $value, string $hint = '', string $tone = ''): void
{
    $toneClass = $tone !== '' ? ' metric--' . $tone : '';
    echo '<div class="metric' . e($toneClass) . '">';
    echo '<span class="metric__label">' . e($label) . '</span>';
    echo '<span class="metric__value">' . e($value) . '</span>';
    if ($hint !== '') {
        echo '<span class="metric__hint">' . e($hint) . '</span>';
    }
    echo '</div>';
}

/** Panduan singkat satu baris (presentasi, bukan data). */
function guide_bar(array $items, string $iconName = 'info'): void
{
    if (!$items) {
        return;
    }
    echo '<div class="guide">';
    foreach ($items as $item) {
        echo '<span class="guide__item">' . icon($iconName, 14) . '<span>' . $item . '</span></span>';
    }
    echo '</div>';
}

/**
 * Form "Hapus" yang ramah Sampah Data.
 *
 * Tombol Hapus membuka panel kecil berisi alasan (opsional) + tombol konfirmasi.
 * Tanpa JavaScript (details/summary), dan seluruh data diproses server.
 *
 * @param array<string,string|int> $hidden field tersembunyi (action, id, dll.)
 */
function trash_delete_form(
    string $route,
    array $params,
    array $hidden,
    string $confirm,
    string $label = 'Hapus',
    string $description = 'Data dipindahkan ke Sampah Data dan masih bisa dipulihkan selama '
        . TRASH_RETENTION_DAYS . ' hari.',
    string $variant = 'ghost'
): void {
    ?>
    <form method="post" action="<?= e(url($route, $params)) ?>" class="inline-form">
        <?= csrf_field() ?>
        <?php foreach ($hidden as $name => $value): ?>
            <input type="hidden" name="<?= e((string) $name) ?>" value="<?= e((string) $value) ?>">
        <?php endforeach; ?>
        <details class="inline-details trash-delete">
            <summary class="<?= e($variant === 'link' ? 'btn btn--link btn--sm' : 'btn btn--ghost btn--sm') ?>">
                <?= e($label) ?>
            </summary>
            <div class="trash-delete__box">
                <label class="small" for="trash-reason-<?= e((string) reset($hidden)) ?>">
                    Alasan penghapusan <span class="muted">(opsional)</span>
                </label>
                <input class="input" type="text" name="delete_reason" maxlength="300"
                       id="trash-reason-<?= e((string) reset($hidden)) ?>"
                       placeholder="mis. salah input, duplikat">
                <p class="small muted"><?= e($description) ?></p>
                <button class="btn btn--danger btn--sm" type="submit" data-confirm="<?= e($confirm) ?>">
                    Pindahkan ke Sampah Data
                </button>
            </div>
        </details>
    </form>
    <?php
}

/** Form filter (GET) untuk halaman daftar. */
function render_filters(string $route, array $fields, array $values, array $extra = []): void
{
    $active = false;
    foreach ($fields as $field) {
        if ((string) ($values[$field['key']] ?? '') !== '') {
            $active = true;
        }
    }
    ?>
    <form method="get" action="index.php" class="filter-bar">
        <input type="hidden" name="r" value="<?= e($route) ?>">
        <?php foreach ($extra as $key => $value): ?>
            <input type="hidden" name="<?= e((string) $key) ?>" value="<?= e((string) $value) ?>">
        <?php endforeach; ?>

        <?php foreach ($fields as $field): ?>
            <?php $key = $field['key']; $type = $field['type'] ?? 'text'; ?>
            <div class="field">
                <label for="f-<?= e($key) ?>"><?= e($field['label']) ?></label>
                <?php if ($type === 'select'): ?>
                    <select class="select" id="f-<?= e($key) ?>" name="<?= e($key) ?>">
                        <option value=""><?= e($field['empty'] ?? 'Semua') ?></option>
                        <?php foreach ($field['options'] as $value => $label): ?>
                            <option value="<?= e((string) $value) ?>"
                                <?= (string) ($values[$key] ?? '') === (string) $value ? 'selected' : '' ?>>
                                <?= e($label) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                <?php else: ?>
                    <input class="input" type="<?= $type === 'date' ? 'date' : 'text' ?>" id="f-<?= e($key) ?>"
                           name="<?= e($key) ?>" value="<?= e((string) ($values[$key] ?? '')) ?>"
                           placeholder="<?= e($field['placeholder'] ?? '') ?>">
                <?php endif; ?>
            </div>
        <?php endforeach; ?>

        <button class="btn btn--ghost" type="submit"><?= icon('search', 15) ?> Terapkan</button>
        <?php if ($active): ?>
            <a class="btn btn--link" href="<?= e(url($route, $extra)) ?>">Reset</a>
        <?php endif; ?>
    </form>
    <?php
}

/** Paginasi untuk halaman daftar. */
function render_pagination(string $route, int $page, int $pages, int $total, array $params = []): void
{
    if ($pages <= 1) {
        return;
    }
    $params = array_filter($params, fn($value) => $value !== '' && $value !== null);
    $start  = max(1, min($page - 2, $pages - 4));
    $end    = min($pages, $start + 4);
    ?>
    <div class="pagination">
        <span class="pagination__info">Halaman <?= $page ?> dari <?= $pages ?> · <?= $total ?> baris</span>
        <?php if ($page > 1): ?>
            <a class="page-link" href="<?= e(url($route, $params + ['page' => $page - 1])) ?>">‹</a>
        <?php endif; ?>
        <?php for ($p = $start; $p <= $end; $p++): ?>
            <a class="page-link <?= $p === $page ? 'is-active' : '' ?>"
               href="<?= e(url($route, $params + ['page' => $p])) ?>"><?= $p ?></a>
        <?php endfor; ?>
        <?php if ($page < $pages): ?>
            <a class="page-link" href="<?= e(url($route, $params + ['page' => $page + 1])) ?>">›</a>
        <?php endif; ?>
    </div>
    <?php
}

/** Baris kosong pada tabel. */
function render_empty_row(int $colspan, string $title, string $text = ''): void
{
    ?>
    <tr><td colspan="<?= $colspan ?>">
        <div class="empty">
            <div class="empty__title"><?= e($title) ?></div>
            <?php if ($text !== ''): ?><div><?= e($text) ?></div><?php endif; ?>
        </div>
    </td></tr>
    <?php
}

/**
 * Halaman "belum aktif" untuk modul yang dijadwalkan pada tahap berikutnya.
 * Tidak menampilkan data palsu — hanya status pembangunan.
 */
function render_placeholder_page(array $module): void
{
    $stage = (string) ($module['stage'] ?? 'S2');
    ?>
    <div class="panel panel--placeholder">
        <div class="placeholder__icon"><?= icon('clock', 22) ?></div>
        <div class="placeholder__body">
            <h2 class="placeholder__title"><?= e($module['label']) ?></h2>
            <p class="placeholder__text">
                Modul ini belum dibangun. Sesuai rancangan MOONCALLS NEXT, modul ini
                masuk pada tahap <strong><?= e($stage) ?></strong> dan baru dapat dipakai
                setelah tahap tersebut disetujui.
            </p>
            <div class="placeholder__meta">
                <div class="meta-row">
                    <span class="meta-row__key">Route</span>
                    <span class="meta-row__val"><code><?= e($module['code']) ?></code></span>
                </div>
                <div class="meta-row">
                    <span class="meta-row__key">Grup menu</span>
                    <span class="meta-row__val"><?= e($module['group']) ?></span>
                </div>
                <div class="meta-row">
                    <span class="meta-row__key">Tahap</span>
                    <span class="meta-row__val"><?= badge($stage, 'info') ?></span>
                </div>
            </div>
            <p class="placeholder__note">
                Tidak ada data yang ditampilkan di sini agar tidak ada angka yang terlihat
                selesai padahal belum dihitung.
            </p>
        </div>
    </div>
    <?php
}

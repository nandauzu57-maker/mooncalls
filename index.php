<?php
/**
 * Front controller MOONCALLS NEXT.
 * Route = kode modul (?r=settings.users). Semua akses melewati pemeriksaan permission.
 */
declare(strict_types=1);

require_once __DIR__ . '/lib/bootstrap.php';

// Belum ada user sama sekali → arahkan ke pembuatan OWNER pertama.
if (!has_any_user()) {
    redirect('setup.php');
}

require_login();

$route = (string) ($_GET['r'] ?? 'dashboard');
$route = $route === '' ? 'dashboard' : $route;

if (!route_exists($route)) {
    render_message_page('Halaman tidak ditemukan',
        'Route "' . $route . '" tidak terdaftar pada struktur MOONCALLS NEXT.', 404);
}

$module = module_definition($route);

// Otorisasi level halaman (aksi lain diperiksa di masing-masing halaman).
require_permission($route, 'VIEW');

$pageFile = APP_ROOT . '/pages/' . str_replace('.', '/', $route) . '.php';

if (is_file($pageFile)) {
    require $pageFile;
    exit;
}

// Modul terdaftar tetapi belum dibangun pada tahap ini.
$pageTitle    = $module['label'];
$pageSubtitle = $module['group'];
layout_app_start($pageTitle, $pageSubtitle);
?>
<div class="page-intro">
    <span class="section-label"><?= e($module['group']) ?></span>
    <h1><?= e($module['label']) ?></h1>
    <p>Modul ini sudah terdaftar pada struktur aplikasi dan hak akses, tetapi fiturnya
        dibangun pada tahap berikutnya.</p>
</div>
<?php
render_placeholder_page($module);
layout_app_end();

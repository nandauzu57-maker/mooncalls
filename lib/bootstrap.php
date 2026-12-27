<?php
/**
 * Bootstrap MOONCALLS NEXT — satu pintu masuk untuk semua halaman.
 * Urutan include penting: helpers & registry dipakai oleh schema.
 */
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/registry.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/products.php';
require_once __DIR__ . '/spreadsheet.php';
require_once __DIR__ . '/master_import.php';
require_once __DIR__ . '/production.php';
require_once __DIR__ . '/stock.php';
require_once __DIR__ . '/transfer.php';
require_once __DIR__ . '/hpp.php';
require_once __DIR__ . '/sales.php';
require_once __DIR__ . '/returns.php';
require_once __DIR__ . '/finance.php';
require_once __DIR__ . '/expenses.php';
require_once __DIR__ . '/bank_statements.php';
require_once __DIR__ . '/marketplace.php';
require_once __DIR__ . '/marketplace_formats.php';
require_once __DIR__ . '/marketplace_finance.php';
require_once __DIR__ . '/marketplace_api.php';
require_once __DIR__ . '/marketplace_repair.php';
require_once __DIR__ . '/ads.php';
require_once __DIR__ . '/reports.php';
require_once __DIR__ . '/onboarding.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/trash.php';
require_once __DIR__ . '/layout.php';

// Error: selalu dicatat, tidak pernah ditampilkan ke UI.
// Untuk debugging lokal: buat file next-data/.debug
error_reporting(E_ALL);
ini_set('log_errors', '1');
ini_set('display_errors', is_file(debug_flag_file()) ? '1' : '0');

set_exception_handler(function (Throwable $e): void {
    error_log('[MOONCALLS NEXT] unhandled: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    render_error_page();
});

register_shutdown_function(function (): void {
    $error = error_get_last();
    if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        error_log('[MOONCALLS NEXT] fatal: ' . $error['message'] . ' @ ' . $error['file'] . ':' . $error['line']);
        render_error_page();
    }
});

send_security_headers();
auth_start_session();

if (is_logged_in() && !auth_enforce_timeouts()) {
    $expiredUser = current_user();
    if ($expiredUser) {
        audit_log('SESSION_EXPIRED', 'auth', (string) $expiredUser['id'],
            'Sesi berakhir (idle > ' . (int) (SESSION_IDLE_TIMEOUT / 60) . ' menit atau umur sesi > '
            . (int) (SESSION_ABSOLUTE_TIMEOUT / 3600) . ' jam)');
    }
    $_SESSION = [];
    redirect('login.php?expired=1');
}

try {
    ensure_schema();
} catch (Throwable $e) {
    error_log('[MOONCALLS NEXT] schema error: ' . $e->getMessage());
    render_message_page(
        'Database belum siap',
        'Aplikasi gagal menyiapkan database. Pastikan folder data dapat ditulis, lalu muat ulang halaman.',
        500
    );
}

// Jaring pengaman penghapusan otomatis (paling sering sekali sejam, sangat ringan).
// Penjadwal eksternal (tasks/purge.php) tetap jalur utama bila tersedia.
if (PHP_SAPI !== 'cli') {
    trash_auto_sweep();
    // Sinkronisasi API marketplace (hanya bila ada koneksi AKTIF; paling sering 15 menit).
    if (function_exists('mpapi_auto_sweep')) {
        mpapi_auto_sweep();
    }
}

if (data_dir_is_public()) {
    error_log('[MOONCALLS NEXT] PERINGATAN: folder data berada di dalam folder aplikasi (' . data_dir() . ').');
}

/** Halaman error generik (tanpa detail internal). */
function render_error_page(): void
{
    if (!headers_sent()) {
        http_response_code(500);
    }
    render_message_page(
        'Terjadi kesalahan',
        'Permintaan Anda gagal diproses. Silakan coba lagi; bila terus berulang, hubungi pemilik aplikasi.',
        500
    );
}

/** Halaman pesan sederhana (memakai shell aplikasi bila sudah login). */
function render_message_page(string $title, string $message, int $code = 200): never
{
    if (!headers_sent()) {
        http_response_code($code);
    }

    $user    = function_exists('is_logged_in') && is_logged_in() ? current_user() : null;
    $safeTtl = e($title);

    if ($user) {
        layout_app_start($title, '');
        echo '<div class="panel message-card"><div class="message-card__icon">' . icon('info', 22) . '</div>'
            . '<h2>' . $safeTtl . '</h2><p>' . e($message) . '</p>'
            . '<a class="btn btn--primary" href="' . e(url('dashboard')) . '">Kembali ke Dashboard</a></div>';
        layout_app_end();
    } else {
        layout_auth_start($title);
        echo '<div class="auth-card"><div class="auth-card__head">' . icon('shield', 22) . '</div>'
            . '<h1 class="auth-card__title">' . $safeTtl . '</h1>'
            . '<p class="auth-card__sub">' . e($message) . '</p>'
            . '<a class="btn btn--primary btn--block" href="login.php">Ke halaman masuk</a></div>';
        layout_auth_end();
    }
    exit;
}

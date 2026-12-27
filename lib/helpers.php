<?php
/**
 * Helper umum: waktu, escape, URL, input, flash, CSRF, format, ikon.
 * Tidak ada ketergantungan pada aplikasi lama.
 */
declare(strict_types=1);

function now(): string
{
    return date('Y-m-d H:i:s');
}

function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** URL internal — SELALU relatif (aplikasi di-serve pada subpath). */
function url(string $route = 'dashboard', array $params = []): string
{
    $query = ['r' => $route];
    foreach ($params as $key => $value) {
        if ($value === null || $value === '') {
            continue;
        }
        $query[$key] = (string) $value;
    }

    return 'index.php?' . http_build_query($query);
}

function url_asset(string $path): string
{
    return 'assets/' . ltrim($path, '/');
}

function send_security_headers(): void
{
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('X-Frame-Options: SAMEORIGIN');
}

function redirect(string $location): never
{
    header('Location: ' . $location);
    exit;
}

function redirect_to(string $route = 'dashboard', array $params = []): never
{
    redirect(url($route, $params));
}

// --- Input ---------------------------------------------------------------

function input(string $key, ?string $default = null): ?string
{
    $value = $_POST[$key] ?? $_GET[$key] ?? null;
    if (is_array($value)) {
        return $default;   // array tidak pernah dikembalikan sebagai teks
    }

    return $value === null ? $default : trim((string) $value);
}

function input_raw(string $key, ?string $default = null): ?string
{
    $value = $_POST[$key] ?? $_GET[$key] ?? null;
    if (is_array($value)) {
        return $default;
    }

    return $value === null ? $default : (string) $value;
}

function input_int(string $key, int $default = 0): int
{
    $value = input($key);
    if ($value === null || $value === '') {
        return $default;
    }
    $digits = preg_replace('/[^0-9\-]/', '', $value) ?? '';

    return $digits === '' ? $default : (int) $digits;
}

/** Filter query-string: nilai harus ada di daftar yang diizinkan. */
function filter_value(string $key, array $allowed = []): string
{
    $value = trim((string) ($_GET[$key] ?? ''));
    if ($value === '') {
        return '';
    }
    if ($allowed && !in_array($value, $allowed, true)) {
        return '';
    }

    return $value;
}

function is_post(): bool
{
    return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';
}

// --- Flash & old input ---------------------------------------------------

function flash(string $type, string $message): void
{
    $_SESSION['flashes'][] = ['type' => $type, 'message' => $message];
}

function take_flashes(): array
{
    $list = $_SESSION['flashes'] ?? [];
    unset($_SESSION['flashes']);

    return is_array($list) ? $list : [];
}

function remember_input(array $values): void
{
    $_SESSION['old_input'] = $values;
}

function old(string $key, string $default = ''): string
{
    $value = $_SESSION['old_input'][$key] ?? $default;

    return is_scalar($value) ? (string) $value : $default;
}

function clear_old_input(): void
{
    unset($_SESSION['old_input']);
}

// --- CSRF ----------------------------------------------------------------

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return (string) $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

function csrf_valid(?string $token): bool
{
    $expected = (string) ($_SESSION['csrf_token'] ?? '');

    return $expected !== '' && is_string($token) && hash_equals($expected, $token);
}

/** Hentikan request bila token CSRF tidak sah (HTTP 419). */
function csrf_guard(): void
{
    if (!csrf_valid(input('_csrf'))) {
        http_response_code(419);
        render_message_page(
            'Sesi formulir kedaluwarsa',
            'Halaman sudah terlalu lama dibuka. Muat ulang halaman lalu coba lagi.',
            419
        );
    }
}

// --- Format --------------------------------------------------------------

function fmt_date(?string $value, string $fallback = '—'): string
{
    if ($value === null || $value === '') {
        return $fallback;
    }
    $ts = strtotime($value);

    return $ts ? date('d M Y', $ts) : $fallback;
}

function fmt_datetime(?string $value, string $fallback = '—'): string
{
    if ($value === null || $value === '') {
        return $fallback;
    }
    $ts = strtotime($value);

    return $ts ? date('d M Y · H:i', $ts) : $fallback;
}

function fmt_relative(?string $value): string
{
    if ($value === null || $value === '') {
        return '—';
    }
    $ts = strtotime($value);
    if (!$ts) {
        return '—';
    }
    $diff = time() - $ts;
    if ($diff < 60) {
        return 'baru saja';
    }
    if ($diff < 3600) {
        return floor($diff / 60) . ' menit lalu';
    }
    if ($diff < 86400) {
        return floor($diff / 3600) . ' jam lalu';
    }
    if ($diff < 604800) {
        return floor($diff / 86400) . ' hari lalu';
    }

    return fmt_date($value);
}

/** Uang disimpan sebagai INTEGER minor unit (sen). */
function fmt_minor(?int $minor, string $fallback = '—'): string
{
    if ($minor === null) {
        return $fallback;
    }

    return 'Rp ' . number_format($minor / 100, 0, ',', '.');
}

function fmt_number(?float $value, int $decimals = 0, string $fallback = '—'): string
{
    if ($value === null) {
        return $fallback;
    }

    return number_format($value, $decimals, ',', '.');
}

function fmt_percent(?float $ratio, int $decimals = 1, string $fallback = '—'): string
{
    if ($ratio === null) {
        return $fallback;
    }

    return number_format($ratio * 100, $decimals, ',', '.') . '%';
}

// --- Paginasi ------------------------------------------------------------

function current_page(): int
{
    $page = (int) ($_GET['page'] ?? 1);

    return $page > 0 ? $page : 1;
}

/** @return array{page:int,pages:int,offset:int,perPage:int,total:int} */
function paginate(int $total, int $perPage = 25): array
{
    $perPage = max(1, min($perPage, 200));
    $pages   = max(1, (int) ceil($total / $perPage));
    $page    = min(current_page(), $pages);

    return [
        'page'    => $page,
        'pages'   => $pages,
        'offset'  => ($page - 1) * $perPage,
        'perPage' => $perPage,
        'total'   => $total,
    ];
}

// --- Ikon (SVG inline, tanpa dependensi) --------------------------------

function icon(string $name, int $size = 18, string $class = ''): string
{
    $paths = [
        'grid'    => '<rect x="3" y="3" width="7.5" height="7.5" rx="1.6"/><rect x="13.5" y="3" width="7.5" height="7.5" rx="1.6"/><rect x="3" y="13.5" width="7.5" height="7.5" rx="1.6"/><rect x="13.5" y="13.5" width="7.5" height="7.5" rx="1.6"/>',
        'box'     => '<path d="M21 8.5 12 3 3 8.5v7L12 21l9-5.5v-7z"/><path d="M3 8.5 12 14l9-5.5"/><path d="M12 14v7"/>',
        'cart'    => '<circle cx="9" cy="20" r="1.4"/><circle cx="18" cy="20" r="1.4"/><path d="M2 3h2.2l2.5 12.2A2 2 0 0 0 8.7 17h9.6a2 2 0 0 0 2-1.6L22 7H5"/>',
        'wallet'  => '<rect x="3" y="5" width="18" height="15" rx="2.5"/><path d="M3 10h18"/><circle cx="17" cy="15" r="1.2"/>',
        'chart'   => '<path d="M4 20V4"/><path d="M4 20h16"/><rect x="7.5" y="12" width="3" height="5"/><rect x="13" y="8" width="3" height="9"/>',
        'gear'    => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.9l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-2.9 1.2v.2a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-2.9-1.2l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1A1.7 1.7 0 0 0 3 15H2.9a2 2 0 1 1 0-4H3a1.7 1.7 0 0 0 1.2-2.9l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1A1.7 1.7 0 0 0 10 4.1V4a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 2.9 1.2l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1A1.7 1.7 0 0 0 21 11h.1a2 2 0 1 1 0 4H21a1.7 1.7 0 0 0-1.6 1z"/>',
        'clock'   => '<circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2"/>',
        'user'    => '<circle cx="12" cy="8" r="3.4"/><path d="M4.5 20c0-3.9 3.4-6.2 7.5-6.2s7.5 2.3 7.5 6.2"/>',
        'logout'  => '<path d="M15 4h3a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2h-3"/><path d="M10 17l-5-5 5-5"/><path d="M5 12h11"/>',
        'lock'    => '<rect x="4" y="10" width="16" height="11" rx="2.5"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/>',
        'check'   => '<path d="M5 12.5l4.5 4.5L19 7"/>',
        'plus'    => '<path d="M12 5v14M5 12h14"/>',
        'search'  => '<circle cx="11" cy="11" r="7"/><path d="M16.5 16.5 21 21"/>',
        'menu'    => '<path d="M4 7h16M4 12h16M4 17h16"/>',
        'close'   => '<path d="M6 6l12 12M18 6L6 18"/>',
        'info'    => '<circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 7.8v.4"/>',
        'warn'    => '<path d="M12 4l8.5 15H3.5L12 4z"/><path d="M12 10v4M12 16.5v.4"/>',
        'shield'  => '<path d="M12 3l7 3v6c0 4.4-3 8.2-7 9-4-.8-7-4.6-7-9V6l7-3z"/><path d="M9.5 12.5l1.8 1.8 3.4-3.6"/>',
        'history' => '<path d="M3.5 12a8.5 8.5 0 1 0 3-6.5"/><path d="M3 4v4h4"/><path d="M12 8v4.5l3 2"/>',
        'chevron' => '<path d="M9 6l6 6-6 6"/>',
        'sun'     => '<circle cx="12" cy="12" r="4"/><path d="M12 2.5v2M12 19.5v2M2.5 12h2M19.5 12h2M5.2 5.2l1.4 1.4M17.4 17.4l1.4 1.4M18.8 5.2l-1.4 1.4M6.6 17.4l-1.4 1.4"/>',
        'moon'    => '<path d="M20 14.2A8.2 8.2 0 0 1 9.8 4a8.5 8.5 0 1 0 10.2 10.2z"/>',
    ];

    $body = $paths[$name] ?? $paths['info'];
    $cls  = $class !== '' ? ' class="' . e($class) . '"' : '';

    return '<svg' . $cls . ' width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none"'
        . ' stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"'
        . ' aria-hidden="true">' . $body . '</svg>';
}

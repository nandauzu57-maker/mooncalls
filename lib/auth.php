<?php
/**
 * Autentikasi & sesi MOONCALLS NEXT.
 *
 * - Sesi memakai cookie sendiri (MOONCALLS_NEXT_SID) dan folder sesi terpisah.
 * - Idle timeout 2 jam, umur absolut 12 jam.
 * - Rate limit login: 5 gagal per email+IP / 15 menit, 50 gagal per IP / 15 menit.
 * - Kata sandi: bcrypt, minimal 10 karakter, wajib huruf + angka.
 */
declare(strict_types=1);

function request_is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    $proto = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));

    return $proto === 'https';
}

function auth_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    if (!is_dir(session_dir())) {
        @mkdir(session_dir(), 0775, true);
    }

    session_name('MOONCALLS_NEXT_SID');
    session_save_path(session_dir());
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => request_is_https(),
    ]);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');

    session_start();
}

function client_ip(): string
{
    $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $forwarded = (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');

    if ($forwarded !== '' && (is_local_address($remote) || $remote === '')) {
        $parts = array_map('trim', explode(',', $forwarded));
        $last  = end($parts);

        return is_string($last) && $last !== '' ? $last : $remote;
    }

    return $remote;
}

function is_local_address(string $ip): bool
{
    return $ip === '::1'
        || str_starts_with($ip, '127.')
        || str_starts_with($ip, '10.')
        || str_starts_with($ip, '192.168.')
        || (bool) preg_match('/^172\.(1[6-9]|2\d|3[01])\./', $ip);
}

function user_agent(): string
{
    return mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
}

/**
 * User aktif saat ini (di-cache per proses). Null bila belum login.
 * $refresh = true dipakai setelah login/logout agar cache tidak basi.
 */
function current_user(bool $refresh = false): ?array
{
    static $cached = false;
    static $user   = null;

    if ($refresh) {
        $cached = false;
        $user   = null;
    }
    if ($cached) {
        return $user;
    }
    $cached = true;

    $id = (int) ($_SESSION['user_id'] ?? 0);
    if ($id <= 0) {
        return $user = null;
    }

    $row = db_one(
        "SELECT u.*, c.name AS company_name, c.code AS company_code
           FROM users u
           LEFT JOIN companies c ON c.id = u.company_id
          WHERE u.id = :id",
        [':id' => $id]
    );

    // Akun yang dinonaktifkan/ditangguhkan langsung kehilangan sesi.
    if (!$row || $row['status'] !== 'ACTIVE') {
        unset($_SESSION['user_id']);
        return $user = null;
    }

    $row['roles']     = user_role_codes((int) $row['id']);
    $row['role']      = $row['roles'][0] ?? null;
    $row['role_name'] = $row['role'] ? (app_roles()[$row['role']]['name'] ?? $row['role']) : '—';

    return $user = $row;
}

function is_logged_in(): bool
{
    return current_user() !== null;
}

/** @return array<int,string> kode role user */
function user_role_codes(int $userId): array
{
    return array_column(
        db_all(
            "SELECT r.code FROM user_roles ur JOIN roles r ON r.id = ur.role_id
              WHERE ur.user_id = :id ORDER BY r.level DESC",
            [':id' => $userId]
        ),
        'code'
    );
}

/** Level role tertinggi user (0 bila tanpa role). */
function user_level(?array $user): int
{
    $level = 0;
    foreach ($user['roles'] ?? [] as $code) {
        $level = max($level, (int) (app_roles()[$code]['level'] ?? 0));
    }

    return $level;
}

function require_login(): void
{
    if (!is_logged_in()) {
        $target = (string) ($_SERVER['REQUEST_URI'] ?? '');
        $_SESSION['intended'] = mb_substr($target, 0, 300);
        redirect('login.php');
    }
}

/** Terapkan idle & absolute timeout. Return false bila sesi harus berakhir. */
function auth_enforce_timeouts(): bool
{
    $last = (int) ($_SESSION['last_activity'] ?? 0);
    $born = (int) ($_SESSION['created_at'] ?? 0);
    $now  = time();

    if ($born > 0 && ($now - $born) > SESSION_ABSOLUTE_TIMEOUT) {
        return false;
    }
    if ($last > 0 && ($now - $last) > SESSION_IDLE_TIMEOUT) {
        return false;
    }

    $_SESSION['last_activity'] = $now;
    if ($born === 0) {
        $_SESSION['created_at'] = $now;
    }

    return true;
}

/** Aturan kata sandi (dipakai setup OWNER, tambah user, ubah sandi). */
function password_problems(string $password, string $email = ''): array
{
    $problems = [];
    if (mb_strlen($password) < 10) {
        $problems[] = 'Kata sandi minimal 10 karakter.';
    }
    if (!preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) {
        $problems[] = 'Kata sandi harus mengandung huruf dan angka.';
    }
    if ($email !== '' && str_contains(mb_strtolower($password), mb_strtolower($email))) {
        $problems[] = 'Kata sandi tidak boleh berisi email.';
    }

    return $problems;
}

// --- Rate limit ----------------------------------------------------------

const LOGIN_MAX_PER_EMAIL = 5;
const LOGIN_MAX_PER_IP    = 50;
const LOGIN_WINDOW        = 900;   // 15 menit

function login_attempts_recent(string $email): int
{
    return (int) db_value(
        "SELECT COUNT(*) FROM login_attempts
          WHERE email = :e AND ip_address = :ip AND created_at >= :since",
        [':e' => mb_strtolower($email), ':ip' => client_ip(),
         ':since' => date('Y-m-d H:i:s', time() - LOGIN_WINDOW)]
    );
}

function login_attempts_ip(): int
{
    return (int) db_value(
        "SELECT COUNT(*) FROM login_attempts WHERE ip_address = :ip AND created_at >= :since",
        [':ip' => client_ip(), ':since' => date('Y-m-d H:i:s', time() - LOGIN_WINDOW)]
    );
}

function login_record_failure(string $email): void
{
    db_exec(
        "INSERT INTO login_attempts (email, ip_address, created_at) VALUES (:e, :ip, :at)",
        [':e' => mb_strtolower(trim($email)), ':ip' => client_ip(), ':at' => now()]
    );
    // Pemangkasan sederhana: simpan 24 jam terakhir.
    db_exec("DELETE FROM login_attempts WHERE created_at < :cut",
        [':cut' => date('Y-m-d H:i:s', time() - 86400)]);
}

function login_clear_failures(string $email): void
{
    db_exec("DELETE FROM login_attempts WHERE email = :e AND ip_address = :ip",
        [':e' => mb_strtolower($email), ':ip' => client_ip()]);
}

/**
 * Proses login. Pesan gagal selalu generik (tidak mengungkap email terdaftar).
 *
 * @return array{ok:bool,error?:string,user?:array}
 */
function attempt_login(string $email, string $password): array
{
    $email = mb_strtolower(trim($email));

    if (login_attempts_recent($email) >= LOGIN_MAX_PER_EMAIL
        || login_attempts_ip() >= LOGIN_MAX_PER_IP) {
        return ['ok' => false, 'error' => 'Terlalu banyak percobaan masuk. Coba lagi dalam 15 menit.'];
    }

    $user = db_one("SELECT * FROM users WHERE email = :e", [':e' => $email]);
    if (!$user || !password_verify($password, (string) $user['password_hash'])) {
        login_record_failure($email);
        audit_log('LOGIN_FAILED', 'auth', null, 'Percobaan masuk gagal untuk ' . $email);

        return ['ok' => false, 'error' => 'Email atau kata sandi tidak sesuai.'];
    }

    if ($user['status'] !== 'ACTIVE') {
        login_record_failure($email);
        audit_log('LOGIN_FAILED', 'auth', (string) $user['id'],
            'Akun ' . $user['status'] . ' mencoba masuk');

        return ['ok' => false, 'error' => 'Akun ini belum aktif. Hubungi pemilik untuk mengaktifkan.'];
    }

    // Rehash bila algoritma berubah.
    if (password_needs_rehash((string) $user['password_hash'], PASSWORD_DEFAULT)) {
        db_exec("UPDATE users SET password_hash = :h, updated_at = :at WHERE id = :id", [
            ':h' => password_hash($password, PASSWORD_DEFAULT), ':at' => now(), ':id' => (int) $user['id'],
        ]);
    }

    login_clear_failures($email);

    if (!headers_sent()) {
        session_regenerate_id(true);
    }
    $_SESSION['user_id']       = (int) $user['id'];
    $_SESSION['created_at']    = time();
    $_SESSION['last_activity'] = time();
    $_SESSION['csrf_token']    = bin2hex(random_bytes(32));

    db_exec("UPDATE users SET last_login_at = :at, last_login_ip = :ip WHERE id = :id", [
        ':at' => now(), ':ip' => client_ip(), ':id' => (int) $user['id'],
    ]);

    // Segarkan cache user agar audit & halaman memakai identitas yang baru login.
    current_user(true);

    audit_log('LOGIN', 'auth', (string) $user['id'], 'Masuk ke aplikasi', (int) $user['id'], (string) $user['name']);

    return ['ok' => true, 'user' => $user];
}

function logout_user(): void
{
    $user = current_user(true);
    if ($user) {
        audit_log('LOGOUT', 'auth', (string) $user['id'], 'Keluar dari aplikasi');
    }
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
        session_regenerate_id(true);
    }
}

// --- Pembuatan user ------------------------------------------------------

/**
 * Buat user + role dalam satu transaksi. Dipakai setup OWNER dan halaman Pengguna.
 *
 * @return array{ok:bool,id?:int,error?:string}
 */
function auth_create_user(array $data, ?int $actorId = null): array
{
    $name  = trim((string) ($data['name'] ?? ''));
    $email = mb_strtolower(trim((string) ($data['email'] ?? '')));
    $pass  = (string) ($data['password'] ?? '');
    $role  = strtoupper(trim((string) ($data['role'] ?? '')));
    $status = strtoupper(trim((string) ($data['status'] ?? 'PENDING')));

    $errors = [];
    if (mb_strlen($name) < 2) {
        $errors[] = 'Nama minimal 2 karakter.';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Format email tidak valid.';
    }
    $errors = array_merge($errors, password_problems($pass, $email));
    if (!array_key_exists($role, app_roles())) {
        $errors[] = 'Role tidak dikenal.';
    }
    if (!array_key_exists($status, user_statuses())) {
        $errors[] = 'Status tidak dikenal.';
    }
    if (!$errors && db_value("SELECT id FROM users WHERE email = :e", [':e' => $email])) {
        $errors[] = 'Email ini sudah terdaftar.';
    }

    if ($errors) {
        return ['ok' => false, 'error' => implode(' ', $errors)];
    }

    $company = default_company();

    try {
        $id = db_transaction(function (PDO $pdo) use ($name, $email, $pass, $role, $status, $company, $actorId): int {
            $now = now();
            $pdo->prepare(
                "INSERT INTO users (company_id, name, email, password_hash, status, created_at, updated_at)
                 VALUES (:company, :name, :email, :hash, :status, :created, :updated)"
            )->execute([
                ':company'  => $company['id'] ?? null,
                ':name'     => $name,
                ':email'    => $email,
                ':hash'     => password_hash($pass, PASSWORD_DEFAULT),
                ':status'   => $status,
                ':created'  => $now,
                ':updated'  => $now,
            ]);
            $newId = (int) $pdo->lastInsertId();

            $pdo->prepare(
                "INSERT OR IGNORE INTO user_roles (user_id, role_id, company_id, assigned_by, created_at)
                 SELECT :user, id, :company, :actor, :at FROM roles WHERE code = :role"
            )->execute([
                ':user' => $newId, ':company' => $company['id'] ?? null,
                ':actor' => $actorId, ':at' => $now, ':role' => $role,
            ]);

            return $newId;
        });
    } catch (PDOException $e) {
        error_log('[MOONCALLS NEXT] create user: ' . $e->getMessage());

        return ['ok' => false, 'error' => 'Pengguna gagal disimpan.'];
    }

    audit_log('USER_CREATED', 'settings.users', (string) $id,
        'Membuat pengguna ' . $name . ' (' . $email . ') dengan role ' . $role . ' · status ' . $status);

    return ['ok' => true, 'id' => $id];
}

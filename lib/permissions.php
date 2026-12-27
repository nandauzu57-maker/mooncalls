<?php
/**
 * Permission & aturan pengelolaan akun.
 *
 * Sumber kebenaran: `role_permissions` (di-seed dari app_roles()) + modul personal.
 * Semua pemeriksaan dilakukan di sisi server; tampilan hanya menyembunyikan bagian
 * yang tidak diizinkan (bukan pengganti pemeriksaan).
 */
declare(strict_types=1);

/** Peta permission efektif untuk seorang user: "module.action" => true. */
function user_permission_map(?array $user = null): array
{
    static $cache = [];

    $user = $user ?? current_user();
    if (!$user) {
        return [];
    }
    $id = (int) ($user['id'] ?? 0);
    if (isset($cache[$id])) {
        return $cache[$id];
    }

    $map = [];

    // Modul personal: selalu dimiliki setiap user yang login.
    foreach (app_modules() as $module) {
        if (!empty($module['personal'])) {
            foreach (personal_module_actions() as $action) {
                $map[$module['code'] . '.' . strtolower($action)] = true;
            }
        }
    }

    $rows = db_all(
        "SELECT p.module, p.action
           FROM user_roles ur
           JOIN role_permissions rp ON rp.role_id = ur.role_id
           JOIN permissions p ON p.id = rp.permission_id
          WHERE ur.user_id = :id",
        [':id' => $id]
    );

    foreach ($rows as $row) {
        $map[$row['module'] . '.' . strtolower((string) $row['action'])] = true;
    }

    return $cache[$id] = $map;
}

/** Apakah user boleh melakukan $action pada $module? */
function can(string $module, string $action = 'VIEW', ?array $user = null): bool
{
    $user = $user ?? current_user();
    if (!$user) {
        return false;
    }
    if (module_is_personal($module)) {
        return in_array(strtoupper($action), personal_module_actions(), true);
    }

    $map = user_permission_map($user);

    return isset($map[$module . '.' . strtolower($action)]);
}

/** Hentikan request dengan 403 bila user tidak berhak. */
function require_permission(string $module, string $action = 'VIEW'): void
{
    if (can($module, $action)) {
        return;
    }

    audit_log('ACCESS_DENIED', $module, null, 'Akses ditolak untuk action ' . strtoupper($action));
    http_response_code(403);
    render_message_page(
        'Akses ditolak',
        'Role Anda tidak memiliki izin ' . strtoupper($action) . ' pada modul ini. '
        . 'Minta pemilik menyesuaikan role Anda di Data & Pengaturan → Role & Hak Akses.',
        403
    );
}

/** Role pertama user (untuk tampilan). */
function primary_role(?array $user = null): ?string
{
    $user = $user ?? current_user();
    if (!$user) {
        return null;
    }

    return $user['roles'][0] ?? null;
}

/**
 * Boleh mengelola user lain?
 * Aturan: hanya akun dengan level role STRICTLY LEBIH RENDAH dari level pengelola.
 * OWNER (level 100) boleh mengelola siapa pun kecuali dirinya sendiri.
 */
function can_manage_user(array $actor, array $target): bool
{
    if ((int) $actor['id'] === (int) $target['id']) {
        return false;
    }
    $actorLevel  = user_level($actor);
    $targetLevel = user_level($target);

    if ($actorLevel >= 100) {
        return true;
    }

    return $targetLevel > 0 && $targetLevel < $actorLevel;
}

/** Boleh menetapkan role tertentu? Level role tidak boleh melebihi level pengelola. */
function can_assign_role(array $actor, string $roleCode): bool
{
    $level = (int) (app_roles()[$roleCode]['level'] ?? 999);

    return $level <= user_level($actor);
}

/** Jumlah OWNER aktif (untuk mencegah penghapusan owner terakhir). */
function active_owner_count(int $exceptUserId = 0): int
{
    return (int) db_value(
        "SELECT COUNT(DISTINCT u.id)
           FROM users u
           JOIN user_roles ur ON ur.user_id = u.id
           JOIN roles r ON r.id = ur.role_id
          WHERE r.code = 'OWNER' AND u.status = 'ACTIVE' AND u.id <> :except",
        [':except' => $exceptUserId]
    );
}

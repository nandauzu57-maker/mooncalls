<?php
/**
 * Audit log — append-only (dijaga trigger database).
 *
 * Setiap perubahan penting dicatat: siapa, kapan, modul apa, dan deskripsi ringkas.
 * Deskripsi tidak boleh memuat kredensial.
 */
declare(strict_types=1);

function audit_log(
    string $action,
    string $module,
    ?string $recordId = null,
    string $description = '',
    ?int $userId = null,
    ?string $userName = null
): void {
    $actor     = current_user();
    $userId    = $userId ?? ($actor['id'] ?? null);
    $userName  = $userName ?? ($actor['name'] ?? 'system');
    $companyId = $actor['company_id'] ?? (default_company()['id'] ?? null);

    try {
        db_insert(
            "INSERT INTO audit_logs
                (company_id, user_id, user_name, action, module, record_id, description, ip_address, user_agent, created_at)
             VALUES
                (:company_id, :user_id, :user_name, :action, :module, :record_id, :description, :ip, :ua, :at)",
            [
                ':company_id'  => $companyId,
                ':user_id'     => $userId,
                ':user_name'   => $userName,
                ':action'      => $action,
                ':module'      => $module,
                ':record_id'   => $recordId,
                ':description' => mb_substr($description, 0, 500),
                ':ip'          => client_ip(),
                ':ua'          => user_agent(),
                ':at'          => now(),
            ]
        );
    } catch (PDOException $e) {
        // Audit tidak boleh menggagalkan transaksi bisnis, tetapi harus tercatat di log server.
        error_log('[MOONCALLS NEXT] audit failed: ' . $e->getMessage());
    }
}

/** Filter daftar audit (dari query string). */
function audit_filters(): array
{
    $from = (string) ($_GET['from'] ?? '');
    $to   = (string) ($_GET['to'] ?? '');

    return [
        'q'      => filter_value('q'),
        'action' => filter_value('a'),
        'module' => filter_value('m'),
        'from'   => preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) ? $from : '',
        'to'     => preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) ? $to : '',
    ];
}

/** WHERE + parameter untuk daftar audit. */
function audit_where(array $filters): array
{
    $where  = [];
    $params = [];

    if ($filters['q'] !== '') {
        $where[] = '(description LIKE :q OR user_name LIKE :q OR record_id LIKE :q)';
        $params[':q'] = '%' . $filters['q'] . '%';
    }
    if ($filters['action'] !== '') {
        $where[] = 'action = :action';
        $params[':action'] = $filters['action'];
    }
    if ($filters['module'] !== '') {
        $where[] = 'module = :module';
        $params[':module'] = $filters['module'];
    }
    if ($filters['from'] !== '') {
        $where[] = 'created_at >= :from';
        $params[':from'] = $filters['from'] . ' 00:00:00';
    }
    if ($filters['to'] !== '') {
        $where[] = 'created_at <= :to';
        $params[':to'] = $filters['to'] . ' 23:59:59';
    }

    return ['sql' => $where ? 'WHERE ' . implode(' AND ', $where) : '', 'params' => $params];
}

function audit_count(array $filters): int
{
    $where = audit_where($filters);

    return (int) db_value("SELECT COUNT(*) FROM audit_logs {$where['sql']}", $where['params']);
}

/** Query daftar audit. */
function audit_query(array $filters, int $limit, int $offset): array
{
    $where = audit_where($filters);
    $limit = max(1, min($limit, 200));
    $offset = max(0, $offset);

    $rows = db_all(
        "SELECT * FROM audit_logs {$where['sql']} ORDER BY id DESC LIMIT $limit OFFSET $offset",
        $where['params']
    );

    return ['total' => audit_count($filters), 'rows' => $rows];
}

/** Daftar nilai unik untuk filter (action & module). */
function audit_filter_options(): array
{
    return [
        'actions' => array_column(db_all("SELECT DISTINCT action FROM audit_logs ORDER BY action"), 'action'),
        'modules' => array_column(db_all("SELECT DISTINCT module FROM audit_logs ORDER BY module"), 'module'),
    ];
}

/** Warna badge per jenis aksi audit. */
function audit_action_tone(string $action): string
{
    return match (true) {
        str_contains($action, 'FAILED'), str_contains($action, 'DENIED') => 'danger',
        str_contains($action, 'DELETE'), str_contains($action, 'VOID')   => 'warn',
        str_starts_with($action, 'LOGIN'), $action === 'LOGOUT'           => 'info',
        default                                                          => 'ok',
    };
}

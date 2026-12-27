<?php
/**
 * Lapisan database — SQLite (PDO).
 *
 * - busy_timeout 5000: request kedua menunggu, bukan langsung gagal.
 * - journal_mode WAL + synchronous NORMAL: mode standar untuk banyak koneksi.
 * - foreign_keys ON: integritas relasi ditegakkan.
 * - db_transaction(): BEGIN IMMEDIATE agar write-lock diambil sejak awal.
 */
declare(strict_types=1);

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    if (!is_dir(data_dir())) {
        @mkdir(data_dir(), 0775, true);
    }

    $pdo = new PDO('sqlite:' . db_path(), null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);

    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA synchronous = NORMAL');
    $pdo->exec('PRAGMA foreign_keys = ON');

    return $pdo;
}

/** Jalankan $fn sebagai satu transaksi (BEGIN IMMEDIATE). */
function db_transaction(callable $fn)
{
    $pdo = db();
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        $result = $fn($pdo);
        $pdo->exec('COMMIT');

        return $result;
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK');
        throw $e;
    }
}

function db_one(string $sql, array $params = []): ?array
{
    $st = db()->prepare($sql);
    $st->execute($params);
    $row = $st->fetch();

    return $row === false ? null : $row;
}

function db_all(string $sql, array $params = []): array
{
    $st = db()->prepare($sql);
    $st->execute($params);

    return $st->fetchAll();
}

function db_value(string $sql, array $params = [])
{
    $st = db()->prepare($sql);
    $st->execute($params);
    $value = $st->fetchColumn();

    return $value === false ? null : $value;
}

function db_exec(string $sql, array $params = []): int
{
    $st = db()->prepare($sql);
    $st->execute($params);

    return $st->rowCount();
}

function db_insert(string $sql, array $params = []): int
{
    db_exec($sql, $params);

    return (int) db()->lastInsertId();
}

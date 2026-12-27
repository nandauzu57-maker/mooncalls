<?php
/**
 * Domain keuangan inti (S9).
 *
 * PRINSIP
 *  - Saldo akun TIDAK disimpan sebagai angka yang bisa diubah. Saldo selalu:
 *        opening_balance + Σ transaksi IN (POSTED) − Σ transaksi OUT (POSTED)
 *    sehingga setiap perubahan uang punya riwayat.
 *  - Uang disimpan INTEGER minor unit (sen) → deterministik; format via fmt_minor().
 *  - Transaksi POSTED immutable & tidak bisa dihapus; koreksi = void beralasan
 *    (lalu dokumen baru bila perlu). Semua di audit log.
 *  - Transfer antar-akun = DUA kaki (transfer_group + transfer_peer_id) dalam satu
 *    transaksi; bukan pemasukan dan bukan pengeluaran, total saldo tidak berubah.
 *  - Modal pemilik & pinjaman BUKAN pendapatan operasional (kelas PENDANAAN).
 *  - Satu dokumen sumber (pembayaran penjualan, refund, modal, pinjaman, penyesuaian)
 *    hanya menghasilkan TEPAT SATU transaksi kas POSTED → dijaga unique index
 *    `idx_fin_tx_source_unique` + kolom `finance_tx_id` pada dokumennya.
 *
 * TIDAK ADA double-entry/COA/jurnal/PPN/depresiasi/multi-currency.
 */
declare(strict_types=1);

class FinanceException extends RuntimeException
{
}

// --- Akun Kas & Bank ------------------------------------------------------

function finance_account_types(): array
{
    return [
        'CASH'  => ['label' => 'Kas tunai', 'tone' => 'ok'],
        'BANK'  => ['label' => 'Rekening bank', 'tone' => 'info'],
        'QRIS'  => ['label' => 'QRIS', 'tone' => 'brand'],
        'OTHER' => ['label' => 'Lainnya', 'tone' => 'muted'],
    ];
}

function finance_account_type_label(?string $type): string
{
    $map = finance_account_types();

    return $map[(string) $type]['label'] ?? (string) $type;
}

function finance_accounts(bool $activeOnly = false): array
{
    return db_all(
        "SELECT * FROM finance_accounts"
        . ($activeOnly ? " WHERE status = 'ACTIVE'" : '')
        . " ORDER BY sort_order ASC, name COLLATE NOCASE"
    );
}

function finance_account_find(int $id): ?array
{
    return db_one("SELECT * FROM finance_accounts WHERE id = :id", [':id' => $id]);
}

function finance_account_by_code(string $code): ?array
{
    return db_one("SELECT * FROM finance_accounts WHERE code = :c",
        [':c' => strtoupper(trim($code))]);
}

/** Opsi akun untuk dropdown: id => "Nama (Tipe)". */
function finance_account_options(bool $activeOnly = true): array
{
    $options = [];
    foreach (finance_accounts($activeOnly) as $row) {
        $options[(int) $row['id']] = $row['name'] . ' · ' . finance_account_type_label((string) $row['type'])
            . ($row['status'] === 'ACTIVE' ? '' : ' · nonaktif');
    }

    return $options;
}

/**
 * Simpan akun (baru/ubah). Saldo awal hanya boleh diisi saat membuat akun —
 * setelah ada transaksi, mengubah saldo awal akan mengubah riwayat saldo, jadi
 * dikunci dan koreksi dilakukan lewat Penyesuaian Saldo.
 */
function finance_account_save(array $input, ?int $editId = null): int
{
    $code = strtoupper(trim((string) ($input['code'] ?? '')));
    $code = preg_replace('/[^A-Z0-9._-]+/', '-', $code) ?? '';
    $code = trim($code, '-_.');
    $name = trim((string) ($input['name'] ?? ''));
    $type = strtoupper(trim((string) ($input['type'] ?? 'CASH')));
    $status = strtoupper(trim((string) ($input['status'] ?? 'ACTIVE')));
    $sort = (int) ($input['sort_order'] ?? 50);
    $openingRaw = (string) ($input['opening_balance'] ?? '');
    $openingDate = trim((string) ($input['opening_date'] ?? ''));

    if ($code === '') {
        throw new FinanceException('Kode akun wajib diisi (contoh: KAS, BCA-1).');
    }
    if (mb_strlen($code) > 24) {
        throw new FinanceException('Kode akun maksimal 24 karakter.');
    }
    if (mb_strlen($name) < 2) {
        throw new FinanceException('Nama akun minimal 2 karakter.');
    }
    if (!isset(finance_account_types()[$type])) {
        throw new FinanceException('Jenis akun tidak dikenal.');
    }
    if (!in_array($status, ['ACTIVE', 'INACTIVE'], true)) {
        throw new FinanceException('Status akun tidak dikenal.');
    }

    $existing = finance_account_by_code($code);
    if ($existing && (int) $existing['id'] !== (int) ($editId ?? 0)) {
        throw new FinanceException('Kode akun "' . $code . '" sudah dipakai.');
    }

    $opening = money_minor_parse($openingRaw, true);
    if (!$opening['ok']) {
        throw new FinanceException('Saldo awal tidak valid: ' . $opening['error']);
    }
    if ((int) $opening['minor'] < 0) {
        throw new FinanceException('Saldo awal tidak boleh negatif.');
    }

    if ($openingDate === '') {
        $openingDate = hpp_today();
    } elseif (production_date($openingDate) === null) {
        throw new FinanceException('Tanggal saldo awal tidak valid.');
    }

    $now = now();

    if ($editId === null) {
        $id = db_transaction(function (PDO $pdo) use ($code, $name, $type, $opening, $openingDate, $sort, $status, $now): int {
            $pdo->prepare(
                "INSERT INTO finance_accounts
                    (code, name, type, opening_balance_minor, opening_date, sort_order, status,
                     is_system, created_at, updated_at)
                 VALUES (:code, :name, :type, :opening, :odate, :sort, :status, 0, :created, :updated)"
            )->execute([
                ':code' => $code, ':name' => $name, ':type' => $type,
                ':opening' => (int) $opening['minor'], ':odate' => $openingDate,
                ':sort' => $sort, ':status' => $status,
                ':created' => $now, ':updated' => $now,
            ]);

            return (int) $pdo->lastInsertId();
        });

        audit_log('FINANCE_ACCOUNT_CREATED', 'finance.cash', (string) $id,
            'Membuat akun ' . $code . ' — ' . $name . ' (' . finance_account_type_label($type)
            . ', saldo awal ' . fmt_minor((int) $opening['minor']) . ')');

        return $id;
    }

    $before = finance_account_find($editId);
    if (!$before) {
        throw new FinanceException('Akun tidak ditemukan.');
    }

    $hasTransactions = (int) db_value(
        "SELECT COUNT(*) FROM finance_transactions WHERE account_id = :id", [':id' => $editId]
    ) > 0;
    if ($hasTransactions && (int) $opening['minor'] !== (int) $before['opening_balance_minor']) {
        throw new FinanceException('Akun ini sudah punya transaksi — saldo awal tidak bisa diubah. '
            . 'Gunakan Penyesuaian Saldo bila memang perlu koreksi.');
    }

    db_transaction(function (PDO $pdo) use ($editId, $code, $name, $type, $opening, $openingDate, $sort, $status, $now): void {
        $pdo->prepare(
            "UPDATE finance_accounts
                SET code = :code, name = :name, type = :type, opening_balance_minor = :opening,
                    opening_date = :odate, sort_order = :sort, status = :status, updated_at = :updated
              WHERE id = :id"
        )->execute([
            ':code' => $code, ':name' => $name, ':type' => $type,
            ':opening' => (int) $opening['minor'], ':odate' => $openingDate,
            ':sort' => $sort, ':status' => $status, ':updated' => $now, ':id' => $editId,
        ]);
    });

    audit_log('FINANCE_ACCOUNT_UPDATED', 'finance.cash', (string) $editId,
        'Mengubah akun ' . $before['code'] . ': nama "' . $before['name'] . '" → "' . $name . '"'
        . ' · jenis ' . $before['type'] . ' → ' . $type
        . ' · status ' . $before['status'] . ' → ' . $status);

    return $editId;
}

// --- Saldo (selalu diturunkan) -------------------------------------------

/** Saldo satu akun = opening + Σ IN − Σ OUT (hanya POSTED). */
function finance_account_balance(int $accountId): int
{
    $account = finance_account_find($accountId);
    if (!$account) {
        return 0;
    }

    $row = db_one(
        "SELECT COALESCE(SUM(CASE WHEN direction = 'IN' THEN amount_minor ELSE -amount_minor END), 0) AS movement
           FROM finance_transactions
          WHERE account_id = :id AND status = 'POSTED'",
        [':id' => $accountId]
    );

    return (int) $account['opening_balance_minor'] + (int) ($row['movement'] ?? 0);
}

/** Total saldo seluruh akun aktif (transfer internal tidak mengubah total). */
function finance_total_balance(): int
{
    $total = 0;
    foreach (finance_accounts() as $account) {
        $total += finance_account_balance((int) $account['id']);
    }

    return $total;
}

// --- Jenis transaksi & kelas pemasukan ------------------------------------

function finance_transaction_types(): array
{
    return [
        'OWNER_CAPITAL'    => ['label' => 'Modal pemilik',           'direction' => 'IN',  'class' => 'FUNDING'],
        'LOAN_IN'          => ['label' => 'Pinjaman diterima',       'direction' => 'IN',  'class' => 'FUNDING'],
        'SALES_PAYMENT'    => ['label' => 'Pembayaran penjualan',    'direction' => 'IN',  'class' => 'OPERATING'],
        'SETTLEMENT'       => ['label' => 'Pencairan marketplace',   'direction' => 'IN',  'class' => 'OPERATING'],
        'ADJUSTMENT_IN'    => ['label' => 'Penyesuaian tambah',      'direction' => 'IN',  'class' => 'OTHER'],
        'OWNER_WITHDRAWAL' => ['label' => 'Penarikan pemilik',       'direction' => 'OUT', 'class' => 'FUNDING'],
        'LOAN_PAYMENT'     => ['label' => 'Pembayaran pinjaman',     'direction' => 'OUT', 'class' => 'FUNDING'],
        'REFUND'           => ['label' => 'Refund pembeli',          'direction' => 'OUT', 'class' => 'OPERATING'],
        'EXPENSE'          => ['label' => 'Pengeluaran',             'direction' => 'OUT', 'class' => 'OPERATING'],
        'ADJUSTMENT_OUT'   => ['label' => 'Penyesuaian kurang',      'direction' => 'OUT', 'class' => 'OTHER'],
        'TRANSFER'         => ['label' => 'Transfer antar-akun',     'direction' => 'OUT', 'class' => 'TRANSFER'],
    ];
}

function finance_type_label(?string $type): string
{
    $map = finance_transaction_types();

    return $map[(string) $type]['label'] ?? (string) $type;
}

function finance_type_class(?string $type): string
{
    $map = finance_transaction_types();

    return $map[(string) $type]['class'] ?? 'OTHER';
}

/** Kelas pemasukan (untuk halaman Pemasukan & Ringkasan). */
function finance_inflow_classes(): array
{
    return [
        'OPERATING' => ['label' => 'Pemasukan operasional', 'tone' => 'ok',
            'hint' => 'Penjualan yang uangnya benar-benar diterima.'],
        'FUNDING'   => ['label' => 'Pendanaan (bukan pendapatan)', 'tone' => 'info',
            'hint' => 'Modal pemilik & pinjaman — menambah kas, bukan pendapatan usaha.'],
        'OTHER'     => ['label' => 'Lain-lain', 'tone' => 'muted',
            'hint' => 'Penyesuaian/koreksi kas.'],
    ];
}

/** Nomor transaksi berikutnya: TRX-0001 (monoton, tidak dipakai ulang). */
function finance_next_tx_number(PDO $pdo): string
{
    $stored = (int) $pdo->query("SELECT value FROM meta WHERE key = 'finance_tx_seq'")->fetchColumn();
    $max = (int) $pdo->query(
        "SELECT COALESCE(MAX(CAST(SUBSTR(number, 5) AS INTEGER)), 0)
           FROM finance_transactions WHERE number LIKE 'TRX-%'"
    )->fetchColumn();
    $next = max($stored, $max) + 1;

    $pdo->prepare("INSERT INTO meta (key, value) VALUES ('finance_tx_seq', :v)
                   ON CONFLICT(key) DO UPDATE SET value = excluded.value")
        ->execute([':v' => (string) $next]);

    return 'TRX-' . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
}

/** Nomor dokumen berurutan untuk tabel dokumen (prefix seperti CAP/LN/LNP/FADJ). */
function finance_next_document_number(PDO $pdo, string $table, string $prefix, string $seqKey): string
{
    $stored = (int) $pdo->query("SELECT value FROM meta WHERE key = '" . $seqKey . "'")->fetchColumn();
    $like = $prefix . '-%';
    $max = (int) $pdo->query(
        "SELECT COALESCE(MAX(CAST(SUBSTR(number, " . (strlen($prefix) + 2) . ") AS INTEGER)), 0)
           FROM " . $table . " WHERE number LIKE '" . $like . "'"
    )->fetchColumn();
    $next = max($stored, $max) + 1;

    $pdo->prepare("INSERT INTO meta (key, value) VALUES (:k, :v)
                   ON CONFLICT(key) DO UPDATE SET value = excluded.value")
        ->execute([':k' => $seqKey, ':v' => (string) $next]);

    return $prefix . '-' . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
}

/**
 * Inti pencatatan uang — WAJIB dipanggil di dalam transaksi milik pemanggil.
 *
 * @param array{trx_date?:string,type:string,direction?:string,amount_minor:int,
 *   account_id:int,party_name?:?string,source_type:string,source_id?:?int,
 *   dedupe_key?:?string,transfer_group?:?string,reference?:?string,note?:?string,
 *   category_id?:?int, actor?:?array} $data
 * @return array{id:int,number:string}
 */
function finance_post_transaction(PDO $pdo, array $data): array
{
    $type = strtoupper(trim((string) ($data['type'] ?? '')));
    $types = finance_transaction_types();
    if (!isset($types[$type])) {
        throw new FinanceException('Jenis transaksi tidak dikenal.');
    }

    $direction = strtoupper(trim((string) ($data['direction'] ?? $types[$type]['direction'])));
    if (!in_array($direction, ['IN', 'OUT'], true)) {
        throw new FinanceException('Arah transaksi tidak dikenal.');
    }
    // Arah harus konsisten dengan jenisnya — kecuali TRANSFER (punya dua kaki).
    if ($type !== 'TRANSFER' && $direction !== $types[$type]['direction']) {
        throw new FinanceException('Arah transaksi tidak sesuai jenisnya.');
    }

    $amount = (int) ($data['amount_minor'] ?? 0);
    if ($amount <= 0) {
        throw new FinanceException('Nominal transaksi harus lebih besar dari 0.');
    }

    $accountId = (int) ($data['account_id'] ?? 0);
    $account = $accountId > 0 ? finance_account_find($accountId) : null;
    if (!$account) {
        throw new FinanceException('Akun kas wajib dipilih dan harus terdaftar.');
    }
    if ($account['status'] !== 'ACTIVE') {
        throw new FinanceException('Akun "' . $account['name'] . '" tidak aktif. Pilih akun aktif.');
    }

    $date = production_date((string) ($data['trx_date'] ?? ''));
    if ($date === null) {
        throw new FinanceException('Tanggal transaksi tidak valid.');
    }

    // Saldo tidak boleh minus: cek di dalam transaksi tulis (sudah BEGIN IMMEDIATE).
    if ($direction === 'OUT') {
        $balanceStmt = $pdo->prepare(
            "SELECT COALESCE(a.opening_balance_minor, 0)
                    + COALESCE((SELECT SUM(CASE WHEN t.direction = 'IN' THEN t.amount_minor
                                                ELSE -t.amount_minor END)
                                  FROM finance_transactions t
                                 WHERE t.account_id = a.id AND t.status = 'POSTED'), 0)
               FROM finance_accounts a WHERE a.id = :id"
        );
        $balanceStmt->execute([':id' => $accountId]);
        $balance = (int) $balanceStmt->fetchColumn();
        if ($balance < $amount) {
            throw new FinanceException('Saldo akun "' . $account['name'] . '" tidak mencukupi: '
                . fmt_minor($balance) . ', dibutuhkan ' . fmt_minor($amount) . '.');
        }
    }

    $actor = $data['actor'] ?? current_user();
    $now = now();
    $number = finance_next_tx_number($pdo);

    $pdo->prepare(
        "INSERT INTO finance_transactions
            (number, trx_date, type, direction, amount_minor, account_id, category_id,
             party_name, source_type, source_id, dedupe_key, transfer_group, reference,
             note, status, created_by, created_at, updated_at)
         VALUES (:number, :date, :type, :direction, :amount, :account, :category,
                 :party, :source_type, :source_id, :dedupe, :transfer_group, :reference,
                 :note, 'POSTED', :by, :created, :updated)"
    )->execute([
        ':number' => $number, ':date' => $date, ':type' => $type, ':direction' => $direction,
        ':amount' => $amount, ':account' => $accountId,
        ':category' => $data['category_id'] ?? null,
        ':party' => $data['party_name'] ?? null,
        ':source_type' => (string) ($data['source_type'] ?? 'MANUAL'),
        ':source_id' => $data['source_id'] ?? null,
        ':dedupe' => $data['dedupe_key'] ?? null,
        ':transfer_group' => $data['transfer_group'] ?? null,
        ':reference' => $data['reference'] ?? null,
        ':note' => $data['note'] ?? null,
        ':by' => $actor['id'] ?? null,
        ':created' => $now, ':updated' => $now,
    ]);

    return ['id' => (int) $pdo->lastInsertId(), 'number' => $number];
}

// --- Void (pembatalan) ----------------------------------------------------

/**
 * Batalkan transaksi kas (POSTED → VOIDED) dengan alasan wajib.
 * Untuk transfer, kedua kakinya dibatalkan bersama.
 */
function finance_void_transaction(int $transactionId, string $reason): void
{
    $reason = trim($reason);
    if ($reason === '') {
        throw new FinanceException('Alasan pembatalan wajib diisi.');
    }
    if (mb_strlen($reason) > 300) {
        throw new FinanceException('Alasan pembatalan maksimal 300 karakter.');
    }

    $tx = db_one("SELECT * FROM finance_transactions WHERE id = :id", [':id' => $transactionId]);
    if (!$tx) {
        throw new FinanceException('Transaksi tidak ditemukan.');
    }
    if ($tx['status'] !== 'POSTED') {
        throw new FinanceException('Transaksi ini sudah dibatalkan.');
    }

    $result = db_transaction(fn(PDO $pdo): array => finance_void_transaction_in($pdo, $transactionId, $reason));

    audit_log('FINANCE_TX_VOIDED', 'finance.transactions', (string) $tx['id'],
        'Membatalkan transaksi ' . $tx['number'] . ' (' . finance_type_label((string) $tx['type'])
        . ' · ' . fmt_minor((int) $tx['amount_minor']) . ') · alasan: ' . $reason
        . (count($result['ids']) > 1 ? ' · termasuk ' . (count($result['ids']) - 1) . ' kaki transfer' : ''));
}

/**
 * Inti pembatalan transaksi — WAJIB dipanggil di dalam transaksi pemanggil.
 * Dipakai modul lain (S10: void pembayaran pengeluaran) agar void kas dan
 * pembatalan dokumennya terjadi atomik.
 *
 * @return array{tx:array<string,mixed>,ids:array<int,int>}
 */
function finance_void_transaction_in(PDO $pdo, int $transactionId, string $reason): array
{
    $reason = trim($reason);
    if ($reason === '') {
        throw new FinanceException('Alasan pembatalan wajib diisi.');
    }

    $find = $pdo->prepare("SELECT * FROM finance_transactions WHERE id = :id");
    $find->execute([':id' => $transactionId]);
    $tx = $find->fetch();
    if (!$tx) {
        throw new FinanceException('Transaksi tidak ditemukan.');
    }
    if ($tx['status'] !== 'POSTED') {
        throw new FinanceException('Transaksi ini sudah dibatalkan.');
    }

    $ids = [(int) $tx['id']];
    if ($tx['transfer_group'] !== null) {
        $stmt = $pdo->prepare("SELECT id FROM finance_transactions
                                WHERE transfer_group = :g AND status = 'POSTED'");
        $stmt->execute([':g' => (string) $tx['transfer_group']]);
        foreach ($stmt->fetchAll() as $row) {
            $ids[] = (int) $row['id'];
        }
        $ids = array_values(array_unique($ids));
    }

    $now = now();
    $actor = current_user();

    $update = $pdo->prepare(
        "UPDATE finance_transactions
            SET status = 'VOIDED', voided_at = :at, voided_by = :by, void_reason = :reason,
                updated_at = :at
          WHERE id = :id AND status = 'POSTED'"
    );
    foreach ($ids as $id) {
        $update->execute([':at' => $now, ':by' => $actor['id'] ?? null,
            ':reason' => $reason, ':id' => $id]);
    }

    return ['tx' => $tx, 'ids' => $ids];
}

/** Total uang keluar per jenis transaksi pada periode (POSTED, tanpa transfer). */
function finance_out_by_type(string $from, string $to): array
{
    $rows = db_all(
        "SELECT type, COALESCE(SUM(amount_minor), 0) AS total
           FROM finance_transactions
          WHERE status = 'POSTED' AND direction = 'OUT' AND type <> 'TRANSFER'
            AND trx_date >= :from AND trx_date <= :to
          GROUP BY type",
        [':from' => $from, ':to' => $to]
    );

    $out = ['EXPENSE' => 0, 'REFUND' => 0, 'OWNER_WITHDRAWAL' => 0, 'LOAN_PAYMENT' => 0,
        'ADJUSTMENT_OUT' => 0];
    foreach ($rows as $row) {
        $out[(string) $row['type']] = (int) $row['total'];
    }

    return $out;
}

// --- Transfer antar-akun --------------------------------------------------

/**
 * Transfer antar-akun: dua kaki dalam satu transaksi. Bukan pemasukan/pengeluaran.
 *
 * @return array{group:string,out_id:int,in_id:int}
 */
function finance_transfer(array $input): array
{
    $fromId = (int) ($input['from_account_id'] ?? 0);
    $toId = (int) ($input['to_account_id'] ?? 0);
    $amount = money_minor_parse((string) ($input['amount'] ?? ''), false);
    $date = production_date((string) ($input['transfer_date'] ?? ''));
    $note = trim((string) ($input['note'] ?? ''));

    if (!$amount['ok']) {
        throw new FinanceException('Nominal transfer tidak valid: ' . $amount['error']);
    }
    if ((int) $amount['minor'] <= 0) {
        throw new FinanceException('Nominal transfer harus lebih besar dari 0.');
    }
    if ($fromId <= 0 || $toId <= 0) {
        throw new FinanceException('Akun asal dan tujuan wajib dipilih.');
    }
    if ($fromId === $toId) {
        throw new FinanceException('Akun asal dan tujuan tidak boleh sama.');
    }
    if ($date === null) {
        throw new FinanceException('Tanggal transfer tidak valid.');
    }
    if (mb_strlen($note) > 300) {
        throw new FinanceException('Catatan transfer maksimal 300 karakter.');
    }

    $from = finance_account_find($fromId);
    $to = finance_account_find($toId);
    if (!$from || !$to) {
        throw new FinanceException('Akun transfer tidak ditemukan.');
    }

    $actor = current_user();
    $group = 'TRF-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));

    $result = db_transaction(function (PDO $pdo) use ($fromId, $toId, $amount, $date, $note, $group, $actor, $from, $to): array {
        $out = finance_post_transaction($pdo, [
            'trx_date' => $date, 'type' => 'TRANSFER', 'direction' => 'OUT',
            'amount_minor' => (int) $amount['minor'], 'account_id' => $fromId,
            'source_type' => 'TRANSFER', 'source_id' => null,
            'transfer_group' => $group, 'reference' => $group,
            'note' => $note !== '' ? $note : ('Transfer ke ' . $to['name']),
            'actor' => $actor,
        ]);
        $in = finance_post_transaction($pdo, [
            'trx_date' => $date, 'type' => 'TRANSFER', 'direction' => 'IN',
            'amount_minor' => (int) $amount['minor'], 'account_id' => $toId,
            'source_type' => 'TRANSFER', 'source_id' => null,
            'transfer_group' => $group, 'reference' => $group,
            'note' => $note !== '' ? $note : ('Transfer dari ' . $from['name']),
            'actor' => $actor,
        ]);

        $pdo->prepare("UPDATE finance_transactions SET transfer_peer_id = :peer WHERE id = :id")
            ->execute([':peer' => $out['id'], ':id' => $in['id']]);
        $pdo->prepare("UPDATE finance_transactions SET transfer_peer_id = :peer WHERE id = :id")
            ->execute([':peer' => $in['id'], ':id' => $out['id']]);

        return ['group' => $group, 'out_id' => $out['id'], 'in_id' => $in['id']];
    });

    audit_log('FINANCE_TRANSFER', 'finance.cash', (string) $result['out_id'],
        'Transfer ' . fmt_minor((int) $amount['minor']) . ' dari ' . $from['name']
        . ' ke ' . $to['name'] . ' (' . $group . ') · bukan pemasukan/pengeluaran');

    return $result;
}

// --- Modal & penarikan pemilik -------------------------------------------

function finance_owner_targets_ensure(): void
{
    foreach (['Fauzi', 'Alifudin'] as $owner) {
        if (!db_value("SELECT id FROM finance_owner_targets WHERE owner_name = :o", [':o' => $owner])) {
            db_exec("INSERT INTO finance_owner_targets (owner_name, target_minor, created_at, updated_at)
                     VALUES (:o, 1000000000, :at, :at)
                     ON CONFLICT(owner_name) DO NOTHING", [':o' => $owner, ':at' => now()]);
        }
    }
}

function finance_owner_targets(): array
{
    finance_owner_targets_ensure();

    return db_all("SELECT * FROM finance_owner_targets ORDER BY id");
}

function finance_owner_target_set(string $owner, $targetRaw): void
{
    $owner = trim($owner);
    $target = money_minor_parse((string) $targetRaw, true);
    if (!$target['ok']) {
        throw new FinanceException('Target modal tidak valid: ' . $target['error']);
    }
    if ((int) $target['minor'] < 0) {
        throw new FinanceException('Target modal tidak boleh negatif.');
    }

    $existing = db_one("SELECT * FROM finance_owner_targets WHERE owner_name = :o", [':o' => $owner]);
    if (!$existing) {
        throw new FinanceException('Pemilik "' . $owner . '" tidak ditemukan pada target modal.');
    }

    db_exec("UPDATE finance_owner_targets SET target_minor = :t, updated_by = :by, updated_at = :at
              WHERE id = :id",
        [':t' => (int) $target['minor'], ':by' => current_user()['id'] ?? null,
         ':at' => now(), ':id' => (int) $existing['id']]);

    audit_log('FINANCE_OWNER_TARGET', 'finance.funds', (string) $existing['id'],
        'Mengubah target modal ' . $owner . ': ' . fmt_minor((int) $existing['target_minor'])
        . ' → ' . fmt_minor((int) $target['minor']));
}

/**
 * Ringkasan modal per pemilik.
 *
 * saldo modal = Σ modal − Σ penarikan (POSTED)
 *
 * @return array<int,array<string,mixed>>
 */
function finance_owner_summaries(): array
{
    $rows = [];
    foreach (finance_owner_targets() as $target) {
        $owner = (string) $target['owner_name'];

        $sum = db_one(
            "SELECT COALESCE(SUM(CASE WHEN kind = 'CAPITAL' THEN amount_minor ELSE 0 END), 0) AS capital,
                    COALESCE(SUM(CASE WHEN kind = 'WITHDRAWAL' THEN amount_minor ELSE 0 END), 0) AS withdrawn
               FROM finance_capital
              WHERE owner_name = :o AND status = 'POSTED'",
            [':o' => $owner]
        );

        $capital = (int) ($sum['capital'] ?? 0);
        $withdrawn = (int) ($sum['withdrawn'] ?? 0);
        $balance = $capital - $withdrawn;
        $targetMinor = (int) $target['target_minor'];

        $rows[] = [
            'owner_name' => $owner,
            'target_minor' => $targetMinor,
            'capital_minor' => $capital,
            'withdrawn_minor' => $withdrawn,
            'balance_minor' => $balance,
            'remaining_target_minor' => max(0, $targetMinor - $capital),
            'progress' => $targetMinor > 0 ? min(1.0, $capital / $targetMinor) : null,
            'target_id' => (int) $target['id'],
        ];
    }

    return $rows;
}

function finance_capital_find(int $id): ?array
{
    return db_one(
        "SELECT c.*, a.name AS account_name, f.number AS tx_number, u.name AS created_by_name
           FROM finance_capital c
           LEFT JOIN finance_accounts a ON a.id = c.account_id
           LEFT JOIN finance_transactions f ON f.id = c.finance_tx_id
           LEFT JOIN users u ON u.id = c.created_by
          WHERE c.id = :id",
        [':id' => $id]
    );
}

/**
 * Catat modal pemilik atau penarikan. Satu dokumen = tepat satu transaksi kas.
 *
 * @return array{id:int,number:string,tx_number:string}
 */
function finance_capital_create(array $input): array
{
    $kind = strtoupper(trim((string) ($input['kind'] ?? 'CAPITAL')));
    if (!in_array($kind, ['CAPITAL', 'WITHDRAWAL'], true)) {
        throw new FinanceException('Jenis modal tidak dikenal.');
    }

    $owner = trim((string) ($input['owner_name'] ?? ''));
    if (mb_strlen($owner) < 2) {
        throw new FinanceException('Nama pemilik wajib diisi.');
    }

    $amount = money_minor_parse((string) ($input['amount'] ?? ''), false);
    if (!$amount['ok']) {
        throw new FinanceException('Nominal tidak valid: ' . $amount['error']);
    }
    if ((int) $amount['minor'] <= 0) {
        throw new FinanceException('Nominal harus lebih besar dari 0.');
    }

    $date = production_date((string) ($input['entry_date'] ?? ''));
    if ($date === null) {
        throw new FinanceException('Tanggal tidak valid.');
    }

    $accountId = (int) ($input['account_id'] ?? 0);
    if ($accountId <= 0) {
        throw new FinanceException('Akun kas wajib dipilih.');
    }

    $reason = trim((string) ($input['reason'] ?? ''));
    $note = trim((string) ($input['note'] ?? ''));
    if ($kind === 'WITHDRAWAL' && $reason === '') {
        throw new FinanceException('Penarikan wajib menyertakan alasan.');
    }
    if (mb_strlen($note) > 300) {
        throw new FinanceException('Catatan maksimal 300 karakter.');
    }

    $actor = current_user();

    $result = db_transaction(function (PDO $pdo) use ($kind, $owner, $amount, $date, $accountId, $reason, $note, $actor): array {
        $number = finance_next_document_number($pdo, 'finance_capital', 'CAP', 'finance_capital_seq');
        $now = now();

        $pdo->prepare(
            "INSERT INTO finance_capital
                (number, kind, owner_name, entry_date, amount_minor, account_id, reason, note,
                 status, created_by, created_at, updated_at)
             VALUES (:number, :kind, :owner, :date, :amount, :account, :reason, :note,
                     'POSTED', :by, :created, :updated)"
        )->execute([
            ':number' => $number, ':kind' => $kind, ':owner' => $owner, ':date' => $date,
            ':amount' => (int) $amount['minor'], ':account' => $accountId,
            ':reason' => $reason !== '' ? $reason : null,
            ':note' => $note !== '' ? $note : null,
            ':by' => $actor['id'] ?? null, ':created' => $now, ':updated' => $now,
        ]);
        $capitalId = (int) $pdo->lastInsertId();

        $tx = finance_post_transaction($pdo, [
            'trx_date' => $date,
            'type' => $kind === 'CAPITAL' ? 'OWNER_CAPITAL' : 'OWNER_WITHDRAWAL',
            'amount_minor' => (int) $amount['minor'], 'account_id' => $accountId,
            'party_name' => $owner,
            'source_type' => $kind === 'CAPITAL' ? 'OWNER_CAPITAL' : 'OWNER_WITHDRAWAL',
            'source_id' => $capitalId,
            'dedupe_key' => $kind . '-' . $capitalId,
            'reference' => $number,
            'note' => $kind === 'CAPITAL'
                ? 'Setoran modal ' . $owner . ($note !== '' ? ' · ' . $note : '')
                : 'Penarikan ' . $owner . ' · ' . $reason,
            'actor' => $actor,
        ]);

        $pdo->prepare("UPDATE finance_capital SET finance_tx_id = :tx WHERE id = :id")
            ->execute([':tx' => $tx['id'], ':id' => $capitalId]);

        return ['id' => $capitalId, 'number' => $number, 'tx_number' => $tx['number'],
            'tx_id' => $tx['id']];
    });

    audit_log($kind === 'CAPITAL' ? 'FINANCE_CAPITAL_CREATED' : 'FINANCE_WITHDRAWAL_CREATED',
        'finance.funds', (string) $result['id'],
        ($kind === 'CAPITAL' ? 'Modal masuk ' : 'Penarikan ') . $owner . ' '
        . fmt_minor((int) $amount['minor']) . ' (' . $result['number'] . ' → ' . $result['tx_number'] . ')'
        . ($reason !== '' ? ' · alasan: ' . $reason : ''));

    return $result;
}

/** Batalkan dokumen modal/penarikan (void) + void transaksi kasnya. */
function finance_capital_void(int $capitalId, string $reason): void
{
    $capital = finance_capital_find($capitalId);
    if (!$capital) {
        throw new FinanceException('Dokumen tidak ditemukan.');
    }
    if ($capital['status'] !== 'POSTED') {
        throw new FinanceException('Dokumen ini sudah dibatalkan.');
    }
    $reason = trim($reason);
    if ($reason === '') {
        throw new FinanceException('Alasan pembatalan wajib diisi.');
    }

    $actor = current_user();

    db_transaction(function (PDO $pdo) use ($capitalId, $capital, $reason, $actor): void {
        $pdo->prepare(
            "UPDATE finance_capital SET status = 'VOIDED', voided_at = :at, void_reason = :reason,
                    updated_at = :at
              WHERE id = :id AND status = 'POSTED'"
        )->execute([':at' => now(), ':reason' => $reason, ':id' => $capitalId]);

        if ($capital['finance_tx_id'] !== null) {
            $pdo->prepare(
                "UPDATE finance_transactions
                    SET status = 'VOIDED', voided_at = :at, voided_by = :by, void_reason = :reason,
                        updated_at = :at
                  WHERE id = :id AND status = 'POSTED'"
            )->execute([':at' => now(), ':by' => $actor['id'] ?? null,
                ':reason' => 'Dokumen ' . $capital['number'] . ' dibatalkan: ' . $reason,
                ':id' => (int) $capital['finance_tx_id']]);
        }
    });

    audit_log('FINANCE_CAPITAL_VOIDED', 'finance.funds', (string) $capitalId,
        'Membatalkan ' . $capital['number'] . ' (' . ($capital['kind'] === 'CAPITAL' ? 'modal' : 'penarikan')
        . ' ' . fmt_minor((int) $capital['amount_minor']) . ') · alasan: ' . $reason);
}

// --- Pinjaman -------------------------------------------------------------

function finance_loan_find(int $id): ?array
{
    return db_one(
        "SELECT l.*, a.name AS account_name, f.number AS tx_number, u.name AS created_by_name
           FROM finance_loans l
           LEFT JOIN finance_accounts a ON a.id = l.account_id
           LEFT JOIN finance_transactions f ON f.id = l.finance_tx_id
           LEFT JOIN users u ON u.id = l.created_by
          WHERE l.id = :id",
        [':id' => $id]
    );
}

/** Sisa pinjaman = pokok − Σ pembayaran POSTED (tidak pernah disimpan). */
function finance_loan_paid(int $loanId): int
{
    return (int) db_value(
        "SELECT COALESCE(SUM(amount_minor), 0) FROM finance_loan_payments
          WHERE loan_id = :id AND status = 'POSTED'",
        [':id' => $loanId]
    );
}

function finance_loan_remaining(array $loan): int
{
    return max(0, (int) $loan['principal_minor'] - finance_loan_paid((int) $loan['id']));
}

/**
 * Catat pinjaman diterima (menambah kas + kewajiban; BUKAN pendapatan).
 *
 * @return array{id:int,number:string,tx_number:string}
 */
function finance_loan_create(array $input): array
{
    $lender = trim((string) ($input['lender_name'] ?? ''));
    if (mb_strlen($lender) < 2) {
        throw new FinanceException('Nama pemberi pinjaman wajib diisi.');
    }

    $amount = money_minor_parse((string) ($input['principal'] ?? ''), false);
    if (!$amount['ok']) {
        throw new FinanceException('Nominal pinjaman tidak valid: ' . $amount['error']);
    }
    if ((int) $amount['minor'] <= 0) {
        throw new FinanceException('Nominal pinjaman harus lebih besar dari 0.');
    }

    $date = production_date((string) ($input['loan_date'] ?? ''));
    if ($date === null) {
        throw new FinanceException('Tanggal pinjaman tidak valid.');
    }

    $accountId = (int) ($input['account_id'] ?? 0);
    if ($accountId <= 0) {
        throw new FinanceException('Akun penerima pinjaman wajib dipilih.');
    }

    $note = trim((string) ($input['note'] ?? ''));
    if (mb_strlen($note) > 300) {
        throw new FinanceException('Catatan maksimal 300 karakter.');
    }

    $actor = current_user();

    $result = db_transaction(function (PDO $pdo) use ($lender, $amount, $date, $accountId, $note, $actor): array {
        $number = finance_next_document_number($pdo, 'finance_loans', 'LN', 'finance_loan_seq');
        $now = now();

        $pdo->prepare(
            "INSERT INTO finance_loans
                (number, lender_name, loan_date, principal_minor, account_id, note, status,
                 created_by, created_at, updated_at)
             VALUES (:number, :lender, :date, :principal, :account, :note, 'POSTED',
                     :by, :created, :updated)"
        )->execute([
            ':number' => $number, ':lender' => $lender, ':date' => $date,
            ':principal' => (int) $amount['minor'], ':account' => $accountId,
            ':note' => $note !== '' ? $note : null,
            ':by' => $actor['id'] ?? null, ':created' => $now, ':updated' => $now,
        ]);
        $loanId = (int) $pdo->lastInsertId();

        $tx = finance_post_transaction($pdo, [
            'trx_date' => $date, 'type' => 'LOAN_IN',
            'amount_minor' => (int) $amount['minor'], 'account_id' => $accountId,
            'party_name' => $lender, 'source_type' => 'LOAN', 'source_id' => $loanId,
            'dedupe_key' => 'LOAN-' . $loanId, 'reference' => $number,
            'note' => 'Pinjaman diterima dari ' . $lender . ($note !== '' ? ' · ' . $note : '')
                . ' · bukan pendapatan operasional',
            'actor' => $actor,
        ]);

        $pdo->prepare("UPDATE finance_loans SET finance_tx_id = :tx WHERE id = :id")
            ->execute([':tx' => $tx['id'], ':id' => $loanId]);

        return ['id' => $loanId, 'number' => $number, 'tx_number' => $tx['number'], 'tx_id' => $tx['id']];
    });

    audit_log('FINANCE_LOAN_CREATED', 'finance.funds', (string) $result['id'],
        'Pinjaman diterima dari ' . $lender . ' ' . fmt_minor((int) $amount['minor'])
        . ' (' . $result['number'] . ') · bukan pendapatan');

    return $result;
}

/**
 * Catat pembayaran pinjaman (mengurangi kas & sisa kewajiban).
 *
 * @return array{id:int,number:string,tx_number:string,remaining_minor:int}
 */
function finance_loan_payment_create(int $loanId, array $input): array
{
    $loan = finance_loan_find($loanId);
    if (!$loan) {
        throw new FinanceException('Pinjaman tidak ditemukan.');
    }
    if ($loan['status'] !== 'POSTED') {
        throw new FinanceException('Pinjaman ini sudah dibatalkan.');
    }

    $amount = money_minor_parse((string) ($input['amount'] ?? ''), false);
    if (!$amount['ok']) {
        throw new FinanceException('Nominal pembayaran tidak valid: ' . $amount['error']);
    }
    if ((int) $amount['minor'] <= 0) {
        throw new FinanceException('Nominal pembayaran harus lebih besar dari 0.');
    }

    $date = production_date((string) ($input['pay_date'] ?? ''));
    if ($date === null) {
        throw new FinanceException('Tanggal pembayaran tidak valid.');
    }
    if ($date < (string) substr((string) $loan['loan_date'], 0, 10)) {
        throw new FinanceException('Tanggal pembayaran tidak boleh sebelum tanggal pinjaman.');
    }

    $accountId = (int) ($input['account_id'] ?? 0);
    if ($accountId <= 0) {
        throw new FinanceException('Akun kas wajib dipilih.');
    }

    $note = trim((string) ($input['note'] ?? ''));
    if (mb_strlen($note) > 300) {
        throw new FinanceException('Catatan maksimal 300 karakter.');
    }

    $remaining = finance_loan_remaining($loan);
    if ((int) $amount['minor'] > $remaining) {
        throw new FinanceException('Pembayaran melebihi sisa pinjaman. Sisa saat ini '
            . fmt_minor($remaining) . '.');
    }

    $actor = current_user();

    $result = db_transaction(function (PDO $pdo) use ($loanId, $loan, $amount, $date, $accountId, $note, $actor): array {
        $number = finance_next_document_number($pdo, 'finance_loan_payments', 'LNP', 'finance_loan_payment_seq');
        $now = now();

        $pdo->prepare(
            "INSERT INTO finance_loan_payments
                (number, loan_id, pay_date, amount_minor, account_id, note, status,
                 created_by, created_at, updated_at)
             VALUES (:number, :loan, :date, :amount, :account, :note, 'POSTED',
                     :by, :created, :updated)"
        )->execute([
            ':number' => $number, ':loan' => $loanId, ':date' => $date,
            ':amount' => (int) $amount['minor'], ':account' => $accountId,
            ':note' => $note !== '' ? $note : null,
            ':by' => $actor['id'] ?? null, ':created' => $now, ':updated' => $now,
        ]);
        $paymentId = (int) $pdo->lastInsertId();

        $tx = finance_post_transaction($pdo, [
            'trx_date' => $date, 'type' => 'LOAN_PAYMENT',
            'amount_minor' => (int) $amount['minor'], 'account_id' => $accountId,
            'party_name' => (string) $loan['lender_name'],
            'source_type' => 'LOAN_PAYMENT', 'source_id' => $paymentId,
            'dedupe_key' => 'LOANPAY-' . $paymentId, 'reference' => $number,
            'note' => 'Pembayaran pinjaman ' . $loan['number'] . ' (' . $loan['lender_name'] . ')',
            'actor' => $actor,
        ]);

        $pdo->prepare("UPDATE finance_loan_payments SET finance_tx_id = :tx WHERE id = :id")
            ->execute([':tx' => $tx['id'], ':id' => $paymentId]);

        return ['id' => $paymentId, 'number' => $number, 'tx_number' => $tx['number']];
    });

    $remainingAfter = $remaining - (int) $amount['minor'];

    audit_log('FINANCE_LOAN_PAYMENT', 'finance.funds', (string) $loanId,
        'Pembayaran pinjaman ' . $loan['number'] . ': ' . fmt_minor((int) $amount['minor'])
        . ' (' . $result['number'] . ') · sisa ' . fmt_minor($remainingAfter));

    return $result + ['remaining_minor' => $remainingAfter];
}

function finance_loan_payments(int $loanId): array
{
    return db_all(
        "SELECT p.*, a.name AS account_name
           FROM finance_loan_payments p
           LEFT JOIN finance_accounts a ON a.id = p.account_id
          WHERE p.loan_id = :id
          ORDER BY p.pay_date ASC, p.id ASC",
        [':id' => $loanId]
    );
}

function finance_loans(): array
{
    $rows = db_all(
        "SELECT l.*, a.name AS account_name
           FROM finance_loans l
           LEFT JOIN finance_accounts a ON a.id = l.account_id
          WHERE l.status = 'POSTED'
          ORDER BY l.loan_date DESC, l.id DESC"
    );

    foreach ($rows as $index => $row) {
        $paid = finance_loan_paid((int) $row['id']);
        $rows[$index]['paid_minor'] = $paid;
        $rows[$index]['remaining_minor'] = max(0, (int) $row['principal_minor'] - $paid);
    }

    return $rows;
}

/** Total pinjaman (diterima, dibayar, sisa). */
function finance_loan_summary(): array
{
    $accepted = (int) db_value(
        "SELECT COALESCE(SUM(principal_minor), 0) FROM finance_loans WHERE status = 'POSTED'"
    );
    $paid = (int) db_value(
        "SELECT COALESCE(SUM(amount_minor), 0) FROM finance_loan_payments WHERE status = 'POSTED'"
    );

    return [
        'accepted_minor' => $accepted,
        'paid_minor' => $paid,
        'remaining_minor' => max(0, $accepted - $paid),
        'count' => (int) db_value("SELECT COUNT(*) FROM finance_loans WHERE status = 'POSTED'"),
    ];
}

// --- Penyesuaian saldo ----------------------------------------------------

function finance_adjustment_find(int $id): ?array
{
    return db_one(
        "SELECT j.*, a.name AS account_name, f.number AS tx_number, u.name AS created_by_name
           FROM finance_adjustments j
           LEFT JOIN finance_accounts a ON a.id = j.account_id
           LEFT JOIN finance_transactions f ON f.id = j.finance_tx_id
           LEFT JOIN users u ON u.id = j.created_by
          WHERE j.id = :id",
        [':id' => $id]
    );
}

/**
 * Penyesuaian saldo (koreksi) — wajib alasan, tercatat & immutable.
 *
 * @return array{id:int,number:string,tx_number:string}
 */
function finance_adjustment_create(array $input): array
{
    $accountId = (int) ($input['account_id'] ?? 0);
    if ($accountId <= 0) {
        throw new FinanceException('Akun wajib dipilih.');
    }

    $direction = strtoupper(trim((string) ($input['direction'] ?? 'IN')));
    if (!in_array($direction, ['IN', 'OUT'], true)) {
        throw new FinanceException('Arah penyesuaian tidak dikenal.');
    }

    $amount = money_minor_parse((string) ($input['amount'] ?? ''), false);
    if (!$amount['ok']) {
        throw new FinanceException('Nominal penyesuaian tidak valid: ' . $amount['error']);
    }
    if ((int) $amount['minor'] <= 0) {
        throw new FinanceException('Nominal penyesuaian harus lebih besar dari 0.');
    }

    $date = production_date((string) ($input['adjustment_date'] ?? ''));
    if ($date === null) {
        throw new FinanceException('Tanggal penyesuaian tidak valid.');
    }

    $reason = trim((string) ($input['reason'] ?? ''));
    if ($reason === '') {
        throw new FinanceException('Alasan penyesuaian wajib diisi.');
    }
    $note = trim((string) ($input['note'] ?? ''));
    if (mb_strlen($note) > 300) {
        throw new FinanceException('Catatan maksimal 300 karakter.');
    }

    $actor = current_user();

    $result = db_transaction(function (PDO $pdo) use ($accountId, $direction, $amount, $date, $reason, $note, $actor): array {
        $number = finance_next_document_number($pdo, 'finance_adjustments', 'FADJ', 'finance_adjustment_seq');
        $now = now();

        $pdo->prepare(
            "INSERT INTO finance_adjustments
                (number, adjustment_date, account_id, direction, amount_minor, reason, note,
                 status, created_by, created_at)
             VALUES (:number, :date, :account, :direction, :amount, :reason, :note,
                     'POSTED', :by, :created)"
        )->execute([
            ':number' => $number, ':date' => $date, ':account' => $accountId,
            ':direction' => $direction, ':amount' => (int) $amount['minor'],
            ':reason' => $reason, ':note' => $note !== '' ? $note : null,
            ':by' => $actor['id'] ?? null, ':created' => $now,
        ]);
        $adjustmentId = (int) $pdo->lastInsertId();

        $tx = finance_post_transaction($pdo, [
            'trx_date' => $date,
            'type' => $direction === 'IN' ? 'ADJUSTMENT_IN' : 'ADJUSTMENT_OUT',
            'amount_minor' => (int) $amount['minor'], 'account_id' => $accountId,
            'source_type' => 'ADJUSTMENT', 'source_id' => $adjustmentId,
            'dedupe_key' => 'ADJ-' . $adjustmentId, 'reference' => $number,
            'note' => 'Penyesuaian: ' . $reason . ($note !== '' ? ' · ' . $note : ''),
            'actor' => $actor,
        ]);

        $pdo->prepare("UPDATE finance_adjustments SET finance_tx_id = :tx WHERE id = :id")
            ->execute([':tx' => $tx['id'], ':id' => $adjustmentId]);

        return ['id' => $adjustmentId, 'number' => $number, 'tx_number' => $tx['number']];
    });

    audit_log('FINANCE_ADJUSTMENT', 'finance.cash', (string) $result['id'],
        'Penyesuaian saldo ' . $result['number'] . ' (' . ($direction === 'IN' ? 'tambah' : 'kurang')
        . ' ' . fmt_minor((int) $amount['minor']) . ') · alasan: ' . $reason);

    return $result;
}

// --- Integrasi S7: pembayaran penjualan ----------------------------------

/**
 * Pembayaran penjualan yang sudah diterima tetapi belum tercatat di kas.
 * @return array<int,array<string,mixed>>
 */
function finance_unposted_sales_payments(): array
{
    finance_accounts_ensure_defaults();

    return db_all(
        "SELECT p.*, o.number AS order_number, o.customer_name, o.source_location
           FROM payments p
           JOIN sales_orders o ON o.id = p.doc_id
          WHERE p.doc_type = 'SALE' AND p.status = 'POSTED' AND p.direction = 'IN'
            AND p.finance_tx_id IS NULL
          ORDER BY p.pay_date ASC, p.id ASC
          LIMIT 200"
    );
}

/**
 * Catat satu pembayaran penjualan sebagai penerimaan kas (tepat satu transaksi).
 *
 * Idempoten: bila `payments.finance_tx_id` sudah terisi, tidak ada transaksi baru.
 *
 * @return array{posted:bool,tx_id:?int,tx_number:?string,amount_minor:int,account_id:int}
 */
function finance_post_sales_payment(int $paymentId, ?int $accountId = null): array
{
    $payment = db_one("SELECT * FROM payments WHERE id = :id", [':id' => $paymentId]);
    if (!$payment) {
        throw new FinanceException('Pembayaran tidak ditemukan.');
    }
    if ($payment['doc_type'] !== 'SALE' || $payment['status'] !== 'POSTED'
        || $payment['direction'] !== 'IN') {
        throw new FinanceException('Hanya pembayaran penjualan yang diterima (IN, POSTED) dapat dicatat ke kas.');
    }
    if ($payment['finance_tx_id'] !== null) {
        $existing = db_one("SELECT id, number FROM finance_transactions WHERE id = :id",
            [':id' => (int) $payment['finance_tx_id']]);

        return ['posted' => false, 'tx_id' => (int) ($existing['id'] ?? 0),
            'tx_number' => $existing['number'] ?? null,
            'amount_minor' => (int) $payment['amount_minor'], 'account_id' => 0];
    }

    $order = sales_order_find((int) $payment['doc_id']);
    if (!$order) {
        throw new FinanceException('Pesanan sumber pembayaran tidak ditemukan.');
    }

    $accountId = $accountId !== null ? (int) $accountId
        : (int) ($payment['account_id'] ?? 0);
    if ($accountId <= 0) {
        $accountId = finance_default_account_id((string) $payment['method']);
    }
    if ($accountId <= 0) {
        throw new FinanceException('Pilih akun kas penerima pembayaran ini.');
    }

    $result = db_transaction(function (PDO $pdo) use ($payment, $order, $accountId): array {
        // Guard di dalam transaksi (write-lock sudah diambil): pastikan belum terhubung.
        $check = $pdo->prepare("SELECT finance_tx_id FROM payments WHERE id = :id");
        $check->execute([':id' => (int) $payment['id']]);
        if ($check->fetchColumn() !== null) {
            throw new FinanceException('Pembayaran ini sudah dicatat ke kas.');
        }

        try {
            $tx = finance_post_transaction($pdo, [
                'trx_date' => (string) $payment['pay_date'],
                'type' => 'SALES_PAYMENT',
                'amount_minor' => (int) $payment['amount_minor'],
                'account_id' => $accountId,
                'party_name' => $order['customer_name'] !== null && $order['customer_name'] !== ''
                    ? (string) $order['customer_name'] : null,
                'source_type' => 'SALE_PAYMENT', 'source_id' => (int) $payment['id'],
                'dedupe_key' => 'SALEPAY-' . (int) $payment['id'],
                'reference' => (string) $order['number'],
                'note' => 'Pembayaran pesanan ' . $order['number']
                    . ' (' . sales_payment_method_label((string) $payment['method']) . ')',
            ]);
        } catch (Throwable $e) {
            throw $e;
        }

        $pdo->prepare("UPDATE payments SET finance_tx_id = :tx, account_id = :acct WHERE id = :id")
            ->execute([':tx' => $tx['id'], ':acct' => $accountId, ':id' => (int) $payment['id']]);

        return ['tx_id' => $tx['id'], 'tx_number' => $tx['number']];
    });

    audit_log('FINANCE_SALES_PAYMENT_POSTED', 'finance.income', (string) $payment['id'],
        'Pembayaran pesanan ' . $order['number'] . ' ' . fmt_minor((int) $payment['amount_minor'])
        . ' dicatat ke kas (' . $result['tx_number'] . ')');

    return ['posted' => true, 'tx_id' => $result['tx_id'], 'tx_number' => $result['tx_number'],
        'amount_minor' => (int) $payment['amount_minor'], 'account_id' => $accountId];
}

// --- Integrasi S8: refund ------------------------------------------------

/**
 * Refund COMPLETED yang belum punya transaksi kas.
 * Refund metode MARKETPLACE sengaja TIDAK dihitung (pengurangannya sudah tercermin
 * pada net pencairan settlement — ditangani S11).
 *
 * @return array<int,array<string,mixed>>
 */
function finance_unposted_refunds(): array
{
    finance_accounts_ensure_defaults();

    return db_all(
        "SELECT f.*, o.number AS order_number, o.customer_name
           FROM sales_refunds f
           JOIN sales_orders o ON o.id = f.order_id
          WHERE f.status = 'COMPLETED' AND f.finance_tx_id IS NULL
            AND f.method <> 'MARKETPLACE'
          ORDER BY f.refund_date ASC, f.id ASC
          LIMIT 200"
    );
}

/**
 * Catat refund COMPLETED sebagai pengeluaran kas (tepat satu transaksi).
 *
 * @return array{posted:bool,tx_id:?int,tx_number:?string,skipped:?string}
 */
function finance_post_refund(int $refundId, ?int $accountId = null): array
{
    $refund = sales_refund_find($refundId);
    if (!$refund) {
        throw new FinanceException('Refund tidak ditemukan.');
    }
    if ($refund['status'] !== 'COMPLETED') {
        return ['posted' => false, 'tx_id' => null, 'tx_number' => null,
            'skipped' => 'Refund belum selesai (status ' . refund_status_label((string) $refund['status']) . ').'];
    }
    if ($refund['method'] === 'MARKETPLACE') {
        // Tidak ada kas keluar: sudah dipotong dari net pencairan (S11).
        return ['posted' => false, 'tx_id' => null, 'tx_number' => null,
            'skipped' => 'Refund marketplace tidak membuat kas keluar — potongannya sudah tercermin pada pencairan (S11).'];
    }
    if ($refund['finance_tx_id'] !== null) {
        $existing = db_one("SELECT id, number FROM finance_transactions WHERE id = :id",
            [':id' => (int) $refund['finance_tx_id']]);

        return ['posted' => false, 'tx_id' => (int) ($existing['id'] ?? 0),
            'tx_number' => $existing['number'] ?? null, 'skipped' => null];
    }

    $accountId = $accountId !== null ? (int) $accountId : (int) ($refund['account_id'] ?? 0);
    if ($accountId <= 0) {
        $accountId = finance_default_account_id(
            $refund['method'] === 'BANK_TRANSFER' ? 'BANK_TRANSFER' : 'CASH'
        );
    }
    if ($accountId <= 0) {
        throw new FinanceException('Pilih akun kas untuk pengeluaran refund ini.');
    }

    $result = db_transaction(function (PDO $pdo) use ($refund, $accountId): array {
        $check = $pdo->prepare("SELECT finance_tx_id FROM sales_refunds WHERE id = :id");
        $check->execute([':id' => (int) $refund['id']]);
        if ($check->fetchColumn() !== null) {
            throw new FinanceException('Refund ini sudah dicatat ke kas.');
        }

        try {
            $tx = finance_post_transaction($pdo, [
                'trx_date' => (string) $refund['refund_date'],
                'type' => 'REFUND',
                'amount_minor' => (int) $refund['amount_minor'],
                'account_id' => $accountId,
                'party_name' => $refund['customer_name'] !== null && $refund['customer_name'] !== ''
                    ? (string) $refund['customer_name'] : null,
                'source_type' => 'REFUND', 'source_id' => (int) $refund['id'],
                'dedupe_key' => 'REFUND-' . (int) $refund['id'],
                'reference' => (string) $refund['number'],
                'note' => 'Refund ' . $refund['number'] . ' untuk pesanan ' . $refund['order_number'],
            ]);
        } catch (Throwable $e) {
            throw $e;
        }

        $pdo->prepare("UPDATE sales_refunds SET finance_tx_id = :tx, account_id = :acct WHERE id = :id")
            ->execute([':tx' => $tx['id'], ':acct' => $accountId, ':id' => (int) $refund['id']]);

        return ['tx_id' => $tx['id'], 'tx_number' => $tx['number']];
    });

    audit_log('FINANCE_REFUND_POSTED', 'finance.income', (string) $refund['id'],
        'Refund ' . $refund['number'] . ' ' . fmt_minor((int) $refund['amount_minor'])
        . ' dicatat sebagai kas keluar (' . $result['tx_number'] . ')');

    return ['posted' => true, 'tx_id' => $result['tx_id'], 'tx_number' => $result['tx_number'],
        'skipped' => null];
}

// --- Akun default & provisioning -----------------------------------------

function finance_accounts_ensure_defaults(): void
{
    if (finance_accounts()) {
        return;
    }
    foreach ([
        ['code' => 'KAS', 'name' => 'Kas', 'type' => 'CASH', 'sort' => 10],
        ['code' => 'BANK', 'name' => 'Bank', 'type' => 'BANK', 'sort' => 20],
    ] as $account) {
        db_exec(
            "INSERT INTO finance_accounts
                (code, name, type, opening_balance_minor, opening_date, sort_order, status,
                 is_system, created_at, updated_at)
             VALUES (:code, :name, :type, 0, :odate, :sort, 'ACTIVE', 1, :at, :at)
             ON CONFLICT(code) DO NOTHING",
            [':code' => $account['code'], ':name' => $account['name'], ':type' => $account['type'],
             ':odate' => hpp_today(), ':sort' => $account['sort'], ':at' => now()]
        );
    }
}

/** Akun default menurut metode pembayaran (hanya bila akunnya ada & aktif). */
function finance_default_account_id(string $method): int
{
    $preferred = in_array($method, ['BANK_TRANSFER', 'MARKETPLACE'], true) ? 'BANK' : 'KAS';
    $account = db_one("SELECT id FROM finance_accounts WHERE code = :c AND status = 'ACTIVE'",
        [':c' => $preferred]);
    if ($account) {
        return (int) $account['id'];
    }
    $any = db_one("SELECT id FROM finance_accounts WHERE status = 'ACTIVE' ORDER BY sort_order LIMIT 1");

    return $any ? (int) $any['id'] : 0;
}

// --- Ringkasan & laporan kecil -------------------------------------------

/**
 * Ringkasan periode: uang masuk/keluar NYATA per kelas (transfer dipisah).
 *
 * @return array{operating_in:int,funding_in:int,other_in:int,total_in:int,
 *               operating_out:int,funding_out:int,other_out:int,total_out:int,
 *               transfer_in:int,transfer_out:int}
 */
function finance_period_summary(string $from, string $to): array
{
    $rows = db_all(
        "SELECT type, direction, COALESCE(SUM(amount_minor), 0) AS total, COUNT(*) AS count
           FROM finance_transactions
          WHERE status = 'POSTED' AND trx_date >= :from AND trx_date <= :to
          GROUP BY type, direction",
        [':from' => $from, ':to' => $to]
    );

    $out = ['operating_in' => 0, 'funding_in' => 0, 'other_in' => 0, 'total_in' => 0,
        'operating_out' => 0, 'funding_out' => 0, 'other_out' => 0, 'total_out' => 0,
        'transfer_in' => 0, 'transfer_out' => 0, 'count' => 0];

    foreach ($rows as $row) {
        $type = (string) $row['type'];
        $total = (int) $row['total'];
        $out['count'] += (int) $row['count'];

        if ($type === 'TRANSFER') {
            if ($row['direction'] === 'IN') {
                $out['transfer_in'] += $total;
            } else {
                $out['transfer_out'] += $total;
            }
            continue;
        }

        $class = finance_type_class($type);
        $key = strtolower($class) . '_' . strtolower((string) $row['direction']);
        if (isset($out[$key])) {
            $out[$key] += $total;
        }
        if ($row['direction'] === 'IN') {
            $out['total_in'] += $total;
        } else {
            $out['total_out'] += $total;
        }
    }

    return $out;
}

/** Riwayat transaksi kas dengan filter. */
function finance_transaction_where(array $filters): array
{
    $where = ["t.status = 'POSTED'"];
    $params = [];

    if (($filters['q'] ?? '') !== '') {
        $where[] = '(t.number LIKE :q OR t.reference LIKE :q OR t.party_name LIKE :q OR t.note LIKE :q)';
        $params[':q'] = '%' . $filters['q'] . '%';
    }
    if (!empty($filters['account_id'])) {
        $where[] = 't.account_id = :account';
        $params[':account'] = (int) $filters['account_id'];
    }
    if (($filters['type'] ?? '') !== '' && isset(finance_transaction_types()[$filters['type']])) {
        $where[] = 't.type = :type';
        $params[':type'] = $filters['type'];
    }
    if (($filters['direction'] ?? '') !== '') {
        $where[] = 't.direction = :direction';
        $params[':direction'] = $filters['direction'];
    }
    if (($filters['from'] ?? '') !== '') {
        $where[] = 't.trx_date >= :from';
        $params[':from'] = $filters['from'];
    }
    if (($filters['to'] ?? '') !== '') {
        $where[] = 't.trx_date <= :to';
        $params[':to'] = $filters['to'];
    }

    return ['sql' => implode(' AND ', $where), 'params' => $params];
}

function finance_transaction_count(array $filters): int
{
    $where = finance_transaction_where($filters);

    return (int) db_value("SELECT COUNT(*) FROM finance_transactions t WHERE " . $where['sql'],
        $where['params']);
}

function finance_transaction_list(array $filters, int $limit = 25, int $offset = 0): array
{
    $where = finance_transaction_where($filters);
    $limit = max(1, min($limit, 200));
    $offset = max(0, $offset);

    return db_all(
        "SELECT t.*, a.name AS account_name, u.name AS created_by_name
           FROM finance_transactions t
           JOIN finance_accounts a ON a.id = t.account_id
           LEFT JOIN users u ON u.id = t.created_by
          WHERE " . $where['sql'] . "
          ORDER BY t.trx_date DESC, t.id DESC
          LIMIT $limit OFFSET $offset",
        $where['params']
    );
}

/** Riwayat uang masuk per kelas (halaman Pemasukan). */
function finance_income_list(array $filters, int $limit = 25, int $offset = 0): array
{
    $where = finance_transaction_where($filters);
    $limit = max(1, min($limit, 200));
    $offset = max(0, $offset);

    return db_all(
        "SELECT t.*, a.name AS account_name, u.name AS created_by_name
           FROM finance_transactions t
           JOIN finance_accounts a ON a.id = t.account_id
           LEFT JOIN users u ON u.id = t.created_by
           WHERE " . $where['sql'] . " AND t.direction = 'IN'
          ORDER BY t.trx_date DESC, t.id DESC
          LIMIT $limit OFFSET $offset",
        $where['params']
    );
}

/** Total saldo per jenis akun (kartu Ringkasan). */
function finance_cash_summary(): array
{
    $rows = [];
    $total = 0;
    $byType = [];
    foreach (finance_accounts() as $account) {
        $balance = finance_account_balance((int) $account['id']);
        $rows[] = $account + ['balance_minor' => $balance];
        $total += $balance;
        $type = (string) $account['type'];
        $byType[$type] = ($byType[$type] ?? 0) + $balance;
    }

    return ['accounts' => $rows, 'total_minor' => $total, 'by_type' => $byType];
}

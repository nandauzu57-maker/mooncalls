<?php
declare(strict_types=1);

class BankStatementException extends RuntimeException {}

function bank_statement_supported_banks(): array
{
    return [
        'BRI' => ['label' => 'BRI', 'supported' => true],
        'BCA' => ['label' => 'BCA', 'supported' => false],
        'MANDIRI' => ['label' => 'Bank Mandiri', 'supported' => false],
        'BNI' => ['label' => 'BNI', 'supported' => false],
        'BSI' => ['label' => 'Bank Syariah Indonesia (BSI)', 'supported' => false],
        'CIMB' => ['label' => 'CIMB Niaga', 'supported' => false],
        'BTN' => ['label' => 'BTN', 'supported' => false],
        'DANAMON' => ['label' => 'Danamon', 'supported' => false],
        'PERMATA' => ['label' => 'Permata', 'supported' => false],
        'OCBC' => ['label' => 'OCBC', 'supported' => false],
        'PANIN' => ['label' => 'Panin', 'supported' => false],
        'MAYBANK' => ['label' => 'Maybank', 'supported' => false],
        'MEGA' => ['label' => 'Bank Mega', 'supported' => false],
        'COMMONWEALTH' => ['label' => 'Commonwealth', 'supported' => false],
        'DBS' => ['label' => 'DBS', 'supported' => false],
        'UOB' => ['label' => 'UOB', 'supported' => false],
        'HSBC' => ['label' => 'HSBC', 'supported' => false],
        'JAGO' => ['label' => 'Bank Jago', 'supported' => false],
        'SEABANK' => ['label' => 'SeaBank', 'supported' => false],
        'NEO' => ['label' => 'Bank Neo Commerce', 'supported' => false],
    ];
}

function bank_statement_parse_bri_csv(string $path): array
{
    $handle = fopen($path, 'rb');
    if ($handle === false) {
        throw new BankStatementException('File CSV tidak dapat dibaca.');
    }
    $first = fgetcsv($handle, escape: '');
    if (!is_array($first)) {
        fclose($handle);
        throw new BankStatementException('File CSV kosong.');
    }
    $headers = array_map(static fn($v): string => trim((string) $v), $first);
    $required = ['TGL_TRAN', 'DESK_TRAN', 'MUTASI_DEBET', 'MUTASI_KREDIT', 'SALDO_AKHIR_MUTASI'];
    foreach ($required as $header) {
        if (!in_array($header, $headers, true)) {
            fclose($handle);
            throw new BankStatementException('Kolom BRI wajib tidak ditemukan: ' . $header);
        }
    }

    $rows = [];
    $rowNo = 1;
    while (($values = fgetcsv($handle, escape: '')) !== false) {
        $rowNo++;
        if (count($values) === 1 && trim((string) $values[0]) === '') continue;
        $assoc = [];
        foreach ($headers as $index => $header) {
            $assoc[$header] = (string) ($values[$index] ?? '');
        }
        $dateRaw = trim((string) ($assoc['TGL_TRAN'] ?? ''));
        $date = substr($dateRaw, 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || production_date($date) === null) {
            continue;
        }
        $debet = bank_statement_amount_minor((string) ($assoc['MUTASI_DEBET'] ?? '0'));
        $kredit = bank_statement_amount_minor((string) ($assoc['MUTASI_KREDIT'] ?? '0'));
        if ($debet === 0 && $kredit === 0) continue;
        if ($debet > 0 && $kredit > 0) {
            throw new BankStatementException('Baris ' . $rowNo . ' memiliki debit dan kredit sekaligus.');
        }

        $customRemark = trim((string) ($assoc['REMARK_CUSTOM'] ?? ''));
        $description = $customRemark !== ''
            ? $customRemark
            : trim((string) ($assoc['DESK_TRAN'] ?? ''));
        $reference = trim((string) ($assoc['SEQ'] ?? ''));
        $rows[] = [
            'row_no' => $rowNo,
            'transaction_date' => $date,
            'description' => $description,
            'debit_minor' => $debet,
            'credit_minor' => $kredit,
            'balance_minor' => bank_statement_amount_minor((string) ($assoc['SALDO_AKHIR_MUTASI'] ?? '0')),
            'reference' => $reference,
        ];
    }
    fclose($handle);
    if (!$rows) throw new BankStatementException('Tidak ada transaksi mutasi yang dapat dibaca.');

    return $rows;
}

function bank_statement_amount_minor(string $raw): int
{
    $text = trim(str_replace(["\u{00A0}", ' ', '"'], '', $raw));
    $text = str_replace(['Rp', 'IDR'], '', $text);
    $text = str_replace(',', '', $text);
    if ($text === '' || $text === '-' || $text === '.') return 0;
    if (preg_match('/^\.\d{1,2}$/', $text)) $text = '0' . $text;
    if (!preg_match('/^-?\d+(?:\.\d{1,2})?$/', $text)) {
        throw new BankStatementException('Nominal mutasi tidak dikenal: ' . $raw);
    }
    $negative = str_starts_with($text, '-');
    $text = ltrim($text, '-');
    [$whole, $decimal] = array_pad(explode('.', $text, 2), 2, '');
    $minor = ((int) $whole * 100) + ((int) str_pad($decimal, 2, '0'));
    return $negative ? -$minor : $minor;
}

function bank_statement_upload(array $file, int $accountId, string $bank = 'BRI'): array
{
    if ($accountId <= 0) throw new BankStatementException('Akun bank tujuan wajib dipilih.');
    $account = finance_account_find($accountId);
    if (!$account || (string) $account['type'] !== 'BANK') {
        throw new BankStatementException('Akun tujuan harus bertipe rekening bank.');
    }
    $tmp = (string) ($file['tmp_name'] ?? '');
    if ($tmp === '' || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new BankStatementException('File CSV wajib dipilih.');
    }
    $banks = bank_statement_supported_banks();
    $bank = strtoupper(trim($bank));
    if (!isset($banks[$bank])) throw new BankStatementException('Bank tidak dikenali.');
    if (empty($banks[$bank]['supported'])) {
        throw new BankStatementException('Format e-Statement ' . $banks[$bank]['label']
            . ' belum didukung. Saat ini baru BRI.');
    }
    $rows = bank_statement_parse_bri_csv($tmp);
    $now = now();
    $number = 'BST-' . gmdate('YmdHis') . '-' . substr(hash('sha256', (string) microtime(true)), 0, 6);

    return db_transaction(function (PDO $pdo) use ($number, $accountId, $bank, $file, $rows, $now): array {
        $pdo->prepare(
            "INSERT INTO bank_statement_batches
             (number, account_id, bank, file_name, status, created_by, created_at)
             VALUES (:number, :account, :bank, :file, 'STAGING', :by, :at)"
        )->execute([
            ':number' => $number, ':account' => $accountId, ':bank' => $bank,
            ':file' => (string) ($file['name'] ?? 'mutasi.csv'),
            ':by' => current_user()['id'] ?? null, ':at' => $now,
        ]);
        $batchId = (int) $pdo->lastInsertId();
        $insert = $pdo->prepare(
            "INSERT INTO bank_statement_rows
             (batch_id, row_no, transaction_date, description, debit_minor, credit_minor, balance_minor, reference, row_hash)
             VALUES (:batch, :row, :date, :description, :debit, :credit, :balance, :reference, :hash)"
        );
        foreach ($rows as $row) {
            $hash = hash('sha256', implode('|', [
                $row['transaction_date'], $row['reference'], $row['description'],
                $row['debit_minor'], $row['credit_minor'], $row['balance_minor'],
            ]));
            $insert->execute([
                ':batch' => $batchId, ':row' => $row['row_no'], ':date' => $row['transaction_date'],
                ':description' => $row['description'], ':debit' => $row['debit_minor'],
                ':credit' => $row['credit_minor'], ':balance' => $row['balance_minor'],
                ':reference' => $row['reference'], ':hash' => $hash,
            ]);
        }
        return ['id' => $batchId, 'number' => $number, 'rows' => count($rows)];
    });
}

function bank_statement_confirm(int $batchId): array
{
    return db_transaction(function (PDO $pdo) use ($batchId): array {
        $batch = $pdo->prepare("SELECT * FROM bank_statement_batches WHERE id = :id");
        $batch->execute([':id' => $batchId]);
        $batchRow = $batch->fetch();
        if (!$batchRow) throw new BankStatementException('Batch mutasi tidak ditemukan.');
        if ($batchRow['status'] !== 'STAGING') throw new BankStatementException('Batch mutasi sudah diproses.');

        $rows = $pdo->prepare("SELECT * FROM bank_statement_rows WHERE batch_id = :id ORDER BY transaction_date, id");
        $rows->execute([':id' => $batchId]);
        $posted = 0;
        $actor = current_user();
        foreach ($rows->fetchAll() as $row) {
            if ($row['finance_tx_id'] !== null) continue;
            $in = (int) $row['credit_minor'] > 0;
            $amount = $in ? (int) $row['credit_minor'] : (int) $row['debit_minor'];
            if ($amount <= 0) continue;
            $tx = finance_post_transaction($pdo, [
                'trx_date' => $row['transaction_date'],
                'type' => $in ? 'ADJUSTMENT_IN' : 'ADJUSTMENT_OUT',
                'amount_minor' => $amount,
                'account_id' => (int) $batchRow['account_id'],
                'source_type' => 'BANK_STATEMENT',
                'source_id' => (int) $row['id'],
                'dedupe_key' => 'BANK-' . (string) $row['row_hash'],
                'reference' => (string) $row['reference'],
                'note' => 'Impor mutasi BRI · ' . $row['description'],
                'actor' => $actor,
            ]);
            $pdo->prepare("UPDATE bank_statement_rows SET finance_tx_id = :tx, status = 'POSTED' WHERE id = :id")
                ->execute([':tx' => $tx['id'], ':id' => (int) $row['id']]);
            $posted++;
        }
        $pdo->prepare("UPDATE bank_statement_batches SET status = 'IMPORTED', updated_at = :at WHERE id = :id")
            ->execute([':at' => now(), ':id' => $batchId]);
        return ['posted' => $posted];
    });
}

function bank_statement_batch_find(int $batchId): ?array
{
    return db_one(
        "SELECT b.*, a.name AS account_name
           FROM bank_statement_batches b
           JOIN finance_accounts a ON a.id = b.account_id
          WHERE b.id = :id",
        [':id' => $batchId]
    );
}

function bank_statement_batch_rows(int $batchId): array
{
    return db_all(
        "SELECT * FROM bank_statement_rows WHERE batch_id = :id
          ORDER BY transaction_date, id",
        [':id' => $batchId]
    );
}

function bank_statement_batches(int $limit = 20): array
{
    return db_all(
        "SELECT b.*, a.name AS account_name,
                (SELECT COUNT(*) FROM bank_statement_rows r WHERE r.batch_id = b.id) AS rows_count
           FROM bank_statement_batches b
           JOIN finance_accounts a ON a.id = b.account_id
          ORDER BY b.created_at DESC, b.id DESC LIMIT " . max(1, min(100, $limit))
    );
}

function bank_statement_cancel_staging(int $batchId): void
{
    db_transaction(function (PDO $pdo) use ($batchId): void {
        $batch = $pdo->prepare("SELECT status FROM bank_statement_batches WHERE id = :id");
        $batch->execute([':id' => $batchId]);
        $status = $batch->fetchColumn();
        if ($status === false) throw new BankStatementException('Batch mutasi tidak ditemukan.');
        if ($status !== 'STAGING') {
            throw new BankStatementException('Hanya batch STAGING yang belum diposting yang dapat dihapus.');
        }
        $pdo->prepare("DELETE FROM bank_statement_rows WHERE batch_id = :id")
            ->execute([':id' => $batchId]);
        $pdo->prepare("DELETE FROM bank_statement_batches WHERE id = :id")
            ->execute([':id' => $batchId]);
    });
}

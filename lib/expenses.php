<?php
/**
 * MOONCALLS NEXT — PENGELUARAN (S10, schema v10).
 *
 * Aturan yang dipegang modul ini:
 *  1. SATU dokumen pengeluaran = satu nilai transaksi (amount_minor) pada SATU
 *     tanggal. Nilai transaksi BUKAN uang yang keluar.
 *  2. Kas HANYA berkurang sebesar pembayaran aktual. Setiap pembayaran =
 *     tepat satu baris `payments` (doc_type = 'EXPENSE') + tepat satu
 *     `finance_transactions` bertipe EXPENSE (OUT). Tidak ada tabel pembayaran
 *     kedua dan tidak ada jalur kas kedua.
 *  3. Dua bentuk dokumen, hanya salah satu:
 *       - tanpa rincian  → kategori (+ subkategori opsional) di header;
 *       - ber-rincian    → kategori WAJIB per item, header NULL ("Multi-kategori"),
 *                          dan Σ item = nilai transaksi (dijaga trigger database).
 *  4. Status pembayaran DITURUNKAN dari pembayaran POSTED:
 *       0 → Belum Dibayar · 0<paid<amount → Dibayar Sebagian · paid≥amount → Lunas.
 *     Tidak ada kolom status bayar yang bisa diedit.
 *  5. POSTED immutable: koreksi = void + dokumen baru. Dokumen yang sudah punya
 *     pembayaran hanya bisa dibatalkan setelah pembayarannya dibatalkan.
 *  6. CAPEX/PREPAID hanya KLASIFIKASI — tidak menambah transaksi kas apa pun.
 *  7. HPP (S6) tidak pernah membuat pengeluaran kas; Advertising dicatat manual
 *     di sini (impor advertising nanti hanya untuk analisis).
 */
declare(strict_types=1);

class ExpenseException extends RuntimeException
{
}

// --- Pilihan (konfigurasi domain) ----------------------------------------

function expense_classes(): array
{
    return [
        'OPERATING' => ['label' => 'Beban operasional', 'tone' => 'info',
            'hint' => 'Mengurangi hasil usaha pada periode ini.'],
        'CAPEX'     => ['label' => 'Pembelian aset (CAPEX)', 'tone' => 'purple',
            'hint' => 'Menjadi aset, bukan beban bulanan.'],
        'PREPAID'   => ['label' => 'Dibayar di muka', 'tone' => 'warn',
            'hint' => 'Uang keluar sekarang, manfaatnya untuk periode berikutnya.'],
    ];
}

function expense_class_label(?string $class): string
{
    $map = expense_classes();

    return $map[(string) $class]['label'] ?? (string) $class;
}

function expense_class_tone(?string $class): string
{
    $map = expense_classes();

    return $map[(string) $class]['tone'] ?? 'muted';
}

function expense_payment_methods(): array
{
    return [
        'CASH'          => 'Tunai',
        'BANK_TRANSFER' => 'Transfer bank',
        'QRIS'          => 'QRIS',
        'OTHER'         => 'Lainnya',
    ];
}

function expense_payment_method_label(?string $method): string
{
    $map = expense_payment_methods();

    return $map[(string) $method] ?? (string) $method;
}

function expense_payment_statuses(): array
{
    return [
        'UNPAID'  => ['label' => 'Belum Dibayar', 'tone' => 'warn'],
        'PARTIAL' => ['label' => 'Dibayar Sebagian', 'tone' => 'info'],
        'PAID'    => ['label' => 'Lunas', 'tone' => 'ok'],
        'VOIDED'  => ['label' => 'Dibatalkan', 'tone' => 'muted'],
    ];
}

function expense_payment_status_label(?string $status): string
{
    $map = expense_payment_statuses();

    return $map[(string) $status]['label'] ?? (string) $status;
}

function expense_payment_status_tone(?string $status): string
{
    $map = expense_payment_statuses();

    return $map[(string) $status]['tone'] ?? 'muted';
}

// --- Kategori -------------------------------------------------------------

/** Semua kategori EXPENSE (induk + sub) untuk tampilan & validasi. */
function expense_category_rows(bool $activeOnly = false): array
{
    $sql = "SELECT c.*, p.name AS parent_name, p.code AS parent_code
              FROM finance_categories c
              LEFT JOIN finance_categories p ON p.id = c.parent_id
             WHERE c.kind = 'EXPENSE'";
    if ($activeOnly) {
        $sql .= " AND c.status = 'ACTIVE'";
    }
    $sql .= " ORDER BY COALESCE(p.sort_order, c.sort_order), c.parent_id IS NOT NULL, c.sort_order, c.id";

    return db_all($sql);
}

function expense_category_parents(bool $activeOnly = true): array
{
    $rows = expense_category_rows($activeOnly);
    $out = [];
    foreach ($rows as $row) {
        if ($row['parent_id'] === null) {
            $out[] = $row;
        }
    }

    return $out;
}

function expense_subcategory_rows(?int $parentId = null, bool $activeOnly = true): array
{
    $rows = expense_category_rows($activeOnly);
    $out = [];
    foreach ($rows as $row) {
        if ($row['parent_id'] === null) {
            continue;
        }
        if ($parentId !== null && (int) $row['parent_id'] !== $parentId) {
            continue;
        }
        $out[] = $row;
    }

    return $out;
}

function expense_category_find(int $id): ?array
{
    return db_one("SELECT * FROM finance_categories WHERE id = :id AND kind = 'EXPENSE'", [':id' => $id]);
}

/** Label tampilan kategori: "Induk · Subkategori". */
function expense_category_label(?int $categoryId, ?int $subcategoryId = null): string
{
    $parent = $categoryId !== null && $categoryId > 0 ? expense_category_find($categoryId) : null;
    if (!$parent) {
        return '—';
    }
    $label = (string) $parent['name'];
    $sub = $subcategoryId !== null && $subcategoryId > 0 ? expense_category_find($subcategoryId) : null;
    if ($sub && (int) $sub['parent_id'] === (int) $parent['id']) {
        $label .= ' · ' . $sub['name'];
    }

    return $label;
}

/** Berapa dokumen/baris yang memakai kategori ini (header atau item). */
function expense_category_usage(int $categoryId): int
{
    return (int) db_value(
        "SELECT (SELECT COUNT(*) FROM finance_expenses WHERE category_id = :a OR subcategory_id = :b)
              + (SELECT COUNT(*) FROM finance_expense_items WHERE category_id = :c OR subcategory_id = :d)",
        [':a' => $categoryId, ':b' => $categoryId, ':c' => $categoryId, ':d' => $categoryId]
    );
}

/** Kode kategori baru: CAT-0001 (monoton, tidak dipakai ulang). */
function expense_next_category_code(PDO $pdo): string
{
    $stored = (int) $pdo->query("SELECT value FROM meta WHERE key = 'finance_category_seq'")->fetchColumn();
    $max = (int) $pdo->query(
        "SELECT COALESCE(MAX(CAST(SUBSTR(code, 5) AS INTEGER)), 0)
           FROM finance_categories WHERE code LIKE 'CAT-%'"
    )->fetchColumn();
    $next = max($stored, $max) + 1;

    $pdo->prepare("INSERT INTO meta (key, value) VALUES ('finance_category_seq', :v)
                   ON CONFLICT(key) DO UPDATE SET value = excluded.value")
        ->execute([':v' => (string) $next]);

    return 'CAT-' . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
}

/** Induk untuk sebuah subkategori (NULL bila kategori utama). */
function expense_category_parent_id(int $id): ?int
{
    $value = db_value("SELECT parent_id FROM finance_categories WHERE id = :id", [':id' => $id]);

    return $value === null ? null : (int) $value;
}

/**
 * Tambah/ubah kategori atau subkategori pengeluaran.
 * Tidak ada penghapusan: yang tidak dipakai bisa dinonaktifkan.
 *
 * @return int id kategori
 */
function expense_category_save(array $input, ?int $editId = null): int
{
    $name = trim((string) ($input['name'] ?? ''));
    $status = strtoupper(trim((string) ($input['status'] ?? 'ACTIVE')));
    $sort = (int) ($input['sort_order'] ?? 50);
    $parentId = (int) ($input['parent_id'] ?? 0);

    if (mb_strlen($name) < 2) {
        throw new ExpenseException('Nama kategori minimal 2 karakter.');
    }
    if (mb_strlen($name) > 60) {
        throw new ExpenseException('Nama kategori maksimal 60 karakter.');
    }
    if (!in_array($status, ['ACTIVE', 'INACTIVE'], true)) {
        throw new ExpenseException('Status kategori tidak dikenal.');
    }
    if ($sort < 0 || $sort > 999) {
        throw new ExpenseException('Urutan kategori harus 0–999.');
    }

    if ($parentId > 0) {
        $parent = expense_category_find($parentId);
        if (!$parent) {
            throw new ExpenseException('Induk kategori tidak ditemukan.');
        }
        if ($parent['parent_id'] !== null) {
            throw new ExpenseException('Subkategori hanya boleh berada di bawah kategori utama.');
        }
    }

    $existing = $editId !== null && $editId > 0 ? expense_category_find($editId) : null;
    if ($editId !== null && $editId > 0 && !$existing) {
        throw new ExpenseException('Kategori tidak ditemukan.');
    }

    // Nama tidak boleh ganda dalam satu induk (menghindari dropdown membingungkan).
    // CAST dipakai karena PDO mengikat parameter sebagai TEXT: tanpa CAST,
    // perbandingan '0' = 0 pada SQLite bernilai salah.
    $duplicate = db_one(
        "SELECT id FROM finance_categories
          WHERE kind = 'EXPENSE' AND LOWER(name) = LOWER(:name)
            AND COALESCE(parent_id, 0) = CAST(:parent AS INTEGER)
            AND (CAST(:edit AS INTEGER) = 0 OR id <> CAST(:edit2 AS INTEGER))",
        [':name' => $name, ':parent' => $parentId, ':edit' => (int) ($editId ?? 0), ':edit2' => (int) ($editId ?? 0)]
    );
    if ($duplicate) {
        throw new ExpenseException('Nama kategori "' . $name . '" sudah ada pada induk yang sama.');
    }

    $actor = current_user();
    $now = now();

    if ($existing) {
        // Memindahkan induk hanya boleh bila kategori belum dipakai transaksi.
        if ((int) ($existing['parent_id'] ?? 0) !== $parentId
            && expense_category_usage((int) $existing['id']) > 0) {
            throw new ExpenseException('Kategori ini sudah dipakai transaksi — induknya tidak boleh dipindah. '
                . 'Nonaktifkan dan buat kategori baru bila perlu.');
        }

        db_exec(
            "UPDATE finance_categories
                SET name = :name, sort_order = :sort, status = :status,
                    parent_id = CASE WHEN CAST(:parent AS INTEGER) = 0 THEN NULL
                                     ELSE CAST(:parent2 AS INTEGER) END,
                    updated_at = :now
              WHERE id = :id AND kind = 'EXPENSE'",
            [':name' => $name, ':sort' => $sort, ':status' => $status,
                ':parent' => $parentId, ':parent2' => $parentId, ':now' => $now, ':id' => (int) $existing['id']]
        );

        audit_log('FINANCE_CATEGORY_UPDATED', 'finance.expense', (string) $existing['id'],
            'Kategori pengeluaran "' . $existing['name'] . '" → "' . $name . '"'
            . ' (status ' . $existing['status'] . '→' . $status . ')');

        return (int) $existing['id'];
    }

    $id = db_transaction(function (PDO $pdo) use ($name, $status, $sort, $parentId, $now): int {
        $code = expense_next_category_code($pdo);
        $pdo->prepare(
            "INSERT INTO finance_categories
                (code, name, kind, parent_id, sort_order, status, is_system, created_at, updated_at)
             VALUES (:code, :name, 'EXPENSE', :parent, :sort, :status, 0, :created, :updated)"
        )->execute([
            ':code' => $code, ':name' => $name,
            ':parent' => $parentId > 0 ? $parentId : null,
            ':sort' => $sort, ':status' => $status, ':created' => $now, ':updated' => $now,
        ]);

        return (int) $pdo->lastInsertId();
    });

    audit_log('FINANCE_CATEGORY_CREATED', 'finance.expense', (string) $id,
        'Kategori pengeluaran baru: "' . $name . '"'
        . ($parentId > 0 ? ' (subkategori)' : ' (kategori utama)')
        . ($status === 'INACTIVE' ? ' · nonaktif' : ''));

    return $id;
}

/**
 * Validasi pasangan kategori + subkategori untuk DOKUMEN BARU:
 * keduanya harus ada, berkategori EXPENSE, AKTIF, dan sub harus anak dari induk.
 */
function expense_resolve_categories(int $categoryId, int $subcategoryId): array
{
    $category = expense_category_find($categoryId);
    if (!$category) {
        throw new ExpenseException('Kategori pengeluaran wajib dipilih.');
    }
    if ($category['status'] !== 'ACTIVE') {
        throw new ExpenseException('Kategori "' . $category['name'] . '" tidak aktif. Pilih kategori aktif.');
    }
    if ($category['parent_id'] !== null) {
        throw new ExpenseException('Pilih kategori utama, bukan subkategori.');
    }

    $subcategory = null;
    if ($subcategoryId > 0) {
        $subcategory = expense_category_find($subcategoryId);
        if (!$subcategory) {
            throw new ExpenseException('Subkategori tidak ditemukan.');
        }
        if ((int) $subcategory['parent_id'] !== (int) $category['id']) {
            throw new ExpenseException('Subkategori "' . $subcategory['name'] . '" bukan bagian dari kategori "'
                . $category['name'] . '".');
        }
        if ($subcategory['status'] !== 'ACTIVE') {
            throw new ExpenseException('Subkategori "' . $subcategory['name'] . '" tidak aktif.');
        }
    }

    return [$category, $subcategory];
}

// --- Dokumen pengeluaran --------------------------------------------------

function expense_find(int $id): ?array
{
    return db_one(
        "SELECT e.*, c.name AS category_name, c.code AS category_code,
                sc.name AS subcategory_name,
                a.name AS account_name, a.code AS account_code,
                u.name AS created_by_name,
                vu.name AS voided_by_name,
                COALESCE((SELECT SUM(p.amount_minor) FROM payments p
                           WHERE p.doc_type = 'EXPENSE' AND p.doc_id = e.id
                             AND p.status = 'POSTED'), 0) AS paid_minor,
                (SELECT COUNT(*) FROM finance_expense_items i WHERE i.expense_id = e.id) AS item_count
           FROM finance_expenses e
           LEFT JOIN finance_categories c  ON c.id  = e.category_id
           LEFT JOIN finance_categories sc ON sc.id = e.subcategory_id
           LEFT JOIN finance_accounts a    ON a.id  = e.account_id
           LEFT JOIN users u               ON u.id  = e.created_by
           LEFT JOIN users vu              ON vu.id = e.voided_by
          WHERE e.id = :id",
        [':id' => $id]
    );
}

function expense_items(int $expenseId): array
{
    return db_all(
        "SELECT i.*, c.name AS category_name, c.code AS category_code,
                sc.name AS subcategory_name
           FROM finance_expense_items i
           JOIN finance_categories c ON c.id = i.category_id
           LEFT JOIN finance_categories sc ON sc.id = i.subcategory_id
          WHERE i.expense_id = :id
          ORDER BY i.sort_order, i.id",
        [':id' => $expenseId]
    );
}

function expense_payments(int $expenseId): array
{
    return db_all(
        "SELECT p.*, a.name AS account_name, t.number AS tx_number, t.status AS tx_status
           FROM payments p
           LEFT JOIN finance_accounts a ON a.id = p.account_id
           LEFT JOIN finance_transactions t ON t.id = p.finance_tx_id
          WHERE p.doc_type = 'EXPENSE' AND p.doc_id = :id
          ORDER BY p.pay_date, p.id",
        [':id' => $expenseId]
    );
}

function expense_payment_find(int $paymentId): ?array
{
    return db_one(
        "SELECT p.*, a.name AS account_name
           FROM payments p
           LEFT JOIN finance_accounts a ON a.id = p.account_id
          WHERE p.id = :id AND p.doc_type = 'EXPENSE'",
        [':id' => $paymentId]
    );
}

/**
 * Tiga angka + status turunan.
 *
 * @return array{amount_minor:int,paid_minor:int,remaining_minor:int,status:string,label:string}
 */
function expense_figures(array $expense): array
{
    $amount = (int) $expense['amount_minor'];
    $paid = (int) $expense['paid_minor'];

    if (($expense['status'] ?? '') === 'VOIDED') {
        $status = 'VOIDED';
    } elseif ($paid <= 0) {
        $status = 'UNPAID';
    } elseif ($paid < $amount) {
        $status = 'PARTIAL';
    } else {
        $status = 'PAID';
    }

    return [
        'amount_minor'    => $amount,
        'paid_minor'      => $paid,
        'remaining_minor' => max(0, $amount - $paid),
        'status'          => $status,
        'label'           => expense_payment_status_label($status),
    ];
}

/**
 * Nominal "dibayar sekarang":
 *   kosong → lunas (seluruh nilai transaksi)
 *   "0"    → belum dibayar
 *   lainnya→ DP / sebagian (harus ≤ nilai transaksi)
 */
function expense_parse_pay_now(?string $raw, int $amountMinor): int
{
    $text = trim((string) ($raw ?? ''));
    if ($text === '') {
        return $amountMinor;
    }

    $paid = money_minor_parse($text, false);
    if (!$paid['ok']) {
        throw new ExpenseException('Nominal "dibayar sekarang" tidak valid: ' . $paid['error']);
    }
    $minor = (int) $paid['minor'];
    if ($minor < 0) {
        throw new ExpenseException('Nominal pembayaran tidak boleh negatif.');
    }
    if ($minor > $amountMinor) {
        throw new ExpenseException('Pembayaran melebihi nilai transaksi ('
            . fmt_minor($amountMinor) . ').');
    }

    return $minor;
}

/**
 * Buat dokumen pengeluaran + (bila ada) pembayaran pertama.
 *
 * Semua langkah dalam SATU transaksi: header → rincian → POSTING → pembayaran
 * → transaksi kas. Gagal di langkah mana pun = tidak ada yang tersimpan.
 *
 * @param array{expense_date:string,description:string,amount:string,expense_class:string,
 *   is_itemized?:bool,account_id:int,category_id?:int,subcategory_id?:int,party_name?:string,
 *   reference?:string,notes?:string,pay_now?:string,method?:string,pay_date:string,
 *   items?:array<int,array<string,mixed>>} $input
 * @return array{id:int,number:string,paid_minor:int}
 */
function expense_create(array $input): array
{
    $date = production_date((string) ($input['expense_date'] ?? ''));
    if ($date === null) {
        throw new ExpenseException('Tanggal transaksi wajib diisi dengan format yang benar.');
    }

    $description = trim((string) ($input['description'] ?? ''));
    if ($description === '') {
        throw new ExpenseException('Keterangan pengeluaran wajib diisi.');
    }
    if (mb_strlen($description) > 300) {
        throw new ExpenseException('Keterangan maksimal 300 karakter.');
    }

    $class = strtoupper(trim((string) ($input['expense_class'] ?? 'OPERATING')));
    if (!isset(expense_classes()[$class])) {
        throw new ExpenseException('Jenis pengeluaran tidak dikenal.');
    }

    $isItemized = !empty($input['is_itemized']);
    $accountId = (int) ($input['account_id'] ?? 0);
    $account = $accountId > 0 ? finance_account_find($accountId) : null;
    if (!$account) {
        throw new ExpenseException('Akun kas/bank wajib dipilih.');
    }
    if ($account['status'] !== 'ACTIVE') {
        throw new ExpenseException('Akun "' . $account['name'] . '" tidak aktif. Pilih akun aktif.');
    }

    $party = trim((string) ($input['party_name'] ?? ''));
    $reference = trim((string) ($input['reference'] ?? ''));
    $notes = trim((string) ($input['notes'] ?? ''));
    if (mb_strlen($party) > 120) {
        throw new ExpenseException('Nama vendor maksimal 120 karakter.');
    }
    if (mb_strlen($reference) > 80) {
        throw new ExpenseException('Referensi maksimal 80 karakter.');
    }
    if (mb_strlen($notes) > 500) {
        throw new ExpenseException('Catatan maksimal 500 karakter.');
    }

    // Nilai transaksi + bentuk dokumen.
    $categoryId = 0;
    $subcategoryId = 0;
    $items = [];
    $amountInput = trim((string) ($input['amount'] ?? ''));
    $amountMinor = 0;

    if ($isItemized) {
        $rawItems = is_array($input['items'] ?? null) ? $input['items'] : [];
        $sum = 0;
        $sort = 0;
        foreach ($rawItems as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowCategory = (int) ($row['category_id'] ?? 0);
            $rowSub = (int) ($row['subcategory_id'] ?? 0);
            $rowAmount = trim((string) ($row['amount'] ?? ''));
            $rowDesc = trim((string) ($row['description'] ?? ''));

            // Baris kosong diabaikan (form dinamis menyisakan baris kosong).
            if ($rowCategory <= 0 && $rowAmount === '' && $rowDesc === '') {
                continue;
            }
            if ($rowCategory <= 0) {
                throw new ExpenseException('Setiap rincian wajib punya kategori.');
            }
            [$category, $subcategory] = expense_resolve_categories($rowCategory, $rowSub);

            $parsed = money_minor_parse($rowAmount, false);
            if (!$parsed['ok']) {
                throw new ExpenseException('Nominal rincian "' . ($rowDesc !== '' ? $rowDesc : $category['name'])
                    . '" tidak valid: ' . $parsed['error']);
            }
            $rowMinor = (int) $parsed['minor'];
            if ($rowMinor <= 0) {
                throw new ExpenseException('Nominal setiap rincian harus lebih besar dari 0.');
            }
            if (mb_strlen($rowDesc) > 160) {
                throw new ExpenseException('Keterangan rincian maksimal 160 karakter.');
            }

            $items[] = [
                'category_id' => (int) $category['id'],
                'subcategory_id' => $subcategory ? (int) $subcategory['id'] : null,
                'description' => $rowDesc !== '' ? $rowDesc : null,
                'amount_minor' => $rowMinor,
                'sort_order' => ++$sort,
            ];
            $sum += $rowMinor;
        }

        if (!$items) {
            throw new ExpenseException('Pengeluaran ber-rincian wajib memuat minimal satu baris.');
        }
        if ($sum <= 0) {
            throw new ExpenseException('Total rincian harus lebih besar dari 0.');
        }

        // Bila nilai transaksi diketik, harus SAMA dengan total rincian.
        if ($amountInput !== '') {
            $parsed = money_minor_parse($amountInput, false);
            if (!$parsed['ok']) {
                throw new ExpenseException('Nilai transaksi tidak valid: ' . $parsed['error']);
            }
            if ((int) $parsed['minor'] !== $sum) {
                throw new ExpenseException('Total rincian (' . fmt_minor($sum)
                    . ') harus sama dengan nilai transaksi (' . fmt_minor((int) $parsed['minor']) . ').');
            }
        }
        $amountMinor = $sum;
    } else {
        $parsed = money_minor_parse($amountInput, false);
        if (!$parsed['ok']) {
            throw new ExpenseException('Nilai transaksi tidak valid: ' . $parsed['error']);
        }
        $amountMinor = (int) $parsed['minor'];
        if ($amountMinor <= 0) {
            throw new ExpenseException('Nilai transaksi harus lebih besar dari 0.');
        }

        $categoryId = (int) ($input['category_id'] ?? 0);
        $subcategoryId = (int) ($input['subcategory_id'] ?? 0);
        [$category, $subcategory] = expense_resolve_categories($categoryId, $subcategoryId);
        $categoryId = (int) $category['id'];
        $subcategoryId = $subcategory ? (int) $subcategory['id'] : 0;
    }

    // Pembayaran pertama (opsional menurut "dibayar sekarang").
    $payMinor = expense_parse_pay_now($input['pay_now'] ?? '', $amountMinor);
    $method = strtoupper(trim((string) ($input['method'] ?? 'CASH')));
    if (!isset(expense_payment_methods()[$method])) {
        throw new ExpenseException('Metode pembayaran tidak dikenal.');
    }
    $payDate = production_date((string) ($input['pay_date'] ?? ''));
    if ($payDate === null) {
        $payDate = $date;   // default: tanggal transaksi
    }
    if ($payMinor > 0 && $payDate < $date) {
        throw new ExpenseException('Tanggal pembayaran tidak boleh mendahului tanggal transaksi.');
    }

    $token = trim((string) ($input['submit_token'] ?? ''));
    $actor = current_user();
    $now = now();

    $result = db_transaction(function (PDO $pdo) use (
        $date, $description, $amountMinor, $class, $isItemized, $categoryId, $subcategoryId,
        $accountId, $party, $reference, $notes, $items, $payMinor, $method, $payDate,
        $token, $actor, $now
    ): array {
        if ($token !== '') {
            $used = $pdo->prepare("SELECT id, number FROM finance_expenses WHERE submit_token = :t");
            $used->execute([':t' => $token]);
            $existing = $used->fetch();
            if ($existing) {
                throw new ExpenseException('Pengeluaran ini sudah tersimpan (' . $existing['number']
                    . '). Muat ulang halaman agar tidak tercatat dua kali.');
            }
        }

        $number = finance_next_document_number($pdo, 'finance_expenses', 'EXP', 'finance_expense_seq');

        $pdo->prepare(
            "INSERT INTO finance_expenses
                (number, expense_date, description, amount_minor, expense_class, is_itemized,
                 category_id, subcategory_id, account_id, party_name, reference, notes,
                 status, submit_token, created_by, created_at, updated_at)
             VALUES (:number, :date, :desc, :amount, :class, :itemized,
                     :category, :subcategory, :account, :party, :reference, :notes,
                     'DRAFT', :token, :by, :created, :updated)"
        )->execute([
            ':number' => $number, ':date' => $date, ':desc' => $description,
            ':amount' => $amountMinor, ':class' => $class, ':itemized' => $isItemized ? 1 : 0,
            ':category' => $isItemized ? null : $categoryId,
            ':subcategory' => $isItemized ? null : ($subcategoryId > 0 ? $subcategoryId : null),
            ':account' => $accountId,
            ':party' => $party !== '' ? $party : null,
            ':reference' => $reference !== '' ? $reference : null,
            ':notes' => $notes !== '' ? $notes : null,
            ':token' => $token !== '' ? $token : null,
            ':by' => $actor['id'] ?? null, ':created' => $now, ':updated' => $now,
        ]);

        $expenseId = (int) $pdo->lastInsertId();

        if ($isItemized) {
            $insertItem = $pdo->prepare(
                "INSERT INTO finance_expense_items
                    (expense_id, category_id, subcategory_id, description, amount_minor, sort_order, created_at)
                 VALUES (:expense, :category, :subcategory, :desc, :amount, :sort, :created)"
            );
            foreach ($items as $item) {
                $insertItem->execute([
                    ':expense' => $expenseId, ':category' => $item['category_id'],
                    ':subcategory' => $item['subcategory_id'],
                    ':desc' => $item['description'], ':amount' => $item['amount_minor'],
                    ':sort' => $item['sort_order'], ':created' => $now,
                ]);
            }
        }

        // POSTING: trigger database memeriksa Σ item = nilai transaksi.
        $pdo->prepare("UPDATE finance_expenses SET status = 'POSTED', posted_at = :at, updated_at = :at
                        WHERE id = :id AND status = 'DRAFT'")
            ->execute([':at' => $now, ':id' => $expenseId]);

        $expenseRow = [
            'id' => $expenseId,
            'number' => $number,
            'description' => $description,
            'party_name' => $party !== '' ? $party : null,
            'amount_minor' => $amountMinor,
            'category_id' => $isItemized ? null : $categoryId,
        ];

        if ($payMinor > 0) {
            expense_insert_payment_in($pdo, $expenseRow, $payMinor, $method, $accountId,
                $payDate, '', 'Pembayaran pertama', null, $actor, $now);
        }

        return ['id' => $expenseId, 'number' => $number, 'paid_minor' => $payMinor];
    });

    audit_log('FINANCE_EXPENSE_CREATED', 'finance.expense', (string) $result['id'],
        'Pengeluaran ' . $result['number'] . ' ' . fmt_minor($amountMinor)
        . ' · ' . expense_class_label($class)
        . ' · ' . ($isItemized ? 'Multi-kategori (' . count($items) . ' rincian)'
            : expense_category_label($categoryId, $subcategoryId))
        . ($result['paid_minor'] > 0 ? ' · dibayar ' . fmt_minor($result['paid_minor'])
            : ' · belum dibayar'));

    return $result;
}

/**
 * Inti pembayaran pengeluaran — dipakai di dalam transaksi pemanggil.
 * Satu panggilan = satu baris `payments` + satu transaksi kas EXPENSE.
 *
 * @return array{payment_id:int,tx_id:int,tx_number:string}
 */
function expense_insert_payment_in(
    PDO $pdo,
    array $expense,
    int $amountMinor,
    string $method,
    int $accountId,
    string $payDate,
    string $reference,
    string $note,
    ?string $token,
    ?array $actor,
    string $now
): array {
    if ($amountMinor <= 0) {
        throw new ExpenseException('Nominal pembayaran harus lebih besar dari 0.');
    }

    $dedupe = 'EXPPAY-' . ($token !== null && $token !== '' ? $token : bin2hex(random_bytes(12)));

    $pdo->prepare(
        "INSERT INTO payments
            (doc_type, doc_id, pay_date, amount_minor, direction, method, account_id,
             reference, note, dedupe_key, status, created_by, created_at)
         VALUES ('EXPENSE', :doc, :date, :amount, 'OUT', :method, :account,
                 :reference, :note, :dedupe, 'POSTED', :by, :at)"
    )->execute([
        ':doc' => (int) $expense['id'], ':date' => $payDate, ':amount' => $amountMinor,
        ':method' => $method, ':account' => $accountId,
        ':reference' => $reference !== '' ? $reference : null,
        ':note' => $note !== '' ? $note : null,
        ':dedupe' => $dedupe, ':by' => $actor['id'] ?? null, ':at' => $now,
    ]);
    $paymentId = (int) $pdo->lastInsertId();

    // Transaksi kas: sumbernya PEMBAYARAN (bukan dokumen) sehingga satu dokumen
    // boleh punya beberapa pembayaran tanpa melanggar unique (source_type, source_id).
    $tx = finance_post_transaction($pdo, [
        'trx_date' => $payDate,
        'type' => 'EXPENSE',
        'amount_minor' => $amountMinor,
        'account_id' => $accountId,
        'party_name' => $expense['party_name'] ?? null,
        'source_type' => 'EXPENSE_PAYMENT',
        'source_id' => $paymentId,
        'dedupe_key' => 'EXPPAY-' . $paymentId,
        'reference' => (string) $expense['number'],
        'note' => 'Pembayaran ' . $expense['number'] . ' — ' . (string) $expense['description'],
        'category_id' => $expense['category_id'] ?? null,
        'actor' => $actor,
    ]);

    $pdo->prepare("UPDATE payments SET finance_tx_id = :tx WHERE id = :id")
        ->execute([':tx' => $tx['id'], ':id' => $paymentId]);

    return ['payment_id' => $paymentId, 'tx_id' => (int) $tx['id'], 'tx_number' => (string) $tx['number']];
}

/**
 * Catat pembayaran lanjutan (cicilan/pelunasan) untuk pengeluaran POSTED.
 *
 * @return array{payment_id:int,tx_id:int,tx_number:string,paid_minor:int,remaining_minor:int}
 */
function expense_add_payment(int $expenseId, array $input): array
{
    $expense = expense_find($expenseId);
    if (!$expense) {
        throw new ExpenseException('Pengeluaran tidak ditemukan.');
    }
    if ($expense['status'] !== 'POSTED') {
        throw new ExpenseException('Pengeluaran ini sudah dibatalkan — tidak bisa dibayar.');
    }

    $figures = expense_figures($expense);
    if ($figures['remaining_minor'] <= 0) {
        throw new ExpenseException('Pengeluaran ini sudah lunas (' . fmt_minor($figures['amount_minor'])
            . '). Tidak ada sisa yang perlu dibayar.');
    }

    $parsed = money_minor_parse((string) ($input['amount'] ?? ''), false);
    if (!$parsed['ok']) {
        throw new ExpenseException('Nominal pembayaran tidak valid: ' . $parsed['error']);
    }
    $amountMinor = (int) $parsed['minor'];
    if ($amountMinor <= 0) {
        throw new ExpenseException('Nominal pembayaran harus lebih besar dari 0.');
    }

    $method = strtoupper(trim((string) ($input['method'] ?? 'CASH')));
    if (!isset(expense_payment_methods()[$method])) {
        throw new ExpenseException('Metode pembayaran tidak dikenal.');
    }

    $accountId = (int) ($input['account_id'] ?? 0);
    if ($accountId <= 0) {
        $accountId = (int) $expense['account_id'];
    }
    $account = finance_account_find($accountId);
    if (!$account) {
        throw new ExpenseException('Akun pembayaran tidak ditemukan.');
    }

    $payDate = production_date((string) ($input['pay_date'] ?? ''));
    if ($payDate === null) {
        $payDate = production_date((string) $expense['expense_date']) ?? hpp_today();
    }
    if ($payDate < (string) $expense['expense_date']) {
        throw new ExpenseException('Tanggal pembayaran tidak boleh mendahului tanggal transaksi.');
    }

    $reference = trim((string) ($input['reference'] ?? ''));
    $note = trim((string) ($input['note'] ?? ''));
    if (mb_strlen($reference) > 80 || mb_strlen($note) > 300) {
        throw new ExpenseException('Referensi maksimal 80 karakter dan catatan maksimal 300 karakter.');
    }

    $token = trim((string) ($input['pay_token'] ?? ''));
    $actor = current_user();
    $now = now();

    $result = db_transaction(function (PDO $pdo) use (
        $expenseId, $expense, $amountMinor, $method, $accountId, $payDate, $reference, $note,
        $token, $actor, $now
    ): array {
        // Re-read di dalam transaksi: status & sisa bisa berubah oleh request lain.
        $lock = $pdo->prepare("SELECT status, amount_minor FROM finance_expenses WHERE id = :id");
        $lock->execute([':id' => $expenseId]);
        $row = $lock->fetch();
        if (!$row || $row['status'] !== 'POSTED') {
            throw new ExpenseException('Pengeluaran ini sudah dibatalkan — tidak bisa dibayar.');
        }

        $sum = $pdo->prepare(
            "SELECT COALESCE(SUM(amount_minor), 0) FROM payments
              WHERE doc_type = 'EXPENSE' AND doc_id = :id AND status = 'POSTED'"
        );
        $sum->execute([':id' => $expenseId]);
        $paid = (int) $sum->fetchColumn();
        $remaining = (int) $row['amount_minor'] - $paid;
        if ($remaining <= 0) {
            throw new ExpenseException('Pengeluaran ini sudah lunas. Tidak ada sisa yang perlu dibayar.');
        }
        if ($amountMinor > $remaining) {
            throw new ExpenseException('Pembayaran melebihi sisa. Sisa saat ini ' . fmt_minor($remaining) . '.');
        }

        $created = expense_insert_payment_in($pdo, $expense, $amountMinor, $method, $accountId,
            $payDate, $reference, $note, $token !== '' ? $token : null, $actor, $now);

        return [
            'payment_id' => $created['payment_id'],
            'tx_id' => $created['tx_id'],
            'tx_number' => $created['tx_number'],
            'paid_minor' => $paid + $amountMinor,
            'remaining_minor' => $remaining - $amountMinor,
        ];
    });

    audit_log('FINANCE_EXPENSE_PAYMENT', 'finance.expense', (string) $expenseId,
        'Pembayaran ' . $expense['number'] . ' ' . fmt_minor($amountMinor) . ' ('
        . expense_payment_method_label($method) . ') · ' . $result['tx_number']
        . ' · sisa ' . fmt_minor($result['remaining_minor']));

    return $result;
}

/**
 * Batalkan satu pembayaran (uang kembali ke saldo akun) dengan alasan wajib.
 * Pembayaran tetap tersimpan sebagai VOIDED (jejak audit), transaksi kas di-void.
 */
function expense_void_payment(int $paymentId, string $reason): void
{
    $reason = trim($reason);
    if ($reason === '') {
        throw new ExpenseException('Alasan pembatalan pembayaran wajib diisi.');
    }
    if (mb_strlen($reason) > 300) {
        throw new ExpenseException('Alasan pembatalan maksimal 300 karakter.');
    }

    $payment = expense_payment_find($paymentId);
    if (!$payment) {
        throw new ExpenseException('Pembayaran pengeluaran tidak ditemukan.');
    }
    if ($payment['status'] !== 'POSTED') {
        throw new ExpenseException('Pembayaran ini sudah dibatalkan.');
    }
    if ($payment['finance_tx_id'] === null) {
        throw new ExpenseException('Pembayaran ini belum tertaut ke transaksi kas.');
    }

    $expense = expense_find((int) $payment['doc_id']);

    $voided = db_transaction(function (PDO $pdo) use ($paymentId, $payment, $reason): array {
        $result = finance_void_transaction_in($pdo, (int) $payment['finance_tx_id'], $reason);

        $pdo->prepare("UPDATE payments SET status = 'VOIDED' WHERE id = :id AND status = 'POSTED'")
            ->execute([':id' => $paymentId]);

        return $result;
    });

    audit_log('FINANCE_TX_VOIDED', 'finance.expense', (string) $payment['finance_tx_id'],
        'Membatalkan transaksi ' . ($voided['tx']['number'] ?? '') . ' · pembayaran pengeluaran '
        . ($expense['number'] ?? '') . ' · alasan: ' . $reason);
    audit_log('FINANCE_EXPENSE_PAYMENT_VOIDED', 'finance.expense', (string) $payment['doc_id'],
        'Pembayaran ' . fmt_minor((int) $payment['amount_minor']) . ' pada '
        . ($expense['number'] ?? '') . ' dibatalkan · alasan: ' . $reason);
}

/**
 * Batalkan dokumen pengeluaran (POSTED → VOIDED) dengan alasan wajib.
 * Ditolak bila masih ada pembayaran POSTED — batalkan pembayarannya dulu
 * supaya kas dan dokumen tidak pernah berbeda.
 */
function expense_void(int $expenseId, string $reason): void
{
    $reason = trim($reason);
    if ($reason === '') {
        throw new ExpenseException('Alasan pembatalan wajib diisi.');
    }
    if (mb_strlen($reason) > 300) {
        throw new ExpenseException('Alasan pembatalan maksimal 300 karakter.');
    }

    $expense = expense_find($expenseId);
    if (!$expense) {
        throw new ExpenseException('Pengeluaran tidak ditemukan.');
    }
    if ($expense['status'] !== 'POSTED') {
        throw new ExpenseException('Pengeluaran ini sudah dibatalkan.');
    }
    if ((int) $expense['paid_minor'] > 0) {
        throw new ExpenseException('Pengeluaran ini sudah punya pembayaran ('
            . fmt_minor((int) $expense['paid_minor']) . '). Batalkan pembayarannya dulu, baru dokumennya.');
    }

    $actor = current_user();
    $now = now();

    $changed = db_exec(
        "UPDATE finance_expenses
            SET status = 'VOIDED', voided_at = :at, voided_by = :by, void_reason = :reason,
                updated_at = :at
          WHERE id = :id AND status = 'POSTED'",
        [':at' => $now, ':by' => $actor['id'] ?? null, ':reason' => $reason, ':id' => $expenseId]
    );
    if ($changed !== 1) {
        throw new ExpenseException('Pengeluaran ini sudah dibatalkan.');
    }

    audit_log('FINANCE_EXPENSE_VOIDED', 'finance.expense', (string) $expenseId,
        'Pengeluaran ' . $expense['number'] . ' (' . fmt_minor((int) $expense['amount_minor'])
        . ') dibatalkan · alasan: ' . $reason);
}

// --- Daftar & ringkasan ---------------------------------------------------

/** Ekspresi SQL "sudah dibayar" untuk sebuah dokumen (alias e). */
function expense_paid_sql(): string
{
    return "COALESCE((SELECT SUM(p.amount_minor) FROM payments p
                       WHERE p.doc_type = 'EXPENSE' AND p.doc_id = e.id
                         AND p.status = 'POSTED'), 0)";
}

function expense_where(array $filters): array
{
    $sql = " WHERE e.status IN ('POSTED', 'VOIDED')";
    $params = [];

    $q = trim((string) ($filters['q'] ?? ''));
    if ($q !== '') {
        $sql .= " AND (e.number LIKE :q1 OR e.description LIKE :q2
                       OR COALESCE(e.party_name, '') LIKE :q3 OR COALESCE(e.reference, '') LIKE :q4)";
        $like = '%' . $q . '%';
        $params[':q1'] = $like;
        $params[':q2'] = $like;
        $params[':q3'] = $like;
        $params[':q4'] = $like;
    }

    $categoryId = (int) ($filters['category_id'] ?? 0);
    if ($categoryId > 0) {
        $sql .= " AND (e.category_id = :cat1
                       OR EXISTS (SELECT 1 FROM finance_expense_items i
                                   WHERE i.expense_id = e.id AND i.category_id = :cat2))";
        $params[':cat1'] = $categoryId;
        $params[':cat2'] = $categoryId;
    }

    $class = strtoupper(trim((string) ($filters['class'] ?? '')));
    if (isset(expense_classes()[$class])) {
        $sql .= " AND e.expense_class = :class";
        $params[':class'] = $class;
    }

    $status = strtoupper(trim((string) ($filters['status'] ?? '')));
    $paid = expense_paid_sql();
    if ($status === 'VOIDED') {
        $sql .= " AND e.status = 'VOIDED'";
    } elseif ($status === 'PAID') {
        $sql .= " AND e.status = 'POSTED' AND " . $paid . " >= e.amount_minor";
    } elseif ($status === 'PARTIAL') {
        $sql .= " AND e.status = 'POSTED' AND " . $paid . " > 0 AND " . $paid . " < e.amount_minor";
    } elseif ($status === 'UNPAID') {
        $sql .= " AND e.status = 'POSTED' AND " . $paid . " <= 0";
    }

    $from = (string) ($filters['from'] ?? '');
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
        $sql .= " AND e.expense_date >= :from";
        $params[':from'] = $from;
    }
    $to = (string) ($filters['to'] ?? '');
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
        $sql .= " AND e.expense_date <= :to";
        $params[':to'] = $to;
    }

    return ['sql' => $sql, 'params' => $params];
}

function expense_count(array $filters): int
{
    $where = expense_where($filters);

    return (int) db_value("SELECT COUNT(*) FROM finance_expenses e" . $where['sql'], $where['params']);
}

function expense_list(array $filters, int $limit = 25, int $offset = 0): array
{
    $where = expense_where($filters);
    $limit = max(1, $limit);
    $offset = max(0, $offset);

    return db_all(
        "SELECT e.*, c.name AS category_name, sc.name AS subcategory_name,
                a.name AS account_name, u.name AS created_by_name,
                " . expense_paid_sql() . " AS paid_minor,
                (SELECT COUNT(*) FROM finance_expense_items i WHERE i.expense_id = e.id) AS item_count
           FROM finance_expenses e
           LEFT JOIN finance_categories c  ON c.id  = e.category_id
           LEFT JOIN finance_categories sc ON sc.id = e.subcategory_id
           LEFT JOIN finance_accounts a    ON a.id  = e.account_id
           LEFT JOIN users u               ON u.id  = e.created_by"
        . $where['sql'] .
        " ORDER BY e.expense_date DESC, e.id DESC
          LIMIT " . $limit . " OFFSET " . $offset,
        $where['params']
    );
}

/**
 * Ringkasan dokumen pada periode (basis TANGGAL TRANSAKSI).
 * `amount` = nilai dokumen (bukan kas); `paid` = kas yang benar-benar keluar.
 */
function expense_summary(string $from, string $to): array
{
    $row = db_one(
        "SELECT COUNT(*) AS docs,
                COALESCE(SUM(amount_minor), 0) AS amount_all,
                COALESCE(SUM(CASE WHEN expense_class = 'OPERATING' THEN amount_minor ELSE 0 END), 0) AS operating,
                COALESCE(SUM(CASE WHEN expense_class = 'CAPEX' THEN amount_minor ELSE 0 END), 0) AS capex,
                COALESCE(SUM(CASE WHEN expense_class = 'PREPAID' THEN amount_minor ELSE 0 END), 0) AS prepaid,
                COALESCE(SUM(is_itemized), 0) AS itemized_docs
           FROM finance_expenses
          WHERE status = 'POSTED' AND expense_date >= :from AND expense_date <= :to",
        [':from' => $from, ':to' => $to]
    );

    $paid = (int) db_value(
        "SELECT COALESCE(SUM(p.amount_minor), 0)
           FROM payments p
           JOIN finance_expenses e ON e.id = p.doc_id
          WHERE p.doc_type = 'EXPENSE' AND p.status = 'POSTED' AND e.status = 'POSTED'
            AND e.expense_date >= :from AND e.expense_date <= :to",
        [':from' => $from, ':to' => $to]
    );

    $unpaid = (int) db_value(
        "SELECT COUNT(*) FROM finance_expenses e
          WHERE e.status = 'POSTED' AND e.expense_date >= :from AND e.expense_date <= :to
            AND " . expense_paid_sql() . " < e.amount_minor",
        [':from' => $from, ':to' => $to]
    );

    $amountAll = (int) $row['amount_all'];

    return [
        'docs'           => (int) $row['docs'],
        'itemized_docs'  => (int) $row['itemized_docs'],
        'amount_all'     => $amountAll,
        'operating'      => (int) $row['operating'],
        'capex'          => (int) $row['capex'],
        'prepaid'        => (int) $row['prepaid'],
        'paid'           => $paid,
        'remaining'      => max(0, $amountAll - $paid),
        'unpaid_docs'    => $unpaid,
    ];
}

/**
 * Rekap per kategori: dokumen sederhana dihitung dari HEADER, dokumen
 * ber-rincian dihitung PER ITEM. Jumlah semua baris = total nilai dokumen.
 */
function expense_category_breakdown(string $from, string $to): array
{
    return db_all(
        "SELECT c.id, c.code, c.name, c.sort_order, c.status,
                SUM(x.amount_minor) AS total_minor, COUNT(*) AS lines
           FROM (
                SELECT category_id, amount_minor
                  FROM finance_expenses
                 WHERE status = 'POSTED' AND is_itemized = 0
                   AND expense_date >= :f1 AND expense_date <= :t1
                UNION ALL
                SELECT i.category_id, i.amount_minor
                  FROM finance_expense_items i
                  JOIN finance_expenses e ON e.id = i.expense_id
                 WHERE e.status = 'POSTED' AND e.is_itemized = 1
                   AND e.expense_date >= :f2 AND e.expense_date <= :t2
           ) x
           JOIN finance_categories c ON c.id = x.category_id
          GROUP BY c.id
          ORDER BY c.sort_order, c.id",
        [':f1' => $from, ':t1' => $to, ':f2' => $from, ':t2' => $to]
    );
}

/**
 * Tren bulanan (12 bulan terakhir, termasuk bulan berjalan).
 *
 * @return array<int,array{key:string,label:string,total_minor:int}>
 */
function expense_monthly_trend(int $months = 12, string $class = ''): array
{
    $months = max(1, min(36, $months));
    $start = date('Y-m-01', strtotime('-' . ($months - 1) . ' months'));

    $sql = "SELECT substr(expense_date, 1, 7) AS ym, COALESCE(SUM(amount_minor), 0) AS total
              FROM finance_expenses
             WHERE status = 'POSTED' AND expense_date >= :start";
    $params = [':start' => $start];
    if (isset(expense_classes()[strtoupper($class)])) {
        $sql .= " AND expense_class = :class";
        $params[':class'] = strtoupper($class);
    }
    $sql .= " GROUP BY ym";

    $map = [];
    foreach (db_all($sql, $params) as $row) {
        $map[(string) $row['ym']] = (int) $row['total'];
    }

    $out = [];
    for ($i = 0; $i < $months; $i++) {
        $key = date('Y-m', strtotime($start . ' +' . $i . ' months'));
        $out[] = [
            'key' => $key,
            'label' => month_label_short($key),
            'total_minor' => $map[$key] ?? 0,
        ];
    }

    return $out;
}

/** Label bulan singkat Bahasa Indonesia ("Jan", "Feb", …). */
function month_label_short(string $ym): string
{
    $names = ['01' => 'Jan', '02' => 'Feb', '03' => 'Mar', '04' => 'Apr', '05' => 'Mei',
        '06' => 'Jun', '07' => 'Jul', '08' => 'Agu', '09' => 'Sep', '10' => 'Okt',
        '11' => 'Nov', '12' => 'Des'];
    $parts = explode('-', $ym);

    return ($names[$parts[1] ?? ''] ?? ($parts[1] ?? '')) . ' ' . substr($parts[0] ?? '', 2);
}

<?php
/**
 * Domain HPP manual / referensi (S6).
 *
 * ARTI PENTING
 *  - HPP di sini adalah **angka referensi manual** yang diinput pengguna.
 *    Bukan hasil hitung bahan/BOM, bukan HPP aktual, bukan transaksi keuangan.
 *  - HPP TIDAK menulis stok dan TIDAK membuat transaksi Kas/Bank/pengeluaran.
 *  - Tabel `hpp_entries` bersifat **APPEND-ONLY**: perubahan HPP = mencatat nilai baru
 *    dengan tanggal berlaku sendiri, sehingga riwayat lama tetap utuh (tidak ada
 *    UPDATE/DELETE, dijaga trigger database).
 *
 * CARA PENENTUAN NILAI HPP SATU SKU (`hpp_resolve()`)
 *   Urutan prioritas (yang paling spesifik menang):
 *     1. BATCH + SKU tertentu
 *     2. BATCH (berlaku seluruh SKU batch)
 *     3. PRODUK + SKU tertentu
 *     4. PRODUK (berlaku seluruh SKU produk)
 *   Di dalam tingkat yang sama: `effective_date` terbesar yang ≤ tanggal acuan,
 *   lalu `id` terbesar (entri terbaru). Tanggal acuan default = hari ini.
 *
 * SNAPSHOT UNTUK PENJUALAN (S7)
 *   `hpp_snapshot_for_sale()` mengembalikan nilai + sumber + tanggal berlaku pada saat
 *   transaksi diproses. Modul Penjualan WAJIB menyimpan salinan angka itu di baris
 *   pesanan, supaya perubahan HPP sesudahnya tidak mengubah riwayat penjualan.
 */
declare(strict_types=1);

class HppException extends RuntimeException
{
}

/** Cakupan HPP yang tersedia tahap ini. */
function hpp_scopes(): array
{
    return [
        'PRODUCT' => ['label' => 'Per produk', 'tone' => 'info'],
        'BATCH'   => ['label' => 'Per batch produksi', 'tone' => 'brand'],
    ];
}

function hpp_scope_label(?string $scope): string
{
    $map = hpp_scopes();

    return $map[(string) $scope]['label'] ?? (string) $scope;
}

function hpp_scope_badge(?string $scope): string
{
    $map  = hpp_scopes();
    $meta = $map[(string) $scope] ?? ['label' => (string) $scope, 'tone' => 'muted'];

    return badge($meta['label'], $meta['tone']);
}

/**
 * Tampilan nominal HPP.
 *
 * NILAI 0 / tidak ada entri = "Belum tersedia" — bukan "biaya nol". Ini disengaja:
 * HPP 0 tidak boleh dianggap sudah punya dasar biaya (keputusan §B.7).
 */
function hpp_display(?int $minor): string
{
    if ($minor === null || $minor <= 0) {
        return 'Belum tersedia';
    }

    return fmt_minor($minor) . ' / pcs';
}

/** True bila nilai HPP benar-benar bernilai (dipakai laporan/laba kotor nanti). */
function hpp_is_available(?int $minor): bool
{
    return $minor !== null && $minor > 0;
}

/** Tanggal berlaku default (hari ini). */
function hpp_today(): string
{
    return date('Y-m-d');
}

// --- Pembacaan ------------------------------------------------------------

function hpp_entry_find(int $id): ?array
{
    return db_one(
        "SELECT h.*, u.name AS created_by_name,
                p.code AS product_code, p.name AS product_name,
                s.code AS sku_code, v.color, v.size,
                b.code AS batch_code, b.batch_date, b.completed_at
           FROM hpp_entries h
           JOIN products p ON p.id = h.product_id
           LEFT JOIN skus s ON s.id = h.sku_id
           LEFT JOIN product_variants v ON v.id = s.variant_id
           LEFT JOIN production_batches b ON b.id = h.batch_id
           LEFT JOIN users u ON u.id = h.created_by
          WHERE h.id = :id",
        [':id' => $id]
    );
}

/**
 * Seluruh entri HPP (untuk resolusi di memori — tabel ini kecil dan append-only).
 * @return array<int,array<string,mixed>>
 */
function hpp_entries_all(): array
{
    return db_all(
        "SELECT h.*, b.code AS batch_code
           FROM hpp_entries h
           LEFT JOIN production_batches b ON b.id = h.batch_id
          ORDER BY h.effective_date DESC, h.id DESC"
    );
}

/**
 * Pilih entri terbaik untuk satu SKU dari daftar entri.
 * $batchId = null → hanya entri tingkat PRODUK yang dipertimbangkan.
 *
 * @param array<int,array<string,mixed>> $entries
 */
function hpp_pick_entry(array $entries, int $skuId, int $productId, ?int $batchId, string $onDate): ?array
{
    $best      = null;
    $bestRank  = 99;

    foreach ($entries as $entry) {
        if ((int) $entry['product_id'] !== $productId) {
            continue;
        }
        // SKU: entri khusus SKU ini, atau entri berlaku untuk semua SKU produk.
        if ($entry['sku_id'] !== null && (int) $entry['sku_id'] !== $skuId) {
            continue;
        }
        // Berlaku pada tanggal acuan.
        if ((string) $entry['effective_date'] > $onDate) {
            continue;
        }

        $scope = (string) $entry['scope'];
        if ($scope === 'BATCH') {
            if ($batchId === null || (int) $entry['batch_id'] !== $batchId) {
                continue;
            }
            $rank = $entry['sku_id'] !== null ? 1 : 2;
        } else {
            $rank = $entry['sku_id'] !== null ? 3 : 4;
        }

        if ($rank < $bestRank) {
            $best     = $entry;
            $bestRank = $rank;
        }
    }

    return $best;
}

/**
 * Nilai HPP yang berlaku untuk satu SKU.
 *
 * @return array{hpp_minor:?int,entry_id:?int,scope:?string,effective_date:?string,
 *               batch_id:?int,batch_code:?string,is_sku_specific:bool,available:bool}
 */
function hpp_resolve(int $skuId, ?int $batchId = null, ?string $onDate = null): array
{
    $empty = ['hpp_minor' => null, 'entry_id' => null, 'scope' => null, 'effective_date' => null,
        'batch_id' => null, 'batch_code' => null, 'is_sku_specific' => false, 'available' => false];

    $sku = db_one("SELECT id, product_id FROM skus WHERE id = :id", [':id' => $skuId]);
    if (!$sku) {
        return $empty;
    }

    $onDate = production_date($onDate ?? '') ?? hpp_today();
    $entry  = hpp_pick_entry(hpp_entries_all(), $skuId, (int) $sku['product_id'], $batchId, $onDate);
    if ($entry === null) {
        return $empty;
    }

    $minor = (int) $entry['hpp_per_unit_minor'];

    return [
        'hpp_minor'       => $minor,
        'entry_id'        => (int) $entry['id'],
        'scope'           => (string) $entry['scope'],
        'effective_date'  => (string) $entry['effective_date'],
        'batch_id'        => $entry['batch_id'] !== null ? (int) $entry['batch_id'] : null,
        'batch_code'      => $entry['batch_code'] !== null ? (string) $entry['batch_code'] : null,
        'is_sku_specific' => $entry['sku_id'] !== null,
        'available'       => hpp_is_available($minor),
    ];
}

/**
 * Nilai HPP untuk BANYAK SKU sekaligus (satu query entri, resolusi di memori).
 * @param array<int,int> $skuRows pasangan [sku_id, product_id]
 * @return array<int,array<string,mixed>> key = sku_id
 */
function hpp_resolve_many(array $skuRows, ?string $onDate = null): array
{
    $onDate  = production_date($onDate ?? '') ?? hpp_today();
    $entries = hpp_entries_all();
    $result  = [];

    foreach ($skuRows as $row) {
        $skuId     = (int) $row['sku_id'];
        $productId = (int) $row['product_id'];
        $entry     = hpp_pick_entry($entries, $skuId, $productId, null, $onDate);

        if ($entry === null) {
            $result[$skuId] = ['hpp_minor' => null, 'entry_id' => null, 'scope' => null,
                'effective_date' => null, 'batch_code' => null, 'is_sku_specific' => false,
                'available' => false];
            continue;
        }

        $minor = (int) $entry['hpp_per_unit_minor'];
        $result[$skuId] = [
            'hpp_minor'       => $minor,
            'entry_id'        => (int) $entry['id'],
            'scope'           => (string) $entry['scope'],
            'effective_date'  => (string) $entry['effective_date'],
            'batch_code'      => $entry['batch_code'] !== null ? (string) $entry['batch_code'] : null,
            'is_sku_specific' => $entry['sku_id'] !== null,
            'available'       => hpp_is_available($minor),
        ];
    }

    return $result;
}

/**
 * Snapshot HPP untuk transaksi penjualan (S7).
 *
 * Nilai ini yang HARUS disalin ke baris pesanan saat transaksi diproses
 * (hpp_minor + entry_id + effective_date), supaya perubahan HPP berikutnya
 * tidak mengubah riwayat penjualan.
 *
 * @return array{hpp_minor:?int,entry_id:?int,effective_date:?string,scope:?string,available:bool}
 */
function hpp_snapshot_for_sale(int $skuId, ?int $batchId = null, ?string $onDate = null): array
{
    $resolved = hpp_resolve($skuId, $batchId, $onDate);

    return [
        'hpp_minor'      => $resolved['hpp_minor'],
        'entry_id'       => $resolved['entry_id'],
        'effective_date' => $resolved['effective_date'],
        'scope'          => $resolved['scope'],
        'available'      => $resolved['available'],
    ];
}

/** SKU yang belum punya HPP bernilai (dipakai penanda "belum final" di S12). */
function hpp_skus_without_value(?string $onDate = null): array
{
    return array_values(array_filter(
        hpp_sku_rows([]),
        static fn(array $row): bool => !$row['hpp']['available']
    ));
}

/**
 * HPP per batch untuk satu SKU: daftar batch tempat SKU itu diproduksi,
 * beserta HPP yang berlaku untuk konteks batch tersebut.
 *
 * Dipakai halaman detail supaya sumber HPP "produk atau batch" terlihat jelas:
 * satu SKU bisa punya HPP berbeda antar batch (dan itu bukan kesalahan).
 *
 * @return array<int,array<string,mixed>>
 */
function hpp_batches_for_sku(int $skuId): array
{
    $sku = db_one("SELECT id, product_id FROM skus WHERE id = :id", [':id' => $skuId]);
    if (!$sku) {
        return [];
    }

    $batches = db_all(
        "SELECT b.id, b.code, b.batch_date, b.status, b.completed_at
           FROM production_batches b
          WHERE b.product_id = :p
            AND (EXISTS (SELECT 1 FROM production_batch_targets t
                          WHERE t.batch_id = b.id AND t.sku_id = :s)
              OR EXISTS (SELECT 1 FROM production_receipt_items i
                           JOIN production_receipts r ON r.id = i.receipt_id
                          WHERE r.batch_id = b.id AND i.sku_id = :s2))
          ORDER BY COALESCE(b.completed_at, b.batch_date) DESC, b.id DESC",
        [':p' => (int) $sku['product_id'], ':s' => $skuId, ':s2' => $skuId]
    );

    $entries = hpp_entries_all();
    $today   = hpp_today();

    foreach ($batches as $index => $batch) {
        $entry = hpp_pick_entry($entries, $skuId, (int) $sku['product_id'], (int) $batch['id'], $today);
        $minor = $entry !== null ? (int) $entry['hpp_per_unit_minor'] : null;

        $batches[$index]['hpp_minor']      = $minor;
        $batches[$index]['available']      = hpp_is_available($minor);
        $batches[$index]['scope']          = $entry['scope'] ?? null;
        $batches[$index]['batch_specific'] = ($entry['scope'] ?? null) === 'BATCH';
        $batches[$index]['is_sku_specific'] = $entry !== null && $entry['sku_id'] !== null;
        $batches[$index]['effective_date'] = $entry['effective_date'] ?? null;
        $batches[$index]['entry_id']       = $entry['id'] ?? null;
    }

    return $batches;
}

/** True bila SKU punya minimal satu entri HPP tingkat BATCH (untuk penanda di daftar). */
function hpp_sku_has_batch_entry(int $skuId): bool
{
    return (int) db_value(
        "SELECT COUNT(*) FROM hpp_entries h
          WHERE h.scope = 'BATCH'
            AND (h.sku_id = :s OR (h.sku_id IS NULL AND h.product_id =
                 (SELECT product_id FROM skus WHERE id = :s2)))",
        [':s' => $skuId, ':s2' => $skuId]
    ) > 0;
}

// --- Penulisan (append-only) ----------------------------------------------

/**
 * Catat satu nilai HPP baru.
 *
 * @param array{product_id?:int,scope?:string,sku_id?:?int,batch_id?:?int,
 *              hpp?:string|int,effective_date?:string,note?:string} $input
 */
function hpp_entry_create(array $input): int
{
    $productId = (int) ($input['product_id'] ?? 0);
    $scope     = strtoupper(trim((string) ($input['scope'] ?? 'PRODUCT')));
    $skuId     = (int) ($input['sku_id'] ?? 0);
    $batchId   = (int) ($input['batch_id'] ?? 0);
    $note      = trim((string) ($input['note'] ?? ''));
    $date      = trim((string) ($input['effective_date'] ?? ''));

    $product = $productId > 0 ? product_find($productId) : null;
    if (!$product) {
        throw new HppException('Produk wajib dipilih dan harus terdaftar.');
    }

    /** Post HPP otomatis dari biaya batch ke hpp_entries, satu entri per SKU bagus.
     * Alokasi proporsional terhadap qty bagus tiap SKU. Hanya dipanggil untuk batch COMPLETED.
     */
    function hpp_post_automatic_batch_cost(int $batchId): array
    {
        $batch = db_one("SELECT id, code, product_id, status, completed_at FROM production_batches WHERE id = :id",
            [':id' => $batchId]);
        if (!$batch) throw new HppException('Batch produksi tidak ditemukan.');
        if ((string) $batch['status'] !== 'COMPLETED') {
            throw new HppException('HPP otomatis hanya dapat diposting untuk batch COMPLETED.');
        }

        $cost = db_one(
            "SELECT material_minor, labor_minor, overhead_minor, shipping_minor, other_minor
               FROM production_batch_costs WHERE batch_id = :id",
            [':id' => $batchId]
        );
        if (!$cost) throw new HppException('Biaya batch belum diisi.');

        $totalCost = array_sum([
            (int) $cost['material_minor'], (int) $cost['labor_minor'], (int) $cost['overhead_minor'],
            (int) $cost['shipping_minor'], (int) $cost['other_minor'],
        ]);
        if ($totalCost <= 0) throw new HppException('Total biaya batch harus lebih dari 0.');

        $items = db_all(
            "SELECT i.sku_id, SUM(i.qty_good) AS qty_good
               FROM production_receipt_items i
               JOIN production_receipts r ON r.id = i.receipt_id
              WHERE r.batch_id = :id
              GROUP BY i.sku_id HAVING SUM(i.qty_good) > 0",
            [':id' => $batchId]
        );
        $totalQty = array_sum(array_map(static fn(array $r): int => (int) $r['qty_good'], $items));
        if ($totalQty <= 0) throw new HppException('Batch tidak memiliki qty bagus untuk alokasi.');

        $result = db_transaction(function (PDO $pdo) use ($batch, $totalCost, $items, $totalQty): array {
            $posted = [];
            $used = 0;
            $now = now();
            $date = substr((string) ($batch['completed_at'] ?? hpp_today()), 0, 10);
            $count = count($items);
            foreach ($items as $index => $item) {
                $qty = (int) $item['qty_good'];
                $allocated = $index === $count - 1
                    ? $totalCost - $used
                    : (int) round(($totalCost * $qty) / $totalQty);
                $used += $allocated;
                $hppMinor = (int) round($allocated / $qty);
                $sku = (int) $item['sku_id'];
                $pdo->prepare(
                    "INSERT INTO hpp_entries
                     (scope, product_id, sku_id, batch_id, hpp_per_unit_minor, effective_date, note, created_by, created_at)
                     VALUES ('BATCH', :product, :sku, :batch, :hpp, :date,
                             :note, :by, :at)"
                )->execute([
                    ':product' => (int) $batch['product_id'], ':sku' => $sku,
                    ':batch' => (int) $batch['id'], ':hpp' => $hppMinor,
                    ':date' => $date,
                    ':note' => 'HPP otomatis biaya batch ' . $batch['code'],
                    ':by' => current_user()['id'] ?? null, ':at' => $now,
                ]);
                $posted[] = ['sku_id' => $sku, 'qty_good' => $qty,
                    'allocated_cost_minor' => $allocated, 'hpp_minor' => $hppMinor];
            }
            return $posted;
        });

        audit_log('HPP_AUTO_BATCH_POSTED', 'production.hpp', (string) $batchId,
            'Memposting HPP otomatis dari biaya batch ' . $batch['code']
            . ' untuk ' . count($result) . ' SKU.');
        return $result;
    }

    if (!array_key_exists($scope, hpp_scopes())) {
        throw new HppException('Dasar HPP tidak dikenal (pilih per produk atau per batch).');
    }

    // SKU opsional: bila diisi harus milik produk yang sama.
    $sku = null;
    if ($skuId > 0) {
        $sku = db_one(
            "SELECT s.*, v.color, v.size FROM skus s
               JOIN product_variants v ON v.id = s.variant_id
              WHERE s.id = :id",
            [':id' => $skuId]
        );
        if (!$sku) {
            throw new HppException('SKU tidak ditemukan.');
        }
        if ((int) $sku['product_id'] !== $productId) {
            throw new HppException('SKU yang dipilih bukan milik produk tersebut.');
        }
    }

    // Batch wajib untuk scope BATCH, dan harus milik produk yang sama.
    $batch = null;
    if ($scope === 'BATCH') {
        if ($batchId <= 0) {
            throw new HppException('Pilih batch produksi untuk HPP per batch.');
        }
        $batch = production_batch_find($batchId);
        if (!$batch) {
            throw new HppException('Batch produksi tidak ditemukan.');
        }
        if ((int) $batch['product_id'] !== $productId) {
            throw new HppException('Batch yang dipilih bukan milik produk tersebut.');
        }
        if ($sku !== null && !hpp_sku_in_batch((int) $sku['id'], $batchId)) {
            throw new HppException('SKU tersebut tidak diproduksi pada batch ini.');
        }
    } else {
        $batchId = 0;
    }

    // Nominal: HANYA angka bulat >= 0 (tanpa nilai negatif / format rusak).
    $parsed = money_minor_parse(is_int($input['hpp'] ?? null)
        ? (string) $input['hpp']
        : (string) ($input['hpp'] ?? ''), false);

    if (!$parsed['ok']) {
        throw new HppException((string) $parsed['error']);
    }
    $minor = (int) $parsed['minor'];
    if ($minor < 0) {
        throw new HppException('HPP tidak boleh bernilai negatif.');
    }

    $effective = production_date($date);
    if ($effective === null) {
        throw new HppException('Tanggal berlaku HPP wajib diisi dengan format tanggal yang benar.');
    }
    if ($effective > hpp_today()) {
        throw new HppException('Tanggal berlaku HPP tidak boleh melebihi hari ini.');
    }
    if (mb_strlen($note) > 500) {
        throw new HppException('Catatan maksimal 500 karakter.');
    }

    $actor = current_user();

    $id = db_transaction(function (PDO $pdo) use (
        $productId, $scope, $skuId, $batchId, $minor, $effective, $note, $actor
    ): int {
        $pdo->prepare(
            "INSERT INTO hpp_entries
                (scope, product_id, sku_id, batch_id, hpp_per_unit_minor,
                 effective_date, note, created_by, created_at)
             VALUES (:scope, :product, :sku, :batch, :hpp, :date, :note, :by, :at)"
        )->execute([
            ':scope' => $scope, ':product' => $productId,
            ':sku' => $skuId > 0 ? $skuId : null,
            ':batch' => $batchId > 0 ? $batchId : null,
            ':hpp' => $minor, ':date' => $effective,
            ':note' => $note !== '' ? $note : null,
            ':by' => $actor['id'] ?? null, ':at' => now(),
        ]);

        return (int) $pdo->lastInsertId();
    });

    $target = $sku !== null
        ? 'SKU ' . $sku['code']
        : 'seluruh SKU produk ' . $product['code'];

    audit_log('HPP_CREATED', 'production.hpp', (string) $id,
        'Mencatat HPP ' . hpp_scope_label($scope) . ' untuk ' . $target
        . ($batch ? ' · batch ' . $batch['code'] : '')
        . ': ' . fmt_minor($minor) . ' / pcs berlaku ' . $effective
        . ($note !== '' ? ' · catatan: ' . $note : ''));

    return $id;
}

/** Apakah SKU benar-benar diproduksi pada batch tersebut (target atau penerimaan)? */
function hpp_sku_in_batch(int $skuId, int $batchId): bool
{
    $inTarget = (int) db_value(
        "SELECT COUNT(*) FROM production_batch_targets WHERE batch_id = :b AND sku_id = :s",
        [':b' => $batchId, ':s' => $skuId]
    );
    if ($inTarget > 0) {
        return true;
    }

    return (int) db_value(
        "SELECT COUNT(*) FROM production_receipt_items i
           JOIN production_receipts r ON r.id = i.receipt_id
          WHERE r.batch_id = :b AND i.sku_id = :s",
        [':b' => $batchId, ':s' => $skuId]
    ) > 0;
}

// --- Daftar & riwayat -----------------------------------------------------

/**
 * Baris tabel HPP: satu baris per SKU dengan nilai HPP yang berlaku hari ini.
 *
 * @param array{q?:string,series_id?:int,product_id?:int,status?:string} $filters
 */
function hpp_sku_rows(array $filters = []): array
{
    $where  = [];
    $params = [];

    if (($filters['q'] ?? '') !== '') {
        $where[] = '(s.code LIKE :q OR p.name LIKE :q OR p.code LIKE :q
                     OR ps.name LIKE :q OR v.color LIKE :q OR v.size LIKE :q)';
        $params[':q'] = '%' . $filters['q'] . '%';
    }
    if (!empty($filters['series_id'])) {
        $where[] = 'p.series_id = :series';
        $params[':series'] = (int) $filters['series_id'];
    }
    if (!empty($filters['product_id'])) {
        $where[] = 'p.id = :product';
        $params[':product'] = (int) $filters['product_id'];
    }

    $sql = "SELECT s.id AS sku_id, s.code AS sku_code, s.product_id,
                   p.code AS product_code, p.name AS product_name,
                   ps.name AS series_name,
                   v.color, v.size
              FROM skus s
              JOIN products p ON p.id = s.product_id
              JOIN product_variants v ON v.id = s.variant_id
              LEFT JOIN product_series ps ON ps.id = p.series_id"
        . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
        . " ORDER BY ps.name COLLATE NOCASE, p.name COLLATE NOCASE,
                   v.color COLLATE NOCASE, v.size COLLATE NOCASE";

    $rows    = db_all($sql, $params);
    $onDate  = production_date($filters['on_date'] ?? '') ?? hpp_today();
    $resolved = hpp_resolve_many($rows, $onDate);

    foreach ($rows as $index => $row) {
        $rows[$index]['hpp'] = $resolved[(int) $row['sku_id']] ?? [
            'hpp_minor' => null, 'entry_id' => null, 'scope' => null,
            'effective_date' => null, 'batch_code' => null,
            'is_sku_specific' => false, 'available' => false,
        ];
    }

    $status = (string) ($filters['status'] ?? '');
    if ($status === 'available') {
        $rows = array_values(array_filter($rows, fn($r) => $r['hpp']['available']));
    } elseif ($status === 'missing') {
        $rows = array_values(array_filter($rows, fn($r) => !$r['hpp']['available']));
    }

    return $rows;
}

/**
 * Riwayat entri HPP (semua, atau difokuskan ke SKU / produk / batch) dengan filter periode.
 *
 * @param array{sku_id?:int,product_id?:int,batch_id?:int,from?:string,to?:string,q?:string} $filters
 */
function hpp_history_where(array $filters): array
{
    $where  = [];
    $params = [];

    if (!empty($filters['sku_id'])) {
        // Riwayat yang BERLAKU untuk SKU itu: entri khusus SKU + entri produk/batch
        // yang mencakup semua SKU pada produk yang sama.
        $where[] = "(h.sku_id = :sku OR (h.sku_id IS NULL AND h.product_id =
                     (SELECT product_id FROM skus WHERE id = :sku2)))";
        $params[':sku']  = (int) $filters['sku_id'];
        $params[':sku2'] = (int) $filters['sku_id'];
    }
    if (!empty($filters['product_id'])) {
        $where[] = 'h.product_id = :product';
        $params[':product'] = (int) $filters['product_id'];
    }
    if (!empty($filters['batch_id'])) {
        $where[] = 'h.batch_id = :batch';
        $params[':batch'] = (int) $filters['batch_id'];
    }
    if (($filters['q'] ?? '') !== '') {
        $where[] = '(s.code LIKE :q OR p.name LIKE :q OR b.code LIKE :q OR h.note LIKE :q)';
        $params[':q'] = '%' . $filters['q'] . '%';
    }
    if (($filters['from'] ?? '') !== '') {
        $where[] = 'h.effective_date >= :from';
        $params[':from'] = $filters['from'];
    }
    if (($filters['to'] ?? '') !== '') {
        $where[] = 'h.effective_date <= :to';
        $params[':to'] = $filters['to'];
    }

    return ['sql' => $where ? implode(' AND ', $where) : '', 'params' => $params];
}

function hpp_history_count(array $filters): int
{
    $where = hpp_history_where($filters);

    return (int) db_value(
        "SELECT COUNT(*) FROM hpp_entries h
           JOIN products p ON p.id = h.product_id
           LEFT JOIN skus s ON s.id = h.sku_id
           LEFT JOIN production_batches b ON b.id = h.batch_id"
        . ($where['sql'] !== '' ? ' WHERE ' . $where['sql'] : ''),
        $where['params']
    );
}

function hpp_history(array $filters, int $limit = 30, int $offset = 0): array
{
    $where  = hpp_history_where($filters);
    $limit  = max(1, min($limit, 200));
    $offset = max(0, $offset);

    return db_all(
        "SELECT h.*, p.code AS product_code, p.name AS product_name,
                s.code AS sku_code, v.color, v.size,
                b.code AS batch_code, b.batch_date,
                u.name AS created_by_name
           FROM hpp_entries h
           JOIN products p ON p.id = h.product_id
           LEFT JOIN skus s ON s.id = h.sku_id
           LEFT JOIN product_variants v ON v.id = s.variant_id
           LEFT JOIN production_batches b ON b.id = h.batch_id
           LEFT JOIN users u ON u.id = h.created_by"
        . ($where['sql'] !== '' ? ' WHERE ' . $where['sql'] : '')
        . " ORDER BY h.effective_date DESC, h.id DESC
            LIMIT $limit OFFSET $offset",
        $where['params']
    );
}

/** Ringkasan HPP untuk KPI halaman & dashboard. */
function hpp_overview(?string $onDate = null): array
{
    $rows = hpp_sku_rows(['on_date' => $onDate]);

    $withValue = 0;
    $missing   = 0;
    foreach ($rows as $row) {
        if ($row['hpp']['available']) {
            $withValue++;
        } else {
            $missing++;
        }
    }

    $values = array_values(array_filter(array_map(
        static fn(array $row): ?int => $row['hpp']['available'] ? (int) $row['hpp']['hpp_minor'] : null,
        $rows
    ), static fn($v) => $v !== null));

    return [
        'skus'       => count($rows),
        'with_value' => $withValue,
        'missing'    => $missing,
        'entries'    => (int) db_value("SELECT COUNT(*) FROM hpp_entries"),
        'batch_entries' => (int) db_value("SELECT COUNT(*) FROM hpp_entries WHERE scope = 'BATCH'"),
        'min'        => $values ? min($values) : null,
        'max'        => $values ? max($values) : null,
        'last_at'    => db_value("SELECT MAX(created_at) FROM hpp_entries"),
    ];
}

// --- Opsi form ------------------------------------------------------------

/** Produk yang boleh dipilih (semua produk, termasuk nonaktif — HPP tetap tercatat). */
function hpp_product_options(): array
{
    $options = [];
    foreach (db_all("SELECT id, code, name, status FROM products ORDER BY name COLLATE NOCASE") as $row) {
        $options[(int) $row['id']] = $row['name'] . ' (' . $row['code'] . ')'
            . ($row['status'] === 'ACTIVE' ? '' : ' · nonaktif');
    }

    return $options;
}

/** SKU satu produk untuk form HPP (termasuk nonaktif + label harga). */
function hpp_sku_options(int $productId): array
{
    if ($productId <= 0) {
        return [];
    }

    $options = [];
    foreach (db_all(
        "SELECT s.id, s.code, s.status, v.color, v.size
           FROM skus s JOIN product_variants v ON v.id = s.variant_id
          WHERE s.product_id = :p
          ORDER BY v.color COLLATE NOCASE, v.size COLLATE NOCASE",
        [':p' => $productId]
    ) as $row) {
        $options[(int) $row['id']] = $row['code'] . ' · '
            . ($row['color'] !== '' ? $row['color'] : '—') . ' / ' . ($row['size'] !== '' ? $row['size'] : '—')
            . ($row['status'] === 'ACTIVE' ? '' : ' · nonaktif');
    }

    return $options;
}

/** Batch satu produk (untuk HPP per batch), terbaru lebih dulu. */
function hpp_batch_options(int $productId): array
{
    if ($productId <= 0) {
        return [];
    }

    $options = [];
    foreach (db_all(
        "SELECT b.id, b.code, b.batch_date, b.status
           FROM production_batches b
          WHERE b.product_id = :p
          ORDER BY b.batch_date DESC, b.id DESC",
        [':p' => $productId]
    ) as $row) {
        $options[(int) $row['id']] = $row['code'] . ' · ' . fmt_date((string) $row['batch_date'])
            . ' · ' . production_status_label((string) $row['status']);
    }

    return $options;
}

/** Series untuk filter. */
function hpp_series_options(): array
{
    $options = [];
    foreach (db_all("SELECT id, name, code FROM product_series ORDER BY name COLLATE NOCASE") as $row) {
        $options[(int) $row['id']] = $row['name'] . ' (' . $row['code'] . ')';
    }

    return $options;
}

/** Produk untuk filter (hanya yang punya SKU). */
function hpp_filter_product_options(): array
{
    $options = [];
    foreach (db_all(
        "SELECT p.id, p.code, p.name
           FROM products p
          WHERE EXISTS (SELECT 1 FROM skus s WHERE s.product_id = p.id)
          ORDER BY p.name COLLATE NOCASE"
    ) as $row) {
        $options[(int) $row['id']] = $row['name'] . ' (' . $row['code'] . ')';
    }

    return $options;
}

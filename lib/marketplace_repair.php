<?php
/**
 * MOONCALLS NEXT — PERBAIKAN ID PESANAN MARKETPLACE (Kelompok 3, skema v19).
 *
 * ID pesanan TikTok tersimpan sebagai angka Excel → notasi ilmiah (presisi hilang).
 * Perbaikan dilakukan lewat PEMETAAN + BUKTI + PERSETUJUAN + AUDIT TRAIL
 * (marketplace_external_id_repairs) — tidak pernah menebak ID dan tidak pernah
 * mengganti ID tanpa jejak. ID lama tetap tercatat di baris pemetaan.
 */
declare(strict_types=1);

class MarketplaceRepairException extends MarketplaceException
{
}

/** True bila string ID berbentuk notasi ilmiah (presisi hilang). */
function marketplace_id_is_scientific(string $id): bool
{
    return sheet_text_is_scientific($id);
}

/** Mantissa digit dari ID ilmiah: "5.858700133594902e+17" → "5858700133594902". */
function marketplace_id_mantissa(string $id): string
{
    $id = strtolower(trim($id));
    if (!str_contains($id, 'e+')) { return preg_replace('/\D+/', '', $id) ?? ''; }
    $m = explode('e+', $id)[0];

    return str_replace('.', '', $m);
}

/** Validasi bentuk ID baru: teks angka, panjang wajar, bukan notasi ilmiah. */
function marketplace_repair_validate_new_id(string $newId): string
{
    $newId = trim($newId);
    if ($newId === '') {
        throw new MarketplaceRepairException('ID pesanan baru wajib diisi.');
    }
    if (marketplace_id_is_scientific($newId)) {
        throw new MarketplaceRepairException('ID baru tidak boleh berbentuk notasi ilmiah (presisi hilang).');
    }
    if (!preg_match('/^[A-Za-z0-9._-]{6,40}$/', $newId)) {
        throw new MarketplaceRepairException('ID pesanan hanya boleh huruf/angka/titik/strip, 6–40 karakter.');
    }

    return $newId;
}

/**
 * Daftar pesanan dengan ID berisiko + kandidat ID penuh dari baris keuangan
 * yang sudah diimpor (bukti: prefix mantissa + nominal + tanggal).
 *
 * READ-ONLY.
 */
function marketplace_repair_candidates(string $channel = 'TIKTOKSHOP'): array
{
    $orders = db_all(
        "SELECT o.id, o.number, o.external_order_id, o.order_date, o.subtotal_minor, o.qty_total,
                (SELECT COALESCE(SUM(i.qty * i.price_minor), 0) FROM sales_order_items i WHERE i.order_id = o.id) AS before_minor,
                (SELECT k.code FROM sales_order_items i JOIN skus k ON k.id = i.sku_id WHERE i.order_id = o.id LIMIT 1) AS sku_code
           FROM sales_orders o
          WHERE o.channel = :ch AND (o.external_order_id LIKE '%e+%' OR o.external_order_id LIKE '%E+%')
          ORDER BY o.id", [':ch' => $channel]
    );
    if (!$orders) { return []; }

    // ID yang sudah dipakai pesanan lain (jangan diusulkan).
    $used = [];
    foreach (db_all("SELECT external_order_id FROM sales_orders WHERE channel = :ch AND external_order_id IS NOT NULL",
        [':ch' => $channel]) as $r) {
        $used[(string) $r['external_order_id']] = true;
    }
    // ID yang sudah dipetakan (proposed/approved/applied) — tampilkan status.
    $repairs = [];
    foreach (db_all("SELECT * FROM marketplace_external_id_repairs WHERE channel = :ch
                      ORDER BY id DESC", [':ch' => $channel]) as $rp) {
        $repairs[(int) $rp['sales_order_id']][] = $rp;
    }

    $fin = db_all("SELECT * FROM marketplace_finance_rows
                    WHERE channel = :ch AND txn_class = 'ORDER'
                    ORDER BY id", [':ch' => $channel]);

    $out = [];
    foreach ($orders as $o) {
        $mant = marketplace_id_mantissa((string) $o['external_order_id']);
        $cands = [];
        foreach ($fin as $f) {
            $ref = (string) $f['external_ref'];
            // prefix 13–14 digit pertama harus sama (mantissa Excel bisa 14–16 digit)
            $prefix = substr($mant, 0, 13);
            if ($mant === '' || !str_starts_with($ref, $prefix)) { continue; }
            if (isset($used[$ref])) { continue; }
            $incomeMatch = ((int) $f['income_minor'] === (int) $o['subtotal_minor']);
            $dateMatch = ((string) $f['order_date'] === (string) $o['order_date']);
            $beforeMatch = ((int) $f['before_discount_minor'] === (int) $o['before_minor']);
            $score = ($incomeMatch ? 40 : 0) + ($dateMatch ? 30 : 0) + ($beforeMatch ? 30 : 0);
            $cands[] = [
                'new_external_id' => $ref,
                'finance_row_id' => (int) $f['id'],
                'income_match' => $incomeMatch,
                'date_match' => $dateMatch,
                'before_match' => $beforeMatch,
                'score' => $score,
                'net_minor' => (int) $f['net_minor'],
                'note' => 'prefix ' . $prefix . ' · nominal ' . ($incomeMatch ? 'cocok' : 'beda')
                    . ' · tanggal ' . ($dateMatch ? 'cocok' : 'beda')
                    . ' · harga sebelum diskon ' . ($beforeMatch ? 'cocok' : 'beda'),
            ];
        }
        usort($cands, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);
        $out[] = [
            'sales_order_id' => (int) $o['id'],
            'order_number' => (string) $o['number'],
            'old_external_id' => (string) $o['external_order_id'],
            'mantissa' => $mant,
            'order_date' => (string) $o['order_date'],
            'subtotal_minor' => (int) $o['subtotal_minor'],
            'sku_code' => (string) ($o['sku_code'] ?? ''),
            'candidates' => $cands,
            'repairs' => $repairs[(int) $o['id']] ?? [],
        ];
    }

    return $out;
}

/**
 * Ajukan usulan perbaikan ID (status PROPOSED). Tidak mengubah sales_orders.
 */
function marketplace_repair_propose(int $salesOrderId, string $newExternalId, ?array $evidence = null, string $note = ''): array
{
    $order = sales_order_find($salesOrderId);
    if (!$order) {
        throw new MarketplaceRepairException('Pesanan tidak ditemukan.');
    }
    $channel = (string) $order['channel'];
    $oldId = (string) $order['external_order_id'];
    if ($oldId === '') {
        throw new MarketplaceRepairException('Pesanan ini tidak memiliki ID eksternal untuk diperbaiki.');
    }
    $newId = marketplace_repair_validate_new_id($newExternalId);

    $clash = db_one("SELECT id, number FROM sales_orders
                      WHERE channel = :ch AND external_order_id = :ext AND id <> :id LIMIT 1",
        [':ch' => $channel, ':ext' => $newId, ':id' => $salesOrderId]);
    if ($clash) {
        throw new MarketplaceRepairException('ID "' . $newId . '" sudah dipakai pesanan ' . $clash['number'] . '.');
    }
    $dup = db_one("SELECT id FROM marketplace_external_id_repairs
                    WHERE channel = :ch AND new_external_id = :ext AND sales_order_id <> :id
                      AND status <> 'REJECTED' LIMIT 1",
        [':ch' => $channel, ':ext' => $newId, ':id' => $salesOrderId]);
    if ($dup) {
        throw new MarketplaceRepairException('ID "' . $newId . '" sudah dipetakan ke pesanan lain.');
    }

    $existing = db_one("SELECT * FROM marketplace_external_id_repairs
                         WHERE channel = :ch AND sales_order_id = :id AND old_external_id = :old",
        [':ch' => $channel, ':id' => $salesOrderId, ':old' => $oldId]);
    $actor = current_user();
    $now = now();
    $ev = json_encode($evidence ?? [], JSON_UNESCAPED_UNICODE);

    if ($existing) {
        if ((string) $existing['status'] === 'APPLIED') {
            throw new MarketplaceRepairException('Perbaikan ID pesanan ini sudah diterapkan.');
        }
        db_exec("UPDATE marketplace_external_id_repairs
                    SET new_external_id = :new, evidence_json = :ev, status = 'PROPOSED',
                        note = :n, proposed_by = :by, decided_by = NULL, decided_at = NULL,
                        created_at = created_at
                  WHERE id = :id",
            [':new' => $newId, ':ev' => $ev, ':n' => $note !== '' ? $note : null,
             ':by' => $actor['id'] ?? null, ':id' => (int) $existing['id']]);

        return ['id' => (int) $existing['id'], 'status' => 'PROPOSED', 'updated' => true];
    }

    $id = db_insert(
        "INSERT INTO marketplace_external_id_repairs
            (channel, sales_order_id, old_external_id, new_external_id, evidence_json, status,
             note, proposed_by, created_at)
         VALUES (:ch, :o, :old, :new, :ev, 'PROPOSED', :n, :by, :at)",
        [':ch' => $channel, ':o' => $salesOrderId, ':old' => $oldId, ':new' => $newId,
         ':ev' => $ev, ':n' => $note !== '' ? $note : null, ':by' => $actor['id'] ?? null, ':at' => $now]
    );

    audit_log('MARKETPLACE_ID_REPAIR_PROPOSED', 'sales.' . ($channel === 'SHOPEE' ? 'shopee' : 'tiktok'),
        (string) $id, 'Usulan perbaikan ID pesanan ' . $order['number'] . ': "' . $oldId . '" → "' . $newId . '".');

    return ['id' => $id, 'status' => 'PROPOSED', 'updated' => false];
}

/** Setujui / tolak usulan perbaikan ID (PROPOSED → APPROVED/REJECTED). */
function marketplace_repair_decide(int $repairId, string $decision, string $note = ''): void
{
    $decision = strtoupper(trim($decision));
    if (!in_array($decision, ['APPROVED', 'REJECTED'], true)) {
        throw new MarketplaceRepairException('Keputusan tidak dikenal.');
    }
    $r = db_one("SELECT * FROM marketplace_external_id_repairs WHERE id = :id", [':id' => $repairId]);
    if (!$r) {
        throw new MarketplaceRepairException('Usulan perbaikan ID tidak ditemukan.');
    }
    if ((string) $r['status'] !== 'PROPOSED') {
        throw new MarketplaceRepairException('Usulan ini sudah diputuskan (status ' . $r['status'] . ').');
    }
    $actor = current_user();
    if ($decision === 'APPROVED') {
        $clash = db_one("SELECT number FROM sales_orders WHERE channel = :ch AND external_order_id = :ext AND id <> :id LIMIT 1",
            [':ch' => $r['channel'], ':ext' => $r['new_external_id'], ':id' => (int) $r['sales_order_id']]);
        if ($clash) {
            throw new MarketplaceRepairException('ID baru sudah dipakai pesanan ' . $clash['number'] . '.');
        }
    }
    db_exec("UPDATE marketplace_external_id_repairs
                SET status = :st, note = :n, decided_by = :by, decided_at = :at
              WHERE id = :id",
        [':st' => $decision, ':n' => $note !== '' ? $note : $r['note'],
         ':by' => $actor['id'] ?? null, ':at' => now(), ':id' => $repairId]);

    audit_log('MARKETPLACE_ID_REPAIR_' . $decision, 'sales.' . ($r['channel'] === 'SHOPEE' ? 'shopee' : 'tiktok'),
        (string) $repairId, 'Usulan perbaikan ID #' . $repairId . ' (' . $r['old_external_id'] . ' → '
        . $r['new_external_id'] . ') ' . ($decision === 'APPROVED' ? 'disetujui' : 'ditolak')
        . ($note !== '' ? ' · ' . $note : ''));
}

/**
 * Terapkan perbaikan ID yang sudah DISETUJUI (APPROVED → APPLIED) ke sales_orders.
 * Satu transaksi; memeriksa ulang ID lama & bentrok ID baru. Audit log.
 */
function marketplace_repair_apply(int $repairId): array
{
    $result = db_transaction(function (PDO $pdo) use ($repairId): array {
        $st = $pdo->prepare("SELECT * FROM marketplace_external_id_repairs WHERE id = :id");
        $st->execute([':id' => $repairId]);
        $r = $st->fetch();
        if (!$r) { throw new MarketplaceRepairException('Usulan perbaikan ID tidak ditemukan.'); }
        if ((string) $r['status'] !== 'APPROVED') {
            throw new MarketplaceRepairException('Hanya usulan yang sudah disetujui yang dapat diterapkan.');
        }
        $oid = (int) $r['sales_order_id'];
        $os = $pdo->prepare("SELECT id, number, channel, external_order_id FROM sales_orders WHERE id = :id");
        $os->execute([':id' => $oid]);
        $order = $os->fetch();
        if (!$order) { throw new MarketplaceRepairException('Pesanan tidak ditemukan.'); }
        if ((string) $order['external_order_id'] !== (string) $r['old_external_id']) {
            throw new MarketplaceRepairException('ID pesanan sudah berubah sejak usulan dibuat — periksa ulang.');
        }
        $chk = $pdo->prepare("SELECT number FROM sales_orders WHERE channel = :ch AND external_order_id = :ext AND id <> :id LIMIT 1");
        $chk->execute([':ch' => $r['channel'], ':ext' => $r['new_external_id'], ':id' => $oid]);
        if ($chk->fetchColumn() !== false) {
            throw new MarketplaceRepairException('ID baru sudah dipakai pesanan lain.');
        }
        $up = $pdo->prepare("UPDATE sales_orders SET external_order_id = :new, updated_at = :at WHERE id = :id");
        $up->execute([':new' => $r['new_external_id'], ':at' => now(), ':id' => $oid]);
        if ($up->rowCount() !== 1) {
            throw new MarketplaceRepairException('Pesanan gagal diperbarui.');
        }
        $pdo->prepare("UPDATE marketplace_external_id_repairs
                          SET status = 'APPLIED', applied_at = :at
                        WHERE id = :id")->execute([':at' => now(), ':id' => $repairId]);

        return ['sales_order_id' => $oid, 'number' => (string) $order['number'],
            'channel' => (string) $r['channel'],
            'old' => (string) $r['old_external_id'], 'new' => (string) $r['new_external_id']];
    });

    audit_log('SALES_ORDER_EXTERNAL_ID_REPAIRED',
        'sales.' . ($result['channel'] === 'SHOPEE' ? 'shopee' : 'tiktok'),
        (string) $result['sales_order_id'],
        'Perbaikan ID pesanan ' . $result['number'] . ': "' . $result['old'] . '" → "' . $result['new']
        . '" (bukti dari impor keuangan; ID lama tersimpan di tabel pemetaan perbaikan).');

    return $result;
}

function marketplace_repair_list(?string $channel = null, ?string $status = null): array
{
    $where = [];
    $params = [];
    if ($channel !== null) { $where[] = 'r.channel = :ch'; $params[':ch'] = $channel; }
    if ($status !== null) { $where[] = 'r.status = :st'; $params[':st'] = strtoupper($status); }
    $sql = "SELECT r.*, o.number AS order_number, o.external_order_id AS order_external_id,
                   o.status AS order_status
              FROM marketplace_external_id_repairs r
              JOIN sales_orders o ON o.id = r.sales_order_id";
    if ($where) { $sql .= ' WHERE ' . implode(' AND ', $where); }
    $sql .= " ORDER BY r.id DESC";

    return db_all($sql, $params);
}

/**
 * Segarkan kolom tanggal historis (ship_date, complete_date, returned_qty) pada
 * baris impor PESANAN yang sudah ada — dari raw_json yang sudah tersimpan, memakai
 * alias terbaru (mis. "Delivered Time" → complete_date, "Sku Quantity of return").
 * Tidak mengubah raw_json, status baris, atau data lain.
 *
 * @return array{rows:int,ship:int,complete:int,returned:int,map:array}
 */
function marketplace_refresh_historical_fields(int $batchId): array
{
    $batch = marketplace_batch_find($batchId);
    if (!$batch) { throw new MarketplaceRepairException('Batch impor tidak ditemukan.'); }
    if ((string) $batch['kind'] !== 'ORDER') {
        throw new MarketplaceRepairException('Hanya batch pesanan yang punya kolom tanggal historis.');
    }
    $headers = json_decode((string) $batch['headers_json'], true) ?: [];
    $map = json_decode((string) $batch['column_map_json'], true) ?: [];
    if (!$headers) {
        return ['rows' => 0, 'ship' => 0, 'complete' => 0, 'returned' => 0, 'map' => $map];
    }

    $auto = marketplace_map_headers($headers, marketplace_order_fields());
    $autoMap = $auto['map'] ?? [];
    foreach (['ship_date', 'complete_date', 'returned_qty'] as $field) {
        if (($map[$field] ?? null) === null && ($autoMap[$field] ?? null) !== null) {
            $map[$field] = $autoMap[$field];
        }
    }

    $rows = db_all("SELECT id, raw_json FROM marketplace_import_rows WHERE batch_id = :b ORDER BY row_no, id",
        [':b' => $batchId]);
    $counts = ['rows' => 0, 'ship' => 0, 'complete' => 0, 'returned' => 0, 'map' => $map];

    db_transaction(function (PDO $pdo) use ($batchId, $rows, $map, &$counts): void {
        $upd = $pdo->prepare("UPDATE marketplace_import_rows
                                 SET ship_date = :sd, complete_date = :cd, returned_qty = :rq
                               WHERE id = :id");
        foreach ($rows as $row) {
            $raw = json_decode((string) $row['raw_json'], true);
            if (!is_array($raw)) { continue; }
            $v = static function (string $field) use ($raw, $map): string {
                $h = $map[$field] ?? null;
                return ($h !== null && isset($raw[$h])) ? trim((string) $raw[$h]) : '';
            };
            $ship = $v('ship_date') !== '' ? marketplace_parse_datetime($v('ship_date')) : null;
            $complete = $v('complete_date') !== '' ? marketplace_parse_datetime($v('complete_date')) : null;
            $ret = $v('returned_qty') !== '' ? marketplace_parse_qty($v('returned_qty')) : null;
            $upd->execute([':sd' => $ship, ':cd' => $complete,
                ':rq' => $ret === null ? 0 : max(0, $ret), ':id' => (int) $row['id']]);
            $counts['rows']++;
            if ($ship !== null) { $counts['ship']++; }
            if ($complete !== null) { $counts['complete']++; }
            if ($ret !== null) { $counts['returned']++; }
        }
        $pdo->prepare("UPDATE marketplace_import_batches SET column_map_json = :m WHERE id = :id")
            ->execute([':m' => json_encode($map, JSON_UNESCAPED_UNICODE), ':id' => $batchId]);
    });

    audit_log('MARKETPLACE_HISTORICAL_FIELDS_REFRESHED', 'sales.tiktok', (string) $batchId,
        'Menyegarkan field tanggal historis batch ' . $batch['number'] . ': ' . $counts['ship']
        . ' tanggal kirim, ' . $counts['complete'] . ' tanggal selesai, ' . $counts['returned']
        . ' jumlah retur (dari raw_json; tanpa mengubah data sumber).');

    return $counts;
}

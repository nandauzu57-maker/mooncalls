<?php
/**
 * MOONCALLS NEXT — LAPORAN (S12).
 *
 * Lapisan VISIBILITAS: seluruh laporan READ-ONLY. Tidak ada tabel laporan,
 * tidak ada angka tersimpan, dan tidak ada satu pun fungsi di sini yang menulis
 * data bisnis. Semua angka diturunkan dari modul sumbernya:
 *
 *   Penjualan  ← sales_orders + sales_order_items + sales_order_item_batches (snapshot HPP)
 *                + sales_refunds (COMPLETED mengurangi pendapatan; PENDING = belum final)
 *                + sales_return_inspections (hanya GOOD yang membalik HPP)
 *   Stok       ← stock_ledger (satu-satunya sumber saldo; ΣIN − ΣOUT)
 *   Produksi   ← production_batches + production_batch_targets + production_receipt_items
 *   Keuangan   ← finance_transactions (POSTED) + finance_accounts + finance_expenses
 *   Marketplace← sales_orders (kanal marketplace) + marketplace_settlements + payments
 *   Advertising← ads_import_batches/rows + finance_expenses (Marketing) untuk pembanding
 *
 * Rumus laba kotor (v2.4) — lihat report_sales_summary():
 *   revenue_kotor = subtotal − diskon header
 *   revenue_net   = revenue_kotor − refund COMPLETED
 *   hpp_net       = HPP snapshot − HPP yang dibalik retur GOOD
 *   laba_kotor    = revenue_net − hpp_net
 *   final         = tidak ada HPP hilang & tidak ada refund PENDING
 */
declare(strict_types=1);

// --- Periode & kerangka ---------------------------------------------------

function report_period_options(): array
{
    return [
        'month' => 'Bulan ini',
        'last_month' => 'Bulan lalu',
        '7d' => '7 hari terakhir',
        '30d' => '30 hari terakhir',
        'year' => 'Tahun ini',
        'all' => 'Semua data',
        'custom' => 'Rentang khusus',
    ];
}

/**
 * Periode laporan dari query string (default: bulan ini).
 *
 * @return array{key:string,label:string,from:string,to:string}
 */
function report_period(): array
{
    $options = report_period_options();
    $key = strtolower(trim((string) ($_GET['period'] ?? 'month')));
    if (!isset($options[$key])) {
        $key = 'month';
    }

    $today = hpp_today();

    switch ($key) {
        case 'last_month':
            $from = date('Y-m-01', strtotime('first day of last month'));
            $to = date('Y-m-t', strtotime('last day of last month'));
            break;
        case '7d':
            $from = date('Y-m-d', strtotime('-6 days'));
            $to = $today;
            break;
        case '30d':
            $from = date('Y-m-d', strtotime('-29 days'));
            $to = $today;
            break;
        case 'year':
            $from = date('Y-01-01');
            $to = $today;
            break;
        case 'all':
            $from = '2000-01-01';
            $to = $today;
            break;
        case 'custom':
            $rawFrom = (string) ($_GET['from'] ?? '');
            $rawTo = (string) ($_GET['to'] ?? '');
            $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawFrom) ? $rawFrom : date('Y-m-01');
            $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawTo) ? $rawTo : $today;
            break;
        default:
            $from = date('Y-m-01');
            $to = date('Y-m-t');
    }

    if ($from > $to) {
        [$from, $to] = [$to, $from];
    }

    return ['key' => $key, 'label' => (string) $options[$key], 'from' => $from, 'to' => $to];
}

/**
 * Ember waktu untuk grafik tren (harian bila ≤ 31 hari, bulanan bila lebih).
 *
 * @return array<int,array<string,string>>
 */
function report_buckets(string $from, string $to): array
{
    $start = strtotime($from . ' 00:00:00');
    $end = strtotime($to . ' 00:00:00');
    if ($start === false || $end === false || $start > $end) {
        return [];
    }

    $days = (int) floor(($end - $start) / 86400) + 1;
    $buckets = [];

    if ($days <= 31) {
        for ($ts = $start; $ts <= $end; $ts = strtotime('+1 day', $ts)) {
            $buckets[] = ['key' => date('Y-m-d', $ts), 'label' => date('d/m', $ts),
                'from' => date('Y-m-d', $ts), 'to' => date('Y-m-d', $ts)];
        }

        return $buckets;
    }

    $cursor = strtotime(date('Y-m-01', $start));
    $last = strtotime(date('Y-m-01', $end));
    while ($cursor !== false && $cursor <= $last) {
        $monthStart = date('Y-m-01', $cursor);
        $monthEnd = date('Y-m-t', $cursor);
        if ($monthStart < $from) {
            $monthStart = $from;
        }
        if ($monthEnd > $to) {
            $monthEnd = $to;
        }
        $buckets[] = ['key' => date('Y-m', $cursor), 'label' => month_label_short(date('Y-m', $cursor)),
            'from' => $monthStart, 'to' => $monthEnd];
        $cursor = strtotime('+1 month', $cursor);
    }

    return $buckets;
}

/**
 * Halaman laporan menolak POST (read-only) SEBELUM memeriksa CSRF.
 * Mencatat percobaan tulis ke audit lalu menghentikan permintaan dengan 405.
 */
function report_guard_readonly(string $module): void
{
    if (!is_post()) {
        return;
    }

    audit_log('ACCESS_DENIED', $module, '', 'Percobaan menulis (POST) ke halaman laporan read-only ditolak');

    if (!headers_sent()) {
        http_response_code(405);
        header('Allow: GET, HEAD');
    }

    render_message_page('Halaman laporan bersifat baca saja',
        'Laporan tidak bisa mengubah data. Gunakan menu modul terkait untuk mencatat transaksi.', 405);
}

// --- Filter bersama -------------------------------------------------------

/** Filter kanal penjualan yang sah. */
function report_channel_filter(): string
{
    $channel = strtoupper(trim((string) ($_GET['channel'] ?? '')));

    return isset(sales_channels()[$channel]) ? $channel : '';
}

/**
 * Fragmen WHERE untuk pesanan (alias `o`) memakai filter kanal/produk/series/SKU.
 *
 * @return array{sql:string,params:array<string,mixed>,item_filter:bool}
 */
function report_order_where(array $filters, string $alias = 'o'): array
{
    $sql = '';
    $params = [];
    $itemFilter = false;

    $channel = (string) ($filters['channel'] ?? '');
    if ($channel !== '' && isset(sales_channels()[$channel])) {
        $sql .= " AND {$alias}.channel = :r_channel";
        $params[':r_channel'] = $channel;
    }

    $series = (int) ($filters['series_id'] ?? 0);
    if ($series > 0) {
        $sql .= " AND EXISTS (SELECT 1 FROM sales_order_items ri
                                JOIN skus rs ON rs.id = ri.sku_id
                                JOIN products rp ON rp.id = rs.product_id
                               WHERE ri.order_id = {$alias}.id AND rp.series_id = :r_series)";
        $params[':r_series'] = $series;
        $itemFilter = true;
    }

    $product = (int) ($filters['product_id'] ?? 0);
    if ($product > 0) {
        $sql .= " AND EXISTS (SELECT 1 FROM sales_order_items ri
                                JOIN skus rs ON rs.id = ri.sku_id
                               WHERE ri.order_id = {$alias}.id AND rs.product_id = :r_product)";
        $params[':r_product'] = $product;
        $itemFilter = true;
    }

    $sku = (int) ($filters['sku_id'] ?? 0);
    if ($sku > 0) {
        $sql .= " AND EXISTS (SELECT 1 FROM sales_order_items ri
                               WHERE ri.order_id = {$alias}.id AND ri.sku_id = :r_sku)";
        $params[':r_sku'] = $sku;
        $itemFilter = true;
    }

    return ['sql' => $sql, 'params' => $params, 'item_filter' => $itemFilter];
}

/** Filter produk/series/SKU untuk baris penjualan (alias `i`). */
function report_line_where(array $filters): array
{
    $sql = '';
    $params = [];

    $series = (int) ($filters['series_id'] ?? 0);
    if ($series > 0) {
        $sql .= ' AND rp.series_id = :r_series';
        $params[':r_series'] = $series;
    }
    $product = (int) ($filters['product_id'] ?? 0);
    if ($product > 0) {
        $sql .= ' AND rs.product_id = :r_product';
        $params[':r_product'] = $product;
    }
    $sku = (int) ($filters['sku_id'] ?? 0);
    if ($sku > 0) {
        $sql .= ' AND ri.sku_id = :r_sku';
        $params[':r_sku'] = $sku;
    }

    return ['sql' => $sql, 'params' => $params];
}

// --- A. LAPORAN PENJUALAN -------------------------------------------------

/**
 * Ringkasan penjualan + laba kotor (rumus v2.4).
 *
 * Basis pendapatan: pesanan `is_income = 1` yang SUDAH DISERAHKAN
 * (`date(shipped_at)` dalam periode). DRAFT/CONFIRMED/PROCESSING belum diakui,
 * CANCELLED tidak dihitung, dan pesanan non-pemasukan (Owner/Endorse/Giveaway)
 * tidak pernah masuk omzet.
 *
 * @return array<string,mixed>
 */
function report_sales_summary(string $from, string $to, array $filters = []): array
{
    $where = report_order_where($filters);
    $base = " FROM sales_orders o
              WHERE o.is_income = 1 AND o.shipped_at IS NOT NULL
                AND date(o.shipped_at) BETWEEN :from AND :to" . $where['sql'];
    $params = [':from' => $from, ':to' => $to] + $where['params'];

    $row = db_one(
        "SELECT COUNT(*) AS orders,
                COALESCE(SUM(o.qty_total), 0) AS units,
                COALESCE(SUM(o.subtotal_minor), 0) AS subtotal,
                COALESCE(SUM(o.discount_minor), 0) AS discount,
                COALESCE(SUM(o.subtotal_minor - o.discount_minor), 0) AS revenue_gross,
                COALESCE(SUM(o.total_minor), 0) AS order_value,
                COALESCE(SUM(CASE WHEN o.hpp_available = 0 THEN 1 ELSE 0 END), 0) AS orders_missing_hpp
           " . $base,
        $params
    );

    // HPP dihitung dari BARIS yang benar-benar punya dasar biaya (snapshot batch),
    // bukan hanya dari pesanan yang seluruh barisnya ber-HPP. Alasannya: pesanan
    // campuran (sebagian SKU belum ber-HPP) tidak boleh menyumbang HPP Rp 0 —
    // itu akan membuat laba kotor tampak lebih besar daripada kenyataan.
    $hppRow = db_one(
        "SELECT COALESCE(SUM(ri.hpp_total_minor), 0) AS hpp_gross,
                COALESCE(SUM(CASE WHEN ri.hpp_available = 0 THEN 1 ELSE 0 END), 0) AS missing_lines
           FROM sales_order_items ri
           JOIN sales_orders o ON o.id = ri.order_id
          WHERE o.is_income = 1 AND o.shipped_at IS NOT NULL
            AND date(o.shipped_at) BETWEEN :from AND :to" . $where['sql'],
        $params
    );

    // Filter produk/Series/SKU: ringkasan dihitung dari BARIS yang cocok, karena
    // anggaran per produk tidak bisa diturunkan dari total pesanan tanpa mengarang.
    // Refund tidak dialokasikan per produk → kolom refund diisi 0 dan UI menandai
    // bahwa angka ini "sebelum refund".
    if ($where['item_filter']) {
        $line = report_line_where($filters);
        $lineParams = [':from' => $from, ':to' => $to] + $where['params'] + $line['params'];

        $lineRow = db_one(
            "SELECT COUNT(DISTINCT o.id) AS orders,
                    COALESCE(SUM(ri.qty), 0) AS units,
                    COALESCE(SUM(ri.line_total_minor), 0) AS line_revenue,
                    COALESCE(SUM(CASE WHEN o.subtotal_minor > 0
                             THEN CAST(ROUND(o.discount_minor * 1.0 * ri.line_total_minor / o.subtotal_minor) AS INTEGER)
                             ELSE 0 END), 0) AS discount_share,
                    COALESCE(SUM(ri.line_total_minor - CASE WHEN o.subtotal_minor > 0
                             THEN CAST(ROUND(o.discount_minor * 1.0 * ri.line_total_minor / o.subtotal_minor) AS INTEGER)
                             ELSE 0 END), 0) AS revenue,
                    COALESCE(SUM(COALESCE((SELECT SUM(bb.hpp_total_minor) FROM sales_order_item_batches bb
                                            WHERE bb.order_item_id = ri.id), 0)), 0) AS hpp,
                    COALESCE(SUM(CASE WHEN EXISTS (SELECT 1 FROM sales_order_item_batches bb
                                                   WHERE bb.order_item_id = ri.id AND bb.hpp_available = 0)
                                      THEN 1 ELSE 0 END), 0) AS missing_lines
               FROM sales_order_items ri
               JOIN sales_orders o ON o.id = ri.order_id
               JOIN skus rs ON rs.id = ri.sku_id
               JOIN products rp ON rp.id = rs.product_id
              WHERE o.is_income = 1 AND o.shipped_at IS NOT NULL
                AND date(o.shipped_at) BETWEEN :from AND :to" . $where['sql'] . $line['sql'],
            $lineParams
        );

        $lineRevenue = (int) ($lineRow['revenue'] ?? 0);
        $lineHpp = (int) ($lineRow['hpp'] ?? 0);
        $missing = (int) ($lineRow['missing_lines'] ?? 0);
        $final = $missing === 0;

        return [
            'orders' => (int) ($lineRow['orders'] ?? 0),
            'units' => (int) ($lineRow['units'] ?? 0),
            'subtotal_minor' => (int) ($lineRow['line_revenue'] ?? 0),
            'discount_minor' => (int) ($lineRow['discount_share'] ?? 0),
            'revenue_gross_minor' => $lineRevenue,
            'order_value_minor' => $lineRevenue,
            'refund_completed_minor' => 0,
            'refund_completed_docs' => 0,
            'refund_pending_minor' => 0,
            'revenue_net_minor' => $lineRevenue,
            'hpp_gross_minor' => $lineHpp,
            'hpp_reversed_minor' => 0,
            'hpp_net_minor' => $lineHpp,
            'gross_profit_minor' => $lineRevenue - $lineHpp,
            'gross_margin' => $lineRevenue > 0 ? ($lineRevenue - $lineHpp) / $lineRevenue : null,
            'qty_good_returned' => 0,
            'qty_bad_returned' => 0,
            'orders_missing_hpp' => $missing,
            'returns_without_refund' => 0,
            'final' => $final,
            'final_reasons' => $final ? [] : [$missing . ' baris tanpa HPP snapshot'],
            'item_filter' => true,
        ];
    }

    // Refund (uang) — COMPLETED mengurangi pendapatan; PENDING belum.
    $refundRow = db_one(
        "SELECT COALESCE(SUM(CASE WHEN f.status = 'COMPLETED' THEN f.amount_minor ELSE 0 END), 0) AS completed,
                COALESCE(SUM(CASE WHEN f.status = 'PENDING' THEN f.amount_minor ELSE 0 END), 0) AS pending,
                COALESCE(SUM(CASE WHEN f.status = 'COMPLETED' THEN 1 ELSE 0 END), 0) AS completed_docs
           FROM sales_refunds f
           JOIN sales_orders o ON o.id = f.order_id
          WHERE o.is_income = 1
            AND f.refund_date BETWEEN :from AND :to" . $where['sql'],
        $params
    );

    // HPP yang dibalik: HANYA barang retur GOOD (snapshot penjualan asli).
    $reverseRow = db_one(
        "SELECT COALESCE(SUM(ins.hpp_total_minor), 0) AS reversed,
                COALESCE(SUM(CASE WHEN ins.hpp_available = 0 THEN 1 ELSE 0 END), 0) AS missing,
                COALESCE(SUM(ins.qty), 0) AS qty_good
           FROM sales_return_inspections ins
           JOIN sales_return_items ri ON ri.id = ins.return_item_id
           JOIN sales_returns r ON r.id = ri.return_id
           JOIN sales_orders o ON o.id = r.order_id
          WHERE ins.condition_code = 'GOOD' AND r.status <> 'CANCELLED'
            AND r.return_date BETWEEN :from AND :to" . $where['sql'],
        $params
    );

    // Retur (barang kembali) yang belum punya refund COMPLETED → laporan belum final.
    $returnPending = db_one(
        "SELECT COUNT(*) AS docs
           FROM sales_returns r
           JOIN sales_orders o ON o.id = r.order_id
          WHERE r.status <> 'CANCELLED'
            AND r.return_date BETWEEN :from AND :to
            AND NOT EXISTS (SELECT 1 FROM sales_refunds f
                             WHERE f.return_id = r.id AND f.status = 'COMPLETED')" . $where['sql'],
        $params
    );

    // Barang retur DEFECTIVE/REJECTED (tidak membalik HPP) — untuk keterangan.
    $badReturn = db_one(
        "SELECT COALESCE(SUM(ins.qty), 0) AS qty
           FROM sales_return_inspections ins
           JOIN sales_return_items ri ON ri.id = ins.return_item_id
           JOIN sales_returns r ON r.id = ri.return_id
           JOIN sales_orders o ON o.id = r.order_id
          WHERE ins.condition_code IN ('DEFECTIVE', 'REJECTED') AND r.status <> 'CANCELLED'
            AND r.return_date BETWEEN :from AND :to" . $where['sql'],
        $params
    );

    $revenueGross = (int) ($row['revenue_gross'] ?? 0);
    $refundCompleted = (int) ($refundRow['completed'] ?? 0);
    $refundPending = (int) ($refundRow['pending'] ?? 0);
    $hppGross = (int) ($hppRow['hpp_gross'] ?? 0);
    $hppReversed = (int) ($reverseRow['reversed'] ?? 0);
    $hppNet = $hppGross - $hppReversed;

    $revenueNet = $revenueGross - $refundCompleted;
    $grossProfit = $revenueNet - $hppNet;

    $missingHppOrders = (int) ($row['orders_missing_hpp'] ?? 0);
    $missingHppLines = (int) ($hppRow['missing_lines'] ?? 0);
    $missingHppReturns = (int) ($reverseRow['missing'] ?? 0);

    $returnsWithoutRefund = (int) ($returnPending['docs'] ?? 0);

    $final = $missingHppOrders === 0 && $missingHppReturns === 0
        && $refundPending === 0 && $returnsWithoutRefund === 0;
    $reasons = [];
    if ($missingHppOrders > 0) {
        $reasons[] = $missingHppOrders . ' pesanan belum punya HPP snapshot';
    }
    if ($missingHppReturns > 0) {
        $reasons[] = $missingHppReturns . ' baris retur GOOD tanpa HPP';
    }
    if ($refundPending > 0) {
        $reasons[] = 'ada refund yang masih menunggu diselesaikan';
    }
    if ($returnsWithoutRefund > 0) {
        $reasons[] = $returnsWithoutRefund . ' retur belum punya refund selesai';
    }

    return [
        'orders' => (int) ($row['orders'] ?? 0),
        'units' => (int) ($row['units'] ?? 0),
        'subtotal_minor' => (int) ($row['subtotal'] ?? 0),
        'discount_minor' => (int) ($row['discount'] ?? 0),
        'revenue_gross_minor' => $revenueGross,
        'order_value_minor' => (int) ($row['order_value'] ?? 0),
        'refund_completed_minor' => $refundCompleted,
        'refund_completed_docs' => (int) ($refundRow['completed_docs'] ?? 0),
        'refund_pending_minor' => $refundPending,
        'revenue_net_minor' => $revenueNet,
        'hpp_gross_minor' => $hppGross,
        'hpp_reversed_minor' => $hppReversed,
        'hpp_net_minor' => $hppNet,
        'gross_profit_minor' => $grossProfit,
        'gross_margin' => $revenueNet > 0 ? $grossProfit / $revenueNet : null,
        'qty_good_returned' => (int) ($reverseRow['qty_good'] ?? 0),
        'qty_bad_returned' => (int) ($badReturn['qty'] ?? 0),
        'orders_missing_hpp' => $missingHppOrders,
        'lines_missing_hpp' => $missingHppLines,
        'returns_without_refund' => $returnsWithoutRefund,
        'final' => $final,
        'final_reasons' => $reasons,
        'item_filter' => $where['item_filter'],
    ];
}

/** Rekap per kanal (offline vs marketplace) untuk periode yang sama. */
function report_sales_by_channel(string $from, string $to, array $filters = []): array
{
    $out = [];
    foreach (sales_channels() as $code => $meta) {
        $summary = report_sales_summary($from, $to, ['channel' => $code] + $filters);
        $out[$code] = $summary + ['label' => $meta['label']];
    }

    return $out;
}

/** Daftar pesanan yang diakui pada periode. */
function report_sales_orders(string $from, string $to, array $filters = [], int $limit = 20, int $offset = 0): array
{
    $where = report_order_where($filters);
    $params = [':from' => $from, ':to' => $to] + $where['params'];
    $limit = max(1, min(100, $limit));
    $offset = max(0, $offset);

    return db_all(
        "SELECT o.*,
                COALESCE((SELECT SUM(f.amount_minor) FROM sales_refunds f
                           WHERE f.order_id = o.id AND f.status = 'COMPLETED'), 0) AS refund_minor,
                COALESCE((SELECT SUM(f.amount_minor) FROM sales_refunds f
                           WHERE f.order_id = o.id AND f.status = 'PENDING'), 0) AS refund_pending_minor,
                COALESCE((SELECT SUM(ins.hpp_total_minor) FROM sales_return_inspections ins
                            JOIN sales_return_items ri ON ri.id = ins.return_item_id
                            JOIN sales_returns r ON r.id = ri.return_id
                           WHERE r.order_id = o.id AND ins.condition_code = 'GOOD'
                             AND r.status <> 'CANCELLED'), 0) AS hpp_reversed_minor
           FROM sales_orders o
          WHERE o.is_income = 1 AND o.shipped_at IS NOT NULL
            AND date(o.shipped_at) BETWEEN :from AND :to" . $where['sql'] . "
          ORDER BY date(o.shipped_at) DESC, o.id DESC
          LIMIT $limit OFFSET $offset",
        $params
    );
}

function report_sales_order_count(string $from, string $to, array $filters = []): int
{
    $where = report_order_where($filters);
    $params = [':from' => $from, ':to' => $to] + $where['params'];

    return (int) db_value(
        "SELECT COUNT(*) FROM sales_orders o
          WHERE o.is_income = 1 AND o.shipped_at IS NOT NULL
            AND date(o.shipped_at) BETWEEN :from AND :to" . $where['sql'],
        $params
    );
}

/**
 * Rekap per produk. Diskon header dialokasikan PRO-RATA per baris
 * (bukan dikarang), sedangkan refund tidak dialokasikan per produk —
 * karena itu tabel ini berlabel "sebelum refund".
 */
function report_sales_by_product(string $from, string $to, array $filters = []): array
{
    $where = report_order_where($filters);
    $line = report_line_where($filters);
    $params = [':from' => $from, ':to' => $to] + $where['params'] + $line['params'];

    $rows = db_all(
        "SELECT rp.id AS product_id, rp.name AS product_name, rps.name AS series_name,
                SUM(ri.qty) AS units,
                SUM(ri.line_total_minor) AS line_revenue_minor,
                SUM(CASE WHEN o.subtotal_minor > 0
                         THEN CAST(ROUND(o.discount_minor * 1.0 * ri.line_total_minor / o.subtotal_minor) AS INTEGER)
                         ELSE 0 END) AS discount_share_minor,
                SUM(ri.line_total_minor - CASE WHEN o.subtotal_minor > 0
                         THEN CAST(ROUND(o.discount_minor * 1.0 * ri.line_total_minor / o.subtotal_minor) AS INTEGER)
                         ELSE 0 END) AS revenue_minor,
                SUM(COALESCE((SELECT SUM(bb.hpp_total_minor) FROM sales_order_item_batches bb
                               WHERE bb.order_item_id = ri.id), 0)) AS hpp_minor,
                SUM(CASE WHEN EXISTS (SELECT 1 FROM sales_order_item_batches bb
                                       WHERE bb.order_item_id = ri.id AND bb.hpp_available = 0)
                         THEN 1 ELSE 0 END) AS missing_hpp_lines
           FROM sales_order_items ri
           JOIN sales_orders o ON o.id = ri.order_id
           JOIN skus rs ON rs.id = ri.sku_id
           JOIN products rp ON rp.id = rs.product_id
           LEFT JOIN product_series rps ON rps.id = rp.series_id
          WHERE o.is_income = 1 AND o.shipped_at IS NOT NULL
            AND date(o.shipped_at) BETWEEN :from AND :to" . $where['sql'] . $line['sql'] . "
          GROUP BY rp.id
          ORDER BY revenue_minor DESC, rp.name COLLATE NOCASE",
        $params
    );

    foreach ($rows as &$row) {
        $revenue = (int) $row['revenue_minor'];
        $hpp = (int) $row['hpp_minor'];
        $row['profit_minor'] = $revenue - $hpp;
        $row['final'] = (int) $row['missing_hpp_lines'] === 0;
    }
    unset($row);

    return $rows;
}

/** Rekap per SKU (warna/ukuran) — level paling rinci. */
function report_sales_by_sku(string $from, string $to, array $filters = [], int $limit = 200): array
{
    $where = report_order_where($filters);
    $line = report_line_where($filters);
    $params = [':from' => $from, ':to' => $to] + $where['params'] + $line['params'];

    $rows = db_all(
        "SELECT rs.id AS sku_id, rs.code AS sku_code, rp.name AS product_name,
                rv.color, rv.size,
                SUM(ri.qty) AS units,
                SUM(ri.line_total_minor - CASE WHEN o.subtotal_minor > 0
                         THEN CAST(ROUND(o.discount_minor * 1.0 * ri.line_total_minor / o.subtotal_minor) AS INTEGER)
                         ELSE 0 END) AS revenue_minor,
                SUM(COALESCE((SELECT SUM(bb.hpp_total_minor) FROM sales_order_item_batches bb
                               WHERE bb.order_item_id = ri.id), 0)) AS hpp_minor,
                SUM(CASE WHEN EXISTS (SELECT 1 FROM sales_order_item_batches bb
                                       WHERE bb.order_item_id = ri.id AND bb.hpp_available = 0)
                         THEN 1 ELSE 0 END) AS missing_hpp_lines
           FROM sales_order_items ri
           JOIN sales_orders o ON o.id = ri.order_id
           JOIN skus rs ON rs.id = ri.sku_id
           JOIN products rp ON rp.id = rs.product_id
           JOIN product_variants rv ON rv.id = rs.variant_id
          WHERE o.is_income = 1 AND o.shipped_at IS NOT NULL
            AND date(o.shipped_at) BETWEEN :from AND :to" . $where['sql'] . $line['sql'] . "
          GROUP BY rs.id
          ORDER BY revenue_minor DESC, rs.code COLLATE NOCASE
          LIMIT " . max(1, min(500, $limit)),
        $params
    );

    foreach ($rows as &$row) {
        $row['profit_minor'] = (int) $row['revenue_minor'] - (int) $row['hpp_minor'];
        $row['final'] = (int) $row['missing_hpp_lines'] === 0;
    }
    unset($row);

    return $rows;
}

/**
 * Tren per ember waktu: pendapatan bruto, refund, HPP, laba kotor.
 *
 * @return array<int,array<string,mixed>>
 */
function report_sales_trend(string $from, string $to, array $filters = []): array
{
    $buckets = report_buckets($from, $to);
    if (!$buckets) {
        return [];
    }

    $where = report_order_where($filters);
    $out = [];

    foreach ($buckets as $bucket) {
        $summary = report_sales_summary($bucket['from'], $bucket['to'], $filters);
        $out[] = [
            'label' => $bucket['label'],
            'from' => $bucket['from'],
            'to' => $bucket['to'],
            'revenue_minor' => $summary['revenue_net_minor'],
            'hpp_minor' => $summary['hpp_net_minor'],
            'profit_minor' => $summary['gross_profit_minor'],
            'final' => $summary['final'],
        ];
    }

    return $out;
}

// --- B. LAPORAN STOK ------------------------------------------------------

/**
 * Saldo stok per SKU per lokasi + pergerakan pada periode.
 *
 * Saldo selalu dari ledger: saldo = ΣIN − ΣOUT (tidak ada angka tersimpan).
 */
function report_stock_rows(string $from, string $to, array $filters = []): array
{
    $sql = "SELECT rs.id AS sku_id, rs.code AS sku_code, rs.status AS sku_status,
                   rp.id AS product_id, rp.name AS product_name, rps.name AS series_name,
                   rv.color, rv.size,
                   COALESCE((SELECT SUM(CASE WHEN l.direction='IN' THEN l.qty ELSE -l.qty END)
                               FROM stock_ledger l WHERE l.sku_id = rs.id
                                AND l.location = 'WAREHOUSE'), 0) AS warehouse_qty,
                   COALESCE((SELECT SUM(CASE WHEN l.direction='IN' THEN l.qty ELSE -l.qty END)
                               FROM stock_ledger l WHERE l.sku_id = rs.id
                                AND l.location = 'HOMESTORE'), 0) AS homestore_qty,
                   COALESCE((SELECT SUM(CASE WHEN l.direction='IN' THEN l.qty ELSE 0 END)
                               FROM stock_ledger l WHERE l.sku_id = rs.id
                                AND l.created_at >= :from_in AND l.created_at < :to_in), 0) AS qty_in,
                   COALESCE((SELECT SUM(CASE WHEN l.direction='OUT' THEN l.qty ELSE 0 END)
                               FROM stock_ledger l WHERE l.sku_id = rs.id
                                AND l.created_at >= :from_out AND l.created_at < :to_out), 0) AS qty_out,
                   (SELECT COUNT(DISTINCT l.batch_id) FROM stock_ledger l WHERE l.sku_id = rs.id) AS batch_count
              FROM skus rs
              JOIN products rp ON rp.id = rs.product_id
              JOIN product_variants rv ON rv.id = rs.variant_id
              LEFT JOIN product_series rps ON rps.id = rp.series_id
             WHERE 1 = 1";
    $params = [
        ':from_in' => $from . ' 00:00:00', ':to_in' => date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00',
        ':from_out' => $from . ' 00:00:00', ':to_out' => date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00',
    ];

    $product = (int) ($filters['product_id'] ?? 0);
    if ($product > 0) {
        $sql .= ' AND rp.id = :product';
        $params[':product'] = $product;
    }
    $series = (int) ($filters['series_id'] ?? 0);
    if ($series > 0) {
        $sql .= ' AND rp.series_id = :series';
        $params[':series'] = $series;
    }
    $q = trim((string) ($filters['q'] ?? ''));
    if ($q !== '') {
        $sql .= ' AND (rs.code LIKE :q OR rp.name LIKE :q2 OR rv.color LIKE :q3)';
        $like = '%' . $q . '%';
        $params[':q'] = $like;
        $params[':q2'] = $like;
        $params[':q3'] = $like;
    }
    if (!empty($filters['with_stock'])) {
        $sql .= " AND (SELECT COUNT(*) FROM stock_ledger l2 WHERE l2.sku_id = rs.id) > 0";
    }

    $sql .= ' ORDER BY rp.name COLLATE NOCASE, rv.color COLLATE NOCASE, rv.size COLLATE NOCASE';

    $rows = db_all($sql, $params);

    foreach ($rows as &$row) {
        $row['total_qty'] = (int) $row['warehouse_qty'] + (int) $row['homestore_qty'];
        $row['has_stock'] = (float) $row['total_qty'] > 0;
    }
    unset($row);

    return $rows;
}

/** Ringkasan stok: total per lokasi + arus barang periode + jumlah SKU berstok. */
function report_stock_summary(string $from, string $to): array
{
    $row = db_one(
        "SELECT COALESCE(SUM(CASE WHEN location = 'WAREHOUSE' AND direction = 'IN' THEN qty
                                  WHEN location = 'WAREHOUSE' THEN -qty ELSE 0 END), 0) AS warehouse,
                COALESCE(SUM(CASE WHEN location = 'HOMESTORE' AND direction = 'IN' THEN qty
                                  WHEN location = 'HOMESTORE' THEN -qty ELSE 0 END), 0) AS homestore
           FROM stock_ledger"
    );

    $flow = db_one(
        "SELECT COALESCE(SUM(CASE WHEN direction = 'IN' THEN qty ELSE 0 END), 0) AS qty_in,
                COALESCE(SUM(CASE WHEN direction = 'OUT' THEN qty ELSE 0 END), 0) AS qty_out,
                COUNT(*) AS movements
           FROM stock_ledger
          WHERE created_at >= :from AND created_at < :to",
        [':from' => $from . ' 00:00:00',
            ':to' => date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00']
    );

    $withStock = (int) db_value(
        "SELECT COUNT(*) FROM (SELECT sku_id FROM stock_ledger
                                GROUP BY sku_id
                               HAVING SUM(CASE WHEN direction = 'IN' THEN qty ELSE -qty END) > 0)"
    );

    return [
        'warehouse_qty' => (float) ($row['warehouse'] ?? 0),
        'homestore_qty' => (float) ($row['homestore'] ?? 0),
        'total_qty' => (float) ($row['warehouse'] ?? 0) + (float) ($row['homestore'] ?? 0),
        'qty_in' => (float) ($flow['qty_in'] ?? 0),
        'qty_out' => (float) ($flow['qty_out'] ?? 0),
        'movements' => (int) ($flow['movements'] ?? 0),
        'skus_with_stock' => $withStock,
    ];
}

/** Arus barang per jenis pergerakan pada periode. */
function report_stock_flow(string $from, string $to): array
{
    $rows = db_all(
        "SELECT movement_type,
                COALESCE(SUM(CASE WHEN direction = 'IN' THEN qty ELSE 0 END), 0) AS qty_in,
                COALESCE(SUM(CASE WHEN direction = 'OUT' THEN qty ELSE 0 END), 0) AS qty_out,
                COUNT(*) AS movements
           FROM stock_ledger
          WHERE created_at >= :from AND created_at < :to
          GROUP BY movement_type",
        [':from' => $from . ' 00:00:00',
            ':to' => date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00']
    );

    $out = [];
    foreach ($rows as $row) {
        $out[(string) $row['movement_type']] = $row;
    }

    return $out;
}

/** Riwayat pergerakan stok (ledger) dengan batch & dokumen sumber. */
function report_stock_movements(string $from, string $to, array $filters = [], int $limit = 30, int $offset = 0): array
{
    $where = " WHERE l.created_at >= :from AND l.created_at < :to";
    $params = [':from' => $from . ' 00:00:00',
        ':to' => date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00'];

    $type = (string) ($filters['movement_type'] ?? '');
    if ($type !== '' && isset(stock_movement_types()[$type])) {
        $where .= ' AND l.movement_type = :type';
        $params[':type'] = $type;
    }
    $location = (string) ($filters['location'] ?? '');
    if ($location !== '' && isset(stock_locations()[$location])) {
        $where .= ' AND l.location = :loc';
        $params[':loc'] = $location;
    }
    $sku = (int) ($filters['sku_id'] ?? 0);
    if ($sku > 0) {
        $where .= ' AND l.sku_id = :sku';
        $params[':sku'] = $sku;
    }

    $limit = max(1, min(200, $limit));
    $offset = max(0, $offset);

    return db_all(
        "SELECT l.*, rs.code AS sku_code, rp.name AS product_name, rv.color, rv.size,
                pb.code AS batch_code, u.name AS created_by_name
           FROM stock_ledger l
           JOIN skus rs ON rs.id = l.sku_id
           JOIN products rp ON rp.id = rs.product_id
           JOIN product_variants rv ON rv.id = rs.variant_id
           LEFT JOIN production_batches pb ON pb.id = l.batch_id
           LEFT JOIN users u ON u.id = l.created_by"
        . $where .
        " ORDER BY l.created_at DESC, l.id DESC
          LIMIT $limit OFFSET $offset",
        $params
    );
}

function report_stock_movement_count(string $from, string $to, array $filters = []): int
{
    $where = " WHERE created_at >= :from AND created_at < :to";
    $params = [':from' => $from . ' 00:00:00',
        ':to' => date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00'];

    $type = (string) ($filters['movement_type'] ?? '');
    if ($type !== '' && isset(stock_movement_types()[$type])) {
        $where .= ' AND movement_type = :type';
        $params[':type'] = $type;
    }
    $location = (string) ($filters['location'] ?? '');
    if ($location !== '' && isset(stock_locations()[$location])) {
        $where .= ' AND location = :loc';
        $params[':loc'] = $location;
    }
    $sku = (int) ($filters['sku_id'] ?? 0);
    if ($sku > 0) {
        $where .= ' AND sku_id = :sku';
        $params[':sku'] = $sku;
    }

    return (int) db_value('SELECT COUNT(*) FROM stock_ledger' . $where, $params);
}

// --- C. LAPORAN PRODUKSI --------------------------------------------------

function report_production_summary(string $from, string $to): array
{
    $row = db_one(
        "SELECT COUNT(*) AS batches,
                COALESCE(SUM(target_qty), 0) AS target_qty,
                COALESCE(SUM(CASE WHEN status = 'COMPLETED' THEN 1 ELSE 0 END), 0) AS completed,
                COALESCE(SUM(CASE WHEN status = 'IN_PROGRESS' THEN 1 ELSE 0 END), 0) AS running,
                COALESCE(SUM(CASE WHEN status = 'DRAFT' THEN 1 ELSE 0 END), 0) AS draft,
                COALESCE(SUM(CASE WHEN status = 'CANCELLED' THEN 1 ELSE 0 END), 0) AS cancelled
           FROM production_batches
          WHERE batch_date BETWEEN :from AND :to",
        [':from' => $from, ':to' => $to]
    );

    $items = db_one(
        "SELECT COALESCE(SUM(pi.qty_good), 0) AS good,
                COALESCE(SUM(pi.qty_defective), 0) AS defective,
                COALESCE(SUM(pi.qty_rejected), 0) AS rejected
           FROM production_receipt_items pi
           JOIN production_receipts pr ON pr.id = pi.receipt_id
           JOIN production_batches pb ON pb.id = pr.batch_id
          WHERE pb.batch_date BETWEEN :from AND :to",
        [':from' => $from, ':to' => $to]
    );

    $target = (int) ($row['target_qty'] ?? 0);
    $good = (int) ($items['good'] ?? 0);

    return [
        'batches' => (int) ($row['batches'] ?? 0),
        'target_qty' => $target,
        'completed' => (int) ($row['completed'] ?? 0),
        'running' => (int) ($row['running'] ?? 0),
        'draft' => (int) ($row['draft'] ?? 0),
        'cancelled' => (int) ($row['cancelled'] ?? 0),
        'good' => $good,
        'defective' => (int) ($items['defective'] ?? 0),
        'rejected' => (int) ($items['rejected'] ?? 0),
        'yield_ratio' => $target > 0 ? $good / $target : null,
        'defect_ratio' => ($good + (int) ($items['defective'] ?? 0) + (int) ($items['rejected'] ?? 0)) > 0
            ? ((int) ($items['defective'] ?? 0) + (int) ($items['rejected'] ?? 0))
                / ($good + (int) ($items['defective'] ?? 0) + (int) ($items['rejected'] ?? 0))
            : null,
    ];
}

/** Daftar batch produksi + hasil per batch. */
function report_production_batches(string $from, string $to, int $limit = 30, int $offset = 0): array
{
    $limit = max(1, min(100, $limit));
    $offset = max(0, $offset);

    return db_all(
        "SELECT pb.*, rp.name AS product_name, rps.name AS series_name,
                (SELECT COALESCE(SUM(t.target_qty), 0) FROM production_batch_targets t
                  WHERE t.batch_id = pb.id) AS target_sku_qty,
                COALESCE((SELECT SUM(pi.qty_good) FROM production_receipt_items pi
                            JOIN production_receipts pr ON pr.id = pi.receipt_id
                           WHERE pr.batch_id = pb.id), 0) AS qty_good,
                COALESCE((SELECT SUM(pi.qty_defective) FROM production_receipt_items pi
                            JOIN production_receipts pr ON pr.id = pi.receipt_id
                           WHERE pr.batch_id = pb.id), 0) AS qty_defective,
                COALESCE((SELECT SUM(pi.qty_rejected) FROM production_receipt_items pi
                            JOIN production_receipts pr ON pr.id = pi.receipt_id
                           WHERE pr.batch_id = pb.id), 0) AS qty_rejected,
                (SELECT COUNT(*) FROM production_receipts pr WHERE pr.batch_id = pb.id) AS receipts
           FROM production_batches pb
           JOIN products rp ON rp.id = pb.product_id
           LEFT JOIN product_series rps ON rps.id = rp.series_id
          WHERE pb.batch_date BETWEEN :from AND :to
          ORDER BY pb.batch_date DESC, pb.id DESC
          LIMIT $limit OFFSET $offset",
        [':from' => $from, ':to' => $to]
    );
}

function report_production_batch_count(string $from, string $to): int
{
    return (int) db_value(
        "SELECT COUNT(*) FROM production_batches WHERE batch_date BETWEEN :from AND :to",
        [':from' => $from, ':to' => $to]
    );
}

/** Rekap produksi per produk (target dan hasil). */
function report_production_by_product(string $from, string $to): array
{
    return db_all(
        "SELECT rp.id AS product_id, rp.name AS product_name, rps.name AS series_name,
                COUNT(DISTINCT pb.id) AS batches,
                COALESCE(SUM(pb.target_qty), 0) AS target_qty,
                COALESCE((SELECT SUM(pi.qty_good) FROM production_receipt_items pi
                            JOIN production_receipts pr ON pr.id = pi.receipt_id
                            JOIN production_batches b2 ON b2.id = pr.batch_id
                           WHERE b2.product_id = rp.id AND b2.batch_date BETWEEN :from2 AND :to2), 0) AS qty_good,
                COALESCE((SELECT SUM(pi.qty_defective) FROM production_receipt_items pi
                            JOIN production_receipts pr ON pr.id = pi.receipt_id
                            JOIN production_batches b2 ON b2.id = pr.batch_id
                           WHERE b2.product_id = rp.id AND b2.batch_date BETWEEN :from3 AND :to3), 0) AS qty_defective,
                COALESCE((SELECT SUM(pi.qty_rejected) FROM production_receipt_items pi
                            JOIN production_receipts pr ON pr.id = pi.receipt_id
                            JOIN production_batches b2 ON b2.id = pr.batch_id
                           WHERE b2.product_id = rp.id AND b2.batch_date BETWEEN :from4 AND :to4), 0) AS qty_rejected
           FROM production_batches pb
           JOIN products rp ON rp.id = pb.product_id
           LEFT JOIN product_series rps ON rps.id = rp.series_id
          WHERE pb.batch_date BETWEEN :from AND :to
          GROUP BY rp.id
          ORDER BY target_qty DESC, rp.name COLLATE NOCASE",
        [':from' => $from, ':to' => $to,
            ':from2' => $from, ':to2' => $to,
            ':from3' => $from, ':to3' => $to,
            ':from4' => $from, ':to4' => $to]
    );
}

/** Rekap produksi per vendor/konveksi (bila diisi pada batch). */
function report_production_by_vendor(string $from, string $to): array
{
    return db_all(
        "SELECT COALESCE(NULLIF(TRIM(pb.vendor_name), ''), '(tanpa vendor)') AS vendor_name,
                COUNT(DISTINCT pb.id) AS batches,
                COALESCE(SUM(pb.target_qty), 0) AS target_qty,
                COALESCE((SELECT SUM(pi.qty_good) FROM production_receipt_items pi
                            JOIN production_receipts pr ON pr.id = pi.receipt_id
                           WHERE pr.batch_id = pb.id), 0) AS sample
           FROM production_batches pb
          WHERE pb.batch_date BETWEEN :from AND :to
          GROUP BY vendor_name
          ORDER BY target_qty DESC",
        [':from' => $from, ':to' => $to]
    );
}

// --- D. LAPORAN KEUANGAN --------------------------------------------------

/** Ringkasan keuangan periode (transfer TIDAK dihitung pemasukan/pengeluaran). */
function report_finance_summary(string $from, string $to): array
{
    $summary = finance_period_summary($from, $to);
    $expense = expense_summary($from, $to);
    $out = finance_out_by_type($from, $to);
    $cash = finance_cash_summary();
    $loan = finance_loan_summary();

    $capital = db_one(
        "SELECT COALESCE(SUM(CASE WHEN kind = 'CAPITAL' THEN amount_minor ELSE 0 END), 0) AS capital,
                COALESCE(SUM(CASE WHEN kind = 'WITHDRAWAL' THEN amount_minor ELSE 0 END), 0) AS withdrawal
           FROM finance_capital
          WHERE status = 'POSTED' AND entry_date BETWEEN :from AND :to",
        [':from' => $from, ':to' => $to]
    );

    $netCash = $summary['total_in'] - $summary['total_out'];

    return [
        'operating_in' => $summary['operating_in'],
        'funding_in' => $summary['funding_in'],
        'other_in' => $summary['other_in'],
        'total_in' => $summary['total_in'],
        'operating_out' => $summary['operating_out'],
        'funding_out' => $summary['funding_out'],
        'other_out' => $summary['other_out'],
        'total_out' => $summary['total_out'],
        'transfer_in' => $summary['transfer_in'],
        'transfer_out' => $summary['transfer_out'],
        'transactions' => $summary['count'],
        'net_cash_minor' => $netCash,
        'expense_operating' => $expense['operating'],
        'expense_capex' => $expense['capex'],
        'expense_prepaid' => $expense['prepaid'],
        'expense_amount' => $expense['amount_all'],
        'expense_paid' => $expense['paid'],
        'expense_remaining' => $expense['remaining'],
        'expense_out_minor' => $out['EXPENSE'],
        'refund_out_minor' => $out['REFUND'],
        'loan_payment_minor' => $out['LOAN_PAYMENT'],
        'capital_minor' => (int) ($capital['capital'] ?? 0),
        'withdrawal_minor' => (int) ($capital['withdrawal'] ?? 0),
        'cash_total_minor' => $cash['total_minor'],
        'cash_accounts' => $cash['accounts'],
        'loan_remaining_minor' => $loan['remaining_minor'],
        'loan_accepted_minor' => $loan['accepted_minor'],
        'loan_paid_minor' => $loan['paid_minor'],
    ];
}

/** Rincian per jenis transaksi (IN & OUT) pada periode. */
function report_finance_by_type(string $from, string $to): array
{
    return db_all(
        "SELECT type, direction, COUNT(*) AS transactions,
                COALESCE(SUM(amount_minor), 0) AS amount_minor
           FROM finance_transactions
          WHERE status = 'POSTED' AND trx_date BETWEEN :from AND :to
          GROUP BY type, direction
          ORDER BY direction, amount_minor DESC",
        [':from' => $from, ':to' => $to]
    );
}

/**
 * Arus kas per ember waktu — transfer antar-akun TIDAK dihitung.
 *
 * @return array<int,array<string,mixed>>
 */
function report_finance_flow(string $from, string $to): array
{
    $buckets = report_buckets($from, $to);
    if (!$buckets) {
        return [];
    }

    $rows = db_all(
        "SELECT trx_date AS day,
                COALESCE(SUM(CASE WHEN direction = 'IN' AND type <> 'TRANSFER' THEN amount_minor ELSE 0 END), 0) AS cash_in,
                COALESCE(SUM(CASE WHEN direction = 'OUT' AND type <> 'TRANSFER' THEN amount_minor ELSE 0 END), 0) AS cash_out
           FROM finance_transactions
          WHERE status = 'POSTED' AND trx_date BETWEEN :from AND :to
          GROUP BY trx_date",
        [':from' => $from, ':to' => $to]
    );

    $byDay = [];
    foreach ($rows as $row) {
        $byDay[(string) $row['day']] = $row;
    }

    $out = [];
    foreach ($buckets as $bucket) {
        $in = 0;
        $outAmount = 0;
        $cursor = strtotime($bucket['from']);
        $last = strtotime($bucket['to']);
        while ($cursor !== false && $cursor <= $last) {
            $day = date('Y-m-d', $cursor);
            if (isset($byDay[$day])) {
                $in += (int) $byDay[$day]['cash_in'];
                $outAmount += (int) $byDay[$day]['cash_out'];
            }
            $cursor = strtotime('+1 day', $cursor);
        }
        $out[] = ['label' => $bucket['label'], 'from' => $bucket['from'], 'to' => $bucket['to'],
            'cash_in_minor' => $in, 'cash_out_minor' => $outAmount,
            'net_minor' => $in - $outAmount];
    }

    return $out;
}

// --- E. LAPORAN MARKETPLACE ------------------------------------------------

/** Ringkasan marketplace per platform + gabungan. */
function report_marketplace_summary(string $from, string $to): array
{
    $perChannel = [];
    foreach (marketplace_channels() as $channel => $meta) {
        $orders = marketplace_order_summary($channel, $from, $to);
        $settlement = marketplace_settlement_summary($channel, $from, $to);

        $refunds = db_one(
            "SELECT COALESCE(SUM(f.amount_minor), 0) AS total, COUNT(*) AS docs
               FROM sales_refunds f JOIN sales_orders o ON o.id = f.order_id
              WHERE o.channel = :ch AND f.method = 'MARKETPLACE' AND f.status = 'COMPLETED'
                AND f.refund_date BETWEEN :from AND :to",
            [':ch' => $channel, ':from' => $from, ':to' => $to]
        );

        $payouts = db_one(
            "SELECT COUNT(*) AS docs, COALESCE(SUM(p.amount_minor), 0) AS amount
               FROM payments p JOIN marketplace_settlements s ON s.id = p.doc_id
              WHERE p.doc_type = 'SETTLEMENT' AND s.channel = :ch AND p.status = 'POSTED'
                AND p.pay_date BETWEEN :from AND :to",
            [':ch' => $channel, ':from' => $from, ':to' => $to]
        );

        $perChannel[$channel] = [
            'label' => $meta['label'],
            'orders' => $orders,
            'settlement' => $settlement,
            'refund_minor' => (int) ($refunds['total'] ?? 0),
            'refund_docs' => (int) ($refunds['docs'] ?? 0),
            'payout_docs' => (int) ($payouts['docs'] ?? 0),
            'payout_minor' => (int) ($payouts['amount'] ?? 0),
        ];
    }

    $total = [
        'orders' => 0, 'order_value' => 0, 'revenue' => 0, 'processing' => 0, 'shipped' => 0,
        'cancelled' => 0, 'refunded' => 0, 'gross' => 0, 'deductions' => 0, 'net' => 0,
        'received' => 0, 'outstanding' => 0, 'pending' => 0, 'partial' => 0,
        'refund_minor' => 0, 'payout_docs' => 0, 'payout_minor' => 0,
    ];
    foreach ($perChannel as $data) {
        $total['orders'] += $data['orders']['orders'];
        $total['order_value'] += $data['orders']['order_value_minor'];
        $total['revenue'] += $data['orders']['revenue_minor'];
        $total['processing'] += $data['orders']['processing'];
        $total['shipped'] += $data['orders']['shipped'];
        $total['cancelled'] += $data['orders']['cancelled'];
        $total['refunded'] += $data['orders']['refunded'];
        $total['gross'] += $data['settlement']['gross'];
        $total['deductions'] += $data['settlement']['deductions'];
        $total['net'] += $data['settlement']['net'];
        $total['received'] += $data['settlement']['received'];
        $total['outstanding'] += $data['settlement']['outstanding'];
        $total['pending'] += $data['settlement']['pending'];
        $total['partial'] += $data['settlement']['partial'];
        $total['refund_minor'] += $data['refund_minor'];
        $total['payout_docs'] += $data['payout_docs'];
        $total['payout_minor'] += $data['payout_minor'];
    }

    return ['per_channel' => $perChannel, 'total' => $total];
}

/** Riwayat impor marketplace pada periode. */
function report_marketplace_imports(string $from, string $to, int $limit = 20): array
{
    return db_all(
        "SELECT b.*, u.name AS created_by_name
           FROM marketplace_import_batches b
           LEFT JOIN users u ON u.id = b.created_by
          WHERE date(b.created_at) BETWEEN :from AND :to
          ORDER BY b.created_at DESC, b.id DESC
          LIMIT " . max(1, min(100, $limit)),
        [':from' => $from, ':to' => $to]
    );
}

/** Daftar settlement (untuk tabel laporan). */
function report_marketplace_settlements(string $from, string $to, int $limit = 50): array
{
    return db_all(
        "SELECT s.*,
                COALESCE((SELECT SUM(p.amount_minor) FROM payments p
                           WHERE p.doc_type = 'SETTLEMENT' AND p.doc_id = s.id
                             AND p.status = 'POSTED'), 0) AS received_minor,
                (SELECT COUNT(*) FROM payments p WHERE p.doc_type = 'SETTLEMENT'
                  AND p.doc_id = s.id AND p.status = 'POSTED') AS payout_count
           FROM marketplace_settlements s
          WHERE s.settlement_date BETWEEN :from AND :to
          ORDER BY s.settlement_date DESC, s.id DESC
          LIMIT " . max(1, min(200, $limit)),
        [':from' => $from, ':to' => $to]
    );
}

// --- F. LAPORAN ADVERTISING ----------------------------------------------

/** Pembanding biaya iklan (file) vs biaya aktual (Pengeluaran S10). */
function report_ads_reconciliation(string $from, string $to): array
{
    $summary = ads_summary($from, $to);
    $unmatched = ads_unmatched_costs($from, $to);
    $expenses = ads_expense_rows($from, $to);

    $actualTotal = 0;
    foreach ($expenses as $expense) {
        $actualTotal += (int) $expense['amount_minor'];
    }

    return [
        'summary' => $summary,
        'unmatched' => $unmatched,
        'expenses' => $expenses,
        'actual_total_minor' => $actualTotal,
        'difference_minor' => $actualTotal - $summary['spend_minor'],
    ];
}

// --- Opsi filter bersama --------------------------------------------------

function report_series_options(): array
{
    return db_all("SELECT id, name, code FROM product_series ORDER BY name COLLATE NOCASE");
}

function report_product_options(): array
{
    return db_all("SELECT id, name, code FROM products ORDER BY name COLLATE NOCASE");
}

function report_sku_options(): array
{
    return db_all(
        "SELECT s.id, s.code, p.name AS product_name, v.color, v.size
           FROM skus s
           JOIN products p ON p.id = s.product_id
           JOIN product_variants v ON v.id = s.variant_id
          WHERE s.status = 'ACTIVE'
          ORDER BY s.code COLLATE NOCASE"
    );
}

/** Label status final laporan (badge + alasan) untuk UI. */
function report_final_badge(bool $final, array $reasons = []): string
{
    if ($final) {
        return badge('FINAL', 'ok');
    }

    return badge('BELUM FINAL', 'warn');
}

/** Ringkasan teks alasan "belum final". */
function report_final_reason(array $reasons): string
{
    return $reasons ? implode(' · ', $reasons) : '';
}

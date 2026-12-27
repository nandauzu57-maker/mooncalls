<?php
/**
 * Penjualan & Marketplace → Shopee / TikTok Shop (S11).
 *
 * Satu halaman dipakai dua platform (`$marketplaceChannel` diisi oleh
 * pages/sales/shopee.php & tiktok.php). Tidak ada tabel penjualan kedua:
 * pesanan marketplace masuk ke `sales_orders` yang sama.
 *
 * Alur impor wajib: unggah → baca → pemetaan kolom → pemetaan SKU → validasi →
 * pratinjau → konfirmasi → simpan. Tidak ada data yang dibuat sebelum konfirmasi.
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

if (!isset($marketplaceChannel) || !marketplace_channel_valid($marketplaceChannel)) {
    render_message_page('Platform tidak dikenal', 'Halaman ini hanya untuk Shopee atau TikTok Shop.', 404);
}

$channel = (string) $marketplaceChannel;
$route = 'sales.' . ($channel === 'SHOPEE' ? 'shopee' : 'tiktok');
$channelLabel = marketplace_channel_label($channel);

$canCreate = can($route, 'CREATE');
// --- Endpoint JSON: daftar varian/SKU milik satu produk (pemilihan bertingkat) ---
if (($_GET['variants_for'] ?? '') !== '') {
    require_permission($route, 'VIEW');
    $productId = (int) ($_GET['variants_for'] ?? 0);

    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');

    $product = $productId > 0
        ? db_one("SELECT id, name, code FROM products WHERE id = :id", [':id' => $productId])
        : null;
    if (!$product) {
        echo json_encode(['ok' => false, 'error' => 'Produk tidak ditemukan.', 'variants' => []]);
        exit;
    }

    $variants = [];
    foreach (marketplace_variant_options($productId) as $v) {
        $variants[] = [
            'sku_id' => (int) $v['sku_id'],
            'sku_code' => (string) $v['sku_code'],
            'label' => (string) ($v['color'] !== '' ? $v['color'] : '—') . ' / '
                . (string) ($v['size'] !== '' ? $v['size'] : '—'),
            'active' => (string) $v['sku_status'] === 'ACTIVE',
            'mapped' => (int) $v['mapped_sku'] + (int) $v['mapped_pm'],
        ];
    }

    echo json_encode(['ok' => true, 'product' => ['id' => (int) $product['id'],
        'name' => (string) $product['name'], 'code' => (string) $product['code']],
        'variants' => $variants]);
    exit;
}

$canEdit = can($route, 'EDIT');
$canPay = can('finance.cash', 'CREATE');

$tab = filter_value('tab', ['ringkasan', 'pesanan', 'impor', 'settlement', 'mapping', 'keuangan', 'idfix']);
$tab = $tab === '' ? 'ringkasan' : $tab;
$backTo = static function (array $params = []) use ($route): never {
    redirect_to($route, $params);
};

// Batch keuangan yang SUDAH diimpor tidak boleh dibuka lewat ?fbatch= — alihkan ke tab
// Keuangan. Redirect dilakukan SEBELUM layout_app_start() supaya header belum terkirim
// (sebelumnya redirect terjadi di dalam _marketplace_finance.php setelah halaman tercetak
// sehingga halaman terpotong).
if ($tab === 'keuangan') {
    $earlyFbatchId = (int) input('fbatch', '0');
    if ($earlyFbatchId > 0) {
        $earlyFbatch = mf_batch_find($earlyFbatchId);
        if ($earlyFbatch && (string) $earlyFbatch['channel'] === $channel
            && (string) $earlyFbatch['status'] === 'IMPORTED') {
            redirect_to($route, ['tab' => 'keuangan']);
        }
    }
}

// =====================================================================
// POST
// =====================================================================
$histPreview = null;   // diisi bila operator menekan "Pratinjau posting historis" (READ-ONLY)
$histSelected = [];

if (is_post()) {
    csrf_guard();
    $action = (string) input('action', '');
    $returnTab = (string) input('return_tab', $tab);

    try {
        if ($action === 'upload') {
            require_permission($route, 'CREATE');
            $kind = strtoupper((string) input('kind', 'ORDER'));
            if (!isset(marketplace_kinds()[$kind])) {
                throw new MarketplaceException('Jenis impor tidak dikenal.');
            }

            $read = marketplace_read_upload($_FILES['file'] ?? []);
            if (!$read['ok']) {
                throw new MarketplaceException((string) $read['error']);
            }

            $batch = marketplace_batch_create($channel, $kind, $read, [], [
                'reference' => (string) input('reference', ''),
                'period_start' => (string) input('period_start', ''),
                'period_end' => (string) input('period_end', ''),
                'note' => (string) input('note', ''),
            ]);
            $validated = marketplace_batch_validate($batch['id']);
            if (!empty($validated['error'])) {
                // Beri tahu pengguna kolom wajib mana yang belum terpetakan.
                flash('warning', (string) $validated['error']);
            }

            foreach ($batch['warnings'] as $warning) {
                flash('warning', $warning);
            }
            flash('success', 'File "' . $read['name'] . '" dibaca: ' . count($read['rows'])
                . ' baris. Periksa pemetaan & pratinjau sebelum konfirmasi.');
            $backTo(['tab' => 'impor', 'batch' => $batch['id']]);
        }

        if ($action === 'remap') {
            require_permission($route, 'CREATE');
            $batchId = input_int('batch_id');
            $batch = marketplace_batch_find($batchId);
            if (!$batch || (string) $batch['channel'] !== $channel) {
                throw new MarketplaceException('Batch impor tidak ditemukan pada platform ini.');
            }
            $map = is_array($_POST['map'] ?? null) ? $_POST['map'] : [];
            $result = marketplace_batch_remap($batchId, $map);
            flash($result['error'] ? 'error' : 'success',
                $result['error'] ?: 'Pemetaan kolom disimpan & data divalidasi ulang.');
            $backTo(['tab' => 'impor', 'batch' => $batchId]);
        }

        if ($action === 'confirm_order') {
            require_permission($route, 'CREATE');
            $batchId = input_int('batch_id');
            $batch = marketplace_batch_find($batchId);
            if (!$batch || (string) $batch['channel'] !== $channel) {
                throw new MarketplaceException('Batch impor tidak ditemukan pada platform ini.');
            }
            $result = marketplace_confirm_order_batch($batchId);
            // v21: opsi stok otomatis keluar saat pesanan marketplace selesai (per channel).
            $autoShip = null;
            if (marketplace_auto_ship_enabled($channel)) {
                $autoShip = marketplace_auto_ship_run($channel, $batchId, 'CONFIRM');
            }
            $confirmMsg = 'Konfirmasi selesai: ' . $result['created'] . ' baris pesanan dibuat, '
                . $result['synced'] . ' disinkronkan, ' . $result['skipped'] . ' dilewati'
                . ($result['failed'] > 0 ? ', ' . $result['failed'] . ' gagal' : '') . '.';
            if ($autoShip !== null && $autoShip['shipped'] > 0) {
                $confirmMsg .= ' Stok keluar otomatis untuk ' . $autoShip['shipped']
                    . ' pesanan yang sudah selesai di marketplace (FIFO + HPP, tanggal kirim asli).';
            } else {
                $confirmMsg .= ' Stok belum berubah — kirim barang lewat halaman Pengiriman.';
                if ($autoShip !== null && $autoShip['skipped']) {
                    $confirmMsg .= ' ' . count($autoShip['skipped']) . ' pesanan selesai dilewati'
                        . ' (' . $autoShip['skipped'][0]['number'] . ': ' . $autoShip['skipped'][0]['reason'] . ').';
                }
            }
            flash($result['failed'] > 0 ? 'warning' : 'success', $confirmMsg);
            $backTo(['tab' => 'impor', 'batch' => $batchId]);
        }

        if ($action === 'confirm_order_historical') {
            require_permission($route, 'CREATE');
            if (!marketplace_historical_can_write()) {
                throw new MarketplaceException('Impor historis hanya untuk OWNER/ADMIN.');
            }
            $batchId = input_int('batch_id');
            $batch = marketplace_batch_find($batchId);
            if (!$batch || (string) $batch['channel'] !== $channel) {
                throw new MarketplaceException('Batch impor tidak ditemukan pada platform ini.');
            }
            $result = marketplace_confirm_order_batch($batchId, [
                'import_mode' => 'HISTORICAL',
                'source_location' => (string) input('source_location', ''),
            ]);
            flash($result['failed'] > 0 ? 'warning' : 'success',
                'Impor historis: ' . $result['created'] . ' baris pesanan dibuat DIPROSES dengan sumber '
                . stock_location_label($result['source_location']) . ', '
                . $result['synced'] . ' disinkronkan, ' . $result['skipped'] . ' dilewati'
                . ($result['failed'] > 0 ? ', ' . $result['failed'] . ' gagal' : '')
                . '. Stok belum berubah — posting historis dilakukan terpisah.');
            $backTo(['tab' => 'impor', 'batch' => $batchId]);
        }

        if ($action === 'historical_preview' || $action === 'historical_apply') {
            require_permission($route, 'CREATE');
            if (!marketplace_historical_can_write()) {
                throw new MarketplaceException('Posting historis hanya untuk OWNER/ADMIN.');
            }
            $batchId = input_int('batch_id');
            $batch = marketplace_batch_find($batchId);
            if (!$batch || (string) $batch['channel'] !== $channel) {
                throw new MarketplaceException('Batch impor tidak ditemukan pada platform ini.');
            }
            $ids = $_POST['order_ids'] ?? [];
            $ids = is_array($ids) ? $ids : [];
            if (!$ids) {
                throw new MarketplaceException('Pilih minimal satu pesanan untuk diproses.');
            }
            if ($action === 'historical_preview') {
                // READ-ONLY: hanya menghitung — halaman dirender dengan panel pratinjau.
                $histPreview = marketplace_historical_preview($batchId, $ids);
                $histSelected = array_map('intval', $ids);
            } else {
                $result = marketplace_historical_post($batchId, $ids, (string) input('reason', ''));
                flash('success', 'Posting historis selesai: ' . $result['orders'] . ' pesanan · '
                    . $result['qty'] . ' pcs · stok keluar bertanggal peristiwa Shopee '
                    . '(tanpa pembayaran atau transaksi keuangan).');
                $backTo(['tab' => 'impor', 'batch' => $batchId]);
            }
        }

        if ($action === 'confirm_settlement') {
            require_permission($route, 'CREATE');
            $batchId = input_int('batch_id');
            $batch = marketplace_batch_find($batchId);
            if (!$batch || (string) $batch['channel'] !== $channel) {
                throw new MarketplaceException('Batch impor tidak ditemukan pada platform ini.');
            }
            $result = marketplace_confirm_settlement_batch($batchId, [
                'reference' => (string) input('reference', ''),
                'settlement_date' => (string) input('settlement_date', ''),
                'sync_refunds' => input('sync_refunds', '') === '1',
            ]);
            flash('success', 'Settlement ' . $result['number'] . ' tersimpan ('
                . $result['lines'] . ' baris).'
                . ($result['refunds'] > 0
                    ? ' ' . $result['refunds'] . ' refund dicatat tanpa kas keluar.'
                    : '')
                . ' Nilai bersih baru menjadi Kas & Bank setelah pencairan dicatat.');
            $backTo(['tab' => 'settlement', 'settlement' => $result['id']]);
        }

        if ($action === 'cancel_batch') {
            require_permission($route, 'CREATE');
            $batchId = input_int('batch_id');
            $batch = marketplace_batch_find($batchId);
            if (!$batch || (string) $batch['channel'] !== $channel) {
                throw new MarketplaceException('Batch impor tidak ditemukan pada platform ini.');
            }
            marketplace_batch_cancel($batchId);
            flash('success', 'Batch impor dibatalkan — tidak ada data yang dibuat.');
            $backTo(['tab' => 'impor']);
        }

        if ($action === 'map_add') {
            require_permission($route, 'EDIT');
            if (!marketplace_correction_can_write()) {
                throw new MarketplaceException('Hanya OWNER/ADMIN yang boleh mengubah pemetaan.');
            }

            $targetChannel = strtoupper((string) input('channel', ''));
            if (!marketplace_channel_valid($targetChannel)) {
                throw new MarketplaceException('Marketplace tidak dikenal.');
            }
            $mode = strtoupper((string) input('mode', 'SKU'));
            $skuId = (int) input('sku_id', '0');
            $note = (string) input('note', '');

            if ($mode === 'SKU') {
                $marketSku = (string) input('marketplace_sku', '');
                if (trim($marketSku) === '') {
                    throw new MarketplaceException('SKU marketplace wajib diisi.');
                }
                // Pemetaan SKU langsung AKTIF (identitas pasti, tidak menebak).
                marketplace_sku_map_save($targetChannel, $marketSku, $skuId, $note);
                flash('success', 'Pemetaan SKU marketplace "' . e($marketSku)
                    . '" tersimpan dan langsung AKTIF (identitas SKU pasti).');
            } else {
                $productLabel = (string) input('product_label', '');
                $variantLabel = (string) input('variant_label', '');
                if (trim($productLabel) === '') {
                    throw new MarketplaceException('Nama produk marketplace wajib diisi.');
                }
                // Pemetaan produk+variansi selalu MULAI sebagai usulan.
                $id = marketplace_product_map_propose($targetChannel, $productLabel, $variantLabel,
                    $skuId > 0 ? $skuId : null,
                    (string) input('confidence', 'SEDANG'), $note);
                marketplace_mapping_history_add($targetChannel, 'PRODUCT_MAP', $id,
                    trim($productLabel) . ' / ' . trim($variantLabel), null, 'PROPOSED', null,
                    $skuId > 0 ? $skuId : null, 'Usulan baru');
                flash('success', 'Usulan pemetaan disimpan — status MENUNGGU PERSETUJUAN.');
            }
            $backTo(['tab' => 'mapping']);
        }

        if ($action === 'map_decide') {
            require_permission($route, 'EDIT');
            if (!marketplace_correction_can_write()) {
                throw new MarketplaceException('Hanya OWNER/ADMIN yang boleh menyetujui pemetaan.');
            }

            $kind = strtoupper((string) input('kind', 'PRODUCT_MAP'));
            $mapId = (int) input('map_id', '0');
            $decision = strtoupper((string) input('decision', ''));
            $note = trim((string) input('note', ''));

            if ($kind === 'SKU_MAP') {
                $status = $decision === 'INACTIVE' ? 'INACTIVE' : 'ACTIVE';
                marketplace_sku_map_set_status($mapId, $status,
                    $note !== '' ? $note : ($status === 'ACTIVE' ? 'Diaktifkan' : 'Dinonaktifkan'));
                flash('success', 'Pemetaan SKU ' . ($status === 'ACTIVE' ? 'diaktifkan' : 'dinonaktifkan') . '.');
            } else {
                if (!in_array($decision, ['APPROVED', 'REJECTED', 'INACTIVE'], true)) {
                    throw new MarketplaceException('Keputusan tidak dikenal.');
                }
                marketplace_product_map_set_status($mapId, $decision, null,
                    $note !== '' ? $note : $decision);
                flash('success', match ($decision) {
                    'APPROVED' => 'Pemetaan disetujui dan AKTIF.',
                    'INACTIVE' => 'Pemetaan dinonaktifkan (riwayat tetap).',
                    default    => 'Pemetaan ditolak.',
                });
            }
            $backTo(['tab' => 'mapping']);
        }

        if ($action === 'exclude_row') {
            require_permission($route, 'EDIT');
            if (!marketplace_correction_can_write()) {
                throw new MarketplaceException('Hanya OWNER/ADMIN yang boleh mengecualikan baris.');
            }
            marketplace_row_exclude(
                (int) input('row_id', '0'),
                (string) input('reason', ''),
                (string) input('kind', 'PRODUCT_RETIRED')
            );
            flash('success', 'Baris sumber dikecualikan dari pemetaan operasional (data asli tetap utuh).');
            $backTo(['tab' => 'impor', 'batch' => (int) input('batch_id', '0') ?: null]);
        }

        if ($action === 'map_sku') {
            // Jalur lama (form sudah tidak ditampilkan). Tetap dijaga OWNER/ADMIN
            // agar tidak ada jalur kedua yang melewati aturan Pusat Pemetaan.
            require_permission($route, 'EDIT');
            if (!marketplace_correction_can_write()) {
                throw new MarketplaceException('Hanya OWNER/ADMIN yang boleh mengubah pemetaan.');
            }
            $marketplaceSku = (string) input('marketplace_sku', '');
            $skuId = input_int('sku_id');
            marketplace_sku_map_save($channel, $marketplaceSku, $skuId, (string) input('note', ''));
            flash('success', 'SKU marketplace "' . $marketplaceSku . '" berhasil dipetakan.');
            $backTo(['tab' => 'mapping']);
        }

        if ($action === 'payout') {
            require_permission('finance.cash', 'CREATE');
            $settlementId = input_int('settlement_id');
            $settlement = marketplace_settlement_find($settlementId);
            if (!$settlement || (string) $settlement['channel'] !== $channel) {
                throw new MarketplaceException('Settlement tidak ditemukan pada platform ini.');
            }
            $result = marketplace_settlement_record_payout($settlementId, [
                'amount' => (string) input('amount', ''),
                'account_id' => input_int('account_id'),
                'pay_date' => (string) input('pay_date', ''),
                'method' => (string) input('method', 'BANK_TRANSFER'),
                'reference' => (string) input('reference', ''),
                'note' => (string) input('note', ''),
                'override_reason' => (string) input('override_reason', ''),
                'pay_token' => (string) input('pay_token', ''),
            ]);
            flash('success', 'Pencairan tercatat (' . $result['tx_number'] . '). Uang masuk '
                . fmt_minor((int) $result['received']) . ' dari '
                . fmt_minor((int) $settlement['net_settlement_minor']) . '.');
            $backTo(['tab' => 'settlement', 'settlement' => $settlementId]);
        }

        // v19: aksi tab Keuangan & Perbaikan ID (tidak dikenali → lanjut ke bawah).
        require __DIR__ . '/_marketplace_finance_post.php';

        if ($histPreview === null) {
            throw new MarketplaceException('Aksi tidak dikenal.');
        }
    } catch (MarketplaceException | FinanceException | SalesException $e) {
        flash('error', $e->getMessage());
        $backTo(array_filter([
            'tab' => $returnTab,
            'batch' => input_int('batch_id') ?: null,
            'settlement' => input_int('settlement_id') ?: null,
        ]));
    } catch (Throwable $e) {
        error_log('[MOONCALLS NEXT] marketplace ' . $channel . ': ' . $e->getMessage());
        flash('error', 'Data gagal diproses. Coba lagi.');
        $backTo(['tab' => $returnTab]);
    }
}

// =====================================================================
// Data umum
// =====================================================================
$period = stock_period_filters();
$from = $period['from'] !== '' ? $period['from'] : date('Y-m-01');
$to = $period['to'] !== '' ? $period['to'] : hpp_today();
if ($from > $to) {
    [$from, $to] = [$to, $from];
}

$orderSummary = marketplace_order_summary($channel, $from, $to);
$settlementSummary = marketplace_settlement_summary($channel, $from, $to);
$unmapped = marketplace_unmapped_skus($channel);

$pageTitle = $channelLabel;
$pageSubtitle = 'Penjualan & Marketplace';
layout_app_start($pageTitle, $pageSubtitle);

$statusBadge = static function (string $status): string {
    return sales_status_badge($status);
};

$rowStatusMeta = static function (string $status): array {
    return [
        'STAGING' => ['Menunggu Pemetaan', 'muted'],
        'READY' => ['Siap', 'ok'],
        'NEED_MAPPING' => ['SKU Belum Dipetakan', 'warn'],
        'DUPLICATE' => ['Sudah Pernah Diimpor', 'info'],
        'STATUS_CHANGED' => ['Status Berubah', 'info'],
        'CANCELLATION' => ['Dibatalkan', 'danger'],
        'REFUND_FLAG' => ['Refund/Retur', 'warn'],
        'ERROR' => ['Perlu Diperiksa', 'danger'],
        'IMPORTED' => ['Terimpor', 'ok'],
        'SKIPPED' => ['Dilewati', 'muted'],
    ][$status] ?? [$status, 'muted'];
};
?>

<div class="page-intro">
    <span class="section-label">Penjualan &amp; Marketplace</span>
    <h1><?= e($channelLabel) ?></h1>
    <p>Impor pesanan &amp; pencairan dari <?= e($channelLabel) ?> masuk ke <strong>satu database
        penjualan</strong> yang sama. Nilai pesanan <strong>bukan uang masuk</strong> — hanya
        pencairan bersih yang benar-benar diterima yang menambah Kas &amp; Bank.</p>
</div>

<div class="tabs">
    <?php
    $tabs = [
        'ringkasan' => 'Ringkasan',
        'pesanan' => 'Pesanan',
        'impor' => 'Impor',
        'keuangan' => 'Keuangan',
        'settlement' => 'Settlement & Pencairan',
        'mapping' => 'Pemetaan SKU' . ($unmapped ? ' (' . count($unmapped) . ')' : ''),
        'idfix' => 'Perbaikan ID',
    ];
    foreach ($tabs as $key => $label): ?>
        <a class="tabs__link <?= $tab === $key ? 'is-active' : '' ?>"
           href="<?= e(url($route, ['tab' => $key])) ?>"><?= e($label) ?></a>
    <?php endforeach; ?>
</div>

<?php if ($unmapped && $tab !== 'mapping'): ?>
    <div class="alert alert--warning">
        <?= icon('warn', 16) ?>
        <div><?= count($unmapped) ?> SKU marketplace belum dipetakan ke SKU MOONCALLS.
            Pesanan dengan SKU tersebut <strong>tidak akan diimpor</strong> sampai dipetakan.
            <a href="<?= e(url($route, ['tab' => 'mapping'])) ?>">Buka pemetaan SKU</a></div>
    </div>
<?php endif; ?>

<?php
$kpiBlock = static function (array $orderSummary, array $settlementSummary) use ($route): void {
    ?>
    <div class="kpi-grid">
        <?php
        stat_card('Pesanan periode ini', (string) $orderSummary['orders'],
            $orderSummary['qty'] . ' pcs terjual', 'brand', 'cart');
        stat_card('Nilai pesanan', fmt_minor($orderSummary['order_value_minor']),
            'bukan uang masuk', 'info', 'wallet');
        stat_card('Nilai bersih pencairan', fmt_minor($settlementSummary['net']),
            $settlementSummary['count'] . ' settlement', 'ok', 'check');
        stat_card('Sudah dicairkan', fmt_minor($settlementSummary['received']),
            'sisa ' . fmt_minor($settlementSummary['outstanding']),
            $settlementSummary['outstanding'] > 0 ? 'warn' : 'muted', 'history');
        ?>
    </div>
    <?php
};

// =====================================================================
// TAB RINGKASAN
// =====================================================================
if ($tab === 'ringkasan') {
    $kpiBlock($orderSummary, $settlementSummary);
    $recentOrders = marketplace_order_list(['channel' => $channel, 'from' => $from, 'to' => $to], 8, 0);
    $recentSettlements = marketplace_settlement_list(['channel' => $channel], 6, 0);
    $recentBatches = marketplace_batch_list(['channel' => $channel], 6, 0);
    ?>
    <form method="get" action="index.php" class="filter-bar" style="margin-bottom:16px;">
        <input type="hidden" name="r" value="<?= e($route) ?>">
        <div class="field">
            <label for="m-from">Dari tanggal</label>
            <input class="input" type="date" id="m-from" name="from" value="<?= e($from) ?>">
        </div>
        <div class="field">
            <label for="m-to">Sampai tanggal</label>
            <input class="input" type="date" id="m-to" name="to" value="<?= e($to) ?>">
        </div>
        <button class="btn btn--ghost" type="submit"><?= icon('search', 15) ?> Terapkan</button>
        <a class="btn btn--link" href="<?= e(url($route)) ?>">Bulan ini</a>
    </form>

    <div class="grid grid--sidebar">
        <div class="stack">
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Status pesanan</div>
                        <div class="panel__sub"><?= e(fmt_date($from)) ?> – <?= e(fmt_date($to)) ?></div>
                    </div>
                    <div class="panel__actions">
                        <a class="btn btn--ghost btn--sm"
                           href="<?= e(url($route, ['tab' => 'pesanan', 'from' => $from, 'to' => $to])) ?>">Semua pesanan</a>
                    </div>
                </div>
                <div class="panel__body">
                    <div class="metrics">
                        <?php
                        metric('Nilai pesanan', fmt_minor($orderSummary['order_value_minor']), 'bukan uang masuk');
                        metric('Sudah diakui (dikirim)', fmt_minor($orderSummary['revenue_minor']), 'omzet S7');
                        metric('Diproses (belum dikirim)', (string) $orderSummary['processing'], 'perlu diserahkan');
                        metric('Sudah diserahkan', (string) $orderSummary['shipped'], 'SHIPPED/DITERIMA/SELESAI');
                        metric('Dibatalkan', (string) $orderSummary['cancelled']);
                        metric('Dikembalikan', (string) $orderSummary['refunded']);
                        ?>
                    </div>
                    <?php if ($orderSummary['processing'] > 0): ?>
                        <div class="alert alert--info" style="margin-top:12px;">
                            <?= icon('info', 16) ?>
                            <div>Pesanan marketplace masuk sebagai <strong>DIPROSES</strong> dan belum
                                mengurangi stok. Serahkan barang lewat
                                <a href="<?= e(url('sales.fulfillment')) ?>">Pengiriman</a>.</div>
                        </div>
                    <?php endif; ?>
                </div>
            </section>

            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Pesanan terbaru</div>
                        <div class="panel__sub">Satu database penjualan dengan halaman offline</div>
                    </div>
                </div>
                <div class="table-wrap">
                    <table class="table">
                        <thead>
                            <tr><th>Nomor</th><th>ID Marketplace</th><th>Tanggal</th><th>Pembeli</th>
                                <th class="cell-actions">Total</th><th>Status</th><th></th></tr>
                        </thead>
                        <tbody>
                        <?php if (!$recentOrders): ?>
                            <?php render_empty_row(7, 'Belum ada pesanan',
                                'Impor file pesanan ' . $channelLabel . ' pada tab Impor.'); ?>
                        <?php endif; ?>
                        <?php foreach ($recentOrders as $order): ?>
                            <tr>
                                <td><code><?= e((string) $order['number']) ?></code></td>
                                <td class="small"><?= e((string) ($order['external_order_id'] ?? '—')) ?></td>
                                <td class="small"><?= e(fmt_date((string) $order['order_date'])) ?></td>
                                <td class="small"><?= e((string) ($order['customer_name'] ?? '—')) ?></td>
                                <td class="cell-actions"><?= e(fmt_minor((int) $order['total_minor'])) ?></td>
                                <td><?= $statusBadge((string) $order['status']) ?></td>
                                <td class="cell-actions">
                                    <a class="btn btn--ghost btn--sm"
                                       href="<?= e(url('sales.offline', ['view' => $order['id']])) ?>">Buka</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>

        <div class="stack">
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Settlement</div>
                        <div class="panel__sub">Nilai bersih vs uang diterima</div>
                    </div>
                    <div class="panel__actions">
                        <a class="btn btn--ghost btn--sm"
                           href="<?= e(url($route, ['tab' => 'settlement'])) ?>">Buka</a>
                    </div>
                </div>
                <div class="panel__body stack stack--sm">
                    <div class="metrics">
                        <?php
                        metric('Penjualan (bruto)', fmt_minor($settlementSummary['gross']));
                        metric('Potongan', fmt_minor($settlementSummary['deductions']),
                            'analisis, bukan pengeluaran');
                        metric('Nilai bersih', fmt_minor($settlementSummary['net']));
                        metric('Belum cair', fmt_minor($settlementSummary['outstanding']),
                            $settlementSummary['pending'] . ' belum · ' . $settlementSummary['partial'] . ' sebagian');
                        ?>
                    </div>
                    <?php if ($recentSettlements): ?>
                        <div class="divider"></div>
                        <?php foreach (array_slice($recentSettlements, 0, 3) as $settlement):
                            $status = marketplace_settlement_status($settlement);
                            $meta = marketplace_settlement_status_meta($status); ?>
                            <div class="meta-row">
                                <span class="meta-row__key"><code><?= e((string) $settlement['reference']) ?></code>
                                    <span class="small muted"><?= e(fmt_date((string) $settlement['settlement_date'])) ?></span>
                                </span>
                                <span class="meta-row__val"><?= e(fmt_minor((int) $settlement['net_settlement_minor'])) ?>
                                    <?= badge($meta['label'], $meta['tone']) ?></span>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </section>

            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Riwayat impor</div>
                        <div class="panel__sub">File &amp; hasil sebelumnya</div>
                    </div>
                    <div class="panel__actions">
                        <a class="btn btn--ghost btn--sm"
                           href="<?= e(url($route, ['tab' => 'impor'])) ?>">Impor</a>
                    </div>
                </div>
                <div class="panel__body stack stack--sm">
                    <?php if (!$recentBatches): ?>
                        <div class="empty"><div class="empty__title">Belum ada impor</div>
                            <div>Unggah file pesanan atau settlement pertama.</div></div>
                    <?php endif; ?>
                    <?php foreach ($recentBatches as $batch): ?>
                        <div class="meta-row">
                            <span class="meta-row__key"><code><?= e((string) $batch['number']) ?></code>
                                <span class="small muted"><?= e((string) $batch['file_name']) ?></span></span>
                            <span class="meta-row__val small"><?= e(marketplace_kind_label((string) $batch['kind'])) ?>
                                · <?= (int) $batch['row_count'] ?> baris</span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>
        </div>
    </div>
    <?php
    layout_app_end();
    exit;
}

// =====================================================================
// TAB PESANAN
// =====================================================================
if ($tab === 'pesanan') {
    $filters = [
        'channel' => $channel,
        'q' => filter_value('q'),
        'status' => filter_value('st', array_keys(sales_statuses())),
        'from' => $from,
        'to' => $to,
    ];
    $total = marketplace_order_count($filters);
    $pager = paginate($total, 20);
    $orders = marketplace_order_list($filters, $pager['perPage'], $pager['offset']);
    ?>
    <div class="kpi-grid">
        <?php
        stat_card('Pesanan', (string) $orderSummary['orders'], e(fmt_date($from)) . ' – ' . e(fmt_date($to)),
            'brand', 'cart');
        stat_card('Nilai pesanan', fmt_minor($orderSummary['order_value_minor']), 'bukan uang masuk', 'info', 'wallet');
        stat_card('Belum diserahkan', (string) $orderSummary['processing'], 'stok belum berkurang', 'warn', 'clock');
        stat_card('Sudah diserahkan', (string) $orderSummary['shipped'], 'stok sudah keluar', 'ok', 'check');
        ?>
    </div>

    <section class="panel">
        <div class="panel__head">
            <div>
                <div class="panel__title">Pesanan <?= e($channelLabel) ?></div>
                <div class="panel__sub"><?= $total ?> pesanan · satu database dengan penjualan offline</div>
            </div>
            <div class="panel__actions">
                <a class="btn btn--ghost btn--sm"
                   href="<?= e(url($route, ['tab' => 'impor'])) ?>"><?= icon('plus', 14) ?> Impor pesanan</a>
            </div>
        </div>
        <div class="panel__body panel__body--tight" style="border-bottom:1px solid var(--border);">
            <form method="get" action="index.php" class="filter-bar">
                <input type="hidden" name="r" value="<?= e($route) ?>">
                <input type="hidden" name="tab" value="pesanan">
                <div class="field">
                    <label for="o-q">Cari</label>
                    <input class="input" type="text" id="o-q" name="q" value="<?= e($filters['q']) ?>"
                           placeholder="Nomor / ID marketplace / pembeli">
                </div>
                <div class="field">
                    <label for="o-st">Status</label>
                    <select class="select" id="o-st" name="st">
                        <option value="">Semua status</option>
                        <?php foreach (sales_statuses() as $code => $meta): ?>
                            <option value="<?= e($code) ?>" <?= $filters['status'] === $code ? 'selected' : '' ?>>
                                <?= e($meta['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label for="o-from">Dari</label>
                    <input class="input" type="date" id="o-from" name="from" value="<?= e($from) ?>">
                </div>
                <div class="field">
                    <label for="o-to">Sampai</label>
                    <input class="input" type="date" id="o-to" name="to" value="<?= e($to) ?>">
                </div>
                <button class="btn btn--ghost" type="submit"><?= icon('search', 15) ?> Terapkan</button>
            </form>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr><th>Nomor</th><th>ID Marketplace</th><th>Tanggal</th><th>Pembeli</th>
                        <th class="cell-actions">Total</th><th class="cell-actions">Dibayar</th>
                        <th>Status</th><th>Retur/Refund</th><th></th></tr>
                </thead>
                <tbody>
                <?php if (!$orders): ?>
                    <?php render_empty_row(9, 'Belum ada pesanan', 'Impor file pesanan pada tab Impor.'); ?>
                <?php endif; ?>
                <?php foreach ($orders as $order): ?>
                    <tr>
                        <td><code><?= e((string) $order['number']) ?></code></td>
                        <td class="small"><?= e((string) ($order['external_order_id'] ?? '—')) ?></td>
                        <td class="small"><?= e(fmt_date((string) $order['order_date'])) ?></td>
                        <td class="small"><?= e((string) ($order['customer_name'] ?? '—')) ?></td>
                        <td class="cell-actions"><?= e(fmt_minor((int) $order['total_minor'])) ?></td>
                        <td class="cell-actions small"><?= e(fmt_minor((int) $order['paid_minor'])) ?></td>
                        <td><?= $statusBadge((string) $order['status']) ?></td>
                        <td class="small">
                            <?php if ((int) $order['refunded_minor'] > 0): ?>
                                <?= badge('Refund ' . fmt_minor((int) $order['refunded_minor']), 'danger') ?>
                            <?php elseif ((int) $order['return_count'] > 0): ?>
                                <?= badge('Retur', 'warn') ?>
                            <?php else: ?>
                                <span class="muted">—</span>
                            <?php endif; ?>
                        </td>
                        <td class="cell-actions">
                            <a class="btn btn--ghost btn--sm"
                               href="<?= e(url('sales.offline', ['view' => $order['id']])) ?>">Buka</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php render_pagination($route, $pager['page'], $pager['pages'], $total, array_filter([
            'tab' => 'pesanan', 'q' => $filters['q'] ?: null,
            'st' => $filters['status'] ?: null, 'from' => $from, 'to' => $to,
        ])); ?>
    </section>
    <?php
    layout_app_end();
    exit;
}

// =====================================================================
// TAB IMPOR
// =====================================================================
if ($tab === 'impor') {
    $batchId = (int) input('batch', '0');
    $batch = $batchId > 0 ? marketplace_batch_find($batchId) : null;
    if ($batch && (string) $batch['channel'] !== $channel) {
        $batch = null;
    }

    $batchPage = max(1, (int) input('bpage', '1'));
    $batchTotal = marketplace_batch_count(['channel' => $channel]);
    $batchPager = paginate($batchTotal, 10);
    $batchPage = $batchPager['page'];
    $batches = marketplace_batch_list(['channel' => $channel], $batchPager['perPage'], $batchPager['offset']);
    ?>

    <div class="grid grid--sidebar">
        <div class="stack">
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Unggah file</div>
                        <div class="panel__sub">Data belum disimpan sebelum dikonfirmasi</div>
                    </div>
                </div>
                <div class="panel__body">
                    <?php if (!$canCreate): ?>
                        <p class="small muted">Anda hanya dapat melihat riwayat impor.</p>
                    <?php else: ?>
                        <form method="post" action="<?= e(url($route)) ?>" enctype="multipart/form-data"
                              class="stack" novalidate>
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="upload">
                            <div class="form-grid">
                                <div class="field">
                                    <label for="i-kind">Jenis file</label>
                                    <select class="select" id="i-kind" name="kind">
                                        <option value="ORDER">Pesanan</option>
                                        <option value="SETTLEMENT">Settlement / Pencairan</option>
                                    </select>
                                </div>
                                <div class="field">
                                    <label for="i-file">File CSV / XLSX <span class="text-danger">*</span></label>
                                    <input class="input" type="file" id="i-file" name="file"
                                           accept=".csv,.txt,.xlsx" required>
                                    <span class="hint">Maks 5 MB · maks 5000 baris · .xls tidak didukung.</span>
                                </div>
                                <div class="field">
                                    <label for="i-ref">Referensi pencairan (settlement)</label>
                                    <input class="input" type="text" id="i-ref" name="reference" maxlength="120"
                                           placeholder="mis. WD-2026-11-001">
                                    <span class="hint">Diisi bila file settlement tidak punya kolom referensi.</span>
                                </div>
                                <div class="field">
                                    <label for="i-pstart">Periode mulai</label>
                                    <input class="input" type="date" id="i-pstart" name="period_start">
                                </div>
                                <div class="field">
                                    <label for="i-pend">Periode selesai</label>
                                    <input class="input" type="date" id="i-pend" name="period_end">
                                </div>
                            </div>
                            <button class="btn btn--primary" type="submit">
                                <?= icon('check', 15) ?> Unggah &amp; baca file
                            </button>
                            <p class="small muted">Setelah dibaca, file tetap di pratinjau: periksa pemetaan
                                kolom, SKU yang belum dipetakan, dan baris bermasalah.</p>
                        </form>
                        <div class="alert alert--info" style="margin-top:12px;">
                            <?= icon('info', 16) ?>
                            <div>Format didukung: CSV (koma/semicolon/tab) dan XLSX. Baris pertama
                                dianggap judul kolom.</div>
                        </div>
                    <?php endif; ?>
                </div>
            </section>

            <?php if ($batch): ?>
                <?php
                $rows = marketplace_batch_rows((int) $batch['id']);
                $isOrder = (string) $batch['kind'] === 'ORDER';
                $fields = $isOrder ? marketplace_order_fields() : marketplace_settlement_fields();
                $map = json_decode((string) $batch['column_map_json'], true) ?: [];
                $headers = json_decode((string) $batch['headers_json'], true) ?: [];
                $counts = marketplace_batch_counts_refresh((int) $batch['id']);
                $checkable = in_array((string) $batch['status'], ['STAGING', 'VALIDATED'], true);
                ?>
                <section class="panel">
                    <div class="panel__head">
                        <div>
                            <div class="panel__title">Pratinjau <?= e((string) $batch['number']) ?></div>
                            <div class="panel__sub"><?= e((string) $batch['file_name']) ?> ·
                                <?= count($rows) ?> baris · <?= e(marketplace_kind_label((string) $batch['kind'])) ?></div>
                        </div>
                        <div class="panel__actions">
                            <?= badge((string) $batch['status'], (string) $batch['status'] === 'IMPORTED' ? 'ok'
                                : ((string) $batch['status'] === 'PARTIAL' ? 'warn' : 'info')) ?>
                        </div>
                    </div>
                    <div class="panel__body stack">
                        <div class="metrics">
                            <?php
                            metric('Siap', (string) $counts['ready_count'], 'baris', 'brand');
                            metric('Belum dipetakan', (string) $counts['need_mapping_count'], 'SKU');
                            metric('Sudah pernah diimpor', (string) $counts['duplicate_count']);
                            metric('Perlu diperiksa', (string) $counts['error_count'], 'error');
                            ?>
                        </div>

                        <?php if ($isOrder && (string) $batch['status'] === 'IMPORTED' && $canCreate): ?>
                            <div class="alert alert--info">
                                <?= icon('info', 16) ?>
                                <div>Batch pesanan ini sudah diimpor. Bila kolom tanggal historis (mis. <em>Delivered Time</em> →
                                    tanggal selesai, <em>Sku Quantity of return</em> → jumlah retur) belum terbaca,
                                    segarkan dari data asli yang tersimpan — tanpa mengubah data sumber.
                                    <form method="post" action="<?= e(url($route)) ?>" class="inline-form" style="margin-top:6px;">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="hist_refresh">
                                        <input type="hidden" name="batch_id" value="<?= (int) $batch['id'] ?>">
                                        <button class="btn btn--ghost btn--sm" type="submit">
                                            Segarkan tanggal historis</button>
                                    </form>
                                </div>
                            </div>
                        <?php endif; ?>

                        <?php if ($checkable): ?>
                            <form method="post" action="<?= e(url($route)) ?>" class="stack" novalidate>
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="remap">
                                <input type="hidden" name="batch_id" value="<?= (int) $batch['id'] ?>">
                                <input type="hidden" name="return_tab" value="impor">
                                <div class="form-grid form-grid--3">
                                    <?php foreach ($fields as $field => $def): ?>
                                        <div class="field">
                                            <label for="map-<?= e($field) ?>"><?= e($def['label']) ?>
                                                <?= !empty($def['required']) ? '<span class="text-danger">*</span>' : '' ?></label>
                                            <select class="select" id="map-<?= e($field) ?>" name="map[<?= e($field) ?>]">
                                                <option value="">— tidak dipakai —</option>
                                                <?php foreach ($headers as $header): ?>
                                                    <option value="<?= e($header) ?>"
                                                        <?= ($map[$field] ?? '') === $header ? 'selected' : '' ?>>
                                                        <?= e($header) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                                <div class="row row--wrap">
                                    <button class="btn btn--ghost" type="submit">
                                        <?= icon('search', 15) ?> Simpan pemetaan &amp; validasi ulang
                                    </button>
                                </div>
                            </form>
                        <?php endif; ?>

                        <?php if ($checkable && $isOrder): ?>
                            <div class="row row--wrap">
                                <form method="post" action="<?= e(url($route)) ?>" class="inline-form" novalidate>
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="confirm_order">
                                    <input type="hidden" name="batch_id" value="<?= (int) $batch['id'] ?>">
                                    <input type="hidden" name="return_tab" value="impor">
                                    <button class="btn btn--primary" type="submit"
                                            <?= (string) $batch['status'] !== 'VALIDATED' ? 'disabled' : '' ?>
                                            data-confirm="Konfirmasi impor pesanan? Pesanan dibuat DIPROSES tanpa mengubah stok.">
                                        <?= icon('check', 15) ?> Konfirmasi impor pesanan
                                    </button>
                                </form>
                                <form method="post" action="<?= e(url($route)) ?>" class="inline-form" novalidate>
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="cancel_batch">
                                    <input type="hidden" name="batch_id" value="<?= (int) $batch['id'] ?>">
                                    <input type="hidden" name="return_tab" value="impor">
                                    <button class="btn btn--ghost" type="submit"
                                            data-confirm="Batalkan batch impor ini? Tidak ada data yang dibuat.">
                                        Batalkan batch
                                    </button>
                                </form>
                            </div>
                        <?php endif; ?>

                        <?php if ($checkable && $isOrder && marketplace_historical_can_write()): ?>
                            <div class="alert alert--warning">
                                <?= icon('warn', 16) ?>
                                <div><strong>Impor historis.</strong> Hanya untuk pesanan lampau (status Shopee
                                    Selesai). Lokasi sumber stok <strong>wajib dipilih</strong> — tidak ditebak
                                    sistem. Pesanan dibuat DIPROSES tanpa mengubah stok; stok baru diposting
                                    terpisah memakai tanggal peristiwa asli Shopee.</div>
                            </div>
                            <form method="post" action="<?= e(url($route)) ?>" class="stack stack--sm" novalidate>
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="confirm_order_historical">
                                <input type="hidden" name="batch_id" value="<?= (int) $batch['id'] ?>">
                                <input type="hidden" name="return_tab" value="impor">
                                <div class="form-grid">
                                    <div class="field">
                                        <label for="hist-loc">Lokasi sumber stok (wajib) <span class="text-danger">*</span></label>
                                        <select class="select" id="hist-loc" name="source_location" required>
                                            <option value="">— pilih lokasi —</option>
                                            <?php foreach (stock_locations() as $code => $labelText): ?>
                                                <option value="<?= e($code) ?>"><?= e($labelText) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <span class="hint">Tidak ada default. Bisa dibagi per kelompok lewat
                                            Koreksi sumber stok massal (halaman Pengiriman) sesudah konfirmasi.</span>
                                    </div>
                                </div>
                                <div class="row row--wrap">
                                    <button class="btn btn--primary" type="submit"
                                            <?= (string) $batch['status'] !== 'VALIDATED' ? 'disabled' : '' ?>
                                            data-confirm="Konfirmasi impor HISTORIS? Pesanan dibuat DIPROSES dengan lokasi yang dipilih, tanpa mengubah stok. Posting stok historis dilakukan terpisah.">
                                        <?= icon('check', 15) ?> Konfirmasi impor historis
                                    </button>
                                </div>
                            </form>
                        <?php endif; ?>

                        <?php if ($checkable && !$isOrder): ?>
                            <form method="post" action="<?= e(url($route)) ?>" class="stack" novalidate>
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="confirm_settlement">
                                <input type="hidden" name="batch_id" value="<?= (int) $batch['id'] ?>">
                                <input type="hidden" name="return_tab" value="impor">
                                <div class="form-grid">
                                    <div class="field">
                                        <label for="s-ref">Referensi pencairan <span class="text-danger">*</span></label>
                                        <input class="input" type="text" id="s-ref" name="reference" required
                                               maxlength="120" value="<?= e((string) ($batch['reference'] ?? '')) ?>">
                                    </div>
                                    <div class="field">
                                        <label for="s-date">Tanggal settlement</label>
                                        <input class="input" type="date" id="s-date" name="settlement_date"
                                               value="<?= e((string) ($batch['period_end'] ?? hpp_today())) ?>">
                                    </div>
                                </div>
                                <label class="check-row">
                                    <input type="checkbox" name="sync_refunds" value="1" checked>
                                    <span>Catat refund yang tercantum sebagai <strong>refund MARKETPLACE</strong>
                                        (tidak membuat kas keluar)</span>
                                </label>
                                <button class="btn btn--primary" type="submit"
                                        <?= (string) $batch['status'] !== 'VALIDATED' ? 'disabled' : '' ?>
                                        data-confirm="Konfirmasi settlement? Nilai bersih belum menjadi kas sampai pencairan dicatat.">
                                    <?= icon('check', 15) ?> Konfirmasi settlement
                                </button>
                            </form>
                            <form method="post" action="<?= e(url($route)) ?>" class="inline-form" novalidate>
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="cancel_batch">
                                <input type="hidden" name="batch_id" value="<?= (int) $batch['id'] ?>">
                                <input type="hidden" name="return_tab" value="impor">
                                <button class="btn btn--ghost" type="submit"
                                        data-confirm="Batalkan batch impor ini? Tidak ada data yang dibuat.">
                                    Batalkan batch
                                </button>
                            </form>
                        <?php endif; ?>
                    </div>

                    <div class="table-wrap">
                        <table class="table table--compact">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <?php if ($isOrder): ?>
                                        <th>ID Pesanan</th><th>Tanggal</th><th>SKU Marketplace</th>
                                        <th class="cell-actions">Qty</th><th class="cell-actions">Harga</th>
                                    <?php else: ?>
                                        <th>ID Pesanan</th><th class="cell-actions">Penjualan</th>
                                        <th class="cell-actions">Potongan</th><th class="cell-actions">Bersih</th>
                                    <?php endif; ?>
                                    <th>Status</th><th>Keterangan</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php if (!$rows): ?>
                                <?php render_empty_row($isOrder ? 9 : 8, 'Tidak ada baris'); ?>
                            <?php endif; ?>
                            <?php foreach ($rows as $row):
                                [$label, $tone] = $rowStatusMeta((string) $row['match_status']); ?>
                                <tr>
                                    <td class="small muted"><?= (int) $row['row_no'] ?></td>
                                    <?php if ($isOrder): ?>
                                        <td class="small"><?= e((string) ($row['external_order_id'] ?? '—')) ?>
                                            <div class="small muted"><?= e((string) ($row['status_raw'] ?? '')) ?></div>
                                            <?php if (!empty($row['ship_date']) || !empty($row['complete_date'])): ?>
                                                <div class="small muted">kirim <?= e(substr((string) ($row['ship_date'] ?? ''), 0, 10) ?: '—') ?>
                                                    · selesai <?= e(substr((string) ($row['complete_date'] ?? ''), 0, 10) ?: '—') ?></div>
                                            <?php endif; ?></td>
                                        <td class="small"><?= e((string) ($row['order_date'] ?? '—')) ?></td>
                                        <td class="small"><code><?= e((string) ($row['marketplace_sku'] ?? '—')) ?></code>
                                            <?php if (!empty($row['variant_name'])): ?>
                                                <div class="small muted"><?= e((string) $row['variant_name']) ?></div>
                                            <?php endif; ?></td>
                                        <td class="cell-actions small"><?= e((string) ($row['qty'] ?? '—')) ?></td>
                                        <td class="cell-actions small"><?= $row['price_minor'] !== null
                                            ? e(fmt_minor((int) $row['price_minor'])) : '—' ?></td>
                                    <?php else: ?>
                                        <td class="small"><?= e((string) ($row['external_order_id'] ?? '—')) ?></td>
                                        <td class="cell-actions small"><?= $row['gross_minor'] !== null
                                            ? e(fmt_minor((int) $row['gross_minor'])) : '—' ?></td>
                                        <td class="cell-actions small"><?= e(fmt_minor(
                                            (int) $row['discount_minor'] + (int) $row['admin_fee_minor']
                                            + (int) $row['service_fee_minor'] + (int) $row['promo_fee_minor']
                                            + (int) $row['affiliate_fee_minor'] + (int) $row['other_deduction_minor']
                                            + (int) $row['refund_minor'])) ?></td>
                                        <td class="cell-actions small"><?= $row['net_minor'] !== null
                                            ? e(fmt_minor((int) $row['net_minor'])) : '—' ?></td>
                                    <?php endif; ?>
                                    <td><?= badge($label, $tone) ?></td>
                                    <td class="small muted"><?= e((string) ($row['message'] ?? '')) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </section>
            <?php endif; ?>

            <?php
            $histBatch = $batch;
            $histMode = $histBatch !== null && (string) ($histBatch['import_mode'] ?? 'LIVE') === 'HISTORICAL';
            $histPosted = $histBatch !== null
                && in_array((string) $histBatch['status'], ['IMPORTED', 'PARTIAL'], true);
            $histIsOrder = $histBatch !== null && (string) $histBatch['kind'] === 'ORDER';
            if ($histMode && $histPosted && $histIsOrder && marketplace_historical_can_write()):
                $histCand = marketplace_historical_preview((int) $histBatch['id']);
                $histCandOrders = $histCand['orders'];
                ?>
                <section class="panel" id="panel-historical">
                    <div class="panel__head">
                        <div>
                            <div class="panel__title">Posting penjualan historis</div>
                            <div class="panel__sub">Tanggal kirim &amp; selesai asli Shopee ·
                                ledger bertanggal peristiwa · tanpa pembayaran/keuangan</div>
                        </div>
                        <div class="panel__actions"><?= badge('OWNER/ADMIN', 'info') ?></div>
                    </div>
                    <div class="panel__body stack stack--sm">
                        <?php if ($histPreview !== null): ?>
                            <?php $hp = $histPreview; ?>
                            <div class="alert <?= $hp['can_apply'] ? 'alert--info' : 'alert--danger' ?>">
                                <?= icon($hp['can_apply'] ? 'info' : 'warn', 16) ?>
                                <div><strong>Pratinjau posting historis (belum ada yang diubah)</strong>
                                    <?php if ($hp['reason'] !== ''): ?><br><?= e($hp['reason']) ?><?php endif; ?>
                                </div>
                            </div>
                            <div class="metrics">
                                <?php
                                metric('Pesanan akan diposting', (string) $hp['total_orders']);
                                metric('Dilewati', (string) count($hp['skipped']), 'tidak memenuhi syarat');
                                metric('Total qty', $hp['total_qty'] . ' pcs');
                                metric('SKU terdampak', (string) count($hp['skus']));
                                ?>
                            </div>
                            <?php if ($hp['skus']): ?>
                                <div class="table-wrap">
                                    <table class="table table--compact">
                                        <thead><tr><th>SKU</th><th>Produk</th><th>Ukuran</th><th>Lokasi</th>
                                            <th class="cell-actions">Butuh</th><th class="cell-actions">Tersedia</th>
                                            <th>Kecukupan</th><th>Batch FIFO (rekonstruksi)</th></tr></thead>
                                        <tbody>
                                        <?php foreach ($hp['skus'] as $sk): ?>
                                            <tr>
                                                <td><code><?= e((string) $sk['sku']) ?></code></td>
                                                <td class="small"><?= e((string) $sk['product']) ?></td>
                                                <td class="small"><?= e((string) ($sk['size'] !== '' ? $sk['size'] : '—')) ?></td>
                                                <td class="small"><?= e(stock_location_label((string) $sk['location'])) ?></td>
                                                <td class="cell-actions"><?= (int) $sk['qty'] ?></td>
                                                <td class="cell-actions"><?= (int) $sk['available'] ?></td>
                                                <td><?= $sk['enough'] ? badge('Cukup', 'ok') : badge('Kurang', 'danger') ?></td>
                                                <td class="small muted"><?php
                                                    $fifoParts = [];
                                                    foreach ($sk['fifo'] as $f) {
                                                        $fifoParts[] = ((string) ($f['batch_code'] ?? ('#' . $f['batch_id'])))
                                                            . ' × ' . (int) $f['qty'];
                                                    }
                                                    echo e($fifoParts ? implode(', ', $fifoParts) : '—');
                                                    ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                                <p class="small muted" style="margin:0;">
                                    Atribusi batch = rekonstruksi FIFO lapisan tertua yang tersedia saat ini
                                    (produksi tercatat Nov–Des 2026). HPP historis tidak dikarang: bila belum ada
                                    entri HPP yang berlaku, snapshot ditandai belum tersedia dan laporan laba
                                    tetap "belum final".
                                </p>
                            <?php endif; ?>
                            <?php if ($hp['skipped']): ?>
                                <details class="inline-details">
                                    <summary><?= count($hp['skipped']) ?> pesanan dilewati — lihat daftar</summary>
                                    <div class="table-wrap" style="margin-top:8px;">
                                        <table class="table table--compact">
                                            <thead><tr><th>Nomor</th><th>Alasan</th></tr></thead>
                                            <tbody>
                                            <?php foreach ($hp['skipped'] as $skp): ?>
                                                <tr><td class="small"><code><?= e((string) $skp['number']) ?></code></td>
                                                    <td class="small"><?= e((string) $skp['reason']) ?></td></tr>
                                            <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                </details>
                            <?php endif; ?>
                            <?php if ($hp['can_apply']): ?>
                                <form method="post" action="<?= e(url($route, ['tab' => 'impor', 'batch' => (int) $histBatch['id']])) ?>"
                                      class="stack stack--sm" novalidate>
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="historical_apply">
                                    <input type="hidden" name="batch_id" value="<?= (int) $histBatch['id'] ?>">
                                    <input type="hidden" name="return_tab" value="impor">
                                    <?php foreach ($hp['orders'] as $ho): ?>
                                        <input type="hidden" name="order_ids[]" value="<?= (int) $ho['id'] ?>">
                                    <?php endforeach; ?>
                                    <div class="field">
                                        <label for="hist-reason">Alasan posting historis <span class="text-danger">*</span></label>
                                        <input class="input" type="text" id="hist-reason" name="reason" maxlength="200" required
                                               placeholder="mis. pencatatan penjualan historis Shopee IMP-0001">
                                    </div>
                                    <div class="row row--wrap">
                                        <button class="btn btn--primary" type="submit"
                                                data-confirm="Posting <?= $hp['total_orders'] ?> pesanan historis? Stok berkurang <?= $hp['total_qty'] ?> pcs di lokasi masing-masing dengan tanggal peristiwa asli Shopee. Tindakan ini tidak bisa diulang.">
                                            <?= icon('check', 15) ?> Terapkan posting historis (<?= $hp['total_orders'] ?> pesanan)
                                        </button>
                                        <a class="btn btn--ghost" href="<?= e(url($route, ['tab' => 'impor', 'batch' => (int) $histBatch['id']])) ?>">Batal</a>
                                    </div>
                                </form>
                            <?php else: ?>
                                <div class="row row--wrap">
                                    <a class="btn btn--ghost" href="<?= e(url($route, ['tab' => 'impor', 'batch' => (int) $histBatch['id']])) ?>">Tutup pratinjau</a>
                                </div>
                            <?php endif; ?>
                        <?php endif; ?>

                        <?php if ($histCandOrders): ?>
                            <form method="post" action="<?= e(url($route, ['tab' => 'impor', 'batch' => (int) $histBatch['id']])) ?>" novalidate>
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="historical_preview">
                                <input type="hidden" name="batch_id" value="<?= (int) $histBatch['id'] ?>">
                                <input type="hidden" name="return_tab" value="impor">
                                <div class="table-wrap">
                                    <table class="table table--compact">
                                        <thead><tr>
                                            <th style="width:34px;"><input type="checkbox" data-check-all
                                                    aria-label="Pilih semua pesanan historis"></th>
                                            <th>Nomor</th><th>ID Shopee</th><th>Tanggal kirim</th><th>Tanggal selesai</th>
                                            <th>Lokasi</th><th class="cell-actions">Qty</th></tr></thead>
                                        <tbody>
                                        <?php foreach ($histCandOrders as $ho): ?>
                                            <tr>
                                                <td><input type="checkbox" name="order_ids[]" value="<?= (int) $ho['id'] ?>"
                                                           aria-label="Pilih <?= e((string) $ho['number']) ?>"></td>
                                                <td><code><?= e((string) $ho['number']) ?></code></td>
                                                <td class="small"><?= e((string) $ho['external_order_id']) ?></td>
                                                <td class="small"><?= e(substr((string) $ho['ship_date'], 0, 16)) ?></td>
                                                <td class="small"><?= e(substr((string) $ho['complete_date'], 0, 16)) ?></td>
                                                <td class="small"><?= e(stock_location_label((string) $ho['location'])) ?></td>
                                                <td class="cell-actions"><?= (int) $ho['qty'] ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                                <div class="row row--wrap" style="margin-top:10px;">
                                    <button class="btn btn--ghost" type="submit">
                                        <?= icon('search', 15) ?> Pratinjau posting historis
                                    </button>
                                    <span class="small muted">Pratinjau hanya menghitung — belum ada stok yang keluar.
                                        Pesanan yang sudah diserahkan / punya pergerakan stok otomatis dilewati.</span>
                                </div>
                            </form>
                        <?php else: ?>
                            <div class="alert alert--info"><?= icon('info', 16) ?>
                                <div>Tidak ada pesanan yang memenuhi syarat posting historis pada batch ini<?= $histCand['skipped'] ? ' (' . count($histCand['skipped']) . ' dilewati)' : '' ?>.</div>
                            </div>
                        <?php endif; ?>
                    </div>
                </section>
            <?php endif; ?>
        </div>

        <div class="stack">
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Riwayat impor</div>
                        <div class="panel__sub"><?= $batchTotal ?> batch · <?= e($channelLabel) ?></div>
                    </div>
                </div>
                <div class="panel__body stack stack--sm">
                    <?php if (!$batches): ?>
                        <div class="empty"><div class="empty__title">Belum ada impor</div>
                            <div>Unggah file pesanan atau settlement.</div></div>
                    <?php endif; ?>
                    <?php foreach ($batches as $item):
                        $isActive = $batch && (int) $batch['id'] === (int) $item['id']; ?>
                        <div class="meta-row">
                            <span class="meta-row__key">
                                <a href="<?= e(url($route, ['tab' => 'impor', 'batch' => $item['id']])) ?>">
                                    <code><?= e((string) $item['number']) ?></code></a>
                                <span class="small muted"><?= e((string) $item['file_name']) ?></span>
                                <span class="small muted"><?= e(fmt_datetime((string) $item['created_at'])) ?></span>
                            </span>
                            <span class="meta-row__val small">
                                <?= badge((string) $item['status'], (string) $item['status'] === 'IMPORTED' ? 'ok'
                                    : ((string) $item['status'] === 'PARTIAL' ? 'warn'
                                        : ((string) $item['status'] === 'CANCELLED' ? 'muted' : 'info'))) ?>
                                <span class="muted"><?= (int) $item['row_count'] ?> baris</span>
                            </span>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?php render_pagination($route, $batchPager['page'], $batchPager['pages'], $batchTotal,
                    ['tab' => 'impor']); ?>
            </section>
        </div>
    </div>
    <?php
    layout_app_end();
    exit;
}

// =====================================================================
// TAB SETTLEMENT
// =====================================================================
if ($tab === 'settlement') {
    $settlementId = (int) input('settlement', '0');
    $settlement = $settlementId > 0 ? marketplace_settlement_find($settlementId) : null;
    if ($settlement && (string) $settlement['channel'] !== $channel) {
        $settlement = null;
    }

    if ($settlement) {
        $received = marketplace_settlement_received((int) $settlement['id']);
        $status = marketplace_settlement_status($settlement);
        $meta = marketplace_settlement_status_meta($status);
        $lines = marketplace_settlement_lines((int) $settlement['id']);
        $remaining = max(0, (int) $settlement['net_settlement_minor'] - $received);
        $payouts = db_all(
            "SELECT p.*, a.name AS account_name, t.number AS tx_number
               FROM payments p
               LEFT JOIN finance_accounts a ON a.id = p.account_id
               LEFT JOIN finance_transactions t ON t.id = p.finance_tx_id
              WHERE p.doc_type = 'SETTLEMENT' AND p.doc_id = :id
              ORDER BY p.pay_date, p.id",
            [':id' => (int) $settlement['id']]
        );
        $accounts = finance_account_options();
        $methods = expense_payment_methods();
        ?>
        <div class="row row--wrap" style="margin-bottom:16px;">
            <a class="btn btn--ghost btn--sm" href="<?= e(url($route, ['tab' => 'settlement'])) ?>">
                <?= icon('chevron', 14) ?> Semua settlement</a>
            <span class="small muted">Nilai bersih bukan uang masuk — kas bertambah hanya saat pencairan dicatat.</span>
        </div>

        <div class="kpi-grid">
            <?php
            stat_card('Nilai penjualan', fmt_minor((int) $settlement['gross_sales_minor']),
                'bruto periode', 'brand', 'wallet');
            stat_card('Total potongan', fmt_minor(
                (int) $settlement['voucher_discount_minor'] + (int) $settlement['admin_fee_minor']
                + (int) $settlement['service_fee_minor'] + (int) $settlement['promo_fee_minor']
                + (int) $settlement['affiliate_fee_minor'] + (int) $settlement['other_deduction_minor']
                + (int) $settlement['refund_minor'] - (int) $settlement['adjustment_minor']
            ), 'analisis, bukan pengeluaran', 'warn', 'cart');
            stat_card('Nilai bersih', fmt_minor((int) $settlement['net_settlement_minor']),
                'yang akan dicairkan', 'info', 'check');
            stat_card('Sudah diterima', fmt_minor($received),
                'sisa ' . fmt_minor($remaining), $remaining > 0 ? 'warn' : 'ok', 'history');
            ?>
        </div>

        <div class="grid grid--sidebar">
            <div class="stack">
                <section class="panel">
                    <div class="panel__head">
                        <div>
                            <div class="panel__title"><?= e((string) $settlement['number']) ?>
                                <?= badge($meta['label'], $meta['tone']) ?></div>
                            <div class="panel__sub">Referensi <?= e((string) $settlement['reference']) ?> ·
                                <?= e(fmt_date((string) $settlement['settlement_date'])) ?></div>
                        </div>
                    </div>
                    <div class="panel__body stack stack--sm">
                        <div class="metrics">
                            <?php
                            metric('Voucher / subsidi', fmt_minor((int) $settlement['voucher_discount_minor']));
                            metric('Biaya administrasi', fmt_minor((int) $settlement['admin_fee_minor']));
                            metric('Biaya layanan', fmt_minor((int) $settlement['service_fee_minor']));
                            metric('Promosi', fmt_minor((int) $settlement['promo_fee_minor']));
                            metric('Affiliate', fmt_minor((int) $settlement['affiliate_fee_minor']));
                            metric('Potongan lain', fmt_minor((int) $settlement['other_deduction_minor']));
                            metric('Refund', fmt_minor((int) $settlement['refund_minor']));
                            metric('Penyesuaian', fmt_minor((int) $settlement['adjustment_minor']));
                            ?>
                        </div>
                        <?php if ((int) $settlement['fees_from_file'] === 0): ?>
                            <div class="alert alert--info" style="margin:0;">
                                <?= icon('info', 16) ?>
                                <div>File tidak memuat rincian potongan. Selisih penjualan − bersih dicatat
                                    sebagai <strong>potongan lain</strong> (agregat), bukan dikarang.</div>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($settlement['note'])): ?>
                            <p class="small muted"><?= e((string) $settlement['note']) ?></p>
                        <?php endif; ?>
                    </div>
                </section>

                <section class="panel">
                    <div class="panel__head">
                        <div>
                            <div class="panel__title">Pencairan</div>
                            <div class="panel__sub">Setiap penerimaan = tepat satu transaksi kas</div>
                        </div>
                    </div>
                    <div class="table-wrap">
                        <table class="table">
                            <thead>
                                <tr><th>Tanggal</th><th class="cell-actions">Nominal</th><th>Metode</th>
                                    <th>Akun</th><th>Transaksi</th></tr>
                            </thead>
                            <tbody>
                            <?php if (!$payouts): ?>
                                <?php render_empty_row(5, 'Belum dicairkan',
                                    'Catat pencairan saat uang benar-benar masuk.'); ?>
                            <?php endif; ?>
                            <?php foreach ($payouts as $payout): ?>
                                <tr>
                                    <td class="small"><?= e(fmt_date((string) $payout['pay_date'])) ?></td>
                                    <td class="cell-actions"><strong><?= e(fmt_minor((int) $payout['amount_minor'])) ?></strong></td>
                                    <td class="small"><?= e(expense_payment_method_label((string) $payout['method'])) ?></td>
                                    <td class="small"><?= e((string) ($payout['account_name'] ?? '—')) ?></td>
                                    <td class="small"><code><?= e((string) ($payout['tx_number'] ?? '—')) ?></code></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </section>

                <section class="panel">
                    <div class="panel__head">
                        <div>
                            <div class="panel__title">Rincian per pesanan</div>
                            <div class="panel__sub"><?= count($lines) ?> baris</div>
                        </div>
                    </div>
                    <div class="table-wrap">
                        <table class="table table--compact">
                            <thead>
                                <tr><th>ID Pesanan</th><th class="cell-actions">Penjualan</th>
                                    <th class="cell-actions">Admin</th><th class="cell-actions">Layanan</th>
                                    <th class="cell-actions">Promosi</th><th class="cell-actions">Affiliate</th>
                                    <th class="cell-actions">Lain</th><th class="cell-actions">Refund</th>
                                    <th class="cell-actions">Bersih</th><th></th></tr>
                            </thead>
                            <tbody>
                            <?php if (!$lines): ?>
                                <?php render_empty_row(10, 'Tidak ada rincian'); ?>
                            <?php endif; ?>
                            <?php foreach ($lines as $line): ?>
                                <tr>
                                    <td class="small"><code><?= e((string) ($line['external_order_id'] ?? '—')) ?></code>
                                        <?php if (!empty($line['order_number'])): ?>
                                            <div class="small muted"><?= e((string) $line['order_number']) ?></div>
                                        <?php endif; ?></td>
                                    <td class="cell-actions small"><?= e(fmt_minor((int) $line['gross_minor'])) ?></td>
                                    <td class="cell-actions small"><?= e(fmt_minor((int) $line['admin_fee_minor'])) ?></td>
                                    <td class="cell-actions small"><?= e(fmt_minor((int) $line['service_fee_minor'])) ?></td>
                                    <td class="cell-actions small"><?= e(fmt_minor((int) $line['promo_fee_minor'])) ?></td>
                                    <td class="cell-actions small"><?= e(fmt_minor((int) $line['affiliate_fee_minor'])) ?></td>
                                    <td class="cell-actions small"><?= e(fmt_minor((int) $line['other_deduction_minor'])) ?></td>
                                    <td class="cell-actions small"><?= e(fmt_minor((int) $line['refund_minor'])) ?></td>
                                    <td class="cell-actions small"><strong><?= e(fmt_minor((int) $line['net_minor'])) ?></strong></td>
                                    <td class="cell-actions">
                                        <?php if ((int) $line['refund_minor'] > 0 && $line['sales_order_id'] !== null): ?>
                                            <?= badge('Refund tercatat', 'danger') ?>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </section>
            </div>

            <div class="stack">
                <?php if ($canPay && $remaining > 0): ?>
                    <section class="panel">
                        <div class="panel__head">
                            <div>
                                <div class="panel__title">Catat pencairan</div>
                                <div class="panel__sub">Sisa <?= e(fmt_minor($remaining)) ?></div>
                            </div>
                        </div>
                        <div class="panel__body">
                            <form method="post" action="<?= e(url($route)) ?>" class="stack" novalidate>
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="payout">
                                <input type="hidden" name="settlement_id" value="<?= (int) $settlement['id'] ?>">
                                <input type="hidden" name="return_tab" value="settlement">
                                <input type="hidden" name="pay_token" value="<?= e(bin2hex(random_bytes(16))) ?>">

                                <div class="form-grid">
                                    <div class="field">
                                        <label for="p-amount">Nominal (Rp) <span class="text-danger">*</span></label>
                                        <input class="input" type="text" id="p-amount" name="amount" required
                                               inputmode="numeric" value="<?= (int) round($remaining / 100) ?>">
                                        <span class="hint">Boleh bertahap — tidak melebihi sisa.</span>
                                    </div>
                                    <div class="field">
                                        <label for="p-date">Tanggal masuk <span class="text-danger">*</span></label>
                                        <input class="input" type="date" id="p-date" name="pay_date" required
                                               value="<?= e(hpp_today()) ?>">
                                    </div>
                                    <div class="field">
                                        <label for="p-account">Akun penerima</label>
                                        <select class="select" id="p-account" name="account_id">
                                            <?php foreach ($accounts as $id => $label): ?>
                                                <option value="<?= (int) $id ?>"><?= e($label) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="field">
                                        <label for="p-method">Metode</label>
                                        <select class="select" id="p-method" name="method">
                                            <?php foreach ($methods as $code => $label): ?>
                                                <option value="<?= e($code) ?>"
                                                    <?= $code === 'BANK_TRANSFER' ? 'selected' : '' ?>>
                                                    <?= e($label) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                </div>
                                <div class="field">
                                    <label for="p-ref">Referensi transfer</label>
                                    <input class="input" type="text" id="p-ref" name="reference" maxlength="80">
                                </div>
                                <div class="field">
                                    <label for="p-note">Catatan</label>
                                    <input class="input" type="text" id="p-note" name="note" maxlength="300">
                                </div>
                                <div class="field">
                                    <label for="p-override">Alasan penyesuaian (bila melebihi sisa)</label>
                                    <input class="input" type="text" id="p-override" name="override_reason"
                                           maxlength="200" placeholder="opsional">
                                </div>
                                <button class="btn btn--primary" type="submit"
                                        data-confirm="Catat pencairan ini sebagai uang masuk Kas &amp; Bank?">
                                    <?= icon('check', 15) ?> Simpan pencairan
                                </button>
                                <p class="small muted">Setelah dicatat, nominal settlement terkunci. Koreksi
                                    lewat void transaksi di Kas &amp; Bank.</p>
                            </form>
                        </div>
                    </section>
                <?php elseif ($remaining <= 0): ?>
                    <section class="panel">
                        <div class="panel__body">
                            <div class="alert alert--success" style="margin:0;">
                                <?= icon('check', 16) ?>
                                <div>Settlement ini sudah diterima penuh.</div>
                            </div>
                        </div>
                    </section>
                <?php endif; ?>

                <?php if (!$canPay): ?>
                    <section class="panel">
                        <div class="panel__body">
                            <p class="small muted">Pencairan dicatat oleh pemegang izin
                                <strong>Kas &amp; Bank</strong> (Finance). Anda dapat melihat rinciannya.</p>
                        </div>
                    </section>
                <?php endif; ?>
            </div>
        </div>
        <?php
        layout_app_end();
        exit;
    }

    $filters = ['channel' => $channel, 'from' => $from, 'to' => $to];
    $total = marketplace_settlement_count($filters);
    $pager = paginate($total, 20);
    $settlements = marketplace_settlement_list($filters, $pager['perPage'], $pager['offset']);
    ?>
    <div class="kpi-grid">
        <?php
        stat_card('Nilai penjualan', fmt_minor($settlementSummary['gross']), 'bruto', 'brand', 'wallet');
        stat_card('Potongan', fmt_minor($settlementSummary['deductions']), 'analisis', 'warn', 'cart');
        stat_card('Nilai bersih', fmt_minor($settlementSummary['net']), $settlementSummary['count'] . ' settlement', 'info', 'check');
        stat_card('Sudah diterima', fmt_minor($settlementSummary['received']),
            'belum cair ' . fmt_minor($settlementSummary['outstanding']),
            $settlementSummary['outstanding'] > 0 ? 'warn' : 'ok', 'history');
        ?>
    </div>

    <section class="panel">
        <div class="panel__head">
            <div>
                <div class="panel__title">Settlement <?= e($channelLabel) ?></div>
                <div class="panel__sub"><?= $total ?> dokumen · pencairan bisa bertahap</div>
            </div>
            <div class="panel__actions">
                <a class="btn btn--ghost btn--sm"
                   href="<?= e(url($route, ['tab' => 'impor'])) ?>"><?= icon('plus', 14) ?> Impor settlement</a>
            </div>
        </div>
        <div class="panel__body panel__body--tight" style="border-bottom:1px solid var(--border);">
            <form method="get" action="index.php" class="filter-bar">
                <input type="hidden" name="r" value="<?= e($route) ?>">
                <input type="hidden" name="tab" value="settlement">
                <div class="field">
                    <label for="st-from">Dari</label>
                    <input class="input" type="date" id="st-from" name="from" value="<?= e($from) ?>">
                </div>
                <div class="field">
                    <label for="st-to">Sampai</label>
                    <input class="input" type="date" id="st-to" name="to" value="<?= e($to) ?>">
                </div>
                <button class="btn btn--ghost" type="submit"><?= icon('search', 15) ?> Terapkan</button>
            </form>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr><th>Nomor</th><th>Referensi</th><th>Tanggal</th><th class="cell-actions">Penjualan</th>
                        <th class="cell-actions">Potongan</th><th class="cell-actions">Bersih</th>
                        <th class="cell-actions">Diterima</th><th>Status</th><th></th></tr>
                </thead>
                <tbody>
                <?php if (!$settlements): ?>
                    <?php render_empty_row(9, 'Belum ada settlement',
                        'Impor file settlement pada tab Impor.'); ?>
                <?php endif; ?>
                <?php foreach ($settlements as $row):
                    $status = marketplace_settlement_status($row);
                    $meta = marketplace_settlement_status_meta($status);
                    $deduction = (int) $row['voucher_discount_minor'] + (int) $row['admin_fee_minor']
                        + (int) $row['service_fee_minor'] + (int) $row['promo_fee_minor']
                        + (int) $row['affiliate_fee_minor'] + (int) $row['other_deduction_minor']
                        + (int) $row['refund_minor'] - (int) $row['adjustment_minor']; ?>
                    <tr>
                        <td><code><?= e((string) $row['number']) ?></code></td>
                        <td class="small"><?= e((string) $row['reference']) ?></td>
                        <td class="small"><?= e(fmt_date((string) $row['settlement_date'])) ?></td>
                        <td class="cell-actions small"><?= e(fmt_minor((int) $row['gross_sales_minor'])) ?></td>
                        <td class="cell-actions small"><?= e(fmt_minor($deduction)) ?></td>
                        <td class="cell-actions"><strong><?= e(fmt_minor((int) $row['net_settlement_minor'])) ?></strong></td>
                        <td class="cell-actions small"><?= e(fmt_minor((int) $row['received_minor'])) ?></td>
                        <td><?= badge($meta['label'], $meta['tone']) ?></td>
                        <td class="cell-actions">
                            <a class="btn btn--ghost btn--sm"
                               href="<?= e(url($route, ['tab' => 'settlement', 'settlement' => $row['id']])) ?>">Buka</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php render_pagination($route, $pager['page'], $pager['pages'], $total, array_filter([
            'tab' => 'settlement', 'from' => $from, 'to' => $to,
        ])); ?>
    </section>
    <?php
    layout_app_end();
    exit;
}

// =====================================================================
// TAB KEUANGAN (v19) — laporan keuangan TikTok (Detail pesanan, Laporan,
// Riwayat penarikan, Penjelasan tentang biaya) + pratinjau impor.
// =====================================================================
if ($tab === 'keuangan') {
    require APP_ROOT . '/pages/sales/_marketplace_finance.php';
    layout_app_end();
    exit;
}

// =====================================================================
// TAB PERBAIKAN ID (v19) — perbaikan ID pesanan yang rusak (notasi ilmiah)
// lewat pemetaan + bukti + persetujuan.
// =====================================================================
if ($tab === 'idfix') {
    require APP_ROOT . '/pages/sales/_marketplace_idfix.php';
    layout_app_end();
    exit;
}

// =====================================================================
// TAB PEMETAAN SKU — PUSAT PEMETAAN (v17)
//
// Satu halaman: tambah pemetaan, daftar Shopee+TikTok, belum dikenali,
// dan riwayat. Panel lama (SKU-maps terpisah + pemetaan produk/variasi)
// digabung di sini agar tidak ada dua tempat mengelola hal yang sama.
// =====================================================================
$unmapped = marketplace_unmapped_skus(null);
?>
<?php require APP_ROOT . '/pages/sales/_marketplace_mapping.php'; ?>
<?php
layout_app_end();

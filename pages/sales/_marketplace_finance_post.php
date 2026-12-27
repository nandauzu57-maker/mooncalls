<?php
/**
 * Handler POST tab Keuangan (impor laporan keuangan, penarikan → kas/bank)
 * dan Perbaikan ID. Di-include dari dalam blok try POST _marketplace.php.
 *
 * Variabel dari induk: $action, $channel, $route, $backTo, $tab, $returnTab, $canCreate.
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

// --- Impor laporan keuangan (workbook multi-sheet) -------------------------
if ($action === 'fin_upload') {
    require_permission($route, 'CREATE');
    $file = $_FILES['finance_file'] ?? null;
    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $err = is_array($file) ? (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
        $msg = match ($err) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Ukuran file melebihi batas server.',
            UPLOAD_ERR_NO_FILE => 'Pilih file laporan keuangan terlebih dahulu.',
            default => 'File gagal diunggah. Coba lagi.',
        };
        throw new MarketplaceFinanceException($msg);
    }
    $tmp = (string) $file['tmp_name'];
    $name = (string) ($file['name'] ?? 'laporan.xlsx');
    if (!is_uploaded_file($tmp)) {
        throw new MarketplaceFinanceException('Berkas unggahan tidak sah.');
    }
    $res = mf_batch_create_from_file($tmp, $name, $channel, (string) input('note', ''));
    flash('success', 'Laporan keuangan "' . sheet_safe_filename($name) . '" dibaca ('
        . $res['number'] . '). Periksa pratinjau lalu konfirmasi.');
    $backTo(['tab' => 'keuangan', 'fbatch' => (int) $res['id']]);
}

if ($action === 'fin_confirm') {
    require_permission($route, 'CREATE');
    $batchId = input_int('fbatch_id');
    $res = mf_batch_confirm($batchId, $channel, [
        'allow_partial' => (string) input('allow_partial', '') === '1',
    ]);
    flash('success', 'Laporan keuangan diimpor: ' . $res['periods'] . ' periode, '
        . $res['details'] . ' transaksi detail, ' . $res['withdrawals'] . ' baris penarikan'
        . ($res['duplicates'] > 0 ? ', ' . $res['duplicates'] . ' duplikat dilewati' : '')
        . ($res['skipped_unknown'] > 0 ? ', ' . $res['skipped_unknown'] . ' baris belum dikenali dilewati' : '')
        . '. Tidak ada stok atau pesanan yang diubah.');
    $backTo(['tab' => 'keuangan']);
}

if ($action === 'fin_cancel') {
    require_permission($route, 'CREATE');
    mf_batch_cancel(input_int('fbatch_id'), $channel);
    flash('success', 'Batch keuangan dibatalkan (belum ada data yang diimpor).');
    $backTo(['tab' => 'keuangan']);
}

if ($action === 'fin_revalidate') {
    require_permission($route, 'CREATE');
    $batchId = input_int('fbatch_id');
    mf_batch_revalidate($batchId, $channel);
    flash('success', 'Pratinjau divalidasi ulang terhadap data terbaru.');
    $backTo(['tab' => 'keuangan', 'fbatch' => $batchId]);
}

// --- Catat penarikan berhasil ke kas/bank ---------------------------------
if ($action === 'wd_post') {
    require_permission('finance.cash', 'CREATE');
    $wid = input_int('withdrawal_id');
    $accountId = input_int('account_id');
    $res = mf_post_withdrawal_to_cash($wid, $accountId);
    if ($res['posted']) {
        flash('success', 'Penarikan ' . fmt_minor((int) $res['amount_minor']) . ' dicatat ke Kas & Bank ('
            . $res['tx_number'] . '). Ini uang masuk ke rekening — bukan omzet penjualan.');
    } else {
        flash('info', (string) ($res['skipped'] ?? 'Sudah tercatat.'));
    }
    $backTo(['tab' => 'keuangan']);
}

// --- Perbaikan ID pesanan --------------------------------------------------
if ($action === 'idrep_propose') {
    require_permission($route, 'EDIT');
    if (!marketplace_correction_can_write()) {
        throw new MarketplaceRepairException('Perbaikan ID hanya untuk OWNER/ADMIN.');
    }
    $orderId = input_int('sales_order_id');
    $res = marketplace_repair_propose($orderId, (string) input('new_external_id', ''), null, (string) input('note', ''));
    flash('success', 'Usulan perbaikan ID disimpan (status: menunggu persetujuan).');
    $backTo(['tab' => 'idfix']);
}

if ($action === 'idrep_decide') {
    require_permission($route, 'EDIT');
    if (!marketplace_correction_can_write()) {
        throw new MarketplaceRepairException('Perbaikan ID hanya untuk OWNER/ADMIN.');
    }
    $repairId = input_int('repair_id');
    $decision = strtoupper((string) input('decision', ''));
    marketplace_repair_decide($repairId, $decision, (string) input('note', ''));
    flash('success', $decision === 'APPROVED' ? 'Usulan perbaikan ID disetujui — siap diterapkan.' : 'Usulan perbaikan ID ditolak.');
    $backTo(['tab' => 'idfix']);
}

if ($action === 'idrep_apply') {
    require_permission($route, 'EDIT');
    if (!marketplace_correction_can_write()) {
        throw new MarketplaceRepairException('Perbaikan ID hanya untuk OWNER/ADMIN.');
    }
    $res = marketplace_repair_apply(input_int('repair_id'));
    flash('success', 'ID pesanan ' . $res['number'] . ' diperbaiki: "' . $res['old'] . '" → "' . $res['new']
        . '". ID lama tetap tersimpan di pemetaan perbaikan.');
    $backTo(['tab' => 'idfix']);
}

// --- Segarkan kolom tanggal historis (Delivered Time / Sku Quantity of return)
if ($action === 'hist_refresh') {
    require_permission($route, 'CREATE');
    $batchId = input_int('batch_id');
    $res = marketplace_refresh_historical_fields($batchId);
    flash('success', 'Field tanggal historis disegarkan: ' . $res['ship'] . ' tanggal kirim, '
        . $res['complete'] . ' tanggal selesai, ' . $res['returned'] . ' jumlah retur (dari data asli).');
    $backTo(['tab' => 'impor', 'batch' => $batchId]);
}

// --- Setujui profil format --------------------------------------------------
if ($action === 'fmt_approve') {
    require_permission($route, 'CREATE');
    marketplace_format_profile_approve(input_int('profile_id'), (string) input('note', ''));
    flash('success', 'Profil format disetujui dan disimpan untuk impor berikutnya.');
    $backTo(['tab' => 'keuangan']);
}

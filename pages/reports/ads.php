<?php
/**
 * Laporan → Advertising (S12).
 *
 * Laporan ini READ-ONLY terhadap data transaksi. Satu-satunya aksi POST adalah
 * impor file laporan iklan (analisis & rekonsiliasi) — impor TIDAK PERNAH
 * membuat pengeluaran, pembayaran, atau transaksi kas. Biaya iklan tetap
 * dicatat manual di S10 (Pengeluaran).
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/_shared.php';

$canCreate = can('reports.ads', 'CREATE');
$canEdit = can('reports.ads', 'EDIT');

$tab = filter_value('tab', ['ringkasan', 'impor', 'rekonsiliasi']);
$tab = $tab === '' ? 'ringkasan' : $tab;

$back = static function (array $params = []): never {
    redirect_to('reports.ads', $params);
};

if (is_post()) {
    csrf_guard();

    try {
        $action = (string) input('action', '');

        if ($action === 'upload') {
            require_permission('reports.ads', 'CREATE');
            $platform = strtoupper((string) input('platform', ''));
            $kind = strtoupper((string) input('kind', 'COST'));
            if (!ads_platform_valid($platform)) {
                throw new AdsException('Pilih platform iklan (Shopee Ads / TikTok Shop Ads).');
            }
            if (!ads_kind_valid($kind)) {
                throw new AdsException('Pilih jenis laporan (performa atau biaya).');
            }

            $read = ads_read_upload($_FILES['file'] ?? []);
            if (!$read['ok']) {
                throw new AdsException((string) $read['error']);
            }

            $batch = ads_batch_create($platform, $kind, $read, [], [
                'period_start' => (string) input('period_start', ''),
                'period_end' => (string) input('period_end', ''),
                'note' => (string) input('note', ''),
            ]);
            $adsValidated = ads_batch_validate($batch['id']);
            if (!empty($adsValidated['error'])) {
                flash('warning', (string) $adsValidated['error']);
            }

            foreach ($batch['warnings'] as $warning) {
                flash('warning', $warning);
            }
            flash('success', 'File "' . $read['name'] . '" dibaca: ' . count($read['rows'])
                . ' baris. Periksa pemetaan kolom dan pratinjau sebelum konfirmasi.');
            $back(['tab' => 'impor', 'batch' => $batch['id']]);
        }

        if ($action === 'remap') {
            require_permission('reports.ads', 'CREATE');
            $batchId = input_int('batch_id');
            $batch = ads_batch_find($batchId);
            if (!$batch) {
                throw new AdsException('Batch impor iklan tidak ditemukan.');
            }
            $map = is_array($_POST['map'] ?? null) ? $_POST['map'] : [];
            $result = ads_batch_remap($batchId, $map);
            flash($result['error'] ? 'error' : 'success',
                $result['error'] ?: 'Pemetaan kolom disimpan & data divalidasi ulang.');
            $back(['tab' => 'impor', 'batch' => $batchId]);
        }

        if ($action === 'confirm') {
            require_permission('reports.ads', 'CREATE');
            $batchId = input_int('batch_id');
            $result = ads_batch_confirm($batchId);
            flash('success', 'Impor ' . $result['number'] . ' dikonfirmasi: ' . $result['valid']
                . ' baris masuk laporan. Impor ini tidak membuat pengeluaran — catat biaya iklan di menu Pengeluaran.');
            $back(['tab' => 'ringkasan']);
        }

        if ($action === 'cancel') {
            require_permission('reports.ads', 'CREATE');
            ads_batch_cancel(input_int('batch_id'));
            flash('success', 'Batch impor iklan dibatalkan — tidak ada data yang dipakai laporan.');
            $back(['tab' => 'impor']);
        }

        throw new AdsException('Aksi tidak dikenal.');
    } catch (AdsException $e) {
        flash('error', $e->getMessage());
        $back(['tab' => (string) input('return_tab', 'impor'),
            'batch' => input_int('batch_id') ?: null]);
    } catch (Throwable $e) {
        error_log('[MOONCALLS NEXT] reports.ads: ' . $e->getMessage());
        flash('error', 'Data gagal diproses. Coba lagi.');
        $back(['tab' => (string) input('return_tab', 'impor')]);
    }
}

$period = report_period();
$from = $period['from'];
$to = $period['to'];

$platformFilter = filter_value('platform', array_keys(ads_platforms()));
$summary = ads_summary($from, $to, $platformFilter !== '' ? ['platform' => $platformFilter] : []);
$byPlatform = ads_platform_breakdown($from, $to);
$campaigns = ads_campaign_rows($from, $to, $platformFilter !== '' ? ['platform' => $platformFilter] : []);
$trend = ads_trend($from, $to, $platformFilter !== '' ? ['platform' => $platformFilter] : []);
$recon = report_ads_reconciliation($from, $to);

$pageTitle = 'Laporan Advertising';
$pageSubtitle = 'Laporan';
layout_app_start($pageTitle, $pageSubtitle);
?>
<div class="page-intro">
    <span class="section-label">Laporan</span>
    <h1>Laporan Advertising</h1>
    <p>Impor laporan iklan Shopee Ads &amp; TikTok Shop Ads untuk <strong>analisis dan rekonsiliasi</strong>.
        Impor tidak pernah membuat transaksi — biaya iklan tetap dicatat manual di
        <a href="<?= e(url('finance.expense')) ?>">Pengeluaran</a>, sehingga tidak ada biaya yang
        tercatat dua kali.</p>
</div>

<div class="tabs">
    <a class="tabs__link <?= $tab === 'ringkasan' ? 'is-active' : '' ?>"
       href="<?= e(url('reports.ads', ['tab' => 'ringkasan'])) ?>">Ringkasan</a>
    <a class="tabs__link <?= $tab === 'impor' ? 'is-active' : '' ?>"
       href="<?= e(url('reports.ads', ['tab' => 'impor'])) ?>">Impor File</a>
    <a class="tabs__link <?= $tab === 'rekonsiliasi' ? 'is-active' : '' ?>"
       href="<?= e(url('reports.ads', ['tab' => 'rekonsiliasi'])) ?>">Rekonsiliasi</a>
</div>

<?php
report_filter_bar('reports.ads', $period, ['tab' => $tab], [
    ['key' => 'platform', 'label' => 'Platform', 'type' => 'select',
        'options' => ['SHOPEE' => 'Shopee Ads', 'TIKTOK' => 'TikTok Shop Ads'],
        'value' => $platformFilter, 'empty' => 'Semua platform'],
]);
?>

<?php if ($tab === 'ringkasan'): ?>
    <div class="kpi-grid">
        <?php
        stat_card('Biaya iklan (file)', fmt_minor($summary['spend_minor']),
            $summary['cost_rows'] . ' baris biaya + ' . $summary['performance_rows'] . ' baris performa',
            'brand', 'wallet');
        stat_card('Penjualan teratribusi', fmt_minor($summary['attributed_sales_minor']),
            'bukan omzet resmi', 'info', 'cart');
        stat_card('ROAS', $summary['roas'] !== null ? number_format($summary['roas'], 2, ',', '.') . '×' : '—',
            $summary['roas'] === null ? 'butuh data biaya & penjualan' : 'penjualan ÷ biaya',
            $summary['roas'] === null ? 'muted' : 'ok', 'chart');
        stat_card('Biaya aktual (Pengeluaran)', fmt_minor($summary['actual_expense_minor']),
            $summary['actual_expense_docs'] . ' dokumen Marketing',
            $summary['difference_minor'] === 0 ? 'ok' : 'warn', 'check');
        ?>
    </div>

    <div class="metrics" style="margin-bottom:18px;">
        <?php
        metric('Impresi', fmt_number((float) $summary['impressions']));
        metric('Klik', fmt_number((float) $summary['clicks']));
        metric('CTR', $summary['ctr'] !== null ? fmt_percent($summary['ctr']) : '—', 'klik ÷ impresi');
        metric('Pesanan teratribusi', fmt_number((float) $summary['attributed_orders']));
        metric('Unit teratribusi', fmt_number((float) $summary['attributed_units']));
        metric('CPC', report_money_or_dash($summary['cpc_minor']), 'biaya ÷ klik');
        metric('CPM', report_money_or_dash($summary['cpm_minor']), 'biaya per 1000 impresi');
        metric('Konversi', $summary['cvr'] !== null ? fmt_percent($summary['cvr']) : '—', 'pesanan ÷ klik');
        ?>
    </div>

    <div class="grid grid--sidebar">
        <section class="panel">
            <div class="panel__head">
                <div>
                    <div class="panel__title">Perbandingan platform</div>
                    <div class="panel__sub">Shopee Ads &amp; TikTok Shop Ads</div>
                </div>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr><th>Platform</th><th class="cell-actions">Biaya</th>
                            <th class="cell-actions">Penjualan teratribusi</th><th class="cell-actions">ROAS</th>
                            <th class="cell-actions">Impresi</th><th class="cell-actions">Klik</th>
                            <th class="cell-actions">Pesanan</th></tr>
                    </thead>
                    <tbody>
                    <?php if (array_sum(array_map(static fn(array $r): int => (int) $r['spend_minor'], $byPlatform)) === 0): ?>
                        <?php render_empty_row(7, 'Belum ada data iklan yang diimpor',
                            'Unggah file laporan iklan pada tab Impor File.'); ?>
                    <?php endif; ?>
                    <?php foreach ($byPlatform as $platform => $row): ?>
                        <tr>
                            <td><strong><?= e((string) $row['label']) ?></strong></td>
                            <td class="cell-actions small"><?= e(fmt_minor((int) $row['spend_minor'])) ?></td>
                            <td class="cell-actions small"><?= e(fmt_minor((int) $row['attributed_sales_minor'])) ?></td>
                            <td class="cell-actions small"><?= $row['roas'] !== null
                                ? number_format((float) $row['roas'], 2, ',', '.') . '×' : '—' ?></td>
                            <td class="cell-actions small"><?= e(fmt_number((float) $row['impressions'])) ?></td>
                            <td class="cell-actions small"><?= e(fmt_number((float) $row['clicks'])) ?></td>
                            <td class="cell-actions small"><?= e(fmt_number((float) $row['attributed_orders'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel__head">
                <div>
                    <div class="panel__title">Tren biaya iklan</div>
                    <div class="panel__sub">Per tanggal pada file</div>
                </div>
            </div>
            <div class="panel__body">
                <?php
                $chart = [];
                foreach ($trend as $row) {
                    $chart[] = ['label' => substr((string) $row['day'], 5), 'value' => (int) $row['spend_minor']];
                }
                report_bar_chart($chart, 'Batang = biaya iklan per tanggal menurut file yang diimpor.');
                ?>
            </div>
        </section>
    </div>

    <section class="panel" style="margin-top:18px;">
        <div class="panel__head">
            <div>
                <div class="panel__title">Campaign (biaya terbesar)</div>
                <div class="panel__sub"><?= count($campaigns) ?> campaign</div>
            </div>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr><th>Platform</th><th>Campaign</th><th class="cell-actions">Biaya</th>
                        <th class="cell-actions">Penjualan</th><th class="cell-actions">ROAS</th>
                        <th class="cell-actions">Impresi</th><th class="cell-actions">Klik</th>
                        <th class="cell-actions">Pesanan</th></tr>
                </thead>
                <tbody>
                <?php if (!$campaigns): ?>
                    <?php render_empty_row(8, 'Belum ada data campaign'); ?>
                <?php endif; ?>
                <?php foreach ($campaigns as $row):
                    $spend = (int) $row['spend_minor'];
                    $sales = (int) $row['sales_minor']; ?>
                    <tr>
                        <td class="small"><?= e(ads_platform_label((string) $row['platform'])) ?></td>
                        <td class="small"><?= e((string) $row['campaign']) ?></td>
                        <td class="cell-actions small"><?= e(fmt_minor($spend)) ?></td>
                        <td class="cell-actions small"><?= e(fmt_minor($sales)) ?></td>
                        <td class="cell-actions small"><?= $spend > 0 ? number_format($sales / $spend, 2, ',', '.') . '×' : '—' ?></td>
                        <td class="cell-actions small"><?= e(fmt_number((float) $row['impressions'])) ?></td>
                        <td class="cell-actions small"><?= e(fmt_number((float) $row['clicks'])) ?></td>
                        <td class="cell-actions small"><?= e(fmt_number((float) $row['orders'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="panel__body">
            <p class="small muted" style="margin:0;">Penjualan teratribusi berasal dari file iklan dan
                <strong>tidak pernah</strong> ditambahkan ke omzet atau tabel pesanan. Omzet resmi hanya
                dari laporan Penjualan.</p>
        </div>
    </section>

<?php elseif ($tab === 'impor'): ?>
    <?php
    $batchId = (int) input('batch', '0');
    $batch = $batchId > 0 ? ads_batch_find($batchId) : null;
    $batchTotal = ads_batch_count();
    $batchPager = paginate($batchTotal, 10);
    $batches = ads_batch_list([], $batchPager['perPage'], $batchPager['offset']);
    ?>
    <div class="grid grid--sidebar">
        <div class="stack">
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Unggah file laporan iklan</div>
                        <div class="panel__sub">Data belum dipakai laporan sebelum dikonfirmasi</div>
                    </div>
                </div>
                <div class="panel__body">
                    <?php if (!$canCreate): ?>
                        <p class="small muted">Anda hanya dapat melihat riwayat impor.</p>
                    <?php else: ?>
                        <form method="post" action="<?= e(url('reports.ads', ['tab' => 'impor'])) ?>"
                              enctype="multipart/form-data" class="stack" novalidate>
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="upload">
                            <div class="form-grid">
                                <div class="field">
                                    <label for="a-platform">Platform</label>
                                    <select class="select" id="a-platform" name="platform" required>
                                        <option value="SHOPEE">Shopee Ads</option>
                                        <option value="TIKTOK">TikTok Shop Ads</option>
                                    </select>
                                </div>
                                <div class="field">
                                    <label for="a-kind">Jenis laporan</label>
                                    <select class="select" id="a-kind" name="kind" required>
                                        <option value="COST">Biaya iklan</option>
                                        <option value="PERFORMANCE">Performa iklan</option>
                                    </select>
                                </div>
                                <div class="field">
                                    <label for="a-file">File CSV / XLSX <span class="text-danger">*</span></label>
                                    <input class="input" type="file" id="a-file" name="file"
                                           accept=".csv,.txt,.xlsx" required>
                                    <span class="hint">Maks 5 MB · maks 5000 baris.</span>
                                </div>
                                <div class="field">
                                    <label for="a-pstart">Periode mulai (opsional)</label>
                                    <input class="input" type="date" id="a-pstart" name="period_start">
                                </div>
                                <div class="field">
                                    <label for="a-pend">Periode selesai (opsional)</label>
                                    <input class="input" type="date" id="a-pend" name="period_end">
                                </div>
                            </div>
                            <button class="btn btn--primary" type="submit">
                                <?= icon('check', 15) ?> Unggah &amp; baca file
                            </button>
                            <p class="small muted">Impor ini hanya untuk analisis. Biaya iklan tetap
                                dicatat manual di Pengeluaran.</p>
                        </form>
                    <?php endif; ?>
                </div>
            </section>

            <?php if ($batch): ?>
                <?php
                $rows = ads_batch_rows((int) $batch['id']);
                $fields = ads_fields((string) $batch['report_kind']);
                $map = json_decode((string) $batch['column_map_json'], true) ?: [];
                $headers = json_decode((string) $batch['headers_json'], true) ?: [];
                $counts = ads_batch_counts_refresh((int) $batch['id']);
                $checkable = in_array((string) $batch['status'], ['STAGING', 'VALIDATED'], true);
                ?>
                <section class="panel">
                    <div class="panel__head">
                        <div>
                            <div class="panel__title">Pratinjau <?= e((string) $batch['number']) ?></div>
                            <div class="panel__sub"><?= e((string) $batch['file_name']) ?> ·
                                <?= e(ads_platform_label((string) $batch['platform'])) ?> ·
                                <?= e(ads_kind_label((string) $batch['report_kind'])) ?></div>
                        </div>
                        <div class="panel__actions">
                            <?= badge((string) $batch['status'], (string) $batch['status'] === 'IMPORTED'
                                ? 'ok' : ((string) $batch['status'] === 'CANCELLED' ? 'muted' : 'info')) ?>
                        </div>
                    </div>
                    <div class="panel__body stack">
                        <div class="metrics">
                            <?php
                            metric('Valid', (string) $counts['valid_count'], 'baris');
                            metric('Dipetakan ke pengeluaran', (string) (int) $batch['matched_count']);
                            metric('Duplikat', (string) $counts['duplicate_count']);
                            metric('Error', (string) $counts['error_count']);
                            metric('Total biaya', fmt_minor((int) $batch['spend_minor']));
                            ?>
                        </div>

                        <?php if ($checkable): ?>
                            <form method="post" action="<?= e(url('reports.ads', ['tab' => 'impor'])) ?>"
                                  class="stack" novalidate>
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="remap">
                                <input type="hidden" name="batch_id" value="<?= (int) $batch['id'] ?>">
                                <input type="hidden" name="return_tab" value="impor">
                                <div class="form-grid form-grid--3">
                                    <?php foreach ($fields as $field => $def): ?>
                                        <div class="field">
                                            <label for="am-<?= e($field) ?>"><?= e($def['label']) ?>
                                                <?= !empty($def['required']) ? '<span class="text-danger">*</span>' : '' ?></label>
                                            <select class="select" id="am-<?= e($field) ?>" name="map[<?= e($field) ?>]">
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
                                <button class="btn btn--ghost" type="submit">
                                    <?= icon('search', 15) ?> Simpan pemetaan &amp; validasi ulang
                                </button>
                            </form>
                        <?php endif; ?>

                        <?php if ($checkable && $canCreate): ?>
                            <div class="row row--wrap">
                                <form method="post" action="<?= e(url('reports.ads', ['tab' => 'impor'])) ?>"
                                      class="inline-form" novalidate>
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="confirm">
                                    <input type="hidden" name="batch_id" value="<?= (int) $batch['id'] ?>">
                                    <input type="hidden" name="return_tab" value="impor">
                                    <button class="btn btn--primary" type="submit"
                                            <?= (string) $batch['status'] !== 'VALIDATED' ? 'disabled' : '' ?>
                                            data-confirm="Konfirmasi impor iklan? Data masuk laporan; tidak ada pengeluaran yang dibuat.">
                                        <?= icon('check', 15) ?> Konfirmasi impor iklan
                                    </button>
                                </form>
                                <form method="post" action="<?= e(url('reports.ads', ['tab' => 'impor'])) ?>"
                                      class="inline-form" novalidate>
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="cancel">
                                    <input type="hidden" name="batch_id" value="<?= (int) $batch['id'] ?>">
                                    <input type="hidden" name="return_tab" value="impor">
                                    <button class="btn btn--ghost" type="submit"
                                            data-confirm="Batalkan batch impor ini?">
                                        Batalkan batch
                                    </button>
                                </form>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="table-wrap">
                        <table class="table table--compact">
                            <thead>
                                <tr><th>#</th><th>Tanggal</th><th>Campaign</th>
                                    <th class="cell-actions">Biaya</th><th class="cell-actions">Penjualan</th>
                                    <th class="cell-actions">Impresi</th><th class="cell-actions">Klik</th>
                                    <th>Validasi</th><th>Keterangan</th></tr>
                            </thead>
                            <tbody>
                            <?php if (!$rows): ?>
                                <?php render_empty_row(9, 'Tidak ada baris'); ?>
                            <?php endif; ?>
                            <?php foreach ($rows as $row):
                                $tone = match ((string) $row['validation_status']) {
                                    'VALID' => 'ok',
                                    'WARNING' => 'warn',
                                    'DUPLICATE' => 'info',
                                    'ERROR' => 'danger',
                                    default => 'muted',
                                }; ?>
                                <tr>
                                    <td class="small muted"><?= (int) $row['row_no'] ?></td>
                                    <td class="small"><?= e((string) ($row['report_date'] ?? '—')) ?></td>
                                    <td class="small"><?= e((string) ($row['campaign_name'] ?? '—')) ?></td>
                                    <td class="cell-actions small"><?= $row['spend_minor'] !== null
                                        ? e(fmt_minor((int) $row['spend_minor'])) : '—' ?></td>
                                    <td class="cell-actions small"><?= $row['attributed_sales_minor'] !== null
                                        ? e(fmt_minor((int) $row['attributed_sales_minor'])) : '—' ?></td>
                                    <td class="cell-actions small"><?= $row['impressions'] !== null
                                        ? e(fmt_number((float) $row['impressions'])) : '—' ?></td>
                                    <td class="cell-actions small"><?= $row['clicks'] !== null
                                        ? e(fmt_number((float) $row['clicks'])) : '—' ?></td>
                                    <td><?= badge(ucfirst(strtolower((string) $row['validation_status'])), $tone) ?></td>
                                    <td class="small muted"><?= e((string) ($row['message'] ?? '')) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </section>
            <?php endif; ?>
        </div>

        <section class="panel">
            <div class="panel__head">
                <div>
                    <div class="panel__title">Riwayat impor iklan</div>
                    <div class="panel__sub"><?= $batchTotal ?> batch</div>
                </div>
            </div>
            <div class="panel__body stack stack--sm">
                <?php if (!$batches): ?>
                    <div class="empty"><div class="empty__title">Belum ada impor</div>
                        <div>Unggah file laporan iklan pertama.</div></div>
                <?php endif; ?>
                <?php foreach ($batches as $item): ?>
                    <div class="meta-row">
                        <span class="meta-row__key">
                            <a href="<?= e(url('reports.ads', ['tab' => 'impor', 'batch' => $item['id']])) ?>">
                                <code><?= e((string) $item['number']) ?></code></a>
                            <span class="small muted"><?= e(ads_platform_label((string) $item['platform'])) ?> ·
                                <?= e(ads_kind_label((string) $item['report_kind'])) ?></span>
                            <span class="small muted"><?= e(fmt_datetime((string) $item['created_at'])) ?></span>
                        </span>
                        <span class="meta-row__val small">
                            <?= badge((string) $item['status'], (string) $item['status'] === 'IMPORTED' ? 'ok'
                                : ((string) $item['status'] === 'CANCELLED' ? 'muted' : 'info')) ?>
                            <span class="muted"><?= e(fmt_minor((int) $item['spend_minor'])) ?></span>
                        </span>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php render_pagination('reports.ads', $batchPager['page'], $batchPager['pages'], $batchTotal,
                ['tab' => 'impor']); ?>
        </section>
    </div>

<?php else: ?>
    <?php
    $unmatched = $recon['unmatched'];
    $expenses = $recon['expenses'];
    $diff = (int) $recon['difference_minor'];
    ?>
    <div class="kpi-grid">
        <?php
        stat_card('Biaya iklan (file)', fmt_minor((int) $recon['summary']['spend_minor']),
            $recon['summary']['cost_rows'] . ' baris biaya', 'brand', 'wallet');
        stat_card('Biaya aktual (Pengeluaran)', fmt_minor((int) $recon['actual_total_minor']),
            count($expenses) . ' dokumen Marketing', 'info', 'check');
        stat_card('Selisih', fmt_minor(abs($diff)),
            $diff === 0 ? 'cocok' : ($diff > 0 ? 'pengeluaran lebih besar' : 'belum dicatat'),
            $diff === 0 ? 'ok' : 'warn', 'history');
        stat_card('Belum dicocokkan', (string) count($unmatched),
            'baris biaya tanpa pengeluaran', count($unmatched) > 0 ? 'warn' : 'ok', 'warn');
        ?>
    </div>

    <div class="alert alert--info">
        <?= icon('info', 16) ?>
        <div>Biaya iklan hanya dicatat <strong>sekali</strong>, yaitu sebagai pengeluaran manual di
            menu Pengeluaran. Impor iklan tidak membuat transaksi, sehingga tidak ada pencatatan ganda.
            Tabel di bawah membantu mencocokkan keduanya.</div>
    </div>

    <div class="grid grid--sidebar">
        <section class="panel">
            <div class="panel__head">
                <div>
                    <div class="panel__title">Biaya iklan belum dicatat di Pengeluaran</div>
                    <div class="panel__sub">Baris COST yang belum punya pengeluaran dengan tanggal &amp; nominal sama</div>
                </div>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr><th>Tanggal</th><th>Platform</th><th>Campaign</th>
                            <th class="cell-actions">Biaya</th><th>Status</th></tr>
                    </thead>
                    <tbody>
                    <?php if (!$unmatched): ?>
                        <?php render_empty_row(5, 'Semua biaya iklan sudah tercatat',
                            'Tidak ada baris biaya yang belum dicocokkan.'); ?>
                    <?php endif; ?>
                    <?php foreach ($unmatched as $row): ?>
                        <tr>
                            <td class="small"><?= e(fmt_date((string) $row['report_date'])) ?></td>
                            <td class="small"><?= e(ads_platform_label((string) $row['platform'])) ?></td>
                            <td class="small"><?= e((string) ($row['campaign_name'] ?? '—')) ?></td>
                            <td class="cell-actions small"><strong><?= e(fmt_minor((int) $row['spend_minor'])) ?></strong></td>
                            <td><?= badge('Belum dicatat', 'warn') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel__head">
                <div>
                    <div class="panel__title">Pengeluaran Marketing</div>
                    <div class="panel__sub">Sumber biaya aktual (S10)</div>
                </div>
            </div>
            <div class="table-wrap">
                <table class="table table--compact">
                    <thead>
                        <tr><th>Tanggal</th><th>Dokumen</th><th>Kategori</th>
                            <th class="cell-actions">Nominal</th></tr>
                    </thead>
                    <tbody>
                    <?php if (!$expenses): ?>
                        <?php render_empty_row(4, 'Belum ada pengeluaran Marketing'); ?>
                    <?php endif; ?>
                    <?php foreach ($expenses as $row): ?>
                        <tr>
                            <td class="small"><?= e(fmt_date((string) $row['expense_date'])) ?></td>
                            <td class="small"><code><?= e((string) $row['number']) ?></code>
                                <div class="small muted"><?= e((string) $row['description']) ?></div></td>
                            <td class="small muted"><?= e((string) $row['category_label']) ?></td>
                            <td class="cell-actions small"><?= e(fmt_minor((int) $row['amount_minor'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
<?php endif; ?>

<?php
layout_app_end();

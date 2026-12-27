<?php
/**
 * Data & Pengaturan → Integrasi API (v20).
 *
 * Menyimpan kredensial resmi Shopee Open Platform / TikTok Shop Partner ke file
 * DI LUAR docroot (`<data_dir>/.marketplace-api.json`, 0600) — tidak pernah
 * ditampilkan utuh, tidak masuk database, tidak ditulis ke log.
 *
 * Aksi: simpan kredensial, uji koneksi, aktif/nonaktif, atur otomatis penuh,
 * tarik sekarang. Penarikan memakai pipeline impor yang sama dengan unggah file.
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

$canEdit = can('settings.integrations', 'EDIT');

$backTo = static function (): never {
    redirect_to('settings.integrations');
};

if (is_post()) {
    csrf_guard();
    require_permission('settings.integrations', 'EDIT');
    $action = (string) input('action', '');
    $channel = strtoupper((string) input('channel', ''));

    try {
        if (!in_array($channel, mpapi_channels(), true)) {
            throw new MarketplaceApiException('Platform tidak dikenal.');
        }

        if ($action === 'save') {
            $fields = mpapi_credential_fields($channel);
            $values = [];
            $clear = [];
            foreach ($fields as $field => $def) {
                $values[$field] = (string) input_raw($field, '') ?? '';
                if (input('clear_' . $field, '') === '1') {
                    $clear[$field] = true;
                }
            }
            if (!mpapi_credentials_save($channel, $values, $clear)) {
                throw new MarketplaceApiException('Gagal menyimpan kredensial — folder data tidak dapat ditulis.');
            }
            audit_log('MARKETPLACE_API_CREDENTIALS', 'settings.integrations', $channel,
                'Kredensial API ' . marketplace_channel_label($channel) . ' disimpan (nilai tidak dicatat di log).');
            flash('success', 'Kredensial ' . marketplace_channel_label($channel) . ' tersimpan.');
            $backTo();
        }

        if ($action === 'clear') {
            mpapi_credentials_clear($channel);
            audit_log('MARKETPLACE_API_CREDENTIALS', 'settings.integrations', $channel,
                'Kredensial API ' . marketplace_channel_label($channel) . ' dihapus.');
            flash('success', 'Kredensial ' . marketplace_channel_label($channel) . ' dihapus.');
            $backTo();
        }

        if ($action === 'toggle') {
            $conn = mpapi_connection_ensure($channel);
            $newStatus = (string) $conn['status'] === 'ACTIVE' ? 'INACTIVE' : 'ACTIVE';
            if ($newStatus === 'ACTIVE') {
                $state = mpapi_credentials_state($channel);
                if (!$state['complete']) {
                    throw new MarketplaceApiException('Lengkapi kredensial dulu: '
                        . implode(', ', $state['missing']) . '.');
                }
            }
            mpapi_connection_update($channel, ['status' => $newStatus]);
            audit_log('MARKETPLACE_API_CONNECTION', 'settings.integrations', $channel,
                'Koneksi API ' . marketplace_channel_label($channel) . ': ' . $newStatus);
            flash('success', 'Koneksi ' . marketplace_channel_label($channel) . ' kini ' . $newStatus . '.');
            $backTo();
        }

        if ($action === 'settings') {
            mpapi_connection_update($channel, [
                'auto_confirm' => input('auto_confirm', '') === '1' ? 1 : 0,
                'auto_sync' => input('auto_sync', '') === '1' ? 1 : 0,
                'auto_ship_on_complete' => input('auto_ship_on_complete', '') === '1' ? 1 : 0,
                'auto_finance_sync' => input('auto_finance_sync', '') === '1' ? 1 : 0,
                'sync_interval_min' => max(5, min(1440, input_int('sync_interval_min', 30))),
                'days_back' => max(1, min(90, input_int('days_back', 7))),
            ]);
            flash('success', 'Pengaturan sinkronisasi ' . marketplace_channel_label($channel) . ' disimpan.');
            $backTo();
        }

        if ($action === 'test') {
            $state = mpapi_credentials_state($channel);
            if (!$state['complete']) {
                throw new MarketplaceApiException('Kredensial belum lengkap: ' . implode(', ', $state['missing']) . '.');
            }
            $res = mpapi_test_connection($channel, mpapi_credentials_load($channel));
            audit_log('MARKETPLACE_API_TEST', 'settings.integrations', $channel,
                'Uji koneksi API ' . marketplace_channel_label($channel) . ': ' . ($res['ok'] ? 'berhasil' : 'gagal'));
            flash($res['ok'] ? 'success' : 'error', $res['message']);
            $backTo();
        }

        if ($action === 'sync') {
            $res = mpapi_sync_orders($channel, 'MANUAL');
            $msg = 'Sinkronisasi ' . marketplace_channel_label($channel) . ': ' . $res['message'];
            $status = $res['status'];
            $conn = mpapi_connection_ensure($channel);
            if ((int) ($conn['auto_finance_sync'] ?? 1) === 1) {
                try {
                    $fin = mpapi_sync_finance($channel, 'MANUAL');
                    $msg .= ' · Keuangan: ' . $fin['message'];
                    if ($status === 'SUCCESS' && $fin['status'] === 'FAILED') {
                        $status = 'FAILED';
                    }
                } catch (Throwable $e) {
                    $msg .= ' · Keuangan gagal: ' . $e->getMessage();
                }
            }
            flash($status === 'FAILED' ? 'error' : ($status === 'EMPTY' ? 'info' : 'success'), $msg);
            $backTo();
        }

        if ($action === 'finance_now') {
            $res = mpapi_sync_finance($channel, 'MANUAL');
            flash($res['status'] === 'FAILED' ? 'error' : ($res['status'] === 'EMPTY' ? 'info' : 'success'),
                'Keuangan ' . marketplace_channel_label($channel) . ': ' . $res['message']);
            $backTo();
        }

        if ($action === 'auto_ship_now') {
            $res = marketplace_auto_ship_run($channel, null, 'MANUAL');
            $detail = $res['shipped'] . ' pesanan stoknya keluar otomatis'
                . ($res['skipped'] ? ' · ' . count($res['skipped']) . ' dilewati' : '');
            if ($res['skipped']) {
                $detail .= ' (' . implode('; ', array_map(
                    static fn(array $s): string => $s['number'] . ': ' . $s['reason'],
                    array_slice($res['skipped'], 0, 3))) . ')';
            }
            flash($res['shipped'] > 0 ? 'success' : 'info',
                'Proses pesanan selesai ' . marketplace_channel_label($channel) . ': ' . $detail . '.');
            $backTo();
        }

        if ($action === 'reset_cursor') {
            mpapi_connection_update($channel, ['cursor_since' => null]);
            flash('success', 'Penanda tanggal sinkronisasi direset — tarikan berikutnya memakai rentang hari terakhir.');
            $backTo();
        }

        flash('error', 'Aksi tidak dikenali.');
        $backTo();
    } catch (MarketplaceApiException $e) {
        flash('error', $e->getMessage());
        $backTo();
    } catch (Throwable $e) {
        error_log('[MOONCALLS NEXT] integrations page: ' . $e->getMessage());
        flash('error', 'Tindakan gagal diproses. Coba lagi.');
        $backTo();
    }
}

$connections = mpapi_connections();
$logs = mpapi_log_recent(null, 25);

$pageTitle    = 'Integrasi API';
$pageSubtitle = 'Data & Pengaturan';
layout_app_start($pageTitle, $pageSubtitle);
?>
<div class="page-intro">
    <span class="section-label">Data &amp; Pengaturan</span>
    <h1>Integrasi API Marketplace</h1>
    <p>Hubungkan toko Shopee / TikTok Shop lewat API resmi agar pesanan terbaru ditarik
        otomatis — tanpa ekspor dan unggah file manual. Kredensial disimpan di berkas
        terpisah di luar folder aplikasi dan tidak pernah ditampilkan utuh.</p>
</div>

<?php if (!$canEdit): ?>
    <div class="alert alert--info"><?= icon('info', 16) ?>
        <div>Anda hanya dapat melihat halaman ini (butuh izin Ubah untuk mengubah koneksi).</div></div>
<?php endif; ?>

<div class="grid grid--2">
<?php foreach (mpapi_channels() as $channel):
    $conn = $connections[$channel];
    $state = mpapi_credentials_state($channel);
    $fields = mpapi_credential_fields($channel);
    $creds = mpapi_credentials_load($channel);
    $label = marketplace_channel_label($channel);
    $active = (string) $conn['status'] === 'ACTIVE';
?>
    <section class="panel">
        <div class="panel__head">
            <div>
                <div class="panel__title"><?= e($label) ?></div>
                <div class="panel__sub">Kredensial API resmi <?= e($label) ?></div>
            </div>
            <div class="panel__actions">
                <?= badge($active ? 'Aktif' : 'Nonaktif', $active ? 'ok' : 'muted') ?>
                <?= badge($state['complete'] ? 'Kredensial lengkap' : 'Kredensial belum lengkap',
                    $state['complete'] ? 'ok' : 'warn') ?>
            </div>
        </div>
        <div class="panel__body stack">
            <div class="metrics">
                <?php metric('Sinkron terakhir',
                    $conn['last_sync_at'] ? fmt_datetime((string) $conn['last_sync_at']) : 'Belum pernah',
                    $conn['last_sync_status'] ? (string) $conn['last_sync_status'] : ''); ?>
                <?php metric('Penanda tanggal',
                    $conn['cursor_since'] ? (string) $conn['cursor_since'] : '—',
                    'titik mulai tarikan berikutnya'); ?>
                <?php metric('Stok otomatis saat selesai',
                    (int) ($conn['auto_ship_on_complete'] ?? 0) === 1 ? 'AKTIF' : 'Mati',
                    'keluar otomatis lewat jalur Pengiriman'); ?>
                <?php metric('Keuangan ditarik',
                    !empty($conn['last_finance_sync_at']) ? fmt_datetime((string) $conn['last_finance_sync_at']) : 'Belum pernah',
                    (int) ($conn['auto_finance_sync'] ?? 1) === 1 ? 'otomatis saat sinkron' : 'manual'); ?>
            </div>

            <?php if ($conn['last_sync_message']): ?>
                <div class="alert alert--<?= (string) $conn['last_sync_status'] === 'FAILED' ? 'danger' : 'info' ?>">
                    <?= icon('info', 16) ?><div><?= e((string) $conn['last_sync_message']) ?></div>
                </div>
            <?php endif; ?>

            <?php if ($canEdit): ?>
            <form method="post" action="<?= e(url('settings.integrations')) ?>" class="form-grid" autocomplete="off">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="channel" value="<?= e($channel) ?>">
                <?php foreach ($fields as $field => $def): ?>
                    <div class="field">
                        <label for="f-<?= e($channel . '-' . $field) ?>">
                            <?= e($def['label']) ?><?= $def['required'] ? ' <span class="text-danger">*</span>' : '' ?>
                        </label>
                        <input class="input" type="<?= $def['secret'] ? 'password' : 'text' ?>"
                               id="f-<?= e($channel . '-' . $field) ?>" name="<?= e($field) ?>"
                               value="<?= $def['secret'] ? '' : e((string) ($creds[$field] ?? '')) ?>"
                               placeholder="<?= $state['filled'][$field] ? '•••• tersimpan — kosongkan bila tidak diubah' : e($def['hint']) ?>"
                               autocomplete="off">
                        <span class="hint"><?= e($def['hint']) ?></span>
                    </div>
                <?php endforeach; ?>
                <div class="field field--full row">
                    <button class="btn btn--primary" type="submit">Simpan kredensial</button>
                </div>
            </form>
            <?php endif; ?>
        </div>
    </section>
<?php endforeach; ?>
</div>

<div class="grid grid--2">
<?php foreach (mpapi_channels() as $channel):
    $conn = $connections[$channel];
    $state = mpapi_credentials_state($channel);
    $label = marketplace_channel_label($channel);
    $active = (string) $conn['status'] === 'ACTIVE';
    if (!$canEdit) {
        continue;
    }
?>
    <section class="panel">
        <div class="panel__head">
            <div>
                <div class="panel__title">Pengaturan &amp; aksi — <?= e($label) ?></div>
                <div class="panel__sub">Otomatis penuh, jadwal, dan tarik manual</div>
            </div>
        </div>
        <div class="panel__body stack">
            <form method="post" action="<?= e(url('settings.integrations')) ?>" class="form-grid">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="settings">
                <input type="hidden" name="channel" value="<?= e($channel) ?>">
                <div class="field">
                    <label for="s-ac-<?= e($channel) ?>">Otomatis penuh (langsung impor)</label>
                    <select class="select" id="s-ac-<?= e($channel) ?>" name="auto_confirm">
                        <option value="1" <?= (int) $conn['auto_confirm'] === 1 ? 'selected' : '' ?>>Ya — validasi &amp; impor otomatis</option>
                        <option value="0" <?= (int) $conn['auto_confirm'] === 0 ? 'selected' : '' ?>>Tidak — berhenti di pratinjau</option>
                    </select>
                </div>
                <div class="field">
                    <label for="s-as-<?= e($channel) ?>">Sinkron otomatis terjadwal</label>
                    <select class="select" id="s-as-<?= e($channel) ?>" name="auto_sync">
                        <option value="1" <?= (int) $conn['auto_sync'] === 1 ? 'selected' : '' ?>>Ya</option>
                        <option value="0" <?= (int) $conn['auto_sync'] === 0 ? 'selected' : '' ?>>Tidak</option>
                    </select>
                </div>
                <div class="field">
                    <label for="s-aship-<?= e($channel) ?>">Stok otomatis keluar saat pesanan selesai</label>
                    <select class="select" id="s-aship-<?= e($channel) ?>" name="auto_ship_on_complete">
                        <option value="1" <?= (int) ($conn['auto_ship_on_complete'] ?? 0) === 1 ? 'selected' : '' ?>>Ya — stok keluar otomatis (FIFO + HPP, tanggal kirim asli)</option>
                        <option value="0" <?= (int) ($conn['auto_ship_on_complete'] ?? 0) === 0 ? 'selected' : '' ?>>Tidak — stok keluar manual di halaman Pengiriman</option>
                    </select>
                </div>
                <div class="field">
                    <label for="s-afin-<?= e($channel) ?>">Tarik laporan keuangan (settlement &amp; penarikan)</label>
                    <select class="select" id="s-afin-<?= e($channel) ?>" name="auto_finance_sync">
                        <option value="1" <?= (int) ($conn['auto_finance_sync'] ?? 1) === 1 ? 'selected' : '' ?>>Ya — ikut ditarik saat sinkron</option>
                        <option value="0" <?= (int) ($conn['auto_finance_sync'] ?? 1) === 0 ? 'selected' : '' ?>>Tidak</option>
                    </select>
                </div>
                <div class="field">
                    <label for="s-iv-<?= e($channel) ?>">Interval (menit)</label>
                    <input class="input" type="number" min="5" max="1440" id="s-iv-<?= e($channel) ?>"
                           name="sync_interval_min" value="<?= (int) $conn['sync_interval_min'] ?>">
                </div>
                <div class="field">
                    <label for="s-db-<?= e($channel) ?>">Rentang tarik awal (hari)</label>
                    <input class="input" type="number" min="1" max="90" id="s-db-<?= e($channel) ?>"
                           name="days_back" value="<?= (int) $conn['days_back'] ?>">
                </div>
                <div class="field field--full row">
                    <button class="btn" type="submit">Simpan pengaturan</button>
                </div>
            </form>

            <div class="row row--wrap">
                <form method="post" action="<?= e(url('settings.integrations')) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="channel" value="<?= e($channel) ?>">
                    <input type="hidden" name="action" value="test">
                    <button class="btn" type="submit">Uji koneksi</button>
                </form>
                <form method="post" action="<?= e(url('settings.integrations')) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="channel" value="<?= e($channel) ?>">
                    <input type="hidden" name="action" value="toggle">
                    <button class="btn <?= $active ? '' : 'btn--primary' ?>" type="submit">
                        <?= $active ? 'Nonaktifkan' : 'Aktifkan' ?>
                    </button>
                </form>
                <form method="post" action="<?= e(url('settings.integrations')) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="channel" value="<?= e($channel) ?>">
                    <input type="hidden" name="action" value="sync">
                    <button class="btn" type="submit" <?= $active ? '' : 'disabled' ?>>Tarik sekarang</button>
                </form>
                <form method="post" action="<?= e(url('settings.integrations')) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="channel" value="<?= e($channel) ?>">
                    <input type="hidden" name="action" value="finance_now">
                    <button class="btn" type="submit" <?= $active ? '' : 'disabled' ?>>Tarik keuangan sekarang</button>
                </form>
                <form method="post" action="<?= e(url('settings.integrations')) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="channel" value="<?= e($channel) ?>">
                    <input type="hidden" name="action" value="auto_ship_now">
                    <button class="btn btn--ghost" type="submit">Proses pesanan selesai sekarang</button>
                </form>
                <?php if ($conn['cursor_since']): ?>
                <form method="post" action="<?= e(url('settings.integrations')) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="channel" value="<?= e($channel) ?>">
                    <input type="hidden" name="action" value="reset_cursor">
                    <button class="btn btn--ghost" type="submit">Reset penanda tanggal</button>
                </form>
                <?php endif; ?>
                <?php if ($state['file_exists']): ?>
                <form method="post" action="<?= e(url('settings.integrations')) ?>"
                      data-confirm="Hapus kredensial <?= e($label) ?>? Koneksi akan berhenti menarik data.">
                    <?= csrf_field() ?>
                    <input type="hidden" name="channel" value="<?= e($channel) ?>">
                    <input type="hidden" name="action" value="clear">
                    <button class="btn btn--danger" type="submit">Hapus kredensial</button>
                </form>
                <?php endif; ?>
            </div>
        </div>
    </section>
<?php endforeach; ?>
</div>

<section class="panel">
    <div class="panel__head">
        <div>
            <div class="panel__title">Riwayat sinkronisasi</div>
            <div class="panel__sub">25 catatan terakhir — append-only (tidak dapat diubah atau dihapus)</div>
        </div>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead>
            <tr>
                <th>Waktu</th>
                <th>Platform</th>
                <th>Pemicu</th>
                <th>Status</th>
                <th class="cell-num">Baris</th>
                <th>Batch</th>
                <th class="cell-num">Pesanan</th>
                <th>Pesan</th>
            </tr>
            </thead>
            <tbody>
            <?php if (!$logs): ?>
                <?php render_empty_row(8, 'Belum ada sinkronisasi',
                    'Koneksi yang diaktifkan akan tercatat di sini setiap kali menarik data.'); ?>
            <?php endif; ?>
            <?php foreach ($logs as $log): ?>
                <tr>
                    <td class="small"><?= e(fmt_datetime((string) $log['started_at'])) ?></td>
                    <td><?= e(marketplace_channel_label((string) $log['channel'])) ?></td>
                    <td class="small"><?= e((string) $log['trigger_kind']) ?></td>
                    <td><?= badge((string) $log['status'],
                            (string) $log['status'] === 'SUCCESS' ? 'ok'
                            : ((string) $log['status'] === 'EMPTY' ? 'muted' : 'danger')) ?></td>
                    <td class="cell-num"><?= (int) $log['rows_fetched'] ?></td>
                    <td class="small"><?= e((string) ($log['batch_number'] ?? '—')) ?></td>
                    <td class="cell-num"><?= (int) $log['imported_orders'] ?></td>
                    <td class="small"><?= e((string) ($log['message'] ?? '')) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<section class="panel">
    <div class="panel__head">
        <div>
            <div class="panel__title">Catatan penting</div>
            <div class="panel__sub">Cara kerja integrasi ini</div>
        </div>
    </div>
    <div class="panel__body">
        <ul class="small" style="margin:0;padding-left:18px">
            <li>Penarikan memakai jalur impor yang sama dengan unggah file — pemetaan SKU,
                pencegahan duplikat, dan validasi tetap berlaku. Pesanan masuk berstatus Diproses
                (stok belum keluar sampai dikirim di halaman Pengiriman).</li>
            <li>Kredensial disimpan di berkas <code>.marketplace-api.json</code> di folder data
                (di luar folder aplikasi). Isinya tidak pernah ditampilkan di halaman ini maupun di log.</li>
            <li>Sinkron otomatis berjalan paling sering sekali per interval yang dipilih saat aplikasi
                dibuka, dan bisa dijalankan penjadwal lewat <code>tasks/marketplace-sync.php</code>
                (token di folder data).</li>
            <li>Opsi <strong>stok otomatis keluar saat pesanan selesai</strong> (default mati): pesanan
                marketplace yang sudah selesai (tanggal kirim &amp; selesai tersedia, tanpa retur) langsung
                diserahkan lewat jalur resmi — FIFO, snapshot HPP, ledger bertanggal tanggal kirim.
                Bila stok tidak cukup, pesanan dilewati dan tidak ada stok yang dikurangi sebagian.</li>
            <li><strong>Laporan keuangan lewat API</strong> (settlement &amp; penarikan) memakai pipeline
                keuangan yang sama dengan unggah berkas: batch MFB, pencocokan pesanan, rekonsiliasi periode,
                dan deteksi duplikat tetap berlaku. Bila "otomatis penuh" aktif, batch keuangan langsung
                dikonfirmasi; bila tidak, batch menunggu konfirmasi di tab Keuangan.</li>
        </ul>
    </div>
</section>
<?php
layout_app_end();

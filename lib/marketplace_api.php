<?php
/**
 * INTEGRASI API MARKETPLACE (Shopee Open Platform & TikTok Shop Partner) — v20.
 *
 * Tujuan: pesanan Shopee/TikTok Shop dapat ditarik LANGSUNG dari API resmi
 * (tanpa ekspor manual), masuk ke pipeline impor yang SAMA dengan unggah file:
 *
 *     API → baris mentah (headers + rows) → marketplace_batch_create()
 *         → marketplace_batch_validate() → marketplace_confirm_order_batch()
 *
 * Tidak ada tabel pesanan kedua, tidak ada ledger kedua. Penulisan status/pesanan
 * tetap lewat fungsi marketplace yang sudah ada (dedupe, pemetaan SKU, validasi).
 *
 * KEAMANAN
 *  · Kredensial (partner_key / app_secret / token) disimpan DI FILE LUAR docroot:
 *    `<data_dir>/.marketplace-api.json` (mode 0600), BUKAN di database dan tidak
 *    pernah ditampilkan utuh di UI maupun ditulis ke audit log.
 *  · Semua panggilan keluar lewat satu fungsi (mpapi_http) sehingga dapat diuji
 *    tanpa jaringan (mpapi_transport_override) dan mudah diaudit.
 *
 * CATATAN VERIFIKASI
 *  · Fungsi tanda tangan (signature), pemetaan field, dan alur sinkronisasi diuji
 *    dengan respons tiruan (fixture). Panggilan ke endpoint ASLI belum dapat diuji
 *    sebelum kredensial toko tersedia — bila Shopee/TikTok mengubah rumus tanda
 *    tangan, perbaiki di mpapi_shopee_sign()/mpapi_tiktok_sign() saja.
 */
declare(strict_types=1);

class MarketplaceApiException extends RuntimeException
{
}

/** ------------------------------------------------------------------ definisi */

function mpapi_channels(): array
{
    return ['SHOPEE', 'TIKTOKSHOP'];
}

/** Field kredensial per channel (label + rahasia/tidak + wajib/tidak). */
function mpapi_credential_fields(string $channel): array
{
    if ($channel === 'SHOPEE') {
        return [
            'partner_id'    => ['label' => 'Partner ID',      'secret' => false, 'required' => true,
                                'hint' => 'Shopee Open Platform → App ID (angka).'],
            'partner_key'   => ['label' => 'Partner Key',     'secret' => true,  'required' => true,
                                'hint' => 'Secret aplikasi Shopee. Jangan dibagikan.'],
            'shop_id'       => ['label' => 'Shop ID',         'secret' => false, 'required' => true,
                                'hint' => 'ID toko Shopee yang memberi izin aplikasi.'],
            'access_token'  => ['label' => 'Access Token',    'secret' => true,  'required' => false,
                                'hint' => 'Token akses toko (dari proses otorisasi toko).'],
            'refresh_token' => ['label' => 'Refresh Token',   'secret' => true,  'required' => false,
                                'hint' => 'Dipakai bila token kedaluwarsa.'],
        ];
    }

    return [
        'app_key'       => ['label' => 'App Key',         'secret' => false, 'required' => true,
                            'hint' => 'TikTok Shop Partner Center → App Key.'],
        'app_secret'    => ['label' => 'App Secret',      'secret' => true,  'required' => true,
                            'hint' => 'Secret aplikasi TikTok Shop. Jangan dibagikan.'],
        'shop_id'       => ['label' => 'Shop ID',         'secret' => false, 'required' => true,
                            'hint' => 'ID toko TikTok Shop.'],
        'shop_cipher'   => ['label' => 'Shop Cipher',     'secret' => false, 'required' => false,
                            'hint' => 'Kode toko dari otorisasi (dikirim sebagai parameter).'],
        'access_token'  => ['label' => 'Access Token',    'secret' => true,  'required' => false,
                            'hint' => 'Token akses toko (header x-tts-access-token).'],
        'refresh_token' => ['label' => 'Refresh Token',   'secret' => true,  'required' => false,
                            'hint' => 'Dipakai bila token kedaluwarsa.'],
    ];
}

/** ------------------------------------------------------------------ kredensial */

function mpapi_credentials_path(): string
{
    return data_dir() . '/.marketplace-api.json';
}

/** Semua kredensial tersimpan (array per channel). Tidak pernah dipakai untuk ditampilkan. */
function mpapi_credentials_all(): array
{
    $path = mpapi_credentials_path();
    if (!is_file($path)) {
        return [];
    }
    $raw = @file_get_contents($path);
    $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;

    return is_array($data) ? $data : [];
}

function mpapi_credentials_load(string $channel): array
{
    $all = mpapi_credentials_all();
    $creds = $all[$channel] ?? [];

    return is_array($creds) ? $creds : [];
}

/**
 * Simpan kredensial satu channel. Nilai kosong yang dikirim TIDAK menimpa nilai
 * lama (kecuali $clear[$field] = true), supaya menyimpan ulang form tidak
 * menghapus rahasia yang sudah ada.
 *
 * @param array<string,string> $values
 * @param array<string,bool>   $clear
 */
function mpapi_credentials_save(string $channel, array $values, array $clear = []): bool
{
    if (!in_array($channel, mpapi_channels(), true)) {
        throw new MarketplaceApiException('Platform tidak dikenal.');
    }
    $all = mpapi_credentials_all();
    $current = is_array($all[$channel] ?? null) ? $all[$channel] : [];
    $fields = mpapi_credential_fields($channel);

    foreach ($fields as $field => $def) {
        if (!empty($clear[$field])) {
            unset($current[$field]);
            continue;
        }
        $value = trim((string) ($values[$field] ?? ''));
        if ($value !== '') {
            $current[$field] = $value;
        }
    }

    if ($current === []) {
        unset($all[$channel]);
    } else {
        $all[$channel] = $current;
    }

    return mpapi_credentials_write($all);
}

function mpapi_credentials_clear(string $channel): bool
{
    $all = mpapi_credentials_all();
    unset($all[$channel]);
    if ($all === []) {
        $path = mpapi_credentials_path();
        if (is_file($path)) {
            @unlink($path);
        }

        return true;
    }

    return mpapi_credentials_write($all);
}

function mpapi_credentials_write(array $all): bool
{
    $path = mpapi_credentials_path();
    $json = json_encode($all, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if ($json === false) {
        return false;
    }
    $tmp = $path . '.tmp';
    $ok = @file_put_contents($tmp, $json, LOCK_EX);
    if ($ok === false) {
        return false;
    }
    @chmod($tmp, 0600);
    if (!@rename($tmp, $path)) {
        @unlink($tmp);

        return false;
    }
    @chmod($path, 0600);

    return true;
}

/** Keadaan kredensial untuk UI: field mana terisi (tanpa nilai) + kelengkapan. */
function mpapi_credentials_state(string $channel): array
{
    $creds = mpapi_credentials_load($channel);
    $fields = mpapi_credential_fields($channel);
    $filled = [];
    $missing = [];
    foreach ($fields as $field => $def) {
        $has = isset($creds[$field]) && trim((string) $creds[$field]) !== '';
        $filled[$field] = $has;
        if ($def['required'] && !$has) {
            $missing[] = $def['label'];
        }
    }

    return [
        'filled' => $filled,
        'filled_count' => count(array_filter($filled)),
        'missing' => $missing,
        'complete' => $missing === [],
        'file_exists' => is_file(mpapi_credentials_path()),
        'updated_at' => is_file(mpapi_credentials_path()) ? date('Y-m-d H:i:s', (int) @filemtime(mpapi_credentials_path())) : null,
    ];
}

/** ------------------------------------------------------------------ koneksi */

function mpapi_connection_find(string $channel): ?array
{
    return db_one("SELECT * FROM marketplace_api_connections WHERE channel = :c", [':c' => $channel]);
}

/** Pastikan baris koneksi ada untuk channel (tidak mengaktifkan apa pun). */
function mpapi_connection_ensure(string $channel): array
{
    $row = mpapi_connection_find($channel);
    if ($row) {
        return $row;
    }
    $now = now();
    db_exec(
        "INSERT INTO marketplace_api_connections (channel, status, auto_confirm, auto_sync,
             sync_interval_min, days_back, created_at, updated_at)
         VALUES (:c, 'INACTIVE', 1, 1, 30, 7, :at, :at)
         ON CONFLICT(channel) DO NOTHING",
        [':c' => $channel, ':at' => $now]
    );

    return mpapi_connection_find($channel)
        ?? ['channel' => $channel, 'status' => 'INACTIVE', 'auto_confirm' => 1, 'auto_sync' => 1,
            'auto_ship_on_complete' => 0, 'auto_finance_sync' => 1, 'last_finance_sync_at' => null,
            'sync_interval_min' => 30, 'days_back' => 7, 'cursor_since' => null, 'last_sync_at' => null];
}

/** @return array<int,array> semua koneksi (dibuat bila belum ada) */
function mpapi_connections(): array
{
    $out = [];
    foreach (mpapi_channels() as $channel) {
        $out[$channel] = mpapi_connection_ensure($channel);
    }

    return $out;
}

/**
 * Ubah pengaturan koneksi (status/auto_confirm/auto_sync/interval/days_back/cursor).
 *
 * @param array<string,mixed> $fields
 */
function mpapi_connection_update(string $channel, array $fields): void
{
    $row = mpapi_connection_ensure($channel);
    $allowed = ['status', 'auto_confirm', 'auto_sync', 'auto_ship_on_complete',
        'auto_finance_sync', 'last_finance_sync_at', 'sync_interval_min', 'days_back', 'cursor_since'];
    $set = [];
    $params = [':id' => (int) $row['id'], ':at' => now()];
    foreach ($allowed as $key) {
        if (!array_key_exists($key, $fields)) {
            continue;
        }
        $set[] = $key . ' = :' . $key;
        $params[':' . $key] = $fields[$key];
    }
    if (!$set) {
        return;
    }
    $set[] = 'updated_at = :at';
    db_exec("UPDATE marketplace_api_connections SET " . implode(', ', $set) . " WHERE id = :id", $params);
}

/** ------------------------------------------------------------------ log sinkronisasi */

function mpapi_log_add(array $entry): int
{
    return db_insert(
        "INSERT INTO marketplace_api_sync_log
            (connection_id, channel, kind, trigger_kind, status, started_at, finished_at,
             rows_fetched, batch_id, batch_number, imported_orders, message)
         VALUES (:cid, :ch, :kind, :trig, :status, :started, :finished, :fetched, :batch, :bnum, :imported, :msg)",
        [
            ':cid' => $entry['connection_id'] ?? null,
            ':ch' => (string) ($entry['channel'] ?? ''),
            ':kind' => (string) ($entry['kind'] ?? 'ORDER'),
            ':trig' => (string) ($entry['trigger_kind'] ?? 'MANUAL'),
            ':status' => (string) ($entry['status'] ?? 'FAILED'),
            ':started' => (string) ($entry['started_at'] ?? now()),
            ':finished' => (string) ($entry['finished_at'] ?? now()),
            ':fetched' => (int) ($entry['rows_fetched'] ?? 0),
            ':batch' => $entry['batch_id'] ?? null,
            ':bnum' => $entry['batch_number'] ?? null,
            ':imported' => (int) ($entry['imported_orders'] ?? 0),
            ':msg' => $entry['message'] ?? null,
        ]
    );
}

function mpapi_log_recent(?string $channel = null, int $limit = 25): array
{
    if ($channel !== null) {
        return db_all(
            "SELECT * FROM marketplace_api_sync_log WHERE channel = :ch ORDER BY id DESC LIMIT :lim",
            [':ch' => $channel, ':lim' => $limit]
        );
    }

    return db_all("SELECT * FROM marketplace_api_sync_log ORDER BY id DESC LIMIT :lim", [':lim' => $limit]);
}

/** ------------------------------------------------------------------ transport HTTP */

/** @var callable|null */
$GLOBALS['MPAPI_TRANSPORT'] = null;

/** Uji: ganti transport HTTP dengan fungsi tiruan (null = kembali ke asli). */
function mpapi_transport_override(?callable $fn): void
{
    $GLOBALS['MPAPI_TRANSPORT'] = $fn;
}

/**
 * Satu-satunya pintu panggilan HTTP keluar.
 *
 * @return array{ok:bool,status:int,body:string,error:?string}
 */
function mpapi_http(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 30): array
{
    $override = $GLOBALS['MPAPI_TRANSPORT'] ?? null;
    if (is_callable($override)) {
        return $override($method, $url, $headers, $body, $timeout);
    }

    $method = strtoupper($method);

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);
        if ($body !== null && $body !== '') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = $raw === false ? (string) curl_error($ch) : null;
        curl_close($ch);

        return ['ok' => $raw !== false && $status >= 200 && $status < 300,
            'status' => $status, 'body' => is_string($raw) ? $raw : '', 'error' => $err];
    }

    $ctx = stream_context_create(['http' => [
        'method' => $method,
        'header' => implode("\r\n", $headers),
        'content' => $body ?? '',
        'timeout' => $timeout,
        'ignore_errors' => true,
    ]]);
    $raw = @file_get_contents($url, false, $ctx);
    $status = 0;
    if (isset($http_response_header[0]) && preg_match('#\s(\d{3})\s#', (string) $http_response_header[0], $m)) {
        $status = (int) $m[1];
    }

    return ['ok' => $raw !== false && $status >= 200 && $status < 300,
        'status' => $status, 'body' => is_string($raw) ? $raw : '',
        'error' => $raw === false ? 'Permintaan HTTP gagal (stream).' : null];
}

/** ------------------------------------------------------------------ tanda tangan API */

/**
 * Tanda tangan Shopee (v2): HMAC-SHA256 dari
 *   partner_id + api_path + timestamp + access_token + shop_id  (kunci: partner_key)
 */
function mpapi_shopee_sign(array $creds, string $apiPath, int $timestamp): string
{
    $base = (string) ($creds['partner_id'] ?? '') . $apiPath . $timestamp
        . (string) ($creds['access_token'] ?? '') . (string) ($creds['shop_id'] ?? '');

    return hash_hmac('sha256', $base, (string) ($creds['partner_key'] ?? ''));
}

/**
 * Tanda tangan TikTok Shop: HMAC-SHA256 dari
 *   app_key + path + gabungan (kunci+nilai) parameter terurut + body  (kunci: app_secret)
 * Parameter `sign` dan `access_token` tidak ikut dihitung.
 */
function mpapi_tiktok_sign(array $creds, string $path, array $params, string $body = ''): string
{
    unset($params['sign'], $params['access_token']);
    ksort($params);
    $joined = '';
    foreach ($params as $k => $v) {
        $joined .= (string) $k . (string) $v;
    }
    $base = (string) ($creds['app_key'] ?? '') . $path . $joined . $body;

    return hash_hmac('sha256', $base, (string) ($creds['app_secret'] ?? ''));
}

/** ------------------------------------------------------------------ adapter Shopee */

/** Terjemahan status Shopee → status yang dikenal pipeline (tidak menebak yang belum final). */
function mpapi_shopee_status(string $raw): string
{
    $map = [
        'UNPAID' => 'unpaid',
        'READY_TO_SHIP' => 'ready to ship',
        'PROCESSED' => 'processed',
        'SHIPPED' => 'shipped',
        'TO_CONFIRM_RECEIVE' => 'shipped',
        'COMPLETED' => 'completed',
        'CANCELLED' => 'cancelled',
        'TO_RETURN' => 'return',
    ];
    $key = strtoupper(trim($raw));

    return $map[$key] ?? trim($raw); // tidak dikenal → dibiarkan, validasi akan menandai ERROR
}

/** Kolom laporan pesanan yang dipakai bersama kedua platform (alias sudah dikenal pipeline). */
function mpapi_order_headers(): array
{
    return ['Order ID', 'Order Status', 'Created Time', 'Buyer Username', 'SKU Marketplace',
        'Product Name', 'Variation', 'Quantity', 'SKU Unit Price', 'Seller Discount',
        'Shipping Fee', 'Order Amount', 'Payment Method', 'Shipped Time', 'Delivered Time',
        'Returned Quantity'];
}

/**
 * Ambil pesanan Shopee (get_order_list + get_order_detail).
 * READ-ONLY terhadap API; mengembalikan baris mentah siap masuk pipeline impor.
 *
 * @return array{headers:array<int,string>,rows:array<int,array<string,string>>}
 */
function mpapi_shopee_fetch_orders(array $creds, string $fromDate, string $toDate): array
{
    $base = 'https://partner.shopeemobile.com';
    $fromTs = (int) strtotime($fromDate . ' 00:00:00');
    $toTs = (int) strtotime($toDate . ' 23:59:59');
    if ($fromTs <= 0 || $toTs <= 0 || $toTs <= $fromTs) {
        throw new MarketplaceApiException('Rentang tanggal sinkronisasi tidak valid.');
    }

    $orderSns = [];
    $cursor = '';
    for ($page = 0; $page < 20; $page++) {
        $path = '/api/v2/order/get_order_list';
        $ts = time();
        $params = [
            'partner_id' => (string) $creds['partner_id'],
            'timestamp' => (string) $ts,
            'access_token' => (string) ($creds['access_token'] ?? ''),
            'shop_id' => (string) $creds['shop_id'],
            'sign' => mpapi_shopee_sign($creds, $path, $ts),
            'time_range_field' => 'create_time',
            'time_from' => (string) $fromTs,
            'time_to' => (string) $toTs,
            'page_size' => '100',
        ];
        if ($cursor !== '') {
            $params['cursor'] = $cursor;
        }
        $res = mpapi_http('GET', $base . $path . '?' . http_build_query($params), ['Accept: application/json']);
        $json = json_decode($res['body'], true);
        if (!$res['ok'] || !is_array($json) || isset($json['error']) && $json['error'] !== '') {
            throw new MarketplaceApiException('Shopee get_order_list gagal: '
                . (is_array($json) ? (string) ($json['message'] ?? $json['error'] ?? '') : ($res['error'] ?? 'HTTP ' . $res['status'])));
        }
        $resp = $json['response'] ?? [];
        foreach ((array) ($resp['order_list'] ?? []) as $o) {
            $sn = (string) ($o['order_sn'] ?? '');
            if ($sn !== '') {
                $orderSns[$sn] = true;
            }
        }
        $cursor = (string) ($resp['next_cursor'] ?? '');
        if (empty($resp['more']) || $cursor === '') {
            break;
        }
    }

    $rows = [];
    $sns = array_keys($orderSns);
    foreach (array_chunk($sns, 50) as $chunk) {
        $path = '/api/v2/order/get_order_detail';
        $ts = time();
        $params = [
            'partner_id' => (string) $creds['partner_id'],
            'timestamp' => (string) $ts,
            'access_token' => (string) ($creds['access_token'] ?? ''),
            'shop_id' => (string) $creds['shop_id'],
            'sign' => mpapi_shopee_sign($creds, $path, $ts),
            'order_sn_list' => implode(',', $chunk),
            'response_optional_fields' => 'item_list,buyer_username,recipient_address,payment_method,shipping_carrier',
        ];
        $res = mpapi_http('GET', $base . $path . '?' . http_build_query($params), ['Accept: application/json']);
        $json = json_decode($res['body'], true);
        if (!$res['ok'] || !is_array($json) || (isset($json['error']) && $json['error'] !== '')) {
            throw new MarketplaceApiException('Shopee get_order_detail gagal: '
                . (is_array($json) ? (string) ($json['message'] ?? $json['error'] ?? '') : ($res['error'] ?? 'HTTP ' . $res['status'])));
        }
        foreach ((array) ($json['response']['order_list'] ?? []) as $o) {
            $sn = (string) ($o['order_sn'] ?? '');
            $status = mpapi_shopee_status((string) ($o['order_status'] ?? ''));
            $created = isset($o['create_time']) && (int) $o['create_time'] > 0
                ? date('Y-m-d H:i:s', (int) $o['create_time']) : '';
            $shipped = isset($o['ship_time']) && (int) $o['ship_time'] > 0
                ? date('Y-m-d H:i:s', (int) $o['ship_time']) : '';
            $completed = isset($o['complete_time']) && (int) $o['complete_time'] > 0
                ? date('Y-m-d H:i:s', (int) $o['complete_time']) : '';
            $buyer = (string) ($o['buyer_username'] ?? '');
            $payMethod = (string) ($o['payment_method'] ?? '');
            $items = (array) ($o['item_list'] ?? []);
            if (!$items) {
                $items = [[]];
            }
            foreach ($items as $it) {
                $rows[] = [
                    'Order ID' => $sn,
                    'Order Status' => $status,
                    'Created Time' => $created,
                    'Buyer Username' => $buyer,
                    'SKU Marketplace' => (string) ($it['model_sku'] ?? ($it['item_sku'] ?? '')),
                    'Product Name' => (string) ($it['item_name'] ?? ''),
                    'Variation' => (string) ($it['model_name'] ?? ''),
                    'Quantity' => (string) ((int) ($it['model_quantity_purchased'] ?? 0)),
                    'SKU Unit Price' => (string) (int) round((float) ($it['model_discounted_price'] ?? $it['model_original_price'] ?? 0)),
                    'Seller Discount' => '0',
                    'Shipping Fee' => '0',
                    'Order Amount' => '0',
                    'Payment Method' => $payMethod,
                    'Shipped Time' => $shipped,
                    'Delivered Time' => $completed,
                    'Returned Quantity' => '0',
                ];
            }
        }
    }

    return ['headers' => mpapi_order_headers(), 'rows' => $rows];
}

/** ------------------------------------------------------------------ adapter TikTok Shop */

function mpapi_tiktok_status(string $raw): string
{
    $map = [
        'UNPAID' => 'unpaid',
        'AWAITING_SHIPMENT' => 'awaiting shipment',
        'AWAITING_COLLECTION' => 'awaiting shipment',
        'PARTIALLY_SHIPPING' => 'shipped',
        'IN_TRANSIT' => 'in transit',
        'DELIVERED' => 'delivered',
        'COMPLETED' => 'completed',
        'CANCELLED' => 'cancelled',
    ];
    $key = strtoupper(trim($raw));

    return $map[$key] ?? trim($raw);
}

/**
 * Ambil pesanan TikTok Shop (orders/search + orders/get).
 *
 * @return array{headers:array<int,string>,rows:array<int,array<string,string>>}
 */
function mpapi_tiktok_fetch_orders(array $creds, string $fromDate, string $toDate): array
{
    $base = 'https://open-api.tiktokglobalshop.com';
    $fromTs = (int) strtotime($fromDate . ' 00:00:00');
    $toTs = (int) strtotime($toDate . ' 23:59:59');
    if ($fromTs <= 0 || $toTs <= 0 || $toTs <= $fromTs) {
        throw new MarketplaceApiException('Rentang tanggal sinkronisasi tidak valid.');
    }

    $ids = [];
    $token = (string) ($creds['access_token'] ?? '');
    for ($page = 1; $page <= 20; $page++) {
        $path = '/order/202309/orders/search';
        $params = [
            'app_key' => (string) $creds['app_key'],
            'timestamp' => (string) time(),
            'shop_cipher' => (string) ($creds['shop_cipher'] ?? ''),
            'page_size' => '50',
            'page_token' => $page > 1 ? (string) $page : '',
        ];
        $body = json_encode([
            'query' => ['time_range' => ['from' => (string) $fromTs, 'to' => (string) $toTs,
                'time_type' => 'CREATE_TIME']],
            'page_size' => 50,
        ], JSON_UNESCAPED_UNICODE);
        $params['sign'] = mpapi_tiktok_sign($creds, $path, $params, (string) $body);
        $url = $base . $path . '?' . http_build_query($params);
        $res = mpapi_http('POST', $url, ['Content-Type: application/json',
            'x-tts-access-token: ' . $token], $body);
        $json = json_decode($res['body'], true);
        if (!$res['ok'] || !is_array($json) || (int) ($json['code'] ?? 0) !== 0) {
            throw new MarketplaceApiException('TikTok orders/search gagal: '
                . (is_array($json) ? (string) ($json['message'] ?? $json['code'] ?? '') : ($res['error'] ?? 'HTTP ' . $res['status'])));
        }
        $list = (array) ($json['data']['orders'] ?? []);
        foreach ($list as $o) {
            $id = (string) ($o['id'] ?? '');
            if ($id !== '') {
                $ids[$id] = true;
            }
        }
        if (count($list) < 50) {
            break;
        }
    }

    $rows = [];
    foreach (array_chunk(array_keys($ids), 50) as $chunk) {
        $path = '/order/202309/orders/get';
        $params = [
            'app_key' => (string) $creds['app_key'],
            'timestamp' => (string) time(),
            'shop_cipher' => (string) ($creds['shop_cipher'] ?? ''),
            'ids' => implode(',', $chunk),
        ];
        $params['sign'] = mpapi_tiktok_sign($creds, $path, $params, '');
        $res = mpapi_http('GET', $base . $path . '?' . http_build_query($params),
            ['Content-Type: application/json', 'x-tts-access-token: ' . $token]);
        $json = json_decode($res['body'], true);
        if (!$res['ok'] || !is_array($json) || (int) ($json['code'] ?? 0) !== 0) {
            throw new MarketplaceApiException('TikTok orders/get gagal: '
                . (is_array($json) ? (string) ($json['message'] ?? $json['code'] ?? '') : ($res['error'] ?? 'HTTP ' . $res['status'])));
        }
        foreach ((array) ($json['data']['orders'] ?? []) as $o) {
            $id = (string) ($o['id'] ?? '');
            $status = mpapi_tiktok_status((string) ($o['status'] ?? ''));
            $created = isset($o['create_time']) && (int) $o['create_time'] > 0
                ? date('Y-m-d H:i:s', (int) $o['create_time']) : '';
            $shipped = isset($o['shipping_time']) && (int) $o['shipping_time'] > 0
                ? date('Y-m-d H:i:s', (int) $o['shipping_time']) : '';
            $completed = isset($o['delivered_time']) && (int) $o['delivered_time'] > 0
                ? date('Y-m-d H:i:s', (int) $o['delivered_time']) : '';
            $items = (array) ($o['line_items'] ?? []);
            if (!$items) {
                $items = [[]];
            }
            foreach ($items as $it) {
                $qty = (int) ($it['quantity'] ?? 0);
                $price = (string) (int) round((float) ($it['sale_price'] ?? $it['original_price'] ?? 0));
                $rows[] = [
                    'Order ID' => $id,
                    'Order Status' => $status,
                    'Created Time' => $created,
                    'Buyer Username' => (string) ($o['buyer_username'] ?? ''),
                    'SKU Marketplace' => (string) ($it['seller_sku'] ?? ''),
                    'Product Name' => (string) ($it['product_name'] ?? ''),
                    'Variation' => (string) ($it['sku_name'] ?? ''),
                    'Quantity' => (string) $qty,
                    'SKU Unit Price' => $price,
                    'Seller Discount' => '0',
                    'Shipping Fee' => '0',
                    'Order Amount' => '0',
                    'Payment Method' => (string) ($o['payment_method'] ?? ''),
                    'Shipped Time' => $shipped,
                    'Delivered Time' => $completed,
                    'Returned Quantity' => '0',
                ];
            }
        }
    }

    return ['headers' => mpapi_order_headers(), 'rows' => $rows];
}

/** ------------------------------------------------------------------ mesin sinkronisasi */

/**
 * Tarik pesanan dari API lalu masukkan lewat pipeline impor yang sudah ada.
 *
 * @param array{force?:bool, days_back?:int} $opts
 * @return array{status:string,batch_id:?int,batch_number:?string,rows:int,created:int,synced:int,
 *               skipped:int,failed:int,message:string}
 */
function mpapi_sync_orders(string $channel, string $trigger = 'MANUAL', array $opts = []): array
{
    if (!in_array($channel, mpapi_channels(), true)) {
        throw new MarketplaceApiException('Platform tidak dikenal.');
    }
    $conn = mpapi_connection_ensure($channel);
    $startedAt = now();

    if ((string) $conn['status'] !== 'ACTIVE' && empty($opts['force'])) {
        throw new MarketplaceApiException('Koneksi API ' . marketplace_channel_label($channel)
            . ' belum aktif. Aktifkan dulu di Pengaturan → Integrasi API.');
    }

    $creds = mpapi_credentials_load($channel);
    foreach (mpapi_credential_fields($channel) as $field => $def) {
        if ($def['required'] && trim((string) ($creds[$field] ?? '')) === '') {
            throw new MarketplaceApiException('Kredensial ' . marketplace_channel_label($channel)
                . ' belum lengkap: ' . $def['label'] . ' wajib diisi.');
        }
    }

    $daysBack = (int) ($opts['days_back'] ?? $conn['days_back'] ?? 7);
    $daysBack = max(1, min(90, $daysBack));
    $toDate = date('Y-m-d');
    $fromDate = $conn['cursor_since'] && production_date((string) $conn['cursor_since']) !== null
        ? (string) $conn['cursor_since']
        : date('Y-m-d', time() - $daysBack * 86400);
    if ($fromDate > $toDate) {
        $fromDate = $toDate;
    }

    $logBase = ['connection_id' => (int) $conn['id'], 'channel' => $channel, 'kind' => 'ORDER',
        'trigger_kind' => $trigger, 'started_at' => $startedAt];

    try {
        $read = $channel === 'SHOPEE'
            ? mpapi_shopee_fetch_orders($creds, $fromDate, $toDate)
            : mpapi_tiktok_fetch_orders($creds, $fromDate, $toDate);

        $rows = $read['rows'];
        if (!$rows) {
            $msg = 'Tidak ada pesanan baru dari API untuk periode ' . $fromDate . ' s.d. ' . $toDate . '.';
            mpapi_log_add($logBase + ['status' => 'EMPTY', 'finished_at' => now(),
                'rows_fetched' => 0, 'message' => $msg]);
            mpapi_touch_sync($conn, 'EMPTY', $msg, null);

            return ['status' => 'EMPTY', 'batch_id' => null, 'batch_number' => null, 'rows' => 0,
                'created' => 0, 'synced' => 0, 'skipped' => 0, 'failed' => 0, 'message' => $msg];
        }

        $readData = [
            'ok' => true, 'headers' => $read['headers'], 'rows' => $rows,
            'name' => 'API ' . marketplace_channel_label($channel) . ' ' . $startedAt,
            'size' => strlen((string) json_encode($rows)),
            'sha256' => hash('sha256', (string) json_encode($rows)),
            'type' => 'API', 'warnings' => [],
        ];

        $created = marketplace_batch_create($channel, 'ORDER', $readData, [], [
            'reference' => 'API',
            'note' => 'Sinkronisasi API ' . marketplace_channel_label($channel)
                . ' periode ' . $fromDate . ' s.d. ' . $toDate,
        ]);
        $batchId = (int) $created['id'];
        marketplace_batch_validate($batchId);

        $counts = ['created' => 0, 'synced' => 0, 'skipped' => 0, 'failed' => 0];
        if (!empty($conn['auto_confirm'])) {
            $conf = marketplace_confirm_order_batch($batchId);
            $counts = ['created' => (int) $conf['created'], 'synced' => (int) $conf['synced'],
                'skipped' => (int) $conf['skipped'], 'failed' => (int) $conf['failed']];
        }

        $batch = marketplace_batch_find($batchId);
        // Penanda tanggal = tanggal pesanan terbaru yang benar-benar ditarik
        // (bukan tanggal hari ini) agar tarikan berikutnya tidak melewatkan pesanan.
        $maxDate = $fromDate;
        foreach ($rows as $row) {
            $d = marketplace_parse_date((string) ($row['Created Time'] ?? ''));
            if ($d !== null && $d > $maxDate) {
                $maxDate = $d;
            }
        }

        // v21: opsi "stok otomatis keluar saat pesanan marketplace selesai".
        // Hanya bila opsi aktif; pesanan yang sudah selesai di marketplace (dan
        // tanggal kirim/selesai diketahui) diserahkan lewat jalur resmi.
        $autoShipped = 0;
        $autoShipSkipped = [];
        if (!empty($conn['auto_confirm']) && marketplace_auto_ship_enabled($channel)) {
            $auto = marketplace_auto_ship_run($channel, $batchId, 'API');
            $autoShipped = $auto['shipped'];
            $autoShipSkipped = $auto['skipped'];
        }

        $msg = count($rows) . ' baris ditarik · batch ' . ($batch['number'] ?? ('#' . $batchId))
            . ' · ' . $counts['created'] . ' pesanan dibuat, ' . $counts['synced'] . ' disinkronkan'
            . ($counts['failed'] > 0 ? ', ' . $counts['failed'] . ' gagal' : '')
            . ($autoShipped > 0 ? ' · stok keluar otomatis ' . $autoShipped . ' pesanan' : '');

        mpapi_log_add($logBase + ['status' => 'SUCCESS', 'finished_at' => now(),
            'rows_fetched' => count($rows), 'batch_id' => $batchId,
            'batch_number' => $batch['number'] ?? null, 'imported_orders' => $counts['created'],
            'message' => $msg]);
        mpapi_connection_update($channel, ['cursor_since' => $maxDate]);
        mpapi_touch_sync($conn, 'SUCCESS', $msg, $batch['number'] ?? null);

        audit_log('MARKETPLACE_API_SYNC', 'settings.integrations', (string) $batchId,
            'Sinkronisasi API ' . marketplace_channel_label($channel) . ': ' . $msg);

        return ['status' => 'SUCCESS', 'batch_id' => $batchId, 'batch_number' => $batch['number'] ?? null,
            'rows' => count($rows)] + $counts
            + ['auto_shipped' => $autoShipped, 'auto_ship_skipped' => $autoShipSkipped, 'message' => $msg];
    } catch (Throwable $e) {
        $msg = $e->getMessage();
        mpapi_log_add($logBase + ['status' => 'FAILED', 'finished_at' => now(), 'message' => $msg]);
        mpapi_touch_sync($conn, 'FAILED', $msg, null);
        error_log('[MOONCALLS NEXT] api sync ' . $channel . ': ' . $msg);

        return ['status' => 'FAILED', 'batch_id' => null, 'batch_number' => null, 'rows' => 0,
            'created' => 0, 'synced' => 0, 'skipped' => 0, 'failed' => 0, 'message' => $msg];
    }
}

/** Simpan status sinkronisasi terakhir pada koneksi. */
function mpapi_touch_sync(array $conn, string $status, string $message, ?string $batchNumber): void
{
    db_exec(
        "UPDATE marketplace_api_connections
            SET last_sync_at = :at, last_sync_status = :st, last_sync_message = :msg, updated_at = :at
          WHERE id = :id",
        [':at' => now(), ':st' => $status, ':msg' => mb_substr($message, 0, 500), ':id' => (int) $conn['id']]
    );
}

/**
 * Sinkronisasi otomatis terjadwal (dipanggil cron / tasks/marketplace-sync.php,
 * dan sebagai jaring pengaman paling sering sekali per interval dari request web).
 *
 * @return array<int,array> hasil per channel
 */
function mpapi_auto_sync(bool $force = false): array
{
    $results = [];
    foreach (mpapi_channels() as $channel) {
        $conn = mpapi_connection_ensure($channel);
        if ((string) $conn['status'] !== 'ACTIVE' || empty($conn['auto_sync'])) {
            continue;
        }
        $interval = max(5, (int) ($conn['sync_interval_min'] ?? 30));
        if (!$force && $conn['last_sync_at'] !== null
            && strtotime((string) $conn['last_sync_at']) > time() - $interval * 60) {
            continue;
        }
        $results[$channel] = mpapi_sync_orders($channel, 'SCHEDULED');
        if ((int) ($conn['auto_finance_sync'] ?? 1) === 1) {
            try {
                $results[$channel . '_finance'] = mpapi_sync_finance($channel, 'SCHEDULED');
            } catch (Throwable $e) {
                error_log('[MOONCALLS NEXT] finance auto sync ' . $channel . ': ' . $e->getMessage());
            }
        }
    }

    return $results;
}

/** Jaring pengaman ringan dari request web (paling sering sekali per 15 menit). */
function mpapi_auto_sweep(): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $row = db_one("SELECT COUNT(*) AS c FROM marketplace_api_connections WHERE status = 'ACTIVE' AND auto_sync = 1");
        if ((int) ($row['c'] ?? 0) === 0) {
            return;
        }
        $last = (string) (db_value("SELECT value FROM meta WHERE key = 'mpapi_last_sweep'") ?? '');
        if ($last !== '' && strtotime($last) > strtotime(now()) - 900) {
            return;
        }
        db_exec("INSERT INTO meta (key, value) VALUES ('mpapi_last_sweep', :v)
                 ON CONFLICT(key) DO UPDATE SET value = excluded.value", [':v' => now()]);
        mpapi_auto_sync(false);
    } catch (Throwable $e) {
        error_log('[MOONCALLS NEXT] api auto sweep: ' . $e->getMessage());
    }
}

/** ------------------------------------------------------------------ uji koneksi */

/** Uji kredensial dengan memanggil API ringan (1 halaman, 1 hari terakhir). */
function mpapi_test_connection(string $channel, array $creds): array
{
    try {
        $to = date('Y-m-d');
        $from = date('Y-m-d', time() - 86400);
        $read = $channel === 'SHOPEE'
            ? mpapi_shopee_fetch_orders($creds, $from, $to)
            : mpapi_tiktok_fetch_orders($creds, $from, $to);

        return ['ok' => true, 'message' => 'Koneksi berhasil. ' . count($read['rows'])
            . ' baris pesanan terbaca (24 jam terakhir).'];
    } catch (Throwable $e) {
        return ['ok' => false, 'message' => $e->getMessage()];
    }
}

/** --------------------------------------------------- stok keluar otomatis (v21) */

/**
 * Opsi "stok otomatis keluar saat pesanan marketplace selesai" — per channel.
 * Default 0 (mati): perilaku lama tidak berubah (stok keluar manual di Pengiriman).
 */
function marketplace_auto_ship_enabled(string $channel): bool
{
    $conn = mpapi_connection_find($channel);

    return $conn !== null && (int) ($conn['auto_ship_on_complete'] ?? 0) === 1;
}

/**
 * Stok keluar otomatis untuk pesanan marketplace yang SUDAH SELESAI menurut data
 * marketplace (baris impor: status COMPLETED/DELIVERED + tanggal kirim & selesai,
 * tanpa retur).
 *
 * Memakai jalur RESMI yang sama dengan penyerahan manual:
 *   sales_ship_order_in($pdo, order, ['shipped_at' => tanggal kirim])
 *     → FIFO stok, snapshot HPP, ledger SALE bertanggal tanggal kirim
 *   sales_set_status(DELIVERED) → sales_set_status(COMPLETED) dengan tanggal selesai
 *
 * Aturan keamanan (sama seperti posting historis):
 *  · hanya pesanan PROCESSING yang belum punya shipped_at,
 *  · tidak ada retur/dispute di baris impor,
 *  · tanggal kirim ≥ tanggal pesanan, tanggal selesai ≥ tanggal kirim, tidak di masa depan,
 *  · stok tidak cukup → pesanan DILEWATI (tidak ada penyerahan sebagian, tidak ada angka dikarang),
 *  · satu pesanan = satu transaksi; kegagalan satu pesanan tidak menggagalkan yang lain,
 *  · idempoten: pesanan yang sudah diserahkan tidak memenuhi syarat lagi.
 *
 * @return array{eligible:int,shipped:int,skipped:array<int,array{number:string,reason:string}>,
 *               orders:array<int,string>}
 */
function marketplace_auto_ship_run(string $channel, ?int $batchId = null, string $trigger = 'AUTO'): array
{
    $result = ['eligible' => 0, 'shipped' => 0, 'skipped' => [], 'orders' => []];
    if (!in_array($channel, mpapi_channels(), true)) {
        return $result;
    }

    $sql = "SELECT r.sales_order_id, r.mapped_status, r.ship_date, r.complete_date, r.returned_qty
              FROM marketplace_import_rows r
              JOIN marketplace_import_batches b ON b.id = r.batch_id
             WHERE b.channel = :ch AND b.kind = 'ORDER'
               AND r.sales_order_id IS NOT NULL";
    $params = [':ch' => $channel];
    if ($batchId !== null && $batchId > 0) {
        $sql .= " AND r.batch_id = :batch";
        $params[':batch'] = $batchId;
    }
    $rows = db_all($sql . " ORDER BY r.sales_order_id, r.id", $params);

    $byOrder = [];
    foreach ($rows as $row) {
        $byOrder[(int) $row['sales_order_id']][] = $row;
    }

    $today = hpp_today();

    foreach ($byOrder as $orderId => $orderRows) {
        $order = sales_order_find($orderId);
        if (!$order) {
            continue;
        }
        $number = (string) $order['number'];

        if ((string) $order['channel'] !== $channel) {
            continue;
        }
        if ((string) $order['status'] !== 'PROCESSING' || $order['shipped_at'] !== null) {
            continue; // bukan kandidat (sudah diproses / belum diproses)
        }
        if (!sales_source_location_editable($order)) {
            continue; // sudah ada pergerakan stok
        }

        $result['eligible']++;

        $allDone = true;
        $hasReturn = false;
        $ship = null;
        $complete = null;
        foreach ($orderRows as $row) {
            $mapped = (string) ($row['mapped_status'] ?? '');
            if (!in_array($mapped, ['COMPLETED', 'DELIVERED'], true)) {
                $allDone = false;
            }
            if ((int) ($row['returned_qty'] ?? 0) > 0) {
                $hasReturn = true;
            }
            if (!empty($row['ship_date']) && ($ship === null || (string) $row['ship_date'] > $ship)) {
                $ship = (string) $row['ship_date'];
            }
            if (!empty($row['complete_date']) && ($complete === null || (string) $row['complete_date'] > $complete)) {
                $complete = (string) $row['complete_date'];
            }
        }

        if ($hasReturn) {
            $result['skipped'][] = ['number' => $number, 'external_order_id' => (string) ($order['external_order_id'] ?? ''), 'reason' => 'Ada retur disetujui di marketplace — tangani lewat Retur & Refund'];
            continue;
        }
        if (!$allDone) {
            $result['skipped'][] = ['number' => $number, 'external_order_id' => (string) ($order['external_order_id'] ?? ''), 'reason' => 'Status marketplace belum selesai — stok belum keluar'];
            continue;
        }
        if ($ship === null || $complete === null) {
            $result['skipped'][] = ['number' => $number, 'external_order_id' => (string) ($order['external_order_id'] ?? ''), 'reason' => 'Tanggal kirim/selesai marketplace tidak tersedia'];
            continue;
        }
        $shipDate = substr($ship, 0, 10);
        $completeDate = substr($complete, 0, 10);
        $orderDate = substr((string) $order['order_date'], 0, 10);
        if ($shipDate < $orderDate) {
            $result['skipped'][] = ['number' => $number, 'external_order_id' => (string) ($order['external_order_id'] ?? ''), 'reason' => 'Tanggal kirim sebelum tanggal pesanan'];
            continue;
        }
        if ($completeDate < $shipDate) {
            $result['skipped'][] = ['number' => $number, 'external_order_id' => (string) ($order['external_order_id'] ?? ''), 'reason' => 'Tanggal selesai sebelum tanggal kirim'];
            continue;
        }
        if ($completeDate > $today) {
            $result['skipped'][] = ['number' => $number, 'external_order_id' => (string) ($order['external_order_id'] ?? ''), 'reason' => 'Tanggal selesai di masa depan'];
            continue;
        }

        $module = 'sales.' . ($channel === 'SHOPEE' ? 'shopee' : 'tiktok');
        $channelLabel = marketplace_channel_label($channel);
        $ledgerNote = 'Penjualan marketplace ' . $number . ' · ' . $channelLabel . ' '
            . (string) ($order['external_order_id'] ?? '') . ' · kirim ' . $ship
            . ' · selesai ' . $complete . ' · otomatis (' . $trigger . ')';

        try {
            db_transaction(function (PDO $pdo) use ($orderId, $number, $ship, $complete, $shipDate, $completeDate, $ledgerNote, $module, $channelLabel, $order): void {
                sales_ship_order_in($pdo, $orderId, [
                    'shipped_at' => $ship,
                    'historical' => false,
                    'ledger_note' => $ledgerNote,
                ]);
                sales_set_status($orderId, 'DELIVERED', ['at' => $complete]);
                sales_set_status($orderId, 'COMPLETED', ['at' => $complete]);

                db_exec(
                    "UPDATE sales_orders
                        SET note = TRIM(COALESCE(note, '') || :suffix)
                      WHERE id = :id",
                    [':suffix' => ' · Selesai ' . $channelLabel . ' · kirim ' . substr($ship, 0, 16)
                        . ' · selesai ' . substr($complete, 0, 16) . ' · stok keluar otomatis',
                        ':id' => $orderId]
                );

                audit_log('MARKETPLACE_ORDER_AUTO_SHIPPED', $module, (string) $orderId,
                    'Pesanan ' . $number . ' (' . $channelLabel . ' ' . (string) ($order['external_order_id'] ?? '')
                    . ') selesai di marketplace — stok keluar otomatis: kirim ' . $ship
                    . ' · selesai ' . $complete . ' · FIFO + snapshot HPP · tanpa pembayaran/keuangan');
            });
            $result['shipped']++;
            $result['orders'][] = $number;
        } catch (Throwable $e) {
            $result['skipped'][] = ['number' => $number, 'external_order_id' => (string) ($order['external_order_id'] ?? ''), 'reason' => $e->getMessage()];
            error_log('[MOONCALLS NEXT] auto ship ' . $number . ': ' . $e->getMessage());
        }
    }

    if ($result['shipped'] > 0) {
        audit_log('MARKETPLACE_AUTO_SHIP_BATCH', 'sales.' . ($channel === 'SHOPEE' ? 'shopee' : 'tiktok'),
            null, 'Stok keluar otomatis ' . marketplace_channel_label($channel) . ' (' . $trigger . '): '
            . $result['shipped'] . ' pesanan · ' . ($result['skipped'] ? count($result['skipped']) . ' dilewati' : 'tanpa yang dilewati'));
    }

    return $result;
}

/** ---------------------------------------- keuangan (settlement/penarikan) lewat API (v22) */

/** Nilai uang API (satuan rupiah, mis. 146760) → minor (sen): 14676000. */
function mpapi_money_minor($value): int
{
    if (is_int($value)) {
        return $value * 100;
    }
    if (is_float($value)) {
        return (int) round($value * 100);
    }
    $s = trim((string) $value);
    if ($s === '') {
        return 0;
    }
    $neg = str_starts_with($s, '-');
    $s = ltrim($s, '+-');
    $s = str_replace([' ', "\xC2\xA0"], '', $s);
    if (preg_match('/^\d+[.,]\d{1,2}$/', $s)) {
        $s = str_replace(',', '.', $s);

        return (int) round((float) $s * ($neg ? -100 : 100));
    }
    $s = str_replace(['.', ','], '', $s);

    return ($neg ? -1 : 1) * ((int) $s) * 100;
}

/** Ambil nilai pertama yang ada dari daftar kunci (respons API berbeda-beda antar versi). */
function mpapi_pick(array $arr, array $keys)
{
    foreach ($keys as $k) {
        if (array_key_exists($k, $arr) && $arr[$k] !== null && $arr[$k] !== '') {
            return $arr[$k];
        }
    }

    return null;
}

/** Cap waktu API (detik / milidetik / string) → 'Y-m-d'. */
function mpapi_ts_date($value): ?string
{
    if ($value === null || $value === '') {
        return null;
    }
    if (is_numeric($value)) {
        $n = (int) $value;
        if ($n > 100000000000) { // milidetik
            $n = intdiv($n, 1000);
        }

        return $n > 0 ? date('Y-m-d', $n) : null;
    }

    return marketplace_parse_date((string) $value);
}

/** Label status penarikan API → status yang dikenali mf_withdrawal_is_success/pending. */
function mpapi_withdrawal_status_label(string $raw): string
{
    $s = mb_strtolower(trim($raw));
    if (in_array($s, ['success', 'completed', 'complete', 'selesai', 'berhasil', 'ditransfer', 'paid'], true)) {
        return 'Selesai';
    }
    if (in_array($s, ['processing', 'pending', 'diproses', 'menunggu', 'in_progress'], true)) {
        return 'Diproses';
    }
    if (in_array($s, ['failed', 'rejected', 'cancelled', 'gagal', 'ditolak', 'dibatalkan'], true)) {
        return 'Gagal';
    }

    return $raw;
}

/**
 * Ambil data keuangan Shopee: rincian escrow per pesanan + transaksi dompet (penarikan).
 * READ-ONLY terhadap API. Mengembalikan details[] & withdrawals[] bentuk payload keuangan.
 *
 * @return array{details:array<int,array>,withdrawals:array<int,array>}
 */
function mpapi_shopee_fetch_finance(array $creds, string $fromDate, string $toDate): array
{
    $base = 'https://partner.shopeemobile.com';
    $fromTs = (int) strtotime($fromDate . ' 00:00:00');
    $toTs = (int) strtotime($toDate . ' 23:59:59');
    if ($fromTs <= 0 || $toTs <= 0 || $toTs <= $fromTs) {
        throw new MarketplaceApiException('Rentang tanggal sinkronisasi keuangan tidak valid.');
    }

    $token = (string) ($creds['access_token'] ?? '');
    $shopId = (string) $creds['shop_id'];

    $signedGet = static function (string $path, array $params) use ($creds, $base, $token, $shopId): array {
        $ts = time();
        $params = array_merge([
            'partner_id' => (string) $creds['partner_id'],
            'timestamp' => (string) $ts,
            'access_token' => $token,
            'shop_id' => $shopId,
            'sign' => mpapi_shopee_sign($creds, $path, $ts),
        ], $params);
        $res = mpapi_http('GET', $base . $path . '?' . http_build_query($params), ['Accept: application/json']);
        $json = json_decode($res['body'], true);
        if (!$res['ok'] || !is_array($json) || (isset($json['error']) && $json['error'] !== '')) {
            throw new MarketplaceApiException('Shopee ' . basename($path) . ' gagal: '
                . (is_array($json) ? (string) ($json['message'] ?? $json['error'] ?? '') : ($res['error'] ?? 'HTTP ' . $res['status'])));
        }

        return $json['response'] ?? [];
    };

    // 1) Daftar pesanan dalam rentang → escrow per pesanan.
    $orderSns = [];
    $cursor = '';
    for ($page = 0; $page < 20; $page++) {
        $params = ['time_range_field' => 'create_time', 'time_from' => (string) $fromTs,
            'time_to' => (string) $toTs, 'page_size' => '100'];
        if ($cursor !== '') {
            $params['cursor'] = $cursor;
        }
        $resp = $signedGet('/api/v2/order/get_order_list', $params);
        foreach ((array) ($resp['order_list'] ?? []) as $o) {
            $sn = (string) ($o['order_sn'] ?? '');
            if ($sn !== '') {
                $orderSns[$sn] = true;
            }
        }
        $cursor = (string) ($resp['next_cursor'] ?? '');
        if (empty($resp['more']) || $cursor === '') {
            break;
        }
    }

    $details = [];
    $rowNo = 0;
    foreach (array_slice(array_keys($orderSns), 0, 200) as $sn) {
        $resp = $signedGet('/api/v2/payment/get_escrow_detail', ['order_sn' => (string) $sn]);
        $inc = (array) ($resp['order_income'] ?? []);
        if (!$inc) {
            continue;
        }
        $rowNo++;
        $income = mpapi_money_minor(mpapi_pick($inc, ['order_selling_price', 'order_original_price']) ?? 0);
        $fees = [];
        $cost = 0;
        foreach ([
            'commission_fee' => 'Biaya Komisi',
            'service_fee' => 'Biaya Layanan',
            'seller_voucher' => 'Voucher Penjual',
            'order_activity_discount' => 'Diskon Promosi',
            'shopee_discount' => 'Diskon Shopee',
            'actual_shipping_fee' => 'Ongkos Kirim',
            'shipping_fee_seller' => 'Ongkos Kirim Penjual',
            'withholding_tax' => 'Pajak',
        ] as $key => $label) {
            if (!isset($inc[$key])) {
                continue;
            }
            $amt = mpapi_money_minor($inc[$key]);
            if ($amt === 0) {
                continue;
            }
            $fees[] = ['code' => mf_fee_code($label), 'label' => $label,
                'bucket' => mf_fee_bucket($label), 'amount_minor' => $amt];
            if ($key !== 'actual_shipping_fee') {
                $cost += $amt;
            }
        }
        $net = mpapi_money_minor(mpapi_pick($inc, ['escrow_amount', 'escrow_amount_after_adjustment']) ?? 0);
        if ($net === 0) {
            $net = $income + $cost;
        }
        $orderDate = mpapi_ts_date(mpapi_pick($inc, ['create_time', 'order_create_time']));
        $payDate = mpapi_ts_date(mpapi_pick($inc, ['escrow_release_time', 'complete_time', 'update_time'])) ?: $orderDate;
        $details[] = [
            'sheet' => 'API-Shopee-Escrow', 'row_no' => $rowNo, 'period_index' => null,
            'txn_type_raw' => 'Pesanan', 'txn_class' => 'ORDER',
            'external_ref' => (string) $sn, 'related_order_ref' => (string) $sn,
            'order_date' => $orderDate, 'pay_date' => $payDate,
            'income_minor' => $income, 'cost_minor' => $cost, 'adjustment_minor' => 0,
            'net_minor' => $net, 'buyer_paid_minor' => 0, 'before_discount_minor' => 0,
            'seller_discount_minor' => 0, 'refund_minor' => 0, 'product_ref' => '',
            'fees' => $fees, 'raw' => $inc,
        ];
    }

    // 2) Transaksi dompet → penarikan.
    $withdrawals = [];
    $wNo = 0;
    for ($page = 1; $page <= 20; $page++) {
        $resp = $signedGet('/api/v2/payment/get_wallet_transaction_list', [
            'page_no' => (string) $page, 'page_size' => '100',
            'create_time_from' => (string) $fromTs, 'create_time_to' => (string) $toTs,
            'wallet_type' => 'WALLET_TYPE_FINAL_AMOUNT',
        ]);
        $list = (array) ($resp['wallet_transaction_list'] ?? []);
        foreach ($list as $w) {
            $wNo++;
            $type = (string) (mpapi_pick($w, ['transaction_type', 'type']) ?? '');
            $status = (string) (mpapi_pick($w, ['status', 'transaction_status']) ?? '');
            $amount = mpapi_money_minor(mpapi_pick($w, ['amount', 'transaction_amount']) ?? 0);
            $date = mpapi_ts_date(mpapi_pick($w, ['transaction_time', 'create_time', 'update_time']));
            $kind = stripos($type, 'withdraw') !== false || stripos($type, 'payout') !== false || $amount < 0
                ? 'Bayaran' : 'Penyelesaian pembayaran';
            $cls = $kind === 'Bayaran' ? 'BANK_TRANSFER' : 'SETTLEMENT';
            $withdrawals[] = [
                'sheet' => 'API-Shopee-Dompet', 'row_no' => $wNo,
                'txn_kind_raw' => $kind, 'withdrawal_class' => $cls,
                'withdrawal_ref' => (string) (mpapi_pick($w, ['money_transaction_id', 'transaction_id', 'id']) ?? ('SHP-W-' . $page . '-' . $wNo)),
                'request_date' => $date, 'amount_minor' => $amount,
                'status_raw' => mpapi_withdrawal_status_label($status), 'success_date' => $date,
                'bank_account' => (string) (mpapi_pick($w, ['bank_account', 'account_name']) ?? ''),
                'raw' => $w,
            ];
        }
        if (count($list) < 100) {
            break;
        }
    }

    return ['details' => $details, 'withdrawals' => $withdrawals];
}

/**
 * Ambil data keuangan TikTok Shop: pernyataan (statements) + riwayat penarikan.
 *
 * @return array{details:array<int,array>,withdrawals:array<int,array>}
 */
function mpapi_tiktok_fetch_finance(array $creds, string $fromDate, string $toDate): array
{
    $base = 'https://open-api.tiktokglobalshop.com';
    $fromTs = (int) strtotime($fromDate . ' 00:00:00');
    $toTs = (int) strtotime($toDate . ' 23:59:59');
    if ($fromTs <= 0 || $toTs <= 0 || $toTs <= $fromTs) {
        throw new MarketplaceApiException('Rentang tanggal sinkronisasi keuangan tidak valid.');
    }
    $token = (string) ($creds['access_token'] ?? '');

    $signedGet = static function (string $path, array $params) use ($creds, $base, $token): array {
        $params = array_merge([
            'app_key' => (string) $creds['app_key'],
            'timestamp' => (string) time(),
            'shop_cipher' => (string) ($creds['shop_cipher'] ?? ''),
        ], $params);
        $params['sign'] = mpapi_tiktok_sign($creds, $path, $params, '');
        $res = mpapi_http('GET', $base . $path . '?' . http_build_query($params),
            ['Content-Type: application/json', 'x-tts-access-token: ' . $token]);
        $json = json_decode($res['body'], true);
        if (!$res['ok'] || !is_array($json) || (int) ($json['code'] ?? 0) !== 0) {
            throw new MarketplaceApiException('TikTok ' . basename($path) . ' gagal: '
                . (is_array($json) ? (string) ($json['message'] ?? $json['code'] ?? '') : ($res['error'] ?? 'HTTP ' . $res['status'])));
        }

        return (array) ($json['data'] ?? []);
    };

    // 1) Pernyataan (settlement statements) — satu baris per pernyataan.
    $details = [];
    $rowNo = 0;
    $pageToken = '';
    for ($page = 0; $page < 20; $page++) {
        $params = ['page_size' => '50', 'sort_field' => 'statement_time',
            'statement_time_ge' => (string) $fromTs, 'statement_time_lt' => (string) $toTs];
        if ($pageToken !== '') {
            $params['page_token'] = $pageToken;
        }
        $data = $signedGet('/finance/202309/statements', $params);
        $list = (array) ($data['statements'] ?? []);
        foreach ($list as $st) {
            $rowNo++;
            $income = mpapi_money_minor(mpapi_pick($st, ['net_sales_amount', 'gross_sales_amount', 'sales_amount', 'total_income']) ?? 0);
            $net = mpapi_money_minor(mpapi_pick($st, ['settlement_amount', 'net_amount', 'payout_amount']) ?? 0);
            $fees = [];
            $cost = 0;
            if (isset($st['fees']) && is_array($st['fees'])) {
                foreach ($st['fees'] as $f) {
                    if (!is_array($f)) {
                        continue;
                    }
                    $label = (string) (mpapi_pick($f, ['fee_name', 'name', 'label', 'type']) ?? 'Biaya');
                    $amt = mpapi_money_minor(mpapi_pick($f, ['amount', 'fee_amount']) ?? 0);
                    if ($amt === 0) {
                        continue;
                    }
                    $fees[] = ['code' => mf_fee_code($label), 'label' => $label,
                        'bucket' => mf_fee_bucket($label), 'amount_minor' => $amt];
                    $cost += $amt;
                }
            }
            if (!$fees && $net !== 0 && $income !== 0) {
                $cost = $net - $income;
            }
            $date = mpapi_ts_date(mpapi_pick($st, ['statement_time', 'create_time', 'pay_time']));
            $details[] = [
                'sheet' => 'API-TikTok-Pernyataan', 'row_no' => $rowNo, 'period_index' => null,
                'txn_type_raw' => 'Penyelesaian pembayaran (API)', 'txn_class' => 'OTHER',
                'external_ref' => (string) (mpapi_pick($st, ['id', 'statement_id']) ?? ('TTK-ST-' . $rowNo)),
                'related_order_ref' => '', 'order_date' => $date, 'pay_date' => $date,
                'income_minor' => $income, 'cost_minor' => $cost, 'adjustment_minor' => 0,
                'net_minor' => $net !== 0 ? $net : ($income + $cost),
                'buyer_paid_minor' => 0, 'before_discount_minor' => 0, 'seller_discount_minor' => 0,
                'refund_minor' => 0, 'product_ref' => '', 'fees' => $fees, 'raw' => $st,
            ];
        }
        $next = (string) (mpapi_pick($data, ['next_page_token']) ?? '');
        if ($next === '' || count($list) < 50) {
            break;
        }
        $pageToken = $next;
    }

    // 2) Riwayat penarikan.
    $withdrawals = [];
    $wNo = 0;
    $pageToken = '';
    for ($page = 0; $page < 20; $page++) {
        $params = ['page_size' => '50', 'create_time_ge' => (string) $fromTs, 'create_time_lt' => (string) $toTs];
        if ($pageToken !== '') {
            $params['page_token'] = $pageToken;
        }
        $data = $signedGet('/finance/202309/withdrawals', $params);
        $list = (array) ($data['withdrawals'] ?? []);
        foreach ($list as $w) {
            $wNo++;
            $type = (string) (mpapi_pick($w, ['type', 'withdrawal_type']) ?? '');
            $amount = mpapi_money_minor(mpapi_pick($w, ['amount', 'withdrawal_amount']) ?? 0);
            if ($amount > 0) {
                $amount = -$amount; // penarikan: uang keluar dari saldo marketplace
            }
            $date = mpapi_ts_date(mpapi_pick($w, ['create_time', 'request_time']));
            $okDate = mpapi_ts_date(mpapi_pick($w, ['update_time', 'success_time', 'complete_time']));
            $status = (string) (mpapi_pick($w, ['status', 'withdrawal_status']) ?? '');
            $kind = stripos($type, 'ads') !== false ? 'Pembayaran GMV untuk Iklan' : 'Bayaran';
            $cls = $kind === 'Bayaran' ? 'BANK_TRANSFER' : 'ADS_DEDUCTION';
            $withdrawals[] = [
                'sheet' => 'API-TikTok-Penarikan', 'row_no' => $wNo,
                'txn_kind_raw' => $kind, 'withdrawal_class' => $cls,
                'withdrawal_ref' => (string) (mpapi_pick($w, ['id', 'withdrawal_id']) ?? ('TTK-W-' . $page . '-' . $wNo)),
                'request_date' => $date, 'amount_minor' => $amount,
                'status_raw' => mpapi_withdrawal_status_label($status), 'success_date' => $okDate ?: $date,
                'bank_account' => (string) (mpapi_pick($w, ['bank_account', 'account_no']) ?? ''),
                'raw' => $w,
            ];
        }
        $next = (string) (mpapi_pick($data, ['next_page_token']) ?? '');
        if ($next === '' || count($list) < 50) {
            break;
        }
        $pageToken = $next;
    }

    return ['details' => $details, 'withdrawals' => $withdrawals];
}

/**
 * Susun payload keuangan (bentuk yang sama dengan hasil mf_parse_workbook) dari
 * details[] + withdrawals[]: periode per bulan, fee agregat per label, row_hash.
 */
function mpapi_finance_payload_build(string $channel, array $details, array $withdrawals, string $sourceName): array
{
    // Periode per bulan (bulan dari pay_date / order_date).
    $periodIndex = [];
    $periods = [];
    $rowNo = 0;
    foreach ($details as &$d) {
        $d['fees'] = is_array($d['fees'] ?? null) ? $d['fees'] : [];
        $d['tnx_type_raw'] = $d['txn_type_raw'] ?? '';
        $d['row_no'] = $d['row_no'] ?? (++$rowNo);
        $d['row_hash'] = mf_detail_row_hash($channel, $d);
        $d['match_status'] = 'UNMATCHED';
        $d['sales_order_id'] = null;
        $d['match_note'] = '';
        $d['duplicate'] = false;
        $date = (string) ($d['pay_date'] ?: $d['order_date'] ?: '');
        $key = $date !== '' ? substr($date, 0, 7) : 'unknown';
        if (!isset($periodIndex[$key])) {
            $start = $date !== '' ? $key . '-01' : date('Y-m-01');
            $end = date('Y-m-t', strtotime($start));
            $periodIndex[$key] = count($periods);
            $periods[] = [
                'sheet' => 'API ' . marketplace_channel_label($channel), 'prefix' => $key,
                'period_start' => $start, 'period_end' => $end,
                'income_minor' => 0, 'cost_minor' => 0, 'adjustment_minor' => 0, 'net_minor' => 0,
                'fees' => [], 'adjustment_items' => [],
                'detail_income_minor' => 0, 'detail_cost_minor' => 0,
                'detail_adjustment_minor' => 0, 'detail_net_minor' => 0,
                'recon_status' => 'MATCHED', 'recon_note' => '',
            ];
        }
        $pidx = $periodIndex[$key];
        $d['period_index'] = $pidx;
        $p = &$periods[$pidx];
        $p['income_minor'] += (int) $d['income_minor'];
        $p['cost_minor'] += (int) $d['cost_minor'];
        $p['adjustment_minor'] += (int) $d['adjustment_minor'];
        $p['net_minor'] += (int) $d['net_minor'];
        $p['detail_income_minor'] += (int) $d['income_minor'];
        $p['detail_cost_minor'] += (int) $d['cost_minor'];
        $p['detail_adjustment_minor'] += (int) $d['adjustment_minor'];
        $p['detail_net_minor'] += (int) $d['net_minor'];
        foreach ($d['fees'] as $f) {
            $code = (string) ($f['code'] ?? mf_fee_code((string) ($f['label'] ?? 'biaya')));
            if (!isset($p['fees'][$code])) {
                $p['fees'][$code] = ['code' => $code, 'label' => (string) ($f['label'] ?? 'Biaya'),
                    'bucket' => (string) ($f['bucket'] ?? mf_fee_bucket((string) ($f['label'] ?? 'Biaya'))),
                    'amount_minor' => 0];
            }
            $p['fees'][$code]['amount_minor'] += (int) ($f['amount_minor'] ?? 0);
        }
        unset($p);
    }
    unset($d);
    foreach ($periods as &$p) {
        $p['fees'] = array_values($p['fees']);
    }
    unset($p);

    $wNo = 0;
    foreach ($withdrawals as &$w) {
        $w['row_no'] = $w['row_no'] ?? (++$wNo);
        $w['duplicate'] = false;
        $w['bank_account'] = (string) ($w['bank_account'] ?? '');
        $w['success_date'] = $w['success_date'] ?? null;
        $w['raw'] = is_array($w['raw'] ?? null) ? $w['raw'] : [];
    }
    unset($w);

    $json = json_encode([$details, $withdrawals], JSON_UNESCAPED_UNICODE) ?: '[]';

    return [
        'channel' => $channel,
        'file' => ['name' => $sourceName, 'sha256' => hash('sha256', $json), 'size' => strlen($json)],
        'sheets' => [],
        'unknown_sheets' => [],
        'periods' => $periods,
        'details' => $details,
        'withdrawals' => $withdrawals,
        'fee_guide_rows' => 0,
        'fee_top_labels' => [],
        'warnings' => [],
        'format' => [],
        'blocking' => [],
        'duplicate_file_of' => null,
    ];
}

/**
 * Tarik laporan keuangan (settlement + penarikan) lewat API lalu masukkan ke
 * pipeline keuangan yang sama (mf_batch_create_from_payload → mf_batch_confirm).
 *
 * @param array{force?:bool, days_back?:int} $opts
 * @return array{status:string,batch_id:?int,batch_number:?string,details:int,withdrawals:int,
 *               matched:int,unmatched:int,confirmed:bool,message:string}
 */
function mpapi_sync_finance(string $channel, string $trigger = 'MANUAL', array $opts = []): array
{
    if (!in_array($channel, mpapi_channels(), true)) {
        throw new MarketplaceApiException('Platform tidak dikenal.');
    }
    $conn = mpapi_connection_ensure($channel);
    $startedAt = now();

    if ((string) $conn['status'] !== 'ACTIVE' && empty($opts['force'])) {
        throw new MarketplaceApiException('Koneksi API ' . marketplace_channel_label($channel)
            . ' belum aktif. Aktifkan dulu di Pengaturan → Integrasi API.');
    }
    $creds = mpapi_credentials_load($channel);
    foreach (mpapi_credential_fields($channel) as $field => $def) {
        if ($def['required'] && trim((string) ($creds[$field] ?? '')) === '') {
            throw new MarketplaceApiException('Kredensial ' . marketplace_channel_label($channel)
                . ' belum lengkap: ' . $def['label'] . ' wajib diisi.');
        }
    }

    $daysBack = (int) ($opts['days_back'] ?? $conn['days_back'] ?? 7);
    $daysBack = max(1, min(90, $daysBack));
    $toDate = date('Y-m-d');
    $fromDate = date('Y-m-d', time() - $daysBack * 86400);

    $logBase = ['connection_id' => (int) $conn['id'], 'channel' => $channel, 'kind' => 'FINANCE',
        'trigger_kind' => $trigger, 'started_at' => $startedAt];

    try {
        $read = $channel === 'SHOPEE'
            ? mpapi_shopee_fetch_finance($creds, $fromDate, $toDate)
            : mpapi_tiktok_fetch_finance($creds, $fromDate, $toDate);

        $details = $read['details'];
        $withdrawals = $read['withdrawals'];
        if (!$details && !$withdrawals) {
            $msg = 'Tidak ada data keuangan baru dari API untuk periode ' . $fromDate . ' s.d. ' . $toDate . '.';
            mpapi_log_add($logBase + ['status' => 'EMPTY', 'finished_at' => now(), 'message' => $msg]);

            return ['status' => 'EMPTY', 'batch_id' => null, 'batch_number' => null, 'details' => 0,
                'withdrawals' => 0, 'matched' => 0, 'unmatched' => 0, 'confirmed' => false, 'message' => $msg];
        }

        $payload = mpapi_finance_payload_build($channel, $details, $withdrawals,
            'API ' . marketplace_channel_label($channel) . ' keuangan ' . $startedAt);
        $created = mf_batch_create_from_payload($payload, $channel,
            'Sinkronisasi API ' . marketplace_channel_label($channel) . ' periode ' . $fromDate . ' s.d. ' . $toDate);
        $batchId = (int) $created['id'];

        $confirmed = false;
        if (!empty($conn['auto_confirm'])) {
            $conf = mf_batch_confirm($batchId, $channel, ['allow_partial' => true]);
            $confirmed = true;
        }

        $batch = mf_batch_find($batchId);
        $msg = count($details) . ' transaksi detail (' . (int) ($batch['matched_count'] ?? 0) . ' cocok, '
            . (int) ($batch['unmatched_count'] ?? 0) . ' belum cocok) · ' . count($withdrawals)
            . ' baris penarikan · batch ' . ($batch['number'] ?? ('#' . $batchId))
            . ($confirmed ? ' · DIKONFIRMASI' : ' · menunggu konfirmasi');

        mpapi_log_add($logBase + ['status' => 'SUCCESS', 'finished_at' => now(),
            'rows_fetched' => count($details) + count($withdrawals), 'batch_id' => $batchId,
            'batch_number' => $batch['number'] ?? null,
            'imported_orders' => $confirmed ? 1 : 0, 'message' => $msg]);
        mpapi_connection_update($channel, ['last_finance_sync_at' => now()]);
        audit_log('MARKETPLACE_API_FINANCE_SYNC', 'settings.integrations', (string) $batchId,
            'Sinkronisasi keuangan API ' . marketplace_channel_label($channel) . ': ' . $msg);

        return ['status' => 'SUCCESS', 'batch_id' => $batchId, 'batch_number' => $batch['number'] ?? null,
            'details' => count($details), 'withdrawals' => count($withdrawals),
            'matched' => (int) ($batch['matched_count'] ?? 0), 'unmatched' => (int) ($batch['unmatched_count'] ?? 0),
            'confirmed' => $confirmed, 'message' => $msg];
    } catch (Throwable $e) {
        $msg = $e->getMessage();
        mpapi_log_add($logBase + ['status' => 'FAILED', 'finished_at' => now(), 'message' => $msg]);
        error_log('[MOONCALLS NEXT] finance api sync ' . $channel . ': ' . $msg);

        return ['status' => 'FAILED', 'batch_id' => null, 'batch_number' => null, 'details' => 0,
            'withdrawals' => 0, 'matched' => 0, 'unmatched' => 0, 'confirmed' => false, 'message' => $msg];
    }
}

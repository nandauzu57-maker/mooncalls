<?php
/**
 * Partial form pesanan penjualan (dipakai pages/sales/offline.php).
 *
 * Variabel wajib: $formOrder (array|null), $formItems (array), $formCategories,
 *                 $formSkus
 *
 * Bentuk sederhana: satu tabel baris dinamis. Baris kosong diabaikan server.
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

$order = $formOrder;
$items = $formItems;
$categories = $formCategories ?? [];
$skus = $formSkus ?? [];

// Minimal 3 baris kosong saat membuat pesanan baru.
$rows = [];
foreach ($items as $item) {
    $rows[] = [
        'sku_id'   => (int) $item['sku_id'],
        'qty'      => (int) $item['qty'],
        'price'    => (int) round((int) $item['price_minor'] / 100),
        'discount' => (int) round((int) $item['discount_minor'] / 100),
    ];
}
while (count($rows) < 3) {
    $rows[] = ['sku_id' => 0, 'qty' => '', 'price' => '', 'discount' => ''];
}

$selectedCategory = $order ? (int) $order['offline_category_id'] : (int) old('offline_category_id', '0');
?>
<form method="post" action="<?= e(url('sales.offline')) ?>" class="stack" novalidate data-sales-form>
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="<?= $order ? 'update' : 'create' ?>">
    <?php if ($order): ?>
        <input type="hidden" name="order_id" value="<?= (int) $order['id'] ?>">
    <?php else: ?>
        <input type="hidden" name="submit_token" value="<?= e(bin2hex(random_bytes(16))) ?>">
    <?php endif; ?>

    <div class="form-grid">
        <div class="field">
            <label for="so-category">Kategori <span class="text-danger">*</span></label>
            <select class="select" id="so-category" name="offline_category_id" required data-sales-category>
                <option value="">— pilih kategori —</option>
                <?php foreach ($categories as $id => $label): ?>
                    <option value="<?= (int) $id ?>" <?= $selectedCategory === (int) $id ? 'selected' : '' ?>>
                        <?= e($label) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <span class="hint">Kategori menentukan apakah ada tagihan &amp; dari lokasi mana stok diambil.</span>
        </div>
        <div class="field">
            <label for="so-date">Tanggal transaksi <span class="text-danger">*</span></label>
            <input class="input" type="date" id="so-date" name="order_date" required
                   value="<?= e((string) ($order['order_date'] ?? old('order_date', hpp_today()))) ?>">
        </div>
        <div class="field">
            <label for="so-customer">Nama pembeli (opsional)</label>
            <input class="input" type="text" id="so-customer" name="customer_name" maxlength="120"
                   value="<?= e((string) ($order['customer_name'] ?? old('customer_name'))) ?>">
        </div>
        <div class="field">
            <label for="so-phone">Nomor kontak (opsional)</label>
            <input class="input" type="text" id="so-phone" name="customer_phone" maxlength="40"
                   value="<?= e((string) ($order['customer_phone'] ?? old('customer_phone'))) ?>">
        </div>
        <div class="field">
            <label for="so-due">Jatuh tempo (untuk tempo)</label>
            <input class="input" type="date" id="so-due" name="due_date"
                   value="<?= e((string) ($order['due_date'] ?? old('due_date'))) ?>">
        </div>
        <div class="field">
            <label for="so-discount">Diskon transaksi (Rp)</label>
            <input class="input" type="text" id="so-discount" name="discount" inputmode="numeric"
                   placeholder="0"
                   value="<?= e((string) ($order ? (int) round((int) $order['discount_minor'] / 100) : old('discount'))) ?>">
            <span class="hint">Diskon untuk keseluruhan pesanan. Diskon per produk diisi di baris.</span>
        </div>
        <div class="field">
            <label for="so-shipping">Ongkir (Rp)</label>
            <input class="input" type="text" id="so-shipping" name="shipping" inputmode="numeric" placeholder="0"
                   value="<?= e((string) ($order ? (int) round((int) $order['shipping_minor'] / 100) : old('shipping'))) ?>">
        </div>
        <div class="field">
            <label for="so-other">Biaya lain (Rp)</label>
            <input class="input" type="text" id="so-other" name="other" inputmode="numeric" placeholder="0"
                   value="<?= e((string) ($order ? (int) round((int) $order['other_minor'] / 100) : old('other'))) ?>">
        </div>
        <div class="field field--full">
            <label for="so-note">Catatan (opsional)</label>
            <input class="input" type="text" id="so-note" name="note" maxlength="500"
                   value="<?= e((string) ($order['note'] ?? old('note'))) ?>">
        </div>
    </div>

    <div class="divider"></div>
    <div class="section-label">Produk</div>
    <p class="small muted">Pilih SKU lalu isi jumlah. Baris yang kosong diabaikan.
        Harga terisi otomatis dari harga jual SKU dan boleh diubah.</p>

    <div class="table-wrap">
        <table class="table table--compact" data-sales-rows>
            <thead>
                <tr>
                    <th>SKU</th>
                    <th class="cell-actions">Jumlah</th>
                    <th class="cell-actions">Harga (Rp)</th>
                    <th class="cell-actions">Diskon baris (Rp)</th>
                    <th class="cell-actions">Subtotal</th>
                    <th class="cell-actions">Stok</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $index => $row): ?>
                <tr data-sales-row>
                    <td>
                        <select class="select" name="items[<?= $index ?>][sku_id]" data-sales-sku
                                        aria-label="SKU baris <?= $index + 1 ?>">
                            <option value="">— pilih SKU —</option>
                            <?php foreach ($skus as $sku): ?>
                                <option value="<?= (int) $sku['id'] ?>"
                                        data-price="<?= (int) round((int) $sku['price_minor'] / 100) ?>"
                                        data-qty="<?= (int) $sku['qty_on_hand'] ?>"
                                        <?= (int) $row['sku_id'] === (int) $sku['id'] ? 'selected' : '' ?>>
                                    <?= e((string) $sku['code']) ?> · <?= e((string) $sku['product_name']) ?>
                                    (<?= e($sku['color'] !== '' ? (string) $sku['color'] : '—') ?>/<?= e($sku['size'] !== '' ? (string) $sku['size'] : '—') ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                    <td class="cell-actions">
                        <input class="input" type="number" min="0" step="1" inputmode="numeric"
                               style="width:82px;text-align:right"
                               name="items[<?= $index ?>][qty]"
                               aria-label="Jumlah baris <?= $index + 1 ?>"
                               value="<?= e((string) $row['qty']) ?>" data-sales-qty>
                    </td>
                    <td class="cell-actions">
                        <input class="input" type="text" inputmode="numeric" style="width:110px;text-align:right"
                               name="items[<?= $index ?>][price]"
                               aria-label="Harga baris <?= $index + 1 ?>"
                               value="<?= e((string) $row['price']) ?>" data-sales-price>
                    </td>
                    <td class="cell-actions">
                        <input class="input" type="text" inputmode="numeric" style="width:110px;text-align:right"
                               name="items[<?= $index ?>][discount]"
                               aria-label="Diskon baris <?= $index + 1 ?>"
                               value="<?= e((string) $row['discount']) ?>" data-sales-discount>
                    </td>
                    <td class="cell-actions small" data-sales-line>—</td>
                    <td class="cell-actions small muted" data-sales-stock>—</td>
                </tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot>
                <tr>
                    <th colspan="4">Subtotal produk</th>
                    <th class="cell-actions" data-sales-subtotal>—</th>
                    <th></th>
                </tr>
            </tfoot>
        </table>
    </div>

    <button class="btn btn--ghost btn--sm" type="button" data-sales-add>
        <?= icon('plus', 15) ?> Tambah baris
    </button>

    <div class="row row--wrap" style="margin-top:12px;">
        <button class="btn btn--primary" type="submit">
            <?= icon('check', 15) ?> <?= $order ? 'Simpan draf' : 'Buat pesanan (draf)' ?>
        </button>
        <span class="small muted">Stok belum berkurang. Barang keluar saat status DISERAHKAN.</span>
    </div>
</form>

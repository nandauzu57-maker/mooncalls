<?php
/**
 * Partial form batch produksi (dipakai halaman Produksi untuk tambah & ubah).
 *
 * Variabel yang WAJIB sudah ada (disediakan halaman):
 *   $formAction      'create' | 'update'
 *   $formBatch       array|null  baris batch saat mengubah
 *   $formSkuOptions  array sku_id => label (kosong saat membuat batch baru)
 *   $formTargets     array sku_id => target_qty
 *   $productsLocked  bool  (produk tidak bisa diubah saat mengubah batch)
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

$editing = $formAction === 'update' && $formBatch;
$productOptions = production_product_options(true);
?>
<form method="post" action="<?= e(url('production.batches')) ?>" class="stack" novalidate
      data-batch-form>
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="<?= e($formAction) ?>">
    <?php if ($editing): ?>
        <input type="hidden" name="batch_id" value="<?= (int) $formBatch['id'] ?>">
    <?php endif; ?>

    <div class="form-grid">
        <div class="field">
            <label for="pb-product">Produk <span class="text-danger">*</span></label>
            <select class="select" id="pb-product" name="product_id" required
                    <?= $productsLocked ? 'disabled' : '' ?> data-batch-product>
                <?php if (!$editing): ?>
                    <option value="">— pilih produk —</option>
                <?php endif; ?>
                <?php foreach ($productOptions as $id => $label): ?>
                    <option value="<?= (int) $id ?>"
                        <?= (int) ($formBatch['product_id'] ?? old('product_id', '0')) === (int) $id ? 'selected' : '' ?>>
                        <?= e($label) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <?php if ($productsLocked): ?>
                <input type="hidden" name="product_id" value="<?= (int) $formBatch['product_id'] ?>">
                <span class="hint">Produk tidak bisa diubah setelah batch dibuat.</span>
            <?php else: ?>
                <span class="hint">Produk harus punya SKU. Target per SKU muncul setelah produk dipilih.</span>
            <?php endif; ?>
        </div>

        <div class="field">
            <label for="pb-date">Tanggal produksi <span class="text-danger">*</span></label>
            <input class="input" type="date" id="pb-date" name="batch_date" required
                   value="<?= e((string) ($formBatch['batch_date'] ?? old('batch_date', date('Y-m-d')))) ?>">
        </div>

        <div class="field">
            <label for="pb-target">Jumlah produksi (target) <span class="text-danger">*</span></label>
            <input class="input" type="number" id="pb-target" name="target_qty" min="1" step="1" required
                   inputmode="numeric"
                   value="<?= e((string) ($formBatch['target_qty'] ?? old('target_qty'))) ?>">
            <span class="hint">Total pcs yang ditargetkan pada batch ini.</span>
        </div>

        <div class="field">
            <label for="pb-vendor">Vendor / konveksi (opsional)</label>
            <input class="input" type="text" id="pb-vendor" name="vendor_name" maxlength="120"
                   value="<?= e((string) ($formBatch['vendor_name'] ?? old('vendor_name'))) ?>">
        </div>

        <div class="field field--full">
            <label for="pb-note">Catatan (opsional)</label>
            <input class="input" type="text" id="pb-note" name="note" maxlength="500"
                   value="<?= e((string) ($formBatch['note'] ?? old('note'))) ?>">
        </div>
    </div>

    <div class="divider"></div>
    <div class="section-label">Target per SKU (opsional)</div>
    <?php if (!$editing): ?>
        <div data-sku-targets
             data-sku-url="<?= e(url('production.batches', ['skus_for' => '__ID__'])) ?>">
            <p class="small muted">Pilih produk dulu untuk mengisi target per SKU.
                Total target per SKU tidak boleh melebihi jumlah produksi.</p>
        </div>
    <?php else: ?>
        <?php require __DIR__ . '/_targets.php'; ?>
    <?php endif; ?>

    <div class="row row--wrap">
        <button class="btn btn--primary" type="submit">
            <?= icon($editing ? 'check' : 'plus', 15) ?>
            <?= $editing ? 'Simpan perubahan' : 'Buat batch (draf)' ?>
        </button>
        <?php if (!$editing): ?>
            <label class="small muted row" style="gap:6px;align-items:center;">
                <input type="checkbox" name="start_now" value="1">
                Langsung mulai produksi (batch tidak lagi DRAF)
            </label>
        <?php endif; ?>
    </div>
</form>

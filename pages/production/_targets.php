<?php
/**
 * Partial tabel target per SKU (dipakai _form.php).
 *
 * Variabel: $formSkuOptions (sku_id => label), $formTargets (sku_id => qty)
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

$skuLabels = $formSkuOptions ?? [];
$targets   = $formTargets ?? [];
?>
<div class="table-wrap">
    <table class="table table--compact">
        <thead>
            <tr><th>SKU</th><th class="cell-actions">Target (pcs)</th></tr>
        </thead>
        <tbody>
        <?php if (!$skuLabels): ?>
            <tr><td colspan="2">
                <div class="empty">
                    <div class="empty__title">Belum ada SKU</div>
                    <div>Produk ini belum punya SKU aktif — tambahkan varian di menu Produk.</div>
                </div>
            </td></tr>
        <?php endif; ?>
        <?php foreach ($skuLabels as $skuId => $label): ?>
            <tr>
                <td class="small"><?= e((string) $label) ?></td>
                <td class="cell-actions">
                    <input class="input" type="number" min="0" step="1" inputmode="numeric"
                           style="width:96px;text-align:right"
                           name="targets[<?= (int) $skuId ?>]"
                           value="<?= (int) ($targets[(int) $skuId] ?? 0) ?>"
                           aria-label="Target <?= e((string) $label) ?>">
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

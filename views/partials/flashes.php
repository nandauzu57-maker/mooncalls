<?php
/**
 * Flash message.
 * Variabel: $flashes (array of ['type' => ..., 'message' => ...])
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

if (empty($flashes)) {
    return;
}

$map = [
    'success' => ['tone' => 'success', 'icon' => 'check'],
    'error'   => ['tone' => 'danger',  'icon' => 'warn'],
    'warning' => ['tone' => 'warning', 'icon' => 'warn'],
    'info'    => ['tone' => 'info',    'icon' => 'info'],
];
?>
<div class="flashes">
    <?php foreach ($flashes as $flash): ?>
        <?php $meta = $map[$flash['type'] ?? 'info'] ?? $map['info']; ?>
        <div class="alert alert--<?= e($meta['tone']) ?>" role="status">
            <?= icon($meta['icon'], 16) ?>
            <div><?= e((string) $flash['message']) ?></div>
        </div>
    <?php endforeach; ?>
</div>

<?php
/**
 * Penanda awal di <head>: menambahkan class "js" pada <html> agar CSS bisa
 * melipat submenu hanya ketika JavaScript tersedia (tanpa JS semua menu terlihat).
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}
?>
<script>
    document.documentElement.classList.add('js');
</script>

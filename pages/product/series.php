<?php
/**
 * Series (S2) — kelompok produk.
 *
 * Aturan: kode unik, status ACTIVE/INACTIVE. Series yang sudah dipakai produk tidak
 * boleh dihapus (hanya dinonaktifkan) — dijaga aplikasi DAN trigger database.
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

$canCreate = can('product.series', 'CREATE');
$canEdit   = can('product.series', 'EDIT');
$canDelete = can('product.series', 'DELETE');

// --- POST ----------------------------------------------------------------
if (is_post()) {
    csrf_guard();
    $action = (string) input('action', '');

    try {
        if ($action === 'create') {
            require_permission('product.series', 'CREATE');
            $id = series_save([
                'code'        => input('code', ''),
                'name'        => input('name', ''),
                'description' => input('description', ''),
                'status'      => input('status', 'ACTIVE'),
            ]);
            flash('success', 'Series #' . $id . ' dibuat.');
            redirect_to('product.series', ['view' => $id]);
        }

        if ($action === 'update') {
            require_permission('product.series', 'EDIT');
            $id = (int) input('series_id', '0');
            series_save([
                'code'        => input('code', ''),
                'name'        => input('name', ''),
                'description' => input('description', ''),
                'status'      => input('status', 'ACTIVE'),
            ], $id);
            flash('success', 'Series diperbarui.');
            redirect_to('product.series', ['view' => $id]);
        }

        if ($action === 'toggle') {
            require_permission('product.series', 'EDIT');
            $id   = (int) input('series_id', '0');
            $next = series_toggle($id);
            flash('success', 'Status series diubah menjadi ' . product_status_label($next) . '.');
            redirect_to('product.series');
        }

        if ($action === 'delete') {
            require_permission('product.series', 'DELETE');
            $id = (int) input('series_id', '0');
            series_delete($id, (string) input('delete_reason', ''));
            flash('success', 'Series dipindahkan ke Sampah Data. Bisa dipulihkan dalam '
                . TRASH_RETENTION_DAYS . ' hari lewat Data & Pengaturan → Sampah Data.');
            redirect_to('product.series');
        }
    } catch (TrashException $e) {
        flash('error', $e->getMessage());
        redirect_to('settings.trash');
    } catch (ProductsException $e) {
        flash('error', $e->getMessage());
        redirect_to('product.series', ['edit' => input('series_id', '0')]);
    } catch (Throwable $e) {
        error_log('[MOONCALLS NEXT] series: ' . $e->getMessage());
        flash('error', 'Data series gagal disimpan. Coba lagi.');
        redirect_to('product.series');
    }

    flash('error', 'Aksi tidak dikenali.');
    redirect_to('product.series');
}

// --- Data ----------------------------------------------------------------
$filters = [
    'q'  => filter_value('q'),
    'st' => filter_value('st', array_keys(product_statuses())),
];

$where  = [];
$params = [];
if ($filters['q'] !== '') {
    $where[] = '(s.code LIKE :q OR s.name LIKE :q)';
    $params[':q'] = '%' . $filters['q'] . '%';
}
if ($filters['st'] !== '') {
    $where[] = 's.status = :st';
    $params[':st'] = $filters['st'];
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$total = (int) db_value("SELECT COUNT(*) FROM product_series s $whereSql", $params);
$pager = paginate($total, 20);
$rows  = db_all(
    "SELECT s.*,
            (SELECT COUNT(*) FROM products p WHERE p.series_id = s.id) AS product_count,
            (SELECT COUNT(*) FROM skus k
               JOIN products p2 ON p2.id = k.product_id
              WHERE p2.series_id = s.id) AS sku_count
       FROM product_series s $whereSql
      ORDER BY s.name COLLATE NOCASE
      LIMIT {$pager['perPage']} OFFSET {$pager['offset']}",
    $params
);

$editId = (int) input('edit', '0');
$viewId = (int) input('view', '0');
$edit   = $editId > 0 ? series_find($editId) : null;
$view   = $viewId > 0 ? series_find($viewId) : null;

$counts = [
    'total'    => (int) db_value("SELECT COUNT(*) FROM product_series"),
    'active'   => (int) db_value("SELECT COUNT(*) FROM product_series WHERE status = 'ACTIVE'"),
    'inactive' => (int) db_value("SELECT COUNT(*) FROM product_series WHERE status = 'INACTIVE'"),
    'used'     => (int) db_value("SELECT COUNT(DISTINCT series_id) FROM products"),
];

$pageTitle    = 'Series';
$pageSubtitle = 'Produk & Inventory';
layout_app_start($pageTitle, $pageSubtitle);
?>
<div class="page-intro">
    <span class="section-label">Produk &amp; Inventory</span>
    <h1>Series</h1>
    <p>Kelompok produk (mis. SerenitySeries, PinstripeSeries). Satu series menaungi banyak produk;
        series yang sudah dipakai produk hanya bisa <strong>dinonaktifkan</strong>, tidak dihapus.</p>
</div>

<div class="kpi-grid">
    <?php
    stat_card('Total series', (string) $counts['total'], 'terdaftar', 'brand', 'box');
    stat_card('Aktif', (string) $counts['active'], 'bisa dipilih produk baru', 'ok', 'check');
    stat_card('Nonaktif', (string) $counts['inactive'], 'riwayat tetap utuh', 'muted', 'clock');
    stat_card('Sudah dipakai', (string) $counts['used'], 'series punya produk', 'info', 'shield');
    ?>
</div>

<div class="grid grid--sidebar">
    <section class="panel">
        <div class="panel__head">
            <div>
                <div class="panel__title">Daftar series</div>
                <div class="panel__sub"><?= $total ?> series<?= array_filter($filters) ? ' (terfilter)' : '' ?></div>
            </div>
        </div>
        <div class="panel__body panel__body--tight" style="border-bottom:1px solid var(--border);">
            <?php
            render_filters('product.series', [
                ['key' => 'q', 'label' => 'Cari', 'placeholder' => 'Kode atau nama series'],
                ['key' => 'st', 'label' => 'Status', 'type' => 'select', 'empty' => 'Semua status',
                    'options' => array_map(fn($s) => $s['label'], product_statuses())],
            ], $filters);
            ?>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Kode</th><th>Nama</th><th class="cell-actions">Produk / SKU</th>
                        <th>Status</th><th class="cell-actions"></th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$rows): ?>
                    <?php render_empty_row(5, 'Belum ada series',
                        'Tambahkan series pertama pada panel di samping, atau impor master lewat menu Produk.'); ?>
                <?php endif; ?>
                <?php foreach ($rows as $row): ?>
                    <tr>
                        <td><code><?= e((string) $row['code']) ?></code></td>
                        <td>
                            <strong><?= e((string) $row['name']) ?></strong>
                            <?php if (!empty($row['description'])): ?>
                                <div class="small muted"><?= e((string) $row['description']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="small"><?= (int) $row['product_count'] ?> produk ·
                            <?= (int) $row['sku_count'] ?> SKU</td>
                        <td><?= product_status_badge((string) $row['status']) ?></td>
                        <td class="cell-actions">
                            <a class="btn btn--ghost btn--sm"
                               href="<?= e(url('product.series', ['edit' => $row['id']])) ?>">Ubah</a>
                            <a class="btn btn--ghost btn--sm"
                               href="<?= e(url('product.series', ['view' => $row['id']])) ?>">Detail</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php render_pagination('product.series', $pager['page'], $pager['pages'], $total, $filters); ?>
    </section>

    <div class="stack">
        <?php if ($view && !$edit): ?>
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title"><?= e((string) $view['name']) ?></div>
                        <div class="panel__sub"><code><?= e((string) $view['code']) ?></code></div>
                    </div>
                    <div class="panel__actions">
                        <?php if ($canEdit): ?>
                            <a class="btn btn--ghost btn--sm"
                               href="<?= e(url('product.series', ['edit' => $view['id']])) ?>">Ubah</a>
                        <?php endif; ?>
                        <a class="btn btn--ghost btn--sm" href="<?= e(url('product.series')) ?>">Tutup</a>
                    </div>
                </div>
                <div class="panel__body stack stack--sm">
                    <div class="meta-list">
                        <div class="meta-row"><span class="meta-row__key">Status</span>
                            <span class="meta-row__val"><?= product_status_badge((string) $view['status']) ?></span></div>
                        <div class="meta-row"><span class="meta-row__key">Deskripsi</span>
                            <span class="meta-row__val"><?= e((string) ($view['description'] ?? '—')) ?></span></div>
                        <div class="meta-row"><span class="meta-row__key">Dibuat</span>
                            <span class="meta-row__val"><?= e(fmt_datetime($view['created_at'] ?? null)) ?></span></div>
                        <div class="meta-row"><span class="meta-row__key">Diubah</span>
                            <span class="meta-row__val"><?= e(fmt_datetime($view['updated_at'] ?? null)) ?></span></div>
                    </div>
                    <div class="divider"></div>
                    <?php
                    $products = db_all(
                        "SELECT p.id, p.code, p.name, p.status,
                                (SELECT COUNT(*) FROM skus s WHERE s.product_id = p.id) AS sku_count
                           FROM products p WHERE p.series_id = :id
                          ORDER BY p.name COLLATE NOCASE",
                        [':id' => (int) $view['id']]
                    );
                    ?>
                    <div class="section-label">Produk dalam series ini (<?= count($products) ?>)</div>
                    <?php if (!$products): ?>
                        <div class="empty">
                            <div class="empty__title">Belum ada produk</div>
                            <div>Tambahkan produk lewat menu Produk &amp; Inventory → Produk.</div>
                        </div>
                    <?php else: ?>
                        <div class="table-wrap">
                            <table class="table table--compact">
                                <thead><tr><th>Kode</th><th>Produk</th><th class="cell-actions">SKU</th><th>Status</th></tr></thead>
                                <tbody>
                                <?php foreach ($products as $product): ?>
                                    <tr>
                                        <td><code><?= e((string) $product['code']) ?></code></td>
                                        <td>
                                            <a href="<?= e(url('product.products', ['view' => $product['id']])) ?>">
                                                <?= e((string) $product['name']) ?>
                                            </a>
                                        </td>
                                        <td class="small"><?= (int) $product['sku_count'] ?></td>
                                        <td><?= product_status_badge((string) $product['status']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>

                    <?php if ($canDelete): ?>
                        <?php trash_delete_form('product.series', [], ['action' => 'delete', 'series_id' => (int) $view['id']],
                            'Hapus series ini? Data akan masuk Sampah Data dan bisa dipulihkan.',
                            'Hapus series',
                            'Series tanpa produk dipindahkan ke Sampah Data. Bisa dipulihkan '
                            . TRASH_RETENTION_DAYS . ' hari.'); ?>
                    <?php endif; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($canCreate || $edit): ?>
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title"><?= $edit ? 'Ubah series' : 'Tambah series' ?></div>
                        <div class="panel__sub"><?= $edit ? 'Kode unik · status menentukan pilihan produk baru'
                            : 'Satu series menaungi banyak produk' ?></div>
                    </div>
                    <?php if ($edit): ?>
                        <div class="panel__actions">
                            <a class="btn btn--ghost btn--sm" href="<?= e(url('product.series')) ?>">Batal</a>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="panel__body">
                    <form method="post" action="<?= e(url('product.series')) ?>" class="stack" novalidate>
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="<?= $edit ? 'update' : 'create' ?>">
                        <?php if ($edit): ?>
                            <input type="hidden" name="series_id" value="<?= (int) $edit['id'] ?>">
                        <?php endif; ?>

                        <div class="field">
                            <label for="s-code">Kode series <span class="text-danger">*</span></label>
                            <input class="input" type="text" id="s-code" name="code" required maxlength="32"
                                   placeholder="SER-0001"
                                   value="<?= e((string) ($edit['code'] ?? old('code'))) ?>">
                            <span class="hint">Huruf/angka, tanpa spasi. Huruf kecil otomatis jadi besar.</span>
                        </div>
                        <div class="field">
                            <label for="s-name">Nama series <span class="text-danger">*</span></label>
                            <input class="input" type="text" id="s-name" name="name" required maxlength="80"
                                   value="<?= e((string) ($edit['name'] ?? old('name'))) ?>">
                        </div>
                        <div class="field">
                            <label for="s-desc">Deskripsi (opsional)</label>
                            <textarea class="textarea" id="s-desc" name="description" rows="2" maxlength="300"><?= e((string) ($edit['description'] ?? old('description'))) ?></textarea>
                        </div>
                        <div class="field">
                            <label for="s-status">Status</label>
                            <select class="select" id="s-status" name="status">
                                <?php foreach (product_statuses() as $code => $meta): ?>
                                    <option value="<?= e($code) ?>"
                                        <?= (string) ($edit['status'] ?? old('status', 'ACTIVE')) === $code ? 'selected' : '' ?>>
                                        <?= e($meta['label']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <button class="btn btn--primary" type="submit">
                            <?= icon('check', 15) ?> <?= $edit ? 'Simpan perubahan' : 'Tambah series' ?>
                        </button>
                    </form>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($view && !$edit && $canEdit): ?>
            <section class="panel">
                <div class="panel__head">
                    <div>
                        <div class="panel__title">Status series</div>
                        <div class="panel__sub">Nonaktif = tidak dipilih untuk produk baru</div>
                    </div>
                </div>
                <div class="panel__body">
                    <form method="post" action="<?= e(url('product.series')) ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="toggle">
                        <input type="hidden" name="series_id" value="<?= (int) $view['id'] ?>">
                        <button class="btn btn--ghost" type="submit">
                            <?= icon('check', 15) ?>
                            <?= $view['status'] === 'ACTIVE' ? 'Nonaktifkan series' : 'Aktifkan series' ?>
                        </button>
                    </form>
                </div>
            </section>
        <?php endif; ?>
    </div>
</div>
<?php
layout_app_end();

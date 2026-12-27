<?php
/**
 * Partial bersama halaman Laporan (S12).
 *
 * Berisi helper PRESENTASI saja (filter bar, badge final, grafik batang CSS).
 * Tidak ada query tulis dan tidak ada fungsi bisnis di sini.
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

if (!function_exists('report_filter_bar')) {
    /**
     * Filter bar laporan (GET). `$fields` tambahan memakai format render_filters().
     */
    function report_filter_bar(string $route, array $period, array $extra = [], array $fields = []): void
    {
        $periods = report_period_options();
        ?>
        <form method="get" action="index.php" class="filter-bar" style="margin-bottom:16px;">
            <input type="hidden" name="r" value="<?= e($route) ?>">
            <?php foreach ($extra as $key => $value): ?>
                <input type="hidden" name="<?= e((string) $key) ?>" value="<?= e((string) $value) ?>">
            <?php endforeach; ?>

            <div class="field">
                <label for="rp">Periode</label>
                <select class="select" id="rp" name="period">
                    <?php foreach ($periods as $code => $label): ?>
                        <option value="<?= e($code) ?>" <?= $period['key'] === $code ? 'selected' : '' ?>>
                            <?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="rf">Dari</label>
                <input class="input" type="date" id="rf" name="from" value="<?= e($period['from']) ?>">
            </div>
            <div class="field">
                <label for="rt">Sampai</label>
                <input class="input" type="date" id="rt" name="to" value="<?= e($period['to']) ?>">
            </div>

            <?php foreach ($fields as $field): ?>
                <div class="field">
                    <label for="rf-<?= e($field['key']) ?>"><?= e($field['label']) ?></label>
                    <?php if (($field['type'] ?? 'text') === 'select'): ?>
                        <select class="select" id="rf-<?= e($field['key']) ?>"
                                name="<?= e($field['key']) ?>">
                            <option value=""><?= e($field['empty'] ?? 'Semua') ?></option>
                            <?php foreach ($field['options'] as $value => $label): ?>
                                <option value="<?= e((string) $value) ?>"
                                    <?= (string) ($field['value'] ?? '') === (string) $value ? 'selected' : '' ?>>
                                    <?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    <?php else: ?>
                        <input class="input" type="<?= ($field['type'] ?? 'text') === 'date' ? 'date' : 'text' ?>"
                               id="rf-<?= e($field['key']) ?>" name="<?= e($field['key']) ?>"
                               value="<?= e((string) ($field['value'] ?? '')) ?>"
                               placeholder="<?= e($field['placeholder'] ?? '') ?>">
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>

            <button class="btn btn--ghost" type="submit"><?= icon('search', 15) ?> Terapkan</button>
            <a class="btn btn--link" href="<?= e(url($route)) ?>">Reset</a>
        </form>
        <?php
    }
}

if (!function_exists('report_period_note')) {
    /** Keterangan periode + read-only. */
    function report_period_note(array $period, string $extra = ''): void
    {
        ?>
        <div class="row row--wrap" style="margin-bottom:14px;">
            <span class="small muted"><?= e($period['label']) ?> ·
                <?= e(fmt_date($period['from'])) ?> – <?= e(fmt_date($period['to'])) ?></span>
            <span class="small muted">· Laporan bersifat baca saja (tidak mengubah data)</span>
            <?php if ($extra !== ''): ?>
                <span class="small muted">· <?= e($extra) ?></span>
            <?php endif; ?>
        </div>
        <?php
    }
}

if (!function_exists('report_final_alert')) {
    /** Peringatan "belum final" + alasannya. */
    function report_final_alert(bool $final, array $reasons, string $linkRoute = '', string $linkLabel = ''): void
    {
        if ($final) {
            return;
        }
        ?>
        <div class="alert alert--warning">
            <?= icon('warn', 16) ?>
            <div><strong>Laba kotor BELUM FINAL.</strong>
                <?= e(report_final_reason($reasons)) ?>.
                <?php if ($linkRoute !== ''): ?>
                    <a href="<?= e(url($linkRoute)) ?>"><?= e($linkLabel) ?></a>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }
}

if (!function_exists('report_bar_chart')) {
    /**
     * Grafik batang CSS (tanpa library). $rows = [['label'=>..,'value'=>int], ...]
     */
    function report_bar_chart(array $rows, string $caption = ''): void
    {
        if (!$rows) {
            echo '<div class="empty"><div class="empty__title">Belum ada data pada periode ini</div></div>';

            return;
        }

        $max = 0;
        foreach ($rows as $row) {
            $max = max($max, abs((int) ($row['value'] ?? 0)));
        }
        ?>
        <div class="exp-chart" role="img" aria-label="<?= e($caption !== '' ? $caption : 'Grafik tren') ?>">
            <?php foreach ($rows as $row):
                $value = (int) ($row['value'] ?? 0);
                $height = $max > 0 ? (int) round(abs($value) / $max * 100) : 0; ?>
                <div class="exp-chart__col"
                     title="<?= e((string) ($row['label'] ?? '') . ': ' . fmt_minor($value)) ?>">
                    <span class="exp-chart__bar" style="height:<?= max(2, $height) ?>%"></span>
                    <span class="exp-chart__label"><?= e((string) ($row['label'] ?? '')) ?></span>
                </div>
            <?php endforeach; ?>
        </div>
        <?php if ($caption !== ''): ?>
            <p class="small muted" style="margin-top:8px;"><?= e($caption) ?></p>
        <?php endif;
    }
}

if (!function_exists('report_money_or_dash')) {
    function report_money_or_dash(?int $minor): string
    {
        return $minor === null ? '—' : fmt_minor($minor);
    }
}

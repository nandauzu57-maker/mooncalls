<?php
/**
 * Pembaca file spreadsheet (CSV / XLSX) — dipakai modul impor master (S2).
 *
 * KENAPA DITULIS SENDIRI (pola sama dengan pustaka aplikasi lama, dipakai ulang):
 * konfigurasi PHP di server produksi tidak dapat diperiksa dari sini, jadi modul ini
 * HANYA memakai fungsi yang pasti tersedia:
 *   - fgetcsv()   (inti PHP) untuk CSV
 *   - gzinflate() (ekstensi zlib) untuk XLSX
 * Tidak ada ketergantungan pada ZipArchive, SimpleXML, DOM, atau fileinfo.
 *
 * Keamanan: file unggahan TIDAK pernah di-include/di-execute, hanya dibaca sebagai data.
 * Jenis file ditentukan dari magic bytes, bukan dari nama file.
 */
declare(strict_types=1);

/** Batas ukuran file impor (byte). */
const SHEET_MAX_BYTES = 5 * 1024 * 1024;

/** Batas jumlah baris data per impor. */
const SHEET_MAX_ROWS = 5000;

/** Batasan pembaca file — ditampilkan di UI supaya pemilik tahu apa yang didukung. */
function sheet_limitations(): array
{
    return [
        'Format yang didukung: CSV (koma/semicolon/tab/pipe) dan XLSX (Excel 2007+).',
        'Format .xls (Excel 97-2003) TIDAK didukung — simpan ulang sebagai .xlsx atau .csv.',
        'XLSX: hanya worksheet PERTAMA yang dibaca; gambar, gaya, dan makro diabaikan; '
            . 'rumus memakai nilai tersimpan.',
        'Baris pertama selalu dianggap baris judul kolom.',
        'Batas ' . (int) (SHEET_MAX_BYTES / 1048576) . ' MB dan ' . SHEET_MAX_ROWS . ' baris per file.',
    ];
}

function sheet_allowed_extensions(): array
{
    return ['csv', 'txt', 'xlsx'];
}

/**
 * Deteksi jenis file dari ISI (magic bytes).
 * @return array{type:string,ext:string,ok:bool,error:?string}
 */
function sheet_detect_type(string $path, string $originalName = ''): array
{
    if (!is_file($path) || !is_readable($path)) {
        return ['type' => '', 'ext' => '', 'ok' => false, 'error' => 'File tidak dapat dibaca.'];
    }

    $size = (int) filesize($path);
    if ($size <= 0) {
        return ['type' => '', 'ext' => '', 'ok' => false, 'error' => 'File kosong.'];
    }
    if ($size > SHEET_MAX_BYTES) {
        return ['type' => '', 'ext' => '', 'ok' => false,
            'error' => 'Ukuran file melebihi batas ' . (int) (SHEET_MAX_BYTES / 1048576) . ' MB.'];
    }

    $handle = fopen($path, 'rb');
    $magic  = $handle ? (string) fread($handle, 8) : '';
    if ($handle) {
        fclose($handle);
    }

    if (str_starts_with($magic, "PK\x03\x04") || str_starts_with($magic, "PK\x05\x06")) {
        return ['type' => 'XLSX', 'ext' => 'xlsx', 'ok' => true, 'error' => null];
    }
    if (str_starts_with($magic, "\xD0\xCF\x11\xE0")) {
        return ['type' => 'XLS', 'ext' => 'xls', 'ok' => false,
            'error' => 'File .xls (Excel 97-2003) belum didukung. Simpan ulang sebagai .xlsx atau .csv.'];
    }

    $sample = (string) file_get_contents($path, false, null, 0, 4096);
    if (str_contains($sample, "\0")) {
        $name = $originalName !== '' ? $originalName : basename($path);

        return ['type' => '', 'ext' => '', 'ok' => false,
            'error' => 'File "' . $name . '" bukan CSV/XLSX (terdeteksi biner).'];
    }

    return ['type' => 'CSV', 'ext' => 'csv', 'ok' => true, 'error' => null];
}

/** Nama file aman untuk ditampilkan/disimpan (tanpa path & null byte). */
function sheet_safe_filename(string $name): string
{
    $name = str_replace(["\0", '\\'], ['', '/'], $name);
    $name = basename($name);
    $name = preg_replace('/[^A-Za-z0-9._ ()\-]+/u', '_', $name) ?? 'file';
    $name = mb_substr(trim($name), 0, 160);

    return $name !== '' ? $name : 'file';
}

/**
 * Baca file menjadi baris asosiatif (header → nilai).
 *
 * @return array{ok:bool,headers:array<int,string>,rows:array<int,array<string,string>>,
 *               delimiter:?string,error:?string,warnings:array<int,string>}
 */
function sheet_read(string $path, string $type): array
{
    return match ($type) {
        'XLSX'  => sheet_read_xlsx($path),
        'CSV'   => sheet_read_csv($path),
        default => ['ok' => false, 'headers' => [], 'rows' => [], 'delimiter' => null,
            'warnings' => [], 'error' => 'Jenis file tidak didukung.'],
    };
}

// --- CSV -----------------------------------------------------------------

function sheet_read_csv(string $path): array
{
    $handle = fopen($path, 'rb');
    if (!$handle) {
        return ['ok' => false, 'headers' => [], 'rows' => [], 'delimiter' => null,
            'warnings' => [], 'error' => 'File CSV tidak dapat dibuka.'];
    }

    $sample = '';
    for ($i = 0; $i < 5 && !feof($handle); $i++) {
        $sample .= (string) fgets($handle);
    }
    rewind($handle);
    $delimiter = sheet_detect_delimiter($sample);

    // Baca ke grid mentah dulu supaya baris judul/pembuka bisa dilewati.
    $grid = [];
    $rowNo = 0;
    $warnings = [];
    while (($line = fgetcsv($handle, 0, $delimiter, '"', '\\')) !== false) {
        $rowNo++;
        if ($line === [null]) { continue; }
        $values = [];
        foreach ($line as $v) {
            $values[] = sheet_normalize_text(str_replace("\xEF\xBB\xBF", '', (string) ($v ?? '')));
        }
        $grid[$rowNo] = $values;
    }
    fclose($handle);

    if (!$grid) {
        return ['ok' => false, 'headers' => [], 'rows' => [], 'delimiter' => $delimiter,
            'warnings' => [], 'error' => 'File CSV kosong.'];
    }

    [$headers, $rows] = sheet_parse_grid($grid, $warnings, true);
    if ($headers === null) {
        return ['ok' => false, 'headers' => [], 'rows' => [], 'delimiter' => $delimiter,
            'warnings' => $warnings, 'error' => 'File CSV tidak memiliki baris judul kolom.'];
    }

    return ['ok' => true, 'headers' => $headers, 'rows' => $rows, 'delimiter' => $delimiter,
        'warnings' => array_slice($warnings, 0, 20), 'error' => null,
        'sheet_name' => 'CSV', 'sheet_index' => 0, 'sheet_count' => 1,
        'header_row' => sheet_last_header_row()];
}

function sheet_detect_delimiter(string $sample): string
{
    $candidates = [',' => 0, ';' => 0, "\t" => 0, '|' => 0];
    $inQuotes   = false;
    $length     = strlen($sample);

    for ($i = 0; $i < $length; $i++) {
        $char = $sample[$i];
        if ($char === '"') {
            $inQuotes = !$inQuotes;
            continue;
        }
        if ($inQuotes || $char === "\n") {
            continue;
        }
        if (isset($candidates[$char])) {
            $candidates[$char]++;
        }
    }

    arsort($candidates);
    $best = array_key_first($candidates);

    return $best !== null && $candidates[$best] > 0 ? (string) $best : ',';
}

/** Normalisasi teks sel: buang BOM/NBSP, perbaiki encoding, trim. */
function sheet_normalize_text(string $value): string
{
    $value = str_replace(["\xEF\xBB\xBF", "\xC2\xA0"], '', $value);
    if ($value !== '' && !mb_check_encoding($value, 'UTF-8')) {
        $value = mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
    }

    return trim($value);
}

/** Judul kolom → nama unik (kolom tanpa judul diberi nama urutan). */
function sheet_normalize_headers(array $rawHeaders): array
{
    $headers = [];
    $used    = [];

    foreach ($rawHeaders as $index => $name) {
        $name = sheet_normalize_text((string) $name);
        if ($name === '') {
            $name = 'kolom_' . ($index + 1);
        }
        $name = mb_substr($name, 0, 120);
        $base = $name;
        $n    = 2;
        while (isset($used[$name])) {
            $name = $base . ' (' . $n . ')';
            $n++;
        }
        $used[$name] = true;
        $headers[]   = $name;
    }

    return $headers;
}

// --- XLSX ----------------------------------------------------------------

function sheet_read_xlsx(string $path): array
{
    $empty = ['ok' => false, 'headers' => [], 'rows' => [], 'delimiter' => null, 'warnings' => []];

    if (!function_exists('gzinflate')) {
        return $empty + ['error' => 'Ekstensi zlib tidak tersedia sehingga XLSX tidak dapat dibaca. Unggah CSV.'];
    }

    $entries = sheet_zip_entries($path);
    if (!($entries['ok'] ?? false)) {
        return $empty + ['error' => 'File XLSX tidak dapat dibaca: ' . ($entries['error'] ?? 'struktur ZIP tidak dikenal')];
    }
    $files = $entries['files'];

    $warnings = [];
    $shared = [];
    $ssPath = sheet_xlsx_find_entry($files, 'xl/sharedStrings.xml');
    if ($ssPath !== null) {
        $shared = sheet_xlsx_shared_strings($files[$ssPath]);
    } else {
        $warnings[] = 'File XLSX tidak memiliki sharedStrings (teks dibaca inline).';
    }

    // Daftar worksheet dari workbook + rels (bukan asumsi "sheet pertama").
    $sheets = sheet_xlsx_list_sheets($files);
    if (!$sheets) {
        foreach (array_keys($files) as $name) {
            if (preg_match('#^xl/worksheets/[^/]+\.xml$#i', $name)) {
                $sheets[] = ['name' => basename($name, '.xml'), 'path' => $name];
            }
        }
    }
    if (!$sheets) {
        return $empty + ['warnings' => $warnings, 'error' => 'Worksheet XLSX tidak ditemukan.'];
    }

    // Baca SEMUA sheet, pilih yang isinya paling mungkin tabel data.
    $evaluated = [];
    foreach ($sheets as $index => $sheet) {
        $real = sheet_xlsx_find_entry($files, $sheet['path']);
        if ($real === null) {
            continue;
        }
        $w = [];
        $grid = sheet_xlsx_sheet_grid($files[$real], $shared, $w);
        $rows = 0; $cols = 0;
        foreach ($grid as $cells) {
            $filled = array_filter($cells, static fn($v) => trim((string) $v) !== '');
            if ($filled) { $rows++; $cols = max($cols, max(array_keys($cells)) + 1); }
        }
        $evaluated[] = ['index' => $index, 'name' => $sheet['name'], 'grid' => $grid,
            'warnings' => $w, 'rows' => $rows, 'cols' => $cols, 'score' => $rows * max(1, $cols)];
    }
    if (!$evaluated) {
        return $empty + ['warnings' => $warnings, 'error' => 'Worksheet XLSX tidak dapat dibaca.'];
    }

    usort($evaluated, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);
    $chosen = $evaluated[0];
    $warnings = array_merge($warnings, $chosen['warnings']);
    $sheetCount = count($evaluated);

    if ($chosen['rows'] === 0) {
        return $empty + ['warnings' => $warnings,
            'error' => $sheetCount > 1
                ? 'Semua worksheet (' . $sheetCount . ') kosong — tidak ada baris data.'
                : 'Worksheet "' . $chosen['name'] . '" tidak berisi baris data.'];
    }

    [$headers, $rowsOut] = sheet_parse_grid($chosen['grid'], $warnings);
    if ($headers === null) {
        return $empty + ['warnings' => $warnings,
            'error' => 'Tidak ada baris judul kolom (minimal 2 kolom terisi).'];
    }

    return ['ok' => true, 'headers'    => $headers, 'rows' => $rowsOut, 'delimiter' => null,
        'warnings' => array_slice($warnings, 0, 20), 'error' => null,
        'sheet_name' => (string) $chosen['name'],
        'sheet_index' => (int) $chosen['index'],
        'sheet_count' => $sheetCount,
        'header_row' => sheet_last_header_row()];
}

/**
 * Pembaca ZIP minimal (baca saja) — central directory + inflate.
 * @return array{ok:bool,files?:array<string,string>,error?:string}
 */
function sheet_zip_entries(string $path, int $maxEntries = 500, int $maxBytes = 20971520): array
{
    $data = (string) file_get_contents($path);
    $size = strlen($data);
    if ($size < 22) {
        return ['ok' => false, 'error' => 'File terlalu kecil untuk ZIP.'];
    }

    $searchStart = max(0, $size - 65557);
    $eocdPos     = strrpos(substr($data, $searchStart), "PK\x05\x06");
    if ($eocdPos === false) {
        return ['ok' => false, 'error' => 'End of Central Directory tidak ditemukan.'];
    }
    $eocd = $searchStart + $eocdPos;

    $entryCount = sheet_zip_u16($data, $eocd + 10);
    $cdOffset   = sheet_zip_u32($data, $eocd + 16);
    $cdSize     = sheet_zip_u32($data, $eocd + 12);

    if ($cdOffset <= 0 || $cdOffset >= $size || $cdSize <= 0) {
        return ['ok' => false, 'error' => 'Central Directory tidak valid.'];
    }
    if ($entryCount > $maxEntries) {
        return ['ok' => false, 'error' => 'File ZIP memiliki terlalu banyak entri (' . $entryCount . ').'];
    }

    $files = [];
    $pos   = $cdOffset;
    $total = 0;

    for ($i = 0; $i < $entryCount; $i++) {
        if (substr($data, $pos, 4) !== "PK\x01\x02") {
            break;
        }
        $method         = sheet_zip_u16($data, $pos + 10);
        $compressedSize = sheet_zip_u32($data, $pos + 20);
        $nameLen        = sheet_zip_u16($data, $pos + 28);
        $extraLen       = sheet_zip_u16($data, $pos + 30);
        $commentLen     = sheet_zip_u16($data, $pos + 32);
        $localOffset    = sheet_zip_u32($data, $pos + 42);
        $name           = substr($data, $pos + 46, $nameLen);

        $pos += 46 + $nameLen + $extraLen + $commentLen;

        if ($name === '' || str_ends_with($name, '/')) {
            continue;
        }
        // Toleran huruf besar/kecil (XL/worksheets/... juga diterima).
        if (!preg_match('#^(xl/|\[content_types\]\.xml)#', strtolower($name))) {
            continue;
        }
        if (str_contains($name, '..')) {
            continue;
        }

        if ($localOffset + 30 > $size || substr($data, $localOffset, 4) !== "PK\x03\x04") {
            return ['ok' => false, 'error' => 'Local header ZIP tidak valid untuk ' . $name . '.'];
        }
        $localNameLen = sheet_zip_u16($data, $localOffset + 26);
        $localExtra   = sheet_zip_u16($data, $localOffset + 28);
        $dataStart    = $localOffset + 30 + $localNameLen + $localExtra;

        if ($compressedSize <= 0 || $dataStart + $compressedSize > $size) {
            $next = strpos($data, "PK\x03\x04", $dataStart);
            $compressedSize = ($next === false ? $size : $next) - $dataStart - 16;
        }
        if ($compressedSize <= 0) {
            continue;
        }

        $raw = substr($data, $dataStart, $compressedSize);
        if ($method === 0) {
            $content = $raw;
        } elseif ($method === 8) {
            $content = @gzinflate($raw);
            if ($content === false) {
                $content = @gzuncompress($raw);
            }
            if ($content === false) {
                return ['ok' => false, 'error' => 'Entri ZIP ' . $name . ' gagal dibuka (format tidak didukung).'];
            }
        } else {
            continue;
        }

        $total += strlen($content);
        if ($total > $maxBytes) {
            return ['ok' => false, 'error' => 'Isi XLSX terlalu besar setelah dibuka (> '
                . (int) ($maxBytes / 1048576) . ' MB).'];
        }

        $files[$name] = $content;
    }

    if (!$files) {
        return ['ok' => false, 'error' => 'Tidak ada bagian XLSX yang dapat dibaca.'];
    }

    return ['ok' => true, 'files' => $files];
}

function sheet_zip_u16(string $data, int $offset): int
{
    if ($offset + 2 > strlen($data)) {
        return 0;
    }

    return unpack('v', substr($data, $offset, 2))[1];
}

function sheet_zip_u32(string $data, int $offset): int
{
    if ($offset + 4 > strlen($data)) {
        return 0;
    }

    return unpack('V', substr($data, $offset, 4))[1];
}

function sheet_xlsx_first_sheet_target(array $files): ?string
{
    if (!isset($files['xl/workbook.xml'], $files['xl/_rels/workbook.xml.rels'])) {
        return null;
    }
    if (!preg_match_all('/<sheet\b[^>]*>/i', $files['xl/workbook.xml'], $sheets)) {
        return null;
    }

    $relId = null;
    foreach ($sheets[0] as $tag) {
        if (preg_match('/r:id="([^"]+)"/i', $tag, $m)) {
            $relId = $m[1];
            break;
        }
    }
    if ($relId === null) {
        return null;
    }
    if (!preg_match_all('/<Relationship\b[^>]*>/i', $files['xl/_rels/workbook.xml.rels'], $rels)) {
        return null;
    }
    foreach ($rels[0] as $tag) {
        if (!preg_match('/Id="' . preg_quote($relId, '/') . '"/i', $tag)) {
            continue;
        }
        if (!preg_match('/Target="([^"]+)"/i', $tag, $m)) {
            continue;
        }
        $target = ltrim($m[1], '/');
        if (str_starts_with($target, 'xl/')) {
            return $target;
        }

        return 'xl/' . $target;
    }

    return null;
}

function sheet_xlsx_shared_strings(string $xml): array
{
    $strings = [];
    if (!preg_match_all('#<si\b[^>]*>(.*?)</si>#s', $xml, $items)) {
        return $strings;
    }

    foreach ($items[1] as $item) {
        $text = '';
        if (preg_match_all('#<t\b[^>]*>(.*?)</t>#s', $item, $parts)) {
            foreach ($parts[1] as $part) {
                $text .= sheet_xml_text($part);
            }
        }
        $strings[] = $text;
    }

    return $strings;
}

/** Worksheet XML → grid [rowNumber => [colIndex => value]]. */
function sheet_xlsx_sheet_grid(string $xml, array $shared, array &$warnings): array
{
    $grid = [];
    // Toleran prefix namespace: <row>/<x:row>, <c>/<x:c>, <v>/<x:v>, <t>/<x:t>
    if (!preg_match_all('#<(?:\w+:)?row\b([^>]*)(?:/>|>(.*?)</(?:\w+:)?row>)#is',
            $xml, $rows, PREG_SET_ORDER)) {
        return $grid;
    }

    $rowNo = 0;
    foreach ($rows as $rowMatch) {
        $rowNo++;
        if (preg_match('/\br="(\d+)"/', $rowMatch[1], $m)) {
            $rowNo = (int) $m[1];
        }
        $inside = $rowMatch[2] ?? '';
        $cells = [];
        $autoCol = 0;

        if (preg_match_all('#<(?:\w+:)?c\b([^>]*)(?:/>|>(.*?)</(?:\w+:)?c>)#is',
                $inside, $cellMatches, PREG_SET_ORDER)) {
            foreach ($cellMatches as $cm) {
                $attrs = $cm[1];
                $body  = $cm[2] ?? '';
                $autoCol++;

                $colIndex = $autoCol - 1;
                if (preg_match('/\br="([A-Z]+)\d+"/i', $attrs, $m)) {
                    $colIndex = sheet_xlsx_column_index($m[1]);
                }

                $type = preg_match('/\bt="([^"]+)"/i', $attrs, $m) ? strtolower($m[1]) : '';

                $value = '';
                if ($type === 'inlinestr') {
                    if (preg_match_all('#<(?:\w+:)?t\b[^>]*>(.*?)</(?:\w+:)?t>#is', $body, $parts)) {
                        foreach ($parts[1] as $part) {
                            $value .= sheet_xml_text($part);
                        }
                    }
                } elseif (preg_match('#<(?:\w+:)?v\b[^>]*>(.*?)</(?:\w+:)?v>#is', $body, $m)) {
                    $raw = sheet_xml_text($m[1]);
                    if ($type === 's') {
                        $idx = (int) $raw;
                        $value = $shared[$idx] ?? '';
                        if (!isset($shared[$idx])) {
                            $warnings[] = 'Referensi shared string #' . $idx . ' tidak ditemukan (sel dibaca kosong).';
                        }
                    } elseif ($type === 'b') {
                        $value = $raw === '1' ? 'TRUE' : 'FALSE';
                    } else {
                        $value = $raw;
                    }
                }

                $cells[$colIndex] = $value;
            }
        }

        if ($cells) {
            ksort($cells);
            $grid[$rowNo] = $cells;
        }
    }

    return $grid;
}

/** "B" → 1, "AA" → 26 (0-based). */
function sheet_xlsx_column_index(string $letters): int
{
    $letters = strtoupper($letters);
    $index   = 0;
    for ($i = 0; $i < strlen($letters); $i++) {
        $index = $index * 26 + (ord($letters[$i]) - 64);
    }

    return max(0, $index - 1);
}

function sheet_xml_text(string $value): string
{
    $value = html_entity_decode($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    $value = preg_replace('/_x[0-9A-Fa-f]{4}_/', '', $value) ?? $value;

    return str_replace(["\r", "\t"], ['', ' '], $value);
}

// ===========================================================================
// DETEKSI HEADER & PEMILIHAN SHEET (perbaikan import marketplace)
// ===========================================================================

/** Baris header terakhir yang terdeteksi (untuk pelaporan UI). */
function sheet_last_header_row(): int
{
    return (int) ($GLOBALS['__sheet_last_header_row'] ?? 0);
}

/** Cari entri ZIP secara case-insensitive. */
function sheet_xlsx_find_entry(array $files, string $path): ?string
{
    if (isset($files[$path])) {
        return $path;
    }
    foreach (array_keys($files) as $name) {
        if (strcasecmp($name, $path) === 0) {
            return $name;
        }
    }
    return null;
}

/** Daftar worksheet (nama + path) dari workbook.xml + rels. */
function sheet_xlsx_list_sheets(array $files): array
{
    $wb = sheet_xlsx_find_entry($files, 'xl/workbook.xml');
    if ($wb === null) {
        return [];
    }

    $relMap = [];
    $rels = sheet_xlsx_find_entry($files, 'xl/_rels/workbook.xml.rels');
    if ($rels !== null
        && preg_match_all('#<(?:\w+:)?Relationship\b([^>]*)/?>#i', $files[$rels], $tags, PREG_SET_ORDER)) {
        foreach ($tags as $tag) {
            if (!preg_match('/\bId\s*=\s*"([^"]*)"/i', $tag[1], $mId)) { continue; }
            if (!preg_match('/\bTarget\s*=\s*"([^"]*)"/i', $tag[1], $mT)) { continue; }
            $target = ltrim(str_replace('\\', '/', $mT[1]), '/');
            if (!str_starts_with(strtolower($target), 'xl/')) {
                $target = 'xl/' . $target;
            }
            $relMap[$mId[1]] = $target;
        }
    }

    $sheets = [];
    if (preg_match_all('#<(?:\w+:)?sheet\b([^>]*)/?>#i', $files[$wb], $tags, PREG_SET_ORDER)) {
        foreach ($tags as $tag) {
            $rid = preg_match('/\br:id\s*=\s*"([^"]*)"/i', $tag[1], $m) ? $m[1] : null;
            $name = preg_match('/\bname\s*=\s*"([^"]*)"/i', $tag[1], $m) ? $m[1] : ('Sheet' . (count($sheets) + 1));
            $path = $rid !== null ? ($relMap[$rid] ?? null) : null;
            if ($path === null) {
                $path = 'xl/worksheets/sheet' . (count($sheets) + 1) . '.xml';
            }
            $sheets[] = ['name' => $name, 'path' => $path];
        }
    }

    return $sheets;
}

/**
 * Deteksi baris header di dalam grid (melewati baris judul/pembuka).
 * Skor: banyak sel terisi + nilai unik + teks pendek − hukuman angka.
 */
function sheet_detect_header_row(array $grid): ?int
{
    $best = null;
    $bestScore = PHP_INT_MIN;
    $position = 0;

    foreach ($grid as $rowNo => $cells) {
        $position++;
        if ($position > 15) { break; }

        $values = [];
        foreach ($cells as $v) {
            $t = trim((string) $v);
            if ($t !== '') { $values[] = $t; }
        }
        $n = count($values);
        if ($n < 2) { continue; }

        $unique = count(array_unique($values));
        $numeric = 0; $short = 0;
        foreach ($values as $v) {
            if (preg_match('/^-?\d+([.,]\d+)?$/', $v) || preg_match('/^Rp\s?[\d.]+/i', $v)) { $numeric++; }
            if (mb_strlen($v) <= 48) { $short++; }
        }
        $score = $n * 3 + $unique * 2 + $short - (int) ($numeric / max(1, $n) * $n * 4);

        if ($score > $bestScore) {
            $bestScore = $score;
            $best = (int) $rowNo;
        }
    }

    return $best;
}

/**
 * Grid mentah → [headers, rows asosiatif].
 * @return array{0:?array,1:array}
 */
function sheet_parse_grid(array $grid, array &$warnings, bool $keepEmptyRows = false): array
{
    $headerRow = sheet_detect_header_row($grid);
    if ($headerRow === null) {
        return [null, []];
    }
    $GLOBALS['__sheet_last_header_row'] = $headerRow;

    $headerCells = [];
    $width = 0;
    foreach ($grid[$headerRow] as $i => $v) {
        $width = max($width, $i + 1);
    }
    for ($i = 0; $i < $width; $i++) {
        $headerCells[] = sheet_normalize_text((string) ($grid[$headerRow][$i] ?? ''));
    }
    $headers = sheet_normalize_headers($headerCells);

    $rows = [];
    foreach ($grid as $rowNo => $cells) {
        if ((int) $rowNo <= $headerRow) { continue; }
        $values = [];
        for ($i = 0; $i < $width; $i++) {
            $values[] = sheet_normalize_text((string) ($cells[$i] ?? ''));
        }
        // Baris kosong: XLSX dilewati (perilaku lama), CSV DIPERTAHANKAN agar
        // operator melihatnya sebagai baris SKIPPED (perilaku lama juga).
        if (!$keepEmptyRows && implode('', $values) === '') { continue; }
        $assoc = [];
        foreach ($headers as $idx => $name) {
            $assoc[$name] = $values[$idx] ?? '';
        }
        $rows[] = $assoc;
        if (count($rows) > SHEET_MAX_ROWS) {
            $warnings[] = 'File melebihi ' . SHEET_MAX_ROWS . ' baris — dipotong.';
            break;
        }
    }

    return [$headers, $rows];
}

// ===========================================================================
// v19 — PEMBACA WORKBOOK MULTI-SHEET + KEY-VALUE + PRESISI ID (fondasi impor)
// ===========================================================================

/**
 * Baca SEMUA sheet dalam workbook (XLSX) atau CSV sebagai kumpulan sheet mentah.
 *
 * Setiap sheet: nama, grid nilai (rowNo => colIdx => string), dan peta tipe sel
 * (untuk mendeteksi ID yang tersimpan sebagai angka Excel — presisi hilang).
 *
 * @return array{ok:bool,error:?string,type:string,name:string,sha256:string,size:int,
 *               sheets:array<int,array{index:int,name:string,grid:array,cells:array,
 *                 row_count:int,col_count:int,warnings:array}>,warnings:array}
 */
function sheet_read_workbook(string $path): array
{
    $out = ['ok' => false, 'error' => null, 'type' => '', 'name' => basename($path),
        'sha256' => '', 'size' => 0, 'sheets' => [], 'warnings' => []];

    $detected = sheet_detect_type($path);
    if (!$detected['ok']) {
        return array_merge($out, ['error' => (string) $detected['error']]);
    }
    $out['type'] = (string) $detected['type'];
    $out['size'] = (int) (@filesize($path) ?: 0);
    $out['sha256'] = (string) @hash_file('sha256', $path);

    if ($out['type'] === 'CSV') {
        $handle = fopen($path, 'rb');
        if (!$handle) {
            return array_merge($out, ['error' => 'File CSV tidak dapat dibuka.']);
        }
        $sample = '';
        for ($i = 0; $i < 5 && !feof($handle); $i++) {
            $sample .= (string) fgets($handle);
        }
        rewind($handle);
        $delimiter = sheet_detect_delimiter($sample);
        $grid = [];
        $cellsByRow = [];
        $rowNo = 0;
        while (($line = fgetcsv($handle, 0, $delimiter, '"', '\\')) !== false) {
            $rowNo++;
            if ($line === [null]) { continue; }
            $values = [];
            $cells = [];
            foreach ($line as $i => $v) {
                $val = sheet_normalize_text(str_replace("\xEF\xBB\xBF", '', (string) ($v ?? '')));
                $values[$i] = $val;
                $cells[$i] = ['v' => $val, 't' => 's'];
            }
            if (implode('', $values) !== '') {
                $grid[$rowNo] = $values;
                $cellsByRow[$rowNo] = $cells;
            }
        }
        fclose($handle);
        if (!$grid) {
            return array_merge($out, ['error' => 'File CSV kosong.']);
        }
        $bounds = sheet_grid_bounds($grid);
        $out['sheets'][] = ['index' => 0, 'name' => 'CSV', 'grid' => $grid,
            'cells' => $cellsByRow ?? [], 'row_count' => $bounds['filled_rows'],
            'col_count' => $bounds['cols'], 'warnings' => []];
        $out['ok'] = true;

        return $out;
    }

    if (!function_exists('gzinflate')) {
        return array_merge($out, ['error' => 'Ekstensi zlib tidak tersedia sehingga XLSX tidak dapat dibaca.']);
    }
    $entries = sheet_zip_entries($path);
    if (!($entries['ok'] ?? false)) {
        return array_merge($out, ['error' => 'File XLSX tidak dapat dibaca: ' . ($entries['error'] ?? 'struktur ZIP tidak dikenal')]);
    }
    $files = $entries['files'];
    $warnings = [];
    $shared = [];
    $ssPath = sheet_xlsx_find_entry($files, 'xl/sharedStrings.xml');
    if ($ssPath !== null) {
        $shared = sheet_xlsx_shared_strings($files[$ssPath]);
    } else {
        $warnings[] = 'File XLSX tidak memiliki sharedStrings (teks dibaca inline).';
    }

    $sheets = sheet_xlsx_list_sheets($files);
    if (!$sheets) {
        foreach (array_keys($files) as $name) {
            if (preg_match('#^xl/worksheets/[^/]+\.xml$#i', $name)) {
                $sheets[] = ['name' => basename($name, '.xml'), 'path' => $name];
            }
        }
    }
    if (!$sheets) {
        return array_merge($out, ['error' => 'Worksheet XLSX tidak ditemukan.', 'warnings' => $warnings]);
    }

    $index = 0;
    foreach ($sheets as $sheet) {
        $real = sheet_xlsx_find_entry($files, (string) $sheet['path']);
        if ($real === null) { continue; }
        $w = [];
        $cells = sheet_xlsx_sheet_cellmap($files[$real], $shared, $w);
        $grid = [];
        foreach ($cells as $rowNo => $rowCells) {
            $row = [];
            foreach ($rowCells as $ci => $cell) {
                $row[$ci] = (string) $cell['v'];
            }
            if (implode('', $row) !== '') {
                $grid[$rowNo] = $row;
            }
        }
        $bounds = sheet_grid_bounds($grid);
        $out['sheets'][] = ['index' => $index, 'name' => (string) $sheet['name'],
            'grid' => $grid, 'cells' => $cells, 'row_count' => $bounds['filled_rows'],
            'col_count' => $bounds['cols'], 'warnings' => $w];
        $index++;
    }
    if (!$out['sheets']) {
        return array_merge($out, ['error' => 'Worksheet XLSX tidak dapat dibaca.', 'warnings' => $warnings]);
    }
    $out['warnings'] = array_slice($warnings, 0, 20);
    $out['ok'] = true;

    return $out;
}

/**
 * Versi ber-tipe dari sheet_xlsx_sheet_grid(): nilai + tipe sel asli.
 * @return array<int,array<int,array{v:string,t:string}>>
 */
function sheet_xlsx_sheet_cellmap(string $xml, array $shared, array &$warnings): array
{
    $grid = [];
    if (!preg_match_all('#<(?:\w+:)?row\b([^>]*)(?:/>|>(.*?)</(?:\w+:)?row>)#is',
            $xml, $rows, PREG_SET_ORDER)) {
        return $grid;
    }
    $rowNo = 0;
    foreach ($rows as $rowMatch) {
        $rowNo++;
        if (preg_match('/\br="(\d+)"/', $rowMatch[1], $m)) { $rowNo = (int) $m[1]; }
        $inside = $rowMatch[2] ?? '';
        $cells = [];
        $autoCol = 0;
        if (preg_match_all('#<(?:\w+:)?c\b([^>]*)(?:/>|>(.*?)</(?:\w+:)?c>)#is',
                $inside, $cellMatches, PREG_SET_ORDER)) {
            foreach ($cellMatches as $cm) {
                $attrs = $cm[1];
                $body = $cm[2] ?? '';
                $autoCol++;
                $colIndex = $autoCol - 1;
                if (preg_match('/\br="([A-Z]+)\d+"/i', $attrs, $m)) {
                    $colIndex = sheet_xlsx_column_index($m[1]);
                }
                $type = preg_match('/\bt="([^"]+)"/i', $attrs, $m) ? strtolower($m[1]) : 'n';
                $value = '';
                if ($type === 'inlinestr') {
                    if (preg_match_all('#<(?:\w+:)?t\b[^>]*>(.*?)</(?:\w+:)?t>#is', $body, $parts)) {
                        foreach ($parts[1] as $part) { $value .= sheet_xml_text($part); }
                    }
                    $type = 's';
                } elseif (preg_match('#<(?:\w+:)?v\b[^>]*>(.*?)</(?:\w+:)?v>#is', $body, $m)) {
                    $raw = sheet_xml_text($m[1]);
                    if ($type === 's') {
                        $idx = (int) $raw;
                        $value = $shared[$idx] ?? '';
                        if (!isset($shared[$idx])) {
                            $warnings[] = 'Referensi shared string #' . $idx . ' tidak ditemukan (sel dibaca kosong).';
                        }
                    } elseif ($type === 'b') {
                        $value = $raw === '1' ? 'TRUE' : 'FALSE';
                    } else {
                        $value = $raw;
                    }
                }
                $cells[$colIndex] = ['v' => $value, 't' => $type];
            }
        }
        if ($cells) {
            ksort($cells);
            $grid[$rowNo] = $cells;
        }
    }

    return $grid;
}

/** Batas grid: jumlah baris terisi & kolom maksimum (1-based). */
function sheet_grid_bounds(array $grid): array
{
    $filled = 0;
    $cols = 0;
    foreach ($grid as $cells) {
        $nonEmpty = 0;
        foreach ($cells as $ci => $v) {
            if (trim((string) $v) !== '') {
                $nonEmpty++;
                $cols = max($cols, (int) $ci + 1);
            }
        }
        if ($nonEmpty > 0) { $filled++; }
    }

    return ['filled_rows' => $filled, 'cols' => $cols];
}

/** Nilai sel → teks (ID selalu teks apa adanya; tidak pernah diubah ke angka). */
function sheet_cell_text($value): string
{
    return (string) $value;
}

/** True bila teks berbentuk notasi ilmiah (mis. 5.858700133594902e+17). */
function sheet_text_is_scientific(string $value): bool
{
    return (bool) preg_match('/^-?\d+(?:[.,]\d+)?[eE][+-]?\d+$/', trim($value));
}

/**
 * True bila nilai sel ID berisiko kehilangan presisi:
 * sel bertipe angka (bukan teks) ATAU nilainya notasi ilmiah.
 */
function sheet_id_precision_risk(string $value, string $cellType = 's'): bool
{
    $value = trim($value);
    if ($value === '') { return false; }
    if (sheet_text_is_scientific($value)) { return true; }
    if (in_array($cellType, ['n', ''], true)) {
        // angka murni lebih dari 15 digit = di luar presisi aman Excel
        $digits = preg_replace('/\D+/', '', $value) ?? '';
        if (strlen($digits) > 15) { return true; }
        if (str_contains($value, '.') || stripos($value, 'e') !== false) { return true; }
    }

    return false;
}

/**
 * Heuristik: apakah grid berbentuk key-value (label di satu sel, nilai di sel
 * kanan) — bukan tabel dengan header. Dipakai untuk sheet "Laporan" &
 * "Penjelasan tentang biaya".
 */
function sheet_grid_is_keyvalue(array $grid): bool
{
    $counts = [];
    $seen = 0;
    foreach ($grid as $cells) {
        $n = 0;
        foreach ($cells as $v) { if (trim((string) $v) !== '') { $n++; } }
        if ($n === 0) { continue; }
        $counts[] = $n;
        $seen++;
        if ($seen >= 25) { break; }
    }
    if (!$counts) { return false; }
    $max = max($counts);
    // Tabel data punya header dengan banyak kolom; key-value sempit (≤6 sel/baris).
    if ($max > 6) { return false; }
    $pairs = count(array_filter($counts, static fn(int $c): bool => $c >= 2));
    $single = count(array_filter($counts, static fn(int $c): bool => $c === 1));

    return $pairs > 0 && $single <= max(2, (int) floor($pairs / 2));
}

/**
 * Grid key-value → daftar pasangan label → nilai.
 * Aturan: dua sel terisi terakhir pada satu baris = (label, nilai).
 * Baris dengan satu sel = judul/section (dikumpulkan di 'sections').
 *
 * @return array{pairs:array<string,string>,rows:array<int,array{row_no:int,label:string,value:string}>,
 *               sections:array<int,string>}
 */
function sheet_grid_keyvalue(array $grid): array
{
    $pairs = [];
    $rows = [];
    $sections = [];
    ksort($grid);
    foreach ($grid as $rowNo => $cells) {
        $filled = [];
        $sorted = $cells;
        ksort($sorted);
        foreach ($sorted as $ci => $v) {
            $t = trim((string) $v);
            if ($t !== '') { $filled[] = ['col' => (int) $ci, 'text' => $t]; }
        }
        if (!$filled) { continue; }
        if (count($filled) === 1) {
            $sections[] = $filled[0]['text'];
            continue;
        }
        $valueCell = array_pop($filled);
        $labelCell = array_pop($filled);
        $value = (string) $valueCell['text'];
        $label = trim((string) $labelCell['text']);
        if ($label === '') { continue; }
        $pairs[$label] = $value;
        $rows[] = ['row_no' => (int) $rowNo, 'label' => $label, 'value' => $value,
            'label_col' => (int) $labelCell['col'], 'value_col' => (int) $valueCell['col']];
    }

    return ['pairs' => $pairs, 'rows' => $rows, 'sections' => $sections];
}

/**
 * Grid → tabel (header + baris) dengan nilai TEKS apa adanya.
 * Baris header dideteksi otomatis bila $headerRow null.
 *
 * @return array{header_row:int,headers:array<int,string>,header_index:array<string,int>,
 *               rows:array<int,array{row_no:int,values:array<int,string>,assoc:array<string,string>}>}
 *               atau ['header_row'=>0,'headers'=>[],'rows'=>[]] bila tidak ada header.
 */
function sheet_grid_table(array $grid, ?int $headerRow = null): array
{
    if ($headerRow === null) {
        $headerRow = sheet_detect_header_row($grid);
    }
    if ($headerRow === null || !isset($grid[$headerRow])) {
        return ['header_row' => 0, 'headers' => [], 'header_index' => [], 'rows' => []];
    }
    $width = 0;
    foreach ($grid[$headerRow] as $ci => $v) { $width = max($width, (int) $ci + 1); }
    $headers = [];
    $used = [];
    for ($i = 0; $i < $width; $i++) {
        $name = sheet_normalize_text((string) ($grid[$headerRow][$i] ?? ''));
        if ($name === '') { $name = 'kolom_' . ($i + 1); }
        $name = mb_substr($name, 0, 120);
        $base = $name; $n = 2;
        while (isset($used[$name])) { $name = $base . ' (' . $n . ')'; $n++; }
        $used[$name] = true;
        $headers[$i] = $name;
    }
    $index = array_flip($headers);

    $rows = [];
    foreach ($grid as $rowNo => $cells) {
        if ((int) $rowNo <= $headerRow) { continue; }
        $values = [];
        $any = false;
        for ($i = 0; $i < $width; $i++) {
            $v = sheet_normalize_text((string) ($cells[$i] ?? ''));
            $values[$i] = $v;
            if ($v !== '') { $any = true; }
        }
        if (!$any) { continue; }
        $assoc = [];
        foreach ($headers as $i => $name) { $assoc[$name] = $values[$i] ?? ''; }
        $rows[] = ['row_no' => (int) $rowNo, 'values' => $values, 'assoc' => $assoc];
    }

    return ['header_row' => (int) $headerRow, 'headers' => $headers,
        'header_index' => $index, 'rows' => $rows];
}

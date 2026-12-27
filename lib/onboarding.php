<?php
/**
 * MOONCALLS NEXT — PERSIAPAN OPERASIONAL (checklist onboarding).
 *
 * TIDAK ADA tabel/kolom baru dan TIDAK ADA input ganda: seluruh langkah
 * DITURUNKAN dari data yang sudah ada (users, companies, finance_accounts,
 * finance_capital, product_series, products, skus, production_batches,
 * stock_ledger, hpp_entries). Halaman/panel hanya menampilkan status + tautan
 * ke halaman yang sudah ada, jadi tidak ada alur penyimpanan kedua.
 *
 * Dipakai dashboard (panel otomatis hilang bila semua langkah wajib selesai)
 * dan tab "Persiapan" di Data & Pengaturan → Perusahaan.
 */
declare(strict_types=1);

/**
 * Daftar langkah persiapan operasional.
 *
 * @return array<int,array{key:string,label:string,hint:string,route:string,route_label:string,
 *                         required:bool,done:bool,detail:string}>
 */
function onboarding_steps(): array
{
    $company = default_company();
    $companyFilled = $company !== null
        && trim((string) ($company['name'] ?? '')) !== ''
        && (trim((string) ($company['email'] ?? '')) !== ''
            || trim((string) ($company['phone'] ?? '')) !== ''
            || trim((string) ($company['address'] ?? '')) !== '');

    $activeAccounts = (int) db_value("SELECT COUNT(*) FROM finance_accounts WHERE status = 'ACTIVE'");
    $openingTotal = (int) db_value("SELECT COALESCE(SUM(opening_balance_minor), 0) FROM finance_accounts");
    $capitalDocs = (int) db_value(
        "SELECT COUNT(*) FROM finance_capital WHERE kind = 'CAPITAL' AND status = 'POSTED'");
    $loanDocs = (int) db_value("SELECT COUNT(*) FROM finance_loans WHERE status = 'POSTED'");
    $seriesCount = (int) db_value('SELECT COUNT(*) FROM product_series');
    $productCount = (int) db_value('SELECT COUNT(*) FROM products');
    $skuCount = (int) db_value("SELECT COUNT(*) FROM skus WHERE status = 'ACTIVE'");
    $batches = (int) db_value("SELECT COUNT(*) FROM production_batches WHERE status = 'COMPLETED'");
    $ledgerRows = (int) db_value('SELECT COUNT(*) FROM stock_ledger');
    $hppEntries = (int) db_value('SELECT COUNT(*) FROM hpp_entries');
    $skusWithoutHpp = count(hpp_skus_without_value());
    $staff = (int) db_value("SELECT COUNT(*) FROM users WHERE status = 'ACTIVE'");
    $orders = (int) db_value('SELECT COUNT(*) FROM sales_orders');
    $offlineCats = (int) db_value("SELECT COUNT(*) FROM offline_categories WHERE status = 'ACTIVE'");
    $categories = (int) db_value("SELECT COUNT(*) FROM finance_categories WHERE status = 'ACTIVE'");

    return [
        [
            'key' => 'owner', 'label' => 'Akun OWNER dibuat', 'required' => true,
            'done' => $staff >= 1,
            'detail' => $staff . ' pengguna aktif',
            'hint' => 'Akun pertama dibuat lewat halaman setup aplikasi.',
            'route' => 'settings.users', 'route_label' => 'Lihat pengguna',
        ],
        [
            'key' => 'company', 'label' => 'Profil perusahaan diisi', 'required' => true,
            'done' => $companyFilled,
            'detail' => $companyFilled ? (string) $company['name'] : 'belum diisi',
            'hint' => 'Nama usaha, kontak, dan alamat dipakai di tampilan aplikasi.',
            'route' => 'settings.company', 'route_label' => 'Isi profil',
        ],
        [
            'key' => 'accounts', 'label' => 'Akun Kas & Bank disiapkan', 'required' => true,
            'done' => $activeAccounts >= 1,
            'detail' => $activeAccounts . ' akun aktif',
            'hint' => 'Minimal satu akun (Kas atau Bank). Bisa tambah rekening lain.',
            'route' => 'finance.cash', 'route_label' => 'Atur akun',
        ],
        [
            'key' => 'opening', 'label' => 'Saldo awal Kas & Bank diisi', 'required' => true,
            'done' => $openingTotal > 0,
            'detail' => $openingTotal > 0 ? fmt_minor($openingTotal) : 'masih Rp 0',
            'hint' => 'Isi sesuai saldo nyata saat mulai memakai aplikasi. '
                . 'Saldo awal hanya bisa diubah sebelum akun punya transaksi.',
            'route' => 'finance.cash', 'route_label' => 'Isi saldo awal',
        ],
        [
            'key' => 'capital', 'label' => 'Modal awal pemilik dicatat', 'required' => true,
            'done' => $capitalDocs >= 1,
            'detail' => $capitalDocs . ' dokumen modal',
            'hint' => 'Modal pemilik menambah kas tetapi BUKAN pendapatan usaha.',
            'route' => 'finance.funds', 'route_label' => 'Catat modal',
        ],
        [
            'key' => 'loans', 'label' => 'Pinjaman (bila ada)', 'required' => false,
            'done' => $loanDocs >= 1,
            'detail' => $loanDocs > 0 ? $loanDocs . ' pinjaman' : 'tidak ada / dilewati',
            'hint' => 'Hanya bila usaha masih punya pinjaman berjalan.',
            'route' => 'finance.funds', 'route_label' => 'Catat pinjaman',
        ],
        [
            'key' => 'series', 'label' => 'Series dibuat', 'required' => true,
            'done' => $seriesCount >= 1,
            'detail' => $seriesCount . ' series',
            'hint' => 'Series adalah kelompok produk (mis. seri kaos, seri celana).',
            'route' => 'product.series', 'route_label' => 'Buat series',
        ],
        [
            'key' => 'products', 'label' => 'Produk dibuat', 'required' => true,
            'done' => $productCount >= 1,
            'detail' => $productCount . ' produk',
            'hint' => 'Satu produk bisa punya banyak varian (warna/ukuran).',
            'route' => 'product.products', 'route_label' => 'Buat produk',
        ],
        [
            'key' => 'skus', 'label' => 'Varian & SKU tersedia', 'required' => true,
            'done' => $skuCount >= 1,
            'detail' => $skuCount . ' SKU aktif',
            'hint' => 'Satu varian = satu SKU; kode SKU dibuat otomatis.',
            'route' => 'product.products', 'route_label' => 'Tambah varian',
        ],
        [
            'key' => 'stock', 'label' => 'Stok awal masuk', 'required' => true,
            'done' => $ledgerRows > 0,
            'detail' => $ledgerRows > 0
                ? $batches . ' batch selesai · ' . $ledgerRows . ' baris ledger'
                : 'belum ada stok',
            'hint' => 'Stok masuk lewat Produksi (penerimaan barang bagus) atau '
                . 'Penyesuaian Stok dengan alasan. Stok tidak bisa diedit di master.',
            'route' => 'production.batches', 'route_label' => 'Mulai produksi',
        ],
        [
            'key' => 'hpp', 'label' => 'HPP referensi diisi', 'required' => true,
            'done' => $hppEntries >= 1 && $skusWithoutHpp === 0,
            'detail' => $hppEntries === 0 ? 'belum ada HPP'
                : ($skusWithoutHpp > 0 ? $skusWithoutHpp . ' SKU belum punya HPP'
                    : $hppEntries . ' entri · semua SKU tercakup'),
            'hint' => 'Tanpa HPP, laba kotor di laporan berstatus BELUM FINAL '
                . '(angka tidak dikarang).',
            'route' => 'production.hpp', 'route_label' => 'Isi HPP',
        ],
        [
            'key' => 'categories', 'label' => 'Kategori keuangan ditinjau', 'required' => false,
            'done' => $categories > 0,
            'detail' => $categories . ' kategori aktif',
            'hint' => 'Kategori bawaan sudah disiapkan; nonaktifkan yang tidak dipakai.',
            'route' => 'finance.expense&tab=kategori', 'route_label' => 'Tinjau kategori',
        ],
        [
            'key' => 'offline', 'label' => 'Kategori penjualan offline', 'required' => false,
            'done' => $offlineCats > 0,
            'detail' => $offlineCats . ' kategori aktif',
            'hint' => 'HomeStore/Reseller/Owner/Endorse/Giveaway sudah ada; '
                . 'bisa tambah sendiri.',
            'route' => 'sales.offline&tab=kategori', 'route_label' => 'Tinjau kategori',
        ],
        [
            'key' => 'first_sale', 'label' => 'Transaksi pertama (uji)', 'required' => false,
            'done' => $orders >= 1,
            'detail' => $orders > 0 ? $orders . ' pesanan tercatat' : 'belum ada pesanan',
            'hint' => 'Setelah data awal siap, catat satu pesanan untuk memastikan '
                . 'alur penjualan → pengiriman → pembayaran berjalan.',
            'route' => 'sales.offline', 'route_label' => 'Buat pesanan',
        ],
    ];
}

/** Ringkasan progres: langkah wajib selesai / total. */
function onboarding_progress(?array $steps = null): array
{
    $steps = $steps ?? onboarding_steps();
    $required = 0;
    $requiredDone = 0;
    $optionalDone = 0;
    $optional = 0;
    foreach ($steps as $step) {
        if (!empty($step['required'])) {
            $required++;
            if ($step['done']) {
                $requiredDone++;
            }
        } else {
            $optional++;
            if ($step['done']) {
                $optionalDone++;
            }
        }
    }

    return [
        'steps' => $steps,
        'required' => $required,
        'required_done' => $requiredDone,
        'optional' => $optional,
        'optional_done' => $optionalDone,
        'percent' => $required > 0 ? (int) round($requiredDone / $required * 100) : 100,
        'complete' => $requiredDone === $required,
        'next' => (static function (array $steps): ?array {
            foreach ($steps as $step) {
                if (!empty($step['required']) && !$step['done']) {
                    return $step;
                }
            }

            return null;
        })($steps),
    ];
}

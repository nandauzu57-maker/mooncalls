<?php
/**
 * Registry pusat MOONCALLS NEXT: modul, action permission, role, navigasi.
 *
 * Satu modul = satu route = sekumpulan permission (VIEW/CREATE/EDIT/DELETE/APPROVE).
 * Sidebar, seeder permission, dan pemeriksaan akses membaca file ini — tidak ada
 * daftar yang terduplikasi.
 *
 * CATATAN S1: seluruh modul sudah terdaftar agar navigasi 8 bagian lengkap, tetapi
 * hanya sebagian yang sudah dibangun. Modul yang belum dibangun menampilkan
 * halaman "belum aktif" (tanpa data palsu).
 */
declare(strict_types=1);

/** Action permission dasar. */
function app_actions(): array
{
    return [
        'VIEW'    => 'Melihat',
        'CREATE'  => 'Menambah',
        'EDIT'    => 'Mengubah',
        'DELETE'  => 'Menghapus',
        'APPROVE' => 'Menyetujui',
    ];
}

/** Status user. */
function user_statuses(): array
{
    return [
        'ACTIVE'    => ['label' => 'Aktif',              'tone' => 'ok'],
        'PENDING'   => ['label' => 'Menunggu aktivasi',  'tone' => 'warn'],
        'SUSPENDED' => ['label' => 'Ditangguhkan',       'tone' => 'danger'],
        'INACTIVE'  => ['label' => 'Nonaktif',           'tone' => 'muted'],
    ];
}

/** Action yang otomatis dimiliki setiap user pada modul personal. */
function personal_module_actions(): array
{
    return ['VIEW', 'EDIT'];
}

function module_is_personal(string $code): bool
{
    foreach (app_modules() as $module) {
        if ($module['code'] === $code) {
            return !empty($module['personal']);
        }
    }

    return false;
}

/**
 * Modul aplikasi.
 *  code   : route (?r=code) + prefix permission
 *  label  : nama tampil
 *  group  : grup navigasi
 *  stage  : tahap pembangunan (S1 = sudah ada di fondasi; S2+ = belum)
 *  ready  : true = halaman benar-benar sudah dibangun (bukan placeholder)
 */
function app_modules(): array
{
    return [
        // ---- Fondasi (S1) ------------------------------------------------
        ['code' => 'dashboard',         'label' => 'Dashboard',        'group' => 'Dashboard',            'stage' => 'S1', 'ready' => true],
        ['code' => 'settings.account',  'label' => 'Akun Saya',        'group' => 'Profil Akun',          'stage' => 'S1', 'personal' => true, 'ready' => true],
        ['code' => 'settings.company',  'label' => 'Perusahaan',       'group' => 'Data & Pengaturan',    'stage' => 'S1', 'ready' => true],
        ['code' => 'settings.users',    'label' => 'Pengguna',         'group' => 'Data & Pengaturan',    'stage' => 'S1', 'ready' => true],
        ['code' => 'settings.roles',    'label' => 'Role & Hak Akses', 'group' => 'Data & Pengaturan',    'stage' => 'S1', 'ready' => true],
        ['code' => 'settings.audit',    'label' => 'Log Aktivitas',    'group' => 'Data & Pengaturan',    'stage' => 'S1', 'ready' => true],
        ['code' => 'settings.trash',    'label' => 'Sampah Data',      'group' => 'Data & Pengaturan',    'stage' => 'R1', 'ready' => true],
        ['code' => 'settings.integrations', 'label' => 'Integrasi API', 'group' => 'Data & Pengaturan', 'stage' => 'v20', 'ready' => true],

        // ---- Produk & Inventory (S2–S6) ---------------------------------
        ['code' => 'product.series',      'label' => 'Series',          'group' => 'Produk & Inventory', 'stage' => 'S2', 'ready' => true],
        ['code' => 'product.products',    'label' => 'Produk',          'group' => 'Produk & Inventory', 'stage' => 'S2', 'ready' => true],
        ['code' => 'production.batches',  'label' => 'Produksi',        'group' => 'Produk & Inventory', 'stage' => 'S3', 'ready' => true],
        ['code' => 'production.hpp',      'label' => 'HPP',             'group' => 'Produk & Inventory', 'stage' => 'S6', 'ready' => true],
        ['code' => 'inventory.stock',     'label' => 'Stok',            'group' => 'Produk & Inventory', 'stage' => 'S4', 'ready' => true],

        // ---- Penjualan & Marketplace (S7, S8, S11) ----------------------
        ['code' => 'sales.offline',       'label' => 'Penjualan Offline', 'group' => 'Penjualan & Marketplace', 'stage' => 'S7', 'ready' => true],
        ['code' => 'sales.shopee',        'label' => 'Shopee',            'group' => 'Penjualan & Marketplace', 'stage' => 'S11', 'ready' => true],
        ['code' => 'sales.tiktok',        'label' => 'TikTok',            'group' => 'Penjualan & Marketplace', 'stage' => 'S11', 'ready' => true],
        ['code' => 'sales.fulfillment',   'label' => 'Pengiriman',        'group' => 'Penjualan & Marketplace', 'stage' => 'S7', 'ready' => true],
        ['code' => 'sales.returns',       'label' => 'Retur & Refund',    'group' => 'Penjualan & Marketplace', 'stage' => 'S8', 'ready' => true],
        ['code' => 'sales.recap',         'label' => 'Rekap Penjualan',   'group' => 'Penjualan & Marketplace', 'stage' => 'S12', 'ready' => true],

        // ---- Keuangan (S9, S10) ----------------------------------------
        ['code' => 'finance.overview', 'label' => 'Ringkasan',                  'group' => 'Keuangan', 'stage' => 'S9', 'ready' => true],
        ['code' => 'finance.funds',    'label' => 'Modal, Pinjaman & Penarikan', 'group' => 'Keuangan', 'stage' => 'S9', 'ready' => true],
        ['code' => 'finance.income',   'label' => 'Pemasukan',                   'group' => 'Keuangan', 'stage' => 'S9', 'ready' => true],
        ['code' => 'finance.expense',  'label' => 'Pengeluaran',                 'group' => 'Keuangan', 'stage' => 'S10', 'ready' => true],
        ['code' => 'finance.cash',     'label' => 'Kas & Bank',                  'group' => 'Keuangan', 'stage' => 'S9', 'ready' => true],

        // ---- Laporan (S12) ---------------------------------------------
        ['code' => 'reports.sales',       'label' => 'Penjualan',   'group' => 'Laporan', 'stage' => 'S12', 'ready' => true],
        ['code' => 'reports.stock',       'label' => 'Stok',        'group' => 'Laporan', 'stage' => 'S12', 'ready' => true],
        ['code' => 'reports.production',  'label' => 'Produksi',    'group' => 'Laporan', 'stage' => 'S12', 'ready' => true],
        ['code' => 'reports.finance',     'label' => 'Keuangan',    'group' => 'Laporan', 'stage' => 'S12', 'ready' => true],
        ['code' => 'reports.marketplace', 'label' => 'Marketplace', 'group' => 'Laporan', 'stage' => 'S12', 'ready' => true],
        ['code' => 'reports.ads',         'label' => 'Advertising', 'group' => 'Laporan', 'stage' => 'S12', 'ready' => true],
    ];
}

/**
 * Navigasi final 8 bagian.
 *
 * Bagian "Segera Hadir" hanya daftar (tanpa route, tanpa tabel) sesuai dokumen v2.4.
 */
function app_nav(): array
{
    return [
        ['key' => 'dashboard', 'label' => 'Dashboard', 'icon' => 'grid', 'single' => true, 'route' => 'dashboard'],

        ['key' => 'products', 'label' => 'Produk & Inventory', 'icon' => 'box', 'items' => [
            ['route' => 'product.series',     'label' => 'Series'],
            ['route' => 'product.products',   'label' => 'Produk'],
            ['route' => 'production.batches', 'label' => 'Produksi'],
            ['route' => 'production.hpp',     'label' => 'HPP'],
            ['route' => 'inventory.stock',    'label' => 'Stok'],
        ]],

        ['key' => 'sales', 'label' => 'Penjualan & Marketplace', 'icon' => 'cart', 'items' => [
            ['route' => 'sales.offline',     'label' => 'Penjualan Offline'],
            ['route' => 'sales.shopee',      'label' => 'Shopee'],
            ['route' => 'sales.tiktok',      'label' => 'TikTok'],
            ['route' => 'sales.fulfillment', 'label' => 'Pengiriman'],
            ['route' => 'sales.returns',     'label' => 'Retur & Refund'],
            ['route' => 'sales.recap',       'label' => 'Rekap Penjualan'],
        ]],

        ['key' => 'finance', 'label' => 'Keuangan', 'icon' => 'wallet', 'items' => [
            ['route' => 'finance.overview', 'label' => 'Ringkasan'],
            ['route' => 'finance.funds',    'label' => 'Modal, Pinjaman & Penarikan'],
            ['route' => 'finance.income',   'label' => 'Pemasukan'],
            ['route' => 'finance.expense',  'label' => 'Pengeluaran'],
            ['route' => 'finance.cash',     'label' => 'Kas & Bank'],
        ]],

        ['key' => 'reports', 'label' => 'Laporan', 'icon' => 'chart', 'items' => [
            ['route' => 'reports.sales',       'label' => 'Penjualan'],
            ['route' => 'reports.stock',       'label' => 'Stok'],
            ['route' => 'reports.production',  'label' => 'Produksi'],
            ['route' => 'reports.finance',     'label' => 'Keuangan'],
            ['route' => 'reports.marketplace', 'label' => 'Marketplace'],
            ['route' => 'reports.ads',         'label' => 'Advertising'],
        ]],

        ['key' => 'settings', 'label' => 'Data & Pengaturan', 'icon' => 'gear', 'items' => [
            ['route' => 'settings.company', 'label' => 'Perusahaan'],
            ['route' => 'settings.users',   'label' => 'Pengguna'],
            ['route' => 'settings.roles',   'label' => 'Role & Hak Akses'],
            ['route' => 'settings.audit',   'label' => 'Log Aktivitas'],
            ['route' => 'settings.trash',   'label' => 'Sampah Data'],
            ['route' => 'settings.integrations', 'label' => 'Integrasi API'],
        ]],

        // Hanya daftar — tidak ada route, tabel, atau logika.
        ['key' => 'soon', 'label' => 'Segera Hadir', 'icon' => 'clock', 'items' => [
            ['label' => 'Data Karyawan'],
            ['label' => 'Kehadiran'],
            ['label' => 'Gaji'],
        ]],

        ['key' => 'account', 'label' => 'Profil Akun', 'icon' => 'user', 'items' => [
            ['route' => 'settings.account', 'label' => 'Akun Saya'],
        ]],
    ];
}

/**
 * Role awal + default grant permission.
 * Level menentukan siapa boleh mengelola siapa (hanya level lebih rendah).
 */
function app_roles(): array
{
    return [
        'OWNER' => [
            'name' => 'Owner', 'level' => 100,
            'description' => 'Akses penuh seluruh sistem, termasuk konfigurasi dan log aktivitas.',
            'grants' => [['modules' => ['*'], 'actions' => ['*']]],
        ],
        'ADMIN' => [
            'name' => 'Admin', 'level' => 90,
            'description' => 'Operasional harian. Tanpa wewenang modal/penarikan pemilik.',
            'grants' => [
                ['modules' => ['dashboard', 'product.*', 'production.*', 'inventory.*',
                               'sales.*', 'reports.*', 'settings.company', 'settings.users'],
                 'actions' => ['VIEW', 'CREATE', 'EDIT', 'APPROVE', 'DELETE']],
                ['modules' => ['finance.overview', 'finance.income', 'finance.expense',
                               'finance.cash'], 'actions' => ['VIEW', 'CREATE', 'EDIT']],
                ['modules' => ['settings.roles', 'settings.audit'], 'actions' => ['VIEW']],
                // Sampah Data: boleh melihat & memulihkan; hapus permanen = OWNER.
                ['modules' => ['settings.trash'], 'actions' => ['VIEW', 'EDIT']],
            ],
        ],
        'FINANCE' => [
            'name' => 'Finance', 'level' => 80,
            'description' => 'Keuangan: pemasukan, pengeluaran, kas & bank, modal dan pinjaman.',
            'grants' => [
                ['modules' => ['finance.*'], 'actions' => ['*']],
                ['modules' => ['dashboard', 'reports.finance', 'reports.sales', 'sales.offline',
                               'settings.company'], 'actions' => ['VIEW']],
            ],
        ],
        'SALES' => [
            'name' => 'Sales', 'level' => 70,
            'description' => 'Pesanan, pengiriman, retur & refund. Tidak melihat HPP.',
            'grants' => [
                ['modules' => ['sales.*'], 'actions' => ['*']],
                ['modules' => ['dashboard', 'inventory.stock', 'product.products',
                               'reports.sales'], 'actions' => ['VIEW']],
            ],
        ],
        'WAREHOUSE' => [
            'name' => 'Warehouse', 'level' => 70,
            'description' => 'Stok, penerimaan produksi, dan transfer HomeStore. Tidak melihat HPP.',
            'grants' => [
                ['modules' => ['inventory.*'], 'actions' => ['*']],
                ['modules' => ['dashboard', 'product.products', 'product.series',
                               'production.batches', 'reports.stock', 'sales.fulfillment'], 'actions' => ['VIEW']],
                ['modules' => ['production.batches'], 'actions' => ['CREATE', 'EDIT']],
            ],
        ],
        'PRODUCTION' => [
            'name' => 'Production', 'level' => 70,
            'description' => 'Produksi dan HPP.',
            'grants' => [
                ['modules' => ['production.*'], 'actions' => ['*']],
                ['modules' => ['dashboard', 'inventory.stock', 'product.products',
                               'product.series', 'reports.production'], 'actions' => ['VIEW']],
            ],
        ],
        'MARKETING' => [
            'name' => 'Marketing', 'level' => 70,
            'description' => 'Advertising: import laporan performa dan biaya.',
            'grants' => [
                ['modules' => ['reports.ads'], 'actions' => ['VIEW', 'CREATE', 'EDIT']],
                ['modules' => ['dashboard', 'reports.sales'], 'actions' => ['VIEW']],
            ],
        ],
        'VIEWER' => [
            'name' => 'Viewer', 'level' => 30,
            'description' => 'Hanya membaca dashboard dan laporan.',
            'grants' => [
                ['modules' => ['dashboard', 'reports.*'], 'actions' => ['VIEW']],
            ],
        ],
    ];
}

/** True bila kode modul cocok dengan salah satu pola grant. */
function module_matches(array $patterns, string $code): bool
{
    foreach ($patterns as $pattern) {
        if ($pattern === '*') {
            return true;
        }
        if (str_ends_with($pattern, '.*')) {
            if (str_starts_with($code, substr($pattern, 0, -1))) {
                return true;
            }
        } elseif ($pattern === $code) {
            return true;
        }
    }

    return false;
}

/** Definisi modul berdasarkan route (null bila tidak terdaftar). */
function module_definition(string $route): ?array
{
    foreach (app_modules() as $module) {
        if ($module['code'] === $route) {
            return $module;
        }
    }

    return null;
}

function route_exists(string $route): bool
{
    return module_definition($route) !== null;
}

/** True bila halaman modul sudah benar-benar dibangun (bukan halaman "belum aktif"). */
function module_is_ready(string $route): bool
{
    $module = module_definition($route);

    return $module !== null && !empty($module['ready']);
}

/** Label taupe badge untuk status user. */
function status_badge(?string $status): string
{
    $map = user_statuses();
    $meta = $map[(string) $status] ?? ['label' => (string) $status, 'tone' => 'muted'];

    return badge($meta['label'], $meta['tone']);
}

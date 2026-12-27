<?php
/**
 * Skema database MOONCALLS NEXT.
 *
 * v1 (S1) — tabel PLATFORM: meta, companies, users, roles, permissions,
 *           role_permissions, user_roles, audit_logs, login_attempts.
 * v2 (S2) — tabel MASTER PRODUK: product_series, products, product_variants, skus.
 *           Relasi: Series → Produk → Varian → SKU · 1 varian = 1 SKU.
 * v3 (S3) — tabel PRODUKSI: production_batches, production_batch_targets,
 *           production_receipts, production_receipt_items.
 *           Satu batch = satu produk, banyak SKU · penerimaan bertahap
 *           (bagus / cacat / ditolak) · batch terkunci saat selesai.
 *           Produksi TIDAK menulis stok maupun transaksi keuangan.
 * v4 (S4) — tabel STOK: stock_ledger (ledger IMMUTABLE, satu-satunya sumber saldo),
 *           stock_adjustments (koreksi dengan alasan). Saldo = ΣIN − ΣOUT per
 *           (SKU, batch, lokasi) — tidak ada angka stok tersimpan/editable.
 *           Stok masuk hanya dari penerimaan produksi GOOD.
 * v5 (S5) — tabel TRANSFER HOMESTORE: stock_transfers (dokumen) +
 *           stock_transfer_items (baris per SKU). Pemindahan WAREHOUSE → HOMESTORE
 *           memakai FIFO batch yang sudah ada; rincian batch tetap di stock_ledger
 *           (source_type = 'TRANSFER'). Total stok perusahaan TIDAK berubah.
 * v6 (S6) — tabel HPP MANUAL (referensi): hpp_entries — APPEND-ONLY.
 *           Satu baris = satu nilai HPP per unit pada tanggal berlaku tertentu,
 *           bercakupan PRODUK (boleh per SKU) atau BATCH produksi.
 *           HPP adalah ANGKA REFERENSI: tidak menulis stok, tidak membuat
 *           transaksi keuangan, dan tidak menghitung bahan/BOM.
 * v7 (S7) — PENJUALAN OFFLINE: offline_categories, sales_orders, sales_order_items,
 *           sales_order_item_batches (snapshot FIFO + HPP per batch), payments
 *           (doc_type SALE; dokumen pembayaran bersama untuk SEMUA jenis dokumen).
 *           Stok keluar HANYA saat status SHIPPED, memakai FIFO per lokasi sumber
 *           kategori. Marketplace (S11) memakai tabel sales_orders yang SAMA.
 * v8 (S8) — RETUR & REFUND: sales_returns (+items, +inspections) untuk pergerakan
 *           BARANG dan sales_refunds untuk pergerakan UANG — dua dokumen terpisah.
 *           Hanya inspeksi GOOD yang menulis stok masuk (CUSTOMER_RETURN) dan
 *           membalik HPP memakai snapshot HPP penjualan asli per batch.
 *           Refund COMPLETED mengurangi pendapatan; PENDING belum.
 *
 * v9 (S9) — KEUANGAN INTI: finance_accounts (Kas & Bank), finance_transactions
 *           (engine uang, minor unit, dedupe, transfer 2 kaki), finance_capital
 *           (modal/penarikan pemilik), finance_owner_targets, finance_loans +
 *           finance_loan_payments, finance_adjustments (penyesuaian beralasan).
 *           Menghubungkan `payments` (S7) → penerimaan kas dan refund COMPLETED (S8)
 *           → pengeluaran kas lewat `finance_tx_id` (tepat satu transaksi per dokumen).
 *           `finance_transactions.category_id` disiapkan (nullable) untuk S10.
 *
 * Tabel modul berikutnya (pengeluaran, marketplace, laporan)
 * dibangun pada tahap S10+ melalui migrasi v10, v11, … — bukan sekarang.
 *
 * Semua statement idempoten (IF NOT EXISTS / ON CONFLICT) agar migrasi ulang aman.
 */
declare(strict_types=1);

function schema_statements(): array
{
    $statements = [
        "CREATE TABLE IF NOT EXISTS meta (
            key   TEXT PRIMARY KEY,
            value TEXT
        )",

        "CREATE TABLE IF NOT EXISTS companies (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            name        TEXT NOT NULL,
            code        TEXT NOT NULL UNIQUE,
            legal_name  TEXT,
            email       TEXT,
            phone       TEXT,
            address     TEXT,
            city        TEXT,
            country     TEXT NOT NULL DEFAULT 'Indonesia',
            currency    TEXT NOT NULL DEFAULT 'IDR',
            status      TEXT NOT NULL DEFAULT 'ACTIVE',
            created_at  TEXT NOT NULL,
            updated_at  TEXT NOT NULL,
            CHECK (status IN ('ACTIVE', 'INACTIVE'))
        )",

        "CREATE TABLE IF NOT EXISTS users (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            company_id    INTEGER REFERENCES companies(id),
            name          TEXT NOT NULL,
            email         TEXT NOT NULL UNIQUE COLLATE NOCASE,
            password_hash TEXT NOT NULL,
            status        TEXT NOT NULL DEFAULT 'PENDING',
            last_login_at TEXT,
            last_login_ip TEXT,
            created_at    TEXT NOT NULL,
            updated_at    TEXT NOT NULL,
            CHECK (status IN ('ACTIVE', 'PENDING', 'SUSPENDED', 'INACTIVE'))
        )",

        "CREATE TABLE IF NOT EXISTS roles (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            code        TEXT NOT NULL UNIQUE,
            name        TEXT NOT NULL,
            description TEXT,
            level       INTEGER NOT NULL DEFAULT 0,
            is_system   INTEGER NOT NULL DEFAULT 1,
            created_at  TEXT NOT NULL,
            updated_at  TEXT NOT NULL
        )",

        "CREATE TABLE IF NOT EXISTS permissions (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            code       TEXT NOT NULL UNIQUE,
            module     TEXT NOT NULL,
            action     TEXT NOT NULL,
            name       TEXT NOT NULL,
            created_at TEXT NOT NULL
        )",

        "CREATE TABLE IF NOT EXISTS role_permissions (
            role_id       INTEGER NOT NULL REFERENCES roles(id) ON DELETE CASCADE,
            permission_id INTEGER NOT NULL REFERENCES permissions(id) ON DELETE CASCADE,
            created_at    TEXT NOT NULL,
            PRIMARY KEY (role_id, permission_id)
        )",

        "CREATE TABLE IF NOT EXISTS user_roles (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id     INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            role_id     INTEGER NOT NULL REFERENCES roles(id) ON DELETE CASCADE,
            company_id  INTEGER REFERENCES companies(id),
            assigned_by INTEGER REFERENCES users(id),
            created_at  TEXT NOT NULL,
            UNIQUE (user_id, role_id)
        )",

        "CREATE TABLE IF NOT EXISTS audit_logs (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            company_id  INTEGER REFERENCES companies(id),
            user_id     INTEGER REFERENCES users(id) ON DELETE SET NULL,
            user_name   TEXT,
            action      TEXT NOT NULL,
            module      TEXT NOT NULL,
            record_id   TEXT,
            description TEXT,
            ip_address  TEXT,
            user_agent  TEXT,
            created_at  TEXT NOT NULL
        )",

        "CREATE TABLE IF NOT EXISTS login_attempts (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            email      TEXT NOT NULL,
            ip_address TEXT,
            created_at TEXT NOT NULL
        )",

        // --- Index -------------------------------------------------------
        "CREATE INDEX IF NOT EXISTS idx_users_status        ON users(status)",
        "CREATE INDEX IF NOT EXISTS idx_user_roles_user      ON user_roles(user_id)",
        "CREATE INDEX IF NOT EXISTS idx_user_roles_role      ON user_roles(role_id)",
        "CREATE INDEX IF NOT EXISTS idx_perm_module          ON permissions(module)",
        "CREATE INDEX IF NOT EXISTS idx_roleperm_role        ON role_permissions(role_id)",
        "CREATE INDEX IF NOT EXISTS idx_audit_created        ON audit_logs(created_at DESC)",
        "CREATE INDEX IF NOT EXISTS idx_audit_user           ON audit_logs(user_id)",
        "CREATE INDEX IF NOT EXISTS idx_audit_action         ON audit_logs(action)",
        "CREATE INDEX IF NOT EXISTS idx_login_email_time     ON login_attempts(email, created_at)",
        "CREATE INDEX IF NOT EXISTS idx_login_ip_time        ON login_attempts(ip_address, created_at)",

        // --- Trigger: audit log append-only -------------------------------
        "CREATE TRIGGER IF NOT EXISTS trg_audit_logs_no_update
            BEFORE UPDATE ON audit_logs
            BEGIN
                SELECT RAISE(ABORT, 'audit_logs bersifat append-only');
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_audit_logs_no_delete
            BEFORE DELETE ON audit_logs
            BEGIN
                SELECT RAISE(ABORT, 'audit_logs bersifat append-only');
            END",

        // --- Master produk (v2 / S2) --------------------------------------
        "CREATE TABLE IF NOT EXISTS product_series (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            code        TEXT NOT NULL UNIQUE,
            name        TEXT NOT NULL,
            description TEXT,
            status      TEXT NOT NULL DEFAULT 'ACTIVE',
            created_at  TEXT NOT NULL,
            updated_at  TEXT NOT NULL,
            CHECK (status IN ('ACTIVE', 'INACTIVE'))
        )",

        "CREATE TABLE IF NOT EXISTS products (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            code        TEXT NOT NULL UNIQUE,
            series_id   INTEGER NOT NULL REFERENCES product_series(id),
            name        TEXT NOT NULL,
            category    TEXT,
            description TEXT,
            photo_url   TEXT,
            status      TEXT NOT NULL DEFAULT 'ACTIVE',
            created_at  TEXT NOT NULL,
            updated_at  TEXT NOT NULL,
            CHECK (status IN ('ACTIVE', 'INACTIVE'))
        )",

        "CREATE TABLE IF NOT EXISTS product_variants (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            product_id INTEGER NOT NULL REFERENCES products(id),
            color      TEXT NOT NULL DEFAULT '',
            size       TEXT NOT NULL DEFAULT '',
            status     TEXT NOT NULL DEFAULT 'ACTIVE',
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            CHECK (status IN ('ACTIVE', 'INACTIVE')),
            UNIQUE (product_id, color, size)
        )",

        "CREATE TABLE IF NOT EXISTS skus (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            code        TEXT NOT NULL UNIQUE,
            product_id  INTEGER NOT NULL REFERENCES products(id),
            variant_id  INTEGER NOT NULL REFERENCES product_variants(id),
            price_minor INTEGER NOT NULL DEFAULT 0,
            status      TEXT NOT NULL DEFAULT 'ACTIVE',
            created_at  TEXT NOT NULL,
            updated_at  TEXT NOT NULL,
            CHECK (status IN ('ACTIVE', 'INACTIVE')),
            CHECK (price_minor >= 0)
        )",

        "CREATE INDEX IF NOT EXISTS idx_products_series    ON products(series_id)",
        "CREATE INDEX IF NOT EXISTS idx_products_status    ON products(status)",
        "CREATE INDEX IF NOT EXISTS idx_products_name      ON products(name COLLATE NOCASE)",
        "CREATE INDEX IF NOT EXISTS idx_variants_product   ON product_variants(product_id)",
        "CREATE INDEX IF NOT EXISTS idx_skus_product       ON skus(product_id)",
        "CREATE INDEX IF NOT EXISTS idx_skus_status        ON skus(status)",

        // 1 varian = 1 SKU (satu-satunya kebenaran identitas stok).
        "CREATE UNIQUE INDEX IF NOT EXISTS idx_skus_one_per_variant ON skus(variant_id)",

        // SKU wajib memakai varian milik produk yang sama (FK saja tidak bisa menyatakan ini).
        "CREATE TRIGGER IF NOT EXISTS trg_skus_variant_product_insert
            BEFORE INSERT ON skus
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'SKU harus memakai varian dari produk yang sama')
                WHERE (SELECT product_id FROM product_variants WHERE id = NEW.variant_id) IS NOT NEW.product_id;
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_skus_variant_product_update
            BEFORE UPDATE OF variant_id, product_id ON skus
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'SKU harus memakai varian dari produk yang sama')
                WHERE (SELECT product_id FROM product_variants WHERE id = NEW.variant_id) IS NOT NEW.product_id;
            END",

        // Master terpakai tidak boleh dihapus (koreksi = nonaktifkan).
        "CREATE TRIGGER IF NOT EXISTS trg_series_no_delete_used
            BEFORE DELETE ON product_series
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Series masih dipakai produk — nonaktifkan, jangan dihapus')
                WHERE EXISTS (SELECT 1 FROM products WHERE series_id = OLD.id);
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_products_no_delete_used
            BEFORE DELETE ON products
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Produk masih punya varian/SKU — nonaktifkan, jangan dihapus')
                WHERE EXISTS (SELECT 1 FROM product_variants WHERE product_id = OLD.id);
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_variants_no_delete_with_sku
            BEFORE DELETE ON product_variants
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Varian sudah punya SKU — nonaktifkan, jangan dihapus')
                WHERE EXISTS (SELECT 1 FROM skus WHERE variant_id = OLD.id);
            END",

        // --- Produksi (v3 / S3) -------------------------------------------
        "CREATE TABLE IF NOT EXISTS production_batches (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            code         TEXT NOT NULL UNIQUE,
            seq          INTEGER NOT NULL,
            product_id   INTEGER NOT NULL REFERENCES products(id),
            batch_date   TEXT NOT NULL,
            vendor_name  TEXT,
            target_qty   INTEGER NOT NULL,
            status       TEXT NOT NULL DEFAULT 'DRAFT',
            completed_at TEXT,
            note         TEXT,
            created_by   INTEGER REFERENCES users(id),
            created_at   TEXT NOT NULL,
            updated_at   TEXT NOT NULL,
            CHECK (status IN ('DRAFT', 'IN_PROGRESS', 'COMPLETED', 'CANCELLED')),
            CHECK (target_qty > 0),
            CHECK (completed_at IS NULL OR status = 'COMPLETED'),
            UNIQUE (product_id, seq)
        )",

        "CREATE TABLE IF NOT EXISTS production_batch_costs (
            id                INTEGER PRIMARY KEY AUTOINCREMENT,
            batch_id          INTEGER NOT NULL REFERENCES production_batches(id) ON DELETE CASCADE,
            material_minor    INTEGER NOT NULL DEFAULT 0,
            labor_minor       INTEGER NOT NULL DEFAULT 0,
            overhead_minor    INTEGER NOT NULL DEFAULT 0,
            shipping_minor    INTEGER NOT NULL DEFAULT 0,
            other_minor       INTEGER NOT NULL DEFAULT 0,
            note              TEXT,
            created_by        INTEGER REFERENCES users(id),
            created_at        TEXT NOT NULL,
            updated_at        TEXT NOT NULL,
            UNIQUE (batch_id),
            CHECK (material_minor >= 0 AND labor_minor >= 0 AND overhead_minor >= 0
                   AND shipping_minor >= 0 AND other_minor >= 0)
        )",

        "CREATE TABLE IF NOT EXISTS production_batch_targets (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            batch_id   INTEGER NOT NULL REFERENCES production_batches(id) ON DELETE CASCADE,
            sku_id     INTEGER NOT NULL REFERENCES skus(id),
            target_qty INTEGER NOT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            CHECK (target_qty > 0),
            UNIQUE (batch_id, sku_id)
        )",

        "CREATE TABLE IF NOT EXISTS production_receipts (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            code         TEXT NOT NULL UNIQUE,
            batch_id     INTEGER NOT NULL REFERENCES production_batches(id),
            receipt_date TEXT NOT NULL,
            note         TEXT,
            created_by   INTEGER REFERENCES users(id),
            created_at   TEXT NOT NULL
        )",

        "CREATE TABLE IF NOT EXISTS production_receipt_items (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            receipt_id    INTEGER NOT NULL REFERENCES production_receipts(id) ON DELETE CASCADE,
            sku_id        INTEGER NOT NULL REFERENCES skus(id),
            qty_good      INTEGER NOT NULL DEFAULT 0,
            qty_defective INTEGER NOT NULL DEFAULT 0,
            qty_rejected  INTEGER NOT NULL DEFAULT 0,
            note          TEXT,
            CHECK (qty_good >= 0 AND qty_defective >= 0 AND qty_rejected >= 0),
            CHECK (qty_good + qty_defective + qty_rejected > 0),
            UNIQUE (receipt_id, sku_id)
        )",

        "CREATE INDEX IF NOT EXISTS idx_prod_batch_status   ON production_batches(status)",
        "CREATE INDEX IF NOT EXISTS idx_prod_batch_product  ON production_batches(product_id)",
        "CREATE INDEX IF NOT EXISTS idx_prod_batch_date     ON production_batches(batch_date)",
        "CREATE INDEX IF NOT EXISTS idx_prod_targets_batch  ON production_batch_targets(batch_id)",
        "CREATE INDEX IF NOT EXISTS idx_prod_receipts_batch ON production_receipts(batch_id)",
        "CREATE INDEX IF NOT EXISTS idx_prod_items_receipt  ON production_receipt_items(receipt_id)",
        "CREATE INDEX IF NOT EXISTS idx_prod_items_sku      ON production_receipt_items(sku_id)",

        // Target hanya boleh diubah selama batch DRAFT.
        "CREATE TRIGGER IF NOT EXISTS trg_prod_targets_no_insert_locked
            BEFORE INSERT ON production_batch_targets
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Target batch hanya bisa diisi saat batch DRAFT')
                WHERE (SELECT status FROM production_batches WHERE id = NEW.batch_id) IS NOT 'DRAFT';
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_prod_targets_no_update_locked
            BEFORE UPDATE ON production_batch_targets
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Target batch terkunci setelah produksi dimulai')
                WHERE (SELECT status FROM production_batches WHERE id = OLD.batch_id) IS NOT 'DRAFT';
            END",

        // Saat batch DRAFT dihapus, baris target ikut terhapus (cascade) — jadi trigger ini
        // hanya menolak bila batch MASIH ADA dan statusnya bukan DRAFT.
        "CREATE TRIGGER IF NOT EXISTS trg_prod_targets_no_delete_locked
            BEFORE DELETE ON production_batch_targets
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Target batch terkunci setelah produksi dimulai')
                WHERE (SELECT status FROM production_batches WHERE id = OLD.batch_id) IS NOT NULL
                  AND (SELECT status FROM production_batches WHERE id = OLD.batch_id) IS NOT 'DRAFT';
            END",

        // Target & penerimaan hanya untuk SKU milik produk batch tersebut.
        "CREATE TRIGGER IF NOT EXISTS trg_prod_targets_sku_product
            BEFORE INSERT ON production_batch_targets
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'SKU target harus milik produk batch ini')
                WHERE (SELECT product_id FROM skus WHERE id = NEW.sku_id)
                    IS NOT (SELECT product_id FROM production_batches WHERE id = NEW.batch_id);
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_prod_items_sku_product
            BEFORE INSERT ON production_receipt_items
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'SKU penerimaan harus milik produk batch ini')
                WHERE (SELECT product_id FROM skus WHERE id = NEW.sku_id)
                    IS NOT (SELECT b.product_id FROM production_batches b
                             JOIN production_receipts r ON r.batch_id = b.id
                            WHERE r.id = NEW.receipt_id);
            END",

        // Penerimaan hanya saat batch IN_PROGRESS; baris penerimaan immutable.
        "CREATE TRIGGER IF NOT EXISTS trg_prod_receipt_insert_guard
            BEFORE INSERT ON production_receipts
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Penerimaan hanya boleh dicatat saat batch IN_PROGRESS')
                WHERE (SELECT status FROM production_batches WHERE id = NEW.batch_id) IS NOT 'IN_PROGRESS';
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_prod_receipt_no_update
            BEFORE UPDATE ON production_receipts
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Penerimaan produksi bersifat immutable — catat penerimaan baru');
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_prod_receipt_no_delete_locked
            BEFORE DELETE ON production_receipts
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Penerimaan terkunci karena batch tidak lagi berjalan')
                WHERE (SELECT status FROM production_batches WHERE id = OLD.batch_id) IS NOT 'IN_PROGRESS';
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_prod_items_no_update
            BEFORE UPDATE ON production_receipt_items
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Rincian penerimaan bersifat immutable — catat penerimaan baru');
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_prod_items_no_delete_locked
            BEFORE DELETE ON production_receipt_items
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Rincian penerimaan terkunci karena batch tidak lagi berjalan')
                WHERE (SELECT b.status FROM production_batches b
                        JOIN production_receipts r ON r.batch_id = b.id
                       WHERE r.id = OLD.receipt_id) IS NOT NULL
                  AND (SELECT b.status FROM production_batches b
                        JOIN production_receipts r ON r.batch_id = b.id
                       WHERE r.id = OLD.receipt_id) IS NOT 'IN_PROGRESS';
            END",

        // Batch COMPLETED terkunci total; identitas batch terkunci setelah DRAFT.
        "CREATE TRIGGER IF NOT EXISTS trg_prod_batch_locked
            BEFORE UPDATE ON production_batches
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Batch yang sudah selesai bersifat terkunci (final)')
                WHERE OLD.status = 'COMPLETED';
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_prod_batch_identity_locked
            BEFORE UPDATE ON production_batches
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Identitas batch terkunci setelah produksi dimulai')
                WHERE OLD.status IS NOT 'DRAFT'
                  AND (NEW.code        IS NOT OLD.code
                    OR NEW.product_id  IS NOT OLD.product_id
                    OR NEW.batch_date  IS NOT OLD.batch_date
                    OR NEW.target_qty  IS NOT OLD.target_qty
                    OR NEW.seq         IS NOT OLD.seq);
            END",

        // Master yang sudah dipakai produksi tidak boleh dihapus.
        "CREATE TRIGGER IF NOT EXISTS trg_products_no_delete_with_batches
            BEFORE DELETE ON products
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Produk sudah dipakai batch produksi — nonaktifkan, jangan dihapus')
                WHERE EXISTS (SELECT 1 FROM production_batches WHERE product_id = OLD.id);
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_skus_no_delete_used_production
            BEFORE DELETE ON skus
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'SKU sudah dipakai produksi — nonaktifkan, jangan dihapus')
                WHERE EXISTS (SELECT 1 FROM production_batch_targets WHERE sku_id = OLD.id)
                   OR EXISTS (SELECT 1 FROM production_receipt_items WHERE sku_id = OLD.id);
            END",

        // --- Stok (v4 / S4) -----------------------------------------------
        // Ledger IMMUTABLE: satu baris = satu pergerakan. Saldo selalu diturunkan
        // dari tabel ini (tidak ada kolom stok yang bisa diedit).
        "CREATE TABLE IF NOT EXISTS stock_ledger (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            sku_id        INTEGER NOT NULL REFERENCES skus(id),
            batch_id      INTEGER REFERENCES production_batches(id),
            location      TEXT NOT NULL DEFAULT 'WAREHOUSE',
            direction     TEXT NOT NULL,
            qty           INTEGER NOT NULL,
            movement_type TEXT NOT NULL,
            source_type   TEXT NOT NULL,
            source_id     INTEGER,
            ref_no        TEXT,
            note          TEXT,
            created_by    INTEGER REFERENCES users(id),
            created_at    TEXT NOT NULL,
            CHECK (location IN ('WAREHOUSE', 'HOMESTORE')),
            CHECK (direction IN ('IN', 'OUT')),
            CHECK (qty > 0),
            CHECK (movement_type IN ('PRODUCTION_IN', 'SALE', 'RETURN_IN', 'ADJUSTMENT_IN',
                                     'ADJUSTMENT_OUT', 'TRANSFER_IN', 'TRANSFER_OUT', 'GOODS_OUT')),
            CHECK (direction = CASE movement_type
                                WHEN 'PRODUCTION_IN' THEN 'IN'
                                WHEN 'RETURN_IN'     THEN 'IN'
                                WHEN 'ADJUSTMENT_IN' THEN 'IN'
                                WHEN 'TRANSFER_IN'   THEN 'IN'
                                ELSE 'OUT' END),
            -- Setiap pengeluaran wajib jelas batch asalnya (FIFO).
            CHECK (direction = 'IN' OR batch_id IS NOT NULL)
        )",

        "CREATE TABLE IF NOT EXISTS stock_adjustments (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            code            TEXT NOT NULL UNIQUE,
            adjustment_date TEXT NOT NULL,
            reason          TEXT NOT NULL,
            note            TEXT,
            created_by      INTEGER REFERENCES users(id),
            created_at      TEXT NOT NULL,
            CHECK (reason IN ('CORRECTION', 'STOCK_OPNAME', 'DAMAGED', 'LOST', 'OTHER')),
            CHECK (reason <> 'OTHER' OR (note IS NOT NULL AND TRIM(note) <> ''))
        )",

        "CREATE INDEX IF NOT EXISTS idx_stock_sku        ON stock_ledger(sku_id, location)",
        "CREATE INDEX IF NOT EXISTS idx_stock_batch      ON stock_ledger(batch_id)",
        "CREATE INDEX IF NOT EXISTS idx_stock_created    ON stock_ledger(created_at DESC)",
        "CREATE INDEX IF NOT EXISTS idx_stock_movement   ON stock_ledger(movement_type)",
        "CREATE INDEX IF NOT EXISTS idx_stock_source     ON stock_ledger(source_type, source_id)",
        "CREATE INDEX IF NOT EXISTS idx_stock_adj_date   ON stock_adjustments(adjustment_date)",

        // Satu batch hanya boleh diposting SEKALI per SKU (anti stok ganda).
        "CREATE UNIQUE INDEX IF NOT EXISTS idx_stock_production_unique
            ON stock_ledger(sku_id, batch_id) WHERE movement_type = 'PRODUCTION_IN'",

        "CREATE TRIGGER IF NOT EXISTS trg_stock_ledger_no_update
            BEFORE UPDATE ON stock_ledger
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Ledger stok bersifat immutable — buat dokumen koreksi');
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_stock_ledger_no_delete
            BEFORE DELETE ON stock_ledger
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Ledger stok tidak boleh dihapus — buat dokumen koreksi');
            END",

        // Stok tidak boleh negatif (dijaga database, bukan hanya aplikasi).
        "CREATE TRIGGER IF NOT EXISTS trg_stock_ledger_out_guard
            BEFORE INSERT ON stock_ledger
            FOR EACH ROW
            WHEN NEW.direction = 'OUT'
            BEGIN
                SELECT RAISE(ABORT, 'Stok tidak mencukupi untuk pengeluaran ini')
                WHERE (SELECT COALESCE(SUM(CASE WHEN direction = 'IN' THEN qty ELSE -qty END), 0)
                         FROM stock_ledger
                        WHERE sku_id = NEW.sku_id
                          AND location = NEW.location
                          AND batch_id IS NEW.batch_id) < NEW.qty;
            END",

        // Stok produksi hanya boleh masuk dari batch COMPLETED, dan tidak boleh
        // melebihi jumlah GOOD yang benar-benar diterima pada batch itu.
        "CREATE TRIGGER IF NOT EXISTS trg_stock_ledger_production_guard
            BEFORE INSERT ON stock_ledger
            FOR EACH ROW
            WHEN NEW.movement_type = 'PRODUCTION_IN'
            BEGIN
                SELECT RAISE(ABORT, 'Stok produksi hanya boleh dari batch yang sudah selesai')
                WHERE (SELECT status FROM production_batches WHERE id = NEW.batch_id) IS NOT 'COMPLETED';

                SELECT RAISE(ABORT, 'Stok produksi wajib merujuk dokumen batch penerimaan')
                WHERE NEW.batch_id IS NULL
                   OR NEW.source_type IS NOT 'PRODUCTION_BATCH'
                   OR NEW.source_id IS NOT NEW.batch_id;

                SELECT RAISE(ABORT, 'Stok masuk melebihi jumlah GOOD yang diterima')
                WHERE NEW.qty + (SELECT COALESCE(SUM(qty), 0) FROM stock_ledger
                                  WHERE movement_type = 'PRODUCTION_IN'
                                    AND batch_id = NEW.batch_id
                                    AND sku_id = NEW.sku_id)
                    > (SELECT COALESCE(SUM(i.qty_good), 0)
                         FROM production_receipt_items i
                         JOIN production_receipts r ON r.id = i.receipt_id
                        WHERE r.batch_id = NEW.batch_id AND i.sku_id = NEW.sku_id);
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_stock_adjustments_no_update
            BEFORE UPDATE ON stock_adjustments
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Dokumen penyesuaian stok bersifat immutable');
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_stock_adjustments_no_delete
            BEFORE DELETE ON stock_adjustments
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Dokumen penyesuaian stok tidak boleh dihapus');
            END",

        // SKU yang sudah punya riwayat stok tidak boleh dihapus.
        "CREATE TRIGGER IF NOT EXISTS trg_skus_no_delete_used_stock
            BEFORE DELETE ON skus
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'SKU sudah punya riwayat stok — nonaktifkan, jangan dihapus')
                WHERE EXISTS (SELECT 1 FROM stock_ledger WHERE sku_id = OLD.id);
            END",

        // --- Transfer HomeStore (v5 / S5) ---------------------------------
        "CREATE TABLE IF NOT EXISTS stock_transfers (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            code          TEXT NOT NULL UNIQUE,
            transfer_date TEXT NOT NULL,
            from_location TEXT NOT NULL DEFAULT 'WAREHOUSE',
            to_location   TEXT NOT NULL DEFAULT 'HOMESTORE',
            note          TEXT,
            submit_token  TEXT NOT NULL UNIQUE,
            created_by    INTEGER REFERENCES users(id),
            created_at    TEXT NOT NULL,
            CHECK (from_location IN ('WAREHOUSE', 'HOMESTORE')),
            CHECK (to_location IN ('WAREHOUSE', 'HOMESTORE')),
            CHECK (from_location <> to_location)
        )",

        "CREATE TABLE IF NOT EXISTS stock_transfer_items (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            transfer_id INTEGER NOT NULL REFERENCES stock_transfers(id),
            sku_id      INTEGER NOT NULL REFERENCES skus(id),
            qty         INTEGER NOT NULL,
            created_at  TEXT NOT NULL,
            CHECK (qty > 0),
            UNIQUE (transfer_id, sku_id)
        )",

        "CREATE INDEX IF NOT EXISTS idx_transfer_date     ON stock_transfers(transfer_date DESC)",
        "CREATE INDEX IF NOT EXISTS idx_transfer_created  ON stock_transfers(created_at DESC)",
        "CREATE INDEX IF NOT EXISTS idx_transfer_items_tr  ON stock_transfer_items(transfer_id)",
        "CREATE INDEX IF NOT EXISTS idx_transfer_items_sku ON stock_transfer_items(sku_id)",

        // Satu dokumen transfer tidak boleh menulis baris ledger kembar untuk
        // (SKU, batch, arah) yang sama — pencegahan stok ganda di level database.
        "CREATE UNIQUE INDEX IF NOT EXISTS idx_stock_transfer_unique
            ON stock_ledger(source_type, source_id, sku_id, batch_id, direction)
            WHERE source_type = 'TRANSFER'",

        "CREATE TRIGGER IF NOT EXISTS trg_transfers_no_update
            BEFORE UPDATE ON stock_transfers
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Dokumen transfer bersifat immutable — buat dokumen koreksi');
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_transfers_no_delete
            BEFORE DELETE ON stock_transfers
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Dokumen transfer tidak boleh dihapus');
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_transfer_items_no_update
            BEFORE UPDATE ON stock_transfer_items
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Rincian transfer bersifat immutable');
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_transfer_items_no_delete
            BEFORE DELETE ON stock_transfer_items
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Rincian transfer tidak boleh dihapus');
            END",

        // Baris ledger transfer wajib benar-benar terhubung ke dokumennya,
        // arahnya sesuai lokasi tujuan, dan dokumennya sudah ada.
        "CREATE TRIGGER IF NOT EXISTS trg_stock_ledger_transfer_guard
            BEFORE INSERT ON stock_ledger
            FOR EACH ROW
            WHEN NEW.source_type = 'TRANSFER'
            BEGIN
                SELECT RAISE(ABORT, 'Baris ledger transfer wajib merujuk dokumen transfer')
                WHERE NEW.source_id IS NULL
                   OR NOT EXISTS (SELECT 1 FROM stock_transfers t WHERE t.id = NEW.source_id);

                SELECT RAISE(ABORT, 'Arah baris transfer tidak sesuai lokasi')
                WHERE (NEW.direction = 'OUT'
                        AND NEW.location IS NOT (SELECT from_location FROM stock_transfers WHERE id = NEW.source_id))
                   OR (NEW.direction = 'IN'
                        AND NEW.location IS NOT (SELECT to_location FROM stock_transfers WHERE id = NEW.source_id));
            END",

        // --- HPP manual / referensi (v6 / S6) ------------------------------
        // APPEND-ONLY: setiap perubahan = baris baru dengan tanggal berlaku sendiri.
        // Tidak ada kolom stok/uang bergerak di sini; HPP murni angka referensi.
        "CREATE TABLE IF NOT EXISTS hpp_entries (
            id                  INTEGER PRIMARY KEY AUTOINCREMENT,
            scope               TEXT NOT NULL,
            product_id          INTEGER NOT NULL REFERENCES products(id),
            sku_id              INTEGER REFERENCES skus(id),
            batch_id            INTEGER REFERENCES production_batches(id),
            hpp_per_unit_minor  INTEGER NOT NULL,
            effective_date      TEXT NOT NULL,
            note                TEXT,
            created_by          INTEGER REFERENCES users(id),
            created_at          TEXT NOT NULL,
            CHECK (scope IN ('PRODUCT', 'BATCH')),
            CHECK (hpp_per_unit_minor >= 0),
            -- PRODUK tidak boleh menunjuk batch; BATCH wajib menunjuk batch.
            CHECK ((scope = 'PRODUCT' AND batch_id IS NULL)
                OR (scope = 'BATCH'   AND batch_id IS NOT NULL))
        )",

        "CREATE INDEX IF NOT EXISTS idx_hpp_product   ON hpp_entries(product_id, effective_date DESC)",
        "CREATE INDEX IF NOT EXISTS idx_hpp_sku       ON hpp_entries(sku_id, effective_date DESC)",
        "CREATE INDEX IF NOT EXISTS idx_hpp_batch     ON hpp_entries(batch_id)",
        "CREATE INDEX IF NOT EXISTS idx_hpp_effective ON hpp_entries(effective_date DESC)",

        "CREATE TRIGGER IF NOT EXISTS trg_hpp_no_update
            BEFORE UPDATE ON hpp_entries
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'HPP bersifat append-only — catat nilai baru, jangan ubah riwayat');
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_hpp_no_delete
            BEFORE DELETE ON hpp_entries
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Riwayat HPP tidak boleh dihapus — catat nilai baru');
            END",

        // SKU harus milik produk yang sama, dan batch harus milik produk itu.
        "CREATE TRIGGER IF NOT EXISTS trg_hpp_scope_guard
            BEFORE INSERT ON hpp_entries
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'SKU HPP harus milik produk yang sama')
                WHERE NEW.sku_id IS NOT NULL
                  AND (SELECT product_id FROM skus WHERE id = NEW.sku_id) IS NOT NEW.product_id;

                SELECT RAISE(ABORT, 'Batch HPP harus milik produk yang sama')
                WHERE NEW.batch_id IS NOT NULL
                  AND (SELECT product_id FROM production_batches WHERE id = NEW.batch_id) IS NOT NEW.product_id;
            END",

        // Produk/SKU yang punya riwayat HPP tidak boleh dihapus (konsisten dengan
        // proteksi master lain: koreksi = nonaktifkan).
        "CREATE TRIGGER IF NOT EXISTS trg_products_no_delete_with_hpp
            BEFORE DELETE ON products
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Produk sudah punya riwayat HPP — nonaktifkan, jangan dihapus')
                WHERE EXISTS (SELECT 1 FROM hpp_entries WHERE product_id = OLD.id);
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_skus_no_delete_used_hpp
            BEFORE DELETE ON skus
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'SKU sudah punya riwayat HPP — nonaktifkan, jangan dihapus')
                WHERE EXISTS (SELECT 1 FROM hpp_entries WHERE sku_id = OLD.id);
            END",

        // --- Penjualan offline (v7 / S7) ----------------------------------
        // Kategori penjualan offline: menentukan apakah transaksi menghasilkan
        // pemasukan (is_income) dan dari LOKASI stok mana barang diambil.
        "CREATE TABLE IF NOT EXISTS offline_categories (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            code            TEXT NOT NULL UNIQUE,
            name            TEXT NOT NULL,
            is_income       INTEGER NOT NULL DEFAULT 1,
            source_location TEXT NOT NULL DEFAULT 'WAREHOUSE',
            sort_order      INTEGER NOT NULL DEFAULT 50,
            status          TEXT NOT NULL DEFAULT 'ACTIVE',
            is_system       INTEGER NOT NULL DEFAULT 0,
            created_at      TEXT NOT NULL,
            updated_at      TEXT NOT NULL,
            CHECK (is_income IN (0, 1)),
            CHECK (source_location IN ('WAREHOUSE', 'HOMESTORE')),
            CHECK (status IN ('ACTIVE', 'INACTIVE'))
        )",

        // Satu tabel penjualan untuk SEMUA channel (offline sekarang, marketplace S11).
        "CREATE TABLE IF NOT EXISTS sales_orders (
            id                 INTEGER PRIMARY KEY AUTOINCREMENT,
            number             TEXT NOT NULL UNIQUE,
            channel            TEXT NOT NULL DEFAULT 'OFFLINE',
            offline_category_id INTEGER REFERENCES offline_categories(id),
            is_income          INTEGER NOT NULL DEFAULT 1,
            source_location    TEXT NOT NULL DEFAULT 'WAREHOUSE',
            external_order_id  TEXT,
            customer_name      TEXT,
            customer_phone     TEXT,
            order_date         TEXT NOT NULL,
            due_date           TEXT,
            status             TEXT NOT NULL DEFAULT 'DRAFT',
            payment_status     TEXT NOT NULL DEFAULT 'UNPAID',
            subtotal_minor     INTEGER NOT NULL DEFAULT 0,
            discount_minor     INTEGER NOT NULL DEFAULT 0,
            shipping_minor     INTEGER NOT NULL DEFAULT 0,
            other_minor        INTEGER NOT NULL DEFAULT 0,
            total_minor        INTEGER NOT NULL DEFAULT 0,
            paid_minor         INTEGER NOT NULL DEFAULT 0,
            hpp_total_minor    INTEGER NOT NULL DEFAULT 0,
            hpp_unit_minor     INTEGER,
            hpp_available      INTEGER NOT NULL DEFAULT 0,
            item_count         INTEGER NOT NULL DEFAULT 0,
            qty_total          INTEGER NOT NULL DEFAULT 0,
            note               TEXT,
            -- v18: 1 = pesanan historis hasil posting impor historis marketplace.
            historical_flag    INTEGER NOT NULL DEFAULT 0,
            shipped_at         TEXT,
            completed_at       TEXT,
            cancelled_at       TEXT,
            submit_token       TEXT NOT NULL UNIQUE,
            created_by         INTEGER REFERENCES users(id),
            created_at         TEXT NOT NULL,
            updated_at         TEXT NOT NULL,
            CHECK (status IN ('DRAFT', 'CONFIRMED', 'PROCESSING', 'SHIPPED',
                              'DELIVERED', 'COMPLETED', 'CANCELLED', 'REFUNDED')),
            CHECK (payment_status IN ('UNPAID', 'PARTIAL', 'PAID', 'NOT_REQUIRED', 'REFUNDED')),
            CHECK (is_income IN (0, 1)),
            CHECK (source_location IN ('WAREHOUSE', 'HOMESTORE')),
            CHECK (subtotal_minor >= 0 AND discount_minor >= 0 AND total_minor >= 0),
            CHECK (shipping_minor >= 0 AND other_minor >= 0),
            -- Total selalu = subtotal − diskon + ongkir + lain (tidak boleh dikarang).
            CHECK (total_minor = subtotal_minor - discount_minor + shipping_minor + other_minor),
            CHECK (paid_minor >= 0 AND paid_minor <= total_minor),
            CHECK (hpp_total_minor >= 0),
            -- Stok keluar hanya sah bila transaksi sudah punya released_at (SHIPPED).
            CHECK (shipped_at IS NULL OR status IN ('SHIPPED', 'DELIVERED', 'COMPLETED', 'REFUNDED'))
        )",

        "CREATE TABLE IF NOT EXISTS sales_order_items (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            order_id        INTEGER NOT NULL REFERENCES sales_orders(id),
            sku_id          INTEGER NOT NULL REFERENCES skus(id),
            qty             INTEGER NOT NULL,
            price_minor     INTEGER NOT NULL DEFAULT 0,
            discount_minor  INTEGER NOT NULL DEFAULT 0,
            line_total_minor INTEGER NOT NULL DEFAULT 0,
            hpp_total_minor INTEGER,
            hpp_unit_minor  INTEGER,
            hpp_available   INTEGER NOT NULL DEFAULT 0,
            batch_count     INTEGER NOT NULL DEFAULT 0,
            note            TEXT,
            created_at      TEXT NOT NULL,
            CHECK (qty > 0),
            CHECK (price_minor >= 0 AND discount_minor >= 0 AND line_total_minor >= 0),
            CHECK (line_total_minor = qty * price_minor - discount_minor),
            CHECK (hpp_total_minor IS NULL OR hpp_total_minor >= 0),
            CHECK (hpp_available IN (0, 1)),
            UNIQUE (order_id, sku_id)
        )",

        // Snapshot FIFO: batch mana yang benar-benar keluar + HPP yang dipakai SAAT ITU.
        "CREATE TABLE IF NOT EXISTS sales_order_item_batches (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            order_item_id   INTEGER NOT NULL REFERENCES sales_order_items(id),
            batch_id        INTEGER NOT NULL REFERENCES production_batches(id),
            qty             INTEGER NOT NULL,
            hpp_unit_minor  INTEGER,
            hpp_total_minor INTEGER,
            hpp_entry_id    INTEGER REFERENCES hpp_entries(id),
            hpp_available   INTEGER NOT NULL DEFAULT 0,
            created_at      TEXT NOT NULL,
            CHECK (qty > 0),
            CHECK (hpp_unit_minor IS NULL OR hpp_unit_minor >= 0),
            CHECK (hpp_total_minor IS NULL OR hpp_total_minor >= 0),
            CHECK (hpp_available IN (0, 1)),
            UNIQUE (order_item_id, batch_id)
        )",

        // Dokumen pembayaran (master §7.8): SALE sekarang; EXPENSE/REFUND/SETTLEMENT
        // pada tahap Keuangan. `finance_tx_id` diisi saat S9 (satu pembayaran = satu
        // transaksi kas) — karena itu nullable pada tahap ini.
        "CREATE TABLE IF NOT EXISTS payments (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            doc_type      TEXT NOT NULL,
            doc_id        INTEGER NOT NULL,
            pay_date      TEXT NOT NULL,
            amount_minor  INTEGER NOT NULL,
            direction     TEXT NOT NULL,
            method        TEXT NOT NULL DEFAULT 'CASH',
            account_id    INTEGER,
            finance_tx_id INTEGER,
            reference     TEXT,
            note          TEXT,
            dedupe_key    TEXT,
            status        TEXT NOT NULL DEFAULT 'POSTED',
            created_by    INTEGER REFERENCES users(id),
            created_at    TEXT NOT NULL,
            CHECK (doc_type IN ('EXPENSE', 'SALE', 'REFUND', 'SETTLEMENT')),
            CHECK (direction IN ('IN', 'OUT')),
            CHECK (amount_minor > 0),
            CHECK (status IN ('POSTED', 'VOIDED'))
        )",

        "CREATE INDEX IF NOT EXISTS idx_sales_status      ON sales_orders(status)",
        "CREATE INDEX IF NOT EXISTS idx_sales_payment     ON sales_orders(payment_status)",
        "CREATE INDEX IF NOT EXISTS idx_sales_channel     ON sales_orders(channel)",
        "CREATE INDEX IF NOT EXISTS idx_sales_date        ON sales_orders(order_date DESC)",
        "CREATE INDEX IF NOT EXISTS idx_sales_category    ON sales_orders(offline_category_id)",
        "CREATE INDEX IF NOT EXISTS idx_sales_items_order ON sales_order_items(order_id)",
        "CREATE INDEX IF NOT EXISTS idx_sales_items_sku   ON sales_order_items(sku_id)",
        "CREATE INDEX IF NOT EXISTS idx_sales_item_batches_item ON sales_order_item_batches(order_item_id)",
        "CREATE INDEX IF NOT EXISTS idx_payments_doc      ON payments(doc_type, doc_id)",
        "CREATE INDEX IF NOT EXISTS idx_payments_date     ON payments(pay_date DESC)",

        // Satu order marketplace tidak boleh masuk dua kali (dipakai S11).
        "CREATE UNIQUE INDEX IF NOT EXISTS idx_sales_external
            ON sales_orders(channel, external_order_id)
            WHERE external_order_id IS NOT NULL",

        // Satu pembayaran hanya boleh tercatat sekali (anti dobel) + satu transaksi kas.
        "CREATE UNIQUE INDEX IF NOT EXISTS idx_payments_dedupe
            ON payments(doc_type, doc_id, dedupe_key)
            WHERE dedupe_key IS NOT NULL AND status <> 'VOIDED'",

        // Stok keluar penjualan: satu baris per (order, SKU, batch) — anti stok ganda.
        "CREATE UNIQUE INDEX IF NOT EXISTS idx_stock_sale_unique
            ON stock_ledger(source_type, source_id, sku_id, batch_id, direction)
            WHERE source_type = 'SALES'",

        // Identitas & nominal dokumen terkunci setelah keluar dari DRAFT.
        // `source_location` TIDAK lagi di sini: koreksi lokasi sumber stok
        // diperbolehkan selama BELUM ada pergerakan stok (lihat trigger di bawah).
        sales_identity_trigger_sql(),

        // Sumber stok hanya boleh dikoreksi selama pesanan belum mengeluarkan stok.
        // Setelah `shipped_at` terisi (atau sudah ada baris ledger SALE), nilainya
        // terkunci permanen — histori tidak bisa "dipindahkan" ke lokasi lain.
        sales_location_trigger_sql(),

        // SHIPPED hanya sah dari PROCESSING dan wajib menyertakan shipped_at.
        "CREATE TRIGGER IF NOT EXISTS trg_sales_ship_guard
            BEFORE UPDATE OF status ON sales_orders
            FOR EACH ROW
            WHEN NEW.status = 'SHIPPED' AND OLD.status <> 'SHIPPED'
            BEGIN
                SELECT RAISE(ABORT, 'Barang hanya bisa diserahkan dari status DIPROSES')
                WHERE OLD.status IS NOT 'PROCESSING';
                SELECT RAISE(ABORT, 'Status DISERAHKAN wajib menyertakan waktu penyerahan')
                WHERE NEW.shipped_at IS NULL;
            END",

        // Baris pesanan hanya boleh diubah selama DRAFT. Definisi trigger ada di
        // sales_items_lock_trigger_sql() (satu sumber; dipakai schema & migrasi).
        sales_items_lock_trigger_sql(),

        "CREATE TRIGGER IF NOT EXISTS trg_sales_items_no_delete_locked
            BEFORE DELETE ON sales_order_items
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Baris pesanan tidak boleh dihapus setelah keluar dari DRAFT')
                WHERE (SELECT status FROM sales_orders WHERE id = OLD.order_id) IS NOT 'DRAFT';
            END",

        // Snapshot batch & pembayaran: append-only (koreksi = dokumen baru/void).
        "CREATE TRIGGER IF NOT EXISTS trg_sales_item_batches_no_update
            BEFORE UPDATE ON sales_order_item_batches
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Snapshot batch penjualan bersifat immutable');
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_sales_item_batches_no_delete
            BEFORE DELETE ON sales_order_item_batches
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Snapshot batch penjualan tidak boleh dihapus');
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_payments_identity_locked
            BEFORE UPDATE ON payments
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Pembayaran yang sudah tercatat tidak boleh diubah nominalnya')
                WHERE NEW.doc_type      IS NOT OLD.doc_type
                   OR NEW.doc_id        IS NOT OLD.doc_id
                   OR NEW.pay_date      IS NOT OLD.pay_date
                   OR NEW.amount_minor  IS NOT OLD.amount_minor
                   OR NEW.direction     IS NOT OLD.direction
                   OR NEW.method        IS NOT OLD.method;
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_payments_no_delete
            BEFORE DELETE ON payments
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Pembayaran tidak boleh dihapus — gunakan pembatalan (void)');
            END",

        // Baris ledger penjualan wajib merujuk order yang benar-benar sudah dikirim.
        "CREATE TRIGGER IF NOT EXISTS trg_stock_ledger_sale_guard
            BEFORE INSERT ON stock_ledger
            FOR EACH ROW
            WHEN NEW.movement_type = 'SALE'
            BEGIN
                SELECT RAISE(ABORT, 'Baris penjualan wajib merujuk pesanan')
                WHERE NEW.source_id IS NULL OR NEW.source_type IS NOT 'SALES'
                   OR NOT EXISTS (SELECT 1 FROM sales_orders o WHERE o.id = NEW.source_id);

                SELECT RAISE(ABORT, 'Stok keluar penjualan hanya sah setelah pesanan dikirim')
                WHERE NEW.direction = 'OUT'
                  AND (SELECT shipped_at FROM sales_orders WHERE id = NEW.source_id) IS NULL;

                SELECT RAISE(ABORT, 'Lokasi stok keluar tidak sesuai lokasi pesanan')
                WHERE NEW.location IS NOT (SELECT source_location FROM sales_orders WHERE id = NEW.source_id);
            END",

        // Pesanan yang sudah mengeluarkan stok tidak boleh dihapus.
        "CREATE TRIGGER IF NOT EXISTS trg_sales_no_delete_shipped
            BEFORE DELETE ON sales_orders
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Pesanan yang sudah mengeluarkan stok tidak boleh dihapus')
                WHERE OLD.shipped_at IS NOT NULL;
                SELECT RAISE(ABORT, 'Hapus baris pesanan lebih dulu')
                WHERE EXISTS (SELECT 1 FROM sales_order_items WHERE order_id = OLD.id);
            END",

        // Kategori yang sudah dipakai pesanan tidak boleh dihapus.
        "CREATE TRIGGER IF NOT EXISTS trg_offline_category_no_delete_used
            BEFORE DELETE ON offline_categories
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Kategori sudah dipakai pesanan — nonaktifkan, jangan dihapus')
                WHERE EXISTS (SELECT 1 FROM sales_orders WHERE offline_category_id = OLD.id);
            END",

        // --- Retur & refund (v8 / S8) --------------------------------------
        // RETUR = pergerakan BARANG. REFUND = pergerakan UANG. Dua dokumen terpisah.
        "CREATE TABLE IF NOT EXISTS sales_returns (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            number        TEXT NOT NULL UNIQUE,
            order_id      INTEGER NOT NULL REFERENCES sales_orders(id),
            return_date   TEXT NOT NULL,
            status        TEXT NOT NULL DEFAULT 'REQUESTED',
            reason        TEXT,
            note          TEXT,
            received_at   TEXT,
            inspected_at  TEXT,
            completed_at  TEXT,
            stock_token   TEXT,
            stock_posted_at TEXT,
            submit_token  TEXT NOT NULL UNIQUE,
            created_by    INTEGER REFERENCES users(id),
            created_at    TEXT NOT NULL,
            updated_at    TEXT NOT NULL,
            CHECK (status IN ('REQUESTED', 'APPROVED', 'IN_TRANSIT', 'RECEIVED',
                              'INSPECTED', 'COMPLETED', 'REJECTED', 'CANCELLED'))
        )",

        "CREATE TABLE IF NOT EXISTS sales_return_items (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            return_id       INTEGER NOT NULL REFERENCES sales_returns(id),
            order_item_id   INTEGER NOT NULL REFERENCES sales_order_items(id),
            qty_requested   INTEGER NOT NULL,
            qty_received    INTEGER,
            qty_good        INTEGER NOT NULL DEFAULT 0,
            qty_defective   INTEGER NOT NULL DEFAULT 0,
            qty_rejected    INTEGER NOT NULL DEFAULT 0,
            note            TEXT,
            created_at      TEXT NOT NULL,
            CHECK (qty_requested > 0),
            CHECK (qty_received IS NULL OR qty_received >= 0),
            CHECK (qty_good >= 0 AND qty_defective >= 0 AND qty_rejected >= 0),
            UNIQUE (return_id, order_item_id)
        )",

        // Hasil pemeriksaan per batch asal (snapshot HPP penjualan asli dipakai).
        "CREATE TABLE IF NOT EXISTS sales_return_inspections (
            id                  INTEGER PRIMARY KEY AUTOINCREMENT,
            return_item_id      INTEGER NOT NULL REFERENCES sales_return_items(id),
            batch_id            INTEGER NOT NULL REFERENCES production_batches(id),
            condition_code      TEXT NOT NULL,
            qty                 INTEGER NOT NULL,
            hpp_unit_minor      INTEGER,
            hpp_total_minor     INTEGER,
            hpp_entry_id        INTEGER REFERENCES hpp_entries(id),
            hpp_available       INTEGER NOT NULL DEFAULT 0,
            created_at          TEXT NOT NULL,
            CHECK (condition_code IN ('GOOD', 'DEFECTIVE', 'REJECTED')),
            CHECK (qty > 0),
            CHECK (hpp_unit_minor IS NULL OR hpp_unit_minor >= 0),
            CHECK (hpp_available IN (0, 1)),
            UNIQUE (return_item_id, batch_id, condition_code)
        )",

        // REFUND = dokumen UANG. Boleh tanpa retur (kompensasi).
        "CREATE TABLE IF NOT EXISTS sales_refunds (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            number          TEXT NOT NULL UNIQUE,
            order_id        INTEGER NOT NULL REFERENCES sales_orders(id),
            return_id       INTEGER REFERENCES sales_returns(id),
            refund_date     TEXT NOT NULL,
            amount_minor    INTEGER NOT NULL,
            method          TEXT NOT NULL DEFAULT 'CASH',
            status          TEXT NOT NULL DEFAULT 'PENDING',
            finance_tx_id   INTEGER,
            settlement_id   INTEGER,
            reason          TEXT,
            note            TEXT,
            completed_at    TEXT,
            cancelled_at    TEXT,
            submit_token    TEXT NOT NULL UNIQUE,
            created_by      INTEGER REFERENCES users(id),
            created_at      TEXT NOT NULL,
            updated_at      TEXT NOT NULL,
            CHECK (amount_minor > 0),
            CHECK (method IN ('CASH', 'BANK_TRANSFER', 'QRIS', 'MARKETPLACE', 'OTHER')),
            CHECK (status IN ('PENDING', 'COMPLETED', 'CANCELLED'))
        )",

        "CREATE INDEX IF NOT EXISTS idx_returns_order    ON sales_returns(order_id)",
        "CREATE INDEX IF NOT EXISTS idx_returns_status   ON sales_returns(status)",
        "CREATE INDEX IF NOT EXISTS idx_returns_date     ON sales_returns(return_date DESC)",
        "CREATE INDEX IF NOT EXISTS idx_return_items_ret ON sales_return_items(return_id)",
        "CREATE INDEX IF NOT EXISTS idx_return_items_ord ON sales_return_items(order_item_id)",
        "CREATE INDEX IF NOT EXISTS idx_return_insp_item ON sales_return_inspections(return_item_id)",
        "CREATE INDEX IF NOT EXISTS idx_refunds_order    ON sales_refunds(order_id)",
        "CREATE INDEX IF NOT EXISTS idx_refunds_return   ON sales_refunds(return_id)",
        "CREATE INDEX IF NOT EXISTS idx_refunds_status   ON sales_refunds(status)",
        "CREATE INDEX IF NOT EXISTS idx_refunds_date     ON sales_refunds(refund_date DESC)",

        // Stok masuk retur hanya sekali per (return, SKU, batch) — anti stok ganda.
        "CREATE UNIQUE INDEX IF NOT EXISTS idx_stock_return_unique
            ON stock_ledger(source_type, source_id, sku_id, batch_id, direction)
            WHERE source_type = 'RETURN'",

        // Satu dokumen retur hanya boleh menulis satu baris per (SKU, batch) GOOD.
        "CREATE UNIQUE INDEX IF NOT EXISTS idx_refund_one_per_return
            ON sales_refunds(return_id)
            WHERE return_id IS NOT NULL AND status <> 'CANCELLED'",

        // Identitas retur terkunci setelah keluar dari REQUESTED.
        "CREATE TRIGGER IF NOT EXISTS trg_returns_identity_locked
            BEFORE UPDATE ON sales_returns
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Identitas retur terkunci setelah diproses')
                WHERE OLD.status <> 'REQUESTED'
                  AND (NEW.number    IS NOT OLD.number
                    OR NEW.order_id  IS NOT OLD.order_id
                    OR NEW.return_date IS NOT OLD.return_date);
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_returns_no_delete_done
            BEFORE DELETE ON sales_returns
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Retur yang sudah diproses tidak boleh dihapus')
                WHERE OLD.status <> 'REQUESTED';
                SELECT RAISE(ABORT, 'Hapus baris retur lebih dulu')
                WHERE EXISTS (SELECT 1 FROM sales_return_items WHERE return_id = OLD.id);
            END",

        // Baris retur hanya boleh diubah saat REQUESTED (setelah itu hanya kuantitas
        // penerimaan/inspeksi yang diisi lewat fungsi domain, bukan diedit manual).
        "CREATE TRIGGER IF NOT EXISTS trg_return_items_identity_locked
            BEFORE UPDATE ON sales_return_items
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Baris retur terkunci setelah diproses')
                WHERE (SELECT status FROM sales_returns WHERE id = OLD.return_id)
                    NOT IN ('REQUESTED', 'APPROVED', 'IN_TRANSIT', 'RECEIVED')
                  AND (NEW.order_item_id  IS NOT OLD.order_item_id
                    OR NEW.qty_requested  IS NOT OLD.qty_requested
                    OR NEW.return_id      IS NOT OLD.return_id);
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_return_items_no_delete_locked
            BEFORE DELETE ON sales_return_items
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Baris retur tidak boleh dihapus setelah diproses')
                WHERE (SELECT status FROM sales_returns WHERE id = OLD.return_id) <> 'REQUESTED';
            END",

        // Hasil inspeksi append-only.
        "CREATE TRIGGER IF NOT EXISTS trg_return_inspections_no_update
            BEFORE UPDATE ON sales_return_inspections
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Hasil pemeriksaan retur bersifat immutable');
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_return_inspections_no_delete
            BEFORE DELETE ON sales_return_inspections
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Hasil pemeriksaan retur tidak boleh dihapus');
            END",

        // Refund: identitas & nominal terkunci setelah COMPLETED; tidak bisa dihapus.
        // Refund COMPLETED bersifat final untuk identitas & nominal, tetapi penautan
        // ke kas (finance_tx_id/account_id) & settlement (S11) masih diizinkan SEKALI.
        "CREATE TRIGGER IF NOT EXISTS trg_refunds_identity_locked
            BEFORE UPDATE ON sales_refunds
            FOR EACH ROW
            WHEN OLD.status = 'COMPLETED'
            BEGIN
                SELECT RAISE(ABORT, 'Refund yang sudah selesai bersifat final')
                WHERE NEW.number       IS NOT OLD.number
                   OR NEW.order_id     IS NOT OLD.order_id
                   OR NEW.return_id    IS NOT OLD.return_id
                   OR NEW.refund_date  IS NOT OLD.refund_date
                   OR NEW.amount_minor IS NOT OLD.amount_minor
                   OR NEW.method       IS NOT OLD.method
                   OR NEW.status       IS NOT OLD.status
                   OR (NEW.finance_tx_id IS NOT OLD.finance_tx_id AND OLD.finance_tx_id IS NOT NULL)
                   OR (NEW.account_id    IS NOT OLD.account_id    AND OLD.account_id IS NOT NULL)
                   OR (NEW.settlement_id IS NOT OLD.settlement_id AND OLD.settlement_id IS NOT NULL);
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_refunds_no_delete
            BEFORE DELETE ON sales_refunds
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Refund tidak boleh dihapus — gunakan pembatalan');
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_refunds_voided_final
            BEFORE UPDATE ON sales_refunds
            FOR EACH ROW
            WHEN OLD.status = 'CANCELLED'
            BEGIN
                SELECT RAISE(ABORT, 'Refund yang sudah dibatalkan bersifat final');
            END",

        // Stok masuk retur (movement RETURN_IN, source RETURN) wajib menunjuk dokumen
        // retur yang benar-benar sudah diperiksa.
        "CREATE TRIGGER IF NOT EXISTS trg_stock_ledger_return_guard
            BEFORE INSERT ON stock_ledger
            FOR EACH ROW
            WHEN NEW.movement_type = 'RETURN_IN' AND NEW.source_type = 'RETURN'
            BEGIN
                SELECT RAISE(ABORT, 'Baris stok retur wajib merujuk dokumen retur')
                WHERE NEW.source_id IS NULL OR NEW.source_type IS NOT 'RETURN'
                   OR NOT EXISTS (SELECT 1 FROM sales_returns r WHERE r.id = NEW.source_id);

                SELECT RAISE(ABORT, 'Stok retur hanya sah setelah pemeriksaan selesai')
                WHERE (SELECT stock_posted_at FROM sales_returns WHERE id = NEW.source_id) IS NOT NULL
                  AND (SELECT status FROM sales_returns WHERE id = NEW.source_id) NOT IN ('INSPECTED', 'COMPLETED');
            END",

        // --- Keuangan inti (v9 / S9) ---------------------------------------
        // Akun Kas & Bank. Saldo TIDAK disimpan: dihitung dari opening + Σ transaksi.
        "CREATE TABLE IF NOT EXISTS finance_accounts (
            id                    INTEGER PRIMARY KEY AUTOINCREMENT,
            code                  TEXT NOT NULL UNIQUE,
            name                  TEXT NOT NULL,
            type                  TEXT NOT NULL DEFAULT 'CASH',
            opening_balance_minor INTEGER NOT NULL DEFAULT 0,
            opening_date          TEXT,
            sort_order            INTEGER NOT NULL DEFAULT 50,
            status                TEXT NOT NULL DEFAULT 'ACTIVE',
            is_system             INTEGER NOT NULL DEFAULT 0,
            created_at            TEXT NOT NULL,
            updated_at            TEXT NOT NULL,
            CHECK (type IN ('CASH', 'BANK', 'QRIS', 'OTHER')),
            CHECK (status IN ('ACTIVE', 'INACTIVE')),
            CHECK (opening_balance_minor >= 0)
        )",

        "CREATE TABLE IF NOT EXISTS bank_statement_batches (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            number      TEXT NOT NULL UNIQUE,
            account_id  INTEGER NOT NULL REFERENCES finance_accounts(id),
            bank        TEXT NOT NULL,
            file_name   TEXT NOT NULL,
            status      TEXT NOT NULL DEFAULT 'STAGING',
            created_by  INTEGER REFERENCES users(id),
            created_at  TEXT NOT NULL,
            updated_at  TEXT,
            CHECK (bank IN ('BRI', 'BCA', 'OTHER')),
            CHECK (status IN ('STAGING', 'IMPORTED', 'CANCELLED'))
        )",
        "CREATE TABLE IF NOT EXISTS bank_statement_rows (
            id               INTEGER PRIMARY KEY AUTOINCREMENT,
            batch_id         INTEGER NOT NULL REFERENCES bank_statement_batches(id),
            row_no           INTEGER NOT NULL,
            transaction_date TEXT NOT NULL,
            description      TEXT,
            debit_minor      INTEGER NOT NULL DEFAULT 0,
            credit_minor     INTEGER NOT NULL DEFAULT 0,
            balance_minor    INTEGER,
            reference        TEXT,
            row_hash         TEXT NOT NULL,
            status           TEXT NOT NULL DEFAULT 'STAGING',
            finance_tx_id    INTEGER REFERENCES finance_transactions(id),
            CHECK (status IN ('STAGING', 'POSTED', 'SKIPPED')),
            UNIQUE (batch_id, row_hash)
        )",
        "CREATE INDEX IF NOT EXISTS idx_bank_statement_rows_batch ON bank_statement_rows(batch_id)",
        "CREATE INDEX IF NOT EXISTS idx_bank_statement_rows_hash ON bank_statement_rows(row_hash)",

        // Engine uang: satu baris = satu pergerakan kas nyata. Minor unit (sen).
        "CREATE TABLE IF NOT EXISTS finance_transactions (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            number          TEXT NOT NULL UNIQUE,
            trx_date        TEXT NOT NULL,
            type            TEXT NOT NULL,
            direction       TEXT NOT NULL,
            amount_minor    INTEGER NOT NULL,
            account_id      INTEGER NOT NULL REFERENCES finance_accounts(id),
            category_id     INTEGER,
            party_name      TEXT,
            source_type     TEXT NOT NULL,
            source_id       INTEGER,
            dedupe_key      TEXT,
            transfer_group  TEXT,
            transfer_peer_id INTEGER,
            reference       TEXT,
            note            TEXT,
            status          TEXT NOT NULL DEFAULT 'POSTED',
            created_by      INTEGER REFERENCES users(id),
            created_at      TEXT NOT NULL,
            updated_at      TEXT NOT NULL,
            voided_at       TEXT,
            voided_by       INTEGER REFERENCES users(id),
            void_reason     TEXT,
            CHECK (direction IN ('IN', 'OUT')),
            CHECK (amount_minor > 0),
            CHECK (status IN ('POSTED', 'VOIDED')),
            CHECK (type IN ('OWNER_CAPITAL', 'OWNER_WITHDRAWAL', 'LOAN_IN', 'LOAN_PAYMENT',
                            'SALES_PAYMENT', 'REFUND', 'TRANSFER', 'ADJUSTMENT_IN', 'ADJUSTMENT_OUT',
                            'SETTLEMENT', 'EXPENSE')),
            CHECK (direction = CASE
                     WHEN type IN ('OWNER_CAPITAL', 'LOAN_IN', 'SALES_PAYMENT', 'ADJUSTMENT_IN',
                                   'SETTLEMENT') THEN 'IN'
                     WHEN type IN ('OWNER_WITHDRAWAL', 'LOAN_PAYMENT', 'REFUND', 'ADJUSTMENT_OUT',
                                   'EXPENSE') THEN 'OUT'
                     ELSE direction END),
            CHECK (type <> 'TRANSFER' OR transfer_group IS NOT NULL),
            CHECK (status <> 'VOIDED' OR (void_reason IS NOT NULL AND TRIM(void_reason) <> ''))
        )",

        // Modal & penarikan pemilik (satu dokumen = satu transaksi kas).
        "CREATE TABLE IF NOT EXISTS finance_capital (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            number        TEXT NOT NULL UNIQUE,
            kind          TEXT NOT NULL,
            owner_name    TEXT NOT NULL,
            entry_date    TEXT NOT NULL,
            amount_minor  INTEGER NOT NULL,
            account_id    INTEGER NOT NULL REFERENCES finance_accounts(id),
            reason        TEXT,
            note          TEXT,
            status        TEXT NOT NULL DEFAULT 'POSTED',
            finance_tx_id INTEGER REFERENCES finance_transactions(id),
            created_by    INTEGER REFERENCES users(id),
            created_at    TEXT NOT NULL,
            updated_at    TEXT NOT NULL,
            voided_at     TEXT,
            void_reason   TEXT,
            CHECK (kind IN ('CAPITAL', 'WITHDRAWAL')),
            CHECK (amount_minor > 0),
            CHECK (status IN ('POSTED', 'VOIDED')),
            -- Penarikan WAJIB beralasan.
            CHECK (kind <> 'WITHDRAWAL' OR (reason IS NOT NULL AND TRIM(reason) <> ''))
        )",

        // Target modal per pemilik (konfigurasi; boleh diubah pemilik).
        "CREATE TABLE IF NOT EXISTS finance_owner_targets (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            owner_name   TEXT NOT NULL UNIQUE,
            target_minor INTEGER NOT NULL DEFAULT 0,
            updated_by   INTEGER REFERENCES users(id),
            created_at   TEXT NOT NULL,
            updated_at   TEXT NOT NULL,
            CHECK (target_minor >= 0)
        )",

        "CREATE TABLE IF NOT EXISTS finance_loans (
            id             INTEGER PRIMARY KEY AUTOINCREMENT,
            number         TEXT NOT NULL UNIQUE,
            lender_name    TEXT NOT NULL,
            loan_date      TEXT NOT NULL,
            principal_minor INTEGER NOT NULL,
            account_id     INTEGER NOT NULL REFERENCES finance_accounts(id),
            note           TEXT,
            status         TEXT NOT NULL DEFAULT 'POSTED',
            finance_tx_id  INTEGER REFERENCES finance_transactions(id),
            created_by     INTEGER REFERENCES users(id),
            created_at     TEXT NOT NULL,
            updated_at     TEXT NOT NULL,
            CHECK (principal_minor > 0),
            CHECK (status IN ('POSTED', 'VOIDED'))
        )",

        "CREATE TABLE IF NOT EXISTS finance_loan_payments (
            id             INTEGER PRIMARY KEY AUTOINCREMENT,
            number         TEXT NOT NULL UNIQUE,
            loan_id        INTEGER NOT NULL REFERENCES finance_loans(id),
            pay_date       TEXT NOT NULL,
            amount_minor   INTEGER NOT NULL,
            account_id     INTEGER NOT NULL REFERENCES finance_accounts(id),
            note           TEXT,
            status         TEXT NOT NULL DEFAULT 'POSTED',
            finance_tx_id  INTEGER REFERENCES finance_transactions(id),
            created_by     INTEGER REFERENCES users(id),
            created_at     TEXT NOT NULL,
            updated_at     TEXT NOT NULL,
            CHECK (amount_minor > 0),
            CHECK (status IN ('POSTED', 'VOIDED'))
        )",

        // Penyesuaian saldo: wajib alasan, immutable, tercatat di audit.
        "CREATE TABLE IF NOT EXISTS finance_adjustments (
            id             INTEGER PRIMARY KEY AUTOINCREMENT,
            number         TEXT NOT NULL UNIQUE,
            adjustment_date TEXT NOT NULL,
            account_id     INTEGER NOT NULL REFERENCES finance_accounts(id),
            direction      TEXT NOT NULL,
            amount_minor   INTEGER NOT NULL,
            reason         TEXT NOT NULL,
            note           TEXT,
            status         TEXT NOT NULL DEFAULT 'POSTED',
            finance_tx_id  INTEGER REFERENCES finance_transactions(id),
            created_by     INTEGER REFERENCES users(id),
            created_at     TEXT NOT NULL,
            CHECK (direction IN ('IN', 'OUT')),
            CHECK (amount_minor > 0),
            CHECK (status IN ('POSTED', 'VOIDED')),
            CHECK (TRIM(reason) <> '')
        )",

        // ---------------------------------------------------------------
        // v10 (S10) — PENGELUARAN
        // Kategori pengeluaran (induk + subkategori) dan dokumen pengeluaran
        // multi-item dengan DP/cicilan. Kas HANYA berkurang lewat tabel
        // `payments` (doc_type = 'EXPENSE') yang ditautkan 1:1 ke
        // finance_transactions — tidak ada jalur kas kedua.
        // ---------------------------------------------------------------
        "CREATE TABLE IF NOT EXISTS finance_categories (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            code       TEXT NOT NULL UNIQUE,
            name       TEXT NOT NULL,
            kind       TEXT NOT NULL DEFAULT 'EXPENSE',
            parent_id  INTEGER REFERENCES finance_categories(id),
            sort_order INTEGER NOT NULL DEFAULT 50,
            status     TEXT NOT NULL DEFAULT 'ACTIVE',
            is_system  INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            CHECK (kind IN ('EXPENSE', 'INCOME', 'CAPITAL', 'OTHER')),
            CHECK (status IN ('ACTIVE', 'INACTIVE')),
            CHECK (is_system IN (0, 1)),
            CHECK (TRIM(name) <> ''),
            CHECK (parent_id IS NULL OR parent_id <> id)
        )",

        "CREATE TABLE IF NOT EXISTS finance_expenses (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            number          TEXT NOT NULL UNIQUE,
            expense_date    TEXT NOT NULL,
            description     TEXT NOT NULL,
            amount_minor    INTEGER NOT NULL,
            expense_class   TEXT NOT NULL DEFAULT 'OPERATING',
            is_itemized     INTEGER NOT NULL DEFAULT 0,
            category_id     INTEGER REFERENCES finance_categories(id),
            subcategory_id  INTEGER REFERENCES finance_categories(id),
            account_id      INTEGER NOT NULL REFERENCES finance_accounts(id),
            party_name      TEXT,
            reference       TEXT,
            notes           TEXT,
            -- Bukti transaksi (opsional) DISIAPKAN; unggah media menyusul
            -- setelah aplikasi dipublikasikan. Belum ada form untuk mengisinya.
            evidence_url    TEXT,
            status          TEXT NOT NULL DEFAULT 'DRAFT',
            submit_token    TEXT UNIQUE,
            created_by      INTEGER REFERENCES users(id),
            created_at      TEXT NOT NULL,
            updated_at      TEXT NOT NULL,
            posted_at       TEXT,
            voided_at       TEXT,
            voided_by       INTEGER REFERENCES users(id),
            void_reason     TEXT,
            CHECK (amount_minor > 0),
            CHECK (expense_class IN ('OPERATING', 'CAPEX', 'PREPAID')),
            CHECK (is_itemized IN (0, 1)),
            CHECK (status IN ('DRAFT', 'POSTED', 'VOIDED')),
            CHECK (TRIM(description) <> ''),
            -- Hanya SATU bentuk: ber-rincian (kategori per item) ATAU berkategori tunggal.
            CHECK (CASE WHEN is_itemized = 1
                        THEN category_id IS NULL AND subcategory_id IS NULL
                        ELSE category_id IS NOT NULL END),
            CHECK (subcategory_id IS NULL OR category_id IS NOT NULL),
            CHECK (status <> 'VOIDED' OR (void_reason IS NOT NULL AND TRIM(void_reason) <> ''))
        )",

        "CREATE TABLE IF NOT EXISTS finance_expense_items (
            id             INTEGER PRIMARY KEY AUTOINCREMENT,
            expense_id     INTEGER NOT NULL REFERENCES finance_expenses(id),
            category_id    INTEGER NOT NULL REFERENCES finance_categories(id),
            subcategory_id INTEGER REFERENCES finance_categories(id),
            description    TEXT,
            amount_minor   INTEGER NOT NULL,
            sort_order     INTEGER NOT NULL DEFAULT 0,
            created_at     TEXT NOT NULL,
            CHECK (amount_minor > 0)
        )",

        "CREATE INDEX IF NOT EXISTS idx_fin_exp_date     ON finance_expenses(expense_date DESC)",
        "CREATE INDEX IF NOT EXISTS idx_fin_exp_status   ON finance_expenses(status)",
        "CREATE INDEX IF NOT EXISTS idx_fin_exp_category ON finance_expenses(category_id)",
        "CREATE INDEX IF NOT EXISTS idx_fin_exp_items_exp ON finance_expense_items(expense_id)",
        "CREATE INDEX IF NOT EXISTS idx_fin_exp_items_cat ON finance_expense_items(category_id)",
        "CREATE INDEX IF NOT EXISTS idx_fin_cat_parent   ON finance_categories(parent_id)",
        "CREATE INDEX IF NOT EXISTS idx_fin_cat_kind     ON finance_categories(kind, status, sort_order)",
        "CREATE INDEX IF NOT EXISTS idx_payments_expense ON payments(doc_type, doc_id, status)",

        "CREATE INDEX IF NOT EXISTS idx_fin_tx_account  ON finance_transactions(account_id, trx_date)",
        "CREATE INDEX IF NOT EXISTS idx_fin_tx_date     ON finance_transactions(trx_date DESC)",
        "CREATE INDEX IF NOT EXISTS idx_fin_tx_type     ON finance_transactions(type)",
        "CREATE INDEX IF NOT EXISTS idx_fin_tx_status   ON finance_transactions(status)",
        "CREATE INDEX IF NOT EXISTS idx_fin_tx_source   ON finance_transactions(source_type, source_id)",
        "CREATE INDEX IF NOT EXISTS idx_fin_capital_own ON finance_capital(owner_name, entry_date)",
        "CREATE INDEX IF NOT EXISTS idx_fin_loan_pay    ON finance_loan_payments(loan_id, pay_date)",
        "CREATE INDEX IF NOT EXISTS idx_fin_adj_acct    ON finance_adjustments(account_id, adjustment_date)",

        // Satu dokumen sumber = tepat satu transaksi kas POSTED (anti pemasukan ganda).
        "CREATE UNIQUE INDEX IF NOT EXISTS idx_fin_tx_source_unique
            ON finance_transactions(source_type, source_id)
            WHERE status = 'POSTED' AND source_id IS NOT NULL AND source_type <> 'TRANSFER'",

        // Dua kaki transfer: satu IN dan satu OUT per grup.
        "CREATE UNIQUE INDEX IF NOT EXISTS idx_fin_transfer_leg
            ON finance_transactions(transfer_group, direction)
            WHERE transfer_group IS NOT NULL AND status = 'POSTED'",

        // Idempotensi berbasis kunci dedupe (token formulir / label deterministik).
        "CREATE UNIQUE INDEX IF NOT EXISTS idx_fin_tx_dedupe
            ON finance_transactions(source_type, COALESCE(source_id, 0), type, dedupe_key)
            WHERE dedupe_key IS NOT NULL AND status <> 'VOIDED'",

        // Akun yang sudah dipakai transaksi tidak boleh dihapus.
        "CREATE TRIGGER IF NOT EXISTS trg_fin_account_no_delete_used
            BEFORE DELETE ON finance_accounts
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Akun sudah dipakai transaksi — nonaktifkan, jangan dihapus')
                WHERE EXISTS (SELECT 1 FROM finance_transactions WHERE account_id = OLD.id)
                   OR EXISTS (SELECT 1 FROM finance_capital WHERE account_id = OLD.id)
                   OR EXISTS (SELECT 1 FROM finance_loans WHERE account_id = OLD.id)
                   OR EXISTS (SELECT 1 FROM finance_loan_payments WHERE account_id = OLD.id)
                   OR EXISTS (SELECT 1 FROM finance_adjustments WHERE account_id = OLD.id);
            END",

        // Transaksi kas: tidak bisa dihapus, POSTED hanya boleh → VOIDED (beralasan),
        // VOIDED bersifat final.
        "CREATE TRIGGER IF NOT EXISTS trg_fin_tx_no_delete
            BEFORE DELETE ON finance_transactions
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Transaksi kas tidak boleh dihapus — gunakan pembatalan (void)');
            END",

        // Transaksi POSTED: identitas & nominal terkunci. Yang masih diizinkan hanya
        // (a) penautan transfer_peer_id SEKALI (NULL → nilai), dan (b) pembatalan (void).
        "CREATE TRIGGER IF NOT EXISTS trg_fin_tx_posted_locked
            BEFORE UPDATE ON finance_transactions
            FOR EACH ROW
            WHEN OLD.status = 'POSTED'
            BEGIN
                SELECT RAISE(ABORT, 'Transaksi yang sudah POSTED hanya boleh dibatalkan (void)')
                WHERE (NEW.status IS NOT OLD.status AND NEW.status IS NOT 'VOIDED')
                   OR NEW.number      IS NOT OLD.number
                   OR NEW.trx_date    IS NOT OLD.trx_date
                   OR NEW.type        IS NOT OLD.type
                   OR NEW.direction   IS NOT OLD.direction
                   OR NEW.amount_minor IS NOT OLD.amount_minor
                   OR NEW.account_id  IS NOT OLD.account_id
                   OR (NEW.transfer_peer_id IS NOT OLD.transfer_peer_id
                       AND OLD.transfer_peer_id IS NOT NULL);
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_fin_tx_voided_final
            BEFORE UPDATE ON finance_transactions
            FOR EACH ROW
            WHEN OLD.status = 'VOIDED'
            BEGIN
                SELECT RAISE(ABORT, 'Transaksi yang sudah dibatalkan bersifat final');
            END",

        // Dokumen modal/penarikan: terkunci setelah POSTED, tidak bisa dihapus.
        // Dokumen modal: identitas & nominal terkunci setelah POSTED; penautan
        // finance_tx_id (NULL → nilai) dan pembatalan tetap diizinkan.
        "CREATE TRIGGER IF NOT EXISTS trg_fin_capital_posted_locked
            BEFORE UPDATE ON finance_capital
            FOR EACH ROW
            WHEN OLD.status = 'POSTED'
            BEGIN
                SELECT RAISE(ABORT, 'Dokumen modal yang sudah POSTED tidak boleh diubah')
                WHERE (NEW.status IS NOT OLD.status AND NEW.status IS NOT 'VOIDED')
                   OR NEW.kind         IS NOT OLD.kind
                   OR NEW.owner_name   IS NOT OLD.owner_name
                   OR NEW.entry_date   IS NOT OLD.entry_date
                   OR NEW.amount_minor IS NOT OLD.amount_minor
                   OR NEW.account_id   IS NOT OLD.account_id
                   OR (NEW.finance_tx_id IS NOT OLD.finance_tx_id
                       AND OLD.finance_tx_id IS NOT NULL);
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_fin_capital_voided_final
            BEFORE UPDATE ON finance_capital
            FOR EACH ROW
            WHEN OLD.status = 'VOIDED'
            BEGIN
                SELECT RAISE(ABORT, 'Dokumen yang sudah dibatalkan bersifat final');
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_fin_capital_no_delete
            BEFORE DELETE ON finance_capital
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Dokumen modal/penarikan tidak boleh dihapus — gunakan pembatalan');
            END",

        // Pinjaman: pokok terkunci bila sudah ada pembayaran; tidak bisa dihapus.
        "CREATE TRIGGER IF NOT EXISTS trg_fin_loan_no_delete
            BEFORE DELETE ON finance_loans
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Pinjaman tidak boleh dihapus — gunakan pembatalan');
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_fin_loan_principal_locked
            BEFORE UPDATE ON finance_loans
            FOR EACH ROW
            WHEN OLD.status = 'POSTED'
            BEGIN
                SELECT RAISE(ABORT, 'Pinjaman yang sudah POSTED tidak boleh diubah nominalnya')
                WHERE NEW.principal_minor IS NOT OLD.principal_minor
                   OR NEW.lender_name     IS NOT OLD.lender_name
                   OR NEW.loan_date       IS NOT OLD.loan_date
                   OR NEW.account_id      IS NOT OLD.account_id
                   OR (NEW.status IS NOT OLD.status AND NEW.status IS NOT 'VOIDED')
                   OR (NEW.finance_tx_id IS NOT OLD.finance_tx_id
                       AND OLD.finance_tx_id IS NOT NULL);
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_fin_loan_payment_locked
            BEFORE UPDATE ON finance_loan_payments
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Pembayaran pinjaman tidak boleh diubah')
                WHERE NEW.loan_id      IS NOT OLD.loan_id
                   OR NEW.pay_date     IS NOT OLD.pay_date
                   OR NEW.amount_minor IS NOT OLD.amount_minor
                   OR NEW.account_id   IS NOT OLD.account_id
                   OR NEW.status       IS NOT OLD.status
                   OR (NEW.finance_tx_id IS NOT OLD.finance_tx_id
                       AND OLD.finance_tx_id IS NOT NULL);
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_fin_loan_payment_no_delete
            BEFORE DELETE ON finance_loan_payments
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Pembayaran pinjaman tidak boleh dihapus');
            END",

        // Penyesuaian saldo: immutable (koreksi = penyesuaian baru).
        "CREATE TRIGGER IF NOT EXISTS trg_fin_adjustment_no_update
            BEFORE UPDATE ON finance_adjustments
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Penyesuaian saldo bersifat immutable — buat penyesuaian baru')
                WHERE NEW.number          IS NOT OLD.number
                   OR NEW.adjustment_date IS NOT OLD.adjustment_date
                   OR NEW.account_id      IS NOT OLD.account_id
                   OR NEW.direction       IS NOT OLD.direction
                   OR NEW.amount_minor    IS NOT OLD.amount_minor
                   OR NEW.reason          IS NOT OLD.reason
                   OR NEW.status          IS NOT OLD.status
                   OR (NEW.finance_tx_id IS NOT OLD.finance_tx_id
                       AND OLD.finance_tx_id IS NOT NULL);
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_fin_adjustment_no_delete
            BEFORE DELETE ON finance_adjustments
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Penyesuaian saldo tidak boleh dihapus');
            END",

        // ---------------- v10 (S10) — penjagaan pengeluaran ----------------

        // Kategori: kode tidak berubah, induk harus kategori utama, jenis sama,
        // yang sudah dipakai tidak boleh dihapus / dipindah induk.
        "CREATE TRIGGER IF NOT EXISTS trg_fin_cat_code_locked
            BEFORE UPDATE ON finance_categories
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Kode kategori tidak boleh diubah')
                WHERE NEW.code IS NOT OLD.code;
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_fin_cat_parent_guard_insert
            BEFORE INSERT ON finance_categories
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Induk kategori tidak ditemukan')
                WHERE NEW.parent_id IS NOT NULL
                  AND NOT EXISTS (SELECT 1 FROM finance_categories WHERE id = NEW.parent_id);

                SELECT RAISE(ABORT, 'Induk kategori harus kategori utama (bukan subkategori)')
                WHERE NEW.parent_id IS NOT NULL
                  AND (SELECT parent_id FROM finance_categories WHERE id = NEW.parent_id) IS NOT NULL;

                SELECT RAISE(ABORT, 'Jenis subkategori harus sama dengan induknya')
                WHERE NEW.parent_id IS NOT NULL
                  AND (SELECT kind FROM finance_categories WHERE id = NEW.parent_id) IS NOT NEW.kind;
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_fin_cat_parent_guard_update
            BEFORE UPDATE ON finance_categories
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Induk kategori tidak ditemukan')
                WHERE NEW.parent_id IS NOT NULL
                  AND NOT EXISTS (SELECT 1 FROM finance_categories WHERE id = NEW.parent_id);

                SELECT RAISE(ABORT, 'Induk kategori harus kategori utama (bukan subkategori)')
                WHERE NEW.parent_id IS NOT NULL
                  AND (SELECT parent_id FROM finance_categories WHERE id = NEW.parent_id) IS NOT NULL;

                SELECT RAISE(ABORT, 'Jenis subkategori harus sama dengan induknya')
                WHERE NEW.parent_id IS NOT NULL
                  AND (SELECT kind FROM finance_categories WHERE id = NEW.parent_id) IS NOT NEW.kind;

                SELECT RAISE(ABORT, 'Kategori yang sudah dipakai tidak boleh dipindah induk')
                WHERE NEW.parent_id IS NOT OLD.parent_id
                  AND (EXISTS (SELECT 1 FROM finance_expenses
                                WHERE category_id = OLD.id OR subcategory_id = OLD.id)
                       OR EXISTS (SELECT 1 FROM finance_expense_items
                                   WHERE category_id = OLD.id OR subcategory_id = OLD.id));

                SELECT RAISE(ABORT, 'Jenis kategori yang sudah dipakai tidak boleh diubah')
                WHERE NEW.kind IS NOT OLD.kind
                  AND (EXISTS (SELECT 1 FROM finance_expenses
                                WHERE category_id = OLD.id OR subcategory_id = OLD.id)
                       OR EXISTS (SELECT 1 FROM finance_expense_items
                                   WHERE category_id = OLD.id OR subcategory_id = OLD.id));
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_fin_cat_no_delete_used
            BEFORE DELETE ON finance_categories
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Kategori sudah dipakai — nonaktifkan, jangan dihapus')
                WHERE EXISTS (SELECT 1 FROM finance_expenses
                               WHERE category_id = OLD.id OR subcategory_id = OLD.id)
                   OR EXISTS (SELECT 1 FROM finance_expense_items
                               WHERE category_id = OLD.id OR subcategory_id = OLD.id)
                   OR EXISTS (SELECT 1 FROM finance_categories WHERE parent_id = OLD.id);
            END",

        // Dokumen pengeluaran: tidak bisa dihapus, POSTED hanya boleh → VOIDED,
        // VOIDED final, dan tidak boleh dibatalkan bila sudah ada pembayaran POSTED.
        "CREATE TRIGGER IF NOT EXISTS trg_fin_exp_no_delete
            BEFORE DELETE ON finance_expenses
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Pengeluaran tidak boleh dihapus — gunakan pembatalan (void)');
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_fin_exp_posted_locked
            BEFORE UPDATE ON finance_expenses
            FOR EACH ROW
            WHEN OLD.status = 'POSTED'
            BEGIN
                SELECT RAISE(ABORT, 'Pengeluaran yang sudah POSTED hanya boleh dibatalkan (void)')
                WHERE NEW.number         IS NOT OLD.number
                   OR NEW.expense_date   IS NOT OLD.expense_date
                   OR NEW.description    IS NOT OLD.description
                   OR NEW.amount_minor   IS NOT OLD.amount_minor
                   OR NEW.expense_class  IS NOT OLD.expense_class
                   OR NEW.is_itemized    IS NOT OLD.is_itemized
                   OR NEW.category_id    IS NOT OLD.category_id
                   OR NEW.subcategory_id IS NOT OLD.subcategory_id
                   OR NEW.account_id     IS NOT OLD.account_id
                   OR NEW.party_name     IS NOT OLD.party_name
                   OR NEW.reference      IS NOT OLD.reference
                   OR NEW.submit_token   IS NOT OLD.submit_token
                   OR (NEW.status IS NOT OLD.status AND NEW.status IS NOT 'VOIDED');
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_fin_exp_voided_final
            BEFORE UPDATE ON finance_expenses
            FOR EACH ROW
            WHEN OLD.status = 'VOIDED'
            BEGIN
                SELECT RAISE(ABORT, 'Pengeluaran yang sudah dibatalkan bersifat final');
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_fin_exp_void_guard
            BEFORE UPDATE ON finance_expenses
            FOR EACH ROW
            WHEN OLD.status = 'POSTED' AND NEW.status = 'VOIDED'
            BEGIN
                SELECT RAISE(ABORT, 'Pengeluaran yang sudah punya pembayaran tidak bisa dibatalkan — batalkan pembayarannya dulu')
                WHERE EXISTS (SELECT 1 FROM payments p
                               WHERE p.doc_type = 'EXPENSE' AND p.doc_id = OLD.id
                                 AND p.status = 'POSTED');
            END",

        // Pengeluaran ber-rincian harus dibuat sebagai DRAF lalu diposting, supaya
        // invarian "Σ item = nilai transaksi" bisa diperiksa database saat POSTING.
        "CREATE TRIGGER IF NOT EXISTS trg_fin_exp_insert_itemized_guard
            BEFORE INSERT ON finance_expenses
            FOR EACH ROW
            WHEN NEW.status = 'POSTED' AND NEW.is_itemized = 1
            BEGIN
                SELECT RAISE(ABORT, 'Pengeluaran ber-rincian harus disimpan sebagai draf lalu diposting');
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_fin_exp_post_guard
            BEFORE UPDATE ON finance_expenses
            FOR EACH ROW
            WHEN OLD.status = 'DRAFT' AND NEW.status = 'POSTED'
            BEGIN
                SELECT RAISE(ABORT, 'Total rincian harus sama dengan nilai transaksi')
                WHERE NEW.is_itemized = 1
                  AND NEW.amount_minor IS NOT (SELECT COALESCE(SUM(amount_minor), 0)
                                                 FROM finance_expense_items
                                                WHERE expense_id = OLD.id);

                SELECT RAISE(ABORT, 'Kategori wajib dipilih untuk pengeluaran tanpa rincian')
                WHERE NEW.is_itemized = 0 AND NEW.category_id IS NULL;
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_fin_exp_sub_guard_insert
            BEFORE INSERT ON finance_expenses
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Kategori pengeluaran harus berkategori EXPENSE')
                WHERE NEW.category_id IS NOT NULL
                  AND (SELECT kind FROM finance_categories WHERE id = NEW.category_id) IS NOT 'EXPENSE';

                SELECT RAISE(ABORT, 'Subkategori pengeluaran harus berkategori EXPENSE')
                WHERE NEW.subcategory_id IS NOT NULL
                  AND (SELECT kind FROM finance_categories WHERE id = NEW.subcategory_id) IS NOT 'EXPENSE';

                SELECT RAISE(ABORT, 'Subkategori tidak sesuai dengan kategori')
                WHERE NEW.subcategory_id IS NOT NULL
                  AND (SELECT parent_id FROM finance_categories WHERE id = NEW.subcategory_id)
                      IS NOT NEW.category_id;
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_fin_exp_sub_guard_update
            BEFORE UPDATE ON finance_expenses
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Kategori pengeluaran harus berkategori EXPENSE')
                WHERE NEW.category_id IS NOT NULL
                  AND (SELECT kind FROM finance_categories WHERE id = NEW.category_id) IS NOT 'EXPENSE';

                SELECT RAISE(ABORT, 'Subkategori pengeluaran harus berkategori EXPENSE')
                WHERE NEW.subcategory_id IS NOT NULL
                  AND (SELECT kind FROM finance_categories WHERE id = NEW.subcategory_id) IS NOT 'EXPENSE';

                SELECT RAISE(ABORT, 'Subkategori tidak sesuai dengan kategori')
                WHERE NEW.subcategory_id IS NOT NULL
                  AND (SELECT parent_id FROM finance_categories WHERE id = NEW.subcategory_id)
                      IS NOT NEW.category_id;
            END",

        // Rincian: hanya pada dokumen DRAF, total tidak boleh melebihi header,
        // kategori/subkategori harus sah. Setelah POSTED rincian tidak bisa diubah.
        "CREATE TRIGGER IF NOT EXISTS trg_fin_exp_item_insert_guard
            BEFORE INSERT ON finance_expense_items
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Rincian hanya boleh ditambahkan pada pengeluaran draf')
                WHERE (SELECT status FROM finance_expenses WHERE id = NEW.expense_id) IS NOT 'DRAFT';

                SELECT RAISE(ABORT, 'Total rincian melebihi nilai transaksi')
                WHERE NEW.amount_minor + (SELECT COALESCE(SUM(amount_minor), 0)
                                            FROM finance_expense_items
                                           WHERE expense_id = NEW.expense_id)
                      > (SELECT amount_minor FROM finance_expenses WHERE id = NEW.expense_id);

                SELECT RAISE(ABORT, 'Kategori rincian harus berkategori EXPENSE')
                WHERE (SELECT kind FROM finance_categories WHERE id = NEW.category_id) IS NOT 'EXPENSE';

                SELECT RAISE(ABORT, 'Subkategori rincian tidak sesuai dengan kategori')
                WHERE NEW.subcategory_id IS NOT NULL
                  AND (SELECT parent_id FROM finance_categories WHERE id = NEW.subcategory_id)
                      IS NOT NEW.category_id;
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_fin_exp_item_no_update
            BEFORE UPDATE ON finance_expense_items
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Rincian pengeluaran tidak boleh diubah — koreksi lewat void + dokumen baru')
                WHERE (SELECT status FROM finance_expenses WHERE id = OLD.expense_id) IS NOT 'DRAFT';
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_fin_exp_item_no_delete
            BEFORE DELETE ON finance_expense_items
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Rincian pengeluaran tidak boleh dihapus — koreksi lewat void + dokumen baru')
                WHERE (SELECT status FROM finance_expenses WHERE id = OLD.expense_id) IS NOT 'DRAFT';
            END",

        // Pembayaran pengeluaran: OUT, hanya untuk dokumen POSTED, tidak boleh
        // melebihi sisa, dan satu pembayaran tidak boleh DIPINDAH ke transaksi kas lain.
        "CREATE TRIGGER IF NOT EXISTS trg_payments_expense_guard
            BEFORE INSERT ON payments
            FOR EACH ROW
            WHEN NEW.doc_type = 'EXPENSE'
            BEGIN
                SELECT RAISE(ABORT, 'Pembayaran pengeluaran harus berupa uang keluar (OUT)')
                WHERE NEW.direction IS NOT 'OUT';

                SELECT RAISE(ABORT, 'Pengeluaran sumber pembayaran tidak ditemukan')
                WHERE NOT EXISTS (SELECT 1 FROM finance_expenses WHERE id = NEW.doc_id);

                SELECT RAISE(ABORT, 'Pembayaran hanya untuk pengeluaran yang sudah POSTED')
                WHERE (SELECT status FROM finance_expenses WHERE id = NEW.doc_id) IS NOT 'POSTED';

                SELECT RAISE(ABORT, 'Pembayaran melebihi sisa pengeluaran')
                WHERE NEW.amount_minor + (SELECT COALESCE(SUM(amount_minor), 0)
                                            FROM payments
                                           WHERE doc_type = 'EXPENSE' AND doc_id = NEW.doc_id
                                             AND status = 'POSTED')
                      > (SELECT amount_minor FROM finance_expenses WHERE id = NEW.doc_id);
            END",

        payments_tx_link_once_sql(),

        // Akun yang dipakai pengeluaran/pembayarannya tidak boleh dihapus.
        "CREATE TRIGGER IF NOT EXISTS trg_fin_account_no_delete_expense
            BEFORE DELETE ON finance_accounts
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Akun sudah dipakai pengeluaran — nonaktifkan, jangan dihapus')
                WHERE EXISTS (SELECT 1 FROM finance_expenses WHERE account_id = OLD.id)
                   OR EXISTS (SELECT 1 FROM payments
                               WHERE doc_type = 'EXPENSE' AND account_id = OLD.id);
            END",

        // ---------------------------------------------------------------
        // v11 (S11) — MARKETPLACE (Shopee & TikTok Shop)
        // Lapisan SUMBER/INTEGRASI, bukan sistem penjualan kedua:
        //  · impor masuk ke `sales_orders` yang SAMA (channel SHOPEE/TIKTOKSHOP)
        //  · pencairan = `payments` doc_type SETTLEMENT (IN) → satu transaksi kas
        //  · `received_net` TIDAK disimpan (diturunkan dari payments POSTED)
        // ---------------------------------------------------------------
        "CREATE TABLE IF NOT EXISTS marketplace_sku_maps (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            channel         TEXT NOT NULL,
            marketplace_sku TEXT NOT NULL,
            sku_id          INTEGER NOT NULL REFERENCES skus(id),
            note            TEXT,
            created_by      INTEGER REFERENCES users(id),
            created_at      TEXT NOT NULL,
            updated_at      TEXT NOT NULL,
            CHECK (channel IN ('SHOPEE', 'TIKTOKSHOP')),
            CHECK (TRIM(marketplace_sku) <> ''),
            UNIQUE (channel, marketplace_sku)
        )",

        "CREATE TABLE IF NOT EXISTS marketplace_import_batches (
            id                 INTEGER PRIMARY KEY AUTOINCREMENT,
            number             TEXT NOT NULL UNIQUE,
            channel            TEXT NOT NULL,
            kind               TEXT NOT NULL,
            file_name          TEXT NOT NULL,
            file_sha256        TEXT,
            file_size          INTEGER NOT NULL DEFAULT 0,
            headers_json       TEXT,
            column_map_json    TEXT,
            row_count          INTEGER NOT NULL DEFAULT 0,
            ready_count        INTEGER NOT NULL DEFAULT 0,
            need_mapping_count INTEGER NOT NULL DEFAULT 0,
            duplicate_count    INTEGER NOT NULL DEFAULT 0,
            error_count        INTEGER NOT NULL DEFAULT 0,
            imported_count     INTEGER NOT NULL DEFAULT 0,
            status             TEXT NOT NULL DEFAULT 'STAGING',
            reference          TEXT,
            period_start       TEXT,
            period_end         TEXT,
            note               TEXT,
            created_by         INTEGER REFERENCES users(id),
            created_at         TEXT NOT NULL,
            validated_at       TEXT,
            confirmed_at       TEXT,
            -- v18: 'LIVE' = impor biasa, 'HISTORICAL' = impor penjualan historis
            -- (dipilih operator saat konfirmasi; tanpa CHECK agar kolom bisa ditambah
            -- ke database lama lewat ALTER; nilainya divalidasi di aplikasi).
            import_mode        TEXT NOT NULL DEFAULT 'LIVE',
            CHECK (channel IN ('SHOPEE', 'TIKTOKSHOP')),
            CHECK (kind IN ('ORDER', 'SETTLEMENT')),
            CHECK (status IN ('STAGING', 'VALIDATED', 'IMPORTED', 'PARTIAL', 'CANCELLED')),
            CHECK (row_count >= 0)
        )",

        "CREATE TABLE IF NOT EXISTS marketplace_import_rows (
            id                     INTEGER PRIMARY KEY AUTOINCREMENT,
            batch_id               INTEGER NOT NULL REFERENCES marketplace_import_batches(id),
            row_no                 INTEGER NOT NULL,
            raw_json               TEXT,
            external_order_id      TEXT,
            order_date             TEXT,
            status_raw             TEXT,
            mapped_status          TEXT,
            -- v18: tanggal peristiwa asli Shopee (dari file) + jumlah barang diretur.
            ship_date              TEXT,
            complete_date          TEXT,
            returned_qty           INTEGER NOT NULL DEFAULT 0,
            customer_name          TEXT,
            marketplace_sku        TEXT,
            product_name           TEXT,
            variant_name           TEXT,
            qty                    INTEGER,
            price_minor            INTEGER,
            discount_minor         INTEGER NOT NULL DEFAULT 0,
            shipping_minor         INTEGER NOT NULL DEFAULT 0,
            line_total_minor       INTEGER,
            settlement_ref         TEXT,
            gross_minor            INTEGER,
            admin_fee_minor        INTEGER NOT NULL DEFAULT 0,
            service_fee_minor      INTEGER NOT NULL DEFAULT 0,
            promo_fee_minor        INTEGER NOT NULL DEFAULT 0,
            affiliate_fee_minor    INTEGER NOT NULL DEFAULT 0,
            other_deduction_minor  INTEGER NOT NULL DEFAULT 0,
            refund_minor           INTEGER NOT NULL DEFAULT 0,
            net_minor              INTEGER,
            sales_order_id         INTEGER REFERENCES sales_orders(id),
            sales_order_item_id    INTEGER REFERENCES sales_order_items(id),
            match_status           TEXT NOT NULL DEFAULT 'STAGING',
            message                TEXT,
            created_at             TEXT NOT NULL,
            CHECK (match_status IN ('STAGING', 'READY', 'NEED_MAPPING', 'DUPLICATE',
                                    'STATUS_CHANGED', 'CANCELLATION', 'REFUND_FLAG',
                                    'ERROR', 'IMPORTED', 'SKIPPED'))
        )",

        "CREATE TABLE IF NOT EXISTS marketplace_settlements (
            id                      INTEGER PRIMARY KEY AUTOINCREMENT,
            number                  TEXT NOT NULL UNIQUE,
            channel                 TEXT NOT NULL,
            reference               TEXT NOT NULL,
            settlement_date         TEXT NOT NULL,
            period_start            TEXT,
            period_end              TEXT,
            gross_sales_minor       INTEGER NOT NULL DEFAULT 0,
            voucher_discount_minor  INTEGER NOT NULL DEFAULT 0,
            admin_fee_minor         INTEGER NOT NULL DEFAULT 0,
            service_fee_minor       INTEGER NOT NULL DEFAULT 0,
            promo_fee_minor         INTEGER NOT NULL DEFAULT 0,
            affiliate_fee_minor     INTEGER NOT NULL DEFAULT 0,
            other_deduction_minor   INTEGER NOT NULL DEFAULT 0,
            refund_minor            INTEGER NOT NULL DEFAULT 0,
            adjustment_minor        INTEGER NOT NULL DEFAULT 0,
            net_settlement_minor    INTEGER NOT NULL,
            reported_net_minor      INTEGER,
            fees_from_file          INTEGER NOT NULL DEFAULT 0,
            note                    TEXT,
            batch_id                INTEGER REFERENCES marketplace_import_batches(id),
            created_by              INTEGER REFERENCES users(id),
            created_at              TEXT NOT NULL,
            updated_at              TEXT NOT NULL,
            CHECK (channel IN ('SHOPEE', 'TIKTOKSHOP')),
            CHECK (gross_sales_minor >= 0 AND voucher_discount_minor >= 0
                   AND admin_fee_minor >= 0 AND service_fee_minor >= 0
                   AND promo_fee_minor >= 0 AND affiliate_fee_minor >= 0
                   AND other_deduction_minor >= 0 AND refund_minor >= 0),
            CHECK (fees_from_file IN (0, 1)),
            -- Nilai bersih = penjualan − seluruh potongan + penyesuaian (tidak dikarang).
            CHECK (net_settlement_minor = gross_sales_minor - voucher_discount_minor
                                        - admin_fee_minor - service_fee_minor
                                        - promo_fee_minor - affiliate_fee_minor
                                        - other_deduction_minor - refund_minor
                                        + adjustment_minor),
            UNIQUE (channel, reference)
        )",

        "CREATE TABLE IF NOT EXISTS marketplace_settlement_lines (
            id                     INTEGER PRIMARY KEY AUTOINCREMENT,
            settlement_id          INTEGER NOT NULL REFERENCES marketplace_settlements(id),
            external_order_id      TEXT,
            sales_order_id         INTEGER REFERENCES sales_orders(id),
            gross_minor            INTEGER NOT NULL DEFAULT 0,
            voucher_discount_minor INTEGER NOT NULL DEFAULT 0,
            admin_fee_minor        INTEGER NOT NULL DEFAULT 0,
            service_fee_minor      INTEGER NOT NULL DEFAULT 0,
            promo_fee_minor        INTEGER NOT NULL DEFAULT 0,
            affiliate_fee_minor    INTEGER NOT NULL DEFAULT 0,
            other_deduction_minor  INTEGER NOT NULL DEFAULT 0,
            refund_minor           INTEGER NOT NULL DEFAULT 0,
            adjustment_minor       INTEGER NOT NULL DEFAULT 0,
            net_minor              INTEGER NOT NULL DEFAULT 0,
            created_at             TEXT NOT NULL,
            CHECK (gross_minor >= 0 AND voucher_discount_minor >= 0 AND admin_fee_minor >= 0
                   AND service_fee_minor >= 0 AND promo_fee_minor >= 0 AND affiliate_fee_minor >= 0
                   AND other_deduction_minor >= 0 AND refund_minor >= 0),
            CHECK (net_minor = gross_minor - voucher_discount_minor - admin_fee_minor
                                - service_fee_minor - promo_fee_minor - affiliate_fee_minor
                                - other_deduction_minor - refund_minor + adjustment_minor)
        )",

        "CREATE INDEX IF NOT EXISTS idx_mkt_batch_channel   ON marketplace_import_batches(channel, kind, created_at DESC)",
        "CREATE INDEX IF NOT EXISTS idx_mkt_batch_status    ON marketplace_import_batches(status)",
        "CREATE INDEX IF NOT EXISTS idx_mkt_rows_batch      ON marketplace_import_rows(batch_id, row_no)",
        "CREATE INDEX IF NOT EXISTS idx_mkt_rows_status     ON marketplace_import_rows(match_status)",
        "CREATE INDEX IF NOT EXISTS idx_mkt_rows_external   ON marketplace_import_rows(external_order_id)",
        "CREATE INDEX IF NOT EXISTS idx_mkt_settle_channel  ON marketplace_settlements(channel, settlement_date DESC)",
        "CREATE INDEX IF NOT EXISTS idx_mkt_settle_batch    ON marketplace_settlements(batch_id)",
        "CREATE INDEX IF NOT EXISTS idx_mkt_lines_settle    ON marketplace_settlement_lines(settlement_id)",
        "CREATE INDEX IF NOT EXISTS idx_mkt_lines_order     ON marketplace_settlement_lines(external_order_id)",
        "CREATE INDEX IF NOT EXISTS idx_mkt_sku_map_channel ON marketplace_sku_maps(channel)",

        // Satu refund MARKETPLACE per (settlement, order) — potongan tidak dicatat dua kali.
        "CREATE UNIQUE INDEX IF NOT EXISTS idx_refund_settlement_unique
            ON sales_refunds(settlement_id, order_id)
            WHERE settlement_id IS NOT NULL AND status <> 'CANCELLED'",

        // Pencairan bertahap: satu penerimaan = satu baris payments (SETTLEMENT).
        "CREATE INDEX IF NOT EXISTS idx_payments_settlement ON payments(doc_type, doc_id, status)",

        // Riwayat impor tidak boleh diubah setelah dikonfirmasi.
        "CREATE TRIGGER IF NOT EXISTS trg_mkt_batch_confirmed_locked
            BEFORE UPDATE ON marketplace_import_batches
            FOR EACH ROW
            WHEN OLD.status IN ('IMPORTED', 'PARTIAL', 'CANCELLED')
            BEGIN
                SELECT RAISE(ABORT, 'Riwayat impor yang sudah selesai bersifat final')
                WHERE NEW.number    IS NOT OLD.number
                   OR NEW.channel   IS NOT OLD.channel
                   OR NEW.kind      IS NOT OLD.kind
                   OR NEW.file_name IS NOT OLD.file_name
                   OR NEW.file_sha256 IS NOT OLD.file_sha256
                   OR NEW.status    IS NOT OLD.status;
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_mkt_batch_no_delete
            BEFORE DELETE ON marketplace_import_batches
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Riwayat impor tidak boleh dihapus');
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_mkt_rows_no_delete_confirmed
            BEFORE DELETE ON marketplace_import_rows
            FOR EACH ROW
            WHEN (SELECT status FROM marketplace_import_batches WHERE id = OLD.batch_id)
                 IN ('IMPORTED', 'PARTIAL')
            BEGIN
                SELECT RAISE(ABORT, 'Baris impor yang sudah dikonfirmasi tidak boleh dihapus');
            END",

        // Settlement: identitas & nominal terkunci setelah ada pencairan.
        "CREATE TRIGGER IF NOT EXISTS trg_mkt_settle_locked_after_payout
            BEFORE UPDATE ON marketplace_settlements
            FOR EACH ROW
            WHEN EXISTS (SELECT 1 FROM payments p
                          WHERE p.doc_type = 'SETTLEMENT' AND p.doc_id = OLD.id AND p.status = 'POSTED')
            BEGIN
                SELECT RAISE(ABORT, 'Settlement yang sudah punya pencairan tidak boleh diubah nominalnya')
                WHERE NEW.channel            IS NOT OLD.channel
                   OR NEW.reference          IS NOT OLD.reference
                   OR NEW.settlement_date    IS NOT OLD.settlement_date
                   OR NEW.gross_sales_minor  IS NOT OLD.gross_sales_minor
                   OR NEW.net_settlement_minor IS NOT OLD.net_settlement_minor
                   OR NEW.refund_minor       IS NOT OLD.refund_minor;
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_mkt_settle_no_delete_paid
            BEFORE DELETE ON marketplace_settlements
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Settlement yang sudah punya pencairan tidak boleh dihapus')
                WHERE EXISTS (SELECT 1 FROM payments p
                               WHERE p.doc_type = 'SETTLEMENT' AND p.doc_id = OLD.id);
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_mkt_lines_no_update
            BEFORE UPDATE ON marketplace_settlement_lines
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Rincian settlement bersifat immutable');
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_mkt_lines_no_delete
            BEFORE DELETE ON marketplace_settlement_lines
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Rincian settlement tidak boleh dihapus');
            END",

        // Pembayaran pencairan: IN, hanya untuk settlement yang ada, dan tidak melebihi net.
        "CREATE TRIGGER IF NOT EXISTS trg_payments_settlement_guard
            BEFORE INSERT ON payments
            FOR EACH ROW
            WHEN NEW.doc_type = 'SETTLEMENT'
            BEGIN
                SELECT RAISE(ABORT, 'Pencairan harus berupa uang masuk (IN)')
                WHERE NEW.direction IS NOT 'IN';

                SELECT RAISE(ABORT, 'Settlement sumber pencairan tidak ditemukan')
                WHERE NOT EXISTS (SELECT 1 FROM marketplace_settlements WHERE id = NEW.doc_id);
            END",

        // Peta SKU marketplace tidak boleh menunjuk SKU yang nonaktif? (dijaga aplikasi).
        "CREATE TRIGGER IF NOT EXISTS trg_mkt_sku_map_no_delete_used
            BEFORE DELETE ON marketplace_sku_maps
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Pemetaan SKU tidak dihapus — ubah ke SKU lain bila perlu');
            END",

        // ---------------------------------------------------------------
        // v12 (S12) — ADVERTISING (impor laporan performa & biaya)
        // HANYA ANALISIS & REKONSILIASI: tidak pernah membuat pengeluaran,
        // tidak pernah menambah omzet. Biaya iklan tetap dicatat manual di S10.
        // ---------------------------------------------------------------
        "CREATE TABLE IF NOT EXISTS ads_import_batches (
            id                     INTEGER PRIMARY KEY AUTOINCREMENT,
            number                 TEXT NOT NULL UNIQUE,
            platform               TEXT NOT NULL,
            report_kind            TEXT NOT NULL,
            file_name              TEXT NOT NULL,
            file_sha256            TEXT,
            file_size              INTEGER NOT NULL DEFAULT 0,
            headers_json           TEXT,
            column_map_json        TEXT,
            period_start           TEXT,
            period_end             TEXT,
            row_count              INTEGER NOT NULL DEFAULT 0,
            valid_count            INTEGER NOT NULL DEFAULT 0,
            warning_count          INTEGER NOT NULL DEFAULT 0,
            error_count            INTEGER NOT NULL DEFAULT 0,
            duplicate_count        INTEGER NOT NULL DEFAULT 0,
            matched_count          INTEGER NOT NULL DEFAULT 0,
            impressions            INTEGER NOT NULL DEFAULT 0,
            clicks                 INTEGER NOT NULL DEFAULT 0,
            attributed_orders      INTEGER NOT NULL DEFAULT 0,
            attributed_units       INTEGER NOT NULL DEFAULT 0,
            attributed_sales_minor INTEGER NOT NULL DEFAULT 0,
            spend_minor            INTEGER NOT NULL DEFAULT 0,
            status                 TEXT NOT NULL DEFAULT 'STAGING',
            note                   TEXT,
            created_by             INTEGER REFERENCES users(id),
            created_at             TEXT NOT NULL,
            validated_at           TEXT,
            confirmed_at           TEXT,
            CHECK (platform IN ('SHOPEE', 'TIKTOK')),
            CHECK (report_kind IN ('PERFORMANCE', 'COST')),
            CHECK (status IN ('STAGING', 'VALIDATED', 'IMPORTED', 'CANCELLED')),
            CHECK (row_count >= 0 AND spend_minor >= 0 AND attributed_sales_minor >= 0)
        )",

        "CREATE TABLE IF NOT EXISTS ads_import_rows (
            id                     INTEGER PRIMARY KEY AUTOINCREMENT,
            batch_id               INTEGER NOT NULL REFERENCES ads_import_batches(id),
            row_no                 INTEGER NOT NULL,
            raw_json               TEXT,
            report_date            TEXT,
            campaign_name          TEXT,
            campaign_key           TEXT,
            product_name           TEXT,
            sku                    TEXT,
            product_key            TEXT,
            impressions            INTEGER,
            clicks                 INTEGER,
            attributed_orders      INTEGER,
            attributed_units       INTEGER,
            attributed_sales_minor INTEGER,
            spend_minor            INTEGER,
            roas                   REAL,
            validation_status      TEXT NOT NULL DEFAULT 'PENDING',
            match_status           TEXT NOT NULL DEFAULT 'NEW',
            matched_expense_id     INTEGER REFERENCES finance_expenses(id),
            message                TEXT,
            created_at             TEXT NOT NULL,
            CHECK (validation_status IN ('PENDING', 'VALID', 'WARNING', 'ERROR', 'DUPLICATE', 'SKIPPED')),
            CHECK (match_status IN ('NEW', 'MATCHED_EXPENSE', 'UNMATCHED', 'DUPLICATE', 'SKIPPED')),
            UNIQUE (batch_id, row_no)
        )",

        "CREATE INDEX IF NOT EXISTS idx_ads_batch_platform ON ads_import_batches(platform, report_kind, created_at DESC)",
        "CREATE INDEX IF NOT EXISTS idx_ads_batch_status   ON ads_import_batches(status)",
        "CREATE INDEX IF NOT EXISTS idx_ads_rows_batch     ON ads_import_rows(batch_id, row_no)",
        "CREATE INDEX IF NOT EXISTS idx_ads_rows_date      ON ads_import_rows(report_date)",
        "CREATE INDEX IF NOT EXISTS idx_ads_rows_status    ON ads_import_rows(validation_status, match_status)",

        // Riwayat impor iklan: final setelah dikonfirmasi, tidak bisa dihapus.
        "CREATE TRIGGER IF NOT EXISTS trg_ads_batch_confirmed_locked
            BEFORE UPDATE ON ads_import_batches
            FOR EACH ROW
            WHEN OLD.status IN ('IMPORTED', 'CANCELLED')
            BEGIN
                SELECT RAISE(ABORT, 'Riwayat impor iklan yang sudah selesai bersifat final')
                WHERE NEW.number      IS NOT OLD.number
                   OR NEW.platform    IS NOT OLD.platform
                   OR NEW.report_kind IS NOT OLD.report_kind
                   OR NEW.file_name   IS NOT OLD.file_name
                   OR NEW.file_sha256 IS NOT OLD.file_sha256
                   OR NEW.status      IS NOT OLD.status;
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_ads_batch_no_delete
            BEFORE DELETE ON ads_import_batches
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Riwayat impor iklan tidak boleh dihapus');
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_ads_rows_no_delete_confirmed
            BEFORE DELETE ON ads_import_rows
            FOR EACH ROW
            WHEN (SELECT status FROM ads_import_batches WHERE id = OLD.batch_id) IN ('IMPORTED')
            BEGIN
                SELECT RAISE(ABORT, 'Baris impor iklan yang sudah dikonfirmasi tidak boleh dihapus');
            END",

        // ---------------------------------------------------------------
        // v13 — Sampah Data (Recycle Bin)
        //
        // SATU tabel untuk seluruh jenis data yang boleh dihapus. Baris aktif
        // tetap tinggal di tabelnya masing-masing (tidak ada kolom baru di sana),
        // sehingga tidak ada query modul lain yang berubah. Yang disimpan di sini:
        // potret JSON lengkap (induk + anak) + metadata penghapusan.
        // ---------------------------------------------------------------
        "CREATE TABLE IF NOT EXISTS trash_items (
            id                INTEGER PRIMARY KEY AUTOINCREMENT,
            entity            TEXT NOT NULL,
            entity_label      TEXT NOT NULL,
            module            TEXT NOT NULL,
            module_label      TEXT NOT NULL,
            table_name        TEXT NOT NULL,
            entity_id         INTEGER NOT NULL,
            label             TEXT NOT NULL,
            reference         TEXT,
            summary           TEXT,
            amount_minor      INTEGER,
            record_created_at TEXT,
            payload           TEXT,
            child_count       INTEGER NOT NULL DEFAULT 0,
            status            TEXT NOT NULL DEFAULT 'TRASHED',
            deleted_at        TEXT NOT NULL,
            deleted_by        INTEGER REFERENCES users(id),
            deleted_by_name   TEXT,
            reason            TEXT,
            purge_after       TEXT NOT NULL,
            restored_at       TEXT,
            restored_by       INTEGER REFERENCES users(id),
            restored_by_name  TEXT,
            purged_at         TEXT,
            purge_mode        TEXT,
            purge_note        TEXT,
            purge_checked_at  TEXT,
            created_at        TEXT NOT NULL,
            CHECK (status IN ('TRASHED', 'RESTORED', 'PURGED')),
            CHECK (purge_mode IS NULL OR purge_mode IN ('AUTO', 'MANUAL'))
        )",

        "CREATE INDEX IF NOT EXISTS idx_trash_status_due ON trash_items(status, purge_after)",
        "CREATE INDEX IF NOT EXISTS idx_trash_entity     ON trash_items(entity, entity_id)",
        "CREATE INDEX IF NOT EXISTS idx_trash_deleted    ON trash_items(deleted_at)",

        // Satu data hanya boleh punya SATU entri sampah aktif (cegah dobel).
        "CREATE UNIQUE INDEX IF NOT EXISTS idx_trash_active_unique
            ON trash_items(entity, entity_id) WHERE status = 'TRASHED'",

        // Jejak audit sampah tidak boleh diubah/dihapus dari aplikasi.
        "CREATE TRIGGER IF NOT EXISTS trg_trash_no_delete
            BEFORE DELETE ON trash_items
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Jejak Sampah Data tidak boleh dihapus');
            END",
    ];

    // array_merge (BUKAN operator +) supaya statement tambahan benar-benar ditambahkan;
    // operator + adalah union per-key sehingga elemen baru tertimpa.
    return array_merge($statements, marketplace_correction_statements(),
        marketplace_stage_c_statements(), marketplace_mapping_statements(),
        marketplace_import_foundation_statements());
}

/**
 * v19 — FONDASI IMPORT MARKETPLACE (Kelompok 1) + KEUANGAN TIKTOK (Kelompok 2)
 *        + PERBAIKAN ID PESANAN (Kelompok 3).
 *
 * Semua tabel BARU (additive) — tidak ada kolom/tabel lama yang diubah:
 *  - marketplace_format_profiles       : profil kolom per channel × jenis laporan.
 *  - marketplace_finance_batches       : riwayat impor laporan keuangan (staging + payload + hasil).
 *  - marketplace_finance_periods       : ringkasan periode (Laporan) + rekonsiliasi vs Detail.
 *  - marketplace_finance_period_fees   : rincian biaya per periode.
 *  - marketplace_finance_rows          : baris Detail pesanan (satu baris = satu transaksi).
 *  - marketplace_finance_row_fees      : rincian biaya per transaksi.
 *  - marketplace_withdrawals           : riwayat penarikan + status pencatatan ke kas/bank.
 *  - marketplace_external_id_repairs   : pemetaan perbaikan ID pesanan + audit trail.
 */
function marketplace_import_foundation_statements(): array
{
    return [
        "CREATE TABLE IF NOT EXISTS marketplace_format_profiles (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            channel         TEXT NOT NULL,
            report_kind     TEXT NOT NULL,
            headers_hash    TEXT NOT NULL,
            headers_json    TEXT,
            column_map_json TEXT,
            unknown_json    TEXT,
            status          TEXT NOT NULL DEFAULT 'AUTO',
            note            TEXT,
            used_count      INTEGER NOT NULL DEFAULT 0,
            first_seen_at   TEXT NOT NULL,
            last_seen_at    TEXT NOT NULL,
            approved_by     INTEGER REFERENCES users(id),
            approved_at     TEXT,
            CHECK (channel IN ('SHOPEE', 'TIKTOKSHOP')),
            CHECK (status IN ('AUTO', 'APPROVED')),
            UNIQUE (channel, report_kind, headers_hash)
        )",
        "CREATE INDEX IF NOT EXISTS idx_mkt_fmt_profile ON marketplace_format_profiles(channel, report_kind)",

        "CREATE TABLE IF NOT EXISTS marketplace_finance_batches (
            id               INTEGER PRIMARY KEY AUTOINCREMENT,
            number           TEXT NOT NULL UNIQUE,
            channel          TEXT NOT NULL,
            file_name        TEXT NOT NULL,
            file_sha256      TEXT,
            file_size        INTEGER NOT NULL DEFAULT 0,
            sheets_json      TEXT,
            period_count     INTEGER NOT NULL DEFAULT 0,
            detail_count     INTEGER NOT NULL DEFAULT 0,
            matched_count    INTEGER NOT NULL DEFAULT 0,
            unmatched_count  INTEGER NOT NULL DEFAULT 0,
            unknown_count    INTEGER NOT NULL DEFAULT 0,
            error_count      INTEGER NOT NULL DEFAULT 0,
            duplicate_count  INTEGER NOT NULL DEFAULT 0,
            withdrawal_count INTEGER NOT NULL DEFAULT 0,
            status           TEXT NOT NULL DEFAULT 'STAGING',
            payload_json     TEXT,
            note             TEXT,
            created_by       INTEGER REFERENCES users(id),
            created_at       TEXT NOT NULL,
            validated_at     TEXT,
            confirmed_at     TEXT,
            CHECK (channel IN ('SHOPEE', 'TIKTOKSHOP')),
            CHECK (status IN ('STAGING', 'VALIDATED', 'IMPORTED', 'CANCELLED')),
            CHECK (period_count >= 0 AND detail_count >= 0)
        )",
        "CREATE INDEX IF NOT EXISTS idx_mkt_fb_channel ON marketplace_finance_batches(channel, created_at DESC)",
        "CREATE INDEX IF NOT EXISTS idx_mkt_fb_status  ON marketplace_finance_batches(status)",
        "CREATE INDEX IF NOT EXISTS idx_mkt_fb_sha     ON marketplace_finance_batches(channel, file_sha256)",

        "CREATE TABLE IF NOT EXISTS marketplace_finance_periods (
            id                      INTEGER PRIMARY KEY AUTOINCREMENT,
            batch_id                INTEGER NOT NULL REFERENCES marketplace_finance_batches(id),
            channel                 TEXT NOT NULL,
            period_start            TEXT NOT NULL,
            period_end              TEXT NOT NULL,
            income_minor            INTEGER NOT NULL DEFAULT 0,
            cost_minor              INTEGER NOT NULL DEFAULT 0,
            adjustment_minor        INTEGER NOT NULL DEFAULT 0,
            net_minor               INTEGER NOT NULL,
            detail_income_minor     INTEGER NOT NULL DEFAULT 0,
            detail_cost_minor       INTEGER NOT NULL DEFAULT 0,
            detail_adjustment_minor INTEGER NOT NULL DEFAULT 0,
            detail_net_minor        INTEGER NOT NULL DEFAULT 0,
            recon_status            TEXT NOT NULL DEFAULT 'MATCHED',
            recon_note              TEXT,
            created_at              TEXT NOT NULL,
            CHECK (channel IN ('SHOPEE', 'TIKTOKSHOP')),
            CHECK (recon_status IN ('MATCHED', 'DIFF')),
            UNIQUE (channel, period_start, period_end)
        )",
        "CREATE INDEX IF NOT EXISTS idx_mkt_fp_batch ON marketplace_finance_periods(batch_id)",
        "CREATE INDEX IF NOT EXISTS idx_mkt_fp_range ON marketplace_finance_periods(channel, period_start, period_end)",

        "CREATE TABLE IF NOT EXISTS marketplace_finance_period_fees (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            period_id    INTEGER NOT NULL REFERENCES marketplace_finance_periods(id),
            fee_code     TEXT NOT NULL,
            fee_label    TEXT NOT NULL,
            fee_bucket   TEXT NOT NULL DEFAULT 'OTHER',
            amount_minor INTEGER NOT NULL,
            UNIQUE (period_id, fee_code),
            CHECK (fee_bucket IN ('ADMIN', 'SERVICE', 'PROMO', 'AFFILIATE', 'OTHER', 'TAX', 'LOGISTICS'))
        )",
        "CREATE INDEX IF NOT EXISTS idx_mkt_fpf_period ON marketplace_finance_period_fees(period_id)",

        "CREATE TABLE IF NOT EXISTS marketplace_finance_rows (
            id                    INTEGER PRIMARY KEY AUTOINCREMENT,
            batch_id              INTEGER NOT NULL REFERENCES marketplace_finance_batches(id),
            period_id             INTEGER REFERENCES marketplace_finance_periods(id),
            channel               TEXT NOT NULL,
            sheet_name            TEXT,
            row_no                INTEGER,
            txn_type_raw          TEXT NOT NULL,
            txn_class             TEXT NOT NULL,
            external_ref          TEXT NOT NULL,
            related_order_ref     TEXT,
            order_date            TEXT,
            pay_date              TEXT,
            income_minor          INTEGER NOT NULL DEFAULT 0,
            cost_minor            INTEGER NOT NULL DEFAULT 0,
            adjustment_minor      INTEGER NOT NULL DEFAULT 0,
            net_minor             INTEGER NOT NULL DEFAULT 0,
            buyer_paid_minor      INTEGER,
            before_discount_minor INTEGER,
            seller_discount_minor INTEGER,
            refund_minor          INTEGER NOT NULL DEFAULT 0,
            product_ref           TEXT,
            match_status          TEXT NOT NULL DEFAULT 'UNMATCHED',
            sales_order_id        INTEGER REFERENCES sales_orders(id),
            match_note            TEXT,
            row_hash              TEXT NOT NULL,
            raw_json              TEXT,
            created_at            TEXT NOT NULL,
            CHECK (channel IN ('SHOPEE', 'TIKTOKSHOP')),
            CHECK (txn_class IN ('ORDER', 'REFUND', 'ADJUSTMENT', 'ADS', 'TAX', 'OTHER', 'UNKNOWN')),
            CHECK (match_status IN ('MATCHED', 'UNMATCHED', 'NON_ORDER', 'UNKNOWN_TYPE')),
            UNIQUE (channel, row_hash)
        )",
        "CREATE INDEX IF NOT EXISTS idx_mkt_fr_batch  ON marketplace_finance_rows(batch_id)",
        "CREATE INDEX IF NOT EXISTS idx_mkt_fr_period ON marketplace_finance_rows(period_id)",
        "CREATE INDEX IF NOT EXISTS idx_mkt_fr_ref    ON marketplace_finance_rows(channel, external_ref)",
        "CREATE INDEX IF NOT EXISTS idx_mkt_fr_order  ON marketplace_finance_rows(sales_order_id)",

        "CREATE TABLE IF NOT EXISTS marketplace_finance_row_fees (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            row_id       INTEGER NOT NULL REFERENCES marketplace_finance_rows(id),
            fee_code     TEXT NOT NULL,
            fee_label    TEXT NOT NULL,
            fee_bucket   TEXT NOT NULL DEFAULT 'OTHER',
            amount_minor INTEGER NOT NULL,
            UNIQUE (row_id, fee_code),
            CHECK (fee_bucket IN ('ADMIN', 'SERVICE', 'PROMO', 'AFFILIATE', 'OTHER', 'TAX', 'LOGISTICS'))
        )",
        "CREATE INDEX IF NOT EXISTS idx_mkt_frf_row ON marketplace_finance_row_fees(row_id)",

        "CREATE TABLE IF NOT EXISTS marketplace_withdrawals (
            id                INTEGER PRIMARY KEY AUTOINCREMENT,
            batch_id          INTEGER NOT NULL REFERENCES marketplace_finance_batches(id),
            channel           TEXT NOT NULL,
            withdrawal_ref    TEXT NOT NULL,
            txn_kind_raw      TEXT NOT NULL,
            withdrawal_class  TEXT NOT NULL DEFAULT 'OTHER',
            request_date      TEXT NOT NULL,
            amount_minor      INTEGER NOT NULL,
            status_raw        TEXT NOT NULL,
            success_date      TEXT,
            bank_account      TEXT,
            finance_tx_id     INTEGER REFERENCES finance_transactions(id),
            recorded_at       TEXT,
            recorded_by       INTEGER REFERENCES users(id),
            raw_json          TEXT,
            created_at        TEXT NOT NULL,
            CHECK (channel IN ('SHOPEE', 'TIKTOKSHOP')),
            CHECK (withdrawal_class IN ('BANK_TRANSFER', 'SETTLEMENT', 'ADS_DEDUCTION', 'TAX_REFUND', 'OTHER')),
            UNIQUE (channel, withdrawal_ref, txn_kind_raw)
        )",
        "CREATE INDEX IF NOT EXISTS idx_mkt_wd_channel ON marketplace_withdrawals(channel, request_date DESC)",
        "CREATE INDEX IF NOT EXISTS idx_mkt_wd_batch   ON marketplace_withdrawals(batch_id)",

        "CREATE TABLE IF NOT EXISTS marketplace_external_id_repairs (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            channel         TEXT NOT NULL,
            sales_order_id  INTEGER NOT NULL REFERENCES sales_orders(id),
            old_external_id TEXT NOT NULL,
            new_external_id TEXT NOT NULL,
            evidence_json   TEXT,
            status          TEXT NOT NULL DEFAULT 'PROPOSED',
            note            TEXT,
            proposed_by     INTEGER REFERENCES users(id),
            decided_by      INTEGER REFERENCES users(id),
            decided_at      TEXT,
            applied_at      TEXT,
            created_at      TEXT NOT NULL,
            CHECK (channel IN ('SHOPEE', 'TIKTOKSHOP')),
            CHECK (status IN ('PROPOSED', 'APPROVED', 'REJECTED', 'APPLIED')),
            CHECK (LENGTH(TRIM(new_external_id)) >= 6),
            UNIQUE (channel, sales_order_id, old_external_id)
        )",
        "CREATE UNIQUE INDEX IF NOT EXISTS idx_mkt_idrep_new_unique
            ON marketplace_external_id_repairs(channel, new_external_id) WHERE status <> 'REJECTED'",
        "CREATE INDEX IF NOT EXISTS idx_mkt_idrep_status ON marketplace_external_id_repairs(channel, status)",

        // Jejak keuangan hasil impor tidak boleh dihapus/diubah (koreksi = import baru).
        "CREATE TRIGGER IF NOT EXISTS trg_mkt_fr_no_delete
            BEFORE DELETE ON marketplace_finance_rows
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Baris transaksi keuangan hasil impor tidak boleh dihapus');
            END",
        "CREATE TRIGGER IF NOT EXISTS trg_mkt_fr_no_update
            BEFORE UPDATE ON marketplace_finance_rows
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Baris transaksi keuangan hasil impor bersifat tetap');
            END",
        "CREATE TRIGGER IF NOT EXISTS trg_mkt_fpf_no_delete
            BEFORE DELETE ON marketplace_finance_period_fees
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Rincian biaya periode tidak boleh dihapus');
            END",
        "CREATE TRIGGER IF NOT EXISTS trg_mkt_fpf_no_update
            BEFORE UPDATE ON marketplace_finance_period_fees
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Rincian biaya periode bersifat tetap');
            END",
        "CREATE TRIGGER IF NOT EXISTS trg_mkt_frf_no_delete
            BEFORE DELETE ON marketplace_finance_row_fees
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Rincian biaya transaksi tidak boleh dihapus');
            END",
        "CREATE TRIGGER IF NOT EXISTS trg_mkt_frf_no_update
            BEFORE UPDATE ON marketplace_finance_row_fees
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Rincian biaya transaksi bersifat tetap');
            END",
        "CREATE TRIGGER IF NOT EXISTS trg_mkt_fp_no_delete
            BEFORE DELETE ON marketplace_finance_periods
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Periode keuangan hasil impor tidak boleh dihapus');
            END",
        "CREATE TRIGGER IF NOT EXISTS trg_mkt_fp_no_update
            BEFORE UPDATE ON marketplace_finance_periods
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Periode keuangan hasil impor bersifat tetap');
            END",
        "CREATE TRIGGER IF NOT EXISTS trg_mkt_wd_no_delete
            BEFORE DELETE ON marketplace_withdrawals
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Riwayat penarikan tidak boleh dihapus');
            END",
        // Penarikan hanya boleh diubah untuk menautkan transaksi kas (sekali).
        "CREATE TRIGGER IF NOT EXISTS trg_mkt_wd_link_only
            BEFORE UPDATE ON marketplace_withdrawals
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Riwayat penarikan hanya boleh ditautkan ke transaksi kas')
                WHERE NEW.batch_id         IS NOT OLD.batch_id
                   OR NEW.channel          IS NOT OLD.channel
                   OR NEW.withdrawal_ref   IS NOT OLD.withdrawal_ref
                   OR NEW.txn_kind_raw     IS NOT OLD.txn_kind_raw
                   OR NEW.withdrawal_class IS NOT OLD.withdrawal_class
                   OR NEW.request_date     IS NOT OLD.request_date
                   OR NEW.amount_minor     IS NOT OLD.amount_minor
                   OR NEW.status_raw       IS NOT OLD.status_raw
                   OR NEW.success_date     IS NOT OLD.success_date
                   OR NEW.bank_account     IS NOT OLD.bank_account
                   OR (NEW.finance_tx_id IS NOT OLD.finance_tx_id AND OLD.finance_tx_id IS NOT NULL);
            END",
        "CREATE TRIGGER IF NOT EXISTS trg_mkt_wd_recorded_final
            BEFORE UPDATE ON marketplace_withdrawals
            FOR EACH ROW
            WHEN OLD.finance_tx_id IS NOT NULL
            BEGIN
                SELECT RAISE(ABORT, 'Penarikan yang sudah dicatat ke kas bersifat final')
                WHERE NEW.finance_tx_id IS NOT OLD.finance_tx_id;
            END",
        "CREATE TRIGGER IF NOT EXISTS trg_mkt_idrep_no_delete
            BEFORE DELETE ON marketplace_external_id_repairs
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Pemetaan perbaikan ID tidak boleh dihapus');
            END",
    ];
}

/**
 * v19: Fondasi import marketplace — tabel baru dibuat oleh schema_statements();
 * fungsi migrasi hanya mencatat tahap (tidak ada data bisnis yang dibuat).
 */
function migration_v19_marketplace_import_foundation(PDO $pdo): void
{
    $pdo->prepare("INSERT INTO meta (key, value) VALUES ('marketplace_import_stage', :v)
                   ON CONFLICT(key) DO UPDATE SET value = excluded.value")
        ->execute([':v' => 'K1']);
}

/**
 * v20: INTEGRASI API MARKETPLACE (Shopee & TikTok Shop).
 *
 * Dua tabel baru (ADDITIVE — tidak ada tabel/kolom/data lama yang diubah):
 *   · marketplace_api_connections — pengaturan koneksi per channel (status, auto, kursor tanggal)
 *   · marketplace_api_sync_log     — riwayat sinkronisasi (append-only, dijaga trigger)
 *
 * Kredensial TIDAK disimpan di database — di file `<data_dir>/.marketplace-api.json` (0600).
 * Modul baru `settings.integrations` + grant: OWNER penuh, ADMIN VIEW+EDIT (tanpa DELETE).
 */
function migration_v20_marketplace_api(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS marketplace_api_connections (
        id                 INTEGER PRIMARY KEY AUTOINCREMENT,
        channel            TEXT NOT NULL UNIQUE,
        shop_id            TEXT,
        shop_name          TEXT,
        status             TEXT NOT NULL DEFAULT 'INACTIVE',
        auto_confirm       INTEGER NOT NULL DEFAULT 1,
        auto_sync          INTEGER NOT NULL DEFAULT 1,
        sync_interval_min  INTEGER NOT NULL DEFAULT 30,
        days_back          INTEGER NOT NULL DEFAULT 7,
        cursor_since       TEXT,
        last_sync_at       TEXT,
        last_sync_status   TEXT,
        last_sync_message  TEXT,
        created_at         TEXT NOT NULL,
        updated_at         TEXT NOT NULL,
        created_by         INTEGER REFERENCES users(id),
        CHECK (channel IN ('SHOPEE', 'TIKTOKSHOP')),
        CHECK (status IN ('INACTIVE', 'ACTIVE')),
        CHECK (auto_confirm IN (0, 1)),
        CHECK (auto_sync IN (0, 1))
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS marketplace_api_sync_log (
        id               INTEGER PRIMARY KEY AUTOINCREMENT,
        connection_id    INTEGER REFERENCES marketplace_api_connections(id),
        channel          TEXT NOT NULL,
        kind             TEXT NOT NULL DEFAULT 'ORDER',
        trigger_kind     TEXT NOT NULL DEFAULT 'MANUAL',
        status           TEXT NOT NULL,
        started_at       TEXT NOT NULL,
        finished_at      TEXT,
        rows_fetched     INTEGER NOT NULL DEFAULT 0,
        batch_id         INTEGER,
        batch_number     TEXT,
        imported_orders  INTEGER NOT NULL DEFAULT 0,
        message          TEXT,
        CHECK (channel IN ('SHOPEE', 'TIKTOKSHOP')),
        CHECK (status IN ('SUCCESS', 'EMPTY', 'FAILED'))
    )");

    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_mpapi_log_channel ON marketplace_api_sync_log(channel, started_at)");

    // Riwayat sinkronisasi bersifat append-only (koreksi = baris baru).
    $pdo->exec("CREATE TRIGGER IF NOT EXISTS trg_mpapi_log_no_update
        BEFORE UPDATE ON marketplace_api_sync_log
        FOR EACH ROW
        BEGIN
            SELECT RAISE(ABORT, 'Riwayat sinkronisasi API tidak boleh diubah');
        END");

    $pdo->exec("CREATE TRIGGER IF NOT EXISTS trg_mpapi_log_no_delete
        BEFORE DELETE ON marketplace_api_sync_log
        FOR EACH ROW
        BEGIN
            SELECT RAISE(ABORT, 'Riwayat sinkronisasi API tidak boleh dihapus');
        END");

    $now = now();
    $sql = "INSERT OR IGNORE INTO role_permissions (role_id, permission_id, created_at)
            SELECT r.id, p.id, :at
              FROM roles r
              JOIN permissions p ON p.module = 'settings.integrations' AND p.action IN (%s)
             WHERE r.code = :role";
    $grant = static function (string $role, string $actions) use ($pdo, $sql, $now): void {
        $pdo->prepare(sprintf($sql, $actions))->execute([':at' => $now, ':role' => $role]);
    };
    $grant('OWNER', "'VIEW','CREATE','EDIT','DELETE','APPROVE'");
    $grant('ADMIN', "'VIEW','CREATE','EDIT'");

    $pdo->prepare("INSERT INTO meta (key, value) VALUES ('marketplace_api_stage', :v)
                   ON CONFLICT(key) DO UPDATE SET value = excluded.value")
        ->execute([':v' => 'v20']);
}

/**
 * v21: OPSI "STOK OTOMATIS KELUAR SAAT PESANAN MARKETPLACE SELESAI".
 *
 * Additive: satu kolom boolean pada marketplace_api_connections
 * (`auto_ship_on_complete`, default 0 = mati — perilaku lama tidak berubah).
 * Bila 1: pesanan marketplace yang SUDAH selesai menurut data marketplace
 * (tanggal kirim & selesai tersedia, tidak ada retur) langsung diserahkan
 * lewat jalur resmi `sales_ship_order_in()` + status DELIVERED/COMPLETED —
 * dengan stok, FIFO, dan snapshot HPP seperti penyerahan manual.
 */
function migration_v21_marketplace_auto_ship(PDO $pdo): void
{
    schema_add_column_if_missing($pdo, 'marketplace_api_connections',
        'auto_ship_on_complete', 'INTEGER NOT NULL DEFAULT 0');

    $pdo->prepare("INSERT INTO meta (key, value) VALUES ('marketplace_auto_ship_stage', :v)
                   ON CONFLICT(key) DO UPDATE SET value = excluded.value")
        ->execute([':v' => 'v21']);
}

/**
 * v22: SINKRONISASI LAPORAN KEUANGAN (settlement & penarikan) LEWAT API.
 *
 * Additive: dua kolom pada marketplace_api_connections
 *   · auto_finance_sync INTEGER NOT NULL DEFAULT 1 — tarik laporan keuangan saat sinkron
 *   · last_finance_sync_at TEXT                   — waktu tarikan keuangan terakhir
 * Tidak ada tabel baru: batch keuangan hasil API masuk ke `marketplace_finance_batches`
 * yang sama (pipeline mf_batch_create_from_payload → mf_batch_confirm).
 */
function migration_v22_marketplace_finance_api(PDO $pdo): void
{
    schema_add_column_if_missing($pdo, 'marketplace_api_connections',
        'auto_finance_sync', 'INTEGER NOT NULL DEFAULT 1');
    schema_add_column_if_missing($pdo, 'marketplace_api_connections',
        'last_finance_sync_at', 'TEXT');

    $pdo->prepare("INSERT INTO meta (key, value) VALUES ('marketplace_finance_api_stage', :v)
                   ON CONFLICT(key) DO UPDATE SET value = excluded.value")
        ->execute([':v' => 'v22']);
}


/**
 * TAHAP C (staging): pengecualian baris sumber + pemetaan produk/variasi.
 * Satu sumber definisi untuk instalasi baru & migrasi.
 */
function marketplace_stage_c_statements(): array
{
    return [
        // A. Pengecualian baris sumber (mis. listing lama yang sudah tidak dijual).
        //    Baris sumber TETAP ada (raw_json utuh) — hanya dikecualikan dari pemetaan.
        "CREATE TABLE IF NOT EXISTS marketplace_row_exclusions (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            row_id       INTEGER NOT NULL UNIQUE REFERENCES marketplace_import_rows(id),
            batch_id     INTEGER REFERENCES marketplace_import_batches(id),
            external_order_id TEXT,
            kind         TEXT NOT NULL DEFAULT 'PRODUCT_RETIRED',
            reason       TEXT NOT NULL,
            status       TEXT NOT NULL DEFAULT 'EXCLUDED',
            created_by   INTEGER REFERENCES users(id),
            created_by_name TEXT,
            created_at   TEXT NOT NULL,
            revoked_at   TEXT,
            revoked_by   INTEGER REFERENCES users(id),
            revoked_by_name TEXT,
            CHECK (kind IN ('PRODUCT_RETIRED', 'OTHER')),
            CHECK (status IN ('EXCLUDED', 'REVOKED')),
            CHECK (LENGTH(TRIM(reason)) >= 5)
        )",

        "CREATE INDEX IF NOT EXISTS idx_mkt_excl_row   ON marketplace_row_exclusions(row_id)",
        "CREATE INDEX IF NOT EXISTS idx_mkt_excl_order ON marketplace_row_exclusions(external_order_id, status)",

        "CREATE TRIGGER IF NOT EXISTS trg_mkt_excl_no_delete
            BEFORE DELETE ON marketplace_row_exclusions
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Pengecualian baris tidak boleh dihapus — batalkan (REVOKED)');
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_mkt_excl_no_edit
            BEFORE UPDATE ON marketplace_row_exclusions
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Isi pengecualian terkunci — hanya status pembatalan yang boleh berubah')
                WHERE NEW.row_id       IS NOT OLD.row_id
                   OR NEW.batch_id     IS NOT OLD.batch_id
                   OR NEW.kind         IS NOT OLD.kind
                   OR NEW.reason       IS NOT OLD.reason
                   OR NEW.created_at   IS NOT OLD.created_at;
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_mkt_excl_revoke_final
            BEFORE UPDATE OF status ON marketplace_row_exclusions
            FOR EACH ROW
            WHEN OLD.status = 'REVOKED' AND NEW.status IS NOT OLD.status
            BEGIN
                SELECT RAISE(ABORT, 'Pengecualian yang sudah dibatalkan bersifat final');
            END",

        // B. Pemetaan produk+variansi marketplace → SKU internal (dipakai saat
        //    kolom SKU marketplace KOSONG). Hanya status APPROVED yang aktif.
        "CREATE TABLE IF NOT EXISTS marketplace_product_maps (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            channel       TEXT NOT NULL,
            product_key   TEXT NOT NULL,
            variant_key   TEXT NOT NULL,
            product_label TEXT,
            variant_label TEXT,
            sku_id        INTEGER REFERENCES skus(id),
            status        TEXT NOT NULL DEFAULT 'PROPOSED',
            confidence    TEXT,
            note          TEXT,
            created_by    INTEGER REFERENCES users(id),
            created_at    TEXT NOT NULL,
            decided_by    INTEGER REFERENCES users(id),
            decided_by_name TEXT,
            decided_at    TEXT,
            CHECK (channel IN ('SHOPEE', 'TIKTOKSHOP')),
            CHECK (status IN ('PROPOSED', 'APPROVED', 'REJECTED', 'INACTIVE')),
            CHECK (status <> 'APPROVED' OR sku_id IS NOT NULL),
            CHECK (confidence IS NULL OR confidence IN ('TINGGI', 'SEDANG', 'RENDAH')),
            UNIQUE (channel, product_key, variant_key)
        )",


        // --- Grant koreksi: satu-satunya jalan menembus penguncian item ----
        // Trigger penguncian HANYA meloloskan UPDATE bila ada grant yang cocok
        // PERSIS (item + kolom + nilai baru). Grant ditulis & dihapus di dalam
        // transaksi marketplace_correction_apply(); tanpa grant, penguncian tetap.
        "CREATE TABLE IF NOT EXISTS marketplace_order_total_grants (
            order_id       INTEGER PRIMARY KEY REFERENCES sales_orders(id),
            subtotal_minor INTEGER NOT NULL,
            total_minor    INTEGER NOT NULL,
            created_at     TEXT NOT NULL
        )",

        "CREATE TABLE IF NOT EXISTS marketplace_correction_grants (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            order_item_id INTEGER NOT NULL UNIQUE REFERENCES sales_order_items(id),
            field         TEXT NOT NULL,
            new_sku_id    INTEGER,
            new_qty       INTEGER,
            created_at    TEXT NOT NULL,
            CHECK (field IN ('SKU', 'QTY')),
            CHECK ((field = 'SKU' AND new_sku_id IS NOT NULL AND new_qty IS NULL)
                OR (field = 'QTY' AND new_qty IS NOT NULL AND new_sku_id IS NULL))
        )",

        "CREATE INDEX IF NOT EXISTS idx_mkt_pmap_lookup ON marketplace_product_maps(channel, product_key, variant_key, status)",
        "CREATE INDEX IF NOT EXISTS idx_mkt_pmap_status ON marketplace_product_maps(status)",

        "CREATE TRIGGER IF NOT EXISTS trg_mkt_pmap_no_delete
            BEFORE DELETE ON marketplace_product_maps
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Pemetaan tidak boleh dihapus — ubah status (REJECTED)');
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_mkt_pmap_identity_locked
            BEFORE UPDATE ON marketplace_product_maps
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Identitas pemetaan terkunci — hanya keputusan/sku yang boleh berubah')
                WHERE NEW.channel     IS NOT OLD.channel
                   OR NEW.product_key IS NOT OLD.product_key
                   OR NEW.variant_key IS NOT OLD.variant_key
                   OR NEW.created_at  IS NOT OLD.created_at;
            END",
    ];
}

/**
 * Tabel, index, dan trigger untuk KOREKSI DATA PESANAN MARKETPLACE (schema v15).
 *
 * Satu sumber definisi: dipakai `schema_statements()` (instalasi baru) DAN
 * `migration_v15_marketplace_corrections()` (database lama), supaya keduanya
 * tidak pernah berbeda.
 *
 * PENTING: tabel ini hanya MENCATAT. Tidak ada kolom yang menulis ke
 * stock_ledger / payments / finance_transactions, dan tidak ada jalur yang
 * mengubah harga/tanggal/nomor pesanan asli.
 */
function marketplace_correction_statements(): array
{
    return [
        "CREATE TABLE IF NOT EXISTS marketplace_order_corrections (
            id                  INTEGER PRIMARY KEY AUTOINCREMENT,

            -- Referensi (jejak ke sumber & tujuan)
            batch_id            INTEGER REFERENCES marketplace_import_batches(id),
            row_id              INTEGER REFERENCES marketplace_import_rows(id),
            sales_order_id      INTEGER NOT NULL REFERENCES sales_orders(id),
            sales_order_item_id INTEGER REFERENCES sales_order_items(id),

            -- Apa yang dikoreksi
            field               TEXT NOT NULL,
            value_before        TEXT,
            value_after         TEXT,
            qty_before          INTEGER,
            qty_after           INTEGER,

            -- Konteks
            source              TEXT NOT NULL DEFAULT 'MANUAL',
            reason              TEXT NOT NULL,
            status              TEXT NOT NULL DEFAULT 'APPLIED',
            reverted_by_id      INTEGER REFERENCES marketplace_order_corrections(id),

            -- Bukti pemeriksaan keamanan saat koreksi disiapkan
            impact_json         TEXT,
            guard_result        TEXT NOT NULL DEFAULT 'SAFE',

            -- Jejak pelaku
            created_by          INTEGER REFERENCES users(id),
            created_by_name     TEXT,
            created_at          TEXT NOT NULL,

            CHECK (field IN ('SKU', 'VARIANT', 'QTY')),
            CHECK (status IN ('APPLIED', 'REVERTED', 'BLOCKED')),
            CHECK (source IN ('MANUAL', 'BULK_MAPPING', 'SYSTEM')),
            CHECK (guard_result IN ('SAFE', 'STOCK_MOVED', 'HPP_SNAPSHOT',
                                    'PAYMENT_LOCKED', 'STATUS_LOCKED',
                                    'UNIQUE_CONFLICT', 'FEATURE_DISABLED')),
            -- Nilai qty wajib lengkap & masuk akal bila field = QTY
            CHECK (field <> 'QTY' OR (qty_before IS NOT NULL AND qty_after IS NOT NULL)),
            CHECK (field <> 'QTY' OR qty_after > 0),
            CHECK (field <> 'QTY' OR qty_before > 0),
            -- Koreksi yang diterapkan HARUS lolos pemeriksaan keamanan
            CHECK (status <> 'APPLIED' OR guard_result = 'SAFE'),
            -- Alasan wajib (minimal 5 karakter)
            CHECK (LENGTH(TRIM(reason)) >= 5),
            -- Minimal satu nilai (sebelum/sesudah) harus ada
            CHECK (value_before IS NOT NULL OR value_after IS NOT NULL)
        )",

        "CREATE INDEX IF NOT EXISTS idx_mkt_corr_order ON marketplace_order_corrections(sales_order_id, created_at DESC)",
        "CREATE INDEX IF NOT EXISTS idx_mkt_corr_item  ON marketplace_order_corrections(sales_order_item_id, created_at DESC)",
        "CREATE INDEX IF NOT EXISTS idx_mkt_corr_row   ON marketplace_order_corrections(row_id)",
        "CREATE INDEX IF NOT EXISTS idx_mkt_corr_field ON marketplace_order_corrections(sales_order_id, field, status)",

        // Index untuk menutup celah G9: cari baris impor dari pesanan.
        "CREATE INDEX IF NOT EXISTS idx_mkt_rows_sales_order ON marketplace_import_rows(sales_order_id)",

        // --- Append-only: riwayat koreksi tidak boleh dihapus ------------
        "CREATE TRIGGER IF NOT EXISTS trg_mkt_corr_no_delete
            BEFORE DELETE ON marketplace_order_corrections
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Riwayat koreksi tidak boleh dihapus — buat koreksi baru');
            END",

        // --- Append-only: isi koreksi tidak boleh diubah -----------------
        // Yang boleh berubah HANYA status (APPLIED→REVERTED) dan reverted_by_id,
        // itulah mekanisme "batalkan koreksi" (baris baru yang menunjuk baris lama).
        "CREATE TRIGGER IF NOT EXISTS trg_mkt_corr_no_edit
            BEFORE UPDATE ON marketplace_order_corrections
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Isi riwayat koreksi terkunci — hanya status pembatalan yang boleh berubah')
                WHERE NEW.batch_id           IS NOT OLD.batch_id
                   OR NEW.row_id             IS NOT OLD.row_id
                   OR NEW.sales_order_id     IS NOT OLD.sales_order_id
                   OR NEW.sales_order_item_id IS NOT OLD.sales_order_item_id
                   OR NEW.field              IS NOT OLD.field
                   OR NEW.value_before       IS NOT OLD.value_before
                   OR NEW.value_after        IS NOT OLD.value_after
                   OR NEW.qty_before         IS NOT OLD.qty_before
                   OR NEW.qty_after          IS NOT OLD.qty_after
                   OR NEW.source             IS NOT OLD.source
                   OR NEW.reason             IS NOT OLD.reason
                   OR NEW.impact_json        IS NOT OLD.impact_json
                   OR NEW.guard_result       IS NOT OLD.guard_result
                   OR NEW.created_by         IS NOT OLD.created_by
                   OR NEW.created_by_name    IS NOT OLD.created_by_name
                   OR NEW.created_at         IS NOT OLD.created_at;
            END",

        // --- Status pembatalan bersifat final ---------------------------
        "CREATE TRIGGER IF NOT EXISTS trg_mkt_corr_revert_final
            BEFORE UPDATE OF status ON marketplace_order_corrections
            FOR EACH ROW
            WHEN OLD.status = 'REVERTED' AND NEW.status IS NOT OLD.status
            BEGIN
                SELECT RAISE(ABORT, 'Koreksi yang sudah dibatalkan bersifat final');
            END",

        // --- Data asli marketplace tidak boleh ditimpa oleh fitur koreksi
        // raw_json adalah sumber kebenaran. Satu-satunya penulis sah adalah
        // proses impor (dibuktikan: hanya INSERT saat staging, tidak pernah UPDATE).
        "CREATE TRIGGER IF NOT EXISTS trg_mkt_rows_raw_json_locked
            BEFORE UPDATE OF raw_json ON marketplace_import_rows
            FOR EACH ROW
            WHEN NEW.raw_json IS NOT OLD.raw_json
            BEGIN
                SELECT RAISE(ABORT, 'raw_json (data asli marketplace) tidak boleh diubah');
            END",
    ];
}

/** Trigger yang wajib ada (dipakai schema_is_current). */
function required_triggers(): array
{
    return [
        'trg_audit_logs_no_update',
        'trg_audit_logs_no_delete',
        'trg_trash_no_delete',
        'trg_skus_variant_product_insert',
        'trg_skus_variant_product_update',
        'trg_series_no_delete_used',
        'trg_products_no_delete_used',
        'trg_variants_no_delete_with_sku',
        'trg_prod_targets_no_insert_locked',
        'trg_prod_targets_no_update_locked',
        'trg_prod_targets_no_delete_locked',
        'trg_prod_targets_sku_product',
        'trg_prod_items_sku_product',
        'trg_prod_receipt_insert_guard',
        'trg_prod_receipt_no_update',
        'trg_prod_receipt_no_delete_locked',
        'trg_prod_items_no_update',
        'trg_prod_items_no_delete_locked',
        'trg_prod_batch_locked',
        'trg_prod_batch_identity_locked',
        'trg_products_no_delete_with_batches',
        'trg_skus_no_delete_used_production',
        'trg_stock_ledger_no_update',
        'trg_stock_ledger_no_delete',
        'trg_stock_ledger_out_guard',
        'trg_stock_ledger_production_guard',
        'trg_stock_adjustments_no_update',
        'trg_stock_adjustments_no_delete',
        'trg_skus_no_delete_used_stock',
        'trg_transfers_no_update',
        'trg_transfers_no_delete',
        'trg_transfer_items_no_update',
        'trg_transfer_items_no_delete',
        'trg_stock_ledger_transfer_guard',
        'trg_hpp_no_update',
        'trg_hpp_no_delete',
        'trg_hpp_scope_guard',
        'trg_products_no_delete_with_hpp',
        'trg_skus_no_delete_used_hpp',
        'trg_sales_identity_locked',
        'trg_sales_location_locked',
        'trg_sales_ship_guard',
        'trg_sales_items_locked',
        'trg_sales_items_no_delete_locked',
        'trg_sales_item_batches_no_update',
        'trg_sales_item_batches_no_delete',
        'trg_payments_identity_locked',
        'trg_payments_no_delete',
        'trg_stock_ledger_sale_guard',
        'trg_sales_no_delete_shipped',
        'trg_offline_category_no_delete_used',
        'trg_returns_identity_locked',
        'trg_returns_no_delete_done',
        'trg_return_items_identity_locked',
        'trg_return_items_no_delete_locked',
        'trg_return_inspections_no_update',
        'trg_return_inspections_no_delete',
        'trg_refunds_identity_locked',
        'trg_refunds_no_delete',
        'trg_refunds_voided_final',
        'trg_stock_ledger_return_guard',
        'trg_fin_account_no_delete_used',
        'trg_fin_tx_no_delete',
        'trg_fin_tx_posted_locked',
        'trg_fin_tx_voided_final',
        'trg_fin_capital_posted_locked',
        'trg_fin_capital_voided_final',
        'trg_fin_capital_no_delete',
        'trg_fin_loan_no_delete',
        'trg_fin_loan_principal_locked',
        'trg_fin_loan_payment_locked',
        'trg_fin_loan_payment_no_delete',
        'trg_fin_adjustment_no_update',
        'trg_fin_adjustment_no_delete',
        'trg_fin_cat_code_locked',
        'trg_fin_cat_parent_guard_insert',
        'trg_fin_cat_parent_guard_update',
        'trg_fin_cat_no_delete_used',
        'trg_fin_exp_no_delete',
        'trg_fin_exp_posted_locked',
        'trg_fin_exp_voided_final',
        'trg_fin_exp_void_guard',
        'trg_fin_exp_insert_itemized_guard',
        'trg_fin_exp_post_guard',
        'trg_fin_exp_sub_guard_insert',
        'trg_fin_exp_sub_guard_update',
        'trg_fin_exp_item_insert_guard',
        'trg_fin_exp_item_no_update',
        'trg_fin_exp_item_no_delete',
        'trg_payments_expense_guard',
        'trg_payments_tx_link_once',
        'trg_fin_account_no_delete_expense',
        'trg_mkt_batch_confirmed_locked',
        'trg_mkt_batch_no_delete',
        'trg_mkt_rows_no_delete_confirmed',
        'trg_mkt_settle_locked_after_payout',
        'trg_mkt_settle_no_delete_paid',
        'trg_mkt_lines_no_update',
        'trg_mkt_lines_no_delete',
        'trg_payments_settlement_guard',
        'trg_mkt_sku_map_no_delete_used',
        'trg_ads_batch_confirmed_locked',
        'trg_ads_batch_no_delete',
        'trg_ads_rows_no_delete_confirmed',
        'trg_mkt_corr_no_delete',
        'trg_mkt_corr_no_edit',
        'trg_mkt_corr_revert_final',
        'trg_mkt_rows_raw_json_locked',
        'trg_mkt_excl_no_delete',
        'trg_mkt_excl_no_edit',
        'trg_mkt_excl_revoke_final',
        'trg_mkt_pmap_no_delete',
        'trg_mkt_pmap_identity_locked',
        'trg_mkt_mhist_no_delete',
        'trg_mkt_mhist_no_edit',
        'trg_mkt_sku_map_status_guard',
        'trg_mkt_sku_map_status_guard_upd',
        // v19 — fondasi import marketplace (bukti keuangan & perbaikan ID).
        'trg_mkt_fr_no_delete',
        'trg_mkt_fr_no_update',
        'trg_mkt_fpf_no_delete',
        'trg_mkt_fpf_no_update',
        'trg_mkt_frf_no_delete',
        'trg_mkt_frf_no_update',
        'trg_mkt_fp_no_delete',
        'trg_mkt_fp_no_update',
        'trg_mkt_wd_no_delete',
        'trg_mkt_wd_link_only',
        'trg_mkt_wd_recorded_final',
        'trg_mkt_idrep_no_delete',
        // v20 — integrasi API marketplace (riwayat sinkronisasi append-only).
        'trg_mpapi_log_no_update',
        'trg_mpapi_log_no_delete',
    ];
}

function stored_schema_version(): int
{
    try {
        $value = db_value("SELECT value FROM meta WHERE key = 'schema_version'");

        return $value === null ? 0 : (int) $value;
    } catch (PDOException $e) {
        return 0;   // tabel meta belum ada → instalasi baru
    }
}

/** True bila skema sudah versi terbaru DAN trigger wajibnya ada. */
function schema_is_current(): bool
{
    if (stored_schema_version() < SCHEMA_VERSION) {
        return false;
    }
    foreach (required_triggers() as $trigger) {
        if (!db_value("SELECT name FROM sqlite_master WHERE type = 'trigger' AND name = :n", [':n' => $trigger])) {
            return false;
        }
    }

    return true;
}

/**
 * Pastikan skema siap. Aman dipanggil setiap request (cepat setelah terpasang),
 * idempoten, dan seluruh perubahan dijalankan dalam SATU transaksi.
 */
/**
 * Trigger identitas pesanan — SATU sumber definisi (instalasi baru & migrasi).
 *
 * `source_location` sengaja TIDAK termasuk di sini: sumber stok boleh dikoreksi
 * selama belum ada pergerakan stok, dan dikunci oleh sales_location_trigger_sql().
 */
function sales_identity_trigger_sql(): string
{
    return "CREATE TRIGGER IF NOT EXISTS trg_sales_identity_locked
            BEFORE UPDATE ON sales_orders
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Identitas & nominal pesanan terkunci setelah keluar dari DRAFT')
                WHERE OLD.status <> 'DRAFT'
                  AND (NEW.number              IS NOT OLD.number
                    OR NEW.channel             IS NOT OLD.channel
                    OR NEW.offline_category_id IS NOT OLD.offline_category_id
                    OR NEW.is_income           IS NOT OLD.is_income
                    OR NEW.order_date          IS NOT OLD.order_date
                    OR NEW.customer_name       IS NOT OLD.customer_name
                    OR NEW.customer_phone      IS NOT OLD.customer_phone
                    OR NEW.subtotal_minor      IS NOT OLD.subtotal_minor
                    OR NEW.discount_minor      IS NOT OLD.discount_minor
                    OR NEW.shipping_minor      IS NOT OLD.shipping_minor
                    OR NEW.other_minor         IS NOT OLD.other_minor
                    OR NEW.total_minor         IS NOT OLD.total_minor)
                  -- Pengecualian TERBATAS: hanya subtotal & total yang boleh berubah,
                  -- dan hanya bila cocok PERSIS dengan grant koreksi yang masih aktif.
                  AND NOT EXISTS (
                        SELECT 1 FROM marketplace_order_total_grants g
                         WHERE g.order_id = OLD.id
                           AND NEW.subtotal_minor = g.subtotal_minor
                           AND NEW.total_minor    = g.total_minor
                           AND NEW.number              IS OLD.number
                           AND NEW.channel             IS OLD.channel
                           AND NEW.offline_category_id IS OLD.offline_category_id
                           AND NEW.is_income           IS OLD.is_income
                           AND NEW.order_date          IS OLD.order_date
                           AND NEW.customer_name       IS OLD.customer_name
                           AND NEW.customer_phone      IS OLD.customer_phone
                           AND NEW.discount_minor      IS OLD.discount_minor
                           AND NEW.shipping_minor      IS OLD.shipping_minor
                           AND NEW.other_minor         IS OLD.other_minor
                  );
            END";
}

/**
 * Pengunci sumber stok pesanan.
 *
 * Koreksi lokasi (Gudang ↔ HomeStore) hanya mungkin selama pesanan BELUM
 * mengeluarkan stok. Setelah `shipped_at` terisi atau sudah ada baris ledger
 * SALE untuk pesanan itu, nilainya terkunci permanen — histori stok tidak bisa
 * dipindahkan ke lokasi lain (dan tidak boleh, karena barangnya sudah keluar).
 */
function sales_location_trigger_sql(): string
{
    return "CREATE TRIGGER IF NOT EXISTS trg_sales_location_locked
            BEFORE UPDATE OF source_location ON sales_orders
            FOR EACH ROW
            WHEN NEW.source_location IS NOT OLD.source_location
            BEGIN
                SELECT RAISE(ABORT, 'Sumber stok pesanan terkunci: barang sudah diserahkan / sudah ada pergerakan stok')
                WHERE OLD.shipped_at IS NOT NULL
                   OR EXISTS (SELECT 1 FROM stock_ledger
                               WHERE source_type = 'SALES' AND source_id = OLD.id);
            END";
}

function ensure_schema(): void
{
    static $done = false;
    if ($done) {
        return;
    }

    if (!is_dir(session_dir())) {
        @mkdir(session_dir(), 0775, true);
    }

    if (schema_is_current()) {
        $done = true;
        return;
    }

    $currentVersion = stored_schema_version();

    // v17: rebuild tabel pemetaan harus di LUAR transaksi (FK dimatikan sementara).
    if ($currentVersion < 17) {
        migration_v17_prepare_product_maps(db());
    }

    db_transaction(function (PDO $pdo) use ($currentVersion): void {
        foreach (schema_statements() as $sql) {
            $pdo->exec($sql);
        }

        seed_permissions($pdo);
        seed_roles($pdo);
        seed_company($pdo);

        // Migrasi berversi (tahap berikutnya menambah v3, v4, … di sini).
        if ($currentVersion < 1) {
            migration_v1_foundation($pdo);
        }
        if ($currentVersion < 2) {
            migration_v2_products($pdo);
        }
        if ($currentVersion < 3) {
            migration_v3_production($pdo);
        }
        if ($currentVersion < 4) {
            migration_v4_stock($pdo);
        }
        if ($currentVersion < 5) {
            migration_v5_homestore($pdo);
        }
        if ($currentVersion < 6) {
            migration_v6_hpp($pdo);
        }
        if ($currentVersion < 7) {
            migration_v7_sales($pdo);
        }
        if ($currentVersion < 8) {
            migration_v8_returns($pdo);
        }
        if ($currentVersion < 9) {
            migration_v9_finance($pdo);
        }
        if ($currentVersion < 10) {
            migration_v10_expenses($pdo);
        }
        if ($currentVersion < 11) {
            migration_v11_marketplace($pdo);
        }
        if ($currentVersion < 12) {
            migration_v12_reports($pdo);
        }
        if ($currentVersion < 13) {
            migration_v13_trash($pdo);
        }
        if ($currentVersion < 14) {
            migration_v14_sales_source_correction($pdo);
        }
        if ($currentVersion < 15) {
            migration_v15_marketplace_corrections($pdo);
        }
        if ($currentVersion < 16) {
            migration_v16_marketplace_stage_c($pdo);
        }
        if ($currentVersion < 17) {
            migration_v17_sku_maps_status($pdo);
        }
        if ($currentVersion < 18) {
            migration_v18_historical_import($pdo);
        }
        if ($currentVersion < 19) {
            migration_v19_marketplace_import_foundation($pdo);
        }
        if ($currentVersion < 20) {
            migration_v20_marketplace_api($pdo);
        }
        if ($currentVersion < 21) {
            migration_v21_marketplace_auto_ship($pdo);
        }
        if ($currentVersion < 22) {
            migration_v22_marketplace_finance_api($pdo);
        }

        $pdo->prepare(
            "INSERT INTO meta (key, value) VALUES ('schema_version', :v)
             ON CONFLICT(key) DO UPDATE SET value = excluded.value"
        )->execute([':v' => (string) SCHEMA_VERSION]);
    });

    $done = true;
}

/**
 * v1: penanda fondasi.
 * Tabel platform sudah dibuat oleh schema_statements(); tidak ada data bisnis.
 */
function migration_v1_foundation(PDO $pdo): void
{
    $pdo->prepare("INSERT INTO meta (key, value) VALUES ('app', :v) ON CONFLICT(key) DO NOTHING")
        ->execute([':v' => 'MOONCALLS NEXT']);

    $pdo->prepare("INSERT INTO meta (key, value) VALUES ('foundation_stage', :v) ON CONFLICT(key) DO NOTHING")
        ->execute([':v' => 'S1']);
}

/**
 * v2 (S2): master Series/Produk/Varian/SKU.
 *
 * Tabel + index + trigger dibuat oleh schema_statements() (idempoten), jadi migrasi ini
 * hanya mencatat tahap. TIDAK ada data bisnis yang dibuat otomatis dan TIDAK ada
 * perubahan permission: modul `product.series`/`product.products` sudah terdaftar
 * sejak S1 (grant-nya sudah ada, termasuk penyesuaian manual role).
 */
function migration_v2_products(PDO $pdo): void
{
    $pdo->prepare("INSERT INTO meta (key, value) VALUES ('products_stage', :v)
                   ON CONFLICT(key) DO UPDATE SET value = excluded.value")
        ->execute([':v' => 'S2']);
}

/**
 * v3 (S3): produksi per batch.
 *
 * Tabel + index + trigger dibuat oleh schema_statements() (idempoten), jadi migrasi ini
 * hanya mencatat tahap. TIDAK ada data bisnis contoh, TIDAK ada perubahan permission
 * (modul `production.batches` sudah terdaftar sejak S1 beserta grant-nya), dan TIDAK ada
 * tabel stok/keuangan: produksi hanya mencatat hasil (bagus/cacat/ditolak).
 */
function migration_v3_production(PDO $pdo): void
{
    $pdo->prepare("INSERT INTO meta (key, value) VALUES ('production_stage', :v)
                   ON CONFLICT(key) DO UPDATE SET value = excluded.value")
        ->execute([':v' => 'S3']);
}

/**
 * v4 (S4): stok & FIFO.
 *
 * Tabel + index + trigger dibuat oleh schema_statements() (idempoten). Migrasi ini
 * hanya mencatat tahap; TIDAK menulis stok apa pun secara otomatis — stok masuk
 * hanya berasal dari penerimaan produksi GOOD yang diposting (dan itu idempoten).
 */
function migration_v4_stock(PDO $pdo): void
{
    $pdo->prepare("INSERT INTO meta (key, value) VALUES ('stock_stage', :v)
                   ON CONFLICT(key) DO UPDATE SET value = excluded.value")
        ->execute([':v' => 'S4']);
}

/**
 * v5 (S5): transfer HomeStore.
 *
 * Tabel + index + trigger dibuat oleh schema_statements() (idempoten). Migrasi ini hanya
 * mencatat tahap. TIDAK ada transfer yang dibuat otomatis dan TIDAK ada data contoh:
 * perpindahan stok hanya terjadi bila operator benar-benar membuat dokumen transfer.
 */
function migration_v5_homestore(PDO $pdo): void
{
    $pdo->prepare("INSERT INTO meta (key, value) VALUES ('homestore_stage', :v)
                   ON CONFLICT(key) DO UPDATE SET value = excluded.value")
        ->execute([':v' => 'S5']);
}

/**
 * v6 (S6): HPP manual (referensi).
 *
 * Tabel + index + trigger dibuat oleh schema_statements() (idempoten). Migrasi ini
 * hanya mencatat tahap. TIDAK ada nilai HPP yang dibuat otomatis (tidak ada angka
 * karangan), TIDAK ada perubahan permission (modul `production.hpp` sudah ada sejak
 * S1), dan TIDAK ada tabel keuangan/stok baru.
 */
function migration_v6_hpp(PDO $pdo): void
{
    $pdo->prepare("INSERT INTO meta (key, value) VALUES ('hpp_stage', :v)
                   ON CONFLICT(key) DO UPDATE SET value = excluded.value")
        ->execute([':v' => 'S6']);
}

/**
 * v7 (S7): penjualan offline.
 *
 * Tabel + index + trigger dibuat oleh schema_statements() (idempoten). Migrasi ini:
 *  1. mencatat tahap,
 *  2. menanam 5 kategori offline awal (HomeStore/Reseller/Owner/Endorse/Giveaway)
 *     sebagai KONFIGURASI (bukan data bisnis) — idempoten via ON CONFLICT DO NOTHING,
 *     jadi kategori yang diubah pemilik tidak pernah ditimpa,
 *  3. memberi WAREHOUSE izin CREATE+EDIT `sales.fulfillment` (penyerahan barang =
 *     pekerjaan gudang; sebelumnya hanya VIEW). Penambahan grant terarah, bukan
 *     membuka modul baru.
 *
 * TIDAK ada pesanan/pembayaran contoh yang dibuat.
 */
function migration_v7_sales(PDO $pdo): void
{
    $now = now();

    foreach (offline_category_seed() as $category) {
        $pdo->prepare(
            "INSERT INTO offline_categories
                (code, name, is_income, source_location, sort_order, status, is_system, created_at, updated_at)
             VALUES (:code, :name, :income, :loc, :sort, 'ACTIVE', 1, :created, :updated)
             ON CONFLICT(code) DO NOTHING"
        )->execute([
            ':code' => $category['code'], ':name' => $category['name'],
            ':income' => $category['is_income'], ':loc' => $category['source_location'],
            ':sort' => $category['sort_order'], ':created' => $now, ':updated' => $now,
        ]);
    }

    foreach (['CREATE', 'EDIT'] as $action) {
        $pdo->prepare(
            "INSERT OR IGNORE INTO role_permissions (role_id, permission_id, created_at)
             SELECT r.id, p.id, :at
               FROM roles r, permissions p
              WHERE r.code = 'WAREHOUSE' AND p.module = 'sales.fulfillment' AND p.action = :action"
        )->execute([':at' => $now, ':action' => $action]);
    }

    $pdo->prepare("INSERT INTO meta (key, value) VALUES ('sales_stage', :v)
                   ON CONFLICT(key) DO UPDATE SET value = excluded.value")
        ->execute([':v' => 'S7']);
}

/**
 * v8 (S8): retur & refund.
 *
 * Tabel + index + trigger dibuat oleh schema_statements() (idempoten). Migrasi ini:
 *  1. mencatat tahap,
 *  2. memberi WAREHOUSE izin VIEW+EDIT `sales.returns` (menerima & memeriksa barang
 *     kembali adalah pekerjaan gudang) dan FINANCE izin VIEW (sumber data refund untuk
 *     S9). Keduanya grant terarah; penyesuaian manual admin tetap utuh.
 *
 * TIDAK ada dokumen retur/refund contoh yang dibuat.
 */
function migration_v8_returns(PDO $pdo): void
{
    $now = now();

    $grants = [
        ['WAREHOUSE', 'VIEW'], ['WAREHOUSE', 'EDIT'],
        ['FINANCE', 'VIEW'],
    ];
    foreach ($grants as [$role, $action]) {
        $pdo->prepare(
            "INSERT OR IGNORE INTO role_permissions (role_id, permission_id, created_at)
             SELECT r.id, p.id, :at FROM roles r, permissions p
              WHERE r.code = :role AND p.module = 'sales.returns' AND p.action = :action"
        )->execute([':at' => $now, ':role' => $role, ':action' => $action]);
    }

    $pdo->prepare("INSERT INTO meta (key, value) VALUES ('returns_stage', :v)
                   ON CONFLICT(key) DO UPDATE SET value = excluded.value")
        ->execute([':v' => 'S8']);
}

/**
 * v9 (S9): keuangan inti.
 *
 * Tabel + index + trigger dibuat oleh schema_statements() (idempoten). Migrasi ini:
 *  1. mencatat tahap,
 *  2. PROVISIONING dua akun Kas & Bank (saldo awal 0) — konfigurasi sistem, bukan
 *     transaksi bisnis: tanpa akun, kas tidak bisa dicatat sama sekali,
 *  3. PROVISIONING target modal pemilik (Fauzi & Alifudin Rp10.000.000) sesuai
 *     keputusan pemilik; nilai yang sudah diubah pemilik TIDAK ditimpa
 *     (ON CONFLICT DO NOTHING),
 *  4. menambah kolom `account_id` pada `sales_refunds` (akun kas keluar refund;
 *     nullable → ditentukan saat refund dicatat ke kas pada S9).
 *
 * TIDAK ada modal, pinjaman, pemasukan, refund, atau transfer contoh.
 */
function migration_v9_finance(PDO $pdo): void
{
    $now = now();

    // 1) Akun Kas & Bank (konfigurasi).
    foreach ([
        ['code' => 'KAS', 'name' => 'Kas', 'type' => 'CASH', 'sort' => 10],
        ['code' => 'BANK', 'name' => 'Bank', 'type' => 'BANK', 'sort' => 20],
    ] as $account) {
        $pdo->prepare(
            "INSERT INTO finance_accounts
                (code, name, type, opening_balance_minor, opening_date, sort_order, status,
                 is_system, created_at, updated_at)
             VALUES (:code, :name, :type, 0, :odate, :sort, 'ACTIVE', 1, :created, :updated)
             ON CONFLICT(code) DO NOTHING"
        )->execute([
            ':code' => $account['code'], ':name' => $account['name'],
            ':type' => $account['type'], ':odate' => $now,
            ':sort' => $account['sort'], ':created' => $now, ':updated' => $now,
        ]);
    }

    // 2) Target modal pemilik (konfigurasi; tidak menimpa nilai yang sudah diubah).
    foreach (['Fauzi', 'Alifudin'] as $owner) {
        $pdo->prepare(
            "INSERT INTO finance_owner_targets (owner_name, target_minor, created_at, updated_at)
             VALUES (:owner, 1000000000, :created, :updated)
             ON CONFLICT(owner_name) DO NOTHING"
        )->execute([':owner' => $owner, ':created' => $now, ':updated' => $now]);
    }

    // 3) Kolom akun refund (nullable).
    schema_add_column_if_missing($pdo, 'sales_refunds', 'account_id', 'INTEGER');

    $pdo->prepare("INSERT INTO meta (key, value) VALUES ('finance_stage', :v)
                   ON CONFLICT(key) DO UPDATE SET value = excluded.value")
        ->execute([':v' => 'S9']);
}

/**
 * Trigger penautan pembayaran → transaksi kas.
 *
 * Satu pembayaran tidak boleh DIPINDAH ke transaksi kas lain (nilai → nilai lain).
 * Pelepasan tautan (nilai → NULL) tetap diizinkan untuk koreksi administratif;
 * jaminan "satu pembayaran = satu transaksi" dijaga unique index
 * idx_fin_tx_source_unique(source_type, source_id) WHERE status='POSTED'.
 *
 * Dipakai schema_statements() DAN migration_v10_expenses() (drop + create ulang)
 * supaya database yang sudah pernah membuat definisi lama ikut diperbarui.
 */
function payments_tx_link_once_sql(): string
{
    return "CREATE TRIGGER IF NOT EXISTS trg_payments_tx_link_once
            BEFORE UPDATE ON payments
            FOR EACH ROW
            WHEN OLD.finance_tx_id IS NOT NULL
             AND NEW.finance_tx_id IS NOT NULL
             AND NEW.finance_tx_id IS NOT OLD.finance_tx_id
            BEGIN
                SELECT RAISE(ABORT, 'Pembayaran ini sudah tertaut ke transaksi kas lain');
            END";
}

/**
 * Blueprint kategori pengeluaran — DIAMBIL dari aplikasi lama v26
 * (`finance_expense_category_blueprint()`), bukan dikarang.
 *
 * Tujuh kategori utama + subkategori final, ditambah:
 *  · OTHER_EXPENSE  = jaring pengaman untuk pengeluaran yang benar-benar tidak
 *                     masuk tujuh kategori (tetap ada di aplikasi lama).
 *  · MARKETPLACE    = struktur lama untuk biaya marketplace. Di MOONCALLS NEXT
 *                     potongan marketplace BUKAN pengeluaran (net pencairan),
 *                     jadi kategori ini ditanam INACTIVE: tidak bisa dipilih
 *                     pada pengeluaran manual, tetapi tetap tersedia bila nanti
 *                     dibutuhkan dan bisa diaktifkan lewat tab Kategori.
 */
function expense_category_blueprint(): array
{
    return [
        'PRODUCTION' => ['name' => 'Produksi', 'sort' => 10, 'subs' => [
            'PROD_KAIN'      => ['name' => 'Kain / Bahan Baku', 'sort' => 11],
            'PROD_PURING'    => ['name' => 'Puring', 'sort' => 12],
            'PROD_KOMPONEN'  => ['name' => 'Komponen Produksi', 'sort' => 13],
            'PROD_ZIPPER'    => ['name' => 'Zipper / Stopper', 'sort' => 14],
            'PROD_KONVEKSI'  => ['name' => 'Jasa Konveksi', 'sort' => 15],
            'PROD_JAHIT'     => ['name' => 'Jahit', 'sort' => 16],
            'PROD_BORDIR'    => ['name' => 'Bordir', 'sort' => 17],
            'PROD_SABLON'    => ['name' => 'Sablon / DTF', 'sort' => 18],
            'PROD_LAIN'      => ['name' => 'Produksi Lainnya', 'sort' => 19],
        ]],
        'PACKAGING' => ['name' => 'Packaging', 'sort' => 20, 'subs' => [
            'PKG_LABEL_WOVEN'    => ['name' => 'Label Woven', 'sort' => 21],
            'PKG_LABEL_SATIN'    => ['name' => 'Label Satin', 'sort' => 22],
            'PKG_HANGTAG'        => ['name' => 'Hangtag', 'sort' => 23],
            'PKG_PLASTIK_BENING' => ['name' => 'Plastik Bening', 'sort' => 24],
            'PKG_PLASTIK_HITAM'  => ['name' => 'Plastik Hitam Paket', 'sort' => 25],
            'PKG_TYC'            => ['name' => 'Thank You Card', 'sort' => 26],
            'PKG_STIKER'         => ['name' => 'Sticker', 'sort' => 27],
            'PKG_TOTEBAG'        => ['name' => 'Totebag', 'sort' => 28],
            'PKG_LAIN'           => ['name' => 'Packaging Lainnya', 'sort' => 29],
        ]],
        'MARKETING' => ['name' => 'Marketing', 'sort' => 30, 'subs' => [
            'MKT_ADVERTISING'  => ['name' => 'Advertising', 'sort' => 31],
            'MKT_SHOPEE_ADS'   => ['name' => 'Shopee Ads', 'sort' => 32],
            'MKT_TIKTOK_ADS'   => ['name' => 'TikTok Ads', 'sort' => 33],
            'MKT_AFFILIATE'    => ['name' => 'Affiliate', 'sort' => 34],
            'MKT_ENDORSEMENT'  => ['name' => 'Endorsement', 'sort' => 35],
            'MKT_PROMO'        => ['name' => 'Promosi', 'sort' => 36],
            'MKT_KONTEN'       => ['name' => 'Konten / Desain', 'sort' => 37],
            'MKT_LAIN'         => ['name' => 'Marketing Lainnya', 'sort' => 38],
        ]],
        'OPERATIONAL' => ['name' => 'Operasional', 'sort' => 40, 'subs' => [
            'OPS_ATK'        => ['name' => 'ATK', 'sort' => 41],
            'OPS_ADMIN'      => ['name' => 'Administrasi', 'sort' => 42],
            'OPS_KONSUMSI'   => ['name' => 'Konsumsi', 'sort' => 43],
            'OPS_KEBUTUHAN'  => ['name' => 'Kebutuhan Usaha', 'sort' => 44],
            'OPS_LAIN'       => ['name' => 'Operasional Lainnya', 'sort' => 45],
        ]],
        'EQUIPMENT' => ['name' => 'Peralatan', 'sort' => 50, 'subs' => [
            'EQP_BELI'        => ['name' => 'Pembelian Peralatan', 'sort' => 51],
            'EQP_ELEKTRONIK'  => ['name' => 'Perangkat Elektronik', 'sort' => 52],
            'EQP_PERAWATAN'   => ['name' => 'Perawatan', 'sort' => 53],
            'EQP_PERBAIKAN'   => ['name' => 'Perbaikan', 'sort' => 54],
            'EQP_LAIN'        => ['name' => 'Peralatan Lainnya', 'sort' => 55],
        ]],
        'UTILITIES' => ['name' => 'Utilitas', 'sort' => 60, 'subs' => [
            'UTL_LISTRIK'    => ['name' => 'Listrik', 'sort' => 61],
            'UTL_INTERNET'   => ['name' => 'Internet', 'sort' => 62],
            'UTL_AIR'        => ['name' => 'Air', 'sort' => 63],
            'UTL_TELEPON'    => ['name' => 'Telepon', 'sort' => 64],
            'UTL_LANGGANAN'  => ['name' => 'Langganan', 'sort' => 65],
            'UTL_LAIN'       => ['name' => 'Utilitas Lainnya', 'sort' => 66],
        ]],
        'TRANSPORT' => ['name' => 'Transportasi', 'sort' => 70, 'subs' => [
            'TRP_BELI'        => ['name' => 'Transportasi Pembelian', 'sort' => 71],
            'TRP_AMBIL'       => ['name' => 'Pengambilan Barang', 'sort' => 72],
            'TRP_KIRIM_BAHAN' => ['name' => 'Pengiriman Bahan', 'sort' => 73],
            'TRP_PERJALANAN'  => ['name' => 'Perjalanan Usaha', 'sort' => 74],
            'TRP_BENSIN'      => ['name' => 'Bensin', 'sort' => 75],
            'TRP_PENGIRIMAN'  => ['name' => 'Pengiriman', 'sort' => 76],
            'TRP_LAIN'        => ['name' => 'Transportasi Lainnya', 'sort' => 77],
        ]],
        'OTHER_EXPENSE' => ['name' => 'Pengeluaran Lainnya', 'sort' => 80, 'subs' => []],
        'MARKETPLACE' => ['name' => 'Marketplace', 'sort' => 90, 'status' => 'INACTIVE', 'subs' => [
            'MPL_ADMIN'      => ['name' => 'Biaya Administrasi Marketplace', 'sort' => 91],
            'MPL_SERVICE'    => ['name' => 'Biaya Layanan Marketplace', 'sort' => 92],
            'MPL_COMMISSION' => ['name' => 'Komisi Affiliate/Marketplace', 'sort' => 93],
            'MPL_CAMPAIGN'   => ['name' => 'Promosi dan Campaign Marketplace', 'sort' => 94],
            'MPL_OTHER'      => ['name' => 'Biaya Marketplace Lainnya', 'sort' => 95],
        ]],
    ];
}

/**
 * v10 (S10): kategori pengeluaran + dokumen pengeluaran.
 *
 * ADDITIVE:
 *  · tabel/index/trigger sudah dibuat schema_statements() (IF NOT EXISTS)
 *  · kategori blueprint ditanam ON CONFLICT DO NOTHING → edit/nonaktif oleh
 *    pemilik TIDAK pernah ditimpa bila migrasi dijalankan ulang
 *  · TIDAK ada data bisnis (pengeluaran/pembayaran) yang dibuat
 *  · TIDAK ada grant baru: modul `finance.expense` sudah ada sejak S1
 *    (permission & grant role sudah terdaftar)
 */
function migration_v10_expenses(PDO $pdo): void
{
    $now = now();

    // Definisi trigger penautan pembayaran dipastikan versi terbaru (idempoten).
    $pdo->exec('DROP TRIGGER IF EXISTS trg_payments_tx_link_once');
    $pdo->exec(payments_tx_link_once_sql());

    $insert = $pdo->prepare(
        "INSERT INTO finance_categories
            (code, name, kind, parent_id, sort_order, status, is_system, created_at, updated_at)
         VALUES (:code, :name, 'EXPENSE', :parent, :sort, :status, 1, :created, :updated)
         ON CONFLICT(code) DO NOTHING"
    );
    $find = $pdo->prepare("SELECT id FROM finance_categories WHERE code = :code");

    foreach (expense_category_blueprint() as $code => $def) {
        $status = (string) ($def['status'] ?? 'ACTIVE');

        $insert->execute([
            ':code' => $code, ':name' => $def['name'], ':parent' => null,
            ':sort' => $def['sort'], ':status' => $status,
            ':created' => $now, ':updated' => $now,
        ]);

        $find->execute([':code' => $code]);
        $parentId = (int) $find->fetchColumn();
        if ($parentId <= 0) {
            continue;
        }

        foreach ($def['subs'] as $subCode => $sub) {
            $insert->execute([
                ':code' => $subCode, ':name' => $sub['name'], ':parent' => $parentId,
                ':sort' => $sub['sort'], ':status' => $status,
                ':created' => $now, ':updated' => $now,
            ]);
        }
    }

    $pdo->prepare("INSERT INTO meta (key, value) VALUES ('expense_stage', :v)
                   ON CONFLICT(key) DO UPDATE SET value = excluded.value")
        ->execute([':v' => 'S10']);
}

/**
 * v11 (S11): marketplace Shopee & TikTok Shop.
 *
 * ADDITIVE:
 *  · tabel/index/trigger dibuat schema_statements() (IF NOT EXISTS)
 *  · tidak ada data bisnis (batch, order, settlement) yang dibuat
 *  · grant terarah: FINANCE hanya VIEW pada sales.shopee & sales.tiktok
 *    (melihat settlement & mencatat pencairan sebagai wewenang finance.cash)
 */
function migration_v11_marketplace(PDO $pdo): void
{
    $now = now();

    $financeRole = $pdo->prepare("SELECT id FROM roles WHERE code = 'FINANCE'");
    $financeRole->execute();
    $financeId = (int) $financeRole->fetchColumn();

    if ($financeId > 0) {
        $findPermission = $pdo->prepare(
            "SELECT id FROM permissions WHERE module = :m AND action = 'VIEW'"
        );
        $grant = $pdo->prepare(
            "INSERT OR IGNORE INTO role_permissions (role_id, permission_id, created_at)
             VALUES (:role, :permission, :at)"
        );
        foreach (['sales.shopee', 'sales.tiktok'] as $module) {
            $findPermission->execute([':m' => $module]);
            $permissionId = (int) $findPermission->fetchColumn();
            if ($permissionId > 0) {
                $grant->execute([':role' => $financeId, ':permission' => $permissionId, ':at' => $now]);
            }
        }
    }

    $pdo->prepare("INSERT INTO meta (key, value) VALUES ('marketplace_stage', :v)
                   ON CONFLICT(key) DO UPDATE SET value = excluded.value")
        ->execute([':v' => 'S11']);
}

/**
 * v12 (S12): laporan + import advertising.
 *
 * ADDITIVE:
 *  · tabel/index/trigger `ads_*` dibuat schema_statements() (IF NOT EXISTS)
 *  · TIDAK ada data bisnis (batch iklan, laporan) yang dibuat
 *  · satu grant terarah: FINANCE VIEW `reports.marketplace` (melihat settlement
 *    & pencairan tanpa boleh mengubah apa pun — halaman laporan read-only)
 */
function migration_v12_reports(PDO $pdo): void
{
    $now = now();

    $financeRole = $pdo->prepare("SELECT id FROM roles WHERE code = 'FINANCE'");
    $financeRole->execute();
    $financeId = (int) $financeRole->fetchColumn();

    if ($financeId > 0) {
        $findPermission = $pdo->prepare(
            "SELECT id FROM permissions WHERE module = 'reports.marketplace' AND action = 'VIEW'"
        );
        $findPermission->execute();
        $permissionId = (int) $findPermission->fetchColumn();
        if ($permissionId > 0) {
            $pdo->prepare(
                "INSERT OR IGNORE INTO role_permissions (role_id, permission_id, created_at)
                 VALUES (:role, :permission, :at)"
            )->execute([':role' => $financeId, ':permission' => $permissionId, ':at' => $now]);
        }
    }

    $pdo->prepare("INSERT INTO meta (key, value) VALUES ('reports_stage', :v)
                   ON CONFLICT(key) DO UPDATE SET value = excluded.value")
        ->execute([':v' => 'S12']);
}

/**
 * v13: Sampah Data (Recycle Bin).
 *
 * Tabel `trash_items` + index dibuat oleh schema_statements() (idempoten).
 * Di sini hanya: penanda tahap + grant permission untuk modul baru
 * `settings.trash` (role yang sudah punya grant tidak diisi ulang oleh
 * seed_roles(), jadi grant-nya ditambahkan eksplisit).
 *
 * TIDAK ada perubahan pada tabel bisnis, tidak ada data yang dihapus/diubah.
 */
function migration_v13_trash(PDO $pdo): void
{
    $now = now();
    $sql = "INSERT OR IGNORE INTO role_permissions (role_id, permission_id, created_at)
            SELECT r.id, p.id, :at
              FROM roles r
              JOIN permissions p ON p.module = 'settings.trash' AND p.action IN (%s)
             WHERE r.code = :role";

    $grant = static function (string $role, string $actions) use ($pdo, $sql, $now): void {
        $pdo->prepare(sprintf($sql, $actions))->execute([':at' => $now, ':role' => $role]);
    };

    // OWNER: seluruh aksi (termasuk hapus permanen).
    $grant('OWNER', "'VIEW','CREATE','EDIT','DELETE','APPROVE'");
    // ADMIN: melihat & memulihkan saja. Hapus permanen = otorisasi khusus.
    $grant('ADMIN', "'VIEW','EDIT'");

    $pdo->prepare("INSERT INTO meta (key, value) VALUES ('trash_stage', :v)
                   ON CONFLICT(key) DO UPDATE SET value = excluded.value")
        ->execute([':v' => 'R1']);
}

/**
 * v14 — KOREKSI SUMBER STOK PESANAN (R2).
 *
 * Bukan perubahan data: hanya definisi trigger. Setelah migrasi ini,
 * `sales_orders.source_location` boleh dikoreksi selama pesanan belum
 * mengeluarkan stok (dipakai `sales_correct_source_location()`), dan tetap
 * terkunci permanen begitu barang sudah diserahkan.
 *
 * AKTIF sejak 2026-12-09 (disetujui pemilik). Aktivasi memerlukan tiga hal:
 *  1. ensure_schema(): `if ($currentVersion < 14) migration_v14_sales_source_correction($pdo);`
 *  2. lib/config.php: SCHEMA_VERSION = 14
 *  3. required_triggers(): 'trg_sales_location_locked'
 * Tanpa ketiganya, `schema_is_current()` akan terus false dan migrasi diulang tiap request.
 */
function migration_v14_sales_source_correction(PDO $pdo): void
{
    // CREATE TRIGGER IF NOT EXISTS tidak mengganti trigger yang sudah ada,
    // jadi trigger identitas lama harus dilepas lebih dulu.
    $pdo->exec('DROP TRIGGER IF EXISTS trg_sales_identity_locked');
    $pdo->exec(sales_identity_trigger_sql());

    $pdo->exec('DROP TRIGGER IF EXISTS trg_sales_location_locked');
    $pdo->exec(sales_location_trigger_sql());

    $pdo->prepare("INSERT INTO meta (key, value) VALUES ('sales_location_correction', :v)
                   ON CONFLICT(key) DO UPDATE SET value = excluded.value")
        ->execute([':v' => 'R2']);
}

/**
 * v15 — KOREKSI DATA PESANAN MARKETPLACE (Tahap A: fondasi saja).
 *
 * Membuat tabel/index/trigger lewat marketplace_correction_statements()
 * (satu sumber dengan instalasi baru). TIDAK mengubah satu baris data pun:
 * tidak ada pesanan, item, stok, maupun keuangan yang disentuh.
 *
 * `trg_sales_items_locked` SENGAJA TIDAK dilonggarkan di tahap ini — fitur
 * koreksi belum diaktifkan, jadi tidak boleh ada jalur baru yang bisa
 * menembus penguncian item pesanan.
 */
function migration_v15_marketplace_corrections(PDO $pdo): void
{
    foreach (marketplace_correction_statements() as $sql) {
        $pdo->exec($sql);
    }

    $pdo->prepare("INSERT INTO meta (key, value) VALUES ('marketplace_correction_stage', :v)
                   ON CONFLICT(key) DO UPDATE SET value = excluded.value")
        ->execute([':v' => 'A-FOUNDATION']);
}


/**
 * v17 — PUSAT PEMETAAN SKU (status nonaktif + riwayat + kolom status SKU-map).
 * Additive untuk sku_maps (ALTER), rebuild untuk product_maps (CHECK berubah),
 * dan tabel riwayat append-only.
 */
function marketplace_mapping_statements(): array
{
    return [
        "CREATE TABLE IF NOT EXISTS marketplace_mapping_history (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            channel       TEXT NOT NULL,
            target_kind   TEXT NOT NULL,
            target_id     INTEGER NOT NULL,
            identity      TEXT,
            old_status    TEXT,
            new_status    TEXT,
            old_sku_id    INTEGER,
            new_sku_id    INTEGER,
            reason        TEXT,
            actor_id      INTEGER REFERENCES users(id),
            actor_name    TEXT,
            created_at    TEXT NOT NULL,
            CHECK (channel IN ('SHOPEE', 'TIKTOKSHOP')),
            CHECK (target_kind IN ('SKU_MAP', 'PRODUCT_MAP')),
            CHECK (LENGTH(TRIM(COALESCE(reason, 'x'))) >= 1)
        )",

        "CREATE INDEX IF NOT EXISTS idx_mkt_mhist_channel ON marketplace_mapping_history(channel, created_at DESC)",
        "CREATE INDEX IF NOT EXISTS idx_mkt_mhist_target  ON marketplace_mapping_history(target_kind, target_id, created_at DESC)",

        "CREATE TRIGGER IF NOT EXISTS trg_mkt_mhist_no_delete
            BEFORE DELETE ON marketplace_mapping_history
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Riwayat pemetaan tidak boleh dihapus');
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_mkt_mhist_no_edit
            BEFORE UPDATE ON marketplace_mapping_history
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Riwayat pemetaan bersifat tetap');
            END",

        // Status SKU-map hanya boleh ACTIVE / INACTIVE (dijaga trigger karena
        // SQLite tidak bisa menambah CHECK lewat ALTER TABLE).
        "CREATE TRIGGER IF NOT EXISTS trg_mkt_sku_map_status_guard
            BEFORE INSERT ON marketplace_sku_maps
            FOR EACH ROW
            WHEN NEW.status NOT IN ('ACTIVE', 'INACTIVE')
            BEGIN
                SELECT RAISE(ABORT, 'Status pemetaan SKU tidak dikenal');
            END",

        "CREATE TRIGGER IF NOT EXISTS trg_mkt_sku_map_status_guard_upd
            BEFORE UPDATE OF status ON marketplace_sku_maps
            FOR EACH ROW
            WHEN NEW.status NOT IN ('ACTIVE', 'INACTIVE')
            BEGIN
                SELECT RAISE(ABORT, 'Status pemetaan SKU tidak dikenal');
            END",
    ];
}

/**
 * v17 — rebuild marketplace_product_maps agar CHECK menerima 'INACTIVE'.
 *
 * SQLite tidak bisa mengubah CHECK tanpa membangun ulang tabel, dan PRAGMA
 * foreign_keys tidak berlaku di dalam transaksi → dijalankan DI LUAR transaksi
 * dengan FK dimatikan (pola yang sama dengan v15/v17 di aplikasi lama).
 * `id` dipertahankan sehingga rujukan tetap sah.
 */
function migration_v17_prepare_product_maps(PDO $pdo): void
{
    $exists = $pdo->query(
        "SELECT sql FROM sqlite_master WHERE type='table' AND name='marketplace_product_maps'"
    )->fetchColumn();
    if ($exists === false || $exists === null) {
        return; // belum ada (instalasi baru membuatnya dari schema_statements)
    }
    if (str_contains((string) $exists, "'INACTIVE'")) {
        return; // sudah versi baru
    }

    // Sentinel agar rebuild tidak terjadi dua kali jika proses terputus.
    $pdo->exec("CREATE TABLE IF NOT EXISTS _v17_pmaps_done (k TEXT PRIMARY KEY)");
    if ($pdo->query("SELECT COUNT(*) FROM _v17_pmaps_done WHERE k = 'done'")->fetchColumn() > 0) {
        return;
    }

    $pdo->exec('PRAGMA foreign_keys = OFF');
    try {
        $pdo->exec('DROP TRIGGER IF EXISTS trg_mkt_pmap_no_delete');
        $pdo->exec('DROP TRIGGER IF EXISTS trg_mkt_pmap_identity_locked');

        $pdo->exec("CREATE TABLE marketplace_product_maps_v17 (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            channel       TEXT NOT NULL,
            product_key   TEXT NOT NULL,
            variant_key   TEXT NOT NULL,
            product_label TEXT,
            variant_label TEXT,
            sku_id        INTEGER REFERENCES skus(id),
            status        TEXT NOT NULL DEFAULT 'PROPOSED',
            confidence    TEXT,
            note          TEXT,
            created_by    INTEGER REFERENCES users(id),
            created_at    TEXT NOT NULL,
            decided_by    INTEGER REFERENCES users(id),
            decided_by_name TEXT,
            decided_at    TEXT,
            CHECK (channel IN ('SHOPEE', 'TIKTOKSHOP')),
            CHECK (status IN ('PROPOSED', 'APPROVED', 'REJECTED', 'INACTIVE')),
            CHECK (status <> 'APPROVED' OR sku_id IS NOT NULL),
            CHECK (confidence IS NULL OR confidence IN ('TINGGI', 'SEDANG', 'RENDAH')),
            UNIQUE (channel, product_key, variant_key)
        )");

        $pdo->exec("INSERT INTO marketplace_product_maps_v17
                (id, channel, product_key, variant_key, product_label, variant_label, sku_id,
                 status, confidence, note, created_by, created_at, decided_by, decided_by_name, decided_at)
            SELECT id, channel, product_key, variant_key, product_label, variant_label, sku_id,
                   status, confidence, note, created_by, created_at, decided_by, decided_by_name, decided_at
              FROM marketplace_product_maps");

        $pdo->exec('DROP TABLE marketplace_product_maps');
        $pdo->exec('ALTER TABLE marketplace_product_maps_v17 RENAME TO marketplace_product_maps');
        $pdo->exec("INSERT INTO _v17_pmaps_done (k) VALUES ('done')");
    } finally {
        $pdo->exec('PRAGMA foreign_keys = ON');
    }
}

/**
 * v17 — kolom status pada marketplace_sku_maps (additive) + index.
 */
function migration_v17_sku_maps_status(PDO $pdo): void
{
    schema_add_column_if_missing($pdo, 'marketplace_sku_maps', 'status',
        "TEXT NOT NULL DEFAULT 'ACTIVE'");
    schema_add_column_if_missing($pdo, 'marketplace_sku_maps', 'updated_by', 'INTEGER');

    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mkt_sku_maps_status
                ON marketplace_sku_maps(channel, status)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mkt_pmaps_status
                ON marketplace_product_maps(channel, status)');
}

/**
 * v16 (STAGING) — Tahap C: pengecualian baris sumber + pemetaan produk/variasi.
 * Additive; tidak menyentuh data pesanan, stok, maupun keuangan.
 */
function migration_v16_marketplace_stage_c(PDO $pdo): void
{
    foreach (marketplace_stage_c_statements() as $sql) {
        $pdo->exec($sql);
    }

    // Trigger penguncian dibangun ulang agar HANYA meloloskan grant koreksi.
    $pdo->exec('DROP TRIGGER IF EXISTS trg_sales_items_locked');
    $pdo->exec(sales_items_lock_trigger_sql());
    $pdo->exec('DROP TRIGGER IF EXISTS trg_sales_identity_locked');
    $pdo->exec(sales_identity_trigger_sql());

    $pdo->prepare("INSERT INTO meta (key, value) VALUES ('marketplace_stage_c', :v)
                   ON CONFLICT(key) DO UPDATE SET value = excluded.value")
        ->execute([':v' => 'C-STAGING']);
}

/**
 * v18 — IMPOR PENJUALAN HISTORIS MARKETPLACE (additive, tanpa mengubah data).
 *
 * Kolom baru:
 *  · marketplace_import_rows.ship_date / complete_date / returned_qty
 *        tanggal kirim & selesai asli dari file Shopee + jumlah barang diretur.
 *  · marketplace_import_batches.import_mode ('LIVE' | 'HISTORICAL')
 *        memisahkan batch impor biasa dan batch impor historis.
 *  · sales_orders.historical_flag (1 = pesanan historis hasil posting historis).
 *
 * Index kolom baru dibuat DI DALAM migrasi (pada database lama kolom belum ada saat
 * schema_statements() berjalan — pelajaran v17/v21). Tidak ada tabel baru, tidak ada
 * trigger yang diubah, dan tidak ada data bisnis yang disentuh.
 */
function migration_v18_historical_import(PDO $pdo): void
{
    schema_add_column_if_missing($pdo, 'marketplace_import_rows', 'ship_date', 'TEXT');
    schema_add_column_if_missing($pdo, 'marketplace_import_rows', 'complete_date', 'TEXT');
    schema_add_column_if_missing($pdo, 'marketplace_import_rows', 'returned_qty',
        'INTEGER NOT NULL DEFAULT 0');
    schema_add_column_if_missing($pdo, 'marketplace_import_batches', 'import_mode',
        "TEXT NOT NULL DEFAULT 'LIVE'");
    schema_add_column_if_missing($pdo, 'sales_orders', 'historical_flag',
        'INTEGER NOT NULL DEFAULT 0');

    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mkt_batches_mode
                ON marketplace_import_batches(channel, import_mode)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mkt_rows_ship
                ON marketplace_import_rows(batch_id, ship_date)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_sales_historical
                ON sales_orders(historical_flag)');

    $pdo->prepare("INSERT INTO meta (key, value) VALUES ('marketplace_historical_stage', :v)
                   ON CONFLICT(key) DO UPDATE SET value = excluded.value")
        ->execute([':v' => 'H1']);
}

/** Tambah kolom bila belum ada (dipakai migrasi untuk database lama). */
function schema_add_column_if_missing(PDO $pdo, string $table, string $column, string $definition): void
{
    $exists = false;
    foreach ($pdo->query("PRAGMA table_info(" . $table . ")") as $row) {
        if ((string) $row['name'] === $column) {
            $exists = true;
            break;
        }
    }
    if (!$exists) {
        $pdo->exec("ALTER TABLE " . $table . " ADD COLUMN " . $column . " " . $definition);
    }
}

/** Ringkasan jumlah baris produksi (dipakai UI & uji). */
function production_counts(): array
{
    return [
        'batches'  => (int) db_value("SELECT COUNT(*) FROM production_batches"),
        'receipts' => (int) db_value("SELECT COUNT(*) FROM production_receipts"),
        'good'     => (int) db_value("SELECT COALESCE(SUM(qty_good),0) FROM production_receipt_items"),
        'defective' => (int) db_value("SELECT COALESCE(SUM(qty_defective),0) FROM production_receipt_items"),
        'rejected' => (int) db_value("SELECT COALESCE(SUM(qty_rejected),0) FROM production_receipt_items"),
    ];
}

/** Ringkasan jumlah baris per tabel master (dipakai UI & uji). */
function master_counts(): array
{
    return [
        'series'   => (int) db_value("SELECT COUNT(*) FROM product_series"),
        'products' => (int) db_value("SELECT COUNT(*) FROM products"),
        'variants' => (int) db_value("SELECT COUNT(*) FROM product_variants"),
        'skus'     => (int) db_value("SELECT COUNT(*) FROM skus"),
    ];
}

/** Isi tabel permissions dari registry (idempoten). */
function seed_permissions(PDO $pdo): void
{
    $now    = now();
    $insert = $pdo->prepare(
        "INSERT INTO permissions (code, module, action, name, created_at)
         VALUES (:code, :module, :action, :name, :created_at)
         ON CONFLICT(code) DO UPDATE SET module = excluded.module,
                                         action = excluded.action,
                                         name   = excluded.name"
    );

    foreach (app_modules() as $module) {
        if (!empty($module['personal'])) {
            continue;   // modul personal tidak punya permission berbasis role
        }
        foreach (app_actions() as $action => $label) {
            $insert->execute([
                ':code'       => $module['code'] . '.' . strtolower($action),
                ':module'     => $module['code'],
                ':action'     => $action,
                ':name'       => $label . ' ' . $module['label'],
                ':created_at' => $now,
            ]);
        }
    }
}

/** Role awal + default grant (hanya bila role belum punya permission). */
function seed_roles(PDO $pdo): void
{
    $now = now();

    $upsertRole = $pdo->prepare(
        "INSERT INTO roles (code, name, description, level, is_system, created_at, updated_at)
         VALUES (:code, :name, :description, :level, 1, :created_at, :updated_at)
         ON CONFLICT(code) DO UPDATE SET name        = excluded.name,
                                         description = excluded.description,
                                         level       = excluded.level,
                                         updated_at  = excluded.updated_at"
    );

    $permissions = [];
    foreach ($pdo->query("SELECT id, code, module, action FROM permissions") as $row) {
        $permissions[] = $row;
    }

    $countPerms = $pdo->prepare("SELECT COUNT(*) FROM role_permissions WHERE role_id = :id");
    $roleId     = $pdo->prepare("SELECT id FROM roles WHERE code = :code");
    $assign     = $pdo->prepare(
        "INSERT OR IGNORE INTO role_permissions (role_id, permission_id, created_at)
         VALUES (:role_id, :permission_id, :created_at)"
    );

    foreach (app_roles() as $code => $role) {
        $upsertRole->execute([
            ':code'        => $code,
            ':name'        => $role['name'],
            ':description' => $role['description'],
            ':level'       => $role['level'],
            ':created_at'  => $now,
            ':updated_at'  => $now,
        ]);

        $roleId->execute([':code' => $code]);
        $id = (int) $roleId->fetchColumn();

        $countPerms->execute([':id' => $id]);
        if ((int) $countPerms->fetchColumn() > 0) {
            continue;   // sudah pernah diisi (biarkan penyesuaian manual)
        }

        foreach ($role['grants'] as $grant) {
            foreach ($permissions as $permission) {
                if (!module_matches($grant['modules'], $permission['module'])) {
                    continue;
                }
                if (!in_array('*', $grant['actions'], true)
                    && !in_array($permission['action'], $grant['actions'], true)) {
                    continue;
                }
                $assign->execute([
                    ':role_id'       => $id,
                    ':permission_id' => $permission['id'],
                    ':created_at'    => $now,
                ]);
            }
        }
    }
}

/** Perusahaan default (satu perusahaan). */
function seed_company(PDO $pdo): void
{
    $now = now();
    $pdo->prepare(
        "INSERT INTO companies (name, code, status, country, currency, created_at, updated_at)
         VALUES (:name, :code, 'ACTIVE', 'Indonesia', 'IDR', :created_at, :updated_at)
         ON CONFLICT(code) DO NOTHING"
    )->execute([
        ':name'       => DEFAULT_COMPANY_NAME,
        ':code'       => DEFAULT_COMPANY_CODE,
        ':created_at' => $now,
        ':updated_at' => $now,
    ]);
}

function default_company(): ?array
{
    return db_one("SELECT * FROM companies WHERE code = :code", [':code' => DEFAULT_COMPANY_CODE])
        ?? db_one("SELECT * FROM companies ORDER BY id LIMIT 1");
}

/** True bila belum ada user sama sekali (dipakai halaman setup OWNER pertama). */
function has_any_user(): bool
{
    return (int) db_value("SELECT COUNT(*) FROM users") > 0;
}

/**
 * Trigger penguncian item pesanan — versi TAHAP C.
 *
 * Sama seperti v15 (item non-DRAFT terkunci), TETAPI meloloskan satu jalur saja:
 * UPDATE yang cocok PERSIS dengan baris `marketplace_correction_grants`
 * (ditulis oleh marketplace_correction_apply() di dalam transaksi yang sama).
 * Tanpa grant, perilaku identik dengan sebelumnya.
 */
function sales_items_lock_trigger_sql(): string
{
    return "CREATE TRIGGER IF NOT EXISTS trg_sales_items_locked
            BEFORE UPDATE ON sales_order_items
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Baris pesanan terkunci setelah keluar dari DRAFT')
                WHERE (SELECT status FROM sales_orders WHERE id = OLD.order_id) IS NOT 'DRAFT'
                  AND (NEW.sku_id          IS NOT OLD.sku_id
                    OR NEW.qty             IS NOT OLD.qty
                    OR NEW.price_minor     IS NOT OLD.price_minor
                    OR NEW.discount_minor  IS NOT OLD.discount_minor
                    OR NEW.line_total_minor IS NOT OLD.line_total_minor
                    OR NEW.order_id        IS NOT OLD.order_id)
                  AND NOT EXISTS (
                        SELECT 1 FROM marketplace_correction_grants g
                         WHERE g.order_item_id = OLD.id
                           AND (
                             (g.field = 'SKU'
                               AND NEW.sku_id = g.new_sku_id
                               AND NEW.qty IS OLD.qty
                               AND NEW.price_minor IS OLD.price_minor
                               AND NEW.discount_minor IS OLD.discount_minor
                               AND NEW.line_total_minor IS OLD.line_total_minor)
                             OR
                             (g.field = 'QTY'
                               AND NEW.qty = g.new_qty
                               AND NEW.sku_id IS OLD.sku_id
                               AND NEW.price_minor IS OLD.price_minor
                               AND NEW.discount_minor IS OLD.discount_minor)
                           )
                  );
            END";
}

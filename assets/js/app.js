/**
 * MOONCALLS NEXT — perilaku UI minimal (tanpa dependensi).
 *
 * 1. Sidebar drawer (mobile) + scrim.
 * 2. Grup navigasi buka/tutup (status disimpan di localStorage; grup aktif selalu terbuka).
 * 3. Menu pengguna (dropdown) dengan klik-di-luar untuk menutup.
 * 4. Konfirmasi aksi penting (data-confirm).
 * 5. Tombol lihat/sembunyikan kata sandi.
 */
(function () {
    'use strict';

    var NAV_KEY = 'mooncalls.next.nav.open';

    function readOpenGroups() {
        try {
            var raw = window.localStorage.getItem(NAV_KEY);
            var parsed = raw ? JSON.parse(raw) : [];
            return Array.isArray(parsed) ? parsed : [];
        } catch (e) {
            return [];
        }
    }

    function saveOpenGroups(list) {
        try {
            window.localStorage.setItem(NAV_KEY, JSON.stringify(list));
        } catch (e) {
            /* localStorage tidak tersedia: abaikan (menu tetap berfungsi) */
        }
    }

    // ---------------------------------------------------------------- sidebar
    var sidebar = document.querySelector('[data-sidebar]');
    var scrim = document.querySelector('[data-sidebar-close]');

    function closeSidebar() {
        if (sidebar) { sidebar.classList.remove('is-open'); }
        if (scrim) { scrim.classList.remove('is-open'); }
    }

    document.querySelectorAll('[data-sidebar-toggle]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            if (!sidebar) { return; }
            var opening = !sidebar.classList.contains('is-open');
            sidebar.classList.toggle('is-open', opening);
            if (scrim) { scrim.classList.toggle('is-open', opening); }
        });
    });

    if (scrim) {
        scrim.addEventListener('click', closeSidebar);
    }

    // ------------------------------------------------------- grup navigasi
    var openGroups = readOpenGroups();
    var groups = Array.prototype.slice.call(document.querySelectorAll('[data-nav-group]'));

    groups.forEach(function (group, index) {
        var toggle = group.querySelector('[data-nav-toggle]');
        if (!toggle) { return; }

        var key = group.getAttribute('data-nav-key') || String(index);
        var isActive = group.classList.contains('is-active');
        var shouldOpen = isActive || openGroups.indexOf(key) !== -1;

        group.classList.toggle('is-open', shouldOpen);
        toggle.setAttribute('aria-expanded', shouldOpen ? 'true' : 'false');

        toggle.addEventListener('click', function () {
            var opening = !group.classList.contains('is-open');
            group.classList.toggle('is-open', opening);
            toggle.setAttribute('aria-expanded', opening ? 'true' : 'false');

            var list = readOpenGroups();
            var at = list.indexOf(key);
            if (opening && at === -1) { list.push(key); }
            if (!opening && at !== -1) { list.splice(at, 1); }
            saveOpenGroups(list);
        });
    });

    // --------------------------------------------------------- menu pengguna
    document.querySelectorAll('.menu').forEach(function (menu) {
        var trigger = menu.querySelector('[data-menu-toggle]');
        if (!trigger) { return; }

        trigger.addEventListener('click', function (event) {
            event.stopPropagation();
            var opening = !menu.classList.contains('is-open');
            document.querySelectorAll('.menu.is-open').forEach(function (other) {
                other.classList.remove('is-open');
                var t = other.querySelector('[data-menu-toggle]');
                if (t) { t.setAttribute('aria-expanded', 'false'); }
            });
            menu.classList.toggle('is-open', opening);
            trigger.setAttribute('aria-expanded', opening ? 'true' : 'false');
        });
    });

    document.addEventListener('click', function (event) {
        if (event.target.closest('.menu')) { return; }
        document.querySelectorAll('.menu.is-open').forEach(function (menu) {
            menu.classList.remove('is-open');
            var t = menu.querySelector('[data-menu-toggle]');
            if (t) { t.setAttribute('aria-expanded', 'false'); }
        });
    });

    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape') { return; }
        document.querySelectorAll('.menu.is-open').forEach(function (menu) {
            menu.classList.remove('is-open');
        });
        closeSidebar();
    });

    // ----------------------------------------------------------- konfirmasi
    document.querySelectorAll('[data-confirm]').forEach(function (el) {
        el.addEventListener('click', function (event) {
            var message = el.getAttribute('data-confirm') || 'Lanjutkan tindakan ini?';
            if (!window.confirm(message)) {
                event.preventDefault();
                event.stopPropagation();
            }
        });
    });

    // ------------------------------------------------- lihat kata sandi
    document.querySelectorAll('[data-toggle-password]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var input = document.getElementById(btn.getAttribute('data-toggle-password'));
            if (!input) { return; }
            var showing = input.getAttribute('type') === 'text';
            input.setAttribute('type', showing ? 'password' : 'text');
            btn.textContent = showing ? 'Lihat' : 'Tutup';
        });
    });

    // ------------------------------------- target per SKU pada form produksi
    // Produk dipilih → minta daftar SKU produk itu (JSON, hanya baca) lalu
    // bangun baris target. Tanpa JS, target cukup diisi di halaman detail batch.
    document.querySelectorAll('[data-sku-targets]').forEach(function (wrap) {
        var form = wrap.closest('form');
        var select = form ? form.querySelector('[data-batch-product]') : null;
        var endpoint = wrap.getAttribute('data-sku-url') || '';
        if (!select || !endpoint) { return; }

        var load = function () {
            var id = select.value;
            if (!id) {
                wrap.innerHTML = '<p class="small muted">Pilih produk dulu untuk mengisi target per SKU.</p>';
                return;
            }

            fetch(endpoint.replace('__ID__', encodeURIComponent(id)), { credentials: 'same-origin' })
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    if (!data || !data.ok) {
                        wrap.innerHTML = '<p class="small muted">Daftar SKU tidak dapat dimuat.</p>';
                        return;
                    }
                    if (!data.skus.length) {
                        wrap.innerHTML = '<div class="alert alert--warning">Produk ini belum punya SKU aktif. '
                            + 'Tambahkan varian dulu di menu Produk.</div>';
                        return;
                    }

                    var rows = data.skus.map(function (sku) {
                        return '<tr><td class="small">' + escapeHtml(sku.label) + '</td>'
                            + '<td class="cell-actions"><input class="input" type="number" min="0" step="1"'
                            + ' inputmode="numeric" style="width:96px;text-align:right"'
                            + ' name="targets[' + sku.id + ']" value="0"'
                            + ' aria-label="Target ' + escapeHtml(sku.label) + '"></td></tr>';
                    }).join('');

                    wrap.innerHTML = '<div class="table-wrap"><table class="table table--compact">'
                        + '<thead><tr><th>SKU</th><th class="cell-actions">Target (pcs)</th></tr></thead>'
                        + '<tbody>' + rows + '</tbody></table></div>';
                })
                .catch(function () {
                    wrap.innerHTML = '<p class="small muted">Daftar SKU tidak dapat dimuat.</p>';
                });
        };

        select.addEventListener('change', load);
        if (select.value) { load(); }
    });

    // ------------------------------------ baris produk pada form penjualan
    // Hitung subtotal baris & total otomatis (tampilan saja; server menghitung ulang).
    document.querySelectorAll('[data-sales-form]').forEach(function (form) {
        var rowsBody = form.querySelector('[data-sales-rows] tbody');
        var addBtn = form.querySelector('[data-sales-add]');
        var subtotalCell = form.querySelector('[data-sales-subtotal]');
        if (!rowsBody) { return; }

        var num = function (value) {
            var digits = String(value == null ? '' : value).replace(/[^0-9]/g, '');
            return digits === '' ? 0 : parseInt(digits, 10);
        };
        var fmt = function (minor) {
            return 'Rp ' + Math.round(minor / 100).toLocaleString('id-ID');
        };

        var recalc = function () {
            var subtotal = 0;
            rowsBody.querySelectorAll('[data-sales-row]').forEach(function (row) {
                var qty = num(row.querySelector('[data-sales-qty]').value);
                var price = num(row.querySelector('[data-sales-price]').value) * 100;
                var disc = num(row.querySelector('[data-sales-discount]').value) * 100;
                var line = qty * price - disc;
                var lineCell = row.querySelector('[data-sales-line]');
                if (lineCell) { lineCell.textContent = (qty > 0 || price > 0) ? fmt(Math.max(0, line)) : '—'; }
                if (line > 0) { subtotal += line; }
            });
            if (subtotalCell) { subtotalCell.textContent = fmt(subtotal); }
        };

        // Harga otomatis dari SKU + info stok.
        var bindRow = function (row) {
            var sku = row.querySelector('[data-sales-sku]');
            var price = row.querySelector('[data-sales-price]');
            var stockCell = row.querySelector('[data-sales-stock]');
            if (sku && price) {
                sku.addEventListener('change', function () {
                    var opt = sku.options[sku.selectedIndex];
                    if (!opt) { return; }
                    var autoPrice = opt.getAttribute('data-price') || '';
                    if (autoPrice !== '' && (price.value === '' || price.value === '0')) {
                        price.value = autoPrice;
                    }
                    if (stockCell) {
                        var qty = opt.getAttribute('data-qty');
                        stockCell.textContent = qty === null ? '—' : qty + ' pcs';
                    }
                    recalc();
                });
            }
            row.querySelectorAll('input').forEach(function (input) {
                input.addEventListener('input', recalc);
            });
        };

        rowsBody.querySelectorAll('[data-sales-row]').forEach(bindRow);

        if (addBtn) {
            addBtn.addEventListener('click', function () {
                var last = rowsBody.querySelector('[data-sales-row]:last-child');
                if (!last) { return; }
                var clone = last.cloneNode(true);
                var index = rowsBody.querySelectorAll('[data-sales-row]').length;
                clone.querySelectorAll('select, input').forEach(function (field) {
                    field.name = field.name.replace(/items\[\d+\]/, 'items[' + index + ']');
                    if (field.tagName === 'SELECT') { field.selectedIndex = 0; }
                    else { field.value = ''; }
                });
                var line = clone.querySelector('[data-sales-line]');
                if (line) { line.textContent = '—'; }
                var stock = clone.querySelector('[data-sales-stock]');
                if (stock) { stock.textContent = '—'; }
                rowsBody.appendChild(clone);
                bindRow(clone);
                recalc();
            });
        }

        recalc();
    });

    // -------------------------------- batas refund pada form refund (S8)
    document.querySelectorAll('[data-refund-form]').forEach(function (form) {
        var orderSelect = form.querySelector('[data-refund-order]');
        var limitsBox = form.querySelector('[data-refund-limits]');
        var returnsSelect = form.querySelector('[data-refund-returns]');
        var endpoint = form.getAttribute('data-refund-url') || '';
        if (!orderSelect || !limitsBox || !endpoint) { return; }

        var money = function (minor) {
            return 'Rp ' + Math.round(minor / 100).toLocaleString('id-ID');
        };

        var load = function () {
            var id = orderSelect.value;
            if (!id) {
                limitsBox.innerHTML = '<p class="small muted">Pilih pesanan untuk melihat batas refund.</p>';
                return;
            }

            fetch(endpoint.replace('__ID__', encodeURIComponent(id)), { credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (!data || !data.ok) { return; }
                    var l = data.limits;
                    limitsBox.innerHTML =
                        '<div class="metrics">'
                        + '<div class="metric"><span class="metric__label">Dibayar pembeli</span>'
                        + '<span class="metric__value">' + money(l.received_minor) + '</span></div>'
                        + '<div class="metric"><span class="metric__label">Refund selesai</span>'
                        + '<span class="metric__value">' + money(l.completed_minor) + '</span></div>'
                        + '<div class="metric"><span class="metric__label">Refund menunggu</span>'
                        + '<span class="metric__value">' + money(l.pending_minor) + '</span></div>'
                        + '<div class="metric"><span class="metric__label">Sisa batas</span>'
                        + '<span class="metric__value">' + money(l.remaining_minor) + '</span></div>'
                        + '</div>';

                    if (returnsSelect) {
                        returnsSelect.innerHTML = '<option value="0">Tanpa retur (kompensasi)</option>';
                        (data.returns || []).forEach(function (item) {
                            var opt = document.createElement('option');
                            opt.value = String(item.id);
                            opt.textContent = item.label;
                            returnsSelect.appendChild(opt);
                        });
                    }
                })
                .catch(function () { /* biarkan apa adanya */ });
        };

        orderSelect.addEventListener('change', load);
        if (orderSelect.value) { load(); }
    });


    // ------------------------------------------- pusat pemetaan SKU (v17)
    // a) mode SKU vs produk+variansi
    document.querySelectorAll('[data-map-mode]').forEach(function (modeSel) {
        var form = modeSel.closest('form');
        if (!form) { return; }
        var skuBox = form.querySelector('[data-map-sku-box]');
        var prodBox = form.querySelector('[data-map-product-box]');
        var sync = function () {
            var bySku = modeSel.value === 'SKU';
            if (skuBox) { skuBox.hidden = !bySku; }
            if (prodBox) { prodBox.hidden = bySku; }
            var skuInput = form.querySelector('input[name="marketplace_sku"]');
            var prodInput = form.querySelector('input[name="product_label"]');
            if (skuInput) { skuInput.required = bySku; }
            if (prodInput) { prodInput.required = !bySku; }
        };
        modeSel.addEventListener('change', sync);
        sync();
    });

    // b) produk → varian/SKU (fetch JSON)
    document.querySelectorAll('form').forEach(function (form) {
        var prodSel = form.querySelector('[data-map-product]');
        var skuSel = form.querySelector('[data-map-sku]');
        if (!prodSel || !skuSel) { return; }
        var hint = form.querySelector('[data-map-sku-hint]');
        var endpoint = skuSel.getAttribute('data-options-url') || '';

        var load = function () {
            var id = prodSel.value;
            if (!id) {
                skuSel.innerHTML = '<option value="">— pilih produk dulu —</option>';
                if (hint) { hint.textContent = 'Pilih produk untuk melihat varian.'; }
                return;
            }
            if (!endpoint) { return; }
            fetch(endpoint.replace('__ID__', encodeURIComponent(id)), { credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    skuSel.innerHTML = '';
                    var first = document.createElement('option');
                    first.value = '';
                    first.textContent = '— pilih varian / SKU —';
                    skuSel.appendChild(first);
                    if (!data || !data.ok) {
                        if (hint) { hint.textContent = 'Daftar varian tidak dapat dimuat.'; }
                        return;
                    }
                    (data.variants || []).forEach(function (v) {
                        var opt = document.createElement('option');
                        opt.value = String(v.sku_id);
                        opt.textContent = v.sku_code + ' · ' + v.label
                            + (v.active ? '' : ' (nonaktif)')
                            + (v.mapped ? ' · sudah dipetakan' : '');
                        if (!v.active) { opt.disabled = true; }
                        skuSel.appendChild(opt);
                    });
                    if (hint) {
                        hint.textContent = (data.variants || []).length
                            ? data.variants.length + ' varian tersedia.'
                            : 'Produk ini belum punya SKU aktif.';
                    }
                })
                .catch(function () { /* biarkan */ });
        };

        prodSel.addEventListener('change', load);
    });

    // c) tombol "Petakan" pada daftar belum dikenali → isi form
    document.querySelectorAll('[data-map-fill]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var form = document.querySelector('#panel-add-map form');
            if (!form) { return; }
            var modeSel = form.querySelector('[data-map-mode]');
            if (modeSel) { modeSel.value = 'PRODUCT'; modeSel.dispatchEvent(new Event('change')); }
            var prod = form.querySelector('input[name="product_label"]');
            var variant = form.querySelector('input[name="variant_label"]');
            if (prod) { prod.value = btn.getAttribute('data-product') || ''; }
            if (variant) { variant.value = btn.getAttribute('data-variant') || ''; }
            form.scrollIntoView({ behavior: 'smooth', block: 'center' });
            var first = form.querySelector('select[name="product_id"]');
            if (first) { first.focus(); }
        });
    });


    // ------------------------------------ pilih semua (koreksi sumber stok massal)
    document.querySelectorAll('[data-check-all]').forEach(function (all) {
        var form = all.closest('form');
        if (!form) { return; }
        all.addEventListener('change', function () {
            form.querySelectorAll('input[name="order_ids[]"]').forEach(function (cb) {
                cb.checked = all.checked;
            });
        });
    });

    function escapeHtml(value) {
        return String(value).replace(/[&<>"']/g, function (ch) {
            return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[ch];
        });
    }

    // ------------------------------------- pilihan SKU & batch pada form HPP
    // Produk dipilih → muat daftar SKU + batch produk itu (JSON, hanya baca).
    document.querySelectorAll('[data-hpp-form]').forEach(function (form) {
        var productSelect = form.querySelector('[data-hpp-product]');
        var scopeSelect = form.querySelector('[data-hpp-scope]');
        var skuSelect = form.querySelector('[data-hpp-sku]');
        var batchSelect = form.querySelector('[data-hpp-batch]');
        var batchWrap = form.querySelector('[data-hpp-batch-wrap]');
        if (!productSelect || !skuSelect) { return; }

        var endpoint = form.getAttribute('data-hpp-options') || '';

        var fill = function (select, items, emptyLabel) {
            var keep = select.value;
            select.innerHTML = '';
            var first = document.createElement('option');
            first.value = '0';
            first.textContent = emptyLabel;
            select.appendChild(first);
            items.forEach(function (item) {
                var opt = document.createElement('option');
                opt.value = String(item.id);
                opt.textContent = item.label;
                if (String(item.id) === String(keep)) { opt.selected = true; }
                select.appendChild(opt);
            });
        };

        var load = function () {
            var id = productSelect.value;
            if (!id) { return; }
            var url = endpoint.replace('__ID__', encodeURIComponent(id));
            fetch(url, { credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (!data || !data.ok) { return; }
                    fill(skuSelect, data.skus, 'Semua SKU produk ini');
                    if (batchSelect) {
                        batchSelect.innerHTML = '<option value="">— pilih batch —</option>';
                        data.batches.forEach(function (b) {
                            var opt = document.createElement('option');
                            opt.value = String(b.id);
                            opt.textContent = b.label;
                            batchSelect.appendChild(opt);
                        });
                    }
                })
                .catch(function () { /* biarkan pilihan lama */ });
        };

        productSelect.addEventListener('change', load);

        if (scopeSelect && batchWrap) {
            var syncScope = function () {
                var isBatch = scopeSelect.value === 'BATCH';
                batchWrap.hidden = !isBatch;
                if (batchSelect) {
                    batchSelect.required = isBatch;
                    if (!isBatch) { batchSelect.value = ''; }
                }
            };
            scopeSelect.addEventListener('change', syncScope);
            syncScope();
        }
    });

    // ------------------------------------------- pengeluaran: rincian (S10)
    // Progressive enhancement: tanpa JS form tetap bisa dipakai (kategori header
    // + beberapa baris rincian yang sudah dirender server). Dengan JS: baris
    // bisa ditambah/dihapus, subkategori tersaring per kategori, dan nilai
    // transaksi mengikuti total rincian.
    document.querySelectorAll('[data-expense-form]').forEach(function (form) {
        var toggle = form.querySelector('[data-expense-itemized]');
        var simpleBox = form.querySelector('[data-expense-simple]');
        var itemsBox = form.querySelector('[data-expense-items]');
        var rowsBody = form.querySelector('[data-expense-rows] tbody');
        var addBtn = form.querySelector('[data-expense-add]');
        var amount = form.querySelector('[data-expense-amount]');
        var totalCell = form.querySelector('[data-expense-total]');

        var num = function (value) {
            var digits = String(value == null ? '' : value).replace(/[^0-9]/g, '');
            return digits === '' ? 0 : parseInt(digits, 10);
        };
        var fmt = function (rupiah) {
            return 'Rp ' + Math.round(rupiah).toLocaleString('id-ID');
        };

        // Saring opsi subkategori sesuai kategori terpilih (per baris / header).
        var filterSubs = function (cat, sub) {
            if (!cat || !sub) { return; }
            var parent = cat.value;
            Array.prototype.forEach.call(sub.options, function (opt) {
                if (!opt.value) { return; }
                var match = opt.getAttribute('data-parent') === parent;
                opt.hidden = !match;
                opt.disabled = !match;
                if (!match && opt.selected) { sub.value = ''; }
            });
        };

        var recalc = function () {
            if (!rowsBody) { return; }
            var total = 0;
            rowsBody.querySelectorAll('[data-expense-row]').forEach(function (row) {
                var field = row.querySelector('[data-expense-row-amount]');
                total += num(field ? field.value : '');
            });
            if (totalCell) { totalCell.textContent = fmt(total); }
            if (toggle && toggle.checked && amount) {
                amount.value = total > 0 ? String(total) : '';
            }
        };

        var bind = function (row) {
            var cat = row.querySelector('[data-expense-cat]');
            var sub = row.querySelector('[data-expense-sub]');
            if (cat) {
                cat.addEventListener('change', function () { filterSubs(cat, sub); recalc(); });
            }
            row.querySelectorAll('input').forEach(function (field) {
                field.addEventListener('input', recalc);
            });
            var remove = row.querySelector('[data-expense-remove]');
            if (remove) {
                remove.addEventListener('click', function () {
                    var rows = rowsBody.querySelectorAll('[data-expense-row]');
                    if (rows.length <= 1) {
                        row.querySelectorAll('input').forEach(function (f) { f.value = ''; });
                        if (cat) { cat.value = ''; }
                        filterSubs(cat, sub);
                    } else {
                        row.parentNode.removeChild(row);
                    }
                    recalc();
                });
            }
            filterSubs(cat, sub);
        };

        if (rowsBody) {
            rowsBody.querySelectorAll('[data-expense-row]').forEach(bind);
        }

        if (addBtn && rowsBody) {
            addBtn.addEventListener('click', function () {
                var last = rowsBody.querySelector('[data-expense-row]:last-child');
                if (!last) { return; }
                var clone = last.cloneNode(true);
                var index = rowsBody.querySelectorAll('[data-expense-row]').length;
                clone.querySelectorAll('select, input').forEach(function (field) {
                    if (field.name) { field.name = field.name.replace(/items\[\d+\]/, 'items[' + index + ']'); }
                    if (field.tagName === 'SELECT') { field.selectedIndex = 0; }
                    else { field.value = ''; }
                });
                rowsBody.appendChild(clone);
                bind(clone);
                recalc();
            });
        }

        if (toggle && simpleBox && itemsBox) {
            var syncMode = function () {
                var itemized = toggle.checked;
                itemsBox.hidden = !itemized;
                simpleBox.hidden = itemized;
                // Field tersembunyi tidak boleh tetap `required` (memblokir submit).
                simpleBox.querySelectorAll('select, input').forEach(function (field) {
                    field.disabled = itemized;
                });
                if (!itemized && amount && amount.value === '' && totalCell) {
                    totalCell.textContent = 'Rp 0';
                }
                if (itemized) { recalc(); }
            };
            toggle.addEventListener('change', syncMode);
            syncMode();
        }

        // Header: subkategori mengikuti kategori header.
        filterSubs(form.querySelector('[data-expense-simple] [data-expense-cat]'),
            form.querySelector('[data-expense-simple] [data-expense-sub]'));
        recalc();
    });

    // ------------------------------------------------- angka rata kanan (UI)
    // TAMPILAN SAJA: kolom tabel yang SELURUH isinya nominal/angka diberi
    // kelas .cell-num (sel + judul kolom) supaya angka & judulnya sejajar.
    // Tidak mengubah teks, nilai, struktur, atau data apa pun — tanpa JS pun
    // tabel tetap terbaca seperti sebelumnya.
    var numericText = function (text) {
        var value = String(text == null ? '' : text).trim();
        if (value === '' || value.length > 26) { return false; }
        if (value === '—' || value === '-' || value === '–') { return true; }
        // Rp 1.234.567 / Rp 1.234.567,89 / 1.234 / -12 / 12,5
        return /^(Rp\s?)?-?\d{1,3}(\.\d{3})*(,\d+)?$/.test(value)
            || /^-?\d+(,\d+)?$/.test(value)
            || /^\(Rp\s?[\d.]+(,\d+)?\)$/.test(value);
    };

    // Sel dianggap angka bila TIDAK memuat elemen lain (badge, tombol, input,
    // link) dan teksnya hanya nominal/angka. Sel aksi (tombol) otomatis gugur.
    var isNumericCell = function (cell) {
        if (!cell) { return false; }
        if (cell.children.length > 0) { return false; }
        return numericText(cell.textContent);
    };

    document.querySelectorAll('table.table').forEach(function (table) {
        var body = table.tBodies && table.tBodies.length ? table.tBodies[0] : null;
        if (!body || !body.rows.length) { return; }

        var maxCols = 0;
        Array.prototype.forEach.call(body.rows, function (row) {
            if (row.cells.length > maxCols) { maxCols = row.cells.length; }
        });

        for (var col = 0; col < maxCols; col++) {
            var total = 0;
            var numeric = 0;
            var skip = false;

            Array.prototype.forEach.call(body.rows, function (row) {
                if (skip) { return; }
                var cell = row.cells[col];
                if (!cell) { skip = true; return; }
                if (cell.colSpan > 1) { skip = true; return; }
                total++;
                if (isNumericCell(cell)) { numeric++; }
            });

            if (skip || total < 2 || numeric !== total) { continue; }

            Array.prototype.forEach.call(body.rows, function (row) {
                var cell = row.cells[col];
                if (cell) { cell.classList.add('cell-num'); }
            });

            // Judul kolom ikut rata kanan agar sejajar dengan isinya.
            if (table.tHead && table.tHead.rows.length) {
                var headCells = table.tHead.rows[table.tHead.rows.length - 1].cells;
                if (headCells[col] && headCells[col].colSpan === 1) {
                    headCells[col].classList.add('cell-num');
                }
            }
        }
    });
})();

# MOONCALLS NEXT

Aplikasi web PHP/SQLite MOONCALLS NEXT.

## Menjalankan lokal

1. Gunakan PHP 8.4 dengan SQLite dan mbstring.
2. Database tidak disertakan di repository.
3. Letakkan database kompatibel di folder data aplikasi luar docroot, misalnya
   `C:\Users\<user>\Downloads\next-data\next.sqlite`, atau set
   `MOONCALLS_NEXT_DATA_DIR` ke path absolut data.
4. Jalankan dari folder aplikasi:

   ```powershell
   php -d "extension=php_mbstring.dll" -S 127.0.0.1:8081
   ```

5. Buka `http://127.0.0.1:8081/login.php`.

## Database

- Jangan commit database produksi ke Git.
- Jangan menggabungkan database dari aplikasi MOONCALLS lama atau database app lain
  dengan source MOONCALLS NEXT.
- Backup database sebelum schema migration atau upgrade.
- Jalankan aplikasi pertama dengan database yang skemanya kompatibel dengan
  `SCHEMA_VERSION` di `lib/config.php`.

## Deployment

Deploy source ke hosting PHP; database harus persistent dan path-nya tidak boleh
boleh berada di dalam document root yang dapat diunduh. Konfigurasikan
`MOONCALLS_NEXT_DATA_DIR` di server jika environment mendukung path absolute.

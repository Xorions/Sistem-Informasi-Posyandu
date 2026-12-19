# Runbook Go-Live Production — Posyandu Terpadu

Checklist operasional satu halaman sebelum dan saat aktivasi resmi sistem.

## A. Pra-Migrasi
- [ ] Database PostgreSQL production terpisah sudah dibuat (region sama dengan compute Vercel, mis. `sin1` / `ap-southeast-1`).
- [ ] Koneksi **Direct Connection** (port `5432`, tanpa `-pooler`) tersedia untuk CLI migrasi.
- [ ] `APP_KEY` baru khusus production sudah dibuat (`php artisan key:generate --show`) dan dicentang **Sensitive** di Vercel.
- [ ] `APP_ENV=production` dan `APP_DEBUG=false` sudah diset di Vercel dan sesi CLI migrasi.
- [ ] File resmi `posyandu.production.csv` (bebas baris `CONTOH`) dan `growth_standards.csv` (Permenkes No. 2 Tahun 2020 / WHO) sudah disiapkan di luar Git (`POSYANDU_DATA_PATH` / `GROWTH_STANDARDS_PATH`).
- [ ] Backup awal sudah dibuat: `.\scripts\backup-production.ps1 "<DIRECT_CONN>"` (file `.dump` tersimpan di `backups/`).

## B. Migrasi Skema & Seeding Master
- [ ] Uji guard lulus: `.\scripts\migrate-production.ps1 "<DIRECT_CONN>" -CheckOnly`.
- [ ] Migrasi & seeding master selesai: `.\scripts\migrate-production.ps1 "<DIRECT_CONN>"`.
- [ ] Ringkasan tabel master sesuai (`posyandu`, `users`, `user_posyandu`, `education_categories`, `growth_standards`).

## C. Impor Data Riil (Per Posyandu, Dry-Run Dulu)
- [ ] `php artisan import:kader <file> --posyandu=<KODE> --dry-run` → eksekusi tanpa `--dry-run`.
- [ ] `php artisan import:parents <file> --posyandu=<KODE> --dry-run` → eksekusi tanpa `--dry-run`.
- [ ] `php artisan import:children <file> --posyandu=<KODE> --dry-run` → eksekusi tanpa `--dry-run`.
- [ ] `php artisan import:ibu-hamil <file> --posyandu=<KODE> --dry-run` → eksekusi tanpa `--dry-run`.
- [ ] Data layanan: `import:examinations`, `import:immunizations`, `import:follow-ups`, `import:pemeriksaan-bumil`, `import:schedules`.
- [ ] Seluruh laporan error di `backend/storage/app/import-errors/` sudah ditinjau dan diperbaiki bila ada.

## D. Aktivasi Akun & Pembersihan
- [ ] Tautan reset password diterbitkan lewat `php artisan users:issue-reset-links --role=KADER --posyandu=<KODE> --only-must-change` dan untuk `ORANG_TUA`.
- [ ] File kredensial sementara dibersihkan: `php artisan import:purge-credentials`.
- [ ] Variabel `ADMIN_PASSWORD` dihapus dari sesi terminal / CI setelah seeding selesai.

## E. Verifikasi Akhir & Go-Live
- [ ] `php artisan production:check` mengembalikan **0 FAIL** dan **0 WARN**.
- [ ] Health check production merespons 200: `GET https://<domain>/up` dan `GET https://<domain>/api/ping-db`.
- [ ] Endpoint debug tidak aktif (404): `GET https://<domain>/api/preview/ip-debug`.
- [ ] Login admin resmi berhasil, dashboard & laporan tampil sesuai data riil.
- [ ] Backup pasca-impor diambil kembali: `.\scripts\backup-production.ps1 "<DIRECT_CONN>"`.

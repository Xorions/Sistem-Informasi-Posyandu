# Panduan Migrasi & Go-Live Production — Sistem Informasi Posyandu Terpadu

Dokumen ini menjadi panduan resmi untuk menyiapkan database production, menjalankan migrasi skema dengan aman, mengirim file data non-repo, mengimpor data riil (master dan layanan), mendistribusikan akses akun, serta melakukan verifikasi akhir sebelum go-live.

---

## 1. Prasyarat

1. **Runtime & Tools:**
   - PHP 8.3+ (`pdo_pgsql`, `pgsql`, `gd`, `zip`, `intl`, `bcmath`, `exif`), Composer 2+.
   - PostgreSQL 15–18 (Supabase, Neon, atau server PostgreSQL mandiri) + `pg_dump` / `pg_restore`.
2. **Pemisahan Koneksi PostgreSQL:**
   - **Direct Connection** (tanpa `-pooler`, bukan port `6543`) → **WAJIB** untuk `backup-production`, `migrate-production`, seeding, dan `production:check`.
   - **Pooled Connection** (`-pooler` / port `6543`) → hanya untuk runtime aplikasi serverless/container (Vercel).

---

## 2. Daftar Environment Variables Production

| Variabel | Lingkungan | Keterangan | Sensitive |
| --- | --- | --- | --- |
| `APP_ENV` | Runtime & CLI | Wajib `production` | Tidak |
| `APP_DEBUG` | Runtime & CLI | Wajib `false` (fail-fast saat boot jika `true`) | Tidak |
| `APP_KEY` | Runtime & CLI | Generate baru khusus production (`php artisan key:generate --show`) | **Ya** |
| `APP_URL` / `FRONTEND_URL` | Runtime & CLI | Domain resmi production (dipakai juga untuk tautan reset password) | Tidak |
| `DB_CONNECTION` / `DB_URL` / `DB_*` | Runtime & CLI | PostgreSQL (`DB_SSLMODE=require`) | **Ya** |
| `ADMIN_NAME`, `ADMIN_EMAIL`, `ADMIN_PASSWORD` | CLI Migrasi | Kredensial akun `ADMIN` awal (password min. 12 karakter, bukan `password123`) | **Ya** |
| `POSYANDU_DATA_PATH` | CLI Migrasi (opsional) | Path absolut ke `posyandu.production.csv` (default: `backend/database/data/posyandu.production.csv`) | Tidak |
| `GROWTH_STANDARDS_PATH` | CLI Migrasi (opsional) | Path absolut ke `growth_standards.csv` (default: `backend/database/data/growth_standards.csv`) | Tidak |

---

## 3. Pengiriman File Data Non-Repo (`posyandu.production.csv` & `growth_standards.csv`)

Karena `backend/database/data/*.csv` masuk `.gitignore` agar data riil tidak pernah ter-commit ke Git:

1. **Salin template** dari `backend/database/templates/posyandu.production.csv` dan `backend/database/templates/growth_standards.csv`.
2. **Isi data resmi** (hapus baris `CONTOH`, isi standar Permenkes No. 2 Tahun 2020 / WHO — lihat [docs/growth-standards.md](growth-standards.md)).
3. **Kirim secara aman** ke mesin/server migrasi lewat jalur terenkripsi (`scp`, SFTP, secret volume, atau storage privat), lalu arahkan lewat environment variable:
   ```powershell
   $env:POSYANDU_DATA_PATH="D:\secure-data\posyandu.production.csv"
   $env:GROWTH_STANDARDS_PATH="D:\secure-data\growth_standards.csv"
   ```
   Jika tidak diset, seeder otomatis membaca lokasi default `backend/database/data/`.

---

## 4. Urutan Eksekusi Resmi (End-to-End)

### Langkah 1: Backup Database Production

```powershell
.\scripts\backup-production.ps1 -ConnectionString "postgresql://<USER>:<PASS>@<DIRECT_HOST>:5432/<DB>?sslmode=require"
```
(Linux/macOS: `bash scripts/backup-production.sh "<DIRECT_CONN>"`) — menghasilkan `backups/posyandu_prod_YYYYMMDD_HHMMSS.dump` (di-gitignore).

### Langkah 2: Uji Guard (`--check-only`) lalu Jalankan `migrate-production`

```powershell
$env:APP_ENV="production"
$env:APP_DEBUG="false"
$env:ADMIN_NAME="Admin Resmi Posyandu"
$env:ADMIN_EMAIL="admin@domain-resmi.id"
$env:ADMIN_PASSWORD="PasswordKuatMinimal12!"

# Uji seluruh guard tanpa menyentuh DB
.\scripts\migrate-production.ps1 -ConnectionString "<DIRECT_CONN>" -CheckOnly

# Jalankan migrasi skema + ProductionDatabaseSeeder (posyandu, admin + user_posyandu, kategori edukasi, growth_standards resmi)
.\scripts\migrate-production.ps1 -ConnectionString "<DIRECT_CONN>"
```

### Langkah 3: Impor Data Master Warga (Sesuai Urutan Foreign Key)

Gunakan template di `backend/database/templates/` (mendukung `.csv` delimiter `,`/`;` dan `.xlsx`). **Selalu jalankan `--dry-run` dulu:**

```powershell
cd backend
php artisan import:kader "..\data\kader.xlsx" --posyandu=PSY01 --dry-run
php artisan import:kader "..\data\kader.xlsx" --posyandu=PSY01 --chunk=500

php artisan import:parents "..\data\parents.xlsx" --posyandu=PSY01 --dry-run
php artisan import:parents "..\data\parents.xlsx" --posyandu=PSY01 --chunk=500

php artisan import:children "..\data\children.xlsx" --posyandu=PSY01 --dry-run
php artisan import:children "..\data\children.xlsx" --posyandu=PSY01 --chunk=500

php artisan import:ibu-hamil "..\data\ibu-hamil.xlsx" --posyandu=PSY01 --dry-run
php artisan import:ibu-hamil "..\data\ibu-hamil.xlsx" --posyandu=PSY01 --chunk=500
```

### Langkah 4: Impor Data Layanan (Riwayat)

```powershell
php artisan import:examinations "..\data\examinations.xlsx" --posyandu=PSY01 --chunk=500
php artisan import:immunizations "..\data\immunizations.xlsx" --posyandu=PSY01 --chunk=500
php artisan import:follow-ups "..\data\follow-ups.xlsx" --posyandu=PSY01 --chunk=500
php artisan import:pemeriksaan-bumil "..\data\pemeriksaan-bumil.xlsx" --posyandu=PSY01 --chunk=500
php artisan import:schedules "..\data\schedules.xlsx" --posyandu=PSY01 --chunk=500
```

### Langkah 5: Aktivasi Akun Kader & Orang Tua (Tanpa Password Plaintext)

Akun baru hasil impor dibuat dengan password acak dan `must_change_password = true`. Terbitkan tautan reset sekali pakai berkedaluwarsa:

```powershell
php artisan users:issue-reset-links --role=KADER --posyandu=PSY01 --only-must-change
php artisan users:issue-reset-links --role=ORANG_TUA --posyandu=PSY01 --only-must-change
```

Jika sebelumnya sempat memakai opsi opt-in `--write-credentials`, segera hapus aman:

```powershell
php artisan import:purge-credentials
```

### Langkah 6: Verifikasi Akhir (`production:check`)

```powershell
php artisan production:check
# Untuk CI / output terstruktur:
php artisan production:check --json
```

---

## 5. Rencana Rollback

1. **Rollback 1 batch migrasi skema:**
   ```powershell
   cd backend
   php artisan migrate:rollback --step=1 --force
   ```
2. **Restore penuh dari backup `pg_dump`:**
   ```powershell
   pg_restore --clean --if-exists --no-owner -d "postgresql://<USER>:<PASS>@<DIRECT_HOST>:5432/<DB>?sslmode=require" backups\posyandu_prod_YYYYMMDD_HHMMSS.dump
   ```
> **DILARANG** menjalankan `migrate:fresh`, `migrate:refresh`, `migrate:reset`, atau `db:wipe` pada database production.

---

## 6. Troubleshooting

| Masalah | Penyebab | Solusi |
| --- | --- | --- |
| `SQLSTATE[25P02]: current transaction is aborted` atau script menolak pooler | Koneksi memakai PgBouncer Transaction Pooler (`-pooler` / port `6543`). | Gunakan **Direct Connection** (port `5432`, tanpa `-pooler`) untuk migrasi, backup, dan `production:check`. |
| Baris ditolak: *Format NIK/No KK rusak menjadi notasi ilmiah Excel (`3.20E+15`)* | Excel otomatis mengonversi angka 16 digit menjadi float/notasi ilmiah. | Di Excel, pilih kolom NIK/No KK → **Format Cells → Text** sebelum mengetik/menyimpan ulang ke `.xlsx` atau `.csv` (UTF-8). |
| Baris ditolak: *NIK anak / orang tua tidak ditemukan* | Urutan impor terbalik atau kode `--posyandu` berbeda dengan tempat data induk diimpor. | Impor sesuai urutan FK (`parents` → `children` / `ibu-hamil` → `examinations` / `immunizations` / `follow-ups` / `pemeriksaan-bumil`) dan cek `storage/app/import-errors/`. |
| Login akun hasil impor mengembalikan HTTP 403 (`must_change_password: true`) | Akun hasil impor belum mengganti password awal. | Terbitkan tautan lewat `php artisan users:issue-reset-links` dan minta pengguna mengatur password baru. |
| `production:check` menampilkan status `WARN` pada kredensial impor | Masih ada file sisa di `backend/storage/app/import-credentials/`. | Jalankan `php artisan import:purge-credentials`. |

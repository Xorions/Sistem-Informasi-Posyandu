# Panduan Pengisian Standar Pertumbuhan Resmi (`growth_standards.csv`)

## 1. Sumber Data Resmi & Provenance

Data standar pertumbuhan pada `backend/database/data/growth_standards.csv` bersumber dari:

1. **WHO Child Growth Standards (2006)** & **Peraturan Menteri Kesehatan RI Nomor 2 Tahun 2020** tentang *Standar Antropometri Anak* (usia 0–60 bulan).
   - Portal resmi WHO: `https://www.who.int/tools/child-growth-standards/standards`
2. **File sumber yang telah diproses di `backend/database/data/who/`:**
   - `growth_standards_who_combined.csv` (tanggal masuk/proses: **2026-12-19**), gabungan langsung dari 6 tabel WHO z-scores:
     - `wfa_boys_0-to-5-years_zscores` (BB/U Laki-laki 0–60 bulan)
     - `wfa_girls_0-to-5-years_zscores` (BB/U Perempuan 0–60 bulan)
     - `lhfa_boys_0-to-2-years_zscores` & `lhfa_boys_2-to-5-years_zscores` (PB/TB/U Laki-laki 0–60 bulan)
     - `lhfa_girls_0-to-2-years_zscores` & `lhfa_girls_2-to-5-years_zscores` (PB/TB/U Perempuan 0–60 bulan)

## 2. Status Cakupan Indikator Saat Ini

| Indikator di Sistem (`GrowthAnalysisService`) | Status di `growth_standards.csv` | Cakupan | File Sumber yang Dibutuhkan |
| --- | --- | --- | --- |
| `weight` (BB/U) | **Terisi (resmi)** | L: 61 baris (0–60 bln), P: 61 baris (0–60 bln) | `growth_standards_who_combined.csv` |
| `height` (PB/TB/U) | **Terisi (resmi)** | L: 61 baris (0–60 bln), P: 61 baris (0–60 bln) | `growth_standards_who_combined.csv` |
| `head_circumference` (LK/U) | **Belum tersedia** *(tidak dikarang)* | 0 baris | Unduh WHO *Head circumference-for-age* z-scores 0–5 thn (Boys & Girls) ke `backend/database/data/who/` |
| `arm_circumference` (LiLA/U) | **Belum tersedia** *(tidak dikarang)* | 0 baris | Unduh WHO *Arm circumference-for-age* z-scores 3 bln–5 thn (Boys & Girls) ke `backend/database/data/who/` |

> **Catatan `arm_circumference` (WHO ACFA):** Standar resmi WHO untuk Lingkar Lengan Atas hanya dimulai dari umur **3 bulan** (3–60 bulan). Command `growth-standards:build-csv` tidak pernah mengisi atau menginterpolasi umur 0–2 bulan.

## 3. Aturan Konversi & Konvensi Aplikasi

1. **Konvensi `age_min` & `age_max`:** Satu baris per bulan dengan `age_min = age_max = umur_bulan` (0 sampai 60), sesuai query `age_min <= $ageMonths AND age_max >= $ageMonths` di `GrowthAnalysisService`.
2. **Aturan Umur 24 Bulan untuk TB/U (`height`):**
   - Umur `< 24` bulan menggunakan baris **`length_cm_recumbent`** (panjang badan berbaring).
   - Umur `>= 24` bulan menggunakan baris **`height_cm_standing`** (tinggi badan berdiri).
   - Pada umur tepat 24 bulan, WHO menyediakan dua baris (selisih ~0,7 cm). Baris `length_cm_recumbent` pada umur 24 bulan tidak dimasukkan agar konsisten dengan konvensi klinis aplikasi (`< 24` bulan recumbent, `>= 24` bulan standing) dan mencegah duplikat kunci `(indicator, gender, age_min, age_max, reference_type)`.
3. **Keterbatasan `reference_type = median` Saat Ini:**
   - Saat ini `GrowthAnalysisService::analyzeIndicator()` mengambil `$standards->first()->reference_value` (tanpa memfilter `reference_type`) dan menghitung deviasi persentase absolut terhadap median.
   - Oleh karena itu, `growth_standards.csv` saat ini **hanya** memuat `reference_type = median` (nilai SD0 resmi tanpa pembulatan tambahan) agar tidak merusak pembacaan `GrowthAnalysisService`.
   - Klasifikasi status gizi klinis resmi sesuai Permenkes No. 2 Tahun 2020 berbasis **Z-score / SD** (`sd_minus3`, `sd_minus2`, `median`, `sd_plus2`, `sd_plus3` atau metode LMS `L, M, S`) yang kolomnya sudah tersedia di `growth_standards_who_combined.csv`. Peningkatan ke perhitungan Z-score penuh memerlukan pembaruan terpisah pada `GrowthAnalysisService`.

## 4. Cara Membangun Ulang `growth_standards.csv`

Setelah menambahkan file WHO baru (mis. `hcfa` / `acfa` Boys & Girls `.csv`/`.xlsx`) ke `backend/database/data/who/`, jalankan:

```powershell
cd backend
php artisan growth-standards:build-csv
```

Lalu muat ke database dan verifikasi:

```powershell
php artisan db:seed --class=GrowthStandardSeeder --force
php artisan production:check
```

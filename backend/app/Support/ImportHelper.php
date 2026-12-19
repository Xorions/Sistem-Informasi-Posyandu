<?php

namespace App\Support;

use Carbon\Carbon;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/**
 * Helper pembersihan & validasi data dunia nyata dari CSV/Excel Indonesia.
 */
class ImportHelper
{
    /**
     * Deteksi apakah NIK/No KK tampak rusak oleh Excel (notasi ilmiah seperti 3.20E+15
     * atau angka terpotong/kehilangan nol di depan).
     */
    public static function detectCorruptedExcelId(?string $raw): ?string
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        $trimmed = trim($raw);

        // Notasi ilmiah Excel (mis. 3.20E+15, 3,20123E+15, 1.80101e+15)
        if (preg_match('/^\d+[.,]\d+[eE][+\-]?\d+$/', $trimmed) === 1) {
            return 'Format NIK/No KK rusak menjadi notasi ilmiah Excel. Format kolom NIK/KK sebagai Text di Excel sebelum menyimpan CSV/XLSX.';
        }

        // Angka berakhiran .0 atau ,0 hasil konversi float Excel
        if (preg_match('/^\d+[.,]0+$/', $trimmed) === 1) {
            return 'Format NIK/No KK tampak terkonversi menjadi angka desimal Excel. Format kolom NIK/KK sebagai Text di Excel.';
        }

        // 14-15 digit murni kemungkinan kehilangan nol di depan atau terpotong Excel
        if (preg_match('/^\d{14,15}$/', $trimmed) === 1) {
            return 'NIK/No KK berjumlah '.strlen($trimmed).' digit (seharusnya 16 digit). Periksa apakah Excel memotong angka nol di depan; format kolom sebagai Text.';
        }

        return null;
    }

    /**
     * Bersihkan string dari BOM, spasi berlebih, dan placeholder kosong ("-", "—", "N/A").
     */
    public static function cleanString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $str = preg_replace('/^\xEF\xBB\xBF/', '', (string) $value);
        $str = trim((string) $str);

        if ($str === '' || in_array(strtolower($str), ['-', '—', '–', 'n/a', 'na', 'null'], true)) {
            return null;
        }

        // Rapikan spasi ganda di tengah teks
        return (string) preg_replace('/\s+/', ' ', $str);
    }

    /**
     * Parse tanggal dari format YYYY-MM-DD, DD/MM/YYYY, DD-MM-YYYY, atau Excel serial date.
     * Mengembalikan format Y-m-d jika valid, atau string asli jika tidak valid agar ditolak validator.
     */
    public static function normalizeDate(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        // Excel serial date (numeric > 10000 saat membaca .xlsx)
        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric(trim($value)) && (float) trim($value) > 10000)) {
            try {
                return Carbon::instance(ExcelDate::excelToDateTimeObject((float) $value))->format('Y-m-d');
            } catch (\Throwable) {
                return (string) $value;
            }
        }

        $cleaned = self::cleanString($value);
        if ($cleaned === null) {
            return null;
        }

        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y'] as $format) {
            try {
                $parsed = Carbon::createFromFormat($format, $cleaned);
                if ($parsed !== false && $parsed->format($format) === $cleaned) {
                    return $parsed->format('Y-m-d');
                }
            } catch (\Throwable) {
                // Coba format berikutnya
            }
        }

        return $cleaned;
    }

    /**
     * Deteksi delimiter CSV (',' atau ';') dari baris header pertama.
     */
    public static function detectCsvDelimiter(string $filePath): string
    {
        if (! is_file($filePath) || ! is_readable($filePath)) {
            return ',';
        }

        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        if ($ext !== 'csv' && $ext !== 'txt') {
            return ',';
        }

        $handle = fopen($filePath, 'rb');
        if ($handle === false) {
            return ',';
        }

        try {
            $firstLine = (string) fgets($handle);
            $semicolons = substr_count($firstLine, ';');
            $commas = substr_count($firstLine, ',');

            return $semicolons > $commas ? ';' : ',';
        } finally {
            fclose($handle);
        }
    }

    /**
     * Sensor NIK/No KK (15-16 digit) agar hanya menampilkan 4 digit terakhir.
     */
    public static function maskSensitiveIds(string $message): string
    {
        return (string) preg_replace_callback('/\b\d{15,16}\b/', function (array $matches) {
            $val = $matches[0];
            $last4 = substr($val, -4);

            return str_repeat('*', max(0, strlen($val) - 4)).$last4;
        }, $message);
    }
}

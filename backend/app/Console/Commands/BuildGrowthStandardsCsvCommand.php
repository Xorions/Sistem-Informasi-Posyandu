<?php

namespace App\Console\Commands;

use Database\Seeders\GrowthStandardSeeder;
use Illuminate\Console\Command;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;

/**
 * Membangun file `backend/database/data/growth_standards.csv` dari file resmi WHO
 * yang ditempatkan pada `backend/database/data/who/`.
 *
 * Aturan konversi resmi:
 * - Pemetaan kolom selalu berdasarkan nama kolom (header), bukan posisi indeks.
 * - Mapping indikator: BB_U -> weight, TB_U -> height, HCFA/LK_U -> head_circumference, ACFA/LILA_U -> arm_circumference.
 * - Menggunakan kolom `median` (SD0) persis dari file sumber tanpa pembulatan tambahan,
 *   mengikuti perilaku `GrowthAnalysisService` saat ini.
 * - Aturan umur 24 bulan untuk TB_U (height):
 *     * umur < 24 bulan  -> gunakan baris `length_cm_recumbent` (panjang badan berbaring)
 *     * umur >= 24 bulan -> gunakan baris `height_cm_standing` (tinggi badan berdiri)
 *   Pada umur tepat 24 bulan WHO menyediakan dua baris (selisih ~0.7 cm); baris
 *   `length_cm_recumbent` pada umur 24 bulan tidak dimasukkan agar konsisten dengan
 *   konvensi klinis aplikasi (< 24 bulan recumbent, >= 24 bulan standing) dan mencegah
 *   duplikat kunci (indicator, gender, age_min, age_max, reference_type).
 * - Aturan arm_circumference (WHO ACFA): hanya berlaku untuk umur >= 3 bulan (3..60).
 *   Tidak pernah mengisi atau menginterpolasi umur 0-2 bulan.
 * - Dilarang mengarang/menginterpolasi indikator yang file sumbernya belum tersedia.
 */
class BuildGrowthStandardsCsvCommand extends Command
{
    public const OFFICIAL_SOURCE = 'WHO Child Growth Standards / Permenkes No. 2 Tahun 2020';

    private const INDICATOR_MAP = [
        'BB_U' => 'weight',
        'WFA' => 'weight',
        'WEIGHT' => 'weight',
        'TB_U' => 'height',
        'PB_U' => 'height',
        'LHFA' => 'height',
        'HEIGHT' => 'height',
        'LK_U' => 'head_circumference',
        'HCFA' => 'head_circumference',
        'HEAD_CIRCUMFERENCE' => 'head_circumference',
        'LILA_U' => 'arm_circumference',
        'ACFA' => 'arm_circumference',
        'ARM_CIRCUMFERENCE' => 'arm_circumference',
    ];

    protected $signature = 'growth-standards:build-csv
                            {--source-dir= : Direktori file sumber WHO (default: database/data/who)}
                            {--output= : Path output CSV (default: database/data/growth_standards.csv)}
                            {--doc-version=2020.1 : Versi dokumen standar}';

    protected $description = 'Konversi file resmi WHO Child Growth Standards di database/data/who/ menjadi growth_standards.csv';

    public function handle(): int
    {
        $sourceDir = trim((string) $this->option('source-dir')) ?: database_path('data/who');
        $outputPath = trim((string) $this->option('output')) ?: database_path('data/growth_standards.csv');
        $version = trim((string) $this->option('doc-version')) ?: '2020.1';

        if (! is_dir($sourceDir)) {
            $this->error("Direktori sumber WHO tidak ditemukan: {$sourceDir}");

            return self::FAILURE;
        }

        $files = array_values(array_filter(
            glob($sourceDir.DIRECTORY_SEPARATOR.'*') ?: [],
            fn (string $f) => is_file($f) && in_array(strtolower(pathinfo($f, PATHINFO_EXTENSION)), ['csv', 'xlsx', 'xls'], true)
        ));

        if (count($files) === 0) {
            $this->error("Tidak ada file CSV/XLSX ditemukan di {$sourceDir}.");

            return self::FAILURE;
        }

        $rows = [];
        $seenKeys = [];
        $skippedAge24Recumbent = 0;
        $processedFiles = [];

        try {
            foreach ($files as $file) {
                $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
                $rawTable = $ext === 'csv'
                    ? $this->readCsvAsAssoc($file)
                    : $this->readSpreadsheetAsAssoc($file);

                if (count($rawTable) === 0) {
                    continue;
                }

                $firstKeys = array_keys($rawTable[0]);
                $processedFiles[] = basename($file);

                if (in_array('indicator', $firstKeys, true) && in_array('sex_code', $firstKeys, true)) {
                    $this->parseCombinedWhoRows($rawTable, $file, $version, $rows, $seenKeys, $skippedAge24Recumbent);
                } else {
                    $this->parseStandaloneWhoRows($rawTable, $file, $version, $rows, $seenKeys);
                }
            }
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if (count($rows) === 0) {
            $this->error('Tidak ada baris standar pertumbuhan valid yang dihasilkan dari file sumber.');

            return self::FAILURE;
        }

        // Validasi akhir seluruh baris output sebelum menulis file
        $this->validateOutputRows($rows);

        // Urutkan deterministik: indicator, gender, age_min
        usort($rows, function (array $a, array $b) {
            return [$a['indicator'], $a['gender'], $a['age_min']]
                <=> [$b['indicator'], $b['gender'], $b['age_min']];
        });

        $outDir = dirname($outputPath);
        if (! is_dir($outDir)) {
            mkdir($outDir, 0755, true);
        }

        $handle = fopen($outputPath, 'wb');
        if ($handle === false) {
            $this->error("Gagal membuka file output untuk ditulis: {$outputPath}");

            return self::FAILURE;
        }

        try {
            fputcsv($handle, [
                'indicator', 'gender', 'age_min', 'age_max',
                'reference_type', 'reference_value', 'source', 'version',
            ]);
            foreach ($rows as $row) {
                fputcsv($handle, [
                    $row['indicator'],
                    $row['gender'],
                    $row['age_min'],
                    $row['age_max'],
                    $row['reference_type'],
                    $row['reference_value'],
                    $row['source'],
                    $row['version'],
                ]);
            }
        } finally {
            fclose($handle);
        }

        // Ringkasan agregat per indikator & jenis kelamin
        $counts = [];
        foreach ($rows as $row) {
            $key = $row['indicator'].'|'.$row['gender'];
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        $summaryRows = [];
        foreach ($counts as $key => $count) {
            [$ind, $gen] = explode('|', $key);
            $summaryRows[] = [$ind, $gen, $count];
        }

        $this->info('Berhasil membangun '.count($rows)." baris resmi ke: {$outputPath}");
        $this->line('File sumber diproses: '.implode(', ', $processedFiles));
        if ($skippedAge24Recumbent > 0) {
            $this->line("Baris TB_U umur 24 bulan (length_cm_recumbent) dilewati sesuai aturan >=24 bulan standing: {$skippedAge24Recumbent} baris.");
        }
        $this->table(['Indikator', 'Gender', 'Jumlah Baris'], $summaryRows);

        // Laporkan indikator yang dipakai GrowthAnalysisService tetapi belum tersedia di sumber
        $presentIndicators = array_unique(array_column($rows, 'indicator'));
        $missingIndicators = array_diff(['weight', 'height', 'head_circumference', 'arm_circumference'], $presentIndicators);
        if (count($missingIndicators) > 0) {
            $this->warn('Indikator yang belum tersedia di file sumber (TIDAK diisi/dikarang): '.implode(', ', $missingIndicators));
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<int, array<string, string>>  $rawTable
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, bool>  $seenKeys
     */
    private function parseCombinedWhoRows(
        array $rawTable,
        string $file,
        string $version,
        array &$rows,
        array &$seenKeys,
        int &$skippedAge24Recumbent
    ): void {
        $required = ['indicator', 'sex_code', 'age_months', 'measurement', 'median'];
        $missing = array_diff($required, array_keys($rawTable[0]));
        if (count($missing) > 0) {
            throw new RuntimeException('Kolom wajib tidak ditemukan pada '.basename($file).': '.implode(', ', $missing));
        }

        foreach ($rawTable as $idx => $raw) {
            $lineNo = $idx + 2;
            $rawInd = strtoupper(trim($raw['indicator'] ?? ''));
            $indicator = self::INDICATOR_MAP[$rawInd] ?? null;
            if ($indicator === null) {
                throw new RuntimeException(basename($file)." baris {$lineNo}: indikator '{$rawInd}' tidak dikenali.");
            }

            $gender = strtoupper(trim($raw['sex_code'] ?? ''));
            if (! in_array($gender, ['L', 'P'], true)) {
                throw new RuntimeException(basename($file)." baris {$lineNo}: sex_code '{$gender}' harus L atau P.");
            }

            $ageStr = trim($raw['age_months'] ?? '');
            if ($ageStr === '' || ! ctype_digit($ageStr)) {
                throw new RuntimeException(basename($file)." baris {$lineNo}: age_months '{$ageStr}' harus bilangan bulat >= 0.");
            }
            $age = (int) $ageStr;
            if ($age < 0 || $age > 60) {
                continue;
            }

            $measurement = strtolower(trim($raw['measurement'] ?? ''));

            // Aturan umur 24 bulan untuk TB_U (height):
            // < 24 bulan -> length_cm_recumbent; >= 24 bulan -> height_cm_standing
            if ($indicator === 'height') {
                if ($age < 24 && $measurement !== 'length_cm_recumbent') {
                    continue;
                }
                if ($age >= 24 && $measurement !== 'height_cm_standing') {
                    if ($age === 24 && $measurement === 'length_cm_recumbent') {
                        $skippedAge24Recumbent++;
                    }

                    continue;
                }
            }

            // Aturan arm_circumference WHO: hanya mulai umur 3 bulan
            if ($indicator === 'arm_circumference' && $age < 3) {
                continue;
            }

            $medianRaw = trim($raw['median'] ?? '');
            if ($medianRaw === '' || ! is_numeric($medianRaw) || (float) $medianRaw <= 0) {
                throw new RuntimeException(basename($file)." baris {$lineNo}: nilai median '{$medianRaw}' tidak valid.");
            }

            $this->appendRow($rows, $seenKeys, [
                'indicator' => $indicator,
                'gender' => $gender,
                'age_min' => $age,
                'age_max' => $age,
                'reference_type' => 'median',
                'reference_value' => $medianRaw,
                'source' => self::OFFICIAL_SOURCE,
                'version' => $version,
            ], basename($file)." baris {$lineNo}");
        }
    }

    /**
     * Parser untuk file WHO standalone (mis. hcfa_boys_0-to-5-years_zscores.xlsx / acfa_girls_3-to-5-years_zscores.xlsx).
     *
     * @param  array<int, array<string, string>>  $rawTable
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, bool>  $seenKeys
     */
    private function parseStandaloneWhoRows(
        array $rawTable,
        string $file,
        string $version,
        array &$rows,
        array &$seenKeys
    ): void {
        $filename = strtolower(basename($file));

        $indicator = match (true) {
            str_contains($filename, 'hcfa') || str_contains($filename, 'head') => 'head_circumference',
            str_contains($filename, 'acfa') || str_contains($filename, 'arm') || str_contains($filename, 'muac') => 'arm_circumference',
            str_contains($filename, 'wfa') || str_contains($filename, 'weight') => 'weight',
            str_contains($filename, 'lhfa') || str_contains($filename, 'height') || str_contains($filename, 'length') => 'height',
            default => throw new RuntimeException('Tidak dapat menentukan indikator dari nama file standalone: '.basename($file)),
        };

        $gender = match (true) {
            str_contains($filename, 'boy') || str_contains($filename, 'male') || str_contains($filename, '_l_') => 'L',
            str_contains($filename, 'girl') || str_contains($filename, 'female') || str_contains($filename, '_p_') => 'P',
            default => throw new RuntimeException('Tidak dapat menentukan jenis kelamin (boys/girls) dari nama file: '.basename($file)),
        };

        $headers = array_keys($rawTable[0]);
        $ageCol = $this->findColumn($headers, ['month', 'age_months', 'months']);
        $medianCol = $this->findColumn($headers, ['sd0', 'median', 'm']);

        if ($ageCol === null || $medianCol === null) {
            throw new RuntimeException(
                'File '.basename($file).' harus memiliki kolom umur (Month/age_months) dan median (SD0/median/M).'
            );
        }

        foreach ($rawTable as $idx => $raw) {
            $lineNo = $idx + 2;
            $ageStr = trim($raw[$ageCol] ?? '');
            if ($ageStr === '' || ! ctype_digit($ageStr)) {
                throw new RuntimeException(basename($file)." baris {$lineNo}: nilai kolom {$ageCol} ('{$ageStr}') bukan bilangan bulat.");
            }
            $age = (int) $ageStr;
            if ($age < 0 || $age > 60) {
                continue;
            }
            // Arm circumference WHO hanya mulai umur 3 bulan; jangan pernah isi 0-2 bulan
            if ($indicator === 'arm_circumference' && $age < 3) {
                continue;
            }

            $medianRaw = trim($raw[$medianCol] ?? '');
            if ($medianRaw === '' || ! is_numeric($medianRaw) || (float) $medianRaw <= 0) {
                throw new RuntimeException(basename($file)." baris {$lineNo}: nilai kolom {$medianCol} ('{$medianRaw}') tidak valid.");
            }

            $this->appendRow($rows, $seenKeys, [
                'indicator' => $indicator,
                'gender' => $gender,
                'age_min' => $age,
                'age_max' => $age,
                'reference_type' => 'median',
                'reference_value' => $medianRaw,
                'source' => self::OFFICIAL_SOURCE,
                'version' => $version,
            ], basename($file)." baris {$lineNo}");
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, bool>  $seenKeys
     * @param  array<string, mixed>  $row
     */
    private function appendRow(array &$rows, array &$seenKeys, array $row, string $context): void
    {
        $key = implode('|', [
            $row['indicator'],
            $row['gender'],
            $row['age_min'],
            $row['age_max'],
            $row['reference_type'],
        ]);

        if (isset($seenKeys[$key])) {
            throw new RuntimeException("Duplikat kunci standar pertumbuhan ({$key}) ditemukan pada {$context}.");
        }

        $seenKeys[$key] = true;
        $rows[] = $row;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function validateOutputRows(array $rows): void
    {
        foreach ($rows as $idx => $row) {
            foreach (['indicator', 'gender', 'age_min', 'age_max', 'reference_type', 'reference_value', 'source', 'version'] as $col) {
                if (! isset($row[$col]) || trim((string) $row[$col]) === '') {
                    throw new RuntimeException("Validasi gagal: kolom '{$col}' kosong pada baris hasil ke-".($idx + 1));
                }
            }
            if (! is_numeric($row['reference_value'])) {
                throw new RuntimeException("Validasi gagal: reference_value non-numerik pada baris hasil ke-".($idx + 1));
            }
            if (stripos((string) $row['source'], GrowthStandardSeeder::NON_OFFICIAL_SOURCE_MARKER) !== false
                || stripos((string) $row['source'], 'CONTOH') !== false) {
                throw new RuntimeException('Validasi gagal: kolom source mengandung penanda non-resmi/CONTOH.');
            }
        }
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function readCsvAsAssoc(string $path): array
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException("Gagal membuka file CSV: {$path}");
        }

        try {
            $header = fgetcsv($handle);
            if (! is_array($header) || count($header) === 0) {
                return [];
            }

            $cols = array_map(
                fn ($c) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $c))),
                $header
            );

            $result = [];
            while (($raw = fgetcsv($handle)) !== false) {
                if (count(array_filter($raw, fn ($v) => trim((string) $v) !== '')) === 0) {
                    continue;
                }
                $assoc = [];
                foreach ($cols as $i => $col) {
                    $assoc[$col] = isset($raw[$i]) ? trim((string) $raw[$i]) : '';
                }
                $result[] = $assoc;
            }

            return $result;
        } finally {
            fclose($handle);
        }
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function readSpreadsheetAsAssoc(string $path): array
    {
        $spreadsheet = IOFactory::load($path);
        $sheet = $spreadsheet->getActiveSheet();
        $allRows = $sheet->toArray(null, true, false, false);
        if (count($allRows) < 2) {
            return [];
        }

        $cols = array_map(
            fn ($c) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $c))),
            $allRows[0]
        );

        $result = [];
        for ($r = 1; $r < count($allRows); $r++) {
            $raw = $allRows[$r];
            if (count(array_filter($raw, fn ($v) => trim((string) $v) !== '')) === 0) {
                continue;
            }
            $assoc = [];
            foreach ($cols as $i => $col) {
                $assoc[$col] = isset($raw[$i]) ? trim((string) $raw[$i]) : '';
            }
            $result[] = $assoc;
        }

        return $result;
    }

    /**
     * @param  array<int, string>  $headers
     * @param  array<int, string>  $candidates
     */
    private function findColumn(array $headers, array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if (in_array($candidate, $headers, true)) {
                return $candidate;
            }
        }

        return null;
    }
}

<?php

namespace Database\Seeders;

use App\Models\GrowthStandard;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Seeder terpisah untuk tabel `growth_standards`.
 *
 * - Membaca data resmi dari `backend/database/data/growth_standards.csv`
 *   (Permenkes No. 2 Tahun 2020 / WHO Child Growth Standards).
 * - Di lingkungan `production` (atau saat mode strict dari ProductionDatabaseSeeder),
 *   seeder WAJIB berhenti dengan error jelas jika CSV kosong / belum diisi data resmi.
 * - Di lingkungan `local`/`preview`/`testing` (non-strict), jika CSV resmi belum diisi,
 *   seeder menggunakan data pendekatan internal lama agar pengembangan & pengujian tetap jalan.
 */
class GrowthStandardSeeder extends Seeder
{
    private const ALLOWED_INDICATORS = [
        'weight',
        'height',
        'length',
        'head_circumference',
        'arm_circumference',
        'bb_u',
        'tb_u',
        'pb_u',
        'bb_tb',
        'bb_pb',
        'imt_u',
        'lk_u',
        'lila_u',
    ];

    private const ALLOWED_GENDERS = ['L', 'P', 'ALL'];

    public const NON_OFFICIAL_SOURCE_MARKER = 'Internal median approximation';

    public function run(bool $requireOfficial = false): void
    {
        $strict = $requireOfficial || app()->environment('production');
        $csvPath = $this->resolveCsvPath();

        $rows = $this->readOfficialCsv($csvPath, $strict);

        if (count($rows) > 0) {
            DB::transaction(function () use ($rows) {
                foreach ($rows as $row) {
                    GrowthStandard::updateOrCreate(
                        [
                            'indicator' => $row['indicator'],
                            'gender' => $row['gender'],
                            'age_min' => $row['age_min'],
                            'age_max' => $row['age_max'],
                            'reference_type' => $row['reference_type'],
                        ],
                        [
                            'reference_value' => $row['reference_value'],
                            'source' => $row['source'],
                            'version' => $row['version'],
                        ]
                    );
                }
            });

            $this->command?->info('GrowthStandardSeeder: '.count($rows).' baris standar pertumbuhan resmi berhasil dimuat.');

            return;
        }

        if ($strict) {
            throw new RuntimeException(
                "Data standar pertumbuhan resmi di {$csvPath} masih kosong atau hanya berisi template header. ".
                'Isi CSV menggunakan tabel resmi Permenkes No. 2 Tahun 2020 / WHO Child Growth Standards (lihat docs/growth-standards.md) sebelum menjalankan seeding production.'
            );
        }

        // BUKAN STANDAR RESMI: Data pendekatan internal hanya untuk lingkungan local/preview/testing.
        // Dilarang dipakai untuk keputusan klinis atau lingkungan production.
        $this->seedLocalApproximation();
    }

    private function resolveCsvPath(): string
    {
        $override = trim((string) env('GROWTH_STANDARDS_PATH', env('PRODUCTION_GROWTH_STANDARDS_CSV', '')));

        return $override !== ''
            ? $override
            : database_path('data/growth_standards.csv');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function readOfficialCsv(string $path, bool $strict): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            if ($strict) {
                throw new RuntimeException(
                    "File CSV standar pertumbuhan resmi tidak ditemukan: {$path}. Lihat docs/growth-standards.md untuk cara pengisiannya."
                );
            }

            return [];
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException("Gagal membuka file CSV standar pertumbuhan: {$path}");
        }

        try {
            $header = fgetcsv($handle);
            if (! is_array($header) || count($header) === 0) {
                return [];
            }

            $normalizedHeader = array_map(
                fn ($col) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $col))),
                $header
            );

            $requiredColumns = [
                'indicator',
                'gender',
                'age_min',
                'age_max',
                'reference_type',
                'reference_value',
                'source',
                'version',
            ];
            $missing = array_diff($requiredColumns, $normalizedHeader);
            if (count($missing) > 0) {
                throw new RuntimeException(
                    'Header CSV growth_standards tidak valid. Kolom wajib: '.implode(', ', $requiredColumns).
                    '. Kolom yang kurang: '.implode(', ', $missing)
                );
            }

            $rows = [];
            $lineNumber = 1;

            while (($rawRow = fgetcsv($handle)) !== false) {
                $lineNumber++;
                if (count(array_filter($rawRow, fn ($v) => trim((string) $v) !== '')) === 0) {
                    continue;
                }

                $assoc = [];
                foreach ($normalizedHeader as $idx => $col) {
                    $assoc[$col] = isset($rawRow[$idx]) ? trim((string) $rawRow[$idx]) : '';
                }

                if ($strict) {
                    foreach ($assoc as $col => $val) {
                        if (stripos($val, 'CONTOH') !== false) {
                            throw new RuntimeException(
                                "File {$path} baris {$lineNumber} masih berisi template 'CONTOH' pada kolom '{$col}'."
                            );
                        }
                    }
                }

                $indicator = strtolower($assoc['indicator']);
                $gender = strtoupper($assoc['gender']);
                $source = $assoc['source'];

                if (! in_array($indicator, self::ALLOWED_INDICATORS, true)) {
                    throw new RuntimeException("File {$path} baris {$lineNumber}: indicator '{$indicator}' tidak dikenali.");
                }

                if (! in_array($gender, self::ALLOWED_GENDERS, true)) {
                    throw new RuntimeException("File {$path} baris {$lineNumber}: gender '{$gender}' harus L, P, atau ALL.");
                }

                if (! is_numeric($assoc['age_min']) || ! is_numeric($assoc['age_max']) || (int) $assoc['age_min'] < 0 || (int) $assoc['age_max'] < (int) $assoc['age_min']) {
                    throw new RuntimeException("File {$path} baris {$lineNumber}: rentang age_min..age_max tidak valid.");
                }

                if ($assoc['reference_type'] === '' || ! is_numeric($assoc['reference_value'])) {
                    throw new RuntimeException("File {$path} baris {$lineNumber}: reference_type dan reference_value numerik wajib diisi.");
                }

                if ($strict && ($source === '' || stripos($source, self::NON_OFFICIAL_SOURCE_MARKER) !== false)) {
                    throw new RuntimeException(
                        "File {$path} baris {$lineNumber}: kolom source wajib mencantumkan sumber resmi (mis. Permenkes No. 2 Tahun 2020 / WHO Child Growth Standards), bukan data pendekatan internal."
                    );
                }

                $rows[] = [
                    'indicator' => $indicator,
                    'gender' => $gender,
                    'age_min' => (int) $assoc['age_min'],
                    'age_max' => (int) $assoc['age_max'],
                    'reference_type' => $assoc['reference_type'],
                    'reference_value' => round((float) $assoc['reference_value'], 2),
                    'source' => $source !== '' ? $source : 'Official Growth Standard',
                    'version' => $assoc['version'] !== '' ? $assoc['version'] : '1.0',
                ];
            }

            return $rows;
        } finally {
            fclose($handle);
        }
    }

    /**
     * BUKAN STANDAR RESMI — hanya dipertahankan untuk lingkungan local/preview/testing
     * agar fitur grafik dan pengujian lokal tetap berfungsi saat CSV resmi belum diisi.
     */
    private function seedLocalApproximation(): void
    {
        $indicators = ['weight', 'height', 'head_circumference', 'arm_circumference'];

        DB::transaction(function () use ($indicators) {
            foreach ($indicators as $ind) {
                for ($age = 0; $age < 60; $age += 6) {
                    $val = match ($ind) {
                        'weight' => 3 + ($age * 0.45),
                        'height' => 50 + ($age * 1.5),
                        'head_circumference' => 35 + ($age * 0.35),
                        'arm_circumference' => 11 + ($age * 0.1),
                        default => 10,
                    };

                    GrowthStandard::firstOrCreate(
                        [
                            'indicator' => $ind,
                            'gender' => 'ALL',
                            'age_min' => $age,
                            'age_max' => $age + 5,
                            'reference_type' => 'median',
                        ],
                        [
                            'reference_value' => round($val, 1),
                            'source' => self::NON_OFFICIAL_SOURCE_MARKER.' (ganti dengan standar resmi)',
                            'version' => '1.0',
                        ]
                    );
                }
            }
        });
    }
}

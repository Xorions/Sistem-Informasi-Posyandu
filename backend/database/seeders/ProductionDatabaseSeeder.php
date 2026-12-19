<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\EducationCategory;
use App\Models\Posyandu;
use App\Models\User;
use App\Support\PhoneNormalizer;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Seeder resmi untuk inisialisasi database PRODUCTION.
 *
 * TIDAK boleh memanggil seeder demo/preview/dummy apa pun
 * (DatabaseSeeder, PreviewDatabaseSeeder, PosyanduSeeder, UserSeeder, dll.).
 *
 * Mengisi:
 *  1. Data Posyandu resmi dari backend/database/data/posyandu.production.csv
 *  2. Satu akun ADMIN awal dari env (ADMIN_NAME, ADMIN_EMAIL, ADMIN_PASSWORD)
 *     yang ditautkan ke seluruh posyandu melalui tabel pivot `user_posyandu`
 *  3. Kategori edukasi standar (`education_categories`)
 *  4. Standar pertumbuhan resmi melalui GrowthStandardSeeder
 */
class ProductionDatabaseSeeder extends Seeder
{
    public const MIN_PASSWORD_LENGTH = 12;

    private const FORBIDDEN_PASSWORDS = [
        'password123',
        'password',
        'admin123',
        '123456789012',
    ];

    private const EDUCATION_CATEGORIES = [
        'Gizi Anak',
        'ASI',
        'MPASI',
        'Imunisasi',
        'Pertumbuhan Anak',
        'Kebersihan',
        'Pola Hidup Sehat',
        'Kesehatan Ibu',
        'Kesehatan Balita',
    ];

    public function run(): void
    {
        $adminConfig = $this->resolveAndValidateAdminCredentials();
        $posyanduRows = $this->loadAndValidatePosyanduCsv($this->resolvePosyanduCsvPath());

        DB::transaction(function () use ($adminConfig, $posyanduRows) {
            // 1. Seed Posyandu resmi (idempotent via kode_posyandu)
            $posyanduIds = [];
            foreach ($posyanduRows as $row) {
                $posyandu = Posyandu::withTrashed()->updateOrCreate(
                    ['kode_posyandu' => $row['kode_posyandu']],
                    [
                        'nama_posyandu' => $row['nama_posyandu'],
                        'alamat' => $row['alamat'],
                        'desa_kelurahan' => $row['desa_kelurahan'],
                        'nama_ketua' => $row['nama_ketua'],
                        'nomor_telepon' => $row['nomor_telepon'],
                        'status' => 'active',
                        'deleted_at' => null,
                    ]
                );
                $posyanduIds[] = $posyandu->id;
            }

            // 2. Seed akun ADMIN awal (idempotent via email) dan tautkan ke semua posyandu
            $admin = User::updateOrCreate(
                ['email' => $adminConfig['email']],
                [
                    'name' => $adminConfig['name'],
                    'password' => Hash::make($adminConfig['password']),
                    'role' => Role::ADMIN->value,
                ]
            );
            $admin->posyandus()->sync($posyanduIds);

            // 3. Seed education_categories (idempotent via slug)
            foreach (self::EDUCATION_CATEGORIES as $categoryName) {
                EducationCategory::updateOrCreate(
                    ['slug' => Str::slug($categoryName)],
                    [
                        'name' => $categoryName,
                        'description' => 'Kategori '.$categoryName,
                    ]
                );
            }

            // 4. Seed standar pertumbuhan resmi (wajib CSV resmi, tidak pernah fallback ke data pendekatan)
            $this->call(GrowthStandardSeeder::class, false, ['requireOfficial' => true]);
        });

        $this->command?->info('ProductionDatabaseSeeder selesai dijalankan secara idempotent.');
    }

    /**
     * @return array{name: string, email: string, password: string}
     */
    private function resolveAndValidateAdminCredentials(): array
    {
        $name = trim((string) env('ADMIN_NAME', ''));
        $email = strtolower(trim((string) env('ADMIN_EMAIL', '')));
        $password = (string) env('ADMIN_PASSWORD', '');

        if ($name === '' || $email === '' || $password === '') {
            throw new RuntimeException(
                'Kredensial admin belum lengkap. Wajib set env ADMIN_NAME, ADMIN_EMAIL, dan ADMIN_PASSWORD sebelum menjalankan ProductionDatabaseSeeder.'
            );
        }

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException("Format ADMIN_EMAIL tidak valid: '{$email}'.");
        }

        if (str_ends_with($email, '@example.test') || str_ends_with($email, '@posyandu-terpadu.internal')) {
            throw new RuntimeException(
                "ADMIN_EMAIL tidak boleh menggunakan domain demo/preview ('{$email}'). Gunakan email resmi."
            );
        }

        if (strlen($password) < self::MIN_PASSWORD_LENGTH) {
            throw new RuntimeException(
                'ADMIN_PASSWORD terlalu pendek. Minimal '.self::MIN_PASSWORD_LENGTH.' karakter untuk akun ADMIN production.'
            );
        }

        if (in_array(strtolower(trim($password)), self::FORBIDDEN_PASSWORDS, true)) {
            throw new RuntimeException(
                'ADMIN_PASSWORD tidak boleh menggunakan password default/lemah (seperti "password123").'
            );
        }

        return [
            'name' => $name,
            'email' => $email,
            'password' => $password,
        ];
    }

    private function resolvePosyanduCsvPath(): string
    {
        $override = trim((string) env('POSYANDU_DATA_PATH', env('PRODUCTION_POSYANDU_CSV', '')));

        return $override !== ''
            ? $override
            : database_path('data/posyandu.production.csv');
    }

    /**
     * @return array<int, array<string, ?string>>
     */
    private function loadAndValidatePosyanduCsv(string $path): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException(
                "File CSV posyandu production tidak ditemukan: {$path}. Salin dari backend/database/templates/posyandu.production.csv lalu isi dengan data posyandu resmi."
            );
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException("Gagal membuka file CSV posyandu: {$path}");
        }

        try {
            $header = fgetcsv($handle);
            if (! is_array($header) || count($header) === 0) {
                throw new RuntimeException("File CSV posyandu kosong: {$path}");
            }

            $normalizedHeader = array_map(
                fn ($col) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $col))),
                $header
            );

            $requiredColumns = ['kode', 'nama', 'alamat', 'desa_kelurahan', 'ketua', 'no_telepon'];
            $missing = array_diff($requiredColumns, $normalizedHeader);
            if (count($missing) > 0) {
                throw new RuntimeException(
                    'Header CSV posyandu tidak sesuai. Kolom wajib: '.implode(', ', $requiredColumns).
                    '. Kolom yang kurang: '.implode(', ', $missing)
                );
            }

            $rows = [];
            $seenCodes = [];
            $lineNumber = 1;

            while (($rawRow = fgetcsv($handle)) !== false) {
                $lineNumber++;

                // Lewati baris benar-benar kosong
                if (count(array_filter($rawRow, fn ($v) => trim((string) $v) !== '')) === 0) {
                    continue;
                }

                $assoc = [];
                foreach ($normalizedHeader as $idx => $col) {
                    $assoc[$col] = isset($rawRow[$idx]) ? trim((string) $rawRow[$idx]) : '';
                }

                // Tolak baris template CONTOH agar data fiktif tidak pernah lolos ke production
                foreach ($assoc as $col => $val) {
                    if (stripos($val, 'CONTOH') !== false) {
                        throw new RuntimeException(
                            "File {$path} baris {$lineNumber} masih berisi data template 'CONTOH' pada kolom '{$col}'. Hapus baris contoh dan isi dengan data posyandu resmi."
                        );
                    }
                }

                $kode = strtoupper($assoc['kode']);
                $nama = $assoc['nama'];
                $alamat = $assoc['alamat'];

                if ($kode === '' || $nama === '' || $alamat === '') {
                    throw new RuntimeException(
                        "File {$path} baris {$lineNumber}: kolom kode, nama, dan alamat wajib diisi."
                    );
                }

                if (isset($seenCodes[$kode])) {
                    throw new RuntimeException(
                        "File {$path} baris {$lineNumber}: kode posyandu duplikat '{$kode}'."
                    );
                }
                $seenCodes[$kode] = true;

                $phone = $assoc['no_telepon'] !== ''
                    ? PhoneNormalizer::normalize($assoc['no_telepon'])
                    : null;

                $rows[] = [
                    'kode_posyandu' => $kode,
                    'nama_posyandu' => $nama,
                    'alamat' => $alamat,
                    'desa_kelurahan' => $assoc['desa_kelurahan'] !== '' ? $assoc['desa_kelurahan'] : null,
                    'nama_ketua' => $assoc['ketua'] !== '' ? $assoc['ketua'] : null,
                    'nomor_telepon' => $phone,
                ];
            }

            if (count($rows) === 0) {
                throw new RuntimeException(
                    "File {$path} tidak memiliki baris data posyandu resmi. Isi minimal 1 posyandu sebelum seeding production."
                );
            }

            return $rows;
        } finally {
            fclose($handle);
        }
    }
}

<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Child;
use App\Models\EducationCategory;
use App\Models\GrowthStandard;
use App\Models\Kader;
use App\Models\ParentModel;
use App\Models\Posyandu;
use App\Models\User;
use App\Providers\AppServiceProvider;
use Database\Seeders\ProductionDatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

class ProductionMigrationAndImportTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }

        // Bersihkan env test
        $this->setEnvVars([
            'ADMIN_NAME' => null,
            'ADMIN_EMAIL' => null,
            'ADMIN_PASSWORD' => null,
            'PRODUCTION_POSYANDU_CSV' => null,
            'PRODUCTION_GROWTH_STANDARDS_CSV' => null,
        ]);

        parent::tearDown();
    }

    public function test_production_seeder_is_idempotent_and_creates_master_data_without_demo_users(): void
    {
        $posyanduCsv = $this->createTempCsv("kode,nama,alamat,desa_kelurahan,ketua,no_telepon\n".
            "PSY-01,Posyandu Cut Nyak Dien,Jl. Merdeka No. 1,Desa Sabah Balau,Ibu Siti,+62 812-3456-7890\n".
            "PSY-02,Posyandu Kartika,Jl. Melati No. 2,Desa Sabah Balau,Ibu Ani,6281398765432\n");

        $growthCsv = $this->createTempCsv("indicator,gender,age_min,age_max,reference_type,reference_value,source,version\n".
            "weight,L,0,0,median,3.30,Permenkes No. 2 Tahun 2020,2020.1\n".
            "weight,P,0,0,median,3.20,Permenkes No. 2 Tahun 2020,2020.1\n");

        $this->setEnvVars([
            'ADMIN_NAME' => 'Admin Resmi Posyandu',
            'ADMIN_EMAIL' => 'admin@posyandu-resmi.id',
            'ADMIN_PASSWORD' => 'KuatBanget#2026!',
            'PRODUCTION_POSYANDU_CSV' => $posyanduCsv,
            'PRODUCTION_GROWTH_STANDARDS_CSV' => $growthCsv,
        ]);

        // Jalankan 2 kali untuk menguji idempotency
        $this->seed(ProductionDatabaseSeeder::class);
        $this->seed(ProductionDatabaseSeeder::class);

        $this->assertEquals(2, Posyandu::count());
        $this->assertEquals('081234567890', Posyandu::where('kode_posyandu', 'PSY-01')->first()->nomor_telepon);
        $this->assertEquals('081398765432', Posyandu::where('kode_posyandu', 'PSY-02')->first()->nomor_telepon);

        $this->assertEquals(1, User::count());
        $admin = User::where('email', 'admin@posyandu-resmi.id')->first();
        $this->assertNotNull($admin);
        $this->assertEquals(Role::ADMIN->value, $admin->role);
        $this->assertEquals(2, $admin->posyandus()->count());

        $this->assertGreaterThan(0, EducationCategory::count());
        $this->assertEquals(2, GrowthStandard::count());

        // Verifikasi production:check lolos saat APP_DEBUG=false dan koneksi non-pooler
        config([
            'app.debug' => false,
            'app.key' => 'base64:dGVzdGtleTEyMzQ1Njc4OTAxMjM0NTY3ODkwMTIzNDU=',
            'database.connections.pgsql.host' => 'db.direct.internal',
            'database.connections.pgsql.url' => null,
            'database.connections.pgsql.port' => 5432,
        ]);
        $exitCode = Artisan::call('production:check');
        $this->assertEquals(0, $exitCode, Artisan::output());
    }

    public function test_production_seeder_rejects_weak_or_default_password(): void
    {
        $posyanduCsv = $this->createTempCsv("kode,nama,alamat,desa_kelurahan,ketua,no_telepon\n".
            "PSY-01,Posyandu Resmi,Jl. Utama No. 1,Desa Resmi,Ibu Ketua,081234567890\n");

        // Kasus 1: password123 ditolak
        $this->setEnvVars([
            'ADMIN_NAME' => 'Admin Resmi',
            'ADMIN_EMAIL' => 'admin@posyandu-resmi.id',
            'ADMIN_PASSWORD' => 'password123',
            'PRODUCTION_POSYANDU_CSV' => $posyanduCsv,
        ]);

        $this->expectException(RuntimeException::class);
        $this->seed(ProductionDatabaseSeeder::class);
    }

    public function test_production_seeder_rejects_short_password(): void
    {
        $posyanduCsv = $this->createTempCsv("kode,nama,alamat,desa_kelurahan,ketua,no_telepon\n".
            "PSY-01,Posyandu Resmi,Jl. Utama No. 1,Desa Resmi,Ibu Ketua,081234567890\n");

        $this->setEnvVars([
            'ADMIN_NAME' => 'Admin Resmi',
            'ADMIN_EMAIL' => 'admin@posyandu-resmi.id',
            'ADMIN_PASSWORD' => 'Pendek123!',
            'PRODUCTION_POSYANDU_CSV' => $posyanduCsv,
        ]);

        $this->expectException(RuntimeException::class);
        $this->seed(ProductionDatabaseSeeder::class);
    }

    public function test_production_seeder_rejects_contoh_rows_and_empty_growth_standards(): void
    {
        $contohPosyanduCsv = $this->createTempCsv("kode,nama,alamat,desa_kelurahan,ketua,no_telepon\n".
            "CONTOH-PSY001,CONTOH Posyandu,Jl. Contoh,Desa Contoh,Ibu Contoh,081234567890\n");

        $this->setEnvVars([
            'ADMIN_NAME' => 'Admin Resmi',
            'ADMIN_EMAIL' => 'admin@posyandu-resmi.id',
            'ADMIN_PASSWORD' => 'KuatBanget#2026!',
            'PRODUCTION_POSYANDU_CSV' => $contohPosyanduCsv,
        ]);

        try {
            $this->seed(ProductionDatabaseSeeder::class);
            $this->fail('Seharusnya menolak baris CONTOH.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('CONTOH', $e->getMessage());
        }

        // Posyandu valid, tetapi growth_standards.csv kosong (hanya header) -> harus gagal
        $validPosyanduCsv = $this->createTempCsv("kode,nama,alamat,desa_kelurahan,ketua,no_telepon\n".
            "PSY-01,Posyandu Resmi,Jl. Utama No. 1,Desa Resmi,Ibu Ketua,081234567890\n");
        $emptyGrowthCsv = $this->createTempCsv("indicator,gender,age_min,age_max,reference_type,reference_value,source,version\n");

        $this->setEnvVars([
            'PRODUCTION_POSYANDU_CSV' => $validPosyanduCsv,
            'PRODUCTION_GROWTH_STANDARDS_CSV' => $emptyGrowthCsv,
        ]);

        $this->expectException(RuntimeException::class);
        $this->seed(ProductionDatabaseSeeder::class);
    }

    public function test_import_parents_validates_nik_normalizes_phone_and_supports_dry_run(): void
    {
        $posyandu = Posyandu::create([
            'kode_posyandu' => 'PSY01',
            'nama_posyandu' => 'Posyandu Melati',
            'alamat' => 'Jl. Melati 1',
            'status' => 'active',
        ]);

        $csv = $this->createTempCsv(
            "nik,nama_lengkap,tempat_lahir,tanggal_lahir,jenis_kelamin,alamat,nomor_telepon,pekerjaan,email\n".
            "1801010101900001,Siti Aminah,Lampung,1990-01-01,P,Jl. Mawar 1,+62 812-3456-7890,Ibu Rumah Tangga,\n".
            "180101010190002,Budi Salah NIK,Lampung,1988-05-05,L,Jl. Mawar 2,6281398765432,Wiraswasta,\n"
        );

        // 1. Dry-run tidak menulis ke DB maupun audit_logs
        $dryExit = Artisan::call('import:parents', [
            'file' => $csv,
            '--posyandu' => $posyandu->kode_posyandu,
            '--dry-run' => true,
        ]);
        $this->assertEquals(0, $dryExit);
        $this->assertEquals(0, ParentModel::count());
        $this->assertEquals(0, AuditLog::where('action', 'import')->count());

        // 2. Mode normal: baris valid masuk dengan telepon dinormalisasi, baris NIK 15 digit ditolak
        $runExit = Artisan::call('import:parents', [
            'file' => $csv,
            '--posyandu' => $posyandu->kode_posyandu,
        ]);
        $this->assertEquals(0, $runExit);
        $this->assertEquals(1, ParentModel::count());

        $parent = ParentModel::where('nik', '1801010101900001')->first();
        $this->assertNotNull($parent);
        $this->assertEquals('081234567890', $parent->nomor_telepon);
        $this->assertEquals(1, AuditLog::where('action', 'import')->where('module', 'parents')->count());

        // 3. Idempotent: jalankan ulang tanpa --update-existing -> tidak menduplikasi
        Artisan::call('import:parents', [
            'file' => $csv,
            '--posyandu' => $posyandu->kode_posyandu,
        ]);
        $this->assertEquals(1, ParentModel::count());
    }

    public function test_import_children_rejects_out_of_range_weight_and_15_digit_nik(): void
    {
        $posyandu = Posyandu::create([
            'kode_posyandu' => 'PSY01',
            'nama_posyandu' => 'Posyandu Melati',
            'alamat' => 'Jl. Melati 1',
            'status' => 'active',
        ]);

        User::create([
            'name' => 'Admin Resmi',
            'email' => 'admin@posyandu-resmi.id',
            'password' => Hash::make('KuatBanget#2026!'),
            'role' => Role::ADMIN->value,
        ]);

        ParentModel::create([
            'nik' => '1801010101900001',
            'nama_lengkap' => 'Siti Aminah',
            'nomor_telepon' => '081234567890',
        ]);

        $csv = $this->createTempCsv(
            "nik,nama_lengkap,nama_panggilan,tempat_lahir,tanggal_lahir,jenis_kelamin,alamat,nomor_kk,status,parent_nik,relationship,is_primary_contact,examination_date,weight,height,length,head_circumference,arm_circumference\n".
            "1801010101240001,Ahmad Valid,Ahmad,Lampung,2024-01-10,L,Jl. Mawar 1,1801010101200001,active,1801010101900001,Ibu,1,2026-01-10,11.5,82.0,82.0,46.0,14.5\n".
            "1801010101240002,Anak BB Terlalu Berat,Berat,Lampung,2024-02-10,L,Jl. Mawar 1,1801010101200001,active,1801010101900001,Ibu,1,2026-01-10,50.0,82.0,82.0,46.0,14.5\n".
            "180101010124003,Anak NIK Pendek,Pendek,Lampung,2024-03-10,P,Jl. Mawar 1,1801010101200001,active,1801010101900001,Ibu,1,,,,,,,\n"
        );

        $exitCode = Artisan::call('import:children', [
            'file' => $csv,
            '--posyandu' => $posyandu->kode_posyandu,
        ]);

        $this->assertEquals(0, $exitCode);
        // Hanya 1 baris valid yang berhasil disimpan
        $this->assertEquals(1, Child::count());

        $child = Child::where('nik', '1801010101240001')->first();
        $this->assertNotNull($child);
        $this->assertEquals(1, $child->parents()->count());
        $this->assertEquals(1, $child->examinations()->count());
        $this->assertEquals(11.5, (float) $child->examinations()->first()->growthRecord->weight);
    }

    public function test_import_kader_normalizes_phone_and_does_not_leak_passwords_to_audit_log(): void
    {
        $posyandu = Posyandu::create([
            'kode_posyandu' => 'PSY01',
            'nama_posyandu' => 'Posyandu Melati',
            'alamat' => 'Jl. Melati 1',
            'status' => 'active',
        ]);

        $csv = $this->createTempCsv(
            "nama_kader,nik_kader,no_hp,jabatan,pendidikan,alamat,tanggal_mulai_tugas,status,email\n".
            "Ibu Rina Kader,1801010101850001,6281234567891,Ketua,SMA,Jl. Kenanga 1,2023-01-01,active,rina.kader@posyandu-resmi.id\n"
        );

        $exitCode = Artisan::call('import:kader', [
            'file' => $csv,
            '--posyandu' => $posyandu->kode_posyandu,
        ]);

        $this->assertEquals(0, $exitCode);
        $kader = Kader::where('nik_kader', '1801010101850001')->first();
        $this->assertNotNull($kader);
        $this->assertEquals('081234567891', $kader->no_hp);
        $this->assertNotNull($kader->user_id);

        $audit = AuditLog::where('action', 'import')->where('module', 'kader')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertStringNotContainsString('1801010101850001', (string) $audit->new_values);
        $this->assertStringNotContainsString('password', (string) $audit->new_values);
    }

    public function test_ip_debug_endpoint_is_not_registered_outside_preview(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())->map(fn ($r) => $r->uri());
        $this->assertFalse($routes->contains('api/preview/ip-debug'));

        $response = $this->getJson('/api/preview/ip-debug');
        $response->assertStatus(404);
    }

    public function test_app_service_provider_fails_fast_when_production_has_debug_true(): void
    {
        $originalEnv = $this->app['env'];
        try {
            $this->app['env'] = 'production';
            config(['app.debug' => true, 'app.key' => 'base64:dGVzdGtleTEyMzQ1Njc4OTAxMjM0NTY3ODkwMTIzNDU=']);

            $provider = new AppServiceProvider($this->app);
            $this->expectException(RuntimeException::class);
            $provider->boot();
        } finally {
            $this->app['env'] = $originalEnv;
            config(['app.debug' => false]);
        }
    }

    public function test_production_check_fails_when_demo_user_exists(): void
    {
        User::create([
            'name' => 'Demo Admin',
            'email' => 'admin@example.test',
            'password' => Hash::make('password123'),
            'role' => Role::ADMIN->value,
        ]);

        config(['app.debug' => false, 'app.key' => 'base64:dGVzdGtleTEyMzQ1Njc4OTAxMjM0NTY3ODkwMTIzNDU=']);
        $exitCode = Artisan::call('production:check');
        $this->assertEquals(1, $exitCode);
    }

    private function createTempCsv(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'posyandu_csv_');
        $csvPath = $path.'.csv';
        rename($path, $csvPath);
        file_put_contents($csvPath, $content);
        $this->tempFiles[] = $csvPath;

        return $csvPath;
    }

    /**
     * @param  array<string, ?string>  $vars
     */
    private function setEnvVars(array $vars): void
    {
        foreach ($vars as $key => $value) {
            if ($value === null) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);
            } else {
                putenv("{$key}={$value}");
                $_ENV[$key] = $value;
                $_SERVER[$key] = $value;
            }
        }
    }
}

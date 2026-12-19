<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Imports\ChildrenImport;
use App\Imports\ExaminationsImport;
use App\Imports\FollowUpsImport;
use App\Imports\IbuHamilImport;
use App\Imports\ImmunizationsImport;
use App\Imports\KaderImport;
use App\Imports\ParentsImport;
use App\Imports\PemeriksaanBumilImport;
use App\Imports\SchedulesImport;
use App\Models\Child;
use App\Models\Examination;
use App\Models\FollowUp;
use App\Models\GrowthStandard;
use App\Models\IbuHamil;
use App\Models\Immunization;
use App\Models\ParentModel;
use App\Models\PemeriksaanBumil;
use App\Models\Posyandu;
use App\Models\Schedule;
use App\Models\User;
use Database\Seeders\ProductionDatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ProductionReadinessComprehensiveTest extends TestCase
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
        // Pastikan folder credentials bersih setelah test
        Artisan::call('import:purge-credentials');
        parent::tearDown();
    }

    public function test_all_csv_templates_match_their_import_classes_without_drift(): void
    {
        $map = [
            'kader.csv' => KaderImport::class,
            'parents.csv' => ParentsImport::class,
            'children.csv' => ChildrenImport::class,
            'ibu-hamil.csv' => IbuHamilImport::class,
            'examinations.csv' => ExaminationsImport::class,
            'immunizations.csv' => ImmunizationsImport::class,
            'follow-ups.csv' => FollowUpsImport::class,
            'pemeriksaan-bumil.csv' => PemeriksaanBumilImport::class,
            'schedules.csv' => SchedulesImport::class,
        ];

        foreach ($map as $filename => $importClass) {
            $path = database_path('templates/'.$filename);
            $this->assertFileExists($path, "Template {$filename} wajib ada.");
            $handle = fopen($path, 'rb');
            $header = fgetcsv($handle);
            fclose($handle);

            $this->assertSame(
                $importClass::expectedTemplateColumns(),
                $header,
                "Header template {$filename} tidak sinkron dengan {$importClass}::expectedTemplateColumns()."
            );
        }
    }

    public function test_migration_scripts_contain_no_destructive_commands_static_guard(): void
    {
        $root = dirname(base_path());
        $scripts = [
            $root.DIRECTORY_SEPARATOR.'scripts'.DIRECTORY_SEPARATOR.'migrate-production.sh',
            $root.DIRECTORY_SEPARATOR.'scripts'.DIRECTORY_SEPARATOR.'migrate-production.ps1',
        ];

        $forbidden = [
            'migrate:fresh',
            'migrate:refresh',
            'migrate:reset',
            'db:wipe',
            'DatabaseSeeder',
            'PreviewDatabaseSeeder',
        ];

        foreach ($scripts as $scriptPath) {
            $this->assertFileExists($scriptPath);
            $lines = file($scriptPath, FILE_IGNORE_NEW_LINES) ?: [];
            foreach ($lines as $idx => $line) {
                $trimmed = ltrim($line);
                if (str_starts_with($trimmed, '#') || str_starts_with($trimmed, '<#')) {
                    continue;
                }
                foreach ($forbidden as $token) {
                    // Izinkan ProductionDatabaseSeeder, tolak DatabaseSeeder / PreviewDatabaseSeeder
                    $scrubbed = str_replace('ProductionDatabaseSeeder', '', $line);
                    $this->assertStringNotContainsString(
                        $token,
                        $scrubbed,
                        basename($scriptPath).' baris '.($idx + 1)." tidak boleh mengandung '{$token}'."
                    );
                }
            }
        }
    }

    public function test_migrate_production_ps1_guards_reject_unsafe_inputs_and_accept_valid_check_only(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('Pengujian PowerShell dijalankan pada host Windows.');
        }

        $script = dirname(base_path()).DIRECTORY_SEPARATOR.'scripts'.DIRECTORY_SEPARATOR.'migrate-production.ps1';
        $backupScript = dirname(base_path()).DIRECTORY_SEPARATOR.'scripts'.DIRECTORY_SEPARATOR.'backup-production.ps1';

        $validEnv = [
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
            'ADMIN_NAME' => 'Admin Test',
            'ADMIN_EMAIL' => 'admin@posyandu-resmi.id',
            'ADMIN_PASSWORD' => 'PasswordKuat#2026!',
        ];
        $directConn = 'postgresql://user:pass@ep-direct.ap-southeast-1.aws.neon.tech:5432/posyandu_prod?sslmode=require';

        $cases = [
            'pooler host' => [$validEnv, 'postgresql://user:pass@ep-demo-pooler.ap-southeast-1.aws.neon.tech:5432/posyandu_prod', ['-Yes', '-CheckOnly', '-SkipBackupCheck']],
            'port 6543' => [$validEnv, 'postgresql://user:pass@aws-0-ap-southeast-1.supabase.com:6543/postgres', ['-Yes', '-CheckOnly', '-SkipBackupCheck']],
            'APP_ENV=local' => [array_merge($validEnv, ['APP_ENV' => 'local']), $directConn, ['-Yes', '-CheckOnly', '-SkipBackupCheck']],
            'APP_DEBUG=true' => [array_merge($validEnv, ['APP_DEBUG' => 'true']), $directConn, ['-Yes', '-CheckOnly', '-SkipBackupCheck']],
            'empty ADMIN_EMAIL' => [array_merge($validEnv, ['ADMIN_EMAIL' => '']), $directConn, ['-Yes', '-CheckOnly', '-SkipBackupCheck']],
            'short ADMIN_PASSWORD' => [array_merge($validEnv, ['ADMIN_PASSWORD' => 'Pendek123!']), $directConn, ['-Yes', '-CheckOnly', '-SkipBackupCheck']],
            'password123' => [array_merge($validEnv, ['ADMIN_PASSWORD' => 'password123']), $directConn, ['-Yes', '-CheckOnly', '-SkipBackupCheck']],
        ];

        foreach ($cases as $label => [$env, $conn, $flags]) {
            $proc = new Process(array_merge(
                ['powershell', '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $script, $conn],
                $flags
            ), dirname(base_path()), $env);
            $proc->run();
            $this->assertNotEquals(0, $proc->getExitCode(), "Guard '{$label}' seharusnya menolak eksekusi.");
        }

        // Konfirmasi nama DB salah (stdin != posyandu_prod)
        $wrongConfirm = new Process(
            ['powershell', '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $script, $directConn, '-CheckOnly', '-SkipBackupCheck'],
            dirname(base_path()),
            $validEnv
        );
        $wrongConfirm->setTimeout(20);
        $wrongConfirm->setInput("salah_db\n");
        $wrongConfirm->run();
        $this->assertNotEquals(0, $wrongConfirm->getExitCode(), 'Konfirmasi nama DB yang salah seharusnya ditolak.');

        // Valid -CheckOnly lolos tanpa menyentuh DB
        $okProc = new Process(
            ['powershell', '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $script, $directConn, '-Yes', '-CheckOnly', '-SkipBackupCheck'],
            dirname(base_path()),
            $validEnv
        );
        $okProc->run();
        $this->assertEquals(0, $okProc->getExitCode(), $okProc->getErrorOutput().$okProc->getOutput());

        // Backup script menolak pooler dan menerima direct pada -CheckOnly
        $backupFail = new Process(
            ['powershell', '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $backupScript, 'postgresql://u:p@host-pooler.neon.tech:5432/db', '-CheckOnly'],
            dirname(base_path())
        );
        $backupFail->run();
        $this->assertNotEquals(0, $backupFail->getExitCode());

        $backupOk = new Process(
            ['powershell', '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $backupScript, $directConn, '-CheckOnly'],
            dirname(base_path())
        );
        $backupOk->run();
        $this->assertEquals(0, $backupOk->getExitCode(), $backupOk->getErrorOutput());
    }

    public function test_service_imports_examinations_immunizations_followups_bumil_and_schedules(): void
    {
        $posyandu = Posyandu::create([
            'kode_posyandu' => 'PSY01',
            'nama_posyandu' => 'Posyandu Resmi',
            'alamat' => 'Jl. Resmi No. 1',
            'nama_ketua' => 'Ibu Ketua',
            'status' => 'active',
        ]);

        User::create([
            'name' => 'Admin Resmi',
            'email' => 'admin@posyandu-resmi.id',
            'password' => Hash::make('PasswordKuat#2026!'),
            'role' => Role::ADMIN->value,
        ]);

        $parent = ParentModel::create([
            'nik' => '1801010101900001',
            'nama_lengkap' => 'Ibu Siti',
            'nomor_telepon' => '081234567890',
        ]);

        $child = Child::create([
            'posyandu_id' => $posyandu->id,
            'nik' => '1801010101240001',
            'nama_lengkap' => 'Anak Satu',
            'tempat_lahir' => 'Lampung',
            'tanggal_lahir' => '2024-06-01',
            'jenis_kelamin' => 'L',
            'alamat' => 'Jl. Resmi No. 1',
            'status' => 'active',
        ]);

        IbuHamil::create([
            'parent_id' => $parent->id,
            'posyandu_id' => $posyandu->id,
            'hpht' => now()->subWeeks(20)->format('Y-m-d'),
            'tanggal_perkiraan_lahir' => now()->addWeeks(20)->format('Y-m-d'),
            'status' => 'active',
        ]);

        // 1. Examinations (terima DD/MM/YYYY, tolak tanggal sebelum lahir, tolak masa depan, laporkan skip analisis saat growth_standards kosong)
        $examCsv = $this->createTempFile('csv',
            "child_nik,examination_date,weight,height,length,head_circumference,arm_circumference,notes,status\n".
            "1801010101240001,15/01/2026,11.2,81.5,81.5,46.0,14.2,Rutin,active\n".
            "1801010101240001,2024-01-01,10.0,80.0,80.0,45.0,14.0,Sebelum lahir,active\n".
            "1801010101240001,2099-01-01,10.0,80.0,80.0,45.0,14.0,Masa depan,active\n".
            "1801010101249999,2026-01-15,10.0,80.0,80.0,45.0,14.0,NIK tidak ada,active\n"
        );

        Artisan::call('import:examinations', ['file' => $examCsv, '--posyandu' => 'PSY01']);
        $output = Artisan::output();
        $this->assertEquals(1, Examination::count());
        $this->assertStringContainsString('Analisis gizi dilewati', $output);

        // Isi fixture sintetis growth_standards lalu jalankan dengan --update-existing -> analisis dijalankan (0 dilewati)
        GrowthStandard::create([
            'indicator' => 'weight',
            'gender' => 'L',
            'age_min' => 0,
            'age_max' => 60,
            'reference_type' => 'median',
            'reference_value' => 11.0,
            'source' => 'SYNTHETIC_TEST_FIXTURE',
            'version' => 'test-1.0',
        ]);
        Artisan::call('import:examinations', ['file' => $examCsv, '--posyandu' => 'PSY01', '--update-existing' => true]);
        $this->assertEquals(1, Examination::count());
        $this->assertStringNotContainsString('Analisis gizi dilewati', Artisan::output());

        // 2. Immunizations
        $imunCsv = $this->createTempFile('csv',
            "child_nik,jenis,vaccine_name,batch,vaccination_date,status,notes\n".
            "1801010101240001,VAKSIN,BCG,B-01,15/07/2024,sudah,-\n"
        );
        Artisan::call('import:immunizations', ['file' => $imunCsv, '--posyandu' => 'PSY01']);
        Artisan::call('import:immunizations', ['file' => $imunCsv, '--posyandu' => 'PSY01']); // idempotent
        $this->assertEquals(1, Immunization::count());

        // 3. Follow-ups
        $fuCsv = $this->createTempFile('csv',
            "child_nik,type,status,follow_up_date,notes\n".
            "1801010101240001,Pemantauan BB,completed,20/01/2026,Sudah dipantau\n"
        );
        Artisan::call('import:follow-ups', ['file' => $fuCsv, '--posyandu' => 'PSY01']);
        $this->assertEquals(1, FollowUp::count());

        // 4. Pemeriksaan Bumil
        $bumilCsv = $this->createTempFile('csv',
            "ibu_nik,tanggal_periksa,usia_kehamilan,berat_badan,tinggi_badan,tekanan_darah,lingkar_lengan_atas,tinggi_funds,denyut_jantung_janin,posisi_janin,keluhan,catatan,status\n".
            "1801010101900001,10/02/2026,20,58.5,158.0,120/80,25.0,20.0,145,Normal,-,Baik,normal\n"
        );
        Artisan::call('import:pemeriksaan-bumil', ['file' => $bumilCsv, '--posyandu' => 'PSY01']);
        $this->assertEquals(1, PemeriksaanBumil::count());

        // 5. Schedules
        $schedCsv = $this->createTempFile('csv',
            "title,date,start_time,end_time,location,description,status\n".
            "Posyandu Bulanan,15/03/2026,08:00,11:00,Balai Desa,Penimbangan rutin,scheduled\n"
        );
        Artisan::call('import:schedules', ['file' => $schedCsv, '--posyandu' => 'PSY01']);
        $this->assertEquals(1, Schedule::count());
    }

    public function test_imported_account_requires_password_change_and_reset_link_flow_works(): void
    {
        $posyandu = Posyandu::create([
            'kode_posyandu' => 'PSY01',
            'nama_posyandu' => 'Posyandu Resmi',
            'alamat' => 'Jl. Resmi No. 1',
            'nama_ketua' => 'Ibu Ketua',
            'status' => 'active',
        ]);

        $kaderCsv = $this->createTempFile('csv',
            "nama_kader,nik_kader,no_hp,jabatan,pendidikan,alamat,tanggal_mulai_tugas,status,email\n".
            "Ibu Kader Baru,1801010101850001,081234567891,Kader,SMA,Jl. Resmi 2,2024-01-01,active,kader.baru@posyandu-resmi.id\n"
        );

        // Default: TIDAK menulis file kredensial
        Artisan::call('import:kader', ['file' => $kaderCsv, '--posyandu' => 'PSY01']);
        $credDir = storage_path('app/import-credentials');
        $files = is_dir($credDir) ? array_filter(glob($credDir.DIRECTORY_SEPARATOR.'*') ?: [], 'is_file') : [];
        $this->assertCount(0, $files, 'Default import tidak boleh menulis file kredensial.');

        $user = User::where('email', 'kader.baru@posyandu-resmi.id')->firstOrFail();
        $this->assertTrue($user->must_change_password);

        // Tidak bisa login dengan password tebakan
        $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'password123',
        ])->assertStatus(401);

        // Set password diketahui untuk membuktikan flag must_change_password memblokir login (403)
        $user->update(['password' => Hash::make('TempKnownPass#123')]);
        $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'TempKnownPass#123',
        ])->assertStatus(403)->assertJson(['must_change_password' => true]);

        // Terbitkan reset link via users:issue-reset-links
        $exit = Artisan::call('users:issue-reset-links', [
            '--role' => 'KADER',
            '--posyandu' => 'PSY01',
            '--only-must-change' => true,
        ]);
        $this->assertEquals(0, $exit);
        $this->assertStringContainsString('/reset-password?token=', Artisan::output());

        // Simulasikan token kedaluwarsa gagal
        $expiredToken = Password::broker()->createToken($user);
        DB::table('password_reset_tokens')->where('email', $user->email)->update(['created_at' => now()->subHours(3)]);
        $this->postJson('/api/reset-password', [
            'email' => $user->email,
            'token' => $expiredToken,
            'password' => 'PasswordBaruAman#2026',
            'password_confirmation' => 'PasswordBaruAman#2026',
        ])->assertStatus(400);

        // Token baru berhasil reset dan menghapus flag must_change_password -> login berhasil
        $freshToken = Password::broker()->createToken($user);
        $this->postJson('/api/reset-password', [
            'email' => $user->email,
            'token' => $freshToken,
            'password' => 'PasswordBaruAman#2026',
            'password_confirmation' => 'PasswordBaruAman#2026',
        ])->assertStatus(200);

        $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'PasswordBaruAman#2026',
        ])->assertStatus(200);
    }

    public function test_excel_indonesia_csv_quirks_xlsx_support_and_masked_error_report(): void
    {
        $posyandu = Posyandu::create([
            'kode_posyandu' => 'PSY01',
            'nama_posyandu' => 'Posyandu Resmi',
            'alamat' => 'Jl. Resmi No. 1',
            'nama_ketua' => 'Ibu Ketua',
            'status' => 'active',
        ]);

        // 1. CSV dengan BOM UTF-8, delimiter ';', header beda kapitalisasi, sel '-', dan NIK rusak notasi ilmiah Excel
        $bom = "\xEF\xBB\xBF";
        $csvContent = $bom.
            "NIK;Nama Lengkap;Tempat Lahir;Tanggal Lahir;Jenis Kelamin;Alamat;Nomor Telepon;Pekerjaan;Email\n".
            "1801010101900001;  Siti   Rahma  ;Lampung;05/02/1992;p;Jl. Mawar;+62 812-0000-1111;-;-\n".
            "3.20E+15;Budi Rusak Excel;Lampung;05/02/1990;L;Jl. Mawar;081200002222;-;-\n";
        $csvPath = $this->createTempFile('csv', $csvContent);

        Artisan::call('import:parents', ['file' => $csvPath, '--posyandu' => 'PSY01']);
        $this->assertEquals(1, ParentModel::count());
        $saved = ParentModel::where('nik', '1801010101900001')->firstOrFail();
        $this->assertEquals('Siti Rahma', $saved->nama_lengkap);
        $this->assertEquals('1992-02-05', $saved->tanggal_lahir->format('Y-m-d'));
        $this->assertNull($saved->pekerjaan);

        // Pastikan laporan error menyebut instruksi format Text Excel
        $errorFiles = glob(storage_path('app/import-errors/*_parents.csv')) ?: [];
        $this->assertNotEmpty($errorFiles);
        $latestError = file_get_contents(end($errorFiles));
        $this->assertStringContainsString('Text', (string) $latestError);

        // 2. Dukungan file .xlsx asli
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray([
            ['nik', 'nama_lengkap', 'tempat_lahir', 'tanggal_lahir', 'jenis_kelamin', 'alamat', 'nomor_telepon', 'pekerjaan', 'email'],
            ['1801010101900099', 'Ibu Dari XLSX', 'Lampung', '1991-03-15', 'P', 'Jl. XLSX', '6281300009999', 'Guru', ''],
        ]);
        $xlsxPath = $this->createTempFile('xlsx', '');
        (new Xlsx($spreadsheet))->save($xlsxPath);

        Artisan::call('import:parents', ['file' => $xlsxPath, '--posyandu' => 'PSY01']);
        $this->assertDatabaseHas('parents', ['nik' => '1801010101900099', 'nomor_telepon' => '081300009999']);
    }

    public function test_import_5000_synthetic_children_in_chunks_without_memory_spike(): void
    {
        $posyandu = Posyandu::create([
            'kode_posyandu' => 'PSY01',
            'nama_posyandu' => 'Posyandu Perf',
            'alamat' => 'Jl. Perf 1',
            'nama_ketua' => 'Ibu Perf',
            'status' => 'active',
        ]);

        $lines = ["nik,nama_lengkap,nama_panggilan,tempat_lahir,tanggal_lahir,jenis_kelamin,alamat,nomor_kk,status,parent_nik,relationship,is_primary_contact,examination_date,weight,height,length,head_circumference,arm_circumference"];
        for ($i = 1; $i <= 5000; $i++) {
            $nik = '1801010101'.str_pad((string) $i, 6, '0', STR_PAD_LEFT);
            $lines[] = "{$nik},Anak Sintetis,Anak,Lampung,2024-01-01,L,Jl. Sintetis,1801010101000001,active,,,,,,,,,";
        }
        $csvPath = $this->createTempFile('csv', implode("\n", $lines)."\n");

        $memBefore = memory_get_usage(true);
        $exit = Artisan::call('import:children', [
            'file' => $csvPath,
            '--posyandu' => 'PSY01',
            '--chunk' => 250,
        ]);
        $memAfter = memory_get_usage(true);

        $this->assertEquals(0, $exit);
        $this->assertEquals(5000, Child::count());
        // Pastikan kenaikan memori tetap terkendali (< 128 MB)
        $this->assertLessThan(128 * 1024 * 1024, $memAfter - $memBefore);
    }

    public function test_production_check_json_output_and_credential_file_warning(): void
    {
        $posyanduCsv = $this->createTempFile('csv', "kode,nama,alamat,desa_kelurahan,ketua,no_telepon\nPSY-01,Posyandu Resmi,Jl. Utama 1,Desa Resmi,Ibu Ketua,081234567890\n");
        $growthCsv = $this->createTempFile('csv', "indicator,gender,age_min,age_max,reference_type,reference_value,source,version\nweight,L,0,0,median,3.30,SYNTHETIC_OFFICIAL_TEST,2020.1\n");

        $envVars = [
            'ADMIN_NAME' => 'Admin Resmi',
            'ADMIN_EMAIL' => 'admin@posyandu-resmi.id',
            'ADMIN_PASSWORD' => 'PasswordKuat#2026!',
            'POSYANDU_DATA_PATH' => $posyanduCsv,
            'GROWTH_STANDARDS_PATH' => $growthCsv,
        ];

        foreach ($envVars as $k => $v) {
            putenv("{$k}={$v}");
            $_ENV[$k] = $v;
            $_SERVER[$k] = $v;
        }

        try {
            $this->seed(ProductionDatabaseSeeder::class);
        } finally {
            foreach (array_keys($envVars) as $k) {
                putenv($k);
                unset($_ENV[$k], $_SERVER[$k]);
            }
        }

        // Buat file kredensial sisa untuk memicu status WARN
        $credDir = storage_path('app/import-credentials');
        if (! is_dir($credDir)) {
            mkdir($credDir, 0700, true);
        }
        file_put_contents($credDir.DIRECTORY_SEPARATOR.'credentials-test.csv', "email,role,temporary_password\n");

        config([
            'app.debug' => false,
            'app.key' => 'base64:dGVzdGtleTEyMzQ1Njc4OTAxMjM0NTY3ODkwMTIzNDU=',
            'database.connections.pgsql.host' => 'db.direct.internal',
            'database.connections.pgsql.url' => null,
            'database.connections.pgsql.port' => 5432,
        ]);
        $exit = Artisan::call('production:check', ['--json' => true]);
        $rawJson = trim(Artisan::output());
        $this->assertEquals(0, $exit, $rawJson);

        $decoded = json_decode($rawJson, true);
        $this->assertIsArray($decoded, 'Invalid JSON output: '.$rawJson);
        $this->assertTrue($decoded['passed']);
        $this->assertGreaterThanOrEqual(1, $decoded['summary']['warn']);

        // Purge kredensial -> WARN hilang (0)
        Artisan::call('import:purge-credentials');
        Artisan::call('production:check', ['--json' => true]);
        $rawJsonAfter = trim(Artisan::output());
        $decodedAfter = json_decode($rawJsonAfter, true);
        $this->assertIsArray($decodedAfter, 'Invalid JSON output after purge: '.$rawJsonAfter);
        $this->assertEquals(0, $decodedAfter['summary']['warn']);
    }

    private function createTempFile(string $ext, string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'posyandu_test_');
        $target = $path.'.'.$ext;
        rename($path, $target);
        if ($content !== '') {
            file_put_contents($target, $content);
        }
        $this->tempFiles[] = $target;

        return $target;
    }
}

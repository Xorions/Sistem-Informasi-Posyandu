<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\GrowthStandard;
use App\Models\Posyandu;
use App\Models\User;
use Database\Seeders\GrowthStandardSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class GrowthStandardsBuildAndSeedTest extends TestCase
{
    use RefreshDatabase;

    private string $tempDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'who_synthetic_'.uniqid();
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            foreach (glob($this->tempDir.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->tempDir);
        }
        putenv('GROWTH_STANDARDS_PATH');
        unset($_ENV['GROWTH_STANDARDS_PATH'], $_SERVER['GROWTH_STANDARDS_PATH']);

        parent::tearDown();
    }

    public function test_build_csv_parses_synthetic_who_combined_and_standalone_enforcing_age24_and_acfa_rules(): void
    {
        // Fixture SINTETIS kecil (bukan angka klinis resmi) untuk menguji parser & aturan konversi
        $combinedSynthetic = implode("\n", [
            'indicator,sex_code,sex,age_months,measurement,L,M,S,sd_minus3,sd_minus2,sd_minus1,median,sd_plus1,sd_plus2,sd_plus3,source_file',
            'BB_U,L,boys,0,weight_kg,1,3.0,0.1,2.0,2.5,2.8,3.1,3.5,4.0,4.5,SYNTHETIC_FIXTURE.csv',
            'BB_U,P,girls,0,weight_kg,1,3.0,0.1,2.0,2.5,2.8,3.0,3.5,4.0,4.5,SYNTHETIC_FIXTURE.csv',
            'TB_U,L,boys,23,length_cm_recumbent,1,85.0,0.03,75.0,78.0,81.0,85.1,88.0,91.0,94.0,SYNTHETIC_FIXTURE.csv',
            // Pada umur 24 bulan ada 2 baris: recumbent (harus dilewati) dan standing (harus dipilih)
            'TB_U,L,boys,24,length_cm_recumbent,1,86.7,0.03,76.0,79.0,82.0,86.7,89.0,92.0,95.0,SYNTHETIC_FIXTURE.csv',
            'TB_U,L,boys,24,height_cm_standing,1,86.0,0.03,75.3,78.3,81.3,86.0,88.3,91.3,94.3,SYNTHETIC_FIXTURE.csv',
        ])."\n";
        file_put_contents($this->tempDir.DIRECTORY_SEPARATOR.'growth_standards_who_combined.csv', $combinedSynthetic);

        // Fixture SINTETIS standalone ACFA (umur 0-2 bulan harus diabaikan, mulai >= 3 bulan)
        $acfaSynthetic = implode("\n", [
            'Month,L,M,S,SD3neg,SD2neg,SD1neg,SD0,SD1,SD2,SD3',
            '0,1,10.0,0.1,8.0,8.5,9.0,10.0,11.0,12.0,13.0',
            '2,1,11.0,0.1,9.0,9.5,10.0,11.0,12.0,13.0,14.0',
            '3,1,13.5,0.1,10.5,11.5,12.5,13.5,14.5,15.5,16.5',
        ])."\n";
        file_put_contents($this->tempDir.DIRECTORY_SEPARATOR.'acfa_boys_synthetic.csv', $acfaSynthetic);

        $outputCsv = $this->tempDir.DIRECTORY_SEPARATOR.'growth_standards.out.csv';

        $exit = Artisan::call('growth-standards:build-csv', [
            '--source-dir' => $this->tempDir,
            '--output' => $outputCsv,
            '--doc-version' => '2020.1',
        ]);

        $this->assertEquals(0, $exit, Artisan::output());
        $this->assertFileExists($outputCsv);

        // Jalankan GrowthStandardSeeder mode strict/production menggunakan CSV sintetis hasil build
        putenv("GROWTH_STANDARDS_PATH={$outputCsv}");
        $_ENV['GROWTH_STANDARDS_PATH'] = $outputCsv;
        $_SERVER['GROWTH_STANDARDS_PATH'] = $outputCsv;

        (new GrowthStandardSeeder())->run(requireOfficial: true);

        // Total: 2 BB_U + 2 TB_U (23 recumbent + 24 standing) + 1 ACFA (bulan 3 saja) = 5 baris
        $this->assertEquals(5, GrowthStandard::count());

        // Verifikasi umur 24 bulan memilih standing (86.0), bukan recumbent (86.7)
        $height24 = GrowthStandard::where('indicator', 'height')
            ->where('gender', 'L')
            ->where('age_min', 24)
            ->firstOrFail();
        $this->assertEquals(86.0, (float) $height24->reference_value);

        // Verifikasi arm_circumference tidak pernah mengisi umur 0-2 bulan
        $this->assertEquals(0, GrowthStandard::where('indicator', 'arm_circumference')->where('age_min', '<', 3)->count());
        $this->assertEquals(1, GrowthStandard::where('indicator', 'arm_circumference')->where('age_min', 3)->count());

        // Verifikasi production:check lolos pada DB test
        Posyandu::create([
            'kode_posyandu' => 'PSY01',
            'nama_posyandu' => 'Posyandu Test',
            'alamat' => 'Sabah Balau',
            'nama_ketua' => 'Erpandi',
            'status' => 'active',
        ]);
        User::create([
            'name' => 'Admin Test',
            'email' => 'admin@posyandu-resmi.id',
            'password' => Hash::make('PasswordKuat#2026!'),
            'role' => Role::ADMIN->value,
        ]);
        config([
            'app.debug' => false,
            'app.key' => 'base64:dGVzdGtleTEyMzQ1Njc4OTAxMjM0NTY3ODkwMTIzNDU=',
            'database.connections.pgsql.host' => 'db.direct.internal',
            'database.connections.pgsql.url' => null,
            'database.connections.pgsql.port' => 5432,
        ]);

        $checkExit = Artisan::call('production:check');
        $this->assertEquals(0, $checkExit, Artisan::output());
    }

    public function test_build_csv_rejects_non_numeric_median_and_duplicate_keys(): void
    {
        $badCsv = implode("\n", [
            'indicator,sex_code,sex,age_months,measurement,L,M,S,sd_minus3,sd_minus2,sd_minus1,median,sd_plus1,sd_plus2,sd_plus3,source_file',
            'BB_U,L,boys,0,weight_kg,1,3.0,0.1,2.0,2.5,2.8,BUKAN_ANGKA,3.5,4.0,4.5,SYNTHETIC.csv',
        ])."\n";
        file_put_contents($this->tempDir.DIRECTORY_SEPARATOR.'growth_standards_who_combined.csv', $badCsv);

        $exit = Artisan::call('growth-standards:build-csv', [
            '--source-dir' => $this->tempDir,
            '--output' => $this->tempDir.DIRECTORY_SEPARATOR.'out.csv',
        ]);
        $this->assertEquals(1, $exit);

        // Uji duplikat kunci (BB_U, L, 0 muncul 2 kali)
        $dupCsv = implode("\n", [
            'indicator,sex_code,sex,age_months,measurement,L,M,S,sd_minus3,sd_minus2,sd_minus1,median,sd_plus1,sd_plus2,sd_plus3,source_file',
            'BB_U,L,boys,0,weight_kg,1,3.0,0.1,2.0,2.5,2.8,3.1,3.5,4.0,4.5,SYNTHETIC.csv',
            'BB_U,L,boys,0,weight_kg,1,3.0,0.1,2.0,2.5,2.8,3.2,3.5,4.0,4.5,SYNTHETIC.csv',
        ])."\n";
        file_put_contents($this->tempDir.DIRECTORY_SEPARATOR.'growth_standards_who_combined.csv', $dupCsv);

        $dupExit = Artisan::call('growth-standards:build-csv', [
            '--source-dir' => $this->tempDir,
            '--output' => $this->tempDir.DIRECTORY_SEPARATOR.'out.csv',
        ]);
        $this->assertEquals(1, $dupExit);
    }
}

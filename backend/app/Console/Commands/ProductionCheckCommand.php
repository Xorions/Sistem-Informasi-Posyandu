<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\GrowthStandard;
use App\Models\Posyandu;
use App\Models\User;
use Database\Seeders\GrowthStandardSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;

class ProductionCheckCommand extends Command
{
    protected $signature = 'production:check
                            {--json : Keluarkan hasil dalam format JSON untuk CI/automation}';

    protected $description = 'Verifikasi menyeluruh kesiapan dan keamanan database/konfigurasi sebelum go-live production';

    public function handle(): int
    {
        $checks = [];

        $addCheck = function (string $name, string $status, string $detail) use (&$checks) {
            $checks[] = [
                'check' => $name,
                'status' => $status, // PASS | WARN | FAIL
                'detail' => $detail,
            ];
        };

        // 1. APP_DEBUG mati & APP_KEY terisi
        $debugOff = (bool) config('app.debug', false) === false;
        $keySet = trim((string) config('app.key', '')) !== '';
        $addCheck(
            'Konfigurasi APP_DEBUG & APP_KEY',
            ($debugOff && $keySet) ? 'PASS' : 'FAIL',
            ($debugOff ? 'APP_DEBUG=false' : 'APP_DEBUG=true (TIDAK AMAN)').', '.($keySet ? 'APP_KEY terisi' : 'APP_KEY kosong')
        );

        // 2. Tidak ada migrasi tertunda
        $migrator = app('migrator');
        $ran = $migrator->getRepository()->repositoryExists() ? $migrator->getRepository()->getRan() : [];
        $files = array_keys($migrator->getMigrationFiles(database_path('migrations')));
        $pending = array_values(array_diff($files, $ran));
        $addCheck(
            'Tidak ada migrasi tertunda',
            count($pending) === 0 ? 'PASS' : 'FAIL',
            count($pending) === 0 ? 'Seluruh migrasi sudah dijalankan' : count($pending).' migrasi belum dijalankan'
        );

        // 3. Koneksi bukan pooler (-pooler / .pooler. / port 6543)
        // Laravel memprioritaskan DB_URL jika terisi; hanya cek DB_HOST/DB_PORT bila DB_URL kosong.
        $dbUrl = strtolower(trim((string) config('database.connections.pgsql.url', '')));
        if ($dbUrl !== '') {
            $isPooler = str_contains($dbUrl, '-pooler')
                || str_contains($dbUrl, '.pooler.')
                || str_contains($dbUrl, ':6543/');
        } else {
            $dbHost = strtolower(trim((string) config('database.connections.pgsql.host', '')));
            $dbPort = (string) config('database.connections.pgsql.port', '5432');
            $isPooler = str_contains($dbHost, '-pooler')
                || str_contains($dbHost, '.pooler.')
                || $dbPort === '6543';
        }
        $addCheck(
            'Koneksi database bukan pooler',
            $isPooler ? 'FAIL' : 'PASS',
            $isPooler ? 'Koneksi pooler terdeteksi; gunakan Direct Connection untuk operasi migrasi/check.' : 'Direct connection terdeteksi'
        );

        // 4. Route preview (/api/preview/ip-debug) tidak terdaftar
        $previewRouteRegistered = collect(Route::getRoutes()->getRoutes())
            ->contains(fn ($r) => $r->uri() === 'api/preview/ip-debug');
        $addCheck(
            'Route preview tidak terdaftar',
            $previewRouteRegistered ? 'FAIL' : 'PASS',
            $previewRouteRegistered ? 'Route api/preview/ip-debug masih aktif!' : 'Route preview tidak terdaftar'
        );

        // 5. Bebas akun demo/preview & password123
        $demoUsers = User::query()
            ->where(function ($q) {
                $q->where('email', 'ilike', '%@example.test')
                    ->orWhere('email', 'ilike', '%@posyandu-terpadu.internal');
            })
            ->count();

        $weakPasswordUsers = 0;
        User::query()->select(['id', 'password'])->chunk(200, function ($users) use (&$weakPasswordUsers) {
            foreach ($users as $user) {
                if (Hash::check('password123', (string) $user->password)) {
                    $weakPasswordUsers++;
                }
            }
        });
        $addCheck(
            'Bebas akun demo & password123',
            ($demoUsers === 0 && $weakPasswordUsers === 0) ? 'PASS' : 'FAIL',
            "Akun domain demo/preview: {$demoUsers}, akun ber-password 'password123': {$weakPasswordUsers}"
        );

        // 6. Minimal 1 akun ADMIN
        $adminCount = User::where('role', Role::ADMIN->value)->count();
        $addCheck(
            'Minimal 1 akun ADMIN',
            $adminCount >= 1 ? 'PASS' : 'FAIL',
            "Jumlah akun ADMIN: {$adminCount}"
        );

        // 7. Growth standards terisi dari sumber resmi
        $totalStandards = GrowthStandard::count();
        $nonOfficialStandards = GrowthStandard::query()
            ->where(function ($q) {
                $q->whereNull('source')
                    ->orWhere('source', '')
                    ->orWhere('source', 'ilike', '%'.GrowthStandardSeeder::NON_OFFICIAL_SOURCE_MARKER.'%')
                    ->orWhere('source', 'ilike', '%CONTOH%');
            })
            ->count();
        $addCheck(
            'Standar pertumbuhan resmi',
            ($totalStandards > 0 && $nonOfficialStandards === 0) ? 'PASS' : 'FAIL',
            "Total: {$totalStandards} baris, non-resmi/pendekatan: {$nonOfficialStandards}"
        );

        // 8. Posyandu resmi: kode unik, bebas CONTOH, alamat & nama_ketua terisi
        $totalPosyandu = Posyandu::count();
        $distinctCodes = Posyandu::query()->distinct('kode_posyandu')->count('kode_posyandu');
        $templatePosyandu = Posyandu::query()
            ->where(function ($q) {
                $q->where('kode_posyandu', 'ilike', '%CONTOH%')
                    ->orWhere('nama_posyandu', 'ilike', '%CONTOH%');
            })
            ->count();
        $incompletePosyandu = Posyandu::query()
            ->where(function ($q) {
                $q->whereNull('alamat')->orWhere('alamat', '')
                    ->orWhereNull('nama_ketua')->orWhere('nama_ketua', '');
            })
            ->count();
        $posyanduOk = $totalPosyandu > 0
            && $totalPosyandu === $distinctCodes
            && $templatePosyandu === 0
            && $incompletePosyandu === 0;
        $addCheck(
            'Posyandu resmi, kode unik & profil lengkap',
            $posyanduOk ? 'PASS' : 'FAIL',
            "Total: {$totalPosyandu}, kode unik: {$distinctCodes}, CONTOH: {$templatePosyandu}, alamat/ketua kosong: {$incompletePosyandu}"
        );

        // 9. Tidak ada NIK duplikat pada children, parents, kader
        $dupChildNik = DB::table('children')->whereNotNull('nik')->select('nik')->groupBy('nik')->havingRaw('COUNT(*) > 1')->count();
        $dupParentNik = DB::table('parents')->whereNotNull('nik')->select('nik')->groupBy('nik')->havingRaw('COUNT(*) > 1')->count();
        $dupKaderNik = DB::table('kader')->whereNotNull('nik_kader')->select('nik_kader')->groupBy('nik_kader')->havingRaw('COUNT(*) > 1')->count();
        $totalDupNik = $dupChildNik + $dupParentNik + $dupKaderNik;
        $addCheck(
            'Tidak ada NIK duplikat',
            $totalDupNik === 0 ? 'PASS' : 'FAIL',
            "Duplikat NIK — children: {$dupChildNik}, parents: {$dupParentNik}, kader: {$dupKaderNik}"
        );

        // 10. Tidak ada baris yatim (FK orphan) pada pivot & tabel layanan
        $orphanCount = $this->countOrphanRows();
        $addCheck(
            'Tidak ada baris yatim (FK orphan)',
            $orphanCount === 0 ? 'PASS' : 'FAIL',
            $orphanCount === 0 ? 'Seluruh relasi pivot & layanan konsisten' : "Ditemukan {$orphanCount} baris yatim (orphan FK)"
        );

        // 11. Peringatan file kredensial impor tersisa di storage/app/import-credentials/
        $credDir = storage_path('app/import-credentials');
        $remainingCredFiles = is_dir($credDir) ? count(array_filter(glob($credDir.DIRECTORY_SEPARATOR.'*') ?: [], 'is_file')) : 0;
        $addCheck(
            'Kebersihan file kredensial impor',
            $remainingCredFiles === 0 ? 'PASS' : 'WARN',
            $remainingCredFiles === 0
                ? 'Tidak ada file kredensial sementara yang tersisa'
                : "Ditemukan {$remainingCredFiles} file di storage/app/import-credentials/. Jalankan 'php artisan import:purge-credentials'."
        );

        $passCount = count(array_filter($checks, fn ($c) => $c['status'] === 'PASS'));
        $warnCount = count(array_filter($checks, fn ($c) => $c['status'] === 'WARN'));
        $failCount = count(array_filter($checks, fn ($c) => $c['status'] === 'FAIL'));
        $passed = $failCount === 0;

        if ((bool) $this->option('json')) {
            $this->line(json_encode([
                'passed' => $passed,
                'summary' => [
                    'pass' => $passCount,
                    'warn' => $warnCount,
                    'fail' => $failCount,
                ],
                'checks' => $checks,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $passed ? self::SUCCESS : self::FAILURE;
        }

        $this->table(
            ['Pemeriksaan', 'Status', 'Detail'],
            array_map(fn ($c) => [$c['check'], $c['status'], $c['detail']], $checks)
        );

        if (! $passed) {
            $this->error("Production check GAGAL ({$failCount} FAIL, {$warnCount} WARN). Perbaiki item FAIL sebelum go-live.");

            return self::FAILURE;
        }

        if ($warnCount > 0) {
            $this->warn("Production check LOLOS dengan {$warnCount} peringatan (WARN).");
        } else {
            $this->info('Production check LOLOS. Sistem siap digunakan untuk operasional resmi.');
        }

        return self::SUCCESS;
    }

    private function countOrphanRows(): int
    {
        $orphans = 0;
        $orphans += DB::table('user_posyandu')->whereNotIn('user_id', DB::table('users')->select('id'))->count();
        $orphans += DB::table('user_posyandu')->whereNotIn('posyandu_id', DB::table('posyandu')->select('id'))->count();
        $orphans += DB::table('child_parent')->whereNotIn('child_id', DB::table('children')->select('id'))->count();
        $orphans += DB::table('child_parent')->whereNotIn('parent_id', DB::table('parents')->select('id'))->count();
        $orphans += DB::table('examinations')->whereNotIn('child_id', DB::table('children')->select('id'))->count();
        $orphans += DB::table('growth_records')->whereNotIn('examination_id', DB::table('examinations')->select('id'))->count();
        $orphans += DB::table('immunizations')->whereNotIn('child_id', DB::table('children')->select('id'))->count();
        $orphans += DB::table('follow_ups')->whereNotIn('child_id', DB::table('children')->select('id'))->count();
        $orphans += DB::table('ibu_hamil')->whereNotIn('parent_id', DB::table('parents')->select('id'))->count();
        $orphans += DB::table('pemeriksaan_bumil')->whereNotIn('ibu_hamil_id', DB::table('ibu_hamil')->select('id'))->count();
        $orphans += DB::table('schedules')->whereNotIn('posyandu_id', DB::table('posyandu')->select('id'))->count();

        return $orphans;
    }
}

<?php

namespace App\Console\Commands;

use App\Imports\BaseEntityImport;
use App\Models\Posyandu;
use App\Support\ImportHelper;
use Illuminate\Console\Command;
use Maatwebsite\Excel\Facades\Excel;

abstract class BaseImportCommand extends Command
{
    abstract protected function createImporter(
        Posyandu $posyandu,
        bool $dryRun,
        bool $updateExisting,
        int $chunkSize,
        string $csvDelimiter,
        bool $writeCredentials
    ): BaseEntityImport;

    public function handle(): int
    {
        $file = (string) $this->argument('file');
        $posyanduCode = strtoupper(trim((string) $this->option('posyandu')));
        $dryRun = (bool) $this->option('dry-run');
        $updateExisting = (bool) $this->option('update-existing');
        $chunkSize = max(1, (int) $this->option('chunk'));
        $writeCredentials = $this->hasOption('write-credentials') && (bool) $this->option('write-credentials');

        if (! is_file($file) || ! is_readable($file)) {
            $this->error("File impor tidak ditemukan atau tidak dapat dibaca: {$file}");

            return self::FAILURE;
        }

        if ($posyanduCode === '') {
            $this->error('Opsi --posyandu=KODE wajib diisi (contoh: --posyandu=PSY001).');

            return self::FAILURE;
        }

        $posyandu = Posyandu::whereRaw('UPPER(kode_posyandu) = ?', [$posyanduCode])->first();
        if (! $posyandu) {
            $this->error("Posyandu dengan kode '{$posyanduCode}' tidak ditemukan. Pastikan ProductionDatabaseSeeder sudah dijalankan.");

            return self::FAILURE;
        }

        $delimiter = ImportHelper::detectCsvDelimiter($file);
        $importer = $this->createImporter($posyandu, $dryRun, $updateExisting, $chunkSize, $delimiter, $writeCredentials);
        $timestamp = now()->format('Ymd_His');

        $modeLabel = $dryRun ? 'DRY-RUN (tanpa menulis ke DB)' : 'IMPORT';
        $this->info("[{$modeLabel}] Memproses {$importer->entityName()} untuk Posyandu {$posyandu->kode_posyandu} ({$posyandu->nama_posyandu})...");

        Excel::import($importer, $file);

        $errorReportPath = $importer->writeErrorReport($timestamp);
        $credentialsPath = $dryRun ? null : $importer->writeCredentialsReport($timestamp);

        $importer->recordAuditLog($file, $errorReportPath);

        $rows = [
            ['Mode', $modeLabel],
            ['Entitas', $importer->entityName()],
            ['Posyandu', $posyandu->kode_posyandu],
            ['Total baris diproses', $importer->processedCount],
            [$dryRun ? 'Valid (simulasi)' : 'Berhasil ditambahkan', $importer->insertedCount],
            ['Diperbarui (--update-existing)', $importer->updatedCount],
            ['Dilewati (duplikat)', $importer->skippedCount],
            ['Gagal validasi', $importer->failedCount],
        ];

        if ($importer->skippedAnalysisCount > 0) {
            $rows[] = ['Analisis gizi dilewati (growth_standards kosong)', $importer->skippedAnalysisCount];
        }

        $this->newLine();
        $this->table(['Metrik', 'Jumlah'], $rows);

        if ($errorReportPath !== null) {
            $this->warn("Terdapat {$importer->failedCount} baris tidak valid. Laporan error ditulis ke: {$errorReportPath}");
        }

        if (! $dryRun && $importer->createdAccountCount() > 0) {
            if ($credentialsPath !== null) {
                $this->warn("Opsi --write-credentials aktif. File izin 0600 ditulis ke: {$credentialsPath}. Segera hapus dengan 'php artisan import:purge-credentials'.");
            } else {
                $this->info("Sebanyak {$importer->createdAccountCount()} akun baru dibuat dengan must_change_password=true. Jalankan 'php artisan users:issue-reset-links' untuk menerbitkan tautan aktivasi.");
            }
        }

        return self::SUCCESS;
    }
}

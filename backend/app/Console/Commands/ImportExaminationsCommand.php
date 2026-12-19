<?php

namespace App\Console\Commands;

use App\Imports\BaseEntityImport;
use App\Imports\ExaminationsImport;
use App\Models\Posyandu;

class ImportExaminationsCommand extends BaseImportCommand
{
    protected $signature = 'import:examinations
                            {file : Path file CSV/XLSX data pemeriksaan anak}
                            {--posyandu= : Kode posyandu target (wajib)}
                            {--dry-run : Validasi saja tanpa menulis ke database}
                            {--chunk=500 : Jumlah baris per chunk transaksi}
                            {--update-existing : Perbarui data pemeriksaan pada tanggal yang sama}';

    protected $description = 'Impor data layanan pemeriksaan & pertumbuhan anak dari file CSV/Excel';

    protected function createImporter(
        Posyandu $posyandu,
        bool $dryRun,
        bool $updateExisting,
        int $chunkSize,
        string $csvDelimiter,
        bool $writeCredentials
    ): BaseEntityImport {
        return new ExaminationsImport($posyandu, $dryRun, $updateExisting, $chunkSize, $csvDelimiter, false);
    }
}

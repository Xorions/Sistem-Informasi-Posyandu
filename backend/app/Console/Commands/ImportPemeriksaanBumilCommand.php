<?php

namespace App\Console\Commands;

use App\Imports\BaseEntityImport;
use App\Imports\PemeriksaanBumilImport;
use App\Models\Posyandu;

class ImportPemeriksaanBumilCommand extends BaseImportCommand
{
    protected $signature = 'import:pemeriksaan-bumil
                            {file : Path file CSV/XLSX data pemeriksaan ibu hamil}
                            {--posyandu= : Kode posyandu target (wajib)}
                            {--dry-run : Validasi saja tanpa menulis ke database}
                            {--chunk=500 : Jumlah baris per chunk transaksi}
                            {--update-existing : Perbarui data pemeriksaan ibu hamil pada tanggal yang sama}';

    protected $description = 'Impor data layanan pemeriksaan ibu hamil (KIA) dari file CSV/Excel';

    protected function createImporter(
        Posyandu $posyandu,
        bool $dryRun,
        bool $updateExisting,
        int $chunkSize,
        string $csvDelimiter,
        bool $writeCredentials
    ): BaseEntityImport {
        return new PemeriksaanBumilImport($posyandu, $dryRun, $updateExisting, $chunkSize, $csvDelimiter, false);
    }
}

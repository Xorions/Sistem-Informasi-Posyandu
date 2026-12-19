<?php

namespace App\Console\Commands;

use App\Imports\BaseEntityImport;
use App\Imports\IbuHamilImport;
use App\Models\Posyandu;

class ImportIbuHamilCommand extends BaseImportCommand
{
    protected $signature = 'import:ibu-hamil
                            {file : Path file CSV/XLSX data ibu hamil}
                            {--posyandu= : Kode posyandu target (wajib)}
                            {--dry-run : Validasi saja tanpa menulis ke database}
                            {--chunk=500 : Jumlah baris per chunk transaksi}
                            {--update-existing : Perbarui data ibu hamil yang sudah terdaftar}';

    protected $description = 'Impor data riil ibu hamil (KIA) dari file CSV/Excel';

    protected function createImporter(
        Posyandu $posyandu,
        bool $dryRun,
        bool $updateExisting,
        int $chunkSize,
        string $csvDelimiter,
        bool $writeCredentials
    ): BaseEntityImport {
        return new IbuHamilImport($posyandu, $dryRun, $updateExisting, $chunkSize, $csvDelimiter, false);
    }
}

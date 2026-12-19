<?php

namespace App\Console\Commands;

use App\Imports\BaseEntityImport;
use App\Imports\ParentsImport;
use App\Models\Posyandu;

class ImportParentsCommand extends BaseImportCommand
{
    protected $signature = 'import:parents
                            {file : Path file CSV/XLSX data orang tua}
                            {--posyandu= : Kode posyandu target (wajib)}
                            {--dry-run : Validasi saja tanpa menulis ke database}
                            {--chunk=500 : Jumlah baris per chunk transaksi}
                            {--update-existing : Perbarui data orang tua yang NIK-nya sudah terdaftar}
                            {--write-credentials : Opt-in menulis password sementara ke file 0600 (default mati)}';

    protected $description = 'Impor data riil orang tua/wali dari file CSV/Excel';

    protected function createImporter(
        Posyandu $posyandu,
        bool $dryRun,
        bool $updateExisting,
        int $chunkSize,
        string $csvDelimiter,
        bool $writeCredentials
    ): BaseEntityImport {
        return new ParentsImport($posyandu, $dryRun, $updateExisting, $chunkSize, $csvDelimiter, $writeCredentials);
    }
}

<?php

namespace App\Console\Commands;

use App\Imports\BaseEntityImport;
use App\Imports\ImmunizationsImport;
use App\Models\Posyandu;

class ImportImmunizationsCommand extends BaseImportCommand
{
    protected $signature = 'import:immunizations
                            {file : Path file CSV/XLSX data imunisasi/vitamin anak}
                            {--posyandu= : Kode posyandu target (wajib)}
                            {--dry-run : Validasi saja tanpa menulis ke database}
                            {--chunk=500 : Jumlah baris per chunk transaksi}
                            {--update-existing : Perbarui data imunisasi yang sudah tercatat}';

    protected $description = 'Impor data layanan imunisasi & vitamin anak dari file CSV/Excel';

    protected function createImporter(
        Posyandu $posyandu,
        bool $dryRun,
        bool $updateExisting,
        int $chunkSize,
        string $csvDelimiter,
        bool $writeCredentials
    ): BaseEntityImport {
        return new ImmunizationsImport($posyandu, $dryRun, $updateExisting, $chunkSize, $csvDelimiter, false);
    }
}

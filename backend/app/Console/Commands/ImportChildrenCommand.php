<?php

namespace App\Console\Commands;

use App\Imports\BaseEntityImport;
use App\Imports\ChildrenImport;
use App\Models\Posyandu;

class ImportChildrenCommand extends BaseImportCommand
{
    protected $signature = 'import:children
                            {file : Path file CSV/XLSX data anak}
                            {--posyandu= : Kode posyandu target (wajib)}
                            {--dry-run : Validasi saja tanpa menulis ke database}
                            {--chunk=500 : Jumlah baris per chunk transaksi}
                            {--update-existing : Perbarui data anak yang NIK-nya sudah terdaftar}';

    protected $description = 'Impor data riil anak (+ relasi orang tua & pemeriksaan awal opsional) dari file CSV/Excel';

    protected function createImporter(
        Posyandu $posyandu,
        bool $dryRun,
        bool $updateExisting,
        int $chunkSize,
        string $csvDelimiter,
        bool $writeCredentials
    ): BaseEntityImport {
        return new ChildrenImport($posyandu, $dryRun, $updateExisting, $chunkSize, $csvDelimiter, false);
    }
}

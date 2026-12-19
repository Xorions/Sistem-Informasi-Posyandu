<?php

namespace App\Console\Commands;

use App\Imports\BaseEntityImport;
use App\Imports\FollowUpsImport;
use App\Models\Posyandu;

class ImportFollowUpsCommand extends BaseImportCommand
{
    protected $signature = 'import:follow-ups
                            {file : Path file CSV/XLSX data tindak lanjut anak}
                            {--posyandu= : Kode posyandu target (wajib)}
                            {--dry-run : Validasi saja tanpa menulis ke database}
                            {--chunk=500 : Jumlah baris per chunk transaksi}
                            {--update-existing : Perbarui data tindak lanjut yang sudah tercatat}';

    protected $description = 'Impor data layanan tindak lanjut anak dari file CSV/Excel';

    protected function createImporter(
        Posyandu $posyandu,
        bool $dryRun,
        bool $updateExisting,
        int $chunkSize,
        string $csvDelimiter,
        bool $writeCredentials
    ): BaseEntityImport {
        return new FollowUpsImport($posyandu, $dryRun, $updateExisting, $chunkSize, $csvDelimiter, false);
    }
}

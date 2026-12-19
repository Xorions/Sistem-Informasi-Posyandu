<?php

namespace App\Console\Commands;

use App\Imports\BaseEntityImport;
use App\Imports\SchedulesImport;
use App\Models\Posyandu;

class ImportSchedulesCommand extends BaseImportCommand
{
    protected $signature = 'import:schedules
                            {file : Path file CSV/XLSX data jadwal posyandu}
                            {--posyandu= : Kode posyandu target (wajib)}
                            {--dry-run : Validasi saja tanpa menulis ke database}
                            {--chunk=500 : Jumlah baris per chunk transaksi}
                            {--update-existing : Perbarui jadwal dengan judul & tanggal yang sama}';

    protected $description = 'Impor data jadwal kegiatan Posyandu dari file CSV/Excel';

    protected function createImporter(
        Posyandu $posyandu,
        bool $dryRun,
        bool $updateExisting,
        int $chunkSize,
        string $csvDelimiter,
        bool $writeCredentials
    ): BaseEntityImport {
        return new SchedulesImport($posyandu, $dryRun, $updateExisting, $chunkSize, $csvDelimiter, false);
    }
}

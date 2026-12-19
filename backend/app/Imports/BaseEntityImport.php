<?php

namespace App\Imports;

use App\Models\Posyandu;
use App\Services\AuditLogService;
use App\Support\ImportHelper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Maatwebsite\Excel\Concerns\ToArray;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\Concerns\WithCustomCsvSettings;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

/**
 * Kelas dasar untuk impor data riil (CSV/Excel) menggunakan maatwebsite/excel.
 *
 * Fitur ketahanan dunia nyata (Excel Indonesia):
 * - BOM UTF-8, delimiter titik koma (;) atau koma (,) otomatis terdeteksi.
 * - Normalisasi header (kapitalisasi/spasi), sel kosong "-", tanggal YYYY-MM-DD & DD/MM/YYYY.
 * - Deteksi NIK/KK rusak notasi ilmiah Excel (3.20E+15) atau kehilangan nol di depan.
 * - Chunk reading (default 500 baris), satu transaksi DB per chunk.
 * - Mode --dry-run memvalidasi penuh tanpa menulis ke database.
 * - Baris tidak valid dicatat ke storage/app/import-errors/{timestamp}.csv dengan NIK disensor (4 digit terakhir).
 * - Penulisan kredensial ke file bersifat opt-in (--write-credentials) dengan izin 0600.
 */
abstract class BaseEntityImport implements ToArray, WithChunkReading, WithCustomCsvSettings, WithHeadingRow
{
    public int $insertedCount = 0;

    public int $updatedCount = 0;

    public int $skippedCount = 0;

    public int $failedCount = 0;

    public int $processedCount = 0;

    public int $skippedAnalysisCount = 0;

    /** @var array<int, array{row: int, column: string, reason: string}> */
    public array $errors = [];

    /** @var array<int, array{email: string, role: string, password: string}> */
    protected array $generatedCredentials = [];

    private int $currentRowNumber = 1; // Baris 1 adalah header

    public function __construct(
        protected readonly Posyandu $posyandu,
        protected readonly bool $dryRun = false,
        protected readonly bool $updateExisting = false,
        protected readonly int $chunkSize = 500,
        protected readonly string $csvDelimiter = ',',
        protected readonly bool $writeCredentials = false,
    ) {}

    abstract public function entityName(): string;

    /**
     * Daftar kolom header yang didukung oleh template CSV entitas ini.
     *
     * @return array<int, string>
     */
    abstract public static function expectedTemplateColumns(): array;

    /**
     * Siapkan/normalisasi data baris sebelum validasi.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    abstract protected function prepareRow(array $row): array;

    /**
     * Aturan validasi baris (mengacu pada FormRequest sistem).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    abstract protected function rules(array $data): array;

    /**
     * Pesan error validasi.
     *
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [];
    }

    /**
     * Kolom-kolom NIK/KK yang wajib diperiksa terhadap kerusakan format Excel.
     *
     * @return array<int, string>
     */
    protected function idColumnsToCheck(): array
    {
        return [];
    }

    /**
     * Validasi domain tambahan (mis. keberadaan parent_nik/child_nik) di luar rules standar.
     *
     * @param  array<string, mixed>  $data
     * @return array<int, array{column: string, reason: string}>
     */
    protected function validateDomain(array $data): array
    {
        return [];
    }

    /**
     * Simpan satu baris yang sudah tervalidasi.
     * Kembalikan salah satu: 'inserted' | 'updated' | 'skipped'.
     *
     * @param  array<string, mixed>  $data
     */
    abstract protected function persistRow(array $data): string;

    public function chunkSize(): int
    {
        return max(1, $this->chunkSize);
    }

    public function getCsvSettings(): array
    {
        return [
            'delimiter' => $this->csvDelimiter,
            'input_encoding' => 'UTF-8',
        ];
    }

    /**
     * Dipanggil per chunk oleh maatwebsite/excel.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    public function array(array $rows): void
    {
        $validRows = [];

        foreach ($rows as $rawRow) {
            $this->currentRowNumber++;

            $normalizedRow = $this->normalizeRowKeys($rawRow);

            // Lewati baris benar-benar kosong
            if ($this->isEmptyRow($normalizedRow)) {
                continue;
            }

            $this->processedCount++;
            $prepared = $this->prepareRow($normalizedRow);

            $rowErrors = [];

            // 1. Cek kerusakan format NIK/KK dari Excel terlebih dahulu (pesan spesifik)
            foreach ($this->idColumnsToCheck() as $idCol) {
                $rawId = $prepared[$idCol] ?? null;
                $corruptReason = ImportHelper::detectCorruptedExcelId($rawId !== null ? (string) $rawId : null);
                if ($corruptReason !== null) {
                    $rowErrors[] = [
                        'column' => $idCol,
                        'reason' => $corruptReason,
                    ];
                }
            }

            // 2. Validasi standar berbasis FormRequest
            if (count($rowErrors) === 0) {
                $validator = Validator::make($prepared, $this->rules($prepared), $this->messages());
                if ($validator->fails()) {
                    foreach ($validator->errors()->messages() as $column => $msgs) {
                        foreach ($msgs as $msg) {
                            $rowErrors[] = [
                                'column' => (string) $column,
                                'reason' => $this->sanitizeErrorMessage((string) $msg),
                            ];
                        }
                    }
                }
            }

            // 3. Validasi domain (FK lookup, tanggal vs tanggal lahir, dll.)
            if (count($rowErrors) === 0) {
                $domainErrors = $this->validateDomain($prepared);
                foreach ($domainErrors as $err) {
                    $rowErrors[] = [
                        'column' => (string) $err['column'],
                        'reason' => $this->sanitizeErrorMessage((string) $err['reason']),
                    ];
                }
            }

            if (count($rowErrors) > 0) {
                $this->failedCount++;
                foreach ($rowErrors as $err) {
                    $this->errors[] = [
                        'row' => $this->currentRowNumber,
                        'column' => $err['column'],
                        'reason' => $err['reason'],
                    ];
                }

                continue;
            }

            $validRows[] = [
                'row_number' => $this->currentRowNumber,
                'data' => $prepared,
            ];
        }

        if ($this->dryRun || count($validRows) === 0) {
            if ($this->dryRun) {
                $this->insertedCount += count($validRows);
            }

            return;
        }

        // Satu transaksi DB per chunk
        DB::transaction(function () use ($validRows) {
            $this->persistChunk($validRows);
        });
    }

    /**
     * Simpan satu chunk baris valid di dalam satu transaksi DB.
     * Subclass dapat meng-override untuk bulk insert bila perlu performa tinggi.
     *
     * @param  array<int, array{row_number: int, data: array<string, mixed>}>  $validRows
     */
    protected function persistChunk(array $validRows): void
    {
        foreach ($validRows as $item) {
            $result = $this->persistRow($item['data']);
            match ($result) {
                'inserted' => $this->insertedCount++,
                'updated' => $this->updatedCount++,
                'skipped' => $this->skippedCount++,
                default => null,
            };
        }
    }

    /**
     * Tulis laporan error ke storage/app/import-errors/{timestamp}.csv jika ada error.
     */
    public function writeErrorReport(string $timestamp): ?string
    {
        if (count($this->errors) === 0) {
            return null;
        }

        $dir = storage_path('app/import-errors');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $path = $dir.DIRECTORY_SEPARATOR.$timestamp.'_'.$this->entityName().'.csv';
        $handle = fopen($path, 'wb');
        if ($handle === false) {
            return null;
        }

        try {
            fputcsv($handle, ['row_number', 'column', 'reason']);
            foreach ($this->errors as $err) {
                fputcsv($handle, [
                    $err['row'],
                    $err['column'],
                    ImportHelper::maskSensitiveIds($err['reason']),
                ]);
            }
        } finally {
            fclose($handle);
        }

        return $path;
    }

    /**
     * Tulis kredensial sementara HANYA jika --write-credentials diaktifkan secara eksplisit.
     * File dibuat dengan izin 0600 dan harus segera dihapus dengan `php artisan import:purge-credentials`.
     */
    public function writeCredentialsReport(string $timestamp): ?string
    {
        if (! $this->writeCredentials || count($this->generatedCredentials) === 0) {
            return null;
        }

        $dir = storage_path('app/import-credentials');
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }

        $path = $dir.DIRECTORY_SEPARATOR.'credentials-'.$this->entityName().'-'.$timestamp.'.csv';
        $handle = fopen($path, 'wb');
        if ($handle === false) {
            return null;
        }

        try {
            fputcsv($handle, ['email', 'role', 'temporary_password', 'catatan']);
            foreach ($this->generatedCredentials as $cred) {
                fputcsv($handle, [
                    $cred['email'],
                    $cred['role'],
                    $cred['password'],
                    'Akun memiliki flag must_change_password=true. Distribusikan via reset password lalu jalankan php artisan import:purge-credentials.',
                ]);
            }
        } finally {
            fclose($handle);
        }

        @chmod($path, 0600);

        return $path;
    }

    public function createdAccountCount(): int
    {
        return count($this->generatedCredentials);
    }

    /**
     * Catat ringkasan impor ke audit_logs tanpa data sensitif (NIK/KK/password).
     */
    public function recordAuditLog(string $sourceFile, ?string $errorReportPath): void
    {
        if ($this->dryRun) {
            return;
        }

        AuditLogService::log('import', $this->entityName(), null, null, [
            'actor' => auth()->user()?->email ?? 'cli:'.get_current_user(),
            'entity' => $this->entityName(),
            'posyandu_kode' => $this->posyandu->kode_posyandu,
            'source_file' => basename($sourceFile),
            'processed' => $this->processedCount,
            'inserted' => $this->insertedCount,
            'updated' => $this->updatedCount,
            'skipped' => $this->skippedCount,
            'failed' => $this->failedCount,
            'skipped_analysis' => $this->skippedAnalysisCount,
            'error_report' => $errorReportPath ? basename($errorReportPath) : null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    protected function normalizeRowKeys(array $row): array
    {
        $normalized = [];
        foreach ($row as $key => $value) {
            $cleanKey = preg_replace('/^\xEF\xBB\xBF/', '', (string) $key);
            $cleanKey = strtolower(trim((string) $cleanKey));
            $cleanKey = (string) preg_replace('/[\s\-]+/', '_', $cleanKey);
            $normalized[$cleanKey] = $value;
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    protected function isEmptyRow(array $row): bool
    {
        foreach ($row as $value) {
            if (ImportHelper::cleanString($value) !== null) {
                return false;
            }
        }

        return true;
    }

    protected function cleanString(mixed $value): ?string
    {
        return ImportHelper::cleanString($value);
    }

    protected function normalizeDate(mixed $value): ?string
    {
        return ImportHelper::normalizeDate($value);
    }

    protected function cleanNumeric(mixed $value): ?string
    {
        $cleaned = ImportHelper::cleanString($value);
        if ($cleaned === null) {
            return null;
        }

        return str_replace(',', '.', $cleaned);
    }

    /**
     * Pastikan nilai NIK/KK 15-16 digit disensor (hanya 4 digit terakhir) di pesan error.
     */
    protected function sanitizeErrorMessage(string $message): string
    {
        return ImportHelper::maskSensitiveIds($message);
    }
}

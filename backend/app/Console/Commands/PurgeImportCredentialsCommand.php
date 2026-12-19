<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class PurgeImportCredentialsCommand extends Command
{
    protected $signature = 'import:purge-credentials';

    protected $description = 'Hapus aman seluruh file kredensial sementara di storage/app/import-credentials/';

    public function handle(): int
    {
        $dir = storage_path('app/import-credentials');
        if (! is_dir($dir)) {
            $this->info('Tidak ada direktori import-credentials yang perlu dibersihkan.');

            return self::SUCCESS;
        }

        $files = glob($dir.DIRECTORY_SEPARATOR.'*') ?: [];
        $deleted = 0;

        foreach ($files as $file) {
            if (! is_file($file)) {
                continue;
            }
            // Timpa isi file dengan byte nol sebelum unlink
            $size = filesize($file);
            if ($size !== false && $size > 0) {
                $handle = @fopen($file, 'r+b');
                if ($handle !== false) {
                    fwrite($handle, str_repeat("\0", $size));
                    fflush($handle);
                    fclose($handle);
                }
            }
            if (@unlink($file)) {
                $deleted++;
            }
        }

        $this->info("Berhasil menghapus aman {$deleted} file kredensial impor.");

        return self::SUCCESS;
    }
}

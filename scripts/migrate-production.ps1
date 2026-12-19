<#
.SYNOPSIS
    Script Migrasi Aman PRODUCTION Environment - Posyandu Terpadu (Windows PowerShell)

.DESCRIPTION
    Menjalankan migrasi skema (php artisan migrate --force) dan seeding master
    (ProductionDatabaseSeeder) dengan validasi ketat terhadap pooler, APP_ENV,
    APP_DEBUG, dan kredensial ADMIN_*.
    Gunakan -CheckOnly untuk menguji semua guard tanpa menjalankan migrate/seed.
#>

param(
    [Parameter(Position = 0)]
    [string]$ConnectionString = "",

    [switch]$Yes,
    [switch]$CheckOnly,
    [switch]$SkipBackupCheck
)

$ErrorActionPreference = "Stop"

$ScriptDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$RootDir = Split-Path -Parent $ScriptDir
$BackendDir = Join-Path $RootDir "backend"
$BackupDir = Join-Path $RootDir "backups"

Write-Host "==> [PRODUCTION MIGRATE] Memulai validasi prasyarat migrasi production..." -ForegroundColor Cyan

# 1. Validasi APP_ENV dan APP_DEBUG
$AppEnvVal = if ($env:APP_ENV) { $env:APP_ENV.Trim() } else { "" }
$AppDebugVal = if ($env:APP_DEBUG) { $env:APP_DEBUG.Trim().ToLower() } else { "false" }

if ($AppEnvVal -ne "production") {
    Write-Error "FATAL ERROR: APP_ENV wajib diset ke 'production' (saat ini: '$AppEnvVal')."
    exit 1
}

if ($AppDebugVal -eq "true" -or $AppDebugVal -eq "1") {
    Write-Error "FATAL ERROR: APP_DEBUG wajib 'false' pada lingkungan production!"
    exit 1
}

# 2. Validasi variabel ADMIN_*
if ([string]::IsNullOrWhiteSpace($env:ADMIN_NAME) -or
    [string]::IsNullOrWhiteSpace($env:ADMIN_EMAIL) -or
    [string]::IsNullOrWhiteSpace($env:ADMIN_PASSWORD)) {
    Write-Error "FATAL ERROR: Variabel ADMIN_NAME, ADMIN_EMAIL, dan ADMIN_PASSWORD wajib di-set sebelum migrasi production!"
    exit 1
}

if ($env:ADMIN_PASSWORD.Length -lt 12 -or $env:ADMIN_PASSWORD.Trim().ToLower() -eq "password123") {
    Write-Error "FATAL ERROR: ADMIN_PASSWORD tidak memenuhi syarat keamanan (min 12 karakter, bukan password123)."
    exit 1
}

# 3. Resolve koneksi database
$RemoteConn = $ConnectionString
if ([string]::IsNullOrWhiteSpace($RemoteConn)) {
    if (-not [string]::IsNullOrWhiteSpace($env:DB_URL)) {
        $RemoteConn = $env:DB_URL
    } elseif (-not [string]::IsNullOrWhiteSpace($env:DATABASE_URL)) {
        $RemoteConn = $env:DATABASE_URL
    }
}

$TargetHost = if ($env:DB_HOST) { $env:DB_HOST } else { "" }
$TargetPort = if ($env:DB_PORT) { $env:DB_PORT } else { "5432" }
$TargetDb = if ($env:DB_DATABASE) { $env:DB_DATABASE } else { "" }

if (-not [string]::IsNullOrWhiteSpace($RemoteConn)) {
    try {
        $Uri = [System.Uri]$RemoteConn
        $TargetHost = $Uri.Host
        if ($Uri.Port -gt 0) {
            $TargetPort = [string]$Uri.Port
        }
        $TargetDb = $Uri.AbsolutePath.TrimStart("/")
    } catch {
        Write-Error "FATAL ERROR: Format connection string tidak valid."
        exit 1
    }
    $env:DB_URL = $RemoteConn
    $env:DATABASE_URL = $RemoteConn
}

if ([string]::IsNullOrWhiteSpace($TargetHost) -or [string]::IsNullOrWhiteSpace($TargetDb)) {
    Write-Error "FATAL ERROR: Koneksi database production belum ditentukan (set -ConnectionString, DB_URL/DATABASE_URL, atau DB_HOST+DB_DATABASE)."
    exit 1
}

# 4. Tolak koneksi Pooler / PgBouncer
$LowerHost = $TargetHost.ToLower()
if ($LowerHost.Contains("-pooler") -or $LowerHost.Contains(".pooler.") -or $TargetPort -eq "6543") {
    Write-Host "=================================================================" -ForegroundColor Red
    Write-Host "FATAL ERROR: Koneksi pooler terdeteksi (${TargetHost}:${TargetPort})!" -ForegroundColor Red
    Write-Host "Migrasi DDL Laravel WAJIB menggunakan Direct Connection (tanpa -pooler dan bukan port 6543)." -ForegroundColor Red
    Write-Host "Lihat docs/spike-vercel.md dan docs/migrasi-production.md." -ForegroundColor Red
    Write-Host "=================================================================" -ForegroundColor Red
    exit 1
}

$env:DB_CONNECTION = "pgsql"
if ([string]::IsNullOrWhiteSpace($env:DB_SSLMODE)) {
    $env:DB_SSLMODE = "require"
}

Write-Host "==> Target host     : ${TargetHost}:${TargetPort}"
Write-Host "==> Target database : ${TargetDb}"
Write-Host "==> APP_ENV         : ${AppEnvVal} (APP_DEBUG=${AppDebugVal})"

# 5. Peringatan backup terbaru (< 1 jam) kecuali -SkipBackupCheck
if (-not $SkipBackupCheck) {
    $RecentBackup = $null
    if (Test-Path $BackupDir) {
        $Cutoff = (Get-Date).AddHours(-1)
        $RecentBackup = Get-ChildItem -Path $BackupDir -Filter "*.dump" -File -ErrorAction SilentlyContinue |
            Where-Object { $_.LastWriteTime -ge $Cutoff } |
            Sort-Object LastWriteTime -Descending |
            Select-Object -First 1
    }
    if ($null -eq $RecentBackup) {
        Write-Host "PERINGATAN: Tidak ditemukan file backup terbaru (< 1 jam) di ${BackupDir}." -ForegroundColor Yellow
        Write-Host "Disarankan menjalankan '.\scripts\backup-production.ps1' sebelum migrasi (atau gunakan -SkipBackupCheck)." -ForegroundColor Yellow
    } else {
        Write-Host "==> Backup terbaru ditemukan: $($RecentBackup.FullName)" -ForegroundColor Green
    }
}

# 6. Konfirmasi interaktif (ketik nama database) kecuali -Yes
if (-not $Yes) {
    Write-Host ""
    Write-Host "PERINGATAN: Anda akan menjalankan migrasi skema dan seeding master pada database PRODUCTION." -ForegroundColor Yellow
    if ([Console]::IsInputRedirected) {
        $ConfirmDb = [Console]::In.ReadLine()
        if ($null -eq $ConfirmDb) { $ConfirmDb = "" }
        $ConfirmDb = $ConfirmDb.Trim()
    } else {
        $ConfirmDb = Read-Host "Ketik nama database '$TargetDb' untuk melanjutkan"
    }
    if ($ConfirmDb -ne $TargetDb) {
        Write-Error "Konfirmasi tidak cocok. Operasi migrasi production DIBATALKAN."
        exit 1
    }
}

if ($CheckOnly) {
    Write-Host "==> [CHECK-ONLY] Semua guard keamanan lolos. Tidak menjalankan migrate/seed." -ForegroundColor Green
    exit 0
}

# 7. Eksekusi migrasi & seeding production
Push-Location $BackendDir
try {
    Write-Host "==> Menjalankan migrasi skema (php artisan migrate --force)..." -ForegroundColor Cyan
    & php artisan migrate --force
    if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }

    Write-Host "==> Menjalankan seeding master production (ProductionDatabaseSeeder)..." -ForegroundColor Cyan
    & php artisan db:seed --class="Database\Seeders\ProductionDatabaseSeeder" --force
    if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }

    Write-Host ""
    Write-Host "==> Ringkasan jumlah baris tabel master:" -ForegroundColor Green
    $SummaryCode = @'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$tables = ['posyandu', 'users', 'user_posyandu', 'education_categories', 'growth_standards'];
foreach ($tables as $t) {
    $count = Illuminate\Support\Facades\DB::table($t)->count();
    echo sprintf("  - %-22s : %d baris\n", $t, $count);
}
'@
    $SummaryCode | & php
    if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }

    Write-Host "==> [PRODUCTION MIGRATE] Selesai. Jalankan 'php artisan production:check' untuk verifikasi akhir." -ForegroundColor Green
} finally {
    Pop-Location
}

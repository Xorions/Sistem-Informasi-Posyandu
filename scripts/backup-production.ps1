<#
.SYNOPSIS
    Script Backup Database PRODUCTION (pg_dump -Fc) - Posyandu Terpadu (Windows PowerShell)

.DESCRIPTION
    Menjalankan pg_dump format custom (-Fc) ke folder backups/ dengan nama berstempel waktu.
    Menolak berjalan jika koneksi menggunakan pooler (-pooler, .pooler., atau port 6543).
#>

param(
    [Parameter(Position = 0)]
    [string]$ConnectionString = "",

    [switch]$CheckOnly
)

$ErrorActionPreference = "Stop"

$ScriptDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$RootDir = Split-Path -Parent $ScriptDir
$BackupDir = Join-Path $RootDir "backups"

$RemoteConn = $ConnectionString
if ([string]::IsNullOrWhiteSpace($RemoteConn)) {
    if (-not [string]::IsNullOrWhiteSpace($env:DB_URL)) {
        $RemoteConn = $env:DB_URL
    } elseif (-not [string]::IsNullOrWhiteSpace($env:DATABASE_URL)) {
        $RemoteConn = $env:DATABASE_URL
    }
}

if ([string]::IsNullOrWhiteSpace($RemoteConn)) {
    Write-Error "FATAL ERROR: Connection string PostgreSQL belum disediakan (-ConnectionString, DB_URL, atau DATABASE_URL)."
    exit 1
}

try {
    $Uri = [System.Uri]$RemoteConn
    $TargetHost = $Uri.Host
    $TargetPort = if ($Uri.Port -gt 0) { [string]$Uri.Port } else { "5432" }
} catch {
    Write-Error "FATAL ERROR: Format connection string tidak valid."
    exit 1
}

$LowerHost = $TargetHost.ToLower()
if ($LowerHost.Contains("-pooler") -or $LowerHost.Contains(".pooler.") -or $TargetPort -eq "6543") {
    Write-Error "FATAL ERROR: Backup pg_dump WAJIB menggunakan Direct Connection, bukan pooler (${TargetHost}:${TargetPort})."
    exit 1
}

if (-not (Test-Path $BackupDir)) {
    New-Item -ItemType Directory -Path $BackupDir -Force | Out-Null
}

$Timestamp = Get-Date -Format "yyyyMMdd_HHmmss"
$OutFile = Join-Path $BackupDir "posyandu_prod_${Timestamp}.dump"

if ($CheckOnly) {
    Write-Host "==> [BACKUP CHECK-ONLY] Direct connection valid (${TargetHost}:${TargetPort}). Output target: ${OutFile}" -ForegroundColor Green
    exit 0
}

if (-not (Get-Command pg_dump -ErrorAction SilentlyContinue)) {
    Write-Error "FATAL ERROR: pg_dump tidak ditemukan di PATH. Install PostgreSQL client tools terlebih dahulu."
    exit 1
}

Write-Host "==> Menjalankan pg_dump ke ${OutFile}..." -ForegroundColor Cyan
& pg_dump $RemoteConn -Fc -f $OutFile
if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }

Write-Host "==> Backup selesai: ${OutFile}" -ForegroundColor Green

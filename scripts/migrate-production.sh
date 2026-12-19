#!/usr/bin/env bash
set -euo pipefail

# ==============================================================================
# Script Migrasi Aman PRODUCTION Environment - Posyandu Terpadu
# Hanya menjalankan migrate --force dan ProductionDatabaseSeeder.
# ==============================================================================

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT_DIR="$(cd "${SCRIPT_DIR}/.." && pwd)"
BACKEND_DIR="${ROOT_DIR}/backend"
BACKUP_DIR="${ROOT_DIR}/backups"

AUTO_YES=false
CHECK_ONLY=false
SKIP_BACKUP_CHECK=false
CONN_ARG=""

for arg in "$@"; do
    case "$arg" in
        --yes|-y)
            AUTO_YES=true
            ;;
        --check-only)
            CHECK_ONLY=true
            ;;
        --skip-backup-check)
            SKIP_BACKUP_CHECK=true
            ;;
        *)
            if [ -z "$CONN_ARG" ]; then
                CONN_ARG="$arg"
            fi
            ;;
    esac
done

echo "==> [PRODUCTION MIGRATE] Memulai validasi prasyarat migrasi production..."

# 1. Validasi APP_ENV dan APP_DEBUG
APP_ENV_VAL="${APP_ENV:-}"
APP_DEBUG_VAL=$(echo "${APP_DEBUG:-false}" | tr '[:upper:]' '[:lower:]')

if [ "$APP_ENV_VAL" != "production" ]; then
    echo "FATAL ERROR: APP_ENV wajib diset ke 'production' (saat ini: '${APP_ENV_VAL:-kosong}')." >&2
    exit 1
fi

if [ "$APP_DEBUG_VAL" = "true" ] || [ "$APP_DEBUG_VAL" = "1" ]; then
    echo "FATAL ERROR: APP_DEBUG wajib 'false' pada lingkungan production!" >&2
    exit 1
fi

# 2. Validasi variabel ADMIN_* untuk ProductionDatabaseSeeder
if [ -z "${ADMIN_NAME:-}" ] || [ -z "${ADMIN_EMAIL:-}" ] || [ -z "${ADMIN_PASSWORD:-}" ]; then
    echo "FATAL ERROR: Variabel ADMIN_NAME, ADMIN_EMAIL, dan ADMIN_PASSWORD wajib di-set sebelum migrasi production!" >&2
    exit 1
fi

if [ "${#ADMIN_PASSWORD}" -lt 12 ] || [ "$(echo "$ADMIN_PASSWORD" | tr '[:upper:]' '[:lower:]')" = "password123" ]; then
    echo "FATAL ERROR: ADMIN_PASSWORD tidak memenuhi syarat keamanan (min 12 karakter, bukan password123)." >&2
    exit 1
fi

# 3. Resolve koneksi database (Direct Connection wajib)
REMOTE_CONN="${CONN_ARG:-${DB_URL:-${DATABASE_URL:-}}}"
TARGET_HOST="${DB_HOST:-}"
TARGET_PORT="${DB_PORT:-5432}"
TARGET_DB="${DB_DATABASE:-}"

if [ -n "$REMOTE_CONN" ]; then
    TARGET_HOST=$(echo "$REMOTE_CONN" | sed -E 's/.*@([^:\/?]+).*/\1/')
    PARSED_PORT=$(echo "$REMOTE_CONN" | sed -nE 's/.*@[^:\/?]+:([0-9]+)\/.*/\1/p')
    if [ -n "$PARSED_PORT" ]; then
        TARGET_PORT="$PARSED_PORT"
    fi
    TARGET_DB=$(echo "$REMOTE_CONN" | sed -E 's/.*\/\/([^:]+:[^@]+@)?[^\/]+\/([^?]+).*/\2/')
    export DB_URL="$REMOTE_CONN"
    export DATABASE_URL="$REMOTE_CONN"
fi

if [ -z "$TARGET_HOST" ] || [ -z "$TARGET_DB" ]; then
    echo "FATAL ERROR: Koneksi database production belum ditentukan (set DB_URL/DATABASE_URL atau DB_HOST+DB_DATABASE)." >&2
    exit 1
fi

# 4. Tolak koneksi Pooler / PgBouncer (DDL Laravel gagal di transaction pooler)
LOWER_HOST=$(echo "$TARGET_HOST" | tr '[:upper:]' '[:lower:]')
if [[ "$LOWER_HOST" == *"-pooler"* ]] || [[ "$LOWER_HOST" == *".pooler."* ]] || [ "$TARGET_PORT" = "6543" ]; then
    echo "=================================================================" >&2
    echo "FATAL ERROR: Koneksi pooler terdeteksi (${TARGET_HOST}:${TARGET_PORT})!" >&2
    echo "Migrasi DDL Laravel WAJIB menggunakan Direct Connection (tanpa -pooler dan bukan port 6543)." >&2
    echo "Lihat docs/spike-vercel.md dan docs/migrasi-production.md." >&2
    echo "=================================================================" >&2
    exit 1
fi

export DB_CONNECTION="pgsql"
export DB_SSLMODE="${DB_SSLMODE:-require}"

# Dukung path data non-repo via env (TAHAP H)
if [ -n "${POSYANDU_DATA_PATH:-}" ]; then
    export POSYANDU_DATA_PATH
fi
if [ -n "${GROWTH_STANDARDS_PATH:-}" ]; then
    export GROWTH_STANDARDS_PATH
fi

echo "==> Target host     : ${TARGET_HOST}:${TARGET_PORT}"
echo "==> Target database : ${TARGET_DB}"
echo "==> APP_ENV         : ${APP_ENV_VAL} (APP_DEBUG=${APP_DEBUG_VAL})"

# 5. Peringatan backup terbaru (< 1 jam) kecuali --skip-backup-check
if [ "$SKIP_BACKUP_CHECK" != "true" ]; then
    LATEST_BACKUP=""
    if [ -d "${BACKUP_DIR}" ]; then
        LATEST_BACKUP=$(find "${BACKUP_DIR}" -maxdepth 1 -name "*.dump" -mmin -60 2>/dev/null | head -n 1 || true)
    fi
    if [ -z "$LATEST_BACKUP" ]; then
        echo "PERINGATAN: Tidak ditemukan file backup terbaru (< 1 jam) di ${BACKUP_DIR}/." >&2
        echo "Disarankan menjalankan 'bash scripts/backup-production.sh' sebelum migrasi (atau gunakan --skip-backup-check)." >&2
    else
        echo "==> Backup terbaru ditemukan: ${LATEST_BACKUP}"
    fi
fi

# 6. Konfirmasi interaktif (ketik nama database) kecuali --yes
if [ "$AUTO_YES" != "true" ]; then
    echo ""
    echo "PERINGATAN: Anda akan menjalankan migrasi skema dan seeding master pada database PRODUCTION."
    read -r -p "Ketik nama database '${TARGET_DB}' untuk melanjutkan: " CONFIRM_DB
    if [ "$CONFIRM_DB" != "$TARGET_DB" ]; then
        echo "Konfirmasi tidak cocok. Operasi migrasi production DIBATALKAN." >&2
        exit 1
    fi
fi

if [ "$CHECK_ONLY" = "true" ]; then
    echo "==> [CHECK-ONLY] Semua guard keamanan lolos. Tidak menjalankan migrate/seed."
    exit 0
fi

# 7. Eksekusi migrasi & seeding production
cd "${BACKEND_DIR}"

echo "==> Menjalankan migrasi skema (php artisan migrate --force)..."
php artisan migrate --force

echo "==> Menjalankan seeding master production (ProductionDatabaseSeeder)..."
php artisan db:seed --class="Database\\Seeders\\ProductionDatabaseSeeder" --force

echo ""
echo "==> Ringkasan jumlah baris tabel master:"
php -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$tables = ["posyandu", "users", "user_posyandu", "education_categories", "growth_standards"];
foreach ($tables as $t) {
    $count = Illuminate\Support\Facades\DB::table($t)->count();
    echo sprintf("  - %-22s : %d baris\n", $t, $count);
}
'

echo "==> [PRODUCTION MIGRATE] Selesai. Jalankan 'php artisan production:check' untuk verifikasi akhir."

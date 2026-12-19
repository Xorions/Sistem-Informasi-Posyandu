#!/usr/bin/env bash
set -euo pipefail

# ==============================================================================
# Script Backup Database PRODUCTION (pg_dump -Fc) - Posyandu Terpadu
# Wajib menggunakan Direct Connection (menolak pooler / port 6543).
# ==============================================================================

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT_DIR="$(cd "${SCRIPT_DIR}/.." && pwd)"
BACKUP_DIR="${ROOT_DIR}/backups"

CHECK_ONLY=false
CONN_ARG=""

for arg in "$@"; do
    case "$arg" in
        --check-only)
            CHECK_ONLY=true
            ;;
        *)
            if [ -z "$CONN_ARG" ]; then
                CONN_ARG="$arg"
            fi
            ;;
    esac
done

REMOTE_CONN="${CONN_ARG:-${DB_URL:-${DATABASE_URL:-}}}"
if [ -z "$REMOTE_CONN" ]; then
    echo "FATAL ERROR: Connection string PostgreSQL belum disediakan (argumen 1, DB_URL, atau DATABASE_URL)." >&2
    exit 1
fi

TARGET_HOST=$(echo "$REMOTE_CONN" | sed -E 's/.*@([^:\/?]+).*/\1/')
TARGET_PORT=$(echo "$REMOTE_CONN" | sed -nE 's/.*@[^:\/?]+:([0-9]+)\/.*/\1/p')
TARGET_PORT="${TARGET_PORT:-5432}"
LOWER_HOST=$(echo "$TARGET_HOST" | tr '[:upper:]' '[:lower:]')

if [[ "$LOWER_HOST" == *"-pooler"* ]] || [[ "$LOWER_HOST" == *".pooler."* ]] || [ "$TARGET_PORT" = "6543" ]; then
    echo "FATAL ERROR: Backup pg_dump WAJIB menggunakan Direct Connection, bukan pooler (${TARGET_HOST}:${TARGET_PORT})." >&2
    exit 1
fi

mkdir -p "${BACKUP_DIR}"
TIMESTAMP=$(date +"%Y%m%d_%H%M%S")
OUT_FILE="${BACKUP_DIR}/posyandu_prod_${TIMESTAMP}.dump"

if [ "$CHECK_ONLY" = "true" ]; then
    echo "==> [BACKUP CHECK-ONLY] Direct connection valid (${TARGET_HOST}:${TARGET_PORT}). Output target: ${OUT_FILE}"
    exit 0
fi

if ! command -v pg_dump >/dev/null 2>&1; then
    echo "FATAL ERROR: pg_dump tidak ditemukan di PATH. Install PostgreSQL client tools terlebih dahulu." >&2
    exit 1
fi

echo "==> Menjalankan pg_dump ke ${OUT_FILE}..."
pg_dump "$REMOTE_CONN" -Fc -f "$OUT_FILE"
echo "==> Backup selesai: ${OUT_FILE}"

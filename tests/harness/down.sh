#!/usr/bin/env bash
# Remove the disposable Dolibarr, its database and network (all data is discarded).
source "$(dirname "$0")/lib.sh"
docker rm -f "$DOLI_CT" "$DB_CT" >/dev/null 2>&1 || true
docker network rm "$NET" >/dev/null 2>&1 || true
echo "Harness down."

#!/usr/bin/env bash
# Start a fresh disposable Dolibarr with the module mounted read-only and activated.
# Usage: tests/harness/up.sh        (always starts from an empty database)
#        BI_HARNESS_MOUNT_MODULE=0 tests/harness/up.sh   (Dolibarr only; see upgrade.sh)
source "$(dirname "$0")/lib.sh"

"$HARNESS_DIR/down.sh" >/dev/null 2>&1 || true

docker network create "$NET" >/dev/null
docker run -d --name "$DB_CT" --network "$NET" --network-alias "$BI_HARNESS_DB_HOST" \
  -e MARIADB_ROOT_PASSWORD="$BI_HARNESS_DB_ROOT_PASSWORD" \
  -e MARIADB_DATABASE="$BI_HARNESS_DB_NAME" \
  -e MARIADB_USER="$BI_HARNESS_DB_USER" \
  -e MARIADB_PASSWORD="$BI_HARNESS_DB_PASSWORD" \
  "$BI_HARNESS_MARIADB_IMAGE" >/dev/null

module_mount=()
if [ "$BI_HARNESS_MOUNT_MODULE" = 1 ]; then
  module_mount=(-v "$REPO_DIR:$BI_HARNESS_MODULE_DIR:ro")
fi

docker run -d --name "$DOLI_CT" --network "$NET" \
  -e DOLI_DB_HOST="$BI_HARNESS_DB_HOST" \
  -e DOLI_DB_NAME="$BI_HARNESS_DB_NAME" \
  -e DOLI_DB_USER="$BI_HARNESS_DB_USER" \
  -e DOLI_DB_PASSWORD="$BI_HARNESS_DB_PASSWORD" \
  -e DOLI_ADMIN_LOGIN="$BI_HARNESS_ADMIN_LOGIN" \
  -e DOLI_ADMIN_PASSWORD="$BI_HARNESS_ADMIN_PASSWORD" \
  -e DOLI_ENABLE_MODULES=Banque \
  -e DOLI_URL_ROOT="$BI_HARNESS_BASE_URL" \
  -e DOLI_COMPANY_COUNTRYCODE="$BI_HARNESS_COUNTRY_CODE" \
  "${module_mount[@]}" \
  "$BI_HARNESS_DOLIBARR_IMAGE" >/dev/null

echo "Waiting for Dolibarr install (max ${BI_HARNESS_INSTALL_TIMEOUT}s)..."
deadline=$((SECONDS + BI_HARNESS_INSTALL_TIMEOUT))
until docker exec "$DOLI_CT" test -f "$BI_HARNESS_INSTALL_LOCK" 2>/dev/null \
  && docker exec "$DOLI_CT" curl -fsS -o /dev/null "$BI_HARNESS_BASE_URL/index.php" 2>/dev/null; do
  if [ $SECONDS -ge $deadline ]; then
    echo "Dolibarr did not finish installing; last log lines:" >&2
    docker logs --tail 40 "$DOLI_CT" >&2
    exit 1
  fi
  sleep 3
done

if [ "$BI_HARNESS_MOUNT_MODULE" = 1 ]; then
  docker exec -u "$BI_HARNESS_PHP_USER" -w "$BI_HARNESS_MODULE_DIR" "$DOLI_CT" php tests/harness/install-module.php
fi
echo "Harness up: $DOLI_CT"

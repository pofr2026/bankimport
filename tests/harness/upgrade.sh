#!/usr/bin/env bash
# Update scenario (docs/specs/tryb-uzgadniaj.md §25.6, §27, criterion 2A-7): a Dolibarr that ran an
# older tree of the module, with imported lines, gets the working tree's files the way an
# administrator copies a new release over the old one, then the upgrade test runs.
# Usage: tests/harness/upgrade.sh [git-ref]   (default: BI_HARNESS_UPGRADE_FROM in harness.env)
# Leaves the harness up in the upgraded state; run up.sh again before the ordinary suite.
source "$(dirname "$0")/lib.sh"
FROM="${1:-$BI_HARNESS_UPGRADE_FROM}"
if ! git -C "$REPO_DIR" rev-parse --verify --quiet "$FROM^{commit}" >/dev/null; then
  echo "Unknown git ref: $FROM" >&2
  exit 1
fi
if [ ! -f "$REPO_DIR/vendor/autoload.php" ]; then
  echo "vendor/ missing: run composer install first." >&2
  exit 1
fi

BI_HARNESS_MOUNT_MODULE=0 "$HARNESS_DIR/up.sh"

# The older tree is the installed module; it gets this tree's vendor/ (older trees load dotenv from
# it). The working tree is staged outside htdocs/custom, where Dolibarr would see a second module.
docker exec "$DOLI_CT" mkdir -p "$BI_HARNESS_MODULE_DIR" "$BI_HARNESS_UPGRADE_STAGING"
git -C "$REPO_DIR" archive "$FROM" | docker exec -i "$DOLI_CT" tar -x -C "$BI_HARNESS_MODULE_DIR"
tar -C "$REPO_DIR" -c vendor | docker exec -i "$DOLI_CT" tar -x -C "$BI_HARNESS_MODULE_DIR"
tar -C "$REPO_DIR" --exclude=./.git -c . | docker exec -i "$DOLI_CT" tar -x -C "$BI_HARNESS_UPGRADE_STAGING"

# Activate the older module and import with its own code; the state goes to a file for the test.
docker exec -u "$BI_HARNESS_PHP_USER" -e BI_HARNESS_DOLIBARR_ROOT="$BI_HARNESS_DOLIBARR_ROOT" \
  -e BI_HARNESS_ADMIN_LOGIN="$BI_HARNESS_ADMIN_LOGIN" \
  -e BI_HARNESS_UPGRADE_STATE="$BI_HARNESS_UPGRADE_STATE" -e BI_HARNESS_UPGRADE_FROM="$FROM" \
  "$DOLI_CT" php "$BI_HARNESS_UPGRADE_STAGING/tests/harness/upgrade-seed.php"

# New files over the old ones; the module is NOT reactivated here (the test does it, after checking
# the state in between).
docker exec "$DOLI_CT" sh -c 'rm -rf "$1" && cp -a "$2" "$1"' sh "$BI_HARNESS_MODULE_DIR" "$BI_HARNESS_UPGRADE_STAGING"

"$HARNESS_DIR/run-integration.sh" --group upgrade

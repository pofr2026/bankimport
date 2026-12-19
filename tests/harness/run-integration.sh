#!/usr/bin/env bash
# Run the integration suite inside the Dolibarr container (the harness must be up).
# Dolibarr is loaded through auto_prepend_file so that master.inc.php runs in the global scope
# (PHPUnit includes its bootstrap inside a method, where Dolibarr's globals would stay local).
# Extra arguments go to PHPUnit, e.g.:
#   tests/harness/run-integration.sh                            # excludes the upgrade group
#   tests/harness/run-integration.sh --filter ImportMode        # still excludes it
#   tests/harness/run-integration.sh --group upgrade            # only after upgrade.sh's seed step
source "$(dirname "$0")/lib.sh"
UPGRADE_GROUP=upgrade
args=("$@")
case " ${args[*]-} " in
  *" --group "*|*" --group="*) ;;
  *) args+=(--exclude-group "$UPGRADE_GROUP") ;;
esac
docker exec -u "$BI_HARNESS_PHP_USER" -w "$BI_HARNESS_MODULE_DIR" \
  -e BI_HARNESS_ADMIN_LOGIN="$BI_HARNESS_ADMIN_LOGIN" -e BI_HARNESS_ADMIN_PASSWORD="$BI_HARNESS_ADMIN_PASSWORD" \
  -e BI_HARNESS_BASE_URL="$BI_HARNESS_BASE_URL" -e BI_HARNESS_UPGRADE_STATE="$BI_HARNESS_UPGRADE_STATE" \
  "$DOLI_CT" \
  php -d auto_prepend_file="$BI_HARNESS_MODULE_DIR/tests/harness/dolibarr.php" \
  vendor/bin/phpunit -c phpunit.integration.xml "${args[@]}"

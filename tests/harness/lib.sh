#!/usr/bin/env bash
# Shared helpers for the harness scripts. Sourced, never executed.
set -euo pipefail
HARNESS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_DIR="$(cd "$HARNESS_DIR/../.." && pwd)"
# shellcheck source=harness.env
source "$HARNESS_DIR/harness.env"
NET="${BI_HARNESS_PREFIX}-net"
DB_CT="${BI_HARNESS_PREFIX}-db"
DOLI_CT="${BI_HARNESS_PREFIX}-dolibarr"

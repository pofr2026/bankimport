#!/usr/bin/env bash
# Lays out the module as it is released: <target>/bankimport with the files an installation needs.
# A list of what goes in, and of that only files git knows, so tests, documentation and working files stay out.
# Usage: build/package.sh <version> <target directory>
set -euo pipefail
VERSION="$1"
TARGET="$2/bankimport"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
CONTENT=(
  admin core img langs sql
  import.php reconcile.php
  ChangeLog.md INSTALL.md License.txt PERMISSIONS.md README.md SETUP_GUIDE.md
)
if [ -e "$TARGET" ]; then
  echo "Exists already, would keep old files: $TARGET" >&2
  exit 1
fi
mkdir -p "$TARGET"
git -C "$ROOT" ls-files -z -- "${CONTENT[@]}" | tar -C "$ROOT" --null -T - -c | tar -C "$TARGET" -x
# The descriptor of the release carries its version; the module reads it from here (BankImportHelper).
sed "s/{{VERSION}}/$VERSION/g" "$ROOT/build/module_descriptor.json" > "$TARGET/module_descriptor.json"

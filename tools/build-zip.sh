#!/usr/bin/env bash
# Builds build/form-sync-core-<version>.zip (plugin folder "form-sync-core").
set -euo pipefail
cd "$(dirname "$0")/.."
VER=$(sed -n "s/.*define( 'FSC_VERSION', '\([^']*\)' );.*/\1/p" form-sync-core.php)
rm -rf build && mkdir -p build/form-sync-core
rsync -a --exclude build --exclude .git --exclude .gitignore --exclude tools --exclude tests ./ build/form-sync-core/
(cd build && zip -qr "form-sync-core-$VER.zip" form-sync-core)
echo "build/form-sync-core-$VER.zip"

#!/usr/bin/env bash
# Build the installable plugin zip into dist/.
set -euo pipefail
cd "$(dirname "$0")"
v=$(sed -n 's/^ \* Version: *//p' plugin/wp-complete-export/wp-complete-export.php)
grep -q "const VERSION = '$v'" plugin/wp-complete-export/wp-complete-export.php || { echo "Version header and constant differ"; exit 1; }
mkdir -p dist; out="$PWD/dist/wp-complete-export-$v.zip"; rm -f "$out"
(cd plugin && zip -qr "$out" wp-complete-export -x '*.DS_Store')
echo "$out"

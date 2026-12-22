#!/usr/bin/env bash
# Everything, side by side: unit tests, syntax on the oldest PHP, and both Docker suites.
set -uo pipefail
cd "$(dirname "$0")/.."
tmp=$(mktemp -d); trap 'rm -rf "$tmp"' EXIT
names=(unit lint integration edge)
php tests/unit.php > "$tmp/unit" 2>&1 & pids=($!)
{ docker run --rm -v "$PWD/plugin:/p:ro" php:7.4-cli-alpine sh -c 'find /p -name "*.php" -print0 | xargs -0 -n1 php -l | { ! grep -v "^No syntax"; }' && node --check plugin/wp-complete-export/assets/admin.js; } > "$tmp/lint" 2>&1 & pids+=($!)
tests/integration.sh > "$tmp/integration" 2>&1 & pids+=($!)
tests/edge.sh > "$tmp/edge" 2>&1 & pids+=($!)
code=0
for i in "${!names[@]}"; do
  if wait "${pids[$i]}"; then r=ok; else r=FAILED; code=1; fi
  echo "######## ${names[$i]}: $r"; tail -60 "$tmp/${names[$i]}"
done
exit $code

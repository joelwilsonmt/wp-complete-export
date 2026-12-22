#!/usr/bin/env bash
# Second suite: partial imports, clashes, privacy, awkward updates and the admin screens.
# Has its own pair of sites, so it can run at the same time as integration.sh.
set -uo pipefail
cd "$(dirname "$0")/.."
tmp=$(mktemp -d); trap 'rm -rf "$tmp"' EXIT
fail() { echo "FAILED: $*"; exit 1; }
wpx() { local s=$1; shift; docker compose -f dev/compose.yml exec -T "$s" wp --allow-root "$@" 2>&1 | grep -v 'PHP Notice\|^$\|Notice: Function _load'; return "${PIPESTATUS[0]}"; }
want() { grep -q -- "$1" "$2" || { cat "$2"; fail "expected \"$1\""; }; }
wantnot() { ! grep -q -- "$1" "$2" || { cat "$2"; fail "did not expect \"$1\""; }; }
stage() { wpx edgedst eval-file /tests/edge-verify.php "$@" || fail "stage $1"; }

dev/up.sh --reset edgesrc edgedst > "$tmp/up" 2>&1 || { tail -20 "$tmp/up"; exit 1; }
wpx edgesrc eval-file /tests/edge-seed.php > "$tmp/s" & a=$!
wpx edgedst eval-file /tests/edge-seed-dest.php > "$tmp/s2" & b=$!
wait $a || { cat "$tmp/s"; fail seed; }; wait $b || { cat "$tmp/s2"; fail pad; }

echo "== export"
types=post,page,vault,shop_coupon
wpx edgesrc complete-export export --post_type=$types --output=/xfer/v1.zip > "$tmp/e1" & a=$!
wpx edgesrc complete-export export --unused-media --status=publish --output=/xfer/public.zip > "$tmp/e2" & b=$!
wait $a || { cat "$tmp/e1"; fail export; }; wait $b || { cat "$tmp/e2"; fail "export published"; }
want 'gone.png.*could not be downloaded' "$tmp/e1"
want 'Left out.*form_entry' "$tmp/e2"
wantnot 'shop_subscription' "$tmp/e2"
for z in v1 public; do docker compose -f dev/compose.yml cp "edgesrc:/xfer/$z.zip" "$tmp/$z.zip" 2>/dev/null || fail "copy $z"; done
php tests/scan-zip.php "$tmp/v1.zip" @example.com SecretNote SecretEntry SecretSubscription || fail privacy
php tests/scan-zip.php "$tmp/public.zip" @example.com SecretNote SecretEntry SecretSubscription SecretDraft SecretPicture || fail "privacy, published only"
wpx edgesrc complete-export export --post_type=nope --output=/xfer/x.zip > "$tmp/e3" && fail "unknown type accepted"
wpx edgesrc complete-export export --post_type=page --output=/nowhere/x.zip > "$tmp/e3" && fail "unwritable output accepted"

echo "== pages only"
wpx edgedst complete-export import /xfer/v1.zip --post_type=page > "$tmp/d1" || { cat "$tmp/d1"; fail "pages only"; }
want 'gone.*could not download' "$tmp/d1"; want '^failed: 1$' "$tmp/d1"; wantnot 'clash.*is taken' "$tmp/d1"
stage pages
wpx edgedst complete-export import /xfer/v1.zip --author=99999 > "$tmp/d2" && fail "unknown author accepted"

echo "== posts and an unknown type, every option switched off"
editor=$(wpx edgedst user get editor1 --field=ID | tr -d '\r')
wpx edgedst complete-export import /xfer/v1.zip --post_type=post,vault --status=draft --author="$editor" --no-comments --no-links --no-register --no-acf > "$tmp/d3" || { cat "$tmp/d3"; fail "import with options off"; }
want 'Post type "vault" is not registered' "$tmp/d3"
stage draft

echo "== everything"
wpx edgedst complete-export import /xfer/v1.zip > "$tmp/d4"
want 'had special permissions' "$tmp/d4"; want 'a link uses p=' "$tmp/d4"
stage all

echo "== update after awkward edits; the changed file cannot be fetched at first"
wpx edgesrc eval-file /tests/edge-change.php || fail change
wpx edgesrc complete-export export --post_type=$types --output=/xfer/v2.zip > "$tmp/e4" || { cat "$tmp/e4"; fail "export v2"; }
wpx edgesrc eval 'require "/tests/edge-lib.php"; copy( "/xfer/v2.zip", "/xfer/broken.zip" ); $z = new ZipArchive(); $z->open( "/xfer/broken.zip" ); $z->deleteName( "media/" . T::id( "swapme" ) ); $z->close();'
wpx edgedst complete-export import /xfer/broken.zip --existing=update > "$tmp/d5"
want 'swapme.*could not download' "$tmp/d5"
stage update 1 400
echo "== the same with the file, PHP killed while replacing it"
wpx edgedst complete-export import /xfer/v2.zip --existing=update --require=/tests/edge-crash.php > "$tmp/d6"
wpx edgedst complete-export import /xfer/v2.zip --existing=update --require=/tests/edge-crash.php > "$tmp/d7"
want 'Continuing the import' "$tmp/d7"
stage update 2 500

echo "== a clone updated from its own export: nothing doubled"
before=$(wpx edgesrc eval 'echo wp_count_comments()->all, " ", array_sum( (array) wp_count_posts( "attachment" ) ), " ", wp_count_terms( array( "hide_empty" => false ) );')
wpx edgesrc complete-export import /xfer/v2.zip --existing=update > "$tmp/c"
after=$(wpx edgesrc eval 'echo wp_count_comments()->all, " ", array_sum( (array) wp_count_posts( "attachment" ) ), " ", wp_count_terms( array( "hide_empty" => false ) );')
[ "$before" = "$after" ] || { cat "$tmp/c"; fail "clone went from $before to $after"; }
echo "OK, still $after"

echo "== admin screens over HTTP"
for x in edgesrc edgedst; do docker compose -f dev/compose.yml exec -T $x chown -R www-data:www-data wp-content/uploads; done # The CLI ran as root.
php tests/admin-http.php || fail admin
echo "EDGE CASES PASSED"

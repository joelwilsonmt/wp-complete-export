#!/usr/bin/env bash
# Full round trip on throwaway Docker sites. Resets them first. Takes about a minute.
set -uo pipefail
cd "$(dirname "$0")/.."
tmp=$(mktemp -d); trap 'rm -rf "$tmp"' EXIT
dev/up.sh --reset source dest bare > "$tmp/up" 2>&1 || { tail -20 "$tmp/up"; exit 1; }
wpx() { local s=$1; shift; docker compose -f dev/compose.yml exec -T "$s" wp --allow-root "$@" 2>&1 | grep -v 'PHP Notice\|^$\|Notice: Function _load'; return "${PIPESTATUS[0]}"; }
fail() { echo "FAILED: $*"; exit 1; }
# want <text> <file>: the output must contain this line.
want() { grep -qx -- "$1" "$2" || { cat "$2"; fail "expected \"$1\""; }; }

wpx source eval-file /tests/seed-source.php > "$tmp/s1" & p1=$!
wpx dest eval-file /tests/seed-dest.php > "$tmp/s2" & p2=$!
wpx bare eval-file /tests/seed-dest.php > "$tmp/s3" & p3=$!
wait $p1 || { cat "$tmp/s1"; fail seed; }; wait $p2 || fail pad dest; wait $p3 || fail pad bare

types=book,page,wp_block,nav_menu_item
wpx source complete-export export --post_type=$types --output=/xfer/zip.zip > "$tmp/e1" & p1=$!
wpx source complete-export export --post_type=$types --media=url --output=/xfer/url.zip > "$tmp/e2" & p2=$!
wpx source complete-export export --status=publish --output=/xfer/public.zip > "$tmp/e4" & p3=$!
wait $p3 || { cat "$tmp/e4"; fail export public; }
wait $p1 || { cat "$tmp/e1"; fail export; }; wait $p2 || { cat "$tmp/e2"; fail export url; }

echo "== privacy: no emails, logins, IPs, agents, pending comments; no drafts or locked posts when published only"
for z in zip public; do docker compose -f dev/compose.yml cp "source:/xfer/$z.zip" "$tmp/$z.zip" 2>/dev/null || fail "copy $z"; done
private=(@example.com secret-login 203.0.113.9 SecretAgent SecretPending akismet)
php tests/scan-zip.php "$tmp/zip.zip" "${private[@]}" || fail privacy
php tests/scan-zip.php "$tmp/public.zip" "${private[@]}" SecretPassword SecretBody SecretDraft || fail "privacy, published only"

(
  set -e
  echo "== dest: bundled files, field plugins active"
  wpx dest complete-export import /xfer/zip.zip > "$tmp/d1" || { cat "$tmp/d1"; fail import; }
  want 'created: 9' "$tmp/d1"; want 'media: 19' "$tmp/d1"
  wpx dest eval-file /tests/verify-dest.php
  echo "== dest: same zip again changes nothing"
  wpx dest complete-export import /xfer/zip.zip > "$tmp/d2"
  want 'skipped: 9' "$tmp/d2"; want 'media_existing: 19' "$tmp/d2"
  ! grep -q '^created\|^media:\|^terms:\|^comments' "$tmp/d2" || { cat "$tmp/d2"; fail "second import created something"; }
  wpx dest eval-file /tests/verify-dest.php
) > "$tmp/dest" 2>&1 & p1=$!
(
  set -e
  echo "== bare: files fetched by URL, no field plugins, PHP killed mid-import"
  code=3; n=0
  while [ $code -ne 0 ] && [ $n -lt 40 ]; do n=$((n+1)); code=0; wpx bare eval-file /tests/step-import.php /xfer/url.zip > "$tmp/b1" || code=$?; done
  [ $code -eq 0 ] || { cat "$tmp/b1"; fail "stepped import did not finish ($code)"; }
  echo "finished in $n processes"; cat "$tmp/b1"
  grep -q 'Sample Page.*crashed the server 3 times' "$tmp/b1" || fail "crashing item not reported"
  wpx bare eval-file /tests/verify-dest.php 1
  echo "== bare: a rerun completes the item that crashed"
  wpx bare complete-export import /xfer/url.zip > "$tmp/b2"
  want 'created: 1' "$tmp/b2"
  wpx bare eval-file /tests/verify-dest.php
) > "$tmp/bare" 2>&1 & p2=$!
wait $p1; r1=$?; wait $p2; r2=$?
cat "$tmp/dest" "$tmp/bare"
[ $r1 -eq 0 ] && [ $r2 -eq 0 ] || fail "see above"

echo "== dest: update after the source changed"
wpx dest eval '$a = get_page_by_path( "book-c/book-a", OBJECT, "book" ); update_post_meta( $a->ID, "local_only", "yes" );'
wpx source eval-file /tests/change-source.php || fail change
wpx source complete-export export --post_type=$types --output=/xfer/v2.zip > "$tmp/e3" || fail export v2
(
  wpx dest complete-export import /xfer/v2.zip --existing=update > "$tmp/u" || { cat "$tmp/u"; exit 1; }
  want 'updated: 9' "$tmp/u"; want 'created: 1' "$tmp/u"
  wpx dest eval-file /tests/verify-update.php
) > "$tmp/upd" 2>&1 & p1=$!
(
  echo "== source: importing into a clone of itself reuses everything"
  wpx source complete-export import /xfer/v2.zip > "$tmp/c"
  want 'skipped: 10' "$tmp/c"
  ! grep -q '^created\|^media:\|^terms:' "$tmp/c" || { cat "$tmp/c"; fail "clone import created something"; }
  echo OK
) > "$tmp/clone" 2>&1 & p2=$!
wait $p1; r1=$?; wait $p2; r2=$?
cat "$tmp/upd" "$tmp/clone"
[ $r1 -eq 0 ] && [ $r2 -eq 0 ] || fail "see above"
echo "ALL PASSED"

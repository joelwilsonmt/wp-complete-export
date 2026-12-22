#!/usr/bin/env bash
# Round trip with the real WooCommerce, then deactivation and uninstall.
# Run after integration.sh, whose source, dest and bare sites it uses and leaves changed.
set -uo pipefail
cd "$(dirname "$0")/.."
tmp=$(mktemp -d); trap 'rm -rf "$tmp"' EXIT
fail() { echo "FAILED: $*"; exit 1; }
wpx() { local s=$1; shift; docker compose -f dev/compose.yml exec -T "$s" php -d memory_limit=512M /usr/local/bin/wp --allow-root "$@" 2>&1 | grep -v 'Notice\|^$'; return "${PIPESTATUS[0]}"; }
for s in source dest; do
  ( wpx $s plugin is-installed woocommerce || wpx $s plugin install woocommerce; wpx $s plugin deactivate elementor beaver-builder-lite-version pods meta-box; wpx $s plugin activate woocommerce; wpx $s eval 'WC_Install::install();' ) > "$tmp/$s" 2>&1 &
done; wait
wpx source eval-file /tests/woo-seed.php > "$tmp/s" || { head -5 "$tmp/s"; cat "$tmp/source"; fail seed; }
wpx source complete-export export --post_type=product,shop_coupon --output=/xfer/woo.zip > "$tmp/e" || { cat "$tmp/e"; fail export; }
wpx source eval 'exit( array_intersect( array( "shop_order", "shop_order_placehold" ), array_keys( WPCompleteExport\Types::available() ) ) ? 1 : 0 );' || fail "orders offered"
docker compose -f dev/compose.yml cp source:/xfer/woo.zip "$tmp/woo.zip" 2>/dev/null; php tests/scan-zip.php "$tmp/woo.zip" @example.com || fail privacy
wpx bare complete-export import /xfer/woo.zip > "$tmp/b"
grep -q 'ebook.pdf is a paid WooCommerce download' "$tmp/b" || { cat "$tmp/b"; fail "paid file not refused without WooCommerce"; }
wpx dest complete-export import /xfer/woo.zip > "$tmp/d" || { cat "$tmp/d"; fail import; }
wpx dest eval-file /tests/woo-verify.php || { cat "$tmp/d"; fail verify; }
echo "== deactivation and uninstall leave nothing behind"
wpx dest eval 'WPCompleteExport\Job::create( "import" ); update_option( "wpce_meta_keys", "a" );'
wpx dest transient delete _wc_activation_redirect > /dev/null # WooCommerce would redirect the next command to its setup wizard.
wpx dest plugin deactivate wp-complete-export > "$tmp/off" || { head -5 "$tmp/off"; fail "deactivate command"; }
wpx dest eval 'exit( glob( wp_get_upload_dir()["basedir"] . "/wpce-jobs/*", GLOB_ONLYDIR ) || wp_next_scheduled( "wpce_cleanup" ) ? 1 : 0 );' || { cat "$tmp/off"; wpx dest option get active_plugins --format=json; fail deactivation; }
wpx dest eval 'define( "WP_UNINSTALL_PLUGIN", 1 ); include WP_PLUGIN_DIR . "/wp-complete-export/uninstall.php"; exit( get_option( "wpce_meta_keys" ) || get_option( "wpce_registered" ) ? 1 : 0 );' || fail uninstall
echo "WOOCOMMERCE PASSED"

#!/usr/bin/env bash
# up.sh [--reset] [site...]: start the test sites and install WordPress, wp-cli and the free plugins the tests use.
set -euo pipefail
cd "$(dirname "$0")"
reset=; [ "${1:-}" != --reset ] || { reset=1; shift; }
[ $# -gt 0 ] || set -- source dest bare edgesrc edgedst
docker compose up -d --wait "$@"
if [ -n "$reset" ]; then
  docker compose exec -T db mariadb -uroot -proot -e "$(for x in "$@"; do echo "DROP DATABASE IF EXISTS $x;"; done)"
  for x in "$@"; do docker compose exec -T "$x" sh -c 'rm -rf wp-content/uploads/* /xfer/* /tmp/wpce-*'; done
fi
docker compose exec -T db mariadb -uroot -proot -e "$(for x in "$@"; do echo "CREATE DATABASE IF NOT EXISTS $x;"; done)"
setup() {
  local s=$1 port
  port=18081
  local plugins='secure-custom-fields elementor beaver-builder-lite-version meta-box pods'
  case $s in dest) port=18082 ;; bare) port=18083 plugins='' ;; edgesrc) port=18084 plugins='' ;; edgedst) port=18085 plugins='' ;; esac
  docker compose exec -T "$s" bash -c '
    set -e
    [ -x /usr/local/bin/wp ] || { curl -fsSLo /usr/local/bin/wp https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar; chmod +x /usr/local/bin/wp; }
    until [ -f wp-config.php ]; do sleep 1; done
    export WP_CLI_ALLOW_ROOT=1
    wp core is-installed 2>/dev/null || wp core install --url=http://localhost:'"$port"' --title='"$s"' --admin_user=admin --admin_password=admin --admin_email=admin@example.com --skip-email
    wp rewrite structure "/%postname%/" >/dev/null
    [ -z "'"$plugins"'" ] || wp plugin is-installed pods || wp plugin install '"$plugins"'
    [ -z "'"$plugins"'" ] || wp plugin activate '"$plugins"'
    wp plugin activate wp-complete-export
    mkdir -p wp-content/uploads
    chown -R www-data:www-data wp-content/uploads 2>/dev/null || true
    chmod 777 /xfer'
}
# Sites install in parallel; each has its own database and volume. "bare" gets no field plugins.
pids=()
for x in "$@"; do setup "$x" & pids+=($!); done
for p in "${pids[@]}"; do wait "$p"; done

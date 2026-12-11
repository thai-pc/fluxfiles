#!/bin/bash
#
# Run WordPress.org Plugin Check on the plugin zip inside a real WordPress, the way the
# plugin review team does: official images only (a database, wordpress:php8.2-apache,
# wordpress:cli-php8.2), Plugin Check from wordpress.org, the plugin unzipped from the
# release zip. Three passes, each failing on any ERROR and printing the warnings:
#   1. wp plugin check fluxfiles                         (the default checks, runtime ones included)
#   2. wp plugin check fluxfiles --include-experimental
#   3. phpcs --standard=WordPress --sniffs=WordPress.NamingConventions.PrefixAllGlobals
#      --runtime-set prefixes fluxfiles (outside vendor/), from Plugin Check's own vendor/
# A sentinel plugin with a known escaping error and an unprefixed global goes through
# passes 1 and 3 first and must fail both, so a checker that silently does nothing
# cannot pass. Throwaway containers; everything is removed on exit.
#
#   bash packages/wordpress/tests/real-wp/plugin-check.sh [path/to/fluxfiles.zip] [db image]
#   (defaults: build/fluxfiles.zip, mariadb:11; PLUGIN_CHECK_VERSION pins Plugin Check)
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/../../../.." && pwd)"
ZIP="${1:-$ROOT/build/fluxfiles.zip}"
ZIP="$(cd "$(dirname "$ZIP")" && pwd)/$(basename "$ZIP")"
DB_IMAGE="${2:-mariadb:11}"
ID="fxpc$$"
# Under the repo, not the system temp dir: Docker on macOS (Colima) only mounts the home tree.
mkdir -p "$ROOT/build"
WORK="$(mktemp -d "$ROOT/build/plugin-check.XXXXXX")"
cleanup() {
    docker rm -f -v "$ID-wp" "$ID-db" >/dev/null 2>&1 || true
    docker network rm "$ID" >/dev/null 2>&1 || true
    rm -rf "$WORK"
}
trap cleanup EXIT

[ -f "$ZIP" ] || { echo "no plugin zip at $ZIP (run scripts/build-wordpress.sh)"; exit 2; }
mkdir -p "$WORK/plugins" "$WORK/out" "$WORK/plugins/fx-sentinel"
chmod 777 "$WORK/out"
(cd "$WORK/plugins" && unzip -q "$ZIP")

# The sentinel: unescaped output (a Plugin Check ERROR) in an unprefixed global function
# (a PrefixAllGlobals ERROR).
cat > "$WORK/plugins/fx-sentinel/fx-sentinel.php" <<'PHP'
<?php
/**
 * Plugin Name: FX Plugin Check Sentinel
 * Description: Deliberately broken. Plugin Check must report errors on it.
 * Version: 0.0.1
 * License: GPLv2 or later
 */
function fx_sentinel_unprefixed_output() {
	echo $_GET['x'];
}
function do_unprefixed_thing() {
}
PHP

docker network create "$ID" >/dev/null
docker run -d --name "$ID-db" --network "$ID" -e MYSQL_ROOT_PASSWORD=fxroot -e MARIADB_ROOT_PASSWORD=fxroot \
    -e MYSQL_DATABASE=wp -e MARIADB_DATABASE=wp "$DB_IMAGE" >/dev/null
docker run -d --name "$ID-wp" --network "$ID" -e WORDPRESS_DB_HOST="$ID-db" -e WORDPRESS_DB_USER=root \
    -e WORDPRESS_DB_PASSWORD=fxroot -e WORDPRESS_DB_NAME=wp \
    -v "$WORK/plugins/fluxfiles:/var/www/html/wp-content/plugins/fluxfiles:ro" \
    -v "$WORK/plugins/fx-sentinel:/var/www/html/wp-content/plugins/fx-sentinel:ro" \
    -v "$WORK/out:/fx-out" \
    -v "$ROOT/packages/wordpress/tests/real-wp:/fx-real-wp:ro" \
    wordpress:php8.2-apache >/dev/null

cli() {
    docker run --rm --network "$ID" --volumes-from "$ID-wp" --user 33 -e HOME=/tmp \
        -e WORDPRESS_DB_HOST="$ID-db" -e WORDPRESS_DB_USER=root -e WORDPRESS_DB_PASSWORD=fxroot -e WORDPRESS_DB_NAME=wp \
        wordpress:cli-php8.2 "$@"
}

# `wp db check` passes before a freshly initialised MySQL accepts the final connection,
# so wait for the install itself to succeed.
for i in $(seq 1 60); do
    if cli wp core install --url=http://localhost --title=fx --admin_user=fxadmin \
        --admin_password="$(openssl rand -hex 12)" --admin_email=fx@example.com --skip-email >/dev/null 2>&1; then
        break
    fi
    [ "$i" = 60 ] && { echo "WordPress did not install"; cli wp core install --url=http://localhost --title=fx \
        --admin_user=fxadmin --admin_password=x --admin_email=fx@example.com --skip-email; exit 1; }
    sleep 2
done
echo "WordPress $(cli wp core version)"
if [ -n "${PLUGIN_CHECK_VERSION:-}" ]; then
    cli wp plugin install plugin-check --version="$PLUGIN_CHECK_VERSION" --activate >/dev/null
else
    cli wp plugin install plugin-check --activate >/dev/null
fi
echo "Plugin Check $(cli wp plugin get plugin-check --field=version)"

# <slug> <out-name> [extra args]: Plugin Check with its runtime checks (the cli.php
# require installs the object-cache drop-in those need).
plugin_check() {
    local slug="$1" name="$2"; shift 2
    cli wp plugin check "$slug" --format=json --require=./wp-content/plugins/plugin-check/cli.php "$@" \
        > "$WORK/out/$name" 2>"$WORK/out/$name.err" || true
    cat "$WORK/out/$name.err" >&2
}

# <dir> <out-name>: the prefix sniff alone. --report-file keeps PHPCS's own notices
# out of the JSON. vendor/ is skipped, as Plugin Check skips it: third-party libraries
# keep their own namespaces (Dotenv\, GuzzleHttp\, ...), which review accepts; the
# plugin's code and the bundled core (FluxFiles\) are what must carry the prefix.
prefix_check() {
    cli php -d memory_limit=2G ./wp-content/plugins/plugin-check/vendor/bin/phpcs \
        --standard=WordPress --sniffs=WordPress.NamingConventions.PrefixAllGlobals \
        --runtime-set prefixes fluxfiles --extensions=php --parallel=4 --ignore='*/vendor/*' \
        --report=json --report-file="/fx-out/$2" "$1" >/dev/null 2>&1 || true
}

report() { cli php /fx-real-wp/check-report.php "$@"; }

status=0
echo "== Sentinel (must fail)"
plugin_check fx-sentinel sentinel-pc.txt
report plugin-check /fx-out/sentinel-pc.txt --expect-errors || status=1
prefix_check ./wp-content/plugins/fx-sentinel sentinel-prefix.json
report phpcs /fx-out/sentinel-prefix.json --expect-errors || status=1
[ "$status" = 0 ] || { echo "The sentinel passed a check, so that check proves nothing. Stopping."; exit 1; }

echo "== Plugin Check: fluxfiles"
plugin_check fluxfiles pc.txt
report plugin-check /fx-out/pc.txt || status=1

echo "== Plugin Check: fluxfiles --include-experimental"
plugin_check fluxfiles pc-experimental.txt --include-experimental
report plugin-check /fx-out/pc-experimental.txt || status=1

echo "== PHPCS PrefixAllGlobals (prefix fluxfiles): fluxfiles"
prefix_check ./wp-content/plugins/fluxfiles prefix.json
report phpcs /fx-out/prefix.json || status=1

[ "$status" = 0 ] && echo "Plugin Check: no errors." || echo "Plugin Check found errors (above)."
exit "$status"

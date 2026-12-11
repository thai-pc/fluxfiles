#!/bin/bash
#
# Activate the plugin zip in a real WordPress with WP_DEBUG on, on a given database
# image, and fail on a failed activation or on any PHP notice, warning or error in
# debug.log. Official images only (the database, wordpress:php8.2-apache,
# wordpress:cli-php8.2); the plugin goes in through `wp plugin install <zip>`, the
# upload path a site owner uses. Throwaway containers; everything is removed on exit.
#
#   bash packages/wordpress/tests/real-wp/activation.sh <fluxfiles.zip> [db image] [previous.zip]
#   (default db image: mariadb:11)
#
# 1. Fresh install: install + activate, load the front page, the REST index and the
#    plugin's two admin screens as an administrator, then deactivate + activate again.
# 2. With a previous release zip: a clean site gets that release, activated and used,
#    then this zip is uploaded over it (`--force`, the "replace current" upload) and the
#    same pages are loaded, so an upgrade from an older plugin's options and tables runs.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/../../../.." && pwd)"
abspath() { echo "$(cd "$(dirname "$1")" && pwd)/$(basename "$1")"; }
ZIP="$(abspath "${1:?usage: activation.sh <fluxfiles.zip> [db image] [previous.zip]}")"
DB_IMAGE="${2:-mariadb:11}"
PREV_ZIP="${3:-}"
[ -n "$PREV_ZIP" ] && PREV_ZIP="$(abspath "$PREV_ZIP")"
ID="fxact$$"
# Under the repo, not the system temp dir: Docker on macOS (Colima) only mounts the home tree.
mkdir -p "$ROOT/build"
WORK="$(mktemp -d "$ROOT/build/activation.XXXXXX")"
cleanup() {
    docker rm -f -v "$ID-wp" "$ID-db" >/dev/null 2>&1 || true
    docker network rm "$ID" >/dev/null 2>&1 || true
    rm -rf "$WORK"
}
trap cleanup EXIT

[ -f "$ZIP" ] || { echo "no plugin zip at $ZIP (run scripts/build-wordpress.sh)"; exit 2; }
mkdir -p "$WORK/zips" "$WORK/out"
chmod 777 "$WORK/out"
cp "$ZIP" "$WORK/zips/new.zip"
if [ -n "$PREV_ZIP" ]; then
    [ -f "$PREV_ZIP" ] || { echo "no previous zip at $PREV_ZIP"; exit 2; }
    cp "$PREV_ZIP" "$WORK/zips/previous.zip"
fi
ADMIN_PASS="$(openssl rand -hex 12)"

docker network create "$ID" >/dev/null
docker run -d --name "$ID-db" --network "$ID" -e MYSQL_ROOT_PASSWORD=fxroot -e MARIADB_ROOT_PASSWORD=fxroot \
    -e MYSQL_DATABASE=wp -e MARIADB_DATABASE=wp "$DB_IMAGE" >/dev/null
# WP_DEBUG with everything logged to one file both containers write, nothing displayed
# (a notice printed into a REST response would only show up as a broken page). The
# image's wp-config.php reads these at runtime, so the CLI container needs them too:
# activation runs there.
WP_ENV=(-e WORDPRESS_DB_HOST="$ID-db" -e WORDPRESS_DB_USER=root -e WORDPRESS_DB_PASSWORD=fxroot
    -e WORDPRESS_DB_NAME=wp -e WORDPRESS_DEBUG=1
    -e WORDPRESS_CONFIG_EXTRA="define('WP_DEBUG_LOG', '/fx-out/debug.log'); define('WP_DEBUG_DISPLAY', false); @ini_set('display_errors', '0');")
docker run -d --name "$ID-wp" --network "$ID" "${WP_ENV[@]}" \
    -v "$WORK/zips:/fx-zips:ro" -v "$WORK/out:/fx-out" \
    wordpress:php8.2-apache >/dev/null

cli() {
    docker run --rm --network "$ID" --volumes-from "$ID-wp" --user 33 -e HOME=/tmp "${WP_ENV[@]}" \
        wordpress:cli-php8.2 "$@"
}

install_wp() {
    for _ in $(seq 1 60); do
        if cli wp core install --url=http://localhost --title=fx --admin_user=fxadmin --admin_password="$ADMIN_PASS" \
            --admin_email=fx@example.com --skip-email >/dev/null 2>&1; then
            return 0
        fi
        sleep 2
    done
    echo "WordPress did not install on $DB_IMAGE:"
    cli wp core install --url=http://localhost --title=fx --admin_user=fxadmin --admin_password="$ADMIN_PASS" \
        --admin_email=fx@example.com --skip-email
    return 1
}

# A clean site again: every table dropped, uploads (the plugin's storage) emptied, the
# plugin removed.
reset_wp() {
    cli wp eval 'global $wpdb; foreach ($wpdb->get_col("SHOW TABLES") as $t) { $wpdb->query("DROP TABLE `$t`"); }' --skip-plugins
    cli sh -c 'rm -rf wp-content/uploads/* wp-content/plugins/fluxfiles'
    install_wp
}

# Load what a visitor, the REST API and an administrator hit, through Apache.
exercise() {
    docker exec "$ID-wp" sh -c '
        set -e
        jar=$(mktemp)
        code() { curl -s -o /dev/null -w "%{http_code}" -b "$jar" -c "$jar" "$@"; }
        check() { c=$(code "$2"); echo "   GET $2 -> $c"; [ "$c" = "$1" ] || { echo "   expected $1"; exit 1; }; }
        check 200 http://localhost/
        check 200 http://localhost/wp-json/
        code http://localhost/wp-login.php >/dev/null
        c=$(code -d "log=fxadmin&pwd=$1&wp-submit=Log+In&testcookie=1" http://localhost/wp-login.php)
        [ "$c" = "302" ] || { echo "   admin login failed (HTTP $c)"; exit 1; }
        check 200 http://localhost/wp-admin/
        check 200 "http://localhost/wp-admin/plugins.php"
        check 200 "http://localhost/wp-admin/options-general.php?page=fluxfiles"
        check 200 "http://localhost/wp-admin/upload.php?page=fluxfiles-manager"
        rm -f "$jar"
    ' sh "$ADMIN_PASS"
}

assert_active() {
    cli wp plugin is-active fluxfiles || { echo "   fluxfiles is not active"; cli wp plugin list; return 1; }
    echo "   active: fluxfiles $(cli wp plugin get fluxfiles --field=version)"
}

install_wp
echo "WordPress $(cli wp core version) on $DB_IMAGE ($(cli wp eval 'global $wpdb; echo $wpdb->db_server_info();'))"

# Sentinel: a deliberate notice must reach debug.log, or an empty log proves nothing.
log="$WORK/out/debug.log"
cli wp eval 'trigger_error("fx-debug-log-sentinel", E_USER_NOTICE);' >/dev/null 2>&1 || true
grep -q 'fx-debug-log-sentinel' "$log" 2>/dev/null || { echo "FAIL: a deliberate notice did not reach debug.log; WP_DEBUG logging is not on."; exit 1; }
cli rm -f /fx-out/debug.log
echo "debug.log sentinel: logged"

echo "== Fresh install"
cli wp plugin install /fx-zips/new.zip --activate
assert_active
exercise
cli wp plugin deactivate fluxfiles
cli wp plugin activate fluxfiles
assert_active
exercise

if [ -n "$PREV_ZIP" ]; then
    echo "== Upgrade from the previous release"
    reset_wp
    cli wp plugin install /fx-zips/previous.zip --activate
    assert_active
    exercise
    cli wp plugin install /fx-zips/new.zip --force
    assert_active
    exercise
fi

# Notices, warnings and errors fail wherever they come from (WordPress core on this DB
# is part of what is tested). A deprecation fails only when it is the plugin's own: a
# newer PHP deprecating something in WordPress core is not this plugin's to fix.
echo "== debug.log"
if [ ! -s "$log" ]; then
    echo "   empty: no notices, warnings or errors"
    exit 0
fi
cat "$log"
if grep -E 'PHP (Notice|Warning|Fatal error|Parse error|Recoverable fatal error)' "$log" >/dev/null \
    || grep -E 'PHP Deprecated' "$log" | grep -q '/plugins/fluxfiles/'; then
    echo "FAIL: debug.log has PHP notices, warnings or errors (above)."
    exit 1
fi
echo "   only deprecations outside the plugin (above); not failing"

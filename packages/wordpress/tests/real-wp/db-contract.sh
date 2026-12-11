#!/bin/bash
#
# Run the DB metadata contract inside a real WordPress (docs/design/ONE-SQL-HANDLER-DESIGN.md):
# official images only (a database, wordpress:php8.2-apache, wordpress:cli-php8.2), the plugin
# unzipped from the release zip, the contract run with `wp eval-file`. Throwaway containers;
# everything is removed on exit.
#
#   bash packages/wordpress/tests/real-wp/db-contract.sh [path/to/fluxfiles.zip] [db image]
#   (defaults: build/fluxfiles.zip, mariadb:11; try mysql:8 too)
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/../../../.." && pwd)"
ZIP="${1:-$ROOT/build/fluxfiles.zip}"
ZIP="$(cd "$(dirname "$ZIP")" && pwd)/$(basename "$ZIP")"
DB_IMAGE="${2:-mariadb:11}"
ID="fxwp$$"
# Under the repo, not the system temp dir: Docker on macOS (Colima) only mounts the home tree.
mkdir -p "$ROOT/build"
WORK="$(mktemp -d "$ROOT/build/real-wp.XXXXXX")"
cleanup() {
    docker rm -f "$ID-wp" "$ID-db" >/dev/null 2>&1 || true
    docker network rm "$ID" >/dev/null 2>&1 || true
    rm -rf "$WORK"
}
trap cleanup EXIT

[ -f "$ZIP" ] || { echo "no plugin zip at $ZIP (run scripts/build-wordpress.sh)"; exit 2; }
mkdir -p "$WORK/plugins"
(cd "$WORK/plugins" && unzip -q "$ZIP")

docker network create "$ID" >/dev/null
docker run -d --name "$ID-db" --network "$ID" -e MYSQL_ROOT_PASSWORD=fxroot -e MARIADB_ROOT_PASSWORD=fxroot \
    -e MYSQL_DATABASE=wp -e MARIADB_DATABASE=wp "$DB_IMAGE" >/dev/null
docker run -d --name "$ID-wp" --network "$ID" -e WORDPRESS_DB_HOST="$ID-db" -e WORDPRESS_DB_USER=root \
    -e WORDPRESS_DB_PASSWORD=fxroot -e WORDPRESS_DB_NAME=wp \
    -v "$WORK/plugins/fluxfiles:/var/www/html/wp-content/plugins/fluxfiles:ro" \
    -v "$ROOT/packages/core/tests/support:/fx-support:ro" \
    -v "$ROOT/packages/wordpress/tests/real-wp:/fx-real-wp:ro" \
    wordpress:php8.2-apache >/dev/null

wp() {
    docker run --rm --network "$ID" --volumes-from "$ID-wp" --user 33 -e HOME=/tmp \
        -e WORDPRESS_DB_HOST="$ID-db" -e WORDPRESS_DB_USER=root -e WORDPRESS_DB_PASSWORD=fxroot -e WORDPRESS_DB_NAME=wp \
        wordpress:cli-php8.2 wp "$@"
}

for _ in $(seq 1 60); do
    if wp db check >/dev/null 2>&1; then break; fi
    sleep 2
done
wp core install --url=http://localhost --title=fx --admin_user=fxadmin --admin_password="$(openssl rand -hex 12)" \
    --admin_email=fx@example.com --skip-email >/dev/null
wp plugin activate fluxfiles >/dev/null
wp eval-file /fx-real-wp/db-contract.php

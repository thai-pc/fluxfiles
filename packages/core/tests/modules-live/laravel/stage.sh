#!/bin/bash
# Stage a clean copy of what a real Laravel host would install — core (as the
# fluxfiles-core split ships it: packages/core, no vendor/, no sibling sdk/),
# the Laravel adapter, and the 13 paid-module sources — plus the server env with
# a freshly minted license. Never the dev .env, never runtime storage; nothing
# here is bind-mounted, the image is built from this copy.
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"; LIVE="$(cd "$HERE/.." && pwd)"; REPO="$(cd "$LIVE/../../../.." && pwd)"
ST="$HERE/.stage"; rm -rf "$ST/src"; mkdir -p "$ST/src/core" "$ST/src/laravel" "$ST/src/modules"
# Anchored (/vendor, /tests): an unanchored 'vendor' also dropped core's
# assets/vendor/ (vendored Alpine, CodeMirror), so the UI never booted.
EXCL=(--exclude .env --exclude 'storage/*' --exclude node_modules --exclude /tests --exclude test-results --exclude /vendor --exclude /composer.lock)
rsync -a --delete "${EXCL[@]}" "$REPO/packages/core/" "$ST/src/core/"
mkdir -p "$ST/src/core/storage"
rsync -a --delete "${EXCL[@]}" "$REPO/packages/laravel/" "$ST/src/laravel/"
for m in share intake versioning webhooks ai ocr virus backup c2pa audit-export sso dlp legal-hold; do
  [ -d "$REPO/packages/$m/src" ] || { echo "module $m not checked out" >&2; exit 2; }
  # public/ holds the recipient pages (share.html, intake.html) since core-v1.1.0; pack-modules.php ships it too.
  mkdir -p "$ST/src/modules/$m" && rsync -a "$REPO/packages/$m/src" "$REPO/packages/$m/composer.json" "$ST/src/modules/$m/"
  if [ -d "$REPO/packages/$m/public" ]; then rsync -a "$REPO/packages/$m/public" "$ST/src/modules/$m/"; fi
done
# Versions the path repos advertise: the newest real tags, so a module or adapter
# floor above what core has actually released fails `composer require` here.
CORE_V="$(git -C "$REPO" tag | grep '^core-v' | sort -V | tail -1 | sed 's/^core-v//')"
LARAVEL_V="$(git -C "$REPO" tag | grep '^laravel-v' | sort -V | tail -1 | sed 's/^laravel-v//')"
# While a release is being prepared the adapter may require a core newer than
# the newest core tag (e.g. ^1.0.0 before core-v1.0.0 exists): advertise the
# staged core as that floor so the path repo satisfies the adapter.
FLOOR="$(php -r '$c=json_decode(file_get_contents($argv[1]),true)["require"]["fluxfiles/fluxfiles"]??""; if(preg_match("/(\d+\.\d+\.\d+)/",$c,$m)) echo $m[1];' "$REPO/packages/laravel/composer.json")"
if [ -n "$FLOOR" ] && php -r 'exit(version_compare($argv[1],$argv[2],">")?0:1);' "$FLOOR" "$CORE_V"; then CORE_V="$FLOOR"; fi
# Likewise for core's conflict: the staged adapter is the release that lifts it.
MIN="$(php -r '$c=json_decode(file_get_contents($argv[1]),true)["conflict"]["fluxfiles/laravel"]??""; if(preg_match("/^<(\d+\.\d+\.\d+)$/",$c,$m)) echo $m[1];' "$REPO/packages/core/composer.json")"
if [ -n "$MIN" ] && php -r 'exit(version_compare($argv[1],$argv[2],">")?0:1);' "$MIN" "$LARAVEL_V"; then LARAVEL_V="$MIN"; fi
printf 'CORE_V=%s\nLARAVEL_V=%s\n' "$CORE_V" "$LARAVEL_V" > "$ST/src/versions.env"
php "$LIVE/mint-license.php" "$REPO" "$ST/license.txt"   # never echoes the key or the license
SECRET="$(cat "$ST/secret.txt" 2>/dev/null || true)"
if [ -z "$SECRET" ]; then SECRET="ff-live-laravel-$(openssl rand -hex 20)"; printf '%s' "$SECRET" > "$ST/secret.txt"; fi
umask 077
cat > "$ST/laravel.env" <<ENV
APP_URL=http://localhost:8290
APP_ENV=local
APP_DEBUG=true
SESSION_DRIVER=array
CACHE_STORE=array
LOG_CHANNEL=stderr
FLUXFILES_MODE=proxy
FLUXFILES_SECRET=$SECRET
FLUXFILES_LICENSE_KEY=$(cat "$ST/license.txt")
FLUXFILES_LOCAL_ROOT=/srv/laravel/storage/app/fluxfiles-uploads
FLUXFILES_LOCAL_PRIVATE=true
FLUXFILES_RATE_LIMIT_READ=100000
FLUXFILES_RATE_LIMIT_WRITE=100000
AWS_BUCKET=ff-backup
AWS_ACCESS_KEY_ID=test
AWS_SECRET_ACCESS_KEY=test
AWS_DEFAULT_REGION=us-east-1
AWS_ENDPOINT=http://localstack:4566
FLUXFILES_WEBHOOK_ALLOW_INTERNAL=true
FLUXFILES_AIVISION_PROVIDER=http
FLUXFILES_AIVISION_ENDPOINT=http://ff-ai:8192/
FLUXFILES_DLP_ENDPOINT=http://ff-presidio:3000
FLUXFILES_C2PA_MANIFEST=/fixtures/c2pa-manifest.json
ENV
echo "staged: $(find "$ST/src" -type f | wc -l | tr -d ' ') files (core $CORE_V, laravel $LARAVEL_V)"

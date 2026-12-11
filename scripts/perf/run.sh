#!/usr/bin/env bash
#
# FluxFiles core performance baseline. See scripts/perf/README.md.
#
#   bash scripts/perf/run.sh                          # full run, results in scripts/perf/out/<stamp>/
#   PERF_RUNS=10 PERF_UI=0 bash scripts/perf/run.sh   # quick API-only run
#
# Env knobs: PERF_RUNS (30) PERF_WARMUP (3) PERF_BACKENDS ("json db") PERF_UI (1) PERF_UI_RUNS (10)
#            PERF_OUT (dir) PHP (php)
#
# Safety: packages/core/.env is never read. If one exists it is moved aside (unread) for the run and
# moved back on exit; the run writes a throwaway .env holding only a random FLUXFILES_SECRET. Every
# PHP process starts from an empty environment (env -i), so no FLUXFILES_/AWS_/R2_ variable of the
# caller leaks in. The local disk root is a fresh packages/core/storage/uploads/perf-<stamp>-<backend>/
# (FLUXFILES_LOCAL_ROOT), so the disk-wide index holds only the seeded data and never touches a dev
# disk; runtime state goes to a temp dir. Both are deleted on exit.
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
REPO="$(cd "$HERE/../.." && pwd)"
CORE="$REPO/packages/core"
RUNS="${PERF_RUNS:-30}"
WARMUP="${PERF_WARMUP:-3}"
BACKENDS="${PERF_BACKENDS:-json db}"
UI="${PERF_UI:-1}"
OUT="${PERF_OUT:-$HERE/out/$(date +%Y%m%d-%H%M%S)}"
PHP="${PHP:-php}"
TENANT="acme"   # the token's prefix claim: every request runs path-scoped, like a real embed

[ -f "$CORE/vendor/autoload.php" ] || { echo "run: composer install -d packages/core first" >&2; exit 1; }
"$PHP" -r 'exit(extension_loaded("pdo_sqlite") && extension_loaded("curl") && extension_loaded("gd") ? 0 : 1);' \
  || { echo "run: needs the pdo_sqlite, curl and gd extensions" >&2; exit 1; }

mkdir -p "$OUT"
OUT="$(cd "$OUT" && pwd)"
WORK="$(mktemp -d "${TMPDIR:-/tmp}/ffperf.XXXXXX")"
TAG="perf-$(date +%s)-$$"
UPLOADS="$CORE/storage/uploads"
MADE_UPLOADS=0
ENV_BACKUP=""
WROTE_ENV=0
SERVER_PID=""
CLEANED=0

stop_server() {
  if [ -n "$SERVER_PID" ]; then
    kill "$SERVER_PID" 2>/dev/null || true
    wait "$SERVER_PID" 2>/dev/null || true
    SERVER_PID=""
  fi
}
cleanup() {
  [ "$CLEANED" = 1 ] && return
  CLEANED=1
  stop_server
  for b in json db; do rm -rf "${UPLOADS:?}/$TAG-$b"; done
  if [ "$MADE_UPLOADS" = 1 ]; then rm -f "$UPLOADS/.htaccess"; rmdir "$UPLOADS" 2>/dev/null || true; fi
  rm -rf "$WORK"
  if [ "$WROTE_ENV" = 1 ]; then rm -f "$CORE/.env"; fi
  if [ -n "$ENV_BACKUP" ] && [ -e "$ENV_BACKUP" ]; then mv "$ENV_BACKUP" "$CORE/.env"; fi
}
trap cleanup EXIT
trap 'cleanup; exit 130' INT TERM HUP

if [ -e "$CORE/.env" ]; then
  ENV_BACKUP="$CORE/.env.perf-backup.$$"
  mv "$CORE/.env" "$ENV_BACKUP"
  echo "run: moved packages/core/.env aside (restored on exit)" >&2
fi
SECRET="$("$PHP" -r 'echo bin2hex(random_bytes(32));')"
WROTE_ENV=1
printf 'FLUXFILES_SECRET=%s\n' "$SECRET" > "$CORE/.env"
export PERF_SECRET="$SECRET"
if [ ! -d "$UPLOADS" ]; then mkdir -p "$UPLOADS"; MADE_UPLOADS=1; fi

# Clean environment for every PHP process that touches core. It `exec`s: call it in a subshell.
core_env() {
  local backend="$1"; shift
  exec env -i PATH="$PATH" HOME="$HOME" TMPDIR="${TMPDIR:-/tmp}" LANG="${LANG:-C}" \
    FLUXFILES_SECRET="$SECRET" \
    FLUXFILES_LOCAL_ROOT="$UPLOADS/$TAG-$backend" \
    FLUXFILES_LOCAL_URL="/storage/uploads/$TAG-$backend" \
    FLUXFILES_STORAGE_PATH="$WORK/state-$backend" \
    FLUXFILES_STORAGE_BACKEND="$backend" \
    FLUXFILES_DB_DSN="sqlite:$WORK/perf-$backend.sqlite" \
    FLUXFILES_RATE_LIMIT_READ=1000000 FLUXFILES_RATE_LIMIT_WRITE=1000000 \
    FLUXFILES_IMG_RATE_LIMIT=1000000 FLUXFILES_THUMB_RATE_LIMIT=1000000 FLUXFILES_STREAM_RATE_LIMIT=1000000 \
    FLUXFILES_DEV_TOKEN_URL=1 \
    PHP_CLI_SERVER_WORKERS=4 \
    "$@"
}
PHP_INI=(-d variables_order=EGPCS -d opcache.enable_cli=1 -d memory_limit=256M
         -d upload_max_filesize=64M -d post_max_size=64M -d max_execution_time=120)

start_server() {
  local backend="$1"
  PORT="$("$PHP" -r '$s=stream_socket_server("tcp://127.0.0.1:0");$n=stream_socket_get_name($s,false);echo substr($n,strrpos($n,":")+1);')"
  BASE="http://127.0.0.1:$PORT"
  (cd "$CORE" && core_env "$backend" "$PHP" "${PHP_INI[@]}" -S "127.0.0.1:$PORT" router.php) >"$WORK/server-$backend.log" 2>&1 &
  SERVER_PID=$!
  for _ in $(seq 1 100); do
    if curl -fsS -o /dev/null "$BASE/public/index.html" 2>/dev/null; then return 0; fi
    sleep 0.1
  done
  echo "run: server did not start; log:" >&2; cat "$WORK/server-$backend.log" >&2; exit 1
}

if [ "$UI" = 1 ] && [ ! -d "$CORE/tests/browser/node_modules/@playwright/test" ]; then
  echo "== installing Playwright for the UI pass (packages/core/tests/browser)" >&2
  (cd "$CORE/tests/browser" && npm install --no-audit --no-fund --no-package-lock >/dev/null && npx playwright install chromium >/dev/null)
fi

T0=$(date +%s)
loadavg() { sysctl -n vm.loadavg 2>/dev/null | tr -d '{}' || cut -d' ' -f1-3 /proc/loadavg; }
export PERF_LOAD_START="$(loadavg | xargs)"
"$PHP" "$HERE/bench.php" payload --out="$OUT/payload.json"

for b in $BACKENDS; do
  ROOT="$UPLOADS/$TAG-$b"
  echo "== [$b] seed + index (11k files + 120 JPEGs)" >&2
  mkdir -p "$ROOT" "$WORK/state-$b"
  "$PHP" "$HERE/bench.php" seed --dir="$ROOT/$TENANT" --out="$OUT/setup-$b.json" >/dev/null
  (cd "$CORE" && core_env "$b" "$PHP" -d memory_limit=1G "$HERE/bench.php" index --out="$OUT/setup-$b.json")
  if [ "$b" = db ]; then
    (cd "$CORE" && core_env db "$PHP" -d memory_limit=1G "$HERE/bench.php" dbimport --out="$OUT/setup-$b.json")
  fi
  start_server "$b"
  "$PHP" "$HERE/bench.php" api --base="$BASE" --prefix="$TENANT" --dir="$ROOT/$TENANT" \
    --url-base="/storage/uploads/$TAG-$b" --backend="$b" --runs="$RUNS" --warmup="$WARMUP" --out="$OUT/api-$b.json"
  if [ "$UI" = 1 ] && [ "$b" = json ]; then
    echo "== [$b] UI (Playwright)" >&2
    PERF_TOKEN="$("$PHP" "$HERE/bench.php" token --prefix="$TENANT")" \
      node "$HERE/ui.mjs" --base="$BASE" --runs="${PERF_UI_RUNS:-10}" --out="$OUT/ui.json"
  fi
  stop_server
  rm -rf "${ROOT:?}"
done

PERF_LOAD_END="$(loadavg | xargs)" "$PHP" "$HERE/report.php" --dir="$OUT" --elapsed="$(( $(date +%s) - T0 ))" >/dev/null
echo "== done in $(( $(date +%s) - T0 ))s: $OUT/results.md + results.json" >&2

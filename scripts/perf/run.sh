#!/usr/bin/env bash
#
# FluxFiles core performance baseline. See scripts/perf/README.md.
#
#   bash scripts/perf/run.sh                          # full run, results in scripts/perf/out/<stamp>/
#   PERF_RUNS=10 PERF_UI=0 bash scripts/perf/run.sh   # quick API-only run
#
# Env knobs: PERF_RUNS (30) PERF_WARMUP (3) PERF_BACKENDS ("json db") PERF_UI (1) PERF_UI_RUNS (10)
#            PERF_OUT (dir) PERF_INSTALL (0) PHP (php)
#
# Isolation: the checkout is only read. Core runs from a throwaway copy of the working tree's
# packages/core in a temp dir ($WORK/core: rsync without .env*, storage/ and tests/, vendor/ copied),
# whose own .env holds only a random FLUXFILES_SECRET. The checkout's .env files are never read,
# moved or written, and the copy sits outside the repo, so neither packages/core/.env nor the
# repo-root .env is on core's .env search path. The local disk root, runtime state and the SQLite
# file live under $WORK too; `rm -rf $WORK` on exit removes everything the run made. Every process
# starts from `env -i` (no proxy, no FLUXFILES_/AWS_ variable of the caller). Each `php -S` runs in
# its own process group, which is killed as a group (the server forks workers), and the run fails
# if any of them survives.
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
REPO="$(cd "$HERE/../.." && pwd)"
CHECKOUT_CORE="$REPO/packages/core"
RUNS="${PERF_RUNS:-30}"
WARMUP="${PERF_WARMUP:-3}"
BACKENDS="${PERF_BACKENDS:-json db}"
UI="${PERF_UI:-1}"
OUT="${PERF_OUT:-$HERE/out/$(date +%Y%m%d-%H%M%S)}"
PHP="${PHP:-php}"
PHP="$(command -v "$PHP")"
NODE="$(command -v node || true)"
TENANT="acme"   # the token's prefix claim: every request runs path-scoped, like a real embed
BROWSER_DIR="$CHECKOUT_CORE/tests/browser"

[ -f "$CHECKOUT_CORE/vendor/autoload.php" ] || { echo "run: composer install -d packages/core first" >&2; exit 1; }
"$PHP" -r 'exit(extension_loaded("pdo_sqlite") && extension_loaded("curl") && extension_loaded("gd") ? 0 : 1);' \
  || { echo "run: needs the pdo_sqlite, curl and gd extensions" >&2; exit 1; }
if [ "$UI" = 1 ]; then
  if [ -z "$NODE" ]; then echo "run: node is required for the UI pass (or PERF_UI=0)" >&2; exit 1; fi
  if [ ! -d "$BROWSER_DIR/node_modules/@playwright/test" ]; then
    if [ "${PERF_INSTALL:-0}" = 1 ]; then
      echo "== PERF_INSTALL=1: installing Playwright in packages/core/tests/browser (network)" >&2
      (cd "$BROWSER_DIR" && npm install --no-audit --no-fund --no-package-lock && npx playwright install chromium)
    else
      echo "run: the UI pass needs Playwright. Install it once with" >&2
      echo "       (cd packages/core/tests/browser && npm install && npx playwright install chromium)" >&2
      echo "     or rerun with PERF_INSTALL=1 (fetches from the network), or skip it with PERF_UI=0." >&2
      exit 1
    fi
  fi
fi

mkdir -p "$OUT"
OUT="$(cd "$OUT" && pwd)"
WORK="$(mktemp -d "${TMPDIR:-/tmp}/ffperf.XXXXXX")"
WORK="$(cd "$WORK" && pwd -P)"
CORE="$WORK/core"
UPLOADS="$CORE/storage/uploads"
SERVER_PID=""
PGIDS=""
CHILD=""

# Kill a server's whole process group (master + forked workers) and wait until it is gone.
kill_group() {
  local pgid="$1"
  kill -TERM -- "-$pgid" 2>/dev/null || return 0
  for _ in $(seq 1 50); do
    kill -0 -- "-$pgid" 2>/dev/null || return 0
    sleep 0.1
  done
  kill -KILL -- "-$pgid" 2>/dev/null || true
  sleep 0.2
}
stop_server() {
  if [ -n "$SERVER_PID" ]; then
    kill_group "$SERVER_PID"
    wait "$SERVER_PID" 2>/dev/null || true
    if curl --noproxy '*' -fsS -m 1 -o /dev/null "$BASE/public/index.html" 2>/dev/null; then
      echo "run: port ${BASE##*:} still answers after stopping the server" >&2
      return 1
    fi
    SERVER_PID=""
  fi
}
cleanup() {
  set +e
  if [ -n "$CHILD" ]; then kill -TERM "$CHILD" 2>/dev/null; wait "$CHILD" 2>/dev/null; fi
  if [ -n "$SERVER_PID" ]; then kill_group "$SERVER_PID"; fi
  for g in $PGIDS; do kill_group "$g"; done
  rm -rf "$WORK"
}
trap cleanup EXIT
trap 'exit 130' INT TERM HUP

# Run a step in the background and wait for it: bash runs a signal trap only after a foreground
# child exits, but interrupts `wait` at once, so a TERM/INT stops the run (and its cleanup) promptly.
step() {
  "$@" &
  CHILD=$!
  wait "$CHILD"
  CHILD=""
}

# Clean environment for every process: no proxy, no FLUXFILES_/AWS_ variables of the caller.
clean_env() {
  env -i PATH="$PATH" HOME="$HOME" TMPDIR="${TMPDIR:-/tmp}" LANG="${LANG:-C}" \
    PERF_CORE="$CORE" PERF_SECRET="${PERF_SECRET:-}" "$@"
}
# Core's own environment. It `exec`s: call it in a subshell.
core_env() {
  local backend="$1"; shift
  exec env -i PATH="$PATH" HOME="$HOME" TMPDIR="${TMPDIR:-/tmp}" LANG="${LANG:-C}" \
    PERF_CORE="$CORE" \
    FLUXFILES_SECRET="$PERF_SECRET" \
    FLUXFILES_LOCAL_ROOT="$UPLOADS/$backend" \
    FLUXFILES_LOCAL_URL="/storage/uploads/$backend" \
    FLUXFILES_STORAGE_PATH="$WORK/state-$backend" \
    FLUXFILES_STORAGE_BACKEND="$backend" \
    FLUXFILES_DB_DSN="sqlite:$WORK/perf-$backend.sqlite" \
    FLUXFILES_RATE_LIMIT_READ=1000000 FLUXFILES_RATE_LIMIT_WRITE=1000000 \
    FLUXFILES_IMG_RATE_LIMIT=1000000 FLUXFILES_THUMB_RATE_LIMIT=1000000 FLUXFILES_STREAM_RATE_LIMIT=1000000 \
    FLUXFILES_DEV_TOKEN_URL=1 \
    PHP_CLI_SERVER_WORKERS=4 \
    "$@"
}
# core_env from inside the copy, as a subshell (core_env execs).
in_core() { (cd "$CORE" && core_env "$@"); }
PHP_INI=(-d variables_order=EGPCS -d opcache.enable_cli=1 -d memory_limit=256M
         -d upload_max_filesize=64M -d post_max_size=64M -d max_execution_time=120)

start_server() {
  local backend="$1"
  PORT="$(clean_env "$PHP" -r '$s=stream_socket_server("tcp://127.0.0.1:0");$n=stream_socket_get_name($s,false);echo substr($n,strrpos($n,":")+1);')"
  BASE="http://127.0.0.1:$PORT"
  # Job control on for the launch only: the background job gets its own process group (pgid = pid).
  set -m
  (cd "$CORE" && core_env "$backend" "$PHP" "${PHP_INI[@]}" -S "127.0.0.1:$PORT" router.php) >"$WORK/server-$backend.log" 2>&1 &
  SERVER_PID=$!
  set +m
  PGIDS="$PGIDS $SERVER_PID"
  for _ in $(seq 1 100); do
    if curl --noproxy '*' -fsS -o /dev/null "$BASE/public/index.html" 2>/dev/null; then return 0; fi
    sleep 0.1
  done
  echo "run: server did not start; log:" >&2; cat "$WORK/server-$backend.log" >&2; exit 1
}

# Throwaway copy of the working tree's core: never its .env files, storage or tests.
echo "== copy packages/core to $WORK/core" >&2
rsync -a --exclude='/.env' --exclude='/.env.*' --exclude='/storage/' --exclude='/tests/' \
  "$CHECKOUT_CORE/" "$CORE/"
mkdir -p "$UPLOADS"
PERF_SECRET="$(clean_env "$PHP" -r 'echo bin2hex(random_bytes(32));')"
export PERF_SECRET
printf 'FLUXFILES_SECRET=%s\n' "$PERF_SECRET" > "$CORE/.env"

T0=$(date +%s)
loadavg() { sysctl -n vm.loadavg 2>/dev/null | tr -d '{}' || cut -d' ' -f1-3 /proc/loadavg; }
LOAD_START="$(loadavg | xargs)"
clean_env "$PHP" "$HERE/bench.php" payload --out="$OUT/payload.json"

for b in $BACKENDS; do
  ROOT="$UPLOADS/$b"
  echo "== [$b] seed + index (11k files + 120 JPEGs)" >&2
  mkdir -p "$ROOT" "$WORK/state-$b"
  step clean_env "$PHP" "$HERE/bench.php" seed --dir="$ROOT/$TENANT" --out="$OUT/setup-$b.json" >/dev/null
  step in_core "$b" "$PHP" -d memory_limit=1G "$HERE/bench.php" index --out="$OUT/setup-$b.json"
  if [ "$b" = db ]; then
    step in_core db "$PHP" -d memory_limit=1G "$HERE/bench.php" dbimport --out="$OUT/setup-$b.json"
  fi
  start_server "$b"
  step clean_env "$PHP" "$HERE/bench.php" api --base="$BASE" --prefix="$TENANT" --dir="$ROOT/$TENANT" \
    --url-base="/storage/uploads/$b" --backend="$b" --runs="$RUNS" --warmup="$WARMUP" --out="$OUT/api-$b.json"
  if [ "$UI" = 1 ] && [ "$b" = json ]; then
    echo "== [$b] UI (Playwright)" >&2
    TOKEN="$(clean_env "$PHP" "$HERE/bench.php" token --prefix="$TENANT")"
    step clean_env PERF_TOKEN="$TOKEN" "$NODE" "$HERE/ui.mjs" --base="$BASE" --runs="${PERF_UI_RUNS:-10}" --out="$OUT/ui.json"
  fi
  stop_server
  rm -rf "${ROOT:?}"
done

# No php -S of this run may survive it.
for g in $PGIDS; do
  if kill -0 -- "-$g" 2>/dev/null; then
    echo "run: FAIL: process group $g of a php -S server is still alive" >&2
    exit 1
  fi
done

clean_env PERF_LOAD_START="$LOAD_START" PERF_LOAD_END="$(loadavg | xargs)" \
  "$PHP" "$HERE/report.php" --dir="$OUT" --elapsed="$(( $(date +%s) - T0 ))" >/dev/null
echo "== done in $(( $(date +%s) - T0 ))s: $OUT/results.md + results.json" >&2

#!/bin/bash
#
# Self-test of scripts/check-wp-dist.php: the clean zip must pass, and a copy with ONE
# planted violation per rule category must fail (exit 1). Guards the guard against
# silently turning into a no-op.
#
#   bash scripts/check-wp-dist-selftest.sh [path/to/fluxfiles.zip]
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
ZIP="${1:-$ROOT/build/fluxfiles.zip}"
ZIP="$(cd "$(dirname "$ZIP")" && pwd)/$(basename "$ZIP")"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

php "$ROOT/scripts/check-wp-dist.php" "$ZIP" >/dev/null || { echo "FAIL: the clean zip does not pass the guard"; exit 1; }
echo "ok   clean zip passes"

fails=0
# <label> <relative file to append to> <payload>
plant() {
    local label="$1" file="$2" payload="$3"
    local dir="$WORK/$label"
    mkdir -p "$dir"
    (cd "$dir" && unzip -q "$ZIP")
    mkdir -p "$(dirname "$dir/fluxfiles/$file")"
    printf '%s\n' "$payload" >> "$dir/fluxfiles/$file"
    (cd "$dir" && zip -qr bad.zip fluxfiles)
    if php "$ROOT/scripts/check-wp-dist.php" "$dir/bad.zip" >/dev/null 2>&1; then
        echo "FAIL $label: the guard accepted the planted violation"; fails=$((fails + 1))
    else
        echo "ok   $label rejected"
    fi
}

plant self-update      includes/FluxFilesPlugin.php '// pre_set_site_transient_update_plugins'
plant wp-load          includes/FluxFilesPlugin.php '// require "wp-load.php";'
plant wp-load-concat   includes/FluxFilesPlugin.php '$x = "wp-" . "load.php";'
plant eval             includes/FluxFilesPlugin.php '<?php eval($x);'
plant assert-string    includes/FluxFilesPlugin.php '<?php assert("phpinfo()");'
plant base64-eval      includes/FluxFilesPlugin.php '<?php eval(base64_decode($x));'
plant curl             includes/FluxFilesPlugin.php '<?php curl_exec($ch);'
plant curl-init        api/FileManager.php '<?php $c = curl_init("http://x");'
plant curl-setopt      includes/FluxFilesPlugin.php '<?php curl_setopt($h, 1, 2);'
plant curl-transport   api/CurlTransport.php '<?php'
plant curl-fetcher     api/CurlUrlFetcher.php '<?php'
plant file-limiter     api/RateLimiterFileStorage.php '<?php'
plant socket           includes/FluxFilesPlugin.php '<?php fsockopen("x", 80);'
plant script-cdn       templates/ui-index.php '<script src="https://cdn.example/x.js"></script>'
plant script-protocol  templates/ui-index.php '<script src="//cdn.example/x.js"></script>'
plant link-external    templates/ui-index.php '<link rel="stylesheet" href="//cdn.example/x.css">'
plant css-import       assets/fm.css '@import url("https://cdn.example/x.css");'
plant chunk-stale        assets/ui/about.min.js '// edited after the hash was stamped'
plant js-src           assets/fm.js "s.src = '//cdn.example/x.js';"
plant moved-function   api/FileManager.php '<?php function runRetention($a) { return 1; }'
plant paid-module      vendor/fluxfiles/share/x.php '<?php'
plant forbidden-path   tests/x.php '<?php'
plant helpers          api/helpers.php '<?php'
plant license-manager  api/Claims.php '<?php class LicenseManager {}'
plant license-refresh  api/LicenseRefresh.php '<?php'
plant raw-html         public/index.html '<html></html>'
plant raw-svg          includes/x.svg '<svg/>'
plant hidden-file      public/.htaccess 'Require all denied'
plant hidden-vendor    vendor/foo/.travis.yml 'x'
plant vendor-sh        vendor/foo/build.sh '#!/bin/sh'
plant vendor-bin       vendor/foo/bin/tool 'x'
plant vendor-phar      vendor/foo/tool.phar 'x'
plant root-markdown    CHANGES.md '# x'
plant public-link      public-link.php '<?php'
plant vendor-py        vendor/aws/aws-crt-php/format-check.py 'x'
plant vendor-sarif     vendor/maennchen/zipstream-php/results.sarif '{}'
plant vendor-rst       vendor/foo/guides/Index.rst 'x'
plant php-literal-script includes/FluxFilesPlugin.php '$x = "<script>";'
plant php-literal-link   includes/FluxFilesPlugin.php "\$x = '<link rel=\"stylesheet\" href=\"a\">';"
plant lang-ext-bad      lang/x.pot 'x'
plant ui-literal-script templates/ui-index.php '<script>alert(1)</script>'
plant ui-literal-style  templates/ui-index.php '<link rel="stylesheet" href="x.css">'

plant pdo-new           api/Db/DbMetadataHandler.php '<?php $p = new \PDO("mysql:");'
plant pdo-const         includes/FluxFilesPlugin.php '<?php $m = PDO::FETCH_ASSOC;'
plant pdo-executor      api/Db/PdoExecutor.php '<?php'
plant proc-open         includes/FluxFilesPlugin.php '<?php $p = proc_open($c, [], $pipes);'
plant shell-exec        api/FileManager.php '<?php $o = shell_exec("ls");'
plant popen             includes/FluxFilesPlugin.php '<?php $h = popen("ls", "r");'
plant exec-call         includes/FluxFilesPlugin.php '<?php exec("ls");'
plant system-call       api/FileManager.php '<?php \system("ls");'
plant dev-only-line     includes/FluxFilesPlugin.php '<?php $x = 1; // @fluxfiles-dev-only'
plant touch-marker      api/StorageMetadataHandler.php '<?php @touch($marker);'
plant warn-throttle-core api/WarnThrottle.php '<?php namespace FluxFiles; final class WarnThrottle { public static function due(string $k, int $s): bool { return touch($k); } }'
plant backtick          includes/FluxFilesPlugin.php '<?php $o = `ls`;'
plant external-process-real api/ExternalProcess.php '<?php $p = proc_open($a, [], $pipes);'
plant pdo-connection    api/Db/Connection.php '<?php'
plant pdo-dialect       api/Db/PgsqlDialect.php '<?php'
plant migration-runner  api/Db/MigrationRunner.php '<?php'
plant env-bootstrap     api/EnvBootstrap.php '<?php'
plant disk-config       api/DiskConfig.php '<?php'
plant core-overrides    core-overrides/ExternalProcess.php '<?php'
plant dist-config       vendor/maennchen/zipstream-php/phpdoc.dist.xml '<phpdoc/>'
plant no-abspath-new    api/NewClass.php '<?php namespace FluxFiles; final class NewClass {}'

# Strip the ABSPATH guard from a shipped core file (the build inserts it into every api/*.php).
dir="$WORK/strip-api-guard"; mkdir -p "$dir"
(cd "$dir" && unzip -q "$ZIP" && grep -v "^defined('ABSPATH') || exit;$" fluxfiles/api/Log.php > x && mv x fluxfiles/api/Log.php && zip -qr bad.zip fluxfiles)
if php "$ROOT/scripts/check-wp-dist.php" "$dir/bad.zip" >/dev/null 2>&1; then
    echo "FAIL strip-api-guard: the guard accepted a core file without the ABSPATH line"; fails=$((fails + 1))
else
    echo "ok   strip-api-guard rejected"
fi

# A lazy chunk fm.min.js names (FM_CHUNK_VER) that the zip does not ship.
dir="$WORK/chunk-missing"; mkdir -p "$dir"
(cd "$dir" && unzip -q "$ZIP" && rm fluxfiles/assets/ui/about.min.js && zip -qr bad.zip fluxfiles)
if php "$ROOT/scripts/check-wp-dist.php" "$dir/bad.zip" >/dev/null 2>&1; then
    echo "FAIL chunk-missing: the guard accepted a zip without a stamped chunk"; fails=$((fails + 1))
else
    echo "ok   chunk-missing rejected"
fi

# An executable bit on a shipped file.
dir="$WORK/exec-bit"; mkdir -p "$dir"
(cd "$dir" && unzip -q "$ZIP" && chmod 755 fluxfiles/api/Log.php && zip -qr bad.zip fluxfiles)
if php "$ROOT/scripts/check-wp-dist.php" "$dir/bad.zip" >/dev/null 2>&1; then
    echo "FAIL exec-bit: the guard accepted an executable file"; fails=$((fails + 1))
else
    echo "ok   exec-bit rejected"
fi

# Strip the ABSPATH guard line from the UI template: the page would become directly openable.
dir="$WORK/strip-guard"; mkdir -p "$dir"
(cd "$dir" && unzip -q "$ZIP" && sed '1d' fluxfiles/templates/ui-index.php > x && mv x fluxfiles/templates/ui-index.php && zip -qr bad.zip fluxfiles)
if php "$ROOT/scripts/check-wp-dist.php" "$dir/bad.zip" >/dev/null 2>&1; then
    echo "FAIL strip-guard: the guard accepted a template without the ABSPATH line"; fails=$((fails + 1))
else
    echo "ok   strip-guard rejected"
fi

[ "$fails" -eq 0 ] || { echo "$fails planted violation(s) slipped through"; exit 1; }
echo "OK: every planted violation was rejected"

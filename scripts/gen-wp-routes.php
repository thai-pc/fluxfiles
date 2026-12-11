<?php

declare(strict_types=1);

/**
 * Generates packages/wordpress/includes/FluxFilesRoutes.generated.php from core's route manifest
 * (docs/design/ROUTE-MANIFEST-DESIGN.md, stage 3).
 *
 *   php scripts/gen-wp-routes.php          write the file
 *   php scripts/gen-wp-routes.php --check  exit 1 if the committed file is stale (CI / the WP smoke)
 *
 * WordPress.org reviewers want a literal register_rest_route() with a literal permission_callback
 * on every route, so the plugin cannot loop over the manifest at runtime. This script writes that
 * literal code instead: the manifest decides which routes WordPress serves (every row whose
 * `wordpress` host is true) and their auth posture; HANDLERS below names the FluxFilesApi method
 * for each. The plugin's own routes (token, attach, the UI page, its assets) stay hand-written in
 * FluxFilesApi::registerRoutes().
 */

require __DIR__ . '/../packages/core/vendor/autoload.php';

use FluxFiles\Http\RouteManifest;

/** The manifest's op id => the FluxFilesApi method that serves it. */
const HANDLERS = [
    'ai_tag' => 'handleAiTag',
    'ai_vision' => 'handleAiVision',
    'ai.test' => 'handleAiTest',
    'audit' => 'handleAudit',
    'audit.export' => 'handleAuditExport',
    'audit.purge' => 'handleAuditPurge',
    'audit.verify' => 'handleAuditVerify',
    'backup' => 'handleBackup',
    'c2pa' => 'handleC2pa',
    'c2pa.sign' => 'handleC2paSign',
    'chmod.get' => 'handleGetChmod',
    'chmod.post' => 'handleSetChmod',
    'chunk.abort' => 'handleChunkAbort',
    'chunk.complete' => 'handleChunkComplete',
    'chunk.init' => 'handleChunkInit',
    'chunk.presign' => 'handleChunkPresign',
    'compliance.scorecard' => 'handleComplianceScorecard',
    'content.get' => 'handleGetContent',
    'content.put' => 'handlePutContent',
    'copy' => 'handleCopy',
    'crop' => 'handleCrop',
    'cross_copy' => 'handleCrossCopy',
    'cross_move' => 'handleCrossMove',
    'delete' => 'handleDelete',
    'disk.doctor' => 'handleDiskDoctor',
    'duplicates' => 'handleDuplicates',
    'extract' => 'handleExtract',
    'fixity.check' => 'handleFixityCheck',
    'hold' => 'handleHold',
    'hold.list' => 'handleHoldList',
    'hold.release' => 'handleHoldRelease',
    'hold.status' => 'handleHoldStatus',
    'img' => 'handleImg',
    'import_url' => 'handleImportUrl',
    'intake' => 'handleIntakeCreate',
    'intake.analytics' => 'handleIntakeAnalytics',
    'intake.info' => 'handleIntakePublicRoute',
    'intake.list' => 'handleIntakeList',
    'intake.page' => 'handleIntakePublicRoute',
    'intake.revoke' => 'handleIntakeRevoke',
    'intake.upload' => 'handleIntakePublicRoute',
    'lang' => 'serveLangList',
    'lang.locale' => 'serveLangMessages',
    'license' => 'handleLicense',
    'list' => 'handleList',
    'meta' => 'handleMeta',
    'metadata.get' => 'handleGetMetadata',
    'metadata.put' => 'handleSaveMetadata',
    'metadata.delete' => 'handleDeleteMetadata',
    'mkdir' => 'handleMkdir',
    'modules.unavailable' => 'handleModulesUnavailable',
    'move' => 'handleMove',
    'notify.mute' => 'handleNotifyMute',
    'notify.run' => 'handleNotifyRun',
    'notify.test' => 'handleNotifyTest',
    'ocr' => 'handleOcr',
    'optimize' => 'handleOptimize',
    'presign' => 'handlePresign',
    'quota' => 'handleQuota',
    'rename' => 'handleRename',
    'retention.run' => 'handleRetentionRun',
    'search' => 'handleSearch',
    'search_folders' => 'handleSearchFolders',
    'share' => 'handleShareCreate',
    'share.analytics' => 'handleShareAnalytics',
    'share.file' => 'handleSharePublicRoute',
    'share.info' => 'handleSharePublicRoute',
    'share.list' => 'handleShareList',
    'share.page' => 'handleSharePublicRoute',
    'share.revoke' => 'handleShareRevoke',
    'share.unlock' => 'handleSharePublicRoute',
    'stream' => 'handleStream',
    'trash' => 'handleTrash',
    'trash.empty' => 'handleTrashEmpty',
    'trash.list' => 'handleTrashList',
    'trash.purge' => 'handleTrashPurge',
    'trash.restore' => 'handleTrashRestore',
    'upload' => 'handleUpload',
    'usage' => 'handleUsage',
    'versions' => 'handleVersions',
    'versions.restore' => 'handleVersionsRestore',
    'virus.scan' => 'handleVirusScan',
    'watermark' => 'handleWatermark',
    'watermark.remove' => 'handleWatermarkRemove',
    'webhooks.test' => 'handleWebhooksTest',
    'zip' => 'handleZip',
];

/** A path parameter => the PCRE WordPress matches it with. */
const PARAMS = ['locale' => '[a-z]{2,5}'];

/**
 * Why a public route is `__return_true`, by op (or by module for the Share/Intake recipient
 * routes, or 'media'): written next to each one for the WordPress.org reviewer.
 */
const PUBLIC_WHY = [
    'share' => 'public: a share recipient has no WordPress account; authenticated by the share token inside the shared core handler',
    'intake' => 'public: an intake uploader has no WordPress account; authenticated by the intake token inside the shared core handler',
    'media' => 'public: an <img>/<video> element cannot send Authorization; gated by a per-file signed token (short TTL)',
    'lang' => 'public: UI translation list, no data',
    'lang.locale' => 'public: UI translation messages, no data',
];

const OUT = __DIR__ . '/../packages/wordpress/includes/FluxFilesRoutes.generated.php';

function fail(string $msg): never
{
    fwrite(STDERR, "gen-wp-routes: {$msg}\n");
    exit(1);
}

/** '/api/fm/lang/{locale}' → "'/lang/(?P<locale>[a-z]{2,5})'" (the $p prefix supplies /api/fm). */
function wpPath(string $path): string
{
    $rel = substr($path, strlen('/api/fm'));
    $rel = (string) preg_replace_callback('#\{([a-z_]+)\}#', static function (array $m): string {
        isset(PARAMS[$m[1]]) || fail("no PCRE for path parameter {$m[1]}: add it to PARAMS");
        return '(?P<' . $m[1] . '>' . PARAMS[$m[1]] . ')';
    }, $rel);
    return var_export($rel, true);
}

/** @param list<\FluxFiles\Http\Route> $rows one path's rows */
function call(array $rows, string $indent): string
{
    $endpoints = [];
    foreach ($rows as $r) {
        if ($r->auth === 'bearer') {
            $lines = ["'methods'             => '{$r->method}',", "'permission_callback' => [FluxFilesApi::class, 'checkAuth'],"];
        } elseif ($r->auth === 'public' || $r->auth === 'media') {
            $why = PUBLIC_WHY[$r->op] ?? PUBLIC_WHY[$r->auth === 'media' ? 'media' : (string) $r->module] ?? fail("public route {$r->op} has no PUBLIC_WHY entry");
            $lines = ["'methods'             => '{$r->method}',", "// {$why}", "'permission_callback' => '__return_true',"];
        } else {
            fail("WordPress cannot serve a '{$r->auth}' route ({$r->op})");
        }
        $lines[] = "'callback'            => [\$api, '" . HANDLERS[$r->op] . "'],";
        $endpoints[] = $lines;
    }
    $out = $indent . 'register_rest_route($ns, $p . ' . wpPath($rows[0]->path) . ", [\n";
    if (count($endpoints) === 1) {
        foreach ($endpoints[0] as $l) {
            $out .= "{$indent}    {$l}\n";
        }
    } else {
        foreach ($endpoints as $lines) {
            $out .= "{$indent}    [\n";
            foreach ($lines as $l) {
                $out .= "{$indent}        {$l}\n";
            }
            $out .= "{$indent}    ],\n";
        }
    }
    return $out . "{$indent}]);\n";
}

function generate(): string
{
    $byPath = [];   // section => path => rows
    $served = [];
    foreach (RouteManifest::all() as $r) {
        if (!$r->servedBy('wordpress')) {
            continue;
        }
        isset(HANDLERS[$r->op]) || fail("the manifest gives WordPress {$r->method} {$r->path} (op {$r->op}); add its FluxFilesApi method to HANDLERS");
        preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', HANDLERS[$r->op]) === 1 || fail("HANDLERS['{$r->op}'] is not a method name");
        $served[$r->op] = true;
        // Share/Intake recipient routes exist only while the module's code is installed.
        $section = $r->auth === 'public' && $r->module !== null ? 'module:' . $r->module : $r->auth;
        $byPath[$section][$r->path][] = $r;
    }
    foreach (array_keys(HANDLERS) as $op) {
        isset($served[$op]) || fail("HANDLERS names '{$op}', which the manifest does not give WordPress");
    }

    $body = '';
    $emit = static function (array $paths, string $indent) use (&$body): void {
        foreach ($paths as $rows) {
            $body .= call($rows, $indent);
        }
    };
    $body .= "        // Every bearer route: checkAuth() verifies the FluxFiles JWT (and the WordPress user\n"
        . "        // behind a wp_cap token) before the handler runs.\n";
    $emit($byPath['bearer'] ?? [], '        ');
    unset($byPath['bearer']);
    foreach ($byPath as $section => $paths) {
        if (!str_starts_with($section, 'module:')) {
            continue;
        }
        $module = substr($section, strlen('module:'));
        $body .= "\n        // PUBLIC recipient routes of the {$module} module. `__return_true` is correct here and\n"
            . "        // must stay: these are the routes a RECIPIENT hits, someone with no WordPress account\n"
            . "        // and no JWT. They are authenticated by the share/portal token, the same posture as\n"
            . "        // /img and /stream, and every check (signature, expiry, password, download cap,\n"
            . "        // revocation) happens inside the shared core handler. Do not \"tighten\" this to\n"
            . "        // checkAuth: every link would 401 for the people it is for. Registered only when\n"
            . "        // the module's code is installed, so a site without it exposes no public route for it.\n"
            . "        if (\\FluxFiles\\ModuleRegistry::installed(" . var_export($module, true) . ")) {\n";
        $emit($paths, '            ');
        $body .= "        }\n";
        unset($byPath[$section]);
    }
    if (isset($byPath['media'])) {
        $body .= "\n        // Gated media stream/img: reached with a per-file signed token in the query string (an\n"
            . "        // <img>/<video> element can't send an Authorization header), served by core's shared\n"
            . "        // MediaEndpoint (FluxFilesApi::handleStream()/handleImg()).\n";
        $emit($byPath['media'], '        ');
        unset($byPath['media']);
    }
    if (isset($byPath['public'])) {
        $body .= "\n        // The UI's translations: fetched without a Bearer, and they carry no data.\n";
        $emit($byPath['public'], '        ');
        unset($byPath['public']);
    }
    $byPath === [] || fail('unhandled route sections: ' . implode(', ', array_keys($byPath)));

    return <<<PHP
<?php

defined('ABSPATH') || exit;

/**
 * GENERATED by scripts/gen-wp-routes.php from core's route manifest (FluxFiles\\Http\\RouteManifest).
 * Do not edit: change the manifest or the script's HANDLERS, then run `php scripts/gen-wp-routes.php`.
 * The WordPress smoke test fails while this file is stale.
 *
 * Every core /api/fm route the manifest gives WordPress, each a literal `register_rest_route` call
 * with its own literal permission_callback (what WordPress.org review asks for). The plugin's own routes
 * (token, attach, the UI page and its assets) are in FluxFilesApi::registerRoutes(), which calls this.
 */
final class FluxFilesRoutes
{
    public static function register(string \$ns, string \$p, FluxFilesApi \$api): void
    {
{$body}    }
}

PHP;
}

$code = generate();
if (in_array('--check', $argv, true)) {
    if (!is_file(OUT) || file_get_contents(OUT) !== $code) {
        fail('packages/wordpress/includes/FluxFilesRoutes.generated.php is stale: run `php scripts/gen-wp-routes.php` and commit it');
    }
    echo "gen-wp-routes: up to date\n";
    exit(0);
}
file_put_contents(OUT, $code);
echo 'gen-wp-routes: wrote ' . substr_count($code, 'register_rest_route(') . " route registrations\n";

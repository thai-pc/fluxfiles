<?php
declare(strict_types=1);

/**
 * UiHtml::compact(): the served page loses comments and indentation and nothing else. Tags
 * (with every Alpine expression in their attributes) and raw-text elements stay byte for byte.
 */

$core = dirname(__DIR__, 2);
require $core . '/api/UiHtml.php';

use FluxFiles\UiHtml;

$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  \033[32m✓\033[0m {$name}\n"; }
    else { $fail++; echo "  \033[31m✗\033[0m {$name} {$detail}\n"; }
}
function same(string $name, string $in, string $want): void
{
    $got = UiHtml::compact($in);
    check($name, $got === $want, '→ ' . json_encode($got));
}

echo "what is dropped\n";
same('comments and indentation', "<div>\n    <!-- a note -->\n    <p>x</p>\n\n\t</div>", "<div>\n<p>x</p>\n</div>");
same('a multi-line comment holding tags', "<b></b><!--\n <script>x</script>\n --><i></i>", '<b></b><i></i>');
same('spaces on one line stay', '<b>a</b>  <b>b</b>', '<b>a</b>  <b>b</b>');
same('CRLF', "<p>\r\n  a\r\n</p>", "<p>\na\n</p>");

same('`<!-->` is a whole comment', 'a<!-->b<p>keep</p><!-- c -->d', 'ab<p>keep</p>d');
same('so is `<!--->`', 'a<!--->b<!-- c -->d', 'abd');
same('an unclosed comment stays', "a<!-- b\n  <p>", "a<!-- b\n<p>");
same('an unclosed script keeps the rest as written', "<b></b>\n  <script>\n  <!-- x -->\n  a", "<b></b>\n<script>\n  <!-- x -->\n  a");

echo "\nunclosed input stays linear\n";
foreach (['<script>', '<!--', '<textarea x>'] as $open) {
    $in = str_repeat($open . "\n  x", 20000);
    $t = microtime(true);
    $got = UiHtml::compact($in);
    $s = microtime(true) - $t;
    check("20k unclosed {$open}: under a second", $s < 1.0 && $got !== '', sprintf('took %.2f s', $s));
}

echo "\nwhat is kept byte for byte\n";
foreach ([
    'a multi-line attribute' => "<div x-data=\"{\n    a: `\n      x`,\n}\"\n     :class='{ on: a > 1 }'></div>",
    'comment markers in an attribute' => '<p title="<!-- no -->" data-x=\'a > b <!--\'></p>',
    'script' => "<script>\n    // <!-- not a comment -->\n    var a = '<p>';\n</script>",
    'style' => "<style>\n  a::after { content: '<!-- x -->'; }\n</style>",
    'textarea' => "<textarea x-model=\"m\">\n   two\n     lines <!-- text -->\n</textarea>",
    'pre' => "<pre>  a\n    b\n</pre>",
    'non-ASCII text' => "<p>\u{00A0}Đã xóa · сь …\u{00A0}</p>",
] as $name => $html) {
    same($name, $html, $html);
}
same('a comment right before a script', "<!-- x -->\n  <script>\n  a();\n</script>", "\n<script>\n  a();\n</script>");

echo "\nthe real page\n";
$page = (string) file_get_contents($core . '/public/index.html');
$out = UiHtml::compact($page);
// Every tag and raw-text element of the source, comments aside, in order and unchanged.
$tokens = static function (string $html): array {
    preg_match_all('~<!--.*?-->|<(script|style|textarea|pre)\b.*?</\1>|<[a-z/!](?:[^>"\']|"[^"]*"|\'[^\']*\')*>~si', $html, $m);
    return array_values(array_filter($m[0], static fn(string $t): bool => strpos($t, '<!--') !== 0));
};
check('every tag and script is unchanged', count($tokens($page)) > 500 && $tokens($page) === $tokens($out));
$text = static fn(string $html): string => (string) preg_replace('/\s+/', ' ', (string) preg_replace('/<!--.*?-->/s', '', $html));
check('the text differs in whitespace only', $text($page) === $text($out));
check('no comment left', strpos($out, '<!--') === false);
check('smaller', strlen($out) < strlen($page) * 0.8, strlen($out) . ' of ' . strlen($page));
// The lines the servers replace when they inject.
foreach (["window.__FM_LOCALE__ = window.__FM_LOCALE__ || { locale: 'en', dir: 'ltr', messages: {} };",
    '<html lang="en"', '</head>', '"../assets/fm.css"', '"../assets/fm.js"', '"../assets/vendor/alpine/alpine.min.js"'] as $needle) {
    check('still there: ' . substr($needle, 0, 40), strpos($out, $needle) !== false);
}

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);

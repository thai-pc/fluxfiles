<?php
/** A sealed image token (public share preview) carries no readable disk or path. */
require __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\ImageToken;

$secret = str_repeat('k', 32);
$fail = 0;
$check = static function (string $name, bool $ok) use (&$fail): void {
    echo ($ok ? '  PASS ' : '  FAIL ') . $name . "\n";
    $ok || $fail++;
};

$token = ImageToken::mint('local', 'users/42/a.png', 'share', 60, $secret, 1200, 0, null, false, null, null, true);
$body = (string) base64_decode(strtr(explode('.', $token)[1], '-_', '+/'));
$check('payload names neither the disk nor the path', strpos($body, 'users') === false && strpos($body, 'local') === false);
$v = ImageToken::verify($token, $secret);
$check('verify() returns them', $v['disk'] === 'local' && $v['path'] === 'users/42/a.png' && $v['fixed'] === true);

$plain = ImageToken::verify(ImageToken::mint('local', 'a.png', 'u', 60, $secret, 800), $secret);
$check('an ordinary token is unchanged', $plain['path'] === 'a.png' && $plain['fixed'] === false);

try {
    ImageToken::verify($token, str_repeat('z', 32));
    $check('another secret is refused', false);
} catch (\FluxFiles\ApiException $e) {
    $check('another secret is refused', $e->getHttpCode() === 403);
}
exit($fail > 0 ? 1 : 0);

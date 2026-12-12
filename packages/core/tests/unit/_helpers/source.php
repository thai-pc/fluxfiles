<?php

/**
 * Shared by the source-grep guards in tests/unit: a PHP file's code with every
 * comment removed (PHP tokenizer), so a needle that was merely commented out
 * ("// $this->access->assertNotSystem(...)") no longer satisfies the guard.
 * Lives in a subfolder so the `tests/unit/*.php` loop does not run it.
 */

declare(strict_types=1);

function fluxCodeOnly(string $file): string
{
    $out = '';
    foreach (token_get_all((string) file_get_contents($file)) as $t) {
        if (is_array($t)) {
            if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) {
                continue;
            }
            $out .= $t[1];
        } else {
            $out .= $t;
        }
    }
    return $out;
}

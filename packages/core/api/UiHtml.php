<?php

declare(strict_types=1);

namespace FluxFiles;

/**
 * Drops what public/index.html carries only for its authors: HTML comments and the
 * indentation between tags. Run it on the page before anything is injected into it.
 *
 * Tags are kept byte for byte, so an attribute value (every Alpine expression) is never
 * touched, and so is the content of script, style, textarea and pre. A run of whitespace
 * that holds a newline becomes one newline, which renders as the same single space.
 */
final class UiHtml
{
    // The attributes of a tag: quoted values are swallowed whole, so a `>` or `<!--`
    // inside one is not read as markup.
    private const ATTRS = '(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+';

    public static function compact(string $html): string
    {
        // What neither pass may look into: a raw-text element with its content, or one tag.
        $keep = '(?:<(script|style|textarea|pre)(?=[\s/>])' . self::ATTRS . '>.*?(?:</\1\s*+>|\z)'
            . '|<(?:[a-z/]|!(?!--))' . self::ATTRS . '>)(*SKIP)(*F)';
        // `<!-->` and `<!--->` are whole comments. A comment that is never closed stays, and
        // the search for its end is not repeated from every `<!--` after it.
        $out = preg_replace('~' . $keep . '|<!--(?:-?>|.*?(?:-->|\z(*SKIP)(*F)))~si', '', $html);
        if ($out !== null) {
            $out = preg_replace('~' . $keep . '|[ \t\r]*+\n[ \t\r\n]*+~si', "\n", $out);
        }
        // A PCRE limit was hit: the page as it is works too.
        return $out ?? $html;
    }
}

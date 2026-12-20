<?php

declare(strict_types=1);

namespace FluxFiles;

/**
 * The text fields of S3 user metadata (`x-amz-meta-fm-*`), to and from headers.
 *
 * S3 treats these headers as more than opaque bytes: AWS, R2 and LocalStack
 * decode an RFC 2047 encoded word on write, and answer any non-ASCII value as
 * one (AWS and LocalStack of the bytes read as Latin-1, so double encoded). What
 * core writes is therefore always printable ASCII that a store has no reason to
 * touch: the value itself, or `fm64:` + base64 of its UTF-8 when it is anything
 * else. Reading is then deterministic.
 *
 * Objects written by older versions still hold the store's encoded word, which
 * decode() and candidates() undo.
 *
 * @internal
 */
final class S3MetadataCodec
{
    private const PREFIX = 'fm64:';
    /** Longest text field kept in a header, in bytes before encoding. */
    private const FIELD_BYTES = 1024;
    /** AWS and MinIO refuse user metadata over 2 KB, keys included. */
    private const TOTAL_BYTES = 2048;
    /** Reserved for the header names and the value of `fm-cut`. */
    private const OVERHEAD_BYTES = 140;
    /** Metadata field => header name without the `fm-` prefix. */
    private const NAMES = ['title' => 'title', 'alt_text' => 'alt', 'caption' => 'caption', 'tags' => 'tags'];

    /** True unless the value can travel as a header exactly as it is. */
    public static function needsEncoding(string $value): bool
    {
        return $value !== ''
            && (preg_match('/^[\x21-\x7E]([\x20-\x7E]*[\x21-\x7E])?$/D', $value) !== 1
                || str_contains($value, '=?')
                || str_starts_with($value, self::PREFIX));
    }

    /**
     * The four text headers, sharing what the owner leaves of the 2 KB: short
     * fields stay whole, long ones are cut and named in `fm-cut`, so a read knows
     * to take the full value from the index.
     *
     * @return array<string,string>
     */
    public static function encode(array $data, string $ownerHeader): array
    {
        $values = [];
        $sizes = [];
        foreach (self::NAMES as $field => $name) {
            $values[$field] = mb_strcut((string) ($data[$field] ?? ''), 0, self::FIELD_BYTES, 'UTF-8');
            $sizes[$field] = strlen(self::header($values[$field]));
        }

        asort($sizes);
        $left = self::TOTAL_BYTES - self::OVERHEAD_BYTES - strlen($ownerHeader);
        $fields = count($sizes);
        foreach ($sizes as $field => $size) {
            $share = max(0, intdiv($left, $fields--));
            if ($size > $share) {
                $room = self::needsEncoding($values[$field])
                    ? intdiv(max(0, $share - strlen(self::PREFIX)), 4) * 3
                    : $share;
                // A trailing space would not survive as a plain header.
                $values[$field] = rtrim(mb_strcut($values[$field], 0, $room, 'UTF-8'), ' ');
                $size = strlen(self::header($values[$field]));
            }
            $left -= $size;
        }

        $headers = [];
        $cut = [];
        foreach (self::NAMES as $field => $name) {
            $headers['fm-' . $name] = self::header($values[$field]);
            if ($values[$field] !== (string) ($data[$field] ?? '')) {
                $cut[] = $name;
            }
        }
        $headers['fm-uploaded-by'] = $ownerHeader;
        if ($cut !== []) {
            $headers['fm-cut'] = implode(',', $cut);
        }
        return $headers;
    }

    /**
     * The text fields of an object's headers. $indexed returns the object's index
     * entry and is only called when a header holds a cut value.
     *
     * @param array<string,mixed> $meta S3 `Metadata`
     * @param callable():array    $indexed
     * @return array<string,?string>
     */
    public static function decode(array $meta, callable $indexed): array
    {
        $cut = explode(',', (string) ($meta['fm-cut'] ?? ''));
        $entry = null;
        $out = [];
        foreach (self::NAMES as $field => $name) {
            if (!isset($meta['fm-' . $name])) {
                $out[$field] = null;
                continue;
            }
            $raw = (string) $meta['fm-' . $name];
            $value = self::unmark($raw);
            $legacy = $value === null && (str_starts_with($raw, '=?') || self::words(self::utf8($raw)) !== []);
            if ($value === null) {
                $value = self::decodeLegacy(self::utf8($raw));
            }

            $flagged = in_array($name, $cut, true);
            // Older versions cut at FIELD_BYTES and left no flag.
            if ($flagged || strlen($value) >= self::FIELD_BYTES - 3) {
                $entry ??= $indexed();
                $full = $entry[$field] ?? null;
                if (is_string($full) && $full !== $value && ($flagged
                    ? str_starts_with($full, $value)
                    : mb_strcut($full, 0, self::FIELD_BYTES, 'UTF-8') === $value)) {
                    // Cut inside an encoded word, only the index has all of it.
                    $value = $legacy ? self::decodeLegacy($full) : $full;
                }
            }
            $out[$field] = $value;
        }
        return $out;
    }

    /**
     * True when a header holds only the start of an encoded word (an older
     * version cut it) and $decoded was completed from elsewhere. It must be
     * rewritten: once the index holds the decoded text, nothing completes it.
     */
    public static function mustRewrite(array $meta, array $decoded): bool
    {
        foreach (self::NAMES as $field => $name) {
            $raw = (string) ($meta['fm-' . $name] ?? '');
            if (str_starts_with($raw, '=?') && self::words($raw) === [] && ($decoded[$field] ?? null) !== $raw) {
                return true;
            }
        }
        return false;
    }

    /** An encoded word left by an older version, decoded; anything else unchanged. */
    public static function decodeLegacy(string $value): string
    {
        $candidates = self::words($value);
        return $candidates === [] ? $value : end($candidates);
    }

    /**
     * What a stored value could stand for if it is one of our encodings rather
     * than text a user typed. Empty for anything else.
     *
     * @return string[]
     */
    public static function candidates(string $value): array
    {
        $marked = self::unmark($value);
        return $marked !== null ? [$marked] : self::words($value);
    }

    /**
     * True when $value is the encoded form of $actual, the value the object's
     * headers hold: an older version handed the header out as text and it was
     * saved back. Text a user typed never matches, as its header decodes to
     * itself.
     *
     * @param mixed $value
     * @param mixed $actual
     */
    public static function isEchoOf($value, $actual): bool
    {
        return is_string($value) && is_string($actual) && $value !== $actual
            && in_array($actual, self::candidates($value), true);
    }

    private static function header(string $value): string
    {
        return self::needsEncoding($value) ? self::PREFIX . base64_encode($value) : $value;
    }

    /** The text behind a `fm64:` value, or null when this is not one we wrote. */
    private static function unmark(string $value): ?string
    {
        if (!str_starts_with($value, self::PREFIX)) {
            return null;
        }
        $text = base64_decode(substr($value, strlen(self::PREFIX)), true);
        return $text !== false && mb_check_encoding($text, 'UTF-8') && self::needsEncoding($text) ? $text : null;
    }

    /**
     * A value that is nothing but UTF-8 encoded words, decoded once and, when
     * that is Latin-1 mojibake of valid UTF-8, a second time (last entry).
     *
     * @return string[]
     */
    private static function words(string $value): array
    {
        $word = '=\?UTF-8\?([BQ])\?([^?\s]*)\?=';
        if (!str_contains($value, '=?') || preg_match('/' . $word . '/i', $value) !== 1) {
            return [];
        }
        // AWS S3 returns the whole value as encoded words; Cloudflare R2 (RFC 2047 per word) encodes only
        // the words that need it and leaves the ASCII ones in between ("Report =?utf-8?Q?Ti=E1=BA=BFng?= final").
        // So the value is a run of encoded words and plain ASCII tokens. The whitespace between two
        // encoded words is not text (RFC 2047 §6.2); everything else is kept. A plain token that is not
        // ASCII means this is somebody's text, not an encoding.
        preg_match_all('/=\?UTF-8\?[BQ]\?[^?\s]*\?=|\s+|\S+/i', $value, $found);
        $pieces = [];
        foreach ($found[0] as $t) {
            if (preg_match('/^' . $word . '$/i', $t, $m) === 1) {
                $pieces[] = ['enc', strtoupper($m[1]) === 'B'
                    ? (string) base64_decode($m[2])
                    : quoted_printable_decode(str_replace('_', ' ', $m[2]))];
            } elseif (preg_match('/^\s+$/', $t) === 1) {
                $pieces[] = ['ws', $t];
            } elseif (preg_match('/[^\x00-\x7F]/', $t) === 1) {
                return [];
            } else {
                $pieces[] = ['txt', $t];
            }
        }
        // A value that is more than encoded words is accepted only in the one shape a store emits: R2 writes
        // lowercase `=?utf-8?Q?...?=`. An uppercase or Base64 word next to plain text is someone typing an
        // example of an encoded word, and stays as typed.
        $mixed = in_array('txt', array_column($pieces, 0), true);
        if ($mixed && preg_match_all('/=\?UTF-8\?[BQ]\?[^?\s]*\?=/i', $value, $all) !== count(array_filter($all[0], static fn (string $w): bool => str_starts_with($w, '=?utf-8?Q?')))) {
            return [];
        }
        $bytes = '';
        foreach ($pieces as $n => [$kind, $text]) {
            if ($kind === 'ws' && ($pieces[$n - 1][0] ?? '') === 'enc' && ($pieces[$n + 1][0] ?? '') === 'enc') {
                continue;
            }
            $bytes .= $text;
        }
        $once = self::utf8($bytes);
        // A store never encodes pure ASCII: such a word is somebody's text.
        if (preg_match('/[^\x00-\x7F]/', $once) !== 1) {
            return [];
        }
        if (preg_match('/[^\x{00}-\x{FF}]/u', $once) === 1) {
            return [$once];
        }
        $twice = mb_convert_encoding($once, 'ISO-8859-1', 'UTF-8');
        if (!mb_check_encoding($twice, 'UTF-8')) {
            // Only a value cut by an older version may end in half a character.
            $whole = strlen($twice) === self::FIELD_BYTES
                ? (string) preg_replace('/[\xC2-\xF4][\x80-\xBF]{0,2}$/', '', $twice)
                : $twice;
            if (!mb_check_encoding($whole, 'UTF-8')) {
                return [$once];
            }
            $twice = $whole;
        }
        return [$once, $twice];
    }

    /**
     * Valid UTF-8 from a header. Objects written by old versions can end in half
     * a character, which is dropped; other invalid bytes are replaced.
     */
    public static function utf8(string $value): string
    {
        if (mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }
        $trimmed = (string) preg_replace('/[\xC2-\xF4][\x80-\xBF]{0,2}$/', '', $value);
        return mb_check_encoding($trimmed, 'UTF-8') ? $trimmed : mb_scrub($value, 'UTF-8');
    }
}

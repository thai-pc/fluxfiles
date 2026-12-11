<?php

declare(strict_types=1);

namespace FluxFiles;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON API exceptions: the field name travels in the JSON error envelope (error_params) and is never rendered as HTML

/**
 * The user-editable text fields of a file's metadata record (title, alt_text,
 * caption, tags): type-checked on the way in, tolerated on the way out.
 *
 * Every field is stored as text. The routes that write them used to copy the JSON
 * body as-is, so `"tags": ["a","b"]` landed in the sidecar/index as an array and
 * every later search on that disk hit "Array to string conversion". fromInput()
 * closes that on write; text() keeps search working over values that were stored
 * before the check existed (or written by an older adapter).
 */
final class MetadataFields
{
    public const TEXT = ['title', 'alt_text', 'caption', 'tags'];

    /**
     * The four text fields of a request body, checked. Each is a string or null
     * (null / absent = keep the stored value). `tags` also takes a list of strings,
     * joined with ", " — the form the UI writes. Anything else (a number, bool,
     * object, or a list holding a non-string) is a 422 invalid_metadata.
     *
     * @return array{title: ?string, alt_text: ?string, caption: ?string, tags: ?string}
     */
    public static function fromInput(array $body): array
    {
        $out = [];
        foreach (self::TEXT as $field) {
            $value = self::normalize($field, $body[$field] ?? null);
            if ($value === false) {
                throw new ApiException('Invalid metadata field', 422, 'invalid_metadata', ['field' => $field]);
            }
            $out[$field] = $value;
        }
        return $out;
    }

    /**
     * One field's value as it may be stored, or false when it may not be.
     */
    public static function normalize(string $field, mixed $value): string|null|false
    {
        if ($value === null || is_string($value)) {
            return $value;
        }
        if ($field === 'tags' && is_array($value) && array_is_list($value)) {
            $tags = [];
            foreach ($value as $tag) {
                if (!is_string($tag)) {
                    return false;
                }
                $tag = trim($tag);
                if ($tag !== '') {
                    $tags[] = $tag;
                }
            }
            return implode(', ', $tags);
        }
        return false;
    }

    /**
     * $data with any non-string text field turned into text (MetadataFields::text()).
     * The repositories run every save through this: the routes already refuse a bad
     * type, this covers any other caller (an older adapter, a module, a script).
     */
    public static function coerce(array $data): array
    {
        foreach (self::TEXT as $field) {
            if (isset($data[$field]) && !is_string($data[$field])) {
                $data[$field] = self::text($data[$field]);
            }
        }
        return $data;
    }

    /**
     * A stored value as searchable text, never a warning: scalars are cast, a
     * legacy list of tags is joined like the UI joins it, anything else is ''.
     */
    public static function text(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $v) {
                if (is_string($v) || is_int($v) || is_float($v)) {
                    $parts[] = (string) $v;
                }
            }
            return implode(', ', $parts);
        }
        return '';
    }
}

<?php

declare(strict_types=1);

namespace FluxFiles;

// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- operator configuration read from the environment/server (not user input); core is a WordPress-independent library

/**
 * Internationalization — load JSON translation files, resolve locale, interpolate variables.
 */
class I18n
{
    private array  $translations = [];
    private array  $fallback     = [];
    private string $locale;
    private string $langDir;

    /** The 16 shipped locales. */
    public const LOCALES = [
        'en', 'vi', 'zh', 'ja', 'ko', 'fr', 'de', 'es', 'ar', 'pt',
        'it', 'ru', 'th', 'hi', 'tr', 'nl',
    ];

    private const SUPPORTED = self::LOCALES;

    /**
     * The namespaces the UI page does not carry whole: namespace => the keys the page
     * needs at boot (menu labels, teasers, toasts raised before a panel was ever opened).
     * The rest arrives with the lazy chunk that uses it (`/api/fm/lang/{locale}?ns=`,
     * assets/src/lib/namespaces.js). Every other namespace is always sent whole, `error`
     * included. tests/unit/test-i18n-split.php fails when the UI sources and these two
     * lists disagree.
     */
    public const LAZY_NAMESPACES = [
        'aivision'   => ['title'],
        'ai_test'    => ['upload_failed'],
        'audit'      => ['title'],
        'backup'     => ['title'],
        'compliance' => ['title'],
        'doctor'     => ['title'],
        'editor'     => ['title'],
        'import'     => ['button', 'title'],
        'intake'     => ['pro_teaser', 'title'],
        'legal_hold' => ['badge_tooltip_admin', 'badge_tooltip_user', 'context_menu', 'title'],
        'license'    => [],
        'links'      => ['panel_title', 'pro_badge', 'pro_learn', 'pro_title'],
        'notify'     => [],
        'ocr'        => ['title'],
        'presign'    => [],
        'retention'  => [],
        'share'      => ['pro_teaser', 'title'],
        'trash'      => ['moved', 'title'],
        'usage'      => ['title'],
        'versions'   => ['pro_teaser', 'title'],
        'virus'      => ['scan_now', 'uploads_clean', 'uploads_scanned'],
        'watermark'  => [],
    ];

    /** @var array<string,self> */
    private static array $byLocale = [];

    /**
     * @param string|null $forceLocale configured locale (wins when supported)
     * @param string|null $queryLocale the request's ?lang= value, read by the caller (core never reads the query string itself)
     */
    public function __construct(string $langDir, ?string $forceLocale = null, ?string $queryLocale = null)
    {
        $this->langDir = rtrim($langDir, '/');
        $this->locale  = $this->resolve($forceLocale, $queryLocale);
        $this->load();
    }

    /**
     * Core's own strings in one of the 16 shipped locales, for text rendered outside a
     * UI request (e-mail notices). Never reads `?lang=`: an unknown locale is English.
     * Memoised per locale, so a sweep that renders many messages loads each file once.
     */
    public static function forLocale(string $locale): self
    {
        $code = strtolower(substr(trim($locale), 0, 2));
        if (!in_array($code, self::LOCALES, true)) {
            $code = 'en';
        }
        return self::$byLocale[$code] ??= new self(__DIR__ . '/../lang', $code);
    }

    /**
     * Get translated string with variable interpolation.
     *
     * @param string $key  Dot-notation key, e.g. "upload.drop_hint"
     * @param array  $vars Interpolation variables, e.g. ["count" => 5]
     */
    public function t(string $key, array $vars = []): string
    {
        $str = $this->get($key) ?? $this->getFallback($key) ?? $key;
        return $this->interpolate($str, $vars);
    }

    /**
     * Plural form: n==1 uses singular key, n>1 uses plural key.
     */
    public function tp(string $singularKey, string $pluralKey, int $n, array $vars = []): string
    {
        $key = $n === 1 ? $singularKey : $pluralKey;
        return $this->t($key, array_merge($vars, ['count' => $n]));
    }

    public function locale(): string
    {
        return $this->locale;
    }

    public function direction(): string
    {
        return $this->get('_meta.direction') ?? 'ltr';
    }

    public function name(): string
    {
        return $this->get('_meta.name') ?? $this->locale;
    }

    /**
     * Export all translations as JSON for injection into Alpine.js.
     */
    public function toJson(): string
    {
        return $this->encode($this->translations);
    }

    private function encode(array $messages): string
    {
        // HEX flags escape <, >, &, ', " as \uXXXX so the JSON is safe to embed
        // directly inside an inline <script> (can't break out with </script>).
        return json_encode(
            $messages,
            JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );
    }

    /**
     * The `ns` query value of `/api/fm/lang/{locale}`: comma-separated namespace names,
     * where `boot` stands for what the UI page carries. Null when it is anything else.
     * The names only ever select keys of a decoded locale file, never a path.
     *
     * @param mixed $raw
     * @return list<string>|null
     */
    public static function parseNs($raw): ?array
    {
        if (!is_string($raw) || strlen($raw) > 512 || !preg_match('/\A[a-z][a-z0-9_]{0,31}(,[a-z][a-z0-9_]{0,31}){0,63}\z/', $raw)) {
            return null;
        }
        return array_values(array_unique(explode(',', $raw)));
    }

    /**
     * Only the named namespaces (`boot` = the UI page's share), each with English under
     * any key the locale lacks. `_meta.partial` tells the UI that more can be asked for.
     * A name this version does not know is left out.
     *
     * @param list<string> $names
     * @return array<string,mixed>
     */
    public function subset(array $names): array
    {
        $all = array_replace_recursive($this->fallback, $this->translations);
        $out = [];
        if (in_array('boot', $names, true)) {
            foreach ($all as $ns => $strings) {
                if (!isset(self::LAZY_NAMESPACES[$ns])) {
                    $out[$ns] = $strings;
                } elseif (self::LAZY_NAMESPACES[$ns] !== []) {
                    $out[$ns] = array_intersect_key($strings, array_flip(self::LAZY_NAMESPACES[$ns]));
                }
            }
        }
        foreach ($names as $ns) {
            if ($ns !== '_meta' && isset($all[$ns])) {
                $out[$ns] = $all[$ns];
            }
        }
        // Locale and direction are never borrowed from English: a locale file without its own
        // is the requested code, left to right.
        $own = $this->translations['_meta'] ?? [];
        $out['_meta'] = [
            'locale'    => $own['locale'] ?? $this->locale,
            'direction' => $own['direction'] ?? 'ltr',
            'partial'   => true,
        ] + ($all['_meta'] ?? []);
        return $out;
    }

    /** toJson() for the UI page: the boot share only. */
    public function toBootJson(): string
    {
        return $this->encode($this->subset(['boot']));
    }

    // -------------------------------------------------------------------------
    // Locale resolution
    // -------------------------------------------------------------------------

    private function resolve(?string $force, ?string $queryLocale): string
    {
        // 1. Forced locale (from FM_CONFIG / constructor)
        if ($force !== null && $force !== '' && $this->isSupported($force)) {
            return $this->normalize($force);
        }

        // 2. URL query param ?lang= (passed in by the caller)
        if ($queryLocale !== null && $this->isSupported($queryLocale)) {
            return $this->normalize($queryLocale);
        }

        // 3. Default — explicit locale required, no auto-detect from browser
        return 'en';
    }

    // -------------------------------------------------------------------------
    // Loading
    // -------------------------------------------------------------------------

    private function load(): void
    {
        // Always load English as fallback
        $enPath = "{$this->langDir}/en.json";
        if (file_exists($enPath)) {
            $this->fallback = json_decode(file_get_contents($enPath), true) ?? [];
        }

        if ($this->locale === 'en') {
            $this->translations = $this->fallback;
            return;
        }

        $path = "{$this->langDir}/{$this->locale}.json";
        if (file_exists($path)) {
            $this->translations = json_decode(file_get_contents($path), true) ?? [];
        } else {
            $this->translations = $this->fallback;
            $this->locale = 'en';
        }
    }

    // -------------------------------------------------------------------------
    // Key resolution
    // -------------------------------------------------------------------------

    private function get(string $key): ?string
    {
        return $this->resolveKey($this->translations, $key);
    }

    private function getFallback(string $key): ?string
    {
        return $this->resolveKey($this->fallback, $key);
    }

    private function resolveKey(array $arr, string $key): ?string
    {
        $parts = explode('.', $key);
        $current = $arr;
        foreach ($parts as $part) {
            if (!is_array($current) || !array_key_exists($part, $current)) {
                return null;
            }
            $current = $current[$part];
        }
        return is_string($current) ? $current : null;
    }

    private function interpolate(string $str, array $vars): string
    {
        // One pass (strtr): a value that itself contains `{other}` (a stranger's filename
        // in an e-mail notice) is inserted literally, never expanded by a later key.
        $map = [];
        foreach ($vars as $k => $v) {
            $map['{' . $k . '}'] = (string) $v;
        }
        return $map === [] ? $str : strtr($str, $map);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function normalize(string $locale): string
    {
        return strtolower(explode('-', $locale)[0]);
    }

    private function isSupported(string $locale): bool
    {
        $code = $this->normalize($locale);
        // Locale codes are 2–5 lowercase letters. Reject anything else BEFORE the
        // file_exists() check so a crafted ?lang= (e.g. "../composer") cannot
        // traverse the lang dir and load an arbitrary .json into the page.
        if (!preg_match('/^[a-z]{2,5}$/', $code)) {
            return false;
        }
        return in_array($code, self::SUPPORTED, true)
            || file_exists("{$this->langDir}/{$code}.json");
    }
}

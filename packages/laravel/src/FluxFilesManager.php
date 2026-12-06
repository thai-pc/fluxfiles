<?php

declare(strict_types=1);

namespace FluxFiles\Laravel;

use FluxFiles\JwtCompat;
use Illuminate\Contracts\Auth\Authenticatable;

class FluxFilesManager
{
    /**
     * Generate a JWT token for FluxFiles.
     *
     * @param string|int|Authenticatable $user
     */
    public function token(
        $user,
        array $overrides = []
    ): string {
        $secret = config('fluxfiles.secret');

        if (empty($secret)) {
            throw new \RuntimeException('FLUXFILES_SECRET is not configured.');
        }

        $userId = $user instanceof Authenticatable
            ? (string) $user->getAuthIdentifier()
            : (string) $user;

        $defaults = config('fluxfiles.defaults');
        $now = time();

        // Role preset (DX sugar, docs/design/ACL-ROLE-PRESETS-DESIGN.md): resolved BEFORE
        // the base payload array, because `perms` already has an unconditional
        // default baked into that array below — a plain "set if absent" guard
        // running afterward would never fire for it.
        $roleDefaults = self::rolePreset(isset($overrides['role']) ? (string) $overrides['role'] : null);

        $payload = [
            'sub'         => $userId,
            'iat'         => $now,
            'exp'         => $now + ($overrides['ttl'] ?? $defaults['ttl']),
            'jti'         => bin2hex(random_bytes(12)),
            'perms'       => $overrides['perms'] ?? ($roleDefaults['perms'] ?? $defaults['perms']),
            'disks'       => $overrides['disks'] ?? $defaults['disks'],
            'prefix'      => $overrides['prefix'] ?? $defaults['prefix'],
            'max_upload'  => $overrides['max_upload'] ?? $defaults['max_upload'],
            'allowed_ext' => $overrides['allowed_ext'] ?? $defaults['allowed_ext'],
            'max_storage' => $overrides['max_storage'] ?? $defaults['max_storage'],
            'max_files'   => $overrides['max_files'] ?? $defaults['max_files'] ?? 0,
        ];

        if (array_key_exists('owner_only', $overrides) ? (bool) $overrides['owner_only'] : ($roleDefaults['owner_only'] ?? false)) {
            $payload['owner_only'] = true;
        }
        self::applyTenantOverrides($payload, $overrides, $roleDefaults);

        return JwtCompat::encode(self::sealWebhook($payload, (string) $secret), $secret);
    }

    /**
     * Copy the optional per-tenant override claims into a payload when present.
     * Keeps tokens lean (omitted keys inherit the server defaults).
     *
     * @param array<string,mixed> $payload
     * @param array<string,mixed> $overrides
     */
    /** @param array<string,mixed> $payload */
    private static function applyEditionPreset(array &$payload, ?string $edition): void
    {
        $presets = [
            'free'       => [],
            'pro'        => ['allow_optimize' => true, 'allow_share' => true, 'allow_intake' => true],
            'agency'     => ['allow_optimize' => true, 'allow_share' => true, 'allow_intake' => true],
            'studio'     => ['allow_optimize' => true, 'allow_share' => true, 'allow_intake' => true, 'allow_versioning' => true, 'allow_webhooks' => true, 'allow_ai_vision' => true, 'allow_ocr' => true],
            'enterprise' => ['allow_optimize' => true, 'allow_share' => true, 'allow_intake' => true, 'allow_versioning' => true, 'allow_webhooks' => true, 'allow_ai_vision' => true, 'allow_ocr' => true, 'allow_virus_scan' => true, 'allow_c2pa' => true, 'allow_backup' => true, 'allow_audit_export' => true, 'allow_dlp_scan' => true, 'allow_legal_hold' => true],
        ];
        foreach (self::pickPreset('edition', $edition, $presets) as $k => $v) {
            if (!array_key_exists($k, $payload)) {
                $payload[$k] = $v;
            }
        }
    }

    /**
     * Look up a role preset's raw claim map (DX sugar, docs/design/ACL-ROLE-PRESETS-DESIGN.md).
     * `role` never itself becomes a JWT claim — it only ever expands, at mint time,
     * into ordinary claims already decoded server-side. Mirrors core's
     * `fluxfiles_role_preset()` in packages/core/embed.php.
     *
     * @return array<string,mixed>
     */
    private static function rolePreset(?string $role): array
    {
        $presets = [
            'viewer'     => ['perms' => ['read'], 'owner_only' => true,
                              'allow_extract' => false, 'allow_chmod' => false],
            'editor'     => ['perms' => ['read', 'write'], 'owner_only' => true,
                              'allow_extract' => true, 'allow_chmod' => false],
            'admin'      => ['perms' => ['read', 'write', 'delete', 'audit'], 'owner_only' => false,
                              'allow_extract' => true, 'allow_chmod' => true, 'allow_code_edit' => true, 'show_hidden' => true],
            'superadmin' => ['perms' => ['read', 'write', 'delete', 'audit'], 'owner_only' => false,
                              'allow_extract' => true, 'allow_chmod' => true, 'allow_code_edit' => true, 'show_hidden' => true],
        ];

        return self::pickPreset('role', $role, $presets);
    }

    /**
     * Look up a role/edition preset by name (case-insensitive). An unknown or
     * typo'd name THROWS instead of silently minting a token without the intended
     * bundle — for `role` that used to fail OPEN to the config defaults (rwd), the
     * opposite of what a typo'd `'viewr'` meant. Empty/null = no preset. Mirrors
     * the Node SDK's resolvePreset().
     *
     * @param array<string,array<string,mixed>> $presets
     * @return array<string,mixed>
     */
    private static function pickPreset(string $kind, ?string $name, array $presets): array
    {
        if ($name === null || $name === '') {
            return [];
        }
        $key = strtolower($name);
        if (!array_key_exists($key, $presets)) {
            throw new \InvalidArgumentException(sprintf(
                'FluxFiles: unknown %s "%s" (valid: %s).',
                $kind,
                $name,
                implode(', ', array_keys($presets))
            ));
        }
        return $presets[$key];
    }

    /**
     * Seal the webhook HMAC key into `webhook_secret_enc` right before encoding (a JWT is
     * signed, not encrypted). Needs core >= 1.1.3; on an older core a supplied secret is
     * refused rather than ever being emitted in plaintext.
     */
    private static function sealWebhook(array $payload, string $secret): array
    {
        if (\method_exists(\FluxFiles\CredentialEncryptor::class, 'sealWebhookSecret')) {
            return \FluxFiles\CredentialEncryptor::sealWebhookSecret($payload, $secret);
        }
        if (isset($payload['webhook_secret']) && (string) $payload['webhook_secret'] !== '') {
            throw new \RuntimeException('webhook_secret requires fluxfiles/fluxfiles >= 1.1.3 (it is sealed into the token, never sent in plaintext). Upgrade core or drop webhook_secret.');
        }
        unset($payload['webhook_secret']);
        return $payload;
    }

    /**
     * Apply a role preset's default claims onto $payload. Only sets a claim when
     * it's not already present, so explicit overrides win. Deliberately excludes
     * `perms` and `owner_only` — both are already resolved earlier in token()/
     * tokenWithByob(), because unlike these claims they already have an
     * unconditional default baked into the base payload array and this guard
     * would never fire for them.
     *
     * @param array<string,mixed> $payload
     * @param array<string,mixed> $roleDefaults
     */
    private static function applyRolePreset(array &$payload, array $roleDefaults): void
    {
        foreach ($roleDefaults as $k => $v) {
            if ($k !== 'perms' && $k !== 'owner_only' && !array_key_exists($k, $payload)) {
                $payload[$k] = $v;
            }
        }
    }

    private static function applyTenantOverrides(array &$payload, array $overrides, array $roleDefaults = []): void
    {
        // Edition preset (DX sugar): default a tier's claims before explicit
        // overrides below (which still win). The license gates the actual code.
        self::applyEditionPreset($payload, isset($overrides['edition']) ? (string) $overrides['edition'] : null);
        // Role preset: the rest of the bundle (perms/owner_only already resolved by
        // the caller before applyTenantOverrides() ever runs — see token()/
        // tokenWithByob()). Reaches BYOB tokens too, matching this file's existing
        // edition-preset behavior (applyTenantOverrides() is shared by both, unlike
        // core's embed.php where the BYOB helper never calls the edition-preset
        // function at all) — a deliberate difference from core, not an oversight.
        self::applyRolePreset($payload, $roleDefaults);
        if (isset($overrides['ai_auto_tag'])) {
            $payload['ai_auto_tag'] = (bool) $overrides['ai_auto_tag'];
        }
        if (!empty($overrides['rate_read'])) {
            $payload['rate_read'] = (int) $overrides['rate_read'];
        }
        if (!empty($overrides['rate_write'])) {
            $payload['rate_write'] = (int) $overrides['rate_write'];
        }
        // Pass `variants` through as-is; the core re-sanitizes it on decode
        // (Claims::sanitizeVariants).
        if (is_array($overrides['variants'] ?? null) && $overrides['variants'] !== []) {
            $payload['variants'] = $overrides['variants'];
        }

        // URL-import claims (the core sanitizes/clamps these on decode). Forwarded
        // inline so token($user, ['allow_url_import' => true, …]) actually enables it.
        if (!empty($overrides['allow_url_import'])) {
            $payload['allow_url_import'] = true;
        }
        foreach (['max_import_mb', 'import_rate_limit', 'import_concurrency'] as $intClaim) {
            if (!empty($overrides[$intClaim])) {
                $payload[$intClaim] = (int) $overrides[$intClaim];
            }
        }
        if (!empty($overrides['import_path'])) {
            $payload['import_path'] = (string) $overrides['import_path'];
        }
        if (is_array($overrides['import_url_allowlist'] ?? null) && $overrides['import_url_allowlist'] !== []) {
            $payload['import_url_allowlist'] = array_values($overrides['import_url_allowlist']);
        }

        // Media-preview claims (the core sanitizes/clamps these on decode).
        if (array_key_exists('media_preview', $overrides)) {
            $payload['media_preview'] = (bool) $overrides['media_preview'];
        }
        foreach (['preview_url_ttl', 'max_preview_mb', 'stream_token_ttl'] as $mediaClaim) {
            if (!empty($overrides[$mediaClaim])) {
                $payload[$mediaClaim] = (int) $overrides[$mediaClaim];
            }
        }

        // On-demand WebP claims.
        if (array_key_exists('webp_enabled', $overrides)) {
            $payload['webp_enabled'] = (bool) $overrides['webp_enabled'];
        }
        foreach (['webp_max_width', 'webp_default_quality'] as $webpClaim) {
            if (!empty($overrides[$webpClaim])) {
                $payload[$webpClaim] = (int) $overrides[$webpClaim];
            }
        }
        // Responsive srcset (Claims sanitizes the ladder on decode).
        if (isset($overrides['srcset_widths']) && is_array($overrides['srcset_widths'])) {
            $payload['srcset_widths'] = array_values(array_map('intval', $overrides['srcset_widths']));
        }
        if (!empty($overrides['srcset_sizes'])) {
            $payload['srcset_sizes'] = (string) $overrides['srcset_sizes'];
        }

        // Download gate + watermark.
        if (array_key_exists('allow_download', $overrides)) {
            $payload['allow_download'] = (bool) $overrides['allow_download'];
        }
        if (array_key_exists('allow_chmod', $overrides)) {
            $payload['allow_chmod'] = (bool) $overrides['allow_chmod'];
        }
        if (array_key_exists('allow_code_edit', $overrides)) {
            $payload['allow_code_edit'] = (bool) $overrides['allow_code_edit'];
        }
        // PDF-tools + office embeds are pure UI (no core endpoint) → work in any mode.
        if (!empty($overrides['pdf_tools_url'])) {
            $payload['pdf_tools_url'] = (string) $overrides['pdf_tools_url'];
        }
        if (!empty($overrides['office_url'])) {
            $payload['office_url'] = (string) $overrides['office_url'];
        }
        if (!empty($overrides['esign_url'])) {
            $payload['esign_url'] = (string) $overrides['esign_url'];
        }
        // About dialog + light white-label (pure UI; the core sanitizes on decode).
        if (array_key_exists('about', $overrides)) {
            $payload['about'] = (bool) $overrides['about'];
        }
        foreach (['brand_name', 'brand_logo_url', 'accent_color'] as $brandClaim) {
            if (!empty($overrides[$brandClaim])) {
                $payload[$brandClaim] = (string) $overrides[$brandClaim];
            }
        }
        // Optional self-hosted PTY terminal URL (ttyd/gotty/wetty) — pure UI config,
        // works in any mode like pdf_tools_url/office_url/esign_url above.
        if (!empty($overrides['terminal_pty_url'])) {
            $payload['terminal_pty_url'] = (string) $overrides['terminal_pty_url'];
        }
        // Versioning now has routes in both modes (proxy: FluxFilesController's
        // versions()/versionsRestore() + the version-keeper hook wired in
        // fileManager(); standalone: index.php), so the gate claim — and its tuning
        // claims — forward unconditionally, matching allow_share/allow_intake above.
        if (array_key_exists('allow_versioning', $overrides)) {
            $payload['allow_versioning'] = (bool) $overrides['allow_versioning'];
        }
        // Versioning tuning claims (the core clamps these on decode; 0 = its default).
        foreach (['versioning_max', 'versioning_max_mb'] as $verClaim) {
            if (!empty($overrides[$verClaim])) {
                $payload[$verClaim] = (int) $overrides[$verClaim];
            }
        }
        // Audit export/purge now has routes in both modes (proxy: FluxFilesController's
        // auditExport()/auditPurge(); standalone: index.php), so the gate claim — and
        // its retention-days tuning claim — forward unconditionally, matching
        // allow_versioning above.
        if (array_key_exists('allow_audit_export', $overrides)) {
            $payload['allow_audit_export'] = (bool) $overrides['allow_audit_export'];
        }
        if (!empty($overrides['retention_rules']) && is_array($overrides['retention_rules'])) {
            $payload['retention_rules'] = array_values($overrides['retention_rules']);
        }
        if (array_key_exists('media_posters', $overrides)) {
            $payload['media_posters'] = (bool) $overrides['media_posters'];
        }
        if (array_key_exists('allow_presign_put', $overrides)) {
            $payload['allow_presign_put'] = (bool) $overrides['allow_presign_put'];
        }
        if (array_key_exists('allow_chunk_upload', $overrides)) {
            $payload['allow_chunk_upload'] = (bool) $overrides['allow_chunk_upload'];
        }
        if (array_key_exists('strip_exif', $overrides)) {
            $payload['strip_exif'] = (bool) $overrides['strip_exif'];
        }
        if (array_key_exists('audit_reads', $overrides)) {
            $payload['audit_reads'] = (bool) $overrides['audit_reads'];
        }
        if (!empty($overrides['audit_retention_days'])) {
            $payload['audit_retention_days'] = (int) $overrides['audit_retention_days'];
        }
        // AI Vision now has a proxy route too (FluxFilesController::aiVision(), see
        // routes/fluxfiles.php), so the gate claim forwards unconditionally, matching
        // allow_versioning/allow_audit_export above.
        if (array_key_exists('allow_ai_vision', $overrides)) {
            $payload['allow_ai_vision'] = (bool) $overrides['allow_ai_vision'];
        }
        // DLP / PII scan now has full proxy parity too (fileManager()'s setDlpScanner()
        // wiring + the chunk-route 409 checks), so the gate claim — and its tuning
        // claims — forward unconditionally, matching allow_versioning/allow_audit_export
        // above.
        if (array_key_exists('allow_dlp_scan', $overrides)) {
            $payload['allow_dlp_scan'] = (bool) $overrides['allow_dlp_scan'];
        }
        if (!empty($overrides['dlp_entity_types'])) {
            $payload['dlp_entity_types'] = (array) $overrides['dlp_entity_types'];
        }
        if (!empty($overrides['dlp_scan_extensions'])) {
            $payload['dlp_scan_extensions'] = (array) $overrides['dlp_scan_extensions'];
        }
        if (!empty($overrides['dlp_max_scan_kb'])) {
            $payload['dlp_max_scan_kb'] = (int) $overrides['dlp_max_scan_kb'];
        }
        if (!empty($overrides['dlp_min_score'])) {
            $payload['dlp_min_score'] = (float) $overrides['dlp_min_score'];
        }
        // Legal hold now has full proxy parity too (FluxFilesController's
        // hold()/holdRelease()/holdList()/holdStatus()), so the gate claim forwards
        // unconditionally, matching allow_versioning/allow_audit_export/allow_dlp_scan
        // above. Enforcement itself needs no claim — it's wired inside FileManager.
        if (array_key_exists('allow_legal_hold', $overrides)) {
            $payload['allow_legal_hold'] = (bool) $overrides['allow_legal_hold'];
        }
        // NOTE: SSO (FLUXFILES_SSO_*) is NOT a claim-forwarding concern at all — those
        // are pure server env vars that configure the standalone /public UI's own
        // login endpoint (/api/fm/sso/login|callback|exchange). They never travel
        // inside a JWT, so there is nothing for token()/tokenForUser() to forward here,
        // in either mode. SSO only applies to deployments with no host app minting
        // tokens in the first place.
        foreach (['allow_webhooks', 'allow_ocr', 'allow_virus_scan', 'allow_backup', 'allow_c2pa'] as $mc) {
            if (array_key_exists($mc, $overrides)) {
                $payload[$mc] = (bool) $overrides[$mc];
            }
        }
        // Share + Intake now have routes in both modes (proxy: FluxFilesController's
        // shareIntake()/publicLink() dispatchers; standalone: index.php), so the
        // gate claims — and the config that travels with them — forward
        // unconditionally, matching WordPress's FluxFilesPlugin.
        foreach (['allow_share', 'allow_intake'] as $mc) {
            if (array_key_exists($mc, $overrides)) {
                $payload[$mc] = (bool) $overrides[$mc];
            }
        }
        // Share landing config. Read by the module at create time and baked into the
        // share record, so these travel with `allow_share` (the core clamps the TTL
        // and drops a non-http(s) base URL on decode).
        if (!empty($overrides['share_url_ttl'])) {
            $payload['share_url_ttl'] = (int) $overrides['share_url_ttl'];
        }
        if (!empty($overrides['share_base_url'])) {
            $payload['share_base_url'] = (string) $overrides['share_base_url'];
        }
        if (array_key_exists('share_preview', $overrides)) {
            $payload['share_preview'] = (bool) $overrides['share_preview'];
        }
        if (array_key_exists('share_analytics', $overrides)) {
            $payload['share_analytics'] = (bool) $overrides['share_analytics'];
        }
        // Share landing branding — also baked into the share record at create time,
        // so a later token change never rewrites an already-published link. The core
        // drops a non-http(s) logo/link URL and clamps the colour on decode.
        foreach ([
            'share_brand_name', 'share_brand_logo_url',
            'share_brand_color', 'share_brand_link_url',
        ] as $brandClaim) {
            if (!empty($overrides[$brandClaim])) {
                $payload[$brandClaim] = (string) $overrides[$brandClaim];
            }
        }
        // Intake portal link base — the same role for `allow_intake`.
        if (!empty($overrides['intake_base_url'])) {
            $payload['intake_base_url'] = (string) $overrides['intake_base_url'];
        } elseif (!empty($payload['allow_intake'])) {
            // Default to the page this adapter serves (config('app.url'), a trusted base): an
            // Intake document request e-mails the portal link to the client, and the module
            // only trusts a configured base URL for that, never the request's Host header.
            // Same URL the controller already falls back to for the create response.
            $payload['intake_base_url'] = self::publicLinkUrl('intake.html');
        }
        if (array_key_exists('intake_analytics', $overrides)) {
            $payload['intake_analytics'] = (bool) $overrides['intake_analytics'];
        }
        // E-mail notices (Intake/Share modules): read on the operator token at portal/share
        // create and sealed into the record; the core validates and clamps them on decode.
        foreach (['notify_to', 'notify_recipient_domains', 'notify_events'] as $nk) {
            if (array_key_exists($nk, $overrides)) {
                $payload[$nk] = is_array($overrides[$nk]) ? array_values($overrides[$nk]) : (string) $overrides[$nk];
            }
        }
        foreach (['notify_locale', 'notify_from_name', 'notify_reply_to', 'notify_app_url', 'notify_timezone'] as $nk) {
            if (!empty($overrides[$nk])) {
                $payload[$nk] = (string) $overrides[$nk];
            }
        }
        if (empty($payload['notify_timezone']) && !empty($payload['notify_to'])) {
            // Notice times are written in the app's zone, not UTC (a per-token override wins).
            $payload['notify_timezone'] = (string) config('app.timezone', 'UTC');
        }
        if (array_key_exists('notify_batch_window', $overrides)) {
            $payload['notify_batch_window'] = (int) $overrides['notify_batch_window'];
        }
        foreach (['notify_include_names', 'intake_notify_receipt', 'intake_request_any_recipient'] as $nk) {
            if (array_key_exists($nk, $overrides)) {
                $payload[$nk] = (bool) $overrides[$nk];
            }
        }
        // Intake portal branding — mirrors share_brand_* above, same sanitizing on decode.
        foreach ([
            'intake_brand_name', 'intake_brand_logo_url',
            'intake_brand_color', 'intake_brand_link_url',
        ] as $brandClaim) {
            if (!empty($overrides[$brandClaim])) {
                $payload[$brandClaim] = (string) $overrides[$brandClaim];
            }
        }
        // Webhook config. Without a URL `allow_webhooks` is inert (the module has
        // nowhere to POST), so these travel with the gate claim. The core drops a
        // non-http(s) URL on decode; `webhook_secret` is sealed into
        // `webhook_secret_enc` at encode time (never plaintext); unset = the derived key.
        if (!empty($overrides['webhook_url'])) {
            $payload['webhook_url'] = (string) $overrides['webhook_url'];
        }
        if (!empty($overrides['webhook_events'])) {
            // Array or a comma-separated string (the core normalizes both), so a plain
            // config/text field works as well as a list.
            $payload['webhook_events'] = is_array($overrides['webhook_events'])
                ? array_values($overrides['webhook_events'])
                : (string) $overrides['webhook_events'];
        }
        // Plaintext here only until sealed into `webhook_secret_enc` just before the token is
        // encoded (sealWebhookSecret) — a JWT is signed, not encrypted.
        if (isset($overrides['webhook_secret']) && (string) $overrides['webhook_secret'] !== '') {
            $payload['webhook_secret'] = (string) $overrides['webhook_secret'];
        }
        if (array_key_exists('allow_optimize', $overrides)) {
            $payload['allow_optimize'] = (bool) $overrides['allow_optimize'];
        }
        if (array_key_exists('auto_optimize', $overrides)) {
            $payload['auto_optimize'] = (bool) $overrides['auto_optimize'];
        }
        if (!empty($overrides['optimize_quality'])) {
            $payload['optimize_quality'] = (int) $overrides['optimize_quality'];
        }
        if (array_key_exists('optimize_keep_original', $overrides)) {
            $payload['optimize_keep_original'] = (bool) $overrides['optimize_keep_original'];
        }
        if (!empty($overrides['optimize_max_mb'])) {
            $payload['optimize_max_mb'] = (int) $overrides['optimize_max_mb'];
        }
        if (isset($overrides['pdf_level'])
            && in_array($overrides['pdf_level'], ['screen', 'ebook', 'printer', 'prepress', 'default'], true)) {
            $payload['pdf_level'] = (string) $overrides['pdf_level'];
        }
        if (isset($overrides['upload_collision'])
            && in_array($overrides['upload_collision'], ['rename', 'overwrite', 'reject'], true)) {
            $payload['upload_collision'] = (string) $overrides['upload_collision'];
        }
        if (array_key_exists('show_hidden', $overrides)) {
            $payload['show_hidden'] = (bool) $overrides['show_hidden'];
        }
        if (array_key_exists('dedupe_uploads', $overrides)) {
            $payload['dedupe_uploads'] = (bool) $overrides['dedupe_uploads'];
        }
        if (array_key_exists('allow_zip', $overrides)) {
            $payload['allow_zip'] = (bool) $overrides['allow_zip'];
        }
        if (array_key_exists('allow_extract', $overrides)) {
            $payload['allow_extract'] = (bool) $overrides['allow_extract'];
        }
        foreach (['zip_max_mb', 'zip_max_files'] as $zipClaim) {
            if (!empty($overrides[$zipClaim])) {
                $payload[$zipClaim] = (int) $overrides[$zipClaim];
            }
        }
        // OVERLAY watermark (preview-time, served via /api/fm/img): the proxy's /img is
        // the shared core MediaEndpoint, which composites it, so it forwards in both modes.
        if (!empty($overrides['watermark_enabled'])) {
            $payload['watermark_enabled'] = true;
            foreach (['watermark_type', 'watermark_text', 'watermark_logo_path', 'watermark_position'] as $s) {
                if (!empty($overrides[$s])) {
                    $payload[$s] = (string) $overrides[$s];
                }
            }
            if (isset($overrides['watermark_opacity'])) {
                $payload['watermark_opacity'] = (float) $overrides['watermark_opacity'];
            }
            if (!empty($overrides['watermark_font_size'])) {
                $payload['watermark_font_size'] = (int) $overrides['watermark_font_size'];
            }
        }

        // Usage-dashboard claims.
        foreach ([
            'usage_cache_ttl', 'usage_warning_threshold', 'usage_critical_threshold',
            'usage_top_folders_count', 'usage_folder_depth',
        ] as $usageClaim) {
            if (isset($overrides[$usageClaim]) && $overrides[$usageClaim] !== '') {
                $payload[$usageClaim] = (int) $overrides[$usageClaim];
            }
        }

        // UI upsell hints for paid modules. Defaults to TRUE on decode, so only embed
        // it when explicitly set — an absent claim must keep inheriting that default.
        if (array_key_exists('pro_hints', $overrides)) {
            $payload['pro_hints'] = (bool) $overrides['pro_hints'];
        }

        // Generic escape hatch: any JWT claim by its raw snake_case name, e.g.
        // ['claims' => ['allow_optimize' => true, 'upload_collision' => 'overwrite']].
        // Merged last so explicit claims win; the core sanitizes on decode. The single
        // place to set claims without a dedicated override. See docs/reference/CONFIG.md.
        if (!empty($overrides['claims']) && is_array($overrides['claims'])) {
            foreach ($overrides['claims'] as $k => $v) {
                if ($v !== null) {
                    $payload[(string) $k] = $v;
                }
            }
        }
    }

    /**
     * Generate a token for the currently authenticated user: the per-user claims
     * resolver's policy (see claimsFor()) with $overrides merged on top.
     */
    public function tokenForUser(array $overrides = []): string
    {
        // Implicit mint: the resolver IS the per-user policy, and `$overrides` only
        // refine it. Without one the bare config defaults would apply (prefix '',
        // read/write/delete for every logged-in user), so refuse. For a deliberately
        // explicit token call FluxFiles::token($user, [...]) instead.
        if (!$this->hasClaimsResolver()) {
            throw self::resolverRequired();
        }
        return $this->tokenForResolvedUser($this->currentUser(), $overrides);
    }

    /**
     * tokenForUser() for views: null (and a server-side log line) instead of an
     * exception when no claims resolver is configured, so a template can render a
     * safe message rather than a 500 or — worse — a token. A resolver that throws
     * to refuse a user still propagates.
     */
    public function tokenForUserOrNull(array $overrides = []): ?string
    {
        try {
            return $this->tokenForUser($overrides);
        } catch (ClaimsResolverRequired $e) {
            error_log('FluxFiles: ' . $e->getMessage());
            return null;
        }
    }

    private static function resolverRequired(): ClaimsResolverRequired
    {
        return new ClaimsResolverRequired(
            'No token issued: configure fluxfiles.claims_resolver (or FluxFiles::resolveClaimsUsing()) '
            . 'so each user gets a scoped token, or mint one explicitly with FluxFiles::token($user, [...]). '
            . 'The config `defaults` are never applied to a signed-in user implicitly.'
        );
    }

    /**
     * token() for $user with the claims resolver's policy as the base layer and
     * $overrides on top. Every IMPLICIT mint path (component, directive, refresh
     * route, session fallback) goes through here, so none of them can hand out
     * the bare config defaults when the operator has a per-user policy.
     *
     * @param string|int|Authenticatable $user
     */
    public function tokenForResolvedUser($user, array $overrides = []): string
    {
        // No resolver: token() would fill perms/prefix/owner_only from the config
        // defaults whatever the overrides carry (a `locale` or `disks` override says
        // nothing about scope). Explicit mints go through token().
        if (!$this->hasClaimsResolver()) {
            throw self::resolverRequired();
        }
        return $this->token($user, self::mergeOverrides($this->claimsFor($user), $overrides));
    }

    /**
     * Register the per-user claims resolver at runtime (takes precedence over the
     * `fluxfiles.claims_resolver` config key). Unlike a closure in config, this
     * survives `php artisan config:cache`. Pass null to unregister.
     *
     * @param (callable(Authenticatable): array<string,mixed>)|null $resolver
     */
    public function resolveClaimsUsing(?callable $resolver): void
    {
        $this->claimsResolver = $resolver;
    }

    /** True when a per-user claims resolver is registered (runtime or config). */
    public function hasClaimsResolver(): bool
    {
        return $this->resolver() !== null;
    }

    /**
     * The resolver's overrides for $user ([] when none is registered). Fails
     * closed: a resolver that returns a non-array is a misconfiguration, not
     * "no restrictions".
     *
     * @param string|int|Authenticatable $user
     * @return array<string,mixed>
     */
    public function claimsFor($user): array
    {
        $resolver = $this->resolver();
        if ($resolver === null) {
            return [];
        }
        if (!$user instanceof Authenticatable) {
            throw new \RuntimeException('The FluxFiles claims resolver needs an authenticated user object, not an id.');
        }
        $claims = $resolver($user);
        if (!is_array($claims)) {
            throw new \RuntimeException('The FluxFiles claims resolver must return an array of token overrides.');
        }
        return $claims;
    }

    /**
     * A refresh ticket for the default `onTokenRefresh` hook: the overrides a page
     * rendered its token with, HMAC-signed and bound to $user, so `GET
     * /api/fm/token` re-mints the SAME scope instead of a broader one. Not a
     * credential — the refresh route still requires the Laravel session — and it
     * reveals nothing the JWT on the same page doesn't already carry.
     *
     * @param string|int|Authenticatable $user
     */
    public function refreshTicket($user, array $overrides = []): string
    {
        $body = self::b64url((string) json_encode([
            'sub' => self::userId($user),
            'exp' => time() + max(60, (int) config('fluxfiles.refresh_ticket_ttl', 43200)),
            'o'   => $overrides,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return $body . '.' . self::b64url(hash_hmac('sha256', $body, $this->ticketKey(), true));
    }

    /** refreshTicket() for the currently authenticated user. */
    public function refreshTicketForUser(array $overrides = []): string
    {
        return $this->refreshTicket($this->currentUser(), $overrides);
    }

    /**
     * Verify a refresh ticket for $user and return the overrides it carries.
     * Throws on a bad signature, an expired ticket, or one issued to another user.
     *
     * @param string|int|Authenticatable $user
     * @return array<string,mixed>
     */
    public function verifyRefreshTicket($user, string $ticket): array
    {
        $parts = explode('.', $ticket);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw new \RuntimeException('Malformed refresh ticket.');
        }
        $mac = self::b64url(hash_hmac('sha256', $parts[0], $this->ticketKey(), true));
        if (!hash_equals($mac, $parts[1])) {
            throw new \RuntimeException('Invalid refresh ticket signature.');
        }
        $json = base64_decode(strtr($parts[0], '-_', '+/'), true);
        $data = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($data) || !is_array($data['o'] ?? null)) {
            throw new \RuntimeException('Malformed refresh ticket.');
        }
        if ((int) ($data['exp'] ?? 0) < time()) {
            throw new \RuntimeException('Refresh ticket expired.');
        }
        if (!hash_equals(self::userId($user), (string) ($data['sub'] ?? ''))) {
            throw new \RuntimeException('Refresh ticket was issued to another user.');
        }
        return $data['o'];
    }

    /** @var (callable(Authenticatable): array<string,mixed>)|null */
    private $claimsResolver = null;

    /** The registered resolver as a callable, or null. Runtime registration wins over config. */
    private function resolver(): ?callable
    {
        if ($this->claimsResolver !== null) {
            return $this->claimsResolver;
        }
        $cfg = config('fluxfiles.claims_resolver');
        if ($cfg === null || $cfg === '' || $cfg === false) {
            return null;
        }
        if (is_string($cfg) && class_exists($cfg)) {
            $obj = function_exists('app') ? app($cfg) : new $cfg();
            if ($obj instanceof ClaimsResolver) {
                return [$obj, 'resolve'];
            }
            if (is_callable($obj)) {
                return $obj;
            }
            throw new \RuntimeException("fluxfiles.claims_resolver class {$cfg} must implement " . ClaimsResolver::class . ' or be invokable.');
        }
        if (is_callable($cfg)) {
            return $cfg;
        }
        // Misconfigured is not "no resolver": falling back to the config defaults
        // here would re-open exactly the hole the resolver exists to close.
        throw new \RuntimeException('fluxfiles.claims_resolver must be a class name, an invokable or a callable.');
    }

    /**
     * Resolver policy + explicit overrides. Shallow, except the `claims` escape
     * hatch, whose maps are merged so an override can't silently drop a claim the
     * resolver set there.
     *
     * @param array<string,mixed> $base
     * @param array<string,mixed> $top
     * @return array<string,mixed>
     */
    private static function mergeOverrides(array $base, array $top): array
    {
        $merged = array_replace($base, $top);
        if (is_array($base['claims'] ?? null) && is_array($top['claims'] ?? null)) {
            $merged['claims'] = array_replace($base['claims'], $top['claims']);
        }
        return $merged;
    }

    private function currentUser(): Authenticatable
    {
        $user = auth()->user();
        if (!$user) {
            throw new \RuntimeException('No authenticated user.');
        }
        return $user;
    }

    /** @param string|int|Authenticatable $user */
    private static function userId($user): string
    {
        return $user instanceof Authenticatable ? (string) $user->getAuthIdentifier() : (string) $user;
    }

    /** Ticket MAC key, derived so it can never be confused with the JWT signing key. */
    private function ticketKey(): string
    {
        $secret = (string) config('fluxfiles.secret');
        if ($secret === '') {
            throw new \RuntimeException('FLUXFILES_SECRET is not configured.');
        }
        return hash_hmac('sha256', 'fluxfiles/laravel/refresh-ticket/v2', $secret, true);
    }

    private static function b64url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /**
     * Generate a BYOB (Bring Your Own Bucket) token.
     *
     * @param string|int|Authenticatable $user
     * @param array $byobDisks Map of disk name => S3 config array
     * @param array $overrides Optional overrides (perms, prefix, ttl, etc.)
     */
    public function tokenWithByob(
        $user,
        array $byobDisks,
        array $overrides = []
    ): string {
        $secret = config('fluxfiles.secret');

        if (empty($secret)) {
            throw new \RuntimeException('FLUXFILES_SECRET is not configured.');
        }

        $userId = $user instanceof Authenticatable
            ? (string) $user->getAuthIdentifier()
            : (string) $user;

        $defaults = config('fluxfiles.defaults');
        $now = time();

        // Encrypt BYOB disk configs
        $encryptedDisks = [];
        foreach ($byobDisks as $name => $config) {
            \FluxFiles\CredentialEncryptor::validate($name, $config);
            $encryptedDisks[$name] = \FluxFiles\CredentialEncryptor::encrypt($config, $secret);
        }

        // Merge server disks + BYOB disk names
        $serverDisks = $overrides['disks'] ?? $defaults['disks'];
        $allDisks = array_merge($serverDisks, array_keys($byobDisks));

        // Role preset — see the identical early-resolution note in token() above.
        $roleDefaults = self::rolePreset(isset($overrides['role']) ? (string) $overrides['role'] : null);

        $payload = [
            'sub'         => $userId,
            'iat'         => $now,
            'exp'         => $now + ($overrides['ttl'] ?? 1800), // shorter TTL for BYOB
            'jti'         => bin2hex(random_bytes(12)),
            'perms'       => $overrides['perms'] ?? ($roleDefaults['perms'] ?? $defaults['perms']),
            'disks'       => $allDisks,
            'prefix'      => $overrides['prefix'] ?? $defaults['prefix'],
            'max_upload'  => $overrides['max_upload'] ?? $defaults['max_upload'],
            'allowed_ext' => $overrides['allowed_ext'] ?? $defaults['allowed_ext'],
            'max_storage' => $overrides['max_storage'] ?? $defaults['max_storage'],
            'max_files'   => $overrides['max_files'] ?? $defaults['max_files'] ?? 0,
            'byob_disks'  => $encryptedDisks,
        ];

        if (array_key_exists('owner_only', $overrides) ? (bool) $overrides['owner_only'] : ($roleDefaults['owner_only'] ?? false)) {
            $payload['owner_only'] = true;
        }
        self::applyTenantOverrides($payload, $overrides, $roleDefaults);

        return JwtCompat::encode(self::sealWebhook($payload, (string) $secret), $secret);
    }

    /**
     * Get the FluxFiles endpoint URL.
     */
    public function endpoint(): string
    {
        $mode = config('fluxfiles.mode');

        if ($mode === 'standalone') {
            return rtrim(config('fluxfiles.endpoint'), '/');
        }

        // Proxy mode: derive from app URL + route prefix
        return rtrim(config('app.url'), '/');
    }

    /**
     * Get the iframe source URL.
     */
    public function iframeSrc(): string
    {
        return $this->endpoint() . '/public/index.html';
    }

    /**
     * Get the SDK script URL.
     */
    public function sdkUrl(): string
    {
        return $this->endpoint() . '/fluxfiles.js';
    }

    /**
     * License status/edition/enforcement summary, for use outside a request
     * context (e.g. a scheduled Artisan command or a host app's own admin
     * panel) where `FluxFilesController::license()`'s `GET /api/fm/license`
     * route can't be called — that route requires a `Claims` object built
     * from an authenticated HTTP request, which doesn't exist here.
     *
     * This is a direct in-process call, not an HTTP proxy of that route.
     * Core is a regular Composer dependency of this package in BOTH
     * `proxy` and `standalone` `config('fluxfiles.mode')`, so
     * `\FluxFiles\LicenseManager` is always available class-side — unlike
     * endpoint()/iframeSrc() above, this method needs no mode branching.
     *
     * @return array{edition:string,status:string,enforcement:string,modules:array<int,string>,expires:?int,days_left:?int,updates_allowed:bool}
     */
    public function licenseInfo(): array
    {
        return \FluxFiles\LicenseManager::fromEnv()->info();
    }

    /**
     * Put the FLUXFILES_* server env captured in `fluxfiles.server_env` back into
     * $_ENV for every key the real environment does not already carry. Core and the
     * paid modules read their settings (license, engine endpoints, kill switches)
     * from $_ENV/getenv(), which `php artisan config:cache` empties of anything that
     * only lived in .env. Never overwrites a value that is already set, never
     * touches a non-FLUXFILES_ key. Returns how many keys it filled.
     *
     * @param array<mixed,mixed> $captured
     */
    public static function seedServerEnv(array $captured): int
    {
        $filled = 0;
        foreach ($captured as $key => $value) {
            if (!is_string($key) || strncmp($key, 'FLUXFILES_', 10) !== 0 || !is_scalar($value)) {
                continue;
            }
            if (array_key_exists($key, $_ENV) || getenv($key) !== false) {
                continue;
            }
            $_ENV[$key] = (string) $value;
            $filled++;
        }
        return $filled;
    }

    /**
     * The public URL of a bundled recipient page (share.html / intake.html), with
     * the one-shot token attached. Served from this app's own site root by
     * FluxFilesController::publicPage() (registered outside the FluxFilesAuth
     * group), mirroring WordPress's FluxFilesPlugin::publicLinkUrl().
     */
    public static function publicLinkUrl(string $page, string $token = ''): string
    {
        $base = rtrim(config('app.url'), '/') . '/public/' . $page;

        // Token omitted = the BASE url, which is what the *_base_url claims carry:
        // the module appends `&token=…` itself, so a base that already had one
        // would produce two and resolve the wrong (first) value.
        return $token !== '' ? $base . '?token=' . urlencode($token) : $base;
    }
}

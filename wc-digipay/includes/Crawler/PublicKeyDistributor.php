<?php

declare(strict_types=1);

namespace DigiPay\Crawler;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Fetches DigiPay's published Ed25519 public key set (the JWKS-style document from
 * ADR-0007 §1) and caches it locally so a rotated key is trusted here without a plugin
 * update. The cached keys are merged into {@see TokenValidator} via the
 * `wc_dp_crawler_public_keys` filter, alongside the shipped default key.
 *
 * Fail-static: a failed or invalid fetch leaves the last good cached set untouched — the
 * plugin never loses the keys it already trusts, and never trusts an unverifiable key.
 */
class PublicKeyDistributor
{
    /** Cached kid => base64(raw 32-byte public key) map, refreshed from DigiPay. */
    public const CACHE_OPTION = 'wc_dp_crawler_public_keys_cache';

    /** Unix time of the last successful/attempted fetch, for throttling. */
    public const CHECKED_OPTION = 'wc_dp_crawler_public_keys_checked_at';

    /** Header carrying the root-key Ed25519 signature of the key-set body (ADR-0007 §2). */
    public const SIGNATURE_HEADER = 'X-DigiPay-Keyset-Signature';

    /** Minimum seconds between fetches (WP-cron fires on traffic; this throttles it). */
    private const REFRESH_INTERVAL = 6 * HOUR_IN_SECONDS;

    public function register_hooks(): void
    {
        add_filter('wc_dp_crawler_public_keys', [$this, 'inject_cached_keys']);
        add_action('init', [$this, 'maybe_refresh']);

        if (defined('WC_DP_PLUGIN_FILE')) {
            register_activation_hook(WC_DP_PLUGIN_FILE, [$this, 'refresh']);
        }
    }

    /**
     * Merge the cached distributed keys into the verifier's key map. Cached entries win
     * on kid collision; the shipped default (kid '') survives unless explicitly replaced.
     *
     * @param array<string, string> $keys
     * @return array<string, string>
     */
    public function inject_cached_keys(array $keys): array
    {
        $cached = get_option(self::CACHE_OPTION, []);

        return self::mergeKeys($keys, is_array($cached) ? $cached : []);
    }

    /** Throttled refresh, safe to call on every request (only runs in admin/cron). */
    public function maybe_refresh(): void
    {
        if (!is_admin() && !wp_doing_cron()) {
            return;
        }
        $last = (int) get_option(self::CHECKED_OPTION, 0);
        if ($last > 0 && (time() - $last) < self::REFRESH_INTERVAL) {
            return;
        }
        $this->refresh();
    }

    /** Fetch the key set and, only on success, replace the cache (fail-static otherwise). */
    public function refresh(): void
    {
        update_option(self::CHECKED_OPTION, time(), false);

        $url = defined('WC_DP_CRAWLER_KEYS_URL') ? (string) WC_DP_CRAWLER_KEYS_URL : '';
        if ($url === '') {
            return;
        }

        $response = wp_remote_get($url, ['timeout' => 5]);
        if (is_wp_error($response)) {
            Log::error('key-set fetch failed', ['url' => $url, 'error' => $response->get_error_message()]);

            return;
        }
        $status = (int) wp_remote_retrieve_response_code($response);
        if ($status < 200 || $status >= 300) {
            // A 404 before the backend is live is expected (fail-static keeps the shipped key).
            Log::warning('key-set fetch non-2xx', ['url' => $url, 'status' => $status]);

            return;
        }

        $body = (string) wp_remote_retrieve_body($response);

        // Defence-in-depth (ADR-0007 §2): when root keys are pinned, only trust a key set
        // whose body carries a valid signature from ONE of them — a hijacked endpoint
        // cannot inject keys. When none are pinned, fall back to HTTPS-only.
        $rootKeys = self::rootKeys();
        if ($rootKeys !== []) {
            $signature = wp_remote_retrieve_header($response, strtolower(self::SIGNATURE_HEADER));
            if (!self::verifySignatureAny($body, is_string($signature) ? $signature : '', $rootKeys)) {
                Log::error('key-set signature rejected', ['url' => $url]);

                return; // unsigned or tampered key set — reject, keep the cached keys
            }
        }

        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            Log::warning('key-set body is not valid JSON', ['url' => $url]);

            return;
        }
        $keys = self::parseKeySet($decoded);
        if ($keys === []) {
            Log::warning('key-set contained no valid keys', ['url' => $url]);

            return; // never blank the cache from an empty/garbled document
        }

        update_option(self::CACHE_OPTION, $keys, false);
        Log::info('key set fetched & cached', ['url' => $url, 'status' => $status, 'keys' => count($keys), 'kids' => implode(',', array_keys($keys))]);
    }

    /**
     * Parse the published document into a kid => base64 map, dropping malformed entries.
     * Pure/testable.
     *
     * @param array<mixed> $document
     * @return array<string, string>
     */
    public static function parseKeySet(array $document): array
    {
        $entries = isset($document['keys']) && is_array($document['keys']) ? $document['keys'] : [];
        $keys = [];
        foreach ($entries as $entry) {
            if (!is_array($entry) || !isset($entry['key']) || !is_string($entry['key'])) {
                continue;
            }
            $kid = isset($entry['kid']) && is_string($entry['kid']) ? $entry['kid'] : '';
            $raw = base64_decode($entry['key'], true);
            if ($raw === false || strlen($raw) !== 32) {
                continue; // not a valid Ed25519 public key
            }
            $keys[$kid] = $entry['key'];
        }

        return $keys;
    }

    /**
     * Merge cached keys over the existing map (cached wins on kid collision). Pure/testable.
     *
     * @param array<string, string> $existing
     * @param array<string, string> $cached
     * @return array<string, string>
     */
    public static function mergeKeys(array $existing, array $cached): array
    {
        return array_merge($existing, $cached);
    }

    /**
     * The pinned root public keys (comma-separated constant, plus the
     * `wc_dp_crawler_keyset_root_keys` filter for programmatic extension), trimmed and
     * de-duplicated. Empty means signature enforcement is off (HTTPS-only).
     *
     * @return list<string>
     */
    public static function rootKeys(): array
    {
        $raw = defined('WC_DP_CRAWLER_KEYSET_ROOT_PUBLIC_KEY') ? (string) WC_DP_CRAWLER_KEYSET_ROOT_PUBLIC_KEY : '';
        $keys = array_filter(array_map('trim', explode(',', $raw)), static fn ($k) => $k !== '');
        if (function_exists('apply_filters')) {
            $filtered = apply_filters('wc_dp_crawler_keyset_root_keys', array_values($keys));
            $keys = is_array($filtered) ? $filtered : $keys;
        }

        return array_values(array_unique(array_filter(array_map('strval', $keys), static fn ($k) => $k !== '')));
    }

    /**
     * True when the signature verifies against ANY of the pinned root keys. Pure/testable.
     *
     * @param list<string> $rootPublicKeysB64
     */
    public static function verifySignatureAny(string $body, string $signatureB64, array $rootPublicKeysB64): bool
    {
        foreach ($rootPublicKeysB64 as $rootPublicKeyB64) {
            if (self::verifySignature($body, $signatureB64, (string) $rootPublicKeyB64)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Verify a detached Ed25519 signature over the raw key-set body against one pinned
     * root public key. Fails closed: missing signature, wrong sizes, or no libsodium all
     * return false. Pure/testable.
     */
    public static function verifySignature(string $body, string $signatureB64, string $rootPublicKeyB64): bool
    {
        if ($signatureB64 === '' || !function_exists('sodium_crypto_sign_verify_detached')) {
            return false;
        }
        $signature = base64_decode($signatureB64, true);
        $publicKey = base64_decode($rootPublicKeyB64, true);
        if ($signature === false || $publicKey === false
            || strlen($signature) !== 64 || strlen($publicKey) !== 32) {
            return false;
        }

        return sodium_crypto_sign_verify_detached($signature, $body, $publicKey);
    }
}

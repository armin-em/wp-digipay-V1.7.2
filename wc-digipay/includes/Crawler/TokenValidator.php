<?php

declare(strict_types=1);

namespace DigiPay\Crawler;

use WP_Error;
use WP_REST_Request;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * WordPress-facing adapter around {@see JwtVerifier}.
 *
 * Suitable as a REST `permission_callback`: reads the DigiPay token from the
 * request header, verifies it against this shop's domain, and returns either
 * `true` or a `WP_Error` with an appropriate HTTP status.
 */
class TokenValidator
{
    public const TOKEN_HEADER = 'X-DigiPay-Token';

    private JwtVerifier $verifier;

    public function __construct(?JwtVerifier $verifier = null)
    {
        $this->verifier = $verifier ?? new JwtVerifier(self::getPublicKeys());
    }

    /**
     * REST permission callback.
     *
     * @return true|WP_Error
     */
    public function validate_token(WP_REST_Request $request)
    {
        $token = $request->get_header(self::TOKEN_HEADER);
        if (!is_string($token) || trim($token) === '') {
            return new WP_Error(
                'missing_token',
                self::TOKEN_HEADER . ' header is required',
                ['status' => 401]
            );
        }

        try {
            $this->verifier->verify(trim($token), self::currentAudience());

            return true;
        } catch (JwtException $e) {
            return new WP_Error(
                $e->getErrorCode(),
                $e->getMessage(),
                ['status' => self::statusForError($e->getErrorCode())]
            );
        }
    }

    /**
     * The audience this shop expects: host (plus port when non-standard).
     */
    public static function currentAudience(): string
    {
        $home = function_exists('home_url') ? home_url() : '';
        $host = parse_url($home, PHP_URL_HOST) ?: '';
        $port = parse_url($home, PHP_URL_PORT);

        if ($port && !in_array((int) $port, [80, 443], true)) {
            $host .= ':' . $port;
        }

        return $host;
    }

    /**
     * Public verification keys, keyed by `kid` ('' is the default key).
     *
     * Precedence: the `wc_dp_crawler_public_key` option overrides the
     * `WC_DP_CRAWLER_PUBLIC_KEY` constant; the `wc_dp_crawler_public_keys`
     * filter can add rotation keys keyed by kid.
     *
     * @return array<string, string>
     */
    private static function getPublicKeys(): array
    {
        $default = defined('WC_DP_CRAWLER_PUBLIC_KEY') ? (string) WC_DP_CRAWLER_PUBLIC_KEY : '';

        $option = function_exists('get_option') ? get_option('wc_dp_crawler_public_key', '') : '';
        if (is_string($option) && $option !== '') {
            $default = $option;
        }

        $keys = [];
        if ($default !== '') {
            $keys[''] = $default;
        }

        if (function_exists('apply_filters')) {
            $keys = apply_filters('wc_dp_crawler_public_keys', $keys);
        }

        return is_array($keys) ? $keys : [];
    }

    private static function statusForError(string $errorCode): int
    {
        return $errorCode === 'crypto_unavailable' ? 500 : 401;
    }

    /**
     * Describe the configured public keys for diagnostics, without ever
     * exposing the raw key material. Returns, per key label, whether it is a
     * valid 32-byte Ed25519 key and a short fingerprint.
     *
     * @return array<string, array{valid: bool, fingerprint: ?string}>
     */
    public static function describePublicKeys(): array
    {
        $described = [];
        foreach (self::getPublicKeys() as $kid => $base64) {
            $raw = is_string($base64) ? base64_decode($base64, true) : false;
            $valid = $raw !== false && strlen($raw) === 32;
            $described[$kid === '' ? 'default' : $kid] = [
                'valid' => $valid,
                'fingerprint' => $valid ? substr(hash('sha256', $raw), 0, 16) : null,
            ];
        }

        return $described;
    }
}

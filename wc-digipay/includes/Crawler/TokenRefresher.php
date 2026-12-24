<?php

declare(strict_types=1);

namespace DigiPay\Crawler;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Keeps the DigiPay access token used for crawler pushes fresh, so a released
 * plugin stays useful for a long time without a new version — even on shops
 * that rarely take payments (where the payment flow would otherwise be the only
 * thing refreshing the token).
 *
 * Design constraints (why this is careful):
 *  - The access/refresh tokens are SHARED state OWNED by the payment gateway,
 *    and DigiPay ROTATES the refresh token on every refresh. So we do NOT write a
 *    second, independent refresh implementation: we reuse {@see \DPGateway} (the
 *    single rotation owner) and persist through the same option the payment side
 *    reads (`woocommerce_WCDigiPay_settings`).
 *  - We refresh PROACTIVELY based on the token's own `exp`, not by reacting to a
 *    401. That way a `401 "required scope"` (a fresh token that simply lacks the
 *    inventory-tracker authority) does NOT trigger a pointless refresh — only an
 *    actually-expired token does.
 *  - A short transient lock prevents concurrent WP-Cron pushes (or a concurrent
 *    payment) from double-refreshing and clobbering each other's rotated token.
 */
class TokenRefresher
{
    /** Mutex so only one refresh runs at a time; others reuse the stored token. */
    private const LOCK_TRANSIENT = 'wc_dp_crawler_token_lock';

    /** Refresh when the token expires within this many seconds (clock-skew margin). */
    private const EXPIRY_SKEW_SECONDS = 60;

    private const SETTINGS_OPTION = 'woocommerce_WCDigiPay_settings';

    /**
     * Return an access token that is fresh if we can make it so. Reads the token the
     * payment gateway stores; if it is a JWT that is expired (or about to), refreshes
     * via the shared gateway and returns the new one. Never throws — on any failure it
     * falls back to whatever is stored (best-effort, like the rest of the crawler).
     */
    public static function freshAccessToken(): string
    {
        $settings = get_option(self::SETTINGS_OPTION, []);
        $token = is_array($settings) ? (string) ($settings['access_token'] ?? '') : '';

        // Nothing to do for an empty token, or one we can't reason about (opaque /
        // non-JWT, e.g. a local dummy), or one that is still valid.
        if ($token === '' || !self::isExpired($token)) {
            return $token;
        }

        $refreshed = self::refresh(is_array($settings) ? $settings : []);

        return $refreshed !== '' ? $refreshed : $token;
    }

    /**
     * Whether a JWT is expired or within the skew margin of expiring. Pure and testable.
     * A token we cannot parse (not a 3-part JWT, or no `exp`) is treated as NOT expired,
     * so we never refresh something we can't reason about.
     */
    public static function isExpired(string $jwt): bool
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return false;
        }
        $payload = json_decode(self::base64UrlDecode($parts[1]), true);
        if (!is_array($payload) || !isset($payload['exp'])) {
            return false;
        }

        return (int) $payload['exp'] <= (time() + self::EXPIRY_SKEW_SECONDS);
    }

    /**
     * Refresh through the payment gateway (the single owner of token rotation) under a
     * lock, and return the newly stored access token ('' on failure or when another
     * process holds the lock).
     *
     * @param array<string, mixed> $settings
     */
    private static function refresh(array $settings): string
    {
        // Another push/payment is already refreshing — reuse the stored token rather
        // than racing it (a double refresh would rotate the refresh token twice and
        // could break the payment flow).
        if (get_transient(self::LOCK_TRANSIENT)) {
            return '';
        }
        set_transient(self::LOCK_TRANSIENT, 1, 30);

        try {
            if (!class_exists('\DPGateway')) {
                $file = defined('WC_DP_PLUGIN_DIR') ? WC_DP_PLUGIN_DIR . 'DPGateway.php' : '';
                if ($file === '' || !is_readable($file)) {
                    return '';
                }
                require_once $file;
                if (!class_exists('\DPGateway')) {
                    return '';
                }
            }

            // Persist rotated tokens to the SAME option the payment side reads.
            $hook = static function ($accessToken, $refreshToken): void {
                $stored = get_option(self::SETTINGS_OPTION, []);
                if (!is_array($stored)) {
                    $stored = [];
                }
                $stored['access_token'] = $accessToken;
                $stored['refresh_token'] = $refreshToken;
                update_option(self::SETTINGS_OPTION, $stored, 'yes');
            };

            $gateway = new \DPGateway($settings, $hook);
            if (!$gateway->authenticate()) {
                Log::warning('crawler token refresh not acknowledged');

                return '';
            }

            $stored = get_option(self::SETTINGS_OPTION, []);
            $token = is_array($stored) ? (string) ($stored['access_token'] ?? '') : '';
            Log::info('crawler token refreshed', ['expired' => true]);

            return $token;
        } catch (\Throwable $e) {
            Log::warning('crawler token refresh failed', ['error' => $e->getMessage()]);

            return '';
        } finally {
            delete_transient(self::LOCK_TRANSIENT);
        }
    }

    private static function base64UrlDecode(string $segment): string
    {
        $padded = strtr($segment, '-_', '+/') . str_repeat('=', (4 - strlen($segment) % 4) % 4);

        return (string) base64_decode($padded, false);
    }
}

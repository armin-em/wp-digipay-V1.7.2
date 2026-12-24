<?php

declare(strict_types=1);

namespace DigiPay\Crawler;

use WP_REST_Request;
use WP_REST_Response;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Public, unauthenticated health endpoint:
 *
 *     GET /wp-json/digipay/v1/health
 *
 * Lets DigiPay confirm the plugin is installed and the REST namespace is
 * reachable, separately from token auth (the products feed returns 401 without
 * a token; health always returns 200). Exposes only non-sensitive booleans —
 * never the key, never product data, and never the exact plugin version (that
 * is served by the token-guarded {@see VersionController} to avoid version
 * disclosure to anonymous callers).
 */
class HealthController
{
    public const NAMESPACE = 'digipay/v1';
    public const ROUTE = '/health';

    public function register_routes(): void
    {
        register_rest_route(self::NAMESPACE, self::ROUTE, [
            [
                'methods' => 'GET',
                'callback' => [$this, 'handle'],
                'permission_callback' => '__return_true',
            ],
        ]);
    }

    public function handle(WP_REST_Request $request): WP_REST_Response
    {
        return new WP_REST_Response(self::status(), 200);
    }

    /**
     * @return array<string, mixed>
     */
    public static function status(): array
    {
        $publicKeyConfigured = false;
        foreach (TokenValidator::describePublicKeys() as $key) {
            if (!empty($key['valid'])) {
                $publicKeyConfigured = true;
                break;
            }
        }

        return [
            'ok' => true,
            'api_version' => ProductFeedController::API_VERSION,
            'libsodium' => function_exists('sodium_crypto_sign_verify_detached'),
            'permalink_ok' => get_option('permalink_structure') !== '',
            'public_key_configured' => $publicKeyConfigured,
        ];
    }

    /**
     * Interpret a loopback self-check into a verdict code. Pure/testable.
     *
     * @param int $healthStatus HTTP status from the health route (0 = no reply).
     * @param int $feedStatus   HTTP status from the products route without a
     *                          token (0 = no reply).
     */
    public static function interpretReachability(int $healthStatus, int $feedStatus): string
    {
        if ($healthStatus === 0 && $feedStatus === 0) {
            return 'loopback_failed';
        }
        if ($feedStatus === 200) {
            return 'auth_not_enforced';
        }
        if ($healthStatus === 200 && $feedStatus === 401) {
            return 'ready';
        }

        return 'blocked';
    }
}

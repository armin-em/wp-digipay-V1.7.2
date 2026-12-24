<?php

declare(strict_types=1);

namespace DigiPay\Crawler;

use WP_REST_Request;
use WP_REST_Response;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Authenticated version endpoint the DigiPay crawler pulls:
 *
 *     GET /wp-json/digipay/v1/version
 *
 * Guarded by the same {@see TokenValidator} (X-DigiPay-Token) as the products feed, so
 * the running plugin version is not disclosed publicly — it is reported to DigiPay only.
 * Lets the crawler reconcile the merchant registry on demand and at the start of each
 * full crawl, independently of the best-effort lifecycle heartbeat.
 */
class VersionController
{
    public const NAMESPACE = 'digipay/v1';
    public const ROUTE = '/version';

    public function register_routes(TokenValidator $validator): void
    {
        register_rest_route(self::NAMESPACE, self::ROUTE, [
            [
                'methods' => 'GET',
                'callback' => [$this, 'handle'],
                'permission_callback' => [$validator, 'validate_token'],
            ],
        ]);
    }

    public function handle(WP_REST_Request $request): WP_REST_Response
    {
        return new WP_REST_Response(self::buildPayload(
            defined('WC_DP_VERSION') ? (string) WC_DP_VERSION : null,
            ProductFeedController::API_VERSION,
            AdminPage::isWebhookEnabled(),
            self::activeKeyFingerprints()
        ), 200);
    }

    /**
     * Fingerprints of the valid public verification keys this shop currently trusts, so
     * DigiPay can confirm a rotated key has propagated here before switching the signing
     * `kid` (ADR-0007 §4). Always includes the shipped default key until a wider key-set
     * is distributed.
     *
     * @return list<string>
     */
    public static function activeKeyFingerprints(): array
    {
        $fingerprints = [];
        foreach (TokenValidator::describePublicKeys() as $key) {
            if (!empty($key['valid']) && !empty($key['fingerprint'])) {
                $fingerprints[] = (string) $key['fingerprint'];
            }
        }

        return $fingerprints;
    }

    /**
     * The version-endpoint response body. Pure/testable.
     *
     * @param list<string> $keyFingerprints
     * @return array<string, mixed>
     */
    public static function buildPayload(
        ?string $pluginVersion,
        string $apiVersion,
        bool $webhookEnabled,
        array $keyFingerprints = []
    ): array {
        return [
            'plugin_version' => $pluginVersion,
            'api_version' => $apiVersion,
            'webhook_enabled' => $webhookEnabled,
            'key_fingerprints' => $keyFingerprints,
        ];
    }
}

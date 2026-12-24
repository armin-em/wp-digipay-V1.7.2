<?php

declare(strict_types=1);

namespace DigiPay\Crawler\Webhook;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Sends a batch of product-change notices to DigiPay.
 *
 * Authenticates with the merchant's existing DigiPay access token (the same
 * credential the payment gateway already obtains) — no new key material. The
 * payload is deliberately lightweight: DigiPay pulls full details from the
 * products feed after being notified.
 */
class WebhookSender
{
    /**
     * @param array<int, array{product_id:int, action:string}> $changes
     *
     * @return bool True when DigiPay accepted the batch.
     */
    public function send(array $changes): bool
    {
        if ($changes === []) {
            return true;
        }

        $url = self::endpoint();
        $token = self::accessToken();
        if ($url === '' || $token === '') {
            \DigiPay\Crawler\Log::warning('product-change push skipped — not configured', ['url' => $url, 'has_token' => $token !== '']);

            return false;
        }

        $shop = self::shopDomain();
        $payload = self::buildPayload($shop, $changes);
        $ids = implode(',', array_map(static fn ($c) => $c['product_id'] . ':' . $c['action'], $payload['changes']));

        $start = microtime(true);
        $response = wp_remote_post($url, [
            'timeout' => 15,
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Content-Type' => 'application/json',
                // Present identically to the DigiPay payment client (DPGateway::request):
                'Agent' => 'WEB',
                'Digipay-Version' => defined('WC_DP_CRAWLER_DIGIPAY_API_VERSION') ? WC_DP_CRAWLER_DIGIPAY_API_VERSION : '2022-02-02',
                'Plugin-Version' => defined('WC_DP_VERSION') ? WC_DP_VERSION : '',
            ],
            'body' => wp_json_encode($payload),
        ]);
        $ms = (int) round((microtime(true) - $start) * 1000);

        if (is_wp_error($response)) {
            \DigiPay\Crawler\Log::error('product-change push failed', ['url' => $url, 'shop' => $shop, 'ids' => $ids, 'error' => $response->get_error_message(), 'ms' => $ms]);

            return false;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code < 200 || $code >= 300) {
            \DigiPay\Crawler\Log::warning('product-change push rejected', ['url' => $url, 'shop' => $shop, 'changes' => count($payload['changes']), 'ids' => $ids, 'status' => $code, 'ms' => $ms]);

            return false;
        }

        \DigiPay\Crawler\Log::info('product-change push sent', ['url' => $url, 'shop' => $shop, 'changes' => count($payload['changes']), 'ids' => $ids, 'status' => $code, 'ms' => $ms]);

        return true;
    }

    /**
     * Build the request payload. Pure and side-effect free for testability.
     *
     * @param array<int, array{product_id:int, action:string}> $changes
     *
     * @return array<string, mixed>
     */
    public static function buildPayload(string $shop, array $changes): array
    {
        $normalized = [];
        foreach ($changes as $change) {
            $productId = (int) ($change['product_id'] ?? 0);
            if ($productId <= 0) {
                continue;
            }
            $normalized[] = [
                'product_id' => $productId,
                'action' => (string) ($change['action'] ?? WebhookQueue::ACTION_UPDATE),
            ];
        }

        return [
            'shop' => $shop,
            'changes' => $normalized,
        ];
    }

    public static function hasAccessToken(): bool
    {
        return self::accessToken() !== '';
    }

    public static function hasEndpoint(): bool
    {
        return self::endpoint() !== '';
    }

    /**
     * Whether push auth is fully configured (both a destination and a token).
     */
    public static function isConfigured(): bool
    {
        return self::hasEndpoint() && self::hasAccessToken();
    }

    private static function shopDomain(): string
    {
        $home = function_exists('home_url') ? home_url() : '';

        return (string) (parse_url($home, PHP_URL_HOST) ?: '');
    }

    private static function endpoint(): string
    {
        return defined('WC_DP_CRAWLER_WEBHOOK_URL') ? (string) WC_DP_CRAWLER_WEBHOOK_URL : '';
    }

    private static function accessToken(): string
    {
        // Proactively refresh an expired token so pushes keep working on shops that
        // rarely take payments (the payment flow would otherwise be the only refresher).
        return \DigiPay\Crawler\TokenRefresher::freshAccessToken();
    }
}

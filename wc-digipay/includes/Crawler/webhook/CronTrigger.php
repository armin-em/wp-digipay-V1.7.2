<?php

declare(strict_types=1);

namespace DigiPay\Crawler\Webhook;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Alternative way to drain the webhook queue for shops where WP-Cron does not
 * fire automatically. WP-Cron remains the primary scheduler; this exposes an
 * internal route a real server cron (or external scheduler) can hit:
 *
 *     POST /wp-json/digipay/v1/webhook/run   (header: X-DP-Cron-Token)
 *
 * The token is an internal ops secret (unrelated to the DigiPay signing key);
 * the route only triggers processing and never returns product data.
 */
class CronTrigger
{
    public const NAMESPACE = 'digipay/v1';
    public const ROUTE = '/webhook/run';
    public const TOKEN_OPTION = 'wc_dp_crawler_cron_token';

    private QueueRunner $runner;

    public function __construct(QueueRunner $runner)
    {
        $this->runner = $runner;
    }

    public function register_routes(): void
    {
        register_rest_route(self::NAMESPACE, self::ROUTE, [
            [
                'methods' => 'POST',
                'callback' => [$this, 'handle'],
                'permission_callback' => [$this, 'authorize'],
            ],
        ]);
    }

    /**
     * @return true|WP_Error
     */
    public function authorize(WP_REST_Request $request)
    {
        $provided = (string) $request->get_header('X-DP-Cron-Token');
        $token = self::token();

        if ($token === '' || $provided === '' || !hash_equals($token, $provided)) {
            return new WP_Error('invalid_cron_token', 'Invalid cron token', ['status' => 401]);
        }

        return true;
    }

    public function handle(WP_REST_Request $request): WP_REST_Response
    {
        $this->runner->run();

        return new WP_REST_Response(['ran' => true], 200);
    }

    /**
     * The internal cron token, lazily generated and persisted on first use.
     */
    public static function token(): string
    {
        $token = get_option(self::TOKEN_OPTION, '');
        if (!is_string($token) || $token === '') {
            $token = self::generateToken();
            update_option(self::TOKEN_OPTION, $token, false);
        }

        return $token;
    }

    private static function generateToken(): string
    {
        if (function_exists('wp_generate_password')) {
            return wp_generate_password(48, false);
        }

        return bin2hex(random_bytes(24));
    }
}

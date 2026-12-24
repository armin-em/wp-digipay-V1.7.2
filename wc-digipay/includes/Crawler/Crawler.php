<?php

declare(strict_types=1);

/**
 * Bootstrap for the DigiPay product-crawler module.
 *
 * Loads the crawler classes, defines the verification key and webhook target,
 * registers the products feed REST route, the admin page, and the product
 * change webhook (observer + WP-Cron queue runner).
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('WC_DP_CRAWLER_PUBLIC_KEY')) {
    /*
     * Bootstrap production verification key #0 — the raw 32-byte Ed25519 public key
     * (base64). The matching private key lives only in the DigiPay (Java) backend (Vault),
     * never here. This is the trust anchor used until the plugin fetches the published key
     * set; the signing key is rotated to a fresh one after launch via that key set (no
     * plugin release needed). Overridable at runtime via the `wc_dp_crawler_public_key`
     * option or the `wc_dp_crawler_public_keys` filter.
     */
    define('WC_DP_CRAWLER_PUBLIC_KEY', '3R5b6GqYMnngyEh0eD7Z0TNshtL7b3DDGkrLyLc05+I=');
}

if (!defined('WC_DP_CRAWLER_DIGIPAY_API_VERSION')) {
    /*
     * DigiPay API version header value, mirroring the payment gateway client so the
     * crawler presents itself identically to the DigiPay edge (telemetry/versioning).
     * Kept in sync with DPGateway::request() `Digipay-Version`.
     */
    define('WC_DP_CRAWLER_DIGIPAY_API_VERSION', '2022-02-02');
}

if (!defined('WC_DP_CRAWLER_WEBHOOK_URL')) {
    /*
     * Where product-change webhooks are pushed. Environment-aware and defined
     * in code (not an admin field) so a shop admin can neither point it
     * elsewhere nor leak change data. Override via constant for development.
     */
    $wc_dp_crawler_env = function_exists('wp_get_environment_type') ? wp_get_environment_type() : 'production';
    define(
        'WC_DP_CRAWLER_WEBHOOK_URL',
        $wc_dp_crawler_env === 'local'
            ? 'http://localhost:8118/digipay/api/store/inventory-tracker/products/updates'
            : 'https://api.mydigipay.com/digipay/api/store/inventory-tracker/products/updates'
    );
}

if (!defined('WC_DP_CRAWLER_LIFECYCLE_URL')) {
    $wc_dp_crawler_lifecycle_env = function_exists('wp_get_environment_type') ? wp_get_environment_type() : 'production';
    define(
        'WC_DP_CRAWLER_LIFECYCLE_URL',
        $wc_dp_crawler_lifecycle_env === 'local'
            ? 'http://localhost:8118/digipay/api/store/inventory-tracker/profiles/plugin-status'
            : 'https://api.mydigipay.com/digipay/api/store/inventory-tracker/profiles/plugin-status'
    );
}

if (!defined('WC_DP_CRAWLER_KEYSET_ROOT_PUBLIC_KEY')) {
    /*
     * Comma-separated base64 (raw 32-byte) Ed25519 ROOT public keys used to verify the
     * signature of the fetched key-set document (ADR-0007 §2). A fetched key set is
     * trusted only if its X-DigiPay-Keyset-Signature verifies against ONE of these —
     * defence-in-depth against a hijacked keys endpoint. Empty = not enforced (HTTPS-only).
     *
     * TEMPORARILY DISABLED for the initial launch: we rely on HTTPS/TLS alone and will turn
     * root-signature enforcement back on once the key-set signing pipeline is fully in place.
     * To re-enable, restore the environment-aware pins below (the file server must then also
     * return the X-DigiPay-Keyset-Signature header):
     *   local: YQNyWgab/3BduEyE9KzbjbH1lTCtXxyWfZEvn8hylxk=
     *   prod : b3+VydD5h0cqGXhKwhQTTYiB1W4HDdY8BWoI0cGHz8E=,T7hpWaSdAQF9Tgu6VXiZK2PNfLdnoWLJLSF9eigg43A=
     */
    define('WC_DP_CRAWLER_KEYSET_ROOT_PUBLIC_KEY', '');
}

if (!defined('WC_DP_CRAWLER_KEYS_URL')) {
    $wc_dp_crawler_keys_env = function_exists('wp_get_environment_type') ? wp_get_environment_type() : 'production';
    define(
        'WC_DP_CRAWLER_KEYS_URL',
        $wc_dp_crawler_keys_env === 'local'
            ? 'http://localhost:8118/digipay/api/store/inventory-tracker/secret/wordpress-crawler-keys.json'
            : 'https://api.mydigipay.com/digipay/api/store/inventory-tracker/secret/wordpress-crawler-keys.json'
    );
}

require_once __DIR__ . '/Log.php';
require_once __DIR__ . '/TokenRefresher.php';
require_once __DIR__ . '/JwtVerifier.php';
require_once __DIR__ . '/TokenValidator.php';
require_once __DIR__ . '/ProductMapper.php';
require_once __DIR__ . '/ProductFeedController.php';
require_once __DIR__ . '/HealthController.php';
require_once __DIR__ . '/VersionController.php';
require_once __DIR__ . '/AdminPage.php';
require_once __DIR__ . '/LifecycleReporter.php';
require_once __DIR__ . '/PublicKeyDistributor.php';
require_once __DIR__ . '/webhook/WebhookQueueTable.php';
require_once __DIR__ . '/webhook/WebhookQueue.php';
require_once __DIR__ . '/webhook/WebhookSender.php';
require_once __DIR__ . '/webhook/ChangeObserver.php';
require_once __DIR__ . '/webhook/QueueRunner.php';
require_once __DIR__ . '/webhook/CronTrigger.php';

if (is_admin()) {
    (new \DigiPay\Crawler\AdminPage())->register_hooks();
}

(new \DigiPay\Crawler\LifecycleReporter())->register_hooks();
(new \DigiPay\Crawler\PublicKeyDistributor())->register_hooks();

// Webhook: observe product changes and drain the queue on WP-Cron.
$wc_dp_crawler_queue = new \DigiPay\Crawler\Webhook\WebhookQueue();
(new \DigiPay\Crawler\Webhook\ChangeObserver($wc_dp_crawler_queue))->register_hooks();
(new \DigiPay\Crawler\Webhook\QueueRunner($wc_dp_crawler_queue, new \DigiPay\Crawler\Webhook\WebhookSender()))->register_hooks();

add_action('init', static function (): void {
    if (is_admin() || wp_doing_cron()) {
        \DigiPay\Crawler\Webhook\WebhookQueueTable::migrateIfNeeded();
    }
    \DigiPay\Crawler\Webhook\QueueRunner::sync_schedule();
});

if (defined('WC_DP_PLUGIN_FILE')) {
    register_deactivation_hook(WC_DP_PLUGIN_FILE, ['\DigiPay\Crawler\Webhook\QueueRunner', 'clear_schedule']);
}

/**
 * Never let a page/edge cache (LiteSpeed, Cloudflare, Varnish, …) store the crawler's REST
 * responses. These are token-authenticated per request; a cache that keys on the URL alone
 * would serve one caller's authorized response to an unauthenticated caller (leaking the
 * version/key fingerprints) and could return stale product data. Sending an explicit
 * no-store on every /digipay/v1 response makes such caches skip them, regardless of the
 * merchant's cache configuration.
 */
add_filter('rest_post_dispatch', static function ($response, $server, $request) {
    if ($response instanceof \WP_REST_Response && strpos((string) $request->get_route(), '/digipay/v1') === 0) {
        $response->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        // Some caches (notably LiteSpeed) ignore the Cache-Control no-store on REST responses
        // and cache the anonymous 200 keyed on the URL — which would then be served to an
        // unauthenticated caller. Signal those caches natively too: LiteSpeed honours the
        // litespeed_control_set_nocache action and the X-LiteSpeed-Cache-Control header.
        if (function_exists('do_action')) {
            do_action('litespeed_control_set_nocache', 'digipay authenticated endpoint');
        }
        $response->header('X-LiteSpeed-Cache-Control', 'no-cache');
    }

    return $response;
}, 10, 3);

/**
 * Register the crawler REST routes once WordPress builds the REST API.
 * Routes are skipped when WooCommerce is not active (nothing to extract).
 */
add_action('rest_api_init', static function (): void {
    // Internal cron trigger works independently of WooCommerce.
    $runner = new \DigiPay\Crawler\Webhook\QueueRunner(
        new \DigiPay\Crawler\Webhook\WebhookQueue(),
        new \DigiPay\Crawler\Webhook\WebhookSender()
    );
    (new \DigiPay\Crawler\Webhook\CronTrigger($runner))->register_routes();

    // Public health route works independently of WooCommerce.
    (new \DigiPay\Crawler\HealthController())->register_routes();

    // Authenticated version route: same token guard as the feed, no WooCommerce needed.
    $validator = new \DigiPay\Crawler\TokenValidator();
    (new \DigiPay\Crawler\VersionController())->register_routes($validator);

    // The products feed needs WooCommerce.
    if (!class_exists('WC_Product')) {
        return;
    }

    $controller = new \DigiPay\Crawler\ProductFeedController();
    $controller->register_routes($validator);
});

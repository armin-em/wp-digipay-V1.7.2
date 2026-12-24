<?php

declare(strict_types=1);

namespace DigiPay\Crawler;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Best-effort signal so DigiPay knows which shops run the crawler and at what version.
 * Reports on install/version-change and on deactivation, plus a periodic heartbeat.
 *
 * The heartbeat matters for the phased rollout: while the backend is not live yet, install
 * reports are ack'd (nginx 200) and never resent, so a merchant would otherwise never
 * register once the backend goes live. The heartbeat re-announces the shop regularly
 * (independent of the reported version), so the whole fleet self-registers after cutover
 * without a new plugin release. Calls never affect the request (short timeout /
 * fire-and-forget).
 */
class LifecycleReporter
{
    public const REPORTED_VERSION_OPTION = 'wc_dp_crawler_reported_version';

    /** Unix time of the last install/update report ATTEMPT, to throttle retries on failure. */
    public const REPORTED_ATTEMPT_OPTION = 'wc_dp_crawler_reported_attempt_at';

    /** Unix time of the last heartbeat, for throttling. */
    public const HEARTBEAT_OPTION = 'wc_dp_crawler_heartbeat_at';

    /** Minimum seconds between heartbeats (24h). */
    private const HEARTBEAT_INTERVAL = 86400;

    /** Minimum seconds between install/update report retries while it keeps failing (15 min). */
    private const REPORT_RETRY_INTERVAL = 900;

    public function register_hooks(): void
    {
        add_action('init', [$this, 'maybe_report_version']);
        add_action('init', [$this, 'maybe_heartbeat']);

        if (defined('WC_DP_PLUGIN_FILE')) {
            register_deactivation_hook(WC_DP_PLUGIN_FILE, [$this, 'report_deactivation']);
        }
    }

    public function maybe_report_version(): void
    {
        if (!is_admin() && !wp_doing_cron()) {
            return;
        }

        $current = defined('WC_DP_VERSION') ? (string) WC_DP_VERSION : '';
        if ($current === '') {
            return;
        }

        $reported = (string) get_option(self::REPORTED_VERSION_OPTION, '');
        if ($current === $reported) {
            return;
        }

        // Throttle retries: this runs on every admin/cron `init`, and the report is BLOCKING,
        // so without a cap a persistently failing endpoint (e.g. 401 before the backend/gateway
        // is live) would fire on every page load — hammering the endpoint and slowing wp-admin.
        // Retry at most once per REPORT_RETRY_INTERVAL until it succeeds (the daily heartbeat is
        // the backstop registration in the meantime).
        $lastAttempt = (int) get_option(self::REPORTED_ATTEMPT_OPTION, 0);
        if ($lastAttempt > 0 && (time() - $lastAttempt) < self::REPORT_RETRY_INTERVAL) {
            return;
        }
        update_option(self::REPORTED_ATTEMPT_OPTION, time(), false);

        // Only remember the version once DigiPay has actually acknowledged the report (2xx).
        // Otherwise a transient failure would be silently swallowed and never retried.
        if ($this->report($reported === '' ? 'install' : 'update', $current)) {
            update_option(self::REPORTED_VERSION_OPTION, $current, false);
        }
    }

    /**
     * Periodic, fire-and-forget re-announcement so the shop registers with the backend
     * even when its version has not changed (e.g. after the backend goes live following a
     * gap where install reports were ack'd but dropped). Throttled and non-blocking.
     */
    public function maybe_heartbeat(): void
    {
        if (!is_admin() && !wp_doing_cron()) {
            return;
        }
        $version = defined('WC_DP_VERSION') ? (string) WC_DP_VERSION : '';
        if ($version === '') {
            return;
        }
        $last = (int) get_option(self::HEARTBEAT_OPTION, 0);
        if ($last > 0 && (time() - $last) < self::HEARTBEAT_INTERVAL) {
            return;
        }
        update_option(self::HEARTBEAT_OPTION, time(), false);
        // Any non-deactivate event upserts the merchant on the backend; fire-and-forget so
        // a slow/absent backend never delays the request.
        $this->report('heartbeat', $version, false);
    }

    public function report_deactivation(): void
    {
        // Best-effort: the result is not persisted, so a failure just means the crawler
        // learns the merchant is gone via its own staleness handling instead.
        $this->report('deactivate', defined('WC_DP_VERSION') ? (string) WC_DP_VERSION : '');
    }

    /**
     * Send one lifecycle report and return whether DigiPay acknowledged it (HTTP 2xx).
     * Blocking with a short timeout so install/update reports are only marked "reported"
     * after a confirmed delivery.
     */
    private function report(string $event, string $version, bool $blocking = true): bool
    {
        $url = defined('WC_DP_CRAWLER_LIFECYCLE_URL') ? (string) WC_DP_CRAWLER_LIFECYCLE_URL : '';
        if ($url === '') {
            return false;
        }

        // Proactively refresh an expired token (shared with the payment gateway) so
        // lifecycle/heartbeat keep registering the shop without a payment to refresh it.
        $token = TokenRefresher::freshAccessToken();

        $shop = (string) (parse_url(home_url(), PHP_URL_HOST) ?: '');
        $fingerprints = VersionController::activeKeyFingerprints();
        $start = microtime(true);
        $response = wp_remote_post($url, [
            'timeout' => 5,
            'blocking' => $blocking,
            'headers' => array_filter([
                'Content-Type' => 'application/json',
                'Authorization' => $token !== '' ? 'Bearer ' . $token : null,
                // Present identically to the DigiPay payment client (DPGateway::request):
                'Agent' => 'WEB',
                'Digipay-Version' => defined('WC_DP_CRAWLER_DIGIPAY_API_VERSION') ? WC_DP_CRAWLER_DIGIPAY_API_VERSION : '2022-02-02',
                'Plugin-Version' => defined('WC_DP_VERSION') ? (string) WC_DP_VERSION : '',
            ]),
            'body' => wp_json_encode([
                'event' => $event,
                'shop' => $shop,
                'plugin_version' => $version,
                'webhook_enabled' => AdminPage::isWebhookEnabled(),
                // The public-key fingerprints this shop trusts, so the crawler learns key-set
                // propagation from the periodic heartbeat instead of probing /version per shop
                // (ADR-0007 §4).
                'key_fingerprints' => $fingerprints,
            ]),
        ]);
        $ms = (int) round((microtime(true) - $start) * 1000);
        $ctx = ['url' => $url, 'event' => $event, 'shop' => $shop, 'version' => $version, 'fingerprints' => implode(',', $fingerprints), 'ms' => $ms];

        if (is_wp_error($response)) {
            Log::error('lifecycle report failed', $ctx + ['error' => $response->get_error_message()]);

            return false;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        if (!self::isAcknowledged($code)) {
            Log::warning('lifecycle report not acknowledged', $ctx + ['status' => $code]);

            return false;
        }

        Log::info('lifecycle report sent', $ctx + ['status' => $code]);

        return true;
    }

    /**
     * Whether DigiPay acknowledged a report (HTTP 2xx). Only an acknowledged report is
     * remembered, so a transient failure is retried on the next run. Pure/testable.
     */
    public static function isAcknowledged(int $statusCode): bool
    {
        return $statusCode >= 200 && $statusCode < 300;
    }
}

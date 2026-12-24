<?php

declare(strict_types=1);

namespace DigiPay\Crawler;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Opt-in logging for the crawler's outbound calls.
 *
 * Silent by default: nothing is written unless the merchant turns logging on. It is
 * considered "on" when WordPress debug logging is enabled (`WP_DEBUG`), when the
 * `WC_DP_CRAWLER_LOG` constant is truthy, or when the `wc_dp_crawler_logging_enabled`
 * filter returns true. When on, entries go to WooCommerce → Status → Logs under the
 * `dp-crawler` source (or PHP's error log if WooCommerce's logger is unavailable).
 *
 * Only failures are logged (transport errors, non-2xx responses, rejected key sets) and
 * only non-sensitive fields (URL, HTTP status, error message) — never tokens or payloads.
 */
final class Log
{
    /** Whether the merchant has opted into logging. */
    public static function enabled(): bool
    {
        $on = (defined('WP_DEBUG') && WP_DEBUG)
            || (defined('WC_DP_CRAWLER_LOG') && WC_DP_CRAWLER_LOG);

        return (bool) (function_exists('apply_filters')
            ? apply_filters('wc_dp_crawler_logging_enabled', $on)
            : $on);
    }

    /**
     * @param array<string, scalar> $context
     */
    public static function error(string $message, array $context = []): void
    {
        self::write('error', $message, $context);
    }

    /**
     * @param array<string, scalar> $context
     */
    public static function warning(string $message, array $context = []): void
    {
        self::write('warning', $message, $context);
    }

    /**
     * Successful/informational events (outbound request sent, change queued). Only written
     * when logging is enabled, so it stays silent in production by default.
     *
     * @param array<string, scalar> $context
     */
    public static function info(string $message, array $context = []): void
    {
        self::write('info', $message, $context);
    }

    /**
     * @param array<string, scalar> $context
     */
    private static function write(string $level, string $message, array $context): void
    {
        if (!self::enabled()) {
            return;
        }

        if (function_exists('wc_get_logger')) {
            wc_get_logger()->log($level, $message, array_merge(['source' => 'dp-crawler'], $context));

            return;
        }

        if (function_exists('error_log')) {
            $suffix = $context !== [] && function_exists('wp_json_encode') ? ' ' . wp_json_encode($context) : '';
            error_log('[dp-crawler] ' . strtoupper($level) . ': ' . $message . $suffix);
        }
    }
}

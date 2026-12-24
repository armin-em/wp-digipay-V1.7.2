<?php

/**
 * Uninstall cleanup for the DigiPay WooCommerce plugin.
 *
 * Removes crawler-specific data only (queue table, crawler options, scheduled
 * event). Payment-gateway settings are intentionally left untouched.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

global $wpdb;

$dp_crawler_options = [
    'wc_dp_crawler_db_version',
    'wc_dp_crawler_cron_token',
    'wc_dp_crawler_public_key',
    'wc_dp_crawler_webhook_enabled',
    'wc_dp_crawler_last_run_at',
    'wc_dp_crawler_next_run_at',
    'wc_dp_crawler_reported_version',
    'wc_dp_crawler_reported_attempt_at',
    'wc_dp_crawler_heartbeat_at',
    'wc_dp_crawler_public_keys_cache',
    'wc_dp_crawler_public_keys_checked_at',
];
foreach ($dp_crawler_options as $dp_crawler_option) {
    delete_option($dp_crawler_option);
}

$dp_crawler_transients = [
    'dp_crawler_reachability',
    'dp_crawler_runner_lock',
];
foreach ($dp_crawler_transients as $dp_crawler_transient) {
    delete_transient($dp_crawler_transient);
}

$dp_crawler_table = $wpdb->prefix . 'dp_crawler_webhook_queue';
$wpdb->query("DROP TABLE IF EXISTS {$dp_crawler_table}");

wp_clear_scheduled_hook('dp_crawler_process_queue');

<?php

declare(strict_types=1);

namespace DigiPay\Crawler\Webhook;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Owns the webhook-queue database table and its migrations.
 */
class WebhookQueueTable
{
    public const DB_VERSION = '1';
    public const DB_VERSION_OPTION = 'wc_dp_crawler_db_version';

    public static function tableName(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'dp_crawler_webhook_queue';
    }

    /**
     * Create or upgrade the queue table when the stored version is stale.
     * Safe to call on every admin/cron request.
     */
    public static function migrateIfNeeded(): void
    {
        if (get_option(self::DB_VERSION_OPTION) === self::DB_VERSION) {
            return;
        }

        global $wpdb;
        $table = self::tableName();
        $charset = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            product_id BIGINT UNSIGNED NOT NULL,
            action VARCHAR(20) NOT NULL DEFAULT 'update',
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            next_attempt_at DATETIME NOT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY status_next (status, next_attempt_at),
            KEY product_id (product_id)
        ) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);

        update_option(self::DB_VERSION_OPTION, self::DB_VERSION);
    }

    public static function dropTable(): void
    {
        global $wpdb;
        $table = self::tableName();
        $wpdb->query("DROP TABLE IF EXISTS {$table}");
        delete_option(self::DB_VERSION_OPTION);
    }
}

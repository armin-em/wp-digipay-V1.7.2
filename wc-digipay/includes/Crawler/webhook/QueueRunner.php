<?php

declare(strict_types=1);

namespace DigiPay\Crawler\Webhook;

use DigiPay\Crawler\AdminPage;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Drains the webhook queue on a WP-Cron schedule (every 5 minutes), sending
 * due changes to DigiPay with a run lock and per-item retry/backoff.
 */
class QueueRunner
{
    public const CRON_HOOK = 'dp_crawler_process_queue';
    public const INTERVAL_NAME = 'dp_crawler_five_minutes';
    public const INTERVAL_SECONDS = 300;

    public const BATCH_SIZE = 50;
    public const MAX_ATTEMPTS = 5;

    private const LOCK_TRANSIENT = 'dp_crawler_runner_lock';
    private const LAST_RUN_OPTION = 'wc_dp_crawler_last_run_at';
    private const NEXT_RUN_OPTION = 'wc_dp_crawler_next_run_at';

    private WebhookQueue $queue;
    private WebhookSender $sender;

    public function __construct(WebhookQueue $queue, WebhookSender $sender)
    {
        $this->queue = $queue;
        $this->sender = $sender;
    }

    public function register_hooks(): void
    {
        add_filter('cron_schedules', [$this, 'add_interval']);
        add_action(self::CRON_HOOK, [$this, 'run']);
    }

    /**
     * @param array<string, array{interval:int, display:string}> $schedules
     *
     * @return array<string, array{interval:int, display:string}>
     */
    public function add_interval($schedules): array
    {
        if (!is_array($schedules)) {
            $schedules = [];
        }
        $schedules[self::INTERVAL_NAME] = [
            'interval' => self::INTERVAL_SECONDS,
            'display' => 'هر ۵ دقیقه (کراولر دیجی‌پی)',
        ];

        return $schedules;
    }

    /**
     * Keep the cron event in sync with the webhook toggle.
     */
    public static function sync_schedule(): void
    {
        $scheduled = wp_next_scheduled(self::CRON_HOOK);

        if (AdminPage::isWebhookEnabled()) {
            if (!$scheduled) {
                wp_schedule_event(time() + self::INTERVAL_SECONDS, self::INTERVAL_NAME, self::CRON_HOOK);
            }
        } elseif ($scheduled) {
            wp_unschedule_event($scheduled, self::CRON_HOOK);
        }
    }

    public static function clear_schedule(): void
    {
        wp_clear_scheduled_hook(self::CRON_HOOK);
    }

    /**
     * Last time the runner started, as a UTC "Y-m-d H:i:s" string, or null.
     */
    public static function lastRunAt(): ?string
    {
        $value = get_option(self::LAST_RUN_OPTION);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Timestamp of the next scheduled WP-Cron run, or null when not scheduled.
     */
    public static function nextScheduledTimestamp(): ?int
    {
        $timestamp = wp_next_scheduled(self::CRON_HOOK);

        return $timestamp ?: null;
    }

    public function run(): void
    {
        if (get_transient(self::LOCK_TRANSIENT)) {
            return; // another runner is in progress
        }
        set_transient(self::LOCK_TRANSIENT, 1, self::INTERVAL_SECONDS - 10);
        update_option(self::LAST_RUN_OPTION, gmdate('Y-m-d H:i:s'));

        try {
            $rows = $this->queue->claimDue(self::BATCH_SIZE);
            if ($rows !== []) {
                $this->process($rows);
            }
        } finally {
            update_option(self::NEXT_RUN_OPTION, gmdate('Y-m-d H:i:s', time() + self::INTERVAL_SECONDS));
            delete_transient(self::LOCK_TRANSIENT);
        }
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function process(array $rows): void
    {
        $changes = [];
        foreach ($rows as $row) {
            $changes[] = [
                'product_id' => (int) $row['product_id'],
                'action' => (string) $row['action'],
            ];
        }

        if ($this->sender->send($changes)) {
            $this->queue->delete(array_map(static fn ($row) => (int) $row['id'], $rows));

            return;
        }

        // Failed: retry each row with backoff, giving up after MAX_ATTEMPTS.
        foreach ($rows as $row) {
            $attempts = (int) $row['attempts'] + 1;
            if ($attempts >= self::MAX_ATTEMPTS) {
                $this->queue->markFailed((int) $row['id'], $attempts);
            } else {
                $this->queue->markRetry((int) $row['id'], $attempts, self::backoffSeconds($attempts));
            }
        }
    }

    /**
     * Exponential backoff in seconds, capped at one hour. Pure/testable.
     */
    public static function backoffSeconds(int $attempts): int
    {
        $attempts = max(1, $attempts);

        return (int) min(self::INTERVAL_SECONDS * (2 ** ($attempts - 1)), 3600);
    }
}

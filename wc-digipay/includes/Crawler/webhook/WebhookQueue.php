<?php

declare(strict_types=1);

namespace DigiPay\Crawler\Webhook;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Repository over the webhook-queue table.
 *
 * A product has at most one pending row: enqueuing again collapses onto the
 * existing pending row (the payload is lightweight — just "this product
 * changed" — so we never need multiple rows per product).
 */
class WebhookQueue
{
    public const ACTION_UPDATE = 'update';
    public const ACTION_DELETE = 'delete';

    public function enqueue(int $productId, string $action): void
    {
        if ($productId <= 0) {
            return;
        }

        global $wpdb;
        $table = WebhookQueueTable::tableName();
        $now = gmdate('Y-m-d H:i:s');

        $existingId = $wpdb->get_var(
            $wpdb->prepare("SELECT id FROM {$table} WHERE product_id = %d AND status = 'pending' LIMIT 1", $productId)
        );

        if ($existingId) {
            $wpdb->update(
                $table,
                ['action' => $action, 'updated_at' => $now, 'next_attempt_at' => $now, 'attempts' => 0],
                ['id' => (int) $existingId]
            );

            return;
        }

        $wpdb->insert($table, [
            'product_id' => $productId,
            'action' => $action,
            'status' => 'pending',
            'attempts' => 0,
            'next_attempt_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Fetch up to $limit pending rows that are due to be sent.
     *
     * @return array<int, array<string, mixed>>
     */
    public function claimDue(int $limit): array
    {
        global $wpdb;
        $table = WebhookQueueTable::tableName();
        $now = gmdate('Y-m-d H:i:s');

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE status = 'pending' AND next_attempt_at <= %s ORDER BY next_attempt_at ASC LIMIT %d",
                $now,
                $limit
            ),
            ARRAY_A
        ) ?: [];
    }

    /**
     * @param int[] $ids
     */
    public function delete(array $ids): void
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if ($ids === []) {
            return;
        }

        global $wpdb;
        $table = WebhookQueueTable::tableName();
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE id IN ({$placeholders})", $ids));
    }

    public function markRetry(int $id, int $attempts, int $delaySeconds): void
    {
        global $wpdb;
        $table = WebhookQueueTable::tableName();
        $wpdb->update(
            $table,
            [
                'attempts' => $attempts,
                'next_attempt_at' => gmdate('Y-m-d H:i:s', time() + $delaySeconds),
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ],
            ['id' => $id]
        );
    }

    public function markFailed(int $id, int $attempts): void
    {
        global $wpdb;
        $table = WebhookQueueTable::tableName();
        $wpdb->update(
            $table,
            ['status' => 'failed', 'attempts' => $attempts, 'updated_at' => gmdate('Y-m-d H:i:s')],
            ['id' => $id]
        );
    }

    public function countPending(): int
    {
        global $wpdb;
        $table = WebhookQueueTable::tableName();

        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE status = 'pending'");
    }

    public function countFailed(): int
    {
        global $wpdb;
        $table = WebhookQueueTable::tableName();

        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE status = 'failed'");
    }
}

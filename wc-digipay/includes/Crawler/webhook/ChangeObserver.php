<?php

declare(strict_types=1);

namespace DigiPay\Crawler\Webhook;

use DigiPay\Crawler\AdminPage;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Watches WooCommerce for the product changes worth telling DigiPay about
 * (price, stock, publish state, deletion) and enqueues a lightweight change
 * notice. Variation changes are attributed to their parent product so DigiPay
 * can re-pull the whole variable product.
 */
class ChangeObserver
{
    private WebhookQueue $queue;

    public function __construct(WebhookQueue $queue)
    {
        $this->queue = $queue;
    }

    public function register_hooks(): void
    {
        add_action('woocommerce_update_product', [$this, 'on_product_saved']);
        add_action('woocommerce_new_product', [$this, 'on_product_saved']);
        add_action('woocommerce_save_product_variation', [$this, 'on_variation_saved']);
        add_action('woocommerce_product_set_stock', [$this, 'on_product_stock']);
        add_action('woocommerce_variation_set_stock', [$this, 'on_product_stock']);
        add_action('wp_trash_post', [$this, 'on_delete']);
        add_action('before_delete_post', [$this, 'on_delete']);
    }

    public function on_product_saved($productId): void
    {
        $this->enqueueProduct((int) $productId);
    }

    public function on_variation_saved($variationId): void
    {
        $this->enqueueProduct((int) $variationId);
    }

    /**
     * @param mixed $product WC_Product passed by the stock hooks.
     */
    public function on_product_stock($product): void
    {
        if (is_object($product) && method_exists($product, 'get_id')) {
            $this->enqueueProduct((int) $product->get_id());
        }
    }

    public function on_delete($postId): void
    {
        if (!$this->enabled()) {
            return;
        }
        if (get_post_type($postId) !== 'product') {
            return;
        }

        $this->queue->enqueue((int) $postId, WebhookQueue::ACTION_DELETE);
        \DigiPay\Crawler\Log::info('product change queued', ['product_id' => (int) $postId, 'action' => WebhookQueue::ACTION_DELETE, 'trigger' => 'delete']);
    }

    /**
     * Resolve the crawlable product id (parent for variations) and enqueue it
     * with an action derived from its publish state.
     */
    private function enqueueProduct(int $id): void
    {
        if (!$this->enabled() || $id <= 0) {
            return;
        }

        $product = function_exists('wc_get_product') ? wc_get_product($id) : null;
        if (!$product) {
            return;
        }

        $isVariation = $product->is_type('variation');
        $targetId = $isVariation ? (int) $product->get_parent_id() : $id;
        if ($targetId <= 0) {
            return;
        }

        $targetProduct = $isVariation ? wc_get_product($targetId) : $product;
        $published = get_post_status($targetId) === 'publish';
        // A product hidden from catalog/search should drop out of the listing too.
        $visible = !$targetProduct || $targetProduct->get_catalog_visibility() !== 'hidden';

        $action = self::resolveAction($published, $visible);
        $this->queue->enqueue($targetId, $action);
        \DigiPay\Crawler\Log::info('product change queued', ['product_id' => $targetId, 'action' => $action, 'trigger' => $isVariation ? 'variation' : 'product']);
    }

    /**
     * A product stays in the listing only while it is published and visible;
     * otherwise it is signalled for removal. Pure/testable.
     */
    public static function resolveAction(bool $published, bool $visible): string
    {
        return $published && $visible ? WebhookQueue::ACTION_UPDATE : WebhookQueue::ACTION_DELETE;
    }

    private function enabled(): bool
    {
        return AdminPage::isWebhookEnabled();
    }
}

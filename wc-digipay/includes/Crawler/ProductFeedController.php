<?php

declare(strict_types=1);

namespace DigiPay\Crawler;

use WC_Product;
use WP_Query;
use WP_REST_Request;
use WP_REST_Response;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * REST endpoint the DigiPay crawler pulls:
 *
 *     GET /wp-json/digipay/v1/products?page=1&limit=50&variation=1
 *
 * Returns a paginated batch of published products. Authentication is handled by
 * {@see TokenValidator} as the route's permission_callback.
 */
class ProductFeedController
{
    public const API_VERSION = 'digipay_products_v1';
    public const NAMESPACE = 'digipay/v1';
    public const ROUTE = '/products';

    private const DEFAULT_LIMIT = 50;
    private const MAX_LIMIT = 200;

    private ProductMapper $mapper;

    public function __construct(?ProductMapper $mapper = null)
    {
        $this->mapper = $mapper ?? new ProductMapper();
    }

    public function register_routes(TokenValidator $validator): void
    {
        register_rest_route(self::NAMESPACE, self::ROUTE, [
            [
                'methods' => 'GET',
                'callback' => [$this, 'get_products'],
                'permission_callback' => [$validator, 'validate_token'],
                'args' => [
                    'page' => ['default' => 1],
                    'after_id' => ['default' => 0],
                    'limit' => ['default' => self::DEFAULT_LIMIT],
                    'variation' => ['default' => false],
                    'modified_after' => ['default' => null],
                    'products' => ['default' => null],
                ],
            ],
        ]);
    }

    public function get_products(WP_REST_Request $request): WP_REST_Response
    {
        $showVariations = rest_sanitize_boolean($request->get_param('variation'));

        // Fetch-by-ids mode: the natural pair for the lightweight webhook —
        // after "product 123 changed", DigiPay pulls exactly those ids.
        $productIds = self::parseProductIds($request->get_param('products'));
        if ($productIds !== []) {
            $products = $this->collectByIds($productIds, $showVariations);

            return new WP_REST_Response([
                'api_version' => self::API_VERSION,
                'count' => count($products),
                'page' => 1,
                'max_pages' => 1,
                'products' => $products,
                'metadata' => $this->metadata(),
            ], 200);
        }

        $limit = self::clamp((int) $request->get_param('limit'), 1, self::MAX_LIMIT, self::DEFAULT_LIMIT);
        $page = max(1, (int) $request->get_param('page'));
        $afterId = max(0, (int) $request->get_param('after_id'));
        $modifiedAfter = self::parseModifiedAfter($request->get_param('modified_after'));

        $postTypes = ['product'];
        if ($showVariations) {
            $postTypes[] = 'product_variation';
        }

        $args = [
            'post_type' => $postTypes,
            'post_status' => 'publish',
            'posts_per_page' => $limit,
            'orderby' => 'ID',
            'order' => 'DESC',
            'update_post_meta_cache' => true,
            'update_post_term_cache' => true,
        ];

        // Keyset pagination (preferred, drift-immune): walk ID DESC from a cursor.
        // Falls back to offset paging when after_id is absent.
        $whereFilter = null;
        if ($afterId > 0) {
            $whereFilter = static function ($where) use ($afterId) {
                global $wpdb;
                return $where . $wpdb->prepare(" AND {$wpdb->posts}.ID < %d", $afterId);
            };
            add_filter('posts_where', $whereFilter);
        } else {
            $args['paged'] = $page;
        }

        // Incremental crawl: only products changed since the given time.
        if ($modifiedAfter !== null) {
            $args['date_query'] = [[
                'column' => 'post_modified_gmt',
                'after' => $modifiedAfter,
                'inclusive' => true,
            ]];
        }

        $query = new WP_Query($args);
        if ($whereFilter !== null) {
            remove_filter('posts_where', $whereFilter);
        }

        // Keyset cursor for the next chunk: the smallest ID returned (ordered DESC).
        $nextAfterId = 0;
        foreach ($query->posts as $post) {
            $id = is_object($post) ? (int) $post->ID : (int) $post;
            if ($nextAfterId === 0 || $id < $nextAfterId) {
                $nextAfterId = $id;
            }
        }

        $products = [];
        foreach ($query->posts as $post) {
            $product = wc_get_product($post);
            if (!$product instanceof WC_Product) {
                continue;
            }

            $parent = null;
            if ($product->is_type('variation')) {
                $parent = wc_get_product($product->get_parent_id());
                // Skip orphaned or priceless variations — nothing to compare on.
                if (!$parent instanceof WC_Product || !ProductMapper::isValidPrice($product->get_price())) {
                    continue;
                }
            } elseif ($showVariations && $product->is_type('variable')) {
                // Its variations are emitted separately; skip the parent shell.
                continue;
            }

            $visibilitySource = $parent ?? $product;
            if (!ProductMapper::isFeedVisible($visibilitySource->get_catalog_visibility())) {
                continue;
            }

            $products[] = $this->mapper->map($product, $parent);
        }

        return new WP_REST_Response([
            'api_version' => self::API_VERSION,
            'count' => (int) $query->found_posts,
            'page' => $page,
            'max_pages' => (int) $query->max_num_pages,
            'next_after_id' => $nextAfterId,
            'products' => $products,
            'metadata' => $this->metadata(),
        ], 200);
    }

    /**
     * @return array<string, mixed>
     */
    private function metadata(): array
    {
        return [
            'plugin_version' => defined('WC_DP_VERSION') ? WC_DP_VERSION : null,
            'woocommerce_version' => defined('WC_VERSION') ? WC_VERSION : null,
            'wordpress_version' => function_exists('get_bloginfo') ? get_bloginfo('version') : null,
        ];
    }

    /**
     * Map the requested product ids to feed items. Only published products are
     * returned; a requested variable product expands into its variations when
     * variations are requested, otherwise it is returned collapsed.
     *
     * @param int[] $ids
     *
     * @return array<int, array<string, mixed>>
     */
    private function collectByIds(array $ids, bool $showVariations): array
    {
        $items = [];
        foreach ($ids as $id) {
            $product = wc_get_product($id);
            if (!$product instanceof WC_Product || $product->get_status() !== 'publish') {
                continue;
            }

            if ($product->is_type('variation')) {
                $parent = wc_get_product($product->get_parent_id());
                if (!$parent instanceof WC_Product || !ProductMapper::isValidPrice($product->get_price())) {
                    continue;
                }
                if (!ProductMapper::isFeedVisible($parent->get_catalog_visibility())) {
                    continue;
                }
                $items[] = $this->mapper->map($product, $parent);
                continue;
            }

            if (!ProductMapper::isFeedVisible($product->get_catalog_visibility())) {
                continue;
            }

            if ($showVariations && $product->is_type('variable')) {
                foreach ($product->get_children() as $childId) {
                    $child = wc_get_product($childId);
                    if (!$child instanceof WC_Product || !ProductMapper::isValidPrice($child->get_price())) {
                        continue;
                    }
                    $items[] = $this->mapper->map($child, $product);
                }
                continue;
            }

            $items[] = $this->mapper->map($product, null);
        }

        return $items;
    }

    /**
     * Parse a comma-separated list of product ids into unique positive ints.
     * Pure and testable.
     *
     * @param mixed $raw
     *
     * @return int[]
     */
    public static function parseProductIds($raw): array
    {
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }

        $ids = [];
        foreach (explode(',', $raw) as $part) {
            $id = (int) trim($part);
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Normalize a "modified_after" filter into a UTC "Y-m-d H:i:s" string.
     * Accepts a unix timestamp or any strtotime-parsable date; null/invalid
     * input disables the filter. Pure and testable.
     *
     * @param mixed $raw
     */
    public static function parseModifiedAfter($raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        if (is_numeric($raw)) {
            $timestamp = (int) $raw;

            return $timestamp > 0 ? gmdate('Y-m-d H:i:s', $timestamp) : null;
        }

        $timestamp = strtotime((string) $raw);

        return $timestamp !== false ? gmdate('Y-m-d H:i:s', $timestamp) : null;
    }

    private static function clamp(int $value, int $min, int $max, int $fallback): int
    {
        if ($value < $min) {
            return $fallback;
        }

        return min($value, $max);
    }
}

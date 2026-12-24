<?php

declare(strict_types=1);

namespace DigiPay\Crawler;

use WC_Product;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Maps a WooCommerce product (or variation) into the flat array the DigiPay
 * crawler consumes.
 *
 * The purchasability / price rules that decide `installment_eligible` are kept
 * as pure static helpers so they can be unit-tested without WordPress.
 */
class ProductMapper
{
    /**
     * @return array<string, mixed>
     */
    public function map(WC_Product $product, ?WC_Product $parent = null): array
    {
        // For a variation, title/url/category come from the parent, while
        // price/stock/sku come from the variation itself.
        $source = $parent ?? $product;
        $stockStatus = $product->get_stock_status();
        $price = $this->resolvePrice($product);
        $regularPrice = $this->resolveRegularPrice($product);

        return [
            'id' => $product->get_id(),
            'parent_id' => $parent ? $parent->get_id() : 0,
            'type' => $product->get_type(),
            'title' => $source->get_name(),
            'page_url' => $this->pageUrl($product, $source),
            'sku' => $product->get_sku() !== '' ? $product->get_sku() : null,
            'price' => self::normalizePrice($price),
            'regular_price' => self::normalizePrice($regularPrice),
            'currency' => get_woocommerce_currency(),
            'availability' => $stockStatus,
            'installment_eligible' => self::isInstallmentEligible($stockStatus, $price),
            'image' => $this->imageUrl($product) ?? $this->imageUrl($source),
            'images' => $this->galleryUrls($product),
            'categories' => $this->categoryNames($source),
            'attributes' => $this->variationAttributes($product),
            'date_modified' => $product->get_date_modified()
                ? $product->get_date_modified()->format(DATE_ATOM)
                : null,
        ];
    }

    /**
     * A product is installment-eligible when it is purchasable: in stock (WC
     * treats anything other than "outofstock" as in stock) and priced.
     *
     * Today every merchant product qualifies, so this reflects real
     * purchasability rather than a hard-coded true. When DigiPay later adds
     * eligibility rules (price bands, categories, ...), only this method
     * changes — the API contract stays the same.
     *
     * @param mixed $price
     */
    public static function isInstallmentEligible(string $stockStatus, $price): bool
    {
        return $stockStatus !== 'outofstock' && self::isValidPrice($price);
    }

    /**
     * Whether a product's catalog visibility allows it into the feed. Products
     * hidden from both catalog and search are excluded; "catalog" and "search"
     * only visibilities are still discoverable/purchasable, so they are kept.
     */
    public static function isFeedVisible(string $catalogVisibility): bool
    {
        return $catalogVisibility !== 'hidden';
    }

    /**
     * @param mixed $price
     */
    public static function isValidPrice($price): bool
    {
        if ($price === '' || $price === null || !is_numeric($price)) {
            return false;
        }

        return (float) $price > 0;
    }

    /**
     * Normalize a raw WooCommerce price into a clean numeric string, or null
     * when it is empty/non-numeric. Integer-valued prices lose the decimals.
     *
     * @param mixed $price
     */
    public static function normalizePrice($price): ?string
    {
        if ($price === '' || $price === null || !is_numeric($price)) {
            return null;
        }

        $value = (float) $price;
        if (abs($value - round($value)) < 0.000_001) {
            return (string) (int) round($value);
        }

        return rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');
    }

    /**
     * @return mixed The active price (min price for variable products).
     */
    private function resolvePrice(WC_Product $product)
    {
        return $product->get_price();
    }

    /**
     * @return mixed
     */
    private function resolveRegularPrice(WC_Product $product)
    {
        return $product->get_regular_price();
    }

    /**
     * The product page URL. For a variation, the parent's permalink is
     * returned with the variation's chosen attributes appended as query args
     * so the page opens with that exact variation pre-selected.
     */
    private function pageUrl(WC_Product $product, WC_Product $source): ?string
    {
        $base = get_permalink($source->get_id());
        if (!$base) {
            return null;
        }

        if ($product->is_type('variation')) {
            // Keys look like "attribute_pa_color" => "red"; drop "any" (empty) ones.
            $args = array_filter($product->get_variation_attributes());
            if ($args !== []) {
                $base = add_query_arg($args, $base);
            }
        }

        return $base;
    }

    /**
     * Human-readable attributes of a variation (label => value), e.g.
     * ["رنگ" => "قرمز", "سایز" => "M"]. Empty for non-variation products.
     *
     * @return array<string, string>
     */
    private function variationAttributes(WC_Product $product): array
    {
        if (!$product->is_type('variation')) {
            return [];
        }

        $attributes = [];
        foreach ($product->get_variation_attributes() as $key => $value) {
            if ($value === '') {
                continue; // "any" — not a concrete selection.
            }

            $name = str_replace('attribute_', '', (string) $key);
            $label = wc_attribute_label($name);

            if (strpos($name, 'pa_') === 0) {
                $term = get_term_by('slug', $value, $name);
                $attributes[$label] = $term ? $term->name : $value;
            } else {
                $attributes[$label] = $value;
            }
        }

        return $attributes;
    }

    private function imageUrl(WC_Product $product): ?string
    {
        $id = $product->get_image_id();
        if (!$id) {
            return null;
        }
        $url = wp_get_attachment_image_url((int) $id, 'full');

        return $url ?: null;
    }

    /**
     * @return string[]
     */
    private function galleryUrls(WC_Product $product): array
    {
        $urls = [];
        foreach ($product->get_gallery_image_ids() as $id) {
            $url = wp_get_attachment_image_url((int) $id, 'full');
            if ($url) {
                $urls[] = $url;
            }
        }

        return $urls;
    }

    /**
     * @return string[]
     */
    private function categoryNames(WC_Product $product): array
    {
        $terms = get_the_terms($product->get_id(), 'product_cat');
        if (!is_array($terms)) {
            return [];
        }

        return array_values(array_map(static function ($term) {
            return $term->name;
        }, $terms));
    }
}

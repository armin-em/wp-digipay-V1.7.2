<?php

// Included by index.php — NOT a standalone plugin, so it carries no plugin header.
// A second "Plugin Name" here made WordPress list/activate it as a duplicate DigiPay
// plugin at a stale version (1.1.0). The canonical header lives in index.php (v1.7.1).

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('WC_DP_PLUGIN_DIR')) {
    return;
}

// index.php (the plugin entry point) defines WC_DP_VERSION (dynamically from its own header),
// WC_DP_PLUGIN_FILE and WC_DP_PLUGIN_DIR before including this file, so we rely on those
// directly. No fallback re-defines here: a hardcoded version would drift from the index.php
// header (it was stuck at a stale 1.1.0), and this file is never loaded standalone.

add_action('before_woocommerce_init', function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        // Must be the MAIN plugin file (the one WordPress knows as the active plugin), not
        // this included file — otherwise WooCommerce can't match the declaration to the
        // active plugin and still flags it as HPOS-incompatible.
        $wc_dp_main = defined('WC_DP_PLUGIN_FILE') ? WC_DP_PLUGIN_FILE : __FILE__;
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', $wc_dp_main, true);
    }
});

function LoadDPGateway()
{
    if (!function_exists('addDPGatewayToWC') && class_exists('WC_Payment_Gateway') && !class_exists('WCDigiPay')) {

        function addDPGatewayToWC($methods)
        {
            $methods[] = 'WCDigiPay';
            return $methods;
        }

        function addDpCurrenciesToWC($currencies)
        {
            $currencies['IRR'] = __('ریال', 'woocommerce');
            $currencies['IRT'] = __('تومان', 'woocommerce');
            return $currencies;
        }

        function addDpCurrenciesSymbolsToWC($currency_symbol, $currency)
        {
            switch ($currency) {
                case 'IRR':
                    $currency_symbol = 'ریال';
                    break;
                case 'IRT':
                    $currency_symbol = 'تومان';
                    break;
            }
            return $currency_symbol;
        }

        add_filter('woocommerce_payment_gateways',   'addDPGatewayToWC');
        add_filter('woocommerce_currencies',          'addDpCurrenciesToWC');
        add_filter('woocommerce_currency_symbol',     'addDpCurrenciesSymbolsToWC', 10, 2);

        require_once __DIR__ . '/WCDigiPay.php';
    }
    add_action('woocommerce_after_add_to_cart_form',  'digipay_product_page_badge', 10);
    add_action('woocommerce_single_product_summary',  'digipay_product_page_badge', 31);
}

add_action('plugins_loaded', 'LoadDPGateway', 0);

add_action('wp_enqueue_scripts', 'digipay_enqueue_badge_assets');

// ---------------------------------------------------------------------------
// Instalment badge — all product types (simple, variable, grouped, …)
// ---------------------------------------------------------------------------
function digipay_product_page_badge()
{
    global $product;

    // Guard: run once per page even if both hooks fire.
    static $shown = false;
    if ($shown) {
        return;
    }

    // Guard: $product must be a proper WC_Product object.
    if (!$product || !($product instanceof WC_Product)) {
        return;
    }

    if (!digipay_is_product_badge_enabled()) {
        return;
    }

    // Only show when there is something to buy.
    if (!$product->is_in_stock()) {
        return;
    }

    // Use the active price (sale price if one is running, otherwise regular).
    $price = $product->get_price();
    if (!$price || !digipay_validate_badge_amount($price)) {
        return;
    }

    $shown       = true;
    $instalment  = wc_price($price / 4);
    $logo        = digipay_get_badge_logo();
    $settings    = get_option('woocommerce_WCDigiPay_settings', []);
    $is_dark     = ($settings['dark_badge'] ?? 'no') === 'yes';
    $theme_class = $is_dark ? 'digipay-widget--dark' : 'digipay-widget--light';

    echo "
        <div class='digipay-widget {$theme_class}'>
            <img src='" . esc_url($logo) . "' alt='digipay' class='digipay-widget-image' />
            <div class='digipay-widget-content'>
                <div class='digipay-widget-title'>در ۴ قسط با دیجی‌پی</div>
            </div>
        </div>
    ";
}

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/**
 * Whether the instalment badge on single product pages is enabled (WooCommerce gateway setting).
 */
function digipay_is_product_badge_enabled()
{
    $settings = get_option('woocommerce_WCDigiPay_settings', []);

    return (($settings['show_product_badge'] ?? 'yes') === 'yes');
}

function digipay_validate_badge_amount($amount)
{
    $rial = digipay_amount_to_rial($amount);
    return $rial >= 50000;
}

function digipay_amount_to_rial($amountVal, $currency = null)
{
    $amount = (int) $amountVal;

    if (null === $currency) {
        $currency = get_woocommerce_currency();
    }

    $lower = strtolower($currency);

    if (in_array($lower, ['irt', 'toman', 'iran toman', 'iranian toman', 'iran-toman', 'iranian-toman', 'iran_toman', 'iranian_toman', 'تومان', 'تومان ایران'])) {
        return $amount * 10;
    }

    if ($lower === 'irht') {
        return $amount * 10000;
    }

    if ($lower === 'irhr') {
        return $amount * 1000;
    }

    return $amount;
}

function digipay_get_badge_logo()
{
    return apply_filters('WCDigiPay_Badge_Logo', plugins_url('assets/logo.png', WC_DP_PLUGIN_FILE));
}

/**
 * Frontend styles/fonts for product-page badge — served from assets (no CDN).
 */
function digipay_enqueue_badge_assets()
{
    if (!function_exists('is_product') || !is_product()) {
        return;
    }

    if (!digipay_is_product_badge_enabled()) {
        return;
    }

    wp_enqueue_style(
        'digipay-badge',
        plugins_url('assets/css/digipay-badge.css', WC_DP_PLUGIN_FILE),
        [],
        WC_DP_VERSION
    );
}

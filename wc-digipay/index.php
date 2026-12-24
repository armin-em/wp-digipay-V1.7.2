<?php
/*
Plugin Name: درگاه پرداخت دیجی‌پی برای ووکامرس
Version: 1.7.2
Description: افزونه درگاه پرداخت اقساطی و اعتباری دیجی‌پی با نمایش بج اقساط در صفحه محصول
Plugin URI: https://www.mydigipay.com/developers/docs/upg/
Author: Digipay
Author URI: https://www.mydigipay.com/
Requires at least: 6.0
Tested up to: 7.1.2
Requires PHP: 7.4
WC requires at least: 7.1
WC tested up to: 10.7.0
*/
defined( 'ABSPATH' ) || exit;

/*
 * Fail-safe bootstrap. This plugin ships to many stores with varied PHP versions, and on an
 * upgrade a stale older copy may still be active. In those cases we must NEVER fatal — bail
 * out cleanly and show the admin an actionable notice instead. Everything below (and every
 * modern-PHP file it loads) runs only after these gates pass, so this file must stay parseable
 * on old PHP: keep the syntax in this block conservative (no arrow functions / typed props).
 */

// 1) PHP too old for the crawler modules (typed properties, arrow fns, libsodium). Bail before
//    loading anything that would be a parse/fatal error on this PHP.
if ( version_compare( PHP_VERSION, '7.4', '<' ) ) {
    add_action( 'admin_notices', static function () {
        echo '<div class="notice notice-error"><p><strong>DigiPay:</strong> '
            . esc_html__( 'این افزونه به PHP نسخه‌ی ۷.۴ یا بالاتر نیاز دارد؛ لطفاً نسخه‌ی PHP هاست را ارتقا دهید.', 'woocommerce' )
            . '</p></div>';
    } );
    return;
}

// 2) A second copy loaded before us and already defined our constants — bail (its dir wins).
if ( defined( 'WC_DP_VERSION' ) ) {
    add_action( 'admin_notices', static function () {
        echo '<div class="notice notice-error"><p><strong>DigiPay:</strong> '
            . esc_html__( 'چند نسخه از افزونه‌ی دیجی‌پی هم‌زمان نصب است. لطفاً نسخه‌های قدیمی را حذف کنید و فقط یک نسخه فعال بماند.', 'woocommerce' )
            . '</p></div>';
    } );
    return;
}

// 3) We loaded first, but an OLDER DigiPay copy (a DIFFERENT folder) is also active. Step aside
//    (do not define our constants or load our modules) so the two never collide and nothing
//    fatals; let the old copy keep running and tell the admin to remove it so the new one can
//    take over. IMPORTANT: exclude THIS plugin's own folder — whatever it is named — so the
//    plugin never flags itself (the folder is not guaranteed to be exactly "wc-digipay").
$wc_dp_self = strtok( plugin_basename( __FILE__ ), '/' );
$wc_dp_stale = array();
foreach ( (array) get_option( 'active_plugins', array() ) as $wc_dp_active ) {
    $wc_dp_dir = strtok( (string) $wc_dp_active, '/' );
    if ( $wc_dp_dir !== $wc_dp_self && preg_match( '/digipay|wc-dp-/i', (string) $wc_dp_dir ) ) {
        $wc_dp_stale[] = $wc_dp_dir;
    }
}
if ( ! empty( $wc_dp_stale ) ) {
    $wc_dp_stale_list = implode( '، ', array_unique( $wc_dp_stale ) );
    add_action( 'admin_notices', static function () use ( $wc_dp_stale_list ) {
        echo '<div class="notice notice-error"><p><strong>DigiPay:</strong> '
            . esc_html( sprintf(
                /* translators: %s: old plugin folder name(s) */
                __( 'نسخه‌ی قدیمی افزونه‌ی دیجی‌پی هنوز فعال است (%s). لطفاً آن را غیرفعال و حذف کنید تا نسخه‌ی جدید فعال شود.', 'woocommerce' ),
                $wc_dp_stale_list
            ) )
            . '</p></div>';
    } );
    return;
}

$wc_dp_data = get_file_data(
    __FILE__,
    array( 'Version' => 'Version' ),
    'plugin'
);

define( 'WC_DP_VERSION', $wc_dp_data['Version'] );
define( 'WC_DP_PLUGIN_FILE', __FILE__ );
define( 'WC_DP_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
define( 'WC_DP_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );

/**
 * Detect environment
 */
$wc_dp_env = function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production';
switch ( $wc_dp_env ) {
    case 'local':
        define(
            'WC_DP_UPDATE_API',
            'http://localhost:3240/wp-plugin/check-update'
        );
        break;
    case 'production':
    default:
        define(
            'WC_DP_UPDATE_API',
            'https://www.mydigipay.com/wp-plugin/check-update'
        );
        break;
}

require_once WC_DP_PLUGIN_DIR . 'includes/update.php';
require_once WC_DP_PLUGIN_DIR . 'includes/Crawler/Crawler.php';
include_once WC_DP_PLUGIN_DIR . '/wc-dp-gateway.php';
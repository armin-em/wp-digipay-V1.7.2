<?php
defined('ABSPATH') || exit;

function wc_dp_plugin_slug()
{
    $dir = dirname(WC_DP_PLUGIN_BASENAME);

    return ('.' === $dir || '' === $dir) ? 'wc-digipay' : $dir;
}

add_filter('upgrader_source_selection', 'wc_dp_keep_plugin_folder', 10, 4);
function wc_dp_keep_plugin_folder($source, $remote_source, $upgrader, $hook_extra = null)
{
    if (empty($hook_extra['plugin']) || $hook_extra['plugin'] !== WC_DP_PLUGIN_BASENAME) {
        return $source;
    }

    global $wp_filesystem;
    $desired = trailingslashit($remote_source) . wc_dp_plugin_slug();

    if (!$wp_filesystem || trailingslashit($source) === trailingslashit($desired)) {
        return $source;
    }

    return $wp_filesystem->move($source, $desired) ? trailingslashit($desired) : $source;
}

add_filter('pre_set_site_transient_update_plugins', 'wc_dp_check_for_update_production');

function wc_dp_check_for_update_production($transient)
{
    if (empty($transient->checked)) return $transient;

    // This plugin is distributed by us, not by wordpress.org. Drop any entry the
    // directory may have contributed for our slug; only our own check below may
    // offer an update, so a foreign package can never be installed over us.
    unset($transient->response[WC_DP_PLUGIN_BASENAME]);

    $remote = get_transient('wc_dp_update_info');

    if (false === $remote) {
        $response = wp_remote_get(WC_DP_UPDATE_API, [
            'timeout' => 10,
            'user-agent' => 'WC-DigiPay/' . WC_DP_VERSION . '; ' . home_url()
        ]);

        if (is_wp_error($response)) return $transient;
        if (wp_remote_retrieve_response_code($response) !== 200) return $transient;

        $remote = json_decode(wp_remote_retrieve_body($response));
        if (empty($remote) || empty($remote->version) || empty($remote->download_url)) return $transient;

        set_transient('wc_dp_update_info', $remote, 6 * HOUR_IN_SECONDS);
    }

    if (version_compare(WC_DP_VERSION, $remote->version, '>=')) return $transient;

    $update = new stdClass();
    $update->slug = wc_dp_plugin_slug();
    $update->plugin = WC_DP_PLUGIN_BASENAME;
    $update->new_version = $remote->version;
    $update->package = $remote->download_url;
    $update->tested = $remote->tested ?? '';
    $update->requires = $remote->requires ?? '';
    // WordPress reads `requires`/`tested` as WORDPRESS versions and `requires_php` as the
    // PHP minimum. Map the PHP requirement into its own field so a PHP version never leaks
    // into the WordPress-version gate (which would wrongly block the update on every site).
    $update->requires_php = $remote->requires_php ?? '';

    $transient->response[WC_DP_PLUGIN_BASENAME] = $update;

    return $transient;
}

add_filter('plugins_api', 'wc_dp_plugin_information_production', 20, 3);
function wc_dp_plugin_information_production($result, $action, $args)
{
    if ($action !== 'plugin_information' || empty($args->slug) || $args->slug !== wc_dp_plugin_slug()) return $result;

    $remote = get_transient('wc_dp_update_info');
    if (!$remote) return $result;

    return (object)[
        'name' => 'درگاه پرداخت دیجی‌پی برای ووکامرس',
        'slug' => wc_dp_plugin_slug(),
        'version' => $remote->version,
        'author' => '<a href="https://www.mydigipay.com/">Digipay</a>',
        'homepage' => 'https://www.mydigipay.com/',
        'requires' => $remote->requires ?? '',
        'tested' => $remote->tested ?? '',
        'requires_php' => $remote->requires_php ?? '',
        'sections' => [
            'description' => 'درگاه رسمی دیجی‌پی برای ووکامرس',
            'changelog' => $remote->changelog ?? '<p>تغییری ثبت نشده است.</p>'
        ]
    ];
}

add_action('admin_notices', 'wc_dp_update_admin_notice_production');
function wc_dp_update_admin_notice_production()
{
    if (!current_user_can('update_plugins')) return;

    $remote = get_transient('wc_dp_update_info');
    if (!$remote || empty($remote->version)) return;
    if (version_compare(WC_DP_VERSION, $remote->version, '>=')) return;

    echo '<div class="notice notice-info is-dismissible">';
    echo '<p>🔔 <strong>درگاه پرداخت دیجی‌پی</strong>: نسخه جدید <strong>' . esc_html($remote->version) . '</strong> منتشر شده است. ';
    echo '<a href="' . esc_url(admin_url('plugins.php')) . '">برای بروزرسانی کلیک کنید</a></p>';
    echo '</div>';
}

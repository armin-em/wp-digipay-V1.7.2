<?php

if (!defined('ABSPATH')) {
    exit;
}
if (!class_exists('DPGateway')) {
    include_once __DIR__ . '/DPGateway.php';
}
if (!class_exists('Utilities')) {
    include_once __DIR__ . '/Utilities.php';
}

class WCDigiPay extends WC_Payment_Gateway
{
    private $failedMassage;
    private $successMassage;

    public function __construct()
    {
        $this->id = 'WCDigiPay';
        $this->method_title = __('درگاه پرداخت اقساطی و اعتباری دیجی‌پی', 'woocommerce');
        $this->method_description = __('تنظیمات درگاه پرداخت هوشمند دیجی‌پی برای ووکامرس', 'woocommerce');
        $this->icon = apply_filters('WCDigiPay_Logo', plugins_url('assets/logo.png', WC_DP_PLUGIN_FILE));
        $this->has_fields = false;
        $this->supports = ['refunds'];

        $this->init_form_fields();
        $this->init_settings();

        $this->title = __('درگاه اعتباری دیجی‌پی در ۴ قسط', 'woocommerce');
//        $this->description = nl2br(__('پرداخت در ۴ قسط', 'woocommerce'));
        $this->successMassage = $this->settings['success_massage'] ?? '';
        $this->failedMassage = $this->settings['failed_massage'] ?? '';

        if (version_compare(WOOCOMMERCE_VERSION, '2.0.0', '>=')) {
            add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
        } else {
            add_action('woocommerce_update_options_payment_gateways', array($this, 'process_admin_options'));
        }

        add_action('woocommerce_receipt_' . $this->id, array($this, 'digiPayPaymentRequest'));
        add_action('woocommerce_api_' . strtolower(get_class($this)), array($this, 'digiPayPaymentCallback'), 1000);
        add_action('woocommerce_process_shop_order_meta', array($this, 'digipayUpdateCustomOrderFields'), 1000);
        add_action('add_meta_boxes', array($this, 'digipayAddCustomBox'));
        add_action('add_meta_boxes_shop_order', array($this, 'digipayAddCustomBox'));
        add_action('admin_head', array($this, 'digipayPreAddCustomBox'), 1);
        add_action('admin_enqueue_scripts', array($this, 'digipay_enqueue_admin_styles'));
    }

    public function process_refund($order_id, $amount = null, $reason = '')
    {
        $order = wc_get_order($order_id);
        if (!$order) {
            return new WP_Error(400, 'سفارش یافت نشد');
        }
        // HPOS-safe: order meta via the WC order CRUD, not get_post_meta() on the id.
        $trackingCode = $order->get_meta('dp_tracking_code');
        $type = $order->get_meta('dp_type');

        if (empty($trackingCode)) {
            $trackingCode = $order->get_meta('_dp_tracking_code');
        }
        if ($type === '') {
            $type = $order->get_meta('_dp_type');
        }

        if (empty($trackingCode) || (!isset($type) || $type === '')) {
            return new WP_Error(400, 'داده های دیتابیس ناقص است، لطفا با پشتیبانی دیجی‌پی تماس بگیرید.');
        }

        if (empty($amount) || $amount > $order->get_total()) {
            return new WP_Error(400, 'مبلغ ریفاند از مبلغ باقیمانده سفارش بیشتر است');
        }

        $currency = $order->get_currency();

        try {
            $amount = (int)$this->convertToIRR($amount, $currency);
        } catch (Exception $e) {
            return new WP_Error(400, $e->getMessage());
        }

        try {
            $dp = $this->digipayInit();
            $refundCode = $dp->refund($amount, $order->get_id() . '___' . rand(1, 1000), $trackingCode, $type, $reason);
            if ($refundCode) {
                $order->add_order_note(sprintf(__('ریفاند توسط دیجی‌پی انجام شد .<br/> کد رهگیری : %s<br/>مبلغ : %s', 'woocommerce'), $refundCode, $amount), 1);
                return true;
            } else {
                return new WP_Error(400, 'خطای ناشناخته ای رخ داده است');
            }
        } catch (\Throwable $e) {
            return new WP_Error(400, $e->getMessage());
        }
    }

    public function process_admin_options()
    {
        if (isset($_POST['woocommerce_WCDigiPay_enabled'])) {
            $this->init_settings();
            $this->settings['access_token'] = null;
            $this->settings['refresh_token'] = null;
            update_option(WC_Settings_API::get_option_key(), $this->settings, 'yes');
        }
        return parent::process_admin_options();
    }

    public function init_form_fields()
    {
        $this->form_fields = apply_filters('WCDigiPay_Config', [
                'enabled' => [
                        'title' => __('وضعیت درگاه', 'woocommerce'),
                        'type' => 'checkbox',
                        'label' => __('فعالسازی درگاه دیجی‌پی', 'woocommerce'),
                        'description' => __('برای فعالسازی درگاه انتخاب کنید', 'woocommerce'),
                        'default' => 'yes',
                        'desc_tip' => true,
                ],
                'username' => [
                        'title' => __('نام کاربری', 'woocommerce'),
                        'type' => 'text',
                        'description' => __('نام کاربری دریافتی از دیجی‌پی', 'woocommerce'),
                        'default' => '',
                        'desc_tip' => true,
                ],
                'password' => [
                        'title' => __('رمزعبور', 'woocommerce'),
                        'type' => 'text',
                        'description' => __('رمز عبور دریافتی از دیجی‌پی', 'woocommerce'),
                        'default' => '',
                        'desc_tip' => true,
                ],
                'client_id' => [
                        'title' => __('Client ID', 'woocommerce'),
                        'type' => 'text',
                        'description' => __('Client ID دریافتی از دیجی‌پی', 'woocommerce'),
                        'default' => '',
                        'desc_tip' => true,
                ],
                'client_secret' => [
                        'title' => __('Client Secret', 'woocommerce'),
                        'type' => 'text',
                        'description' => __('Client Secret دریافتی از دیجی‌پی', 'woocommerce'),
                        'default' => '',
                        'desc_tip' => true,
                ],
                'show_product_badge' => [
                        'title' => __('نمایش بج صفحه محصول', 'woocommerce'),
                        'type' => 'checkbox',
                        'label' => __('نمایش بج دیجی‌پی (اقساط) در صفحه محصول', 'woocommerce'),
                        'description' => __('در صورت غیرفعال بودن، بج اقساط در صفحه محصول نمایش داده نمی‌شود.', 'woocommerce'),
                        'default' => 'yes',
                        'desc_tip' => true,
                ],
                'dark_badge' => [
                        'title' => __('تم تیره بج صفحه محصول', 'woocommerce'),
                        'type' => 'checkbox',
                        'label' => __('استفاده از تم تیره برای بج دیجی‌پی در صفحه محصول', 'woocommerce'),
                        'description' => __('با انتخاب تم تیره، متن با رنگ سفید نمایش داده می‌شود و در پس‌زمینه روشن خوانا نیست.', 'woocommerce'),
                        'default' => 'no',
                        'desc_tip' => true,
                ],
                'success_massage' => [
                        'title' => __('پیام پرداخت موفق', 'woocommerce'),
                        'type' => 'textarea',
                        'description' => __('متن پیامی که میخواهید بعد از پرداخت موفق به کاربر نمایش دهید را وارد نمایید. همچنین می توانید از کد {ref_code} برای نمایش کد رهگیری دیجی‌پی استفاده نمایید.', 'woocommerce'),
                        'default' => __('با تشکر از شما . سفارش شما با موفقیت پرداخت شد .', 'woocommerce'),
                ],
                'failed_massage' => [
                        'title' => __('پیام پرداخت ناموفق', 'woocommerce'),
                        'type' => 'textarea',
                        'description' => __('متن پیامی که میخواهید بعد از پرداخت ناموفق به کاربر نمایش دهید را وارد نمایید. همچنین می توانید از شورت کد {error} برای نمایش دلیل خطای رخ داده استفاده نمایید.', 'woocommerce'),
                        'default' => __('پرداخت شما ناموفق بوده است . لطفا مجددا تلاش نمایید.', 'woocommerce'),
                ],
        ]);
    }

    public function process_payment($order_id)
    {
        $order = new WC_Order($order_id);
        return [
                'result' => 'success',
                'redirect' => $order->get_checkout_payment_url(true),
        ];
    }

    public function convertToIRR($amount, $currency)
    {
        switch ($currency) {
            case 'IRHR':
                return $amount * 1000;
            case 'IRHT':
                return $amount * 10000;
            case 'IRR':
                return $amount;
            case 'IRT':
                return $amount * 10;
            default:
                throw new Exception('این ارز در دیجی‌پی پشتیبانی نمیشود');
        }
    }

    public function digiPayPaymentRequest($order_id)
    {
        global $woocommerce;

        $order = new WC_Order($order_id);

        // Idempotent ticket reuse (tab-switch / reload safety): if a still-valid gateway
        // ticket already exists for this order, resume THAT one instead of minting a new
        // ticket with a new providerId — a reload would otherwise desync the id the callback
        // verifies against and bounce the payment back to checkout. Cleared on gateway return.
        $pendingUrl = (string) $order->get_meta('_dp_pending_ticket_url');
        if ($pendingUrl !== '' && (time() - (int) $order->get_meta('_dp_pending_ticket_at')) < 3 * MINUTE_IN_SECONDS) {
            wp_redirect($pendingUrl);
            exit;
        }

        echo '<form action="" method="POST" class="dp-checkout" id="dp-checkout">'
                . '<input type="submit" name="dp_submit" class="button alt" id="dp-payment-button" value="' . __('پرداخت', 'woocommerce') . '"/>'
                . '<a class="button cancel" href="' . wc_get_checkout_url() . '">' . __('بازگشت', 'woocommerce') . '</a>'
                . '</form><br/>';

        $woocommerce->session->dp_order_id = $order_id;

        $currency = $order->get_currency();

        try {
            $amount = (int)$this->convertToIRR($order->get_total(), $currency);
        } catch (Exception $e) {
            wc_add_notice($e->getMessage(), 'error');
            exit;
        }

        $callbackUrl = add_query_arg('wc_order', $order_id, WC()->api_request_url('WCDigiPay'));
        $mobile = $order->get_billing_phone();

        $attempt = (int)$order->get_meta('_dp_provider_attempt');
        $attempt++;
        $resID = $order->get_order_number() . '___' . $attempt;
        $order->update_meta_data('_dp_provider_attempt', $attempt);
        $order->update_meta_data('_dp_provider_id', $resID);
        $order->save();

        $dp = $this->digipayInit();

        if (empty($mobile)) {
            echo 'برای استفاده از درگاه پرداخت دیجی‌پی ثبت شماره تماس خریدار الزامیست';
            return;
        }

        $mobile = Utilities::mobileNumberStandardizer($mobile);
        if (!$mobile) {
            echo 'شماره تماس خریدار معتبر نیست';
            return;
        }

        $cartContent = $woocommerce->cart->get_cart_contents();
        $items = [];

        foreach ($cartContent as $content) {
            $items[] = [
                    'sellerId' => 1,
                    'supplierId' => 1,
                    'productCode' => $content['data']->get_sku() ?? $content['product_id'],
                    'brand' => '',
                    'productType' => 1,
                    'count' => $content['quantity'],
                    'categoryId' => $content['data']->get_category_ids()[0] ?? '0',
            ];
        }

        try {
            $result = $dp->createTicket($amount, $resID, $callbackUrl, $items, $mobile);
            // Cache the ticket so a reload within its validity window resumes the same
            // payment instead of creating a new one (see the reuse note at the top).
            $order->update_meta_data('_dp_pending_ticket_url', $result);
            $order->update_meta_data('_dp_pending_ticket_at', time());
            $order->save();
            return wp_redirect($result);
        } catch (Exception $e) {
            echo $e->getMessage();
            $message = sprintf(__('خطا در هنگام ارسال به بانک : %s', 'woocommerce'), ' تراکنش ناموفق بود - خطا : ' . $e->getMessage());
            $order->add_order_note($message);
            wc_add_notice($message, 'error');
        }
    }

    public function digiPayPaymentCallback()
    {
        global $woocommerce;

        if (isset($_GET['wc_order'])) {
            $order_id = absint($_GET['wc_order']);
        } else {
            $order_id = $woocommerce->session->dp_order_id;
            unset($woocommerce->session->dp_order_id);
        }

        if ($order_id) {
            $order = new WC_Order($order_id);
            // The gateway interaction has concluded — drop the cached ticket so a later
            // pay-page load mints a fresh one instead of resuming a consumed/failed ticket.
            if ((string) $order->get_meta('_dp_pending_ticket_url') !== '') {
                $order->delete_meta_data('_dp_pending_ticket_url');
                $order->delete_meta_data('_dp_pending_ticket_at');
                $order->save();
            }
            $result = isset($_POST['result']) ? sanitize_text_field(wp_unslash($_POST['result'])) : '';
            $amount = isset($_POST['amount']) ? sanitize_text_field(wp_unslash($_POST['amount'])) : '';
            $trackingCode = isset($_POST['trackingCode']) ? sanitize_text_field(wp_unslash($_POST['trackingCode'])) : '';
            $type = !empty($_POST['type']) ? sanitize_text_field(wp_unslash($_POST['type'])) : '0';

            if ($order->get_status() !== 'completed') {
                if ($result === 'SUCCESS') {
                    $currency = $order->get_currency();
                    $orderAmount = (int)$this->convertToIRR($order->get_total(), $currency);
                    $dp = $this->digipayInit();

                    try {
                        if ($amount != $orderAmount) {
                            wc_add_notice('مبلغ پرداختی با سفارش مطابقت ندارد', 'error');
                            return wp_redirect(wc_get_checkout_url());
                        }

                        try {
                            $providerId = $order->get_meta('_dp_provider_id');
                            if (empty($providerId)) {
                                $providerId = $order_id;
                            }
                            $verifyResult = $dp->verifyTicket($trackingCode, $providerId, $type);
                            if ($verifyResult === true) {
                                // HPOS-safe: transaction_id is a CORE order field — use its setter (not
                                // meta, which WC won't persist for internal keys); dp_* are custom meta.
                                // payment_complete() below also sets the transaction id and saves.
                                $order->set_transaction_id($trackingCode);
                                $order->update_meta_data('_dp_tracking_code', $trackingCode);
                                $order->update_meta_data('_dp_type', $type);
                                $order->save();

                                if (in_array($type, ['5', '13'])) {
                                    try {
                                        $products = array_map(function ($item) {
                                            return $item['name'];
                                        }, $order->get_items());
                                        $dp->deliverOrder($trackingCode, $order_id, array_values($products), $type);
                                    } catch (\Throwable $e) {
                                        wc_get_logger()->error('DigiPay Deliver Error: ' . $e->getMessage(), ['source' => 'digipay']);
                                    }
                                }

                                $order->payment_complete($trackingCode);
                                $woocommerce->cart->empty_cart();
                                $order->add_order_note(sprintf(__('پرداخت موفقیت آمیز بود .<br/> کد رهگیری : %s', 'woocommerce'), $trackingCode), 1);

                                $msg = str_replace('{transaction_id}', $trackingCode, wpautop(wptexturize($this->successMassage)));
                                if ($msg) {
                                    wc_add_notice($msg, 'success');
                                }
                                wp_redirect(add_query_arg('wc_status', 'success', $this->get_return_url($order)));
                            } else {
                                $msg = str_replace(['{transaction_id}', '{fault}'], [$trackingCode, 'خطا در تایید تراکنش'], wpautop(wptexturize($this->failedMassage)));
                                if ($msg) {
                                    wc_add_notice($msg, 'error');
                                }
                                return wp_redirect(wc_get_checkout_url());
                            }
                        } catch (\Throwable $e) {
                            $msg = str_replace(['{transaction_id}', '{fault}'], [$trackingCode, $e->getMessage()], wpautop(wptexturize($this->failedMassage)));
                            if ($msg) {
                                wc_add_notice($msg, 'error');
                            }
                            return wp_redirect(wc_get_checkout_url());
                        }
                    } catch (Exception $e) {
                        $msg = str_replace(['{transaction_id}', '{fault}'], [$trackingCode, $e->getMessage()], wpautop(wptexturize($this->failedMassage)));
                        if ($msg) {
                            wc_add_notice($msg, 'error');
                        }
                        return wp_redirect(wc_get_checkout_url());
                    }
                } else {
                    $msg = str_replace(['{transaction_id}', '{fault}'], [$trackingCode, 'تراکنش ناموفق بود'], wpautop(wptexturize($this->failedMassage)));
                    if ($msg) {
                        wc_add_notice($msg, 'error');
                    }
                    return wp_redirect(wc_get_checkout_url());
                }
            }

            $msg = str_replace('{transaction_id}', $order->get_transaction_id(), wpautop(wptexturize($this->successMassage)));
            if ($msg) {
                wc_add_notice($msg, 'success');
            }
            return wp_redirect(add_query_arg('wc_status', 'success', $this->get_return_url($order)));
        }

        $msg = str_replace('{fault}', __('شماره سفارش وجود ندارد .', 'woocommerce'), wpautop(wptexturize($this->failedMassage)));
        if ($msg) {
            wc_add_notice($msg, 'error');
        }
        return wp_redirect(wc_get_checkout_url());
    }

    private function digipayInit()
    {
        $this->init_settings();

        $hook = function ($accessToken, $refreshToken) {
            $this->settings['access_token'] = $accessToken;
            $this->settings['refresh_token'] = $refreshToken;
            update_option(WC_Settings_API::get_option_key(), $this->settings, 'yes');
            return true;
        };

        return new DPGateway($this->settings, $hook);
    }

    public function digipayHandleCustomOrderFields($post)
    {
        $id = null;
        if (!$post instanceof WP_Post) {
            try {
                $id = $post->get_id();
            } catch (\Throwable $e) {
                $id = $post->ID;
            }
        } else {
            $id = $post->ID;
        }

        $trackingCode = '';
        $type = '';
        // HPOS-safe: load the order and read its meta via CRUD, not get_post_meta() on the id.
        $order = !empty($id) ? wc_get_order($id) : false;
        if ($order) {
            $trackingCode = $order->get_meta('dp_tracking_code');
            if (empty($trackingCode)) {
                $trackingCode = $order->get_meta('_dp_tracking_code');
            }
            $type = $order->get_meta('dp_type');
            if ($type === '') {
                $type = $order->get_meta('_dp_type');
            }
        }
        ?>
        <div class="form-field form-field-wide">
            <label for="_dp_tracking_code">کد رهگیری تراکنش</label>
            <input type="text" id="_dp_tracking_code" name="_dp_tracking_code"
                   value="<?php echo esc_attr($trackingCode); ?>">
        </div>
        <div class="form-field form-field-wide">
            <label for="_dp_type">نوع</label>
            <select class="digipay-order-type-select" id="_dp_type" name="_dp_type">
                <option value="" <?php echo $type === null ? 'selected' : ''; ?>>نامشخص</option>
                <option value="0" <?php echo $type == '0' ? 'selected' : ''; ?>>IPG</option>
                <option value="11" <?php echo $type == '11' ? 'selected' : ''; ?>>WALLET</option>
                <option value="5" <?php echo $type == '5' ? 'selected' : ''; ?>>CREDIT</option>
                <option value="13" <?php echo $type == '13' ? 'selected' : ''; ?>>BNPL</option>
                <option value="24" <?php echo $type == '24' ? 'selected' : ''; ?>>CREDIT-CARD</option>
            </select>
        </div>
        <?php
        wp_nonce_field('save_custom_order_meta_box', 'custom_order_meta_box_nonce');
    }

    public function digipayUpdateCustomOrderFields($order_id)
    {
        // Verify the meta-box nonce (rendered in digipayAddCustomBox) to block CSRF,
        // and confirm the current user may edit this order.
        if (!isset($_POST['custom_order_meta_box_nonce'])
            || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['custom_order_meta_box_nonce'])), 'save_custom_order_meta_box')) {
            return;
        }
        if (!current_user_can('edit_shop_order', $order_id)) {
            return;
        }

        // HPOS-safe: mutate order meta via the WC order CRUD, not (delete|update)_post_meta().
        $order = wc_get_order($order_id);
        if (!$order) {
            return;
        }

        if (isset($_POST['_dp_tracking_code'])) {
            $trackingCode = sanitize_text_field(wp_unslash($_POST['_dp_tracking_code']));
            $order->delete_meta_data('_dp_tracking_code');
            $order->update_meta_data('_dp_tracking_code', $trackingCode);
            // transaction_id is a core order field — set it via the proper API, not as meta.
            $order->set_transaction_id($trackingCode);
        }
        if (isset($_POST['_dp_type'])) {
            $type = sanitize_text_field(wp_unslash($_POST['_dp_type']));
            $order->delete_meta_data('_dp_type');
            $order->update_meta_data('_dp_type', $type);
        }
        $order->save();
    }

    public function digipayPreAddCustomBox()
    {
        $is_custom_orders_page = isset($_GET['page'], $_GET['action']) && $_GET['page'] === 'wc-orders' && $_GET['action'] === 'edit';
        if ($is_custom_orders_page) {
            $this->digipayAddCustomBox();
        }
    }

    public function digipay_enqueue_admin_styles($hook_suffix)
    {
        $load_hpos_edit = isset($_GET['page'], $_GET['action']) && $_GET['page'] === 'wc-orders' && $_GET['action'] === 'edit';

        $load_classic_edit = ($hook_suffix === 'post.php' || $hook_suffix === 'post-new.php');
        if ($load_classic_edit) {
            $screen = function_exists('get_current_screen') ? get_current_screen() : null;
            if (!$screen || $screen->post_type !== 'shop_order') {
                $load_classic_edit = false;
            }
        }

        if (!$load_hpos_edit && !$load_classic_edit) {
            return;
        }

        wp_enqueue_style(
                'digipay-admin',
                plugins_url('assets/css/digipay-admin.css', WC_DP_PLUGIN_FILE),
                [],
                defined('WC_DP_VERSION') ? WC_DP_VERSION : '1.0.0'
        );
    }

    public function digipayAddCustomBox()
    {
        $current_screen = get_current_screen();
        $is_custom_orders_page = isset($_GET['page'], $_GET['action']) && $_GET['page'] === 'wc-orders' && $_GET['action'] === 'edit';
        $screen = $is_custom_orders_page
                ? $current_screen->id
                : (wc_get_container()->get(Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class)->custom_orders_table_usage_is_enabled()
                        ? wc_get_page_screen_id('shop-order')
                        : 'shop_order');

        add_meta_box(
                'dp_meta_box',
                'داده های درگاه پرداخت دیجی‌پی',
                array($this, 'digipayHandleCustomOrderFields'),
                $screen,
                'side',
                'high'
        );
    }
}

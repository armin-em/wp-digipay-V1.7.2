<?php

declare(strict_types=1);

namespace DigiPay\Crawler;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Admin settings screen for the DigiPay crawler.
 *
 * Intentionally lean: the pull feed is always on (passive, read-only), so the
 * only merchant-controlled setting is whether the outbound change webhook may
 * push. Everything else is read-only diagnostics plus a product preview.
 */
class AdminPage
{
    public const MENU_SLUG = 'digipay-crawler';

    public const GATEWAY_ID = 'WCDigiPay';
    public const SETTINGS_GROUP = 'digipay_crawler_settings';
    public const WEBHOOK_ENABLED_OPTION = 'wc_dp_crawler_webhook_enabled';

    private const REACHABILITY_TRANSIENT = 'dp_crawler_reachability';

    private ProductMapper $mapper;

    public function __construct(?ProductMapper $mapper = null)
    {
        $this->mapper = $mapper ?? new ProductMapper();
    }

    public function register_hooks(): void
    {
        add_action('admin_menu', [$this, 'add_menu']);
        add_filter('parent_file', [$this, 'highlight_menu']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_init', [$this, 'maybe_handle_actions']);
    }

    private function pageUrl(): string
    {
        return admin_url('admin.php?page=' . self::MENU_SLUG);
    }

    /**
     * Whether the outbound product-change webhook is allowed to push.
     */
    public static function isWebhookEnabled(): bool
    {
        return get_option(self::WEBHOOK_ENABLED_OPTION, '1') === '1';
    }

    public static function gatewaySettingsUrl(): string
    {
        return admin_url('admin.php?page=wc-settings&tab=checkout&section=' . strtolower(self::GATEWAY_ID));
    }

    public function add_menu(): void
    {
        add_menu_page(
            __('دیجی‌پی', 'woocommerce'),
            __('دیجی‌پی', 'woocommerce'),
            'manage_woocommerce',
            self::MENU_SLUG,
            [$this, 'render_page'],
            'dashicons-cart',
            58
        );

        add_submenu_page(
            self::MENU_SLUG,
            __('کراولر', 'woocommerce'),
            __('کراولر', 'woocommerce'),
            'manage_woocommerce',
            self::MENU_SLUG,
            [$this, 'render_page']
        );

        // A submenu slug containing ".php" is emitted as a plain link, so the gateway
        // settings stay where WooCommerce owns them (and keep their save handling)
        // while still being reachable from the DigiPay menu.
        add_submenu_page(
            self::MENU_SLUG,
            __('تنظیمات درگاه پرداخت', 'woocommerce'),
            __('تنظیمات درگاه پرداخت', 'woocommerce'),
            'manage_woocommerce',
            'admin.php?page=wc-settings&tab=checkout&section=' . strtolower(self::GATEWAY_ID)
        );
    }

    /**
     * Keep the DigiPay menu open while the user is on the gateway settings screen,
     * which otherwise highlights WooCommerce.
     */
    public function highlight_menu(string $parentFile): string
    {
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        $section = isset($_GET['section']) ? strtolower(sanitize_key(wp_unslash($_GET['section']))) : '';

        if ($page === 'wc-settings' && $section === strtolower(self::GATEWAY_ID)) {
            return self::MENU_SLUG;
        }

        return $parentFile;
    }

    public function register_settings(): void
    {
        register_setting(self::SETTINGS_GROUP, self::WEBHOOK_ENABLED_OPTION, [
            'type' => 'string',
            'sanitize_callback' => [$this, 'sanitize_checkbox'],
            'default' => '1',
        ]);
    }

    /**
     * @param mixed $value
     */
    public function sanitize_checkbox($value): string
    {
        return $value ? '1' : '0';
    }

    public function render_page(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        echo '<div class="wrap dp-crawler">';
        $this->renderStyles();
        echo '<h1>' . esc_html__('کراولر دیجی‌پی', 'woocommerce') . '</h1>';

        $this->renderTestNotice();
        $this->renderWebhookForm();
        $this->renderWebhookStatus();
        $this->renderPushAuthStatus();
        $this->renderDiagnostics();
        $this->renderReachability();
        $this->renderAltCron();
        $this->renderPreview();
        $this->renderCopyScript();

        echo '</div>';
    }

    /* --------------------------------------------------------------------- */
    /* Sections                                                              */
    /* --------------------------------------------------------------------- */

    private function renderWebhookForm(): void
    {
        $this->openCard(__('تنظیمات', 'woocommerce'));

        echo '<form method="post" action="options.php">';
        settings_fields(self::SETTINGS_GROUP);

        echo '<label class="dp-toggle"><input type="checkbox" name="' . esc_attr(self::WEBHOOK_ENABLED_OPTION) . '" value="1" ' . checked(self::isWebhookEnabled(), true, false) . ' /> ';
        echo '<span>' . esc_html__('ارسال خودکار تغییرات قیمت/موجودی به دیجی‌پی', 'woocommerce') . '</span></label>';
        echo '<p class="dp-desc">' . esc_html__('خواندن محصولات توسط دیجی‌پی (pull) همیشه فعال است و اینجا قابل خاموش‌کردن نیست؛ این گزینه فقط ارسال فعال (push) را کنترل می‌کند.', 'woocommerce') . '</p>';

        echo '<div class="dp-actions">';
        submit_button(__('ذخیره', 'woocommerce'), 'primary', 'submit', false);
        echo '</div>';
        echo '</form>';

        echo '<p class="dp-desc"><a href="' . esc_url(self::gatewaySettingsUrl()) . '">'
            . esc_html__('تنظیمات درگاه پرداخت دیجی‌پی ←', 'woocommerce') . '</a></p>';

        $this->closeCard();
    }

    private function renderWebhookStatus(): void
    {
        $queue = new \DigiPay\Crawler\Webhook\WebhookQueue();
        $pending = $queue->countPending();
        $failed = $queue->countFailed();
        $lastRun = \DigiPay\Crawler\Webhook\QueueRunner::lastRunAt();
        $nextTs = \DigiPay\Crawler\Webhook\QueueRunner::nextScheduledTimestamp();

        $this->openCard(__('وضعیت صف وب‌هوک', 'woocommerce'));
        echo '<div class="dp-list">';
        $this->statusRow(__('در انتظار ارسال', 'woocommerce'), esc_html((string) $pending), $pending === 0);
        $this->statusRow(
            __('ناموفق (پس از حداکثر تلاش)', 'woocommerce'),
            $failed > 0
                ? esc_html(sprintf(/* translators: %d: count */ __('%d مورد — اتصال/توکن push را بررسی کنید', 'woocommerce'), $failed))
                : esc_html('0'),
            $failed === 0
        );
        $this->statusRow(__('آخرین اجرا', 'woocommerce'), esc_html($this->formatUtc($lastRun)), $lastRun !== null);
        $this->statusRow(
            __('اجرای بعدی (WP-Cron)', 'woocommerce'),
            $nextTs ? esc_html($this->formatLocal($nextTs)) : esc_html__('زمان‌بندی نشده', 'woocommerce'),
            $nextTs !== null
        );
        echo '</div>';
        $this->closeCard();
    }

    private function renderPushAuthStatus(): void
    {
        $hasToken = \DigiPay\Crawler\Webhook\WebhookSender::hasAccessToken();
        $hasUrl = \DigiPay\Crawler\Webhook\WebhookSender::hasEndpoint();
        $ready = \DigiPay\Crawler\Webhook\WebhookSender::isConfigured();

        $this->openCard(__('وضعیت احراز هویت ارسال (push)', 'woocommerce'));
        echo '<div class="dp-list">';
        $this->statusRow(
            __('توکن دسترسی دیجی‌پی', 'woocommerce'),
            $hasToken ? esc_html__('موجود است', 'woocommerce') : esc_html__('موجود نیست — ابتدا احراز هویت درگاه دیجی‌پی را کامل کنید', 'woocommerce'),
            $hasToken
        );
        $this->statusRow(
            __('آدرس مقصد وب‌هوک', 'woocommerce'),
            $hasUrl ? esc_html__('تنظیم شده', 'woocommerce') : esc_html__('تنظیم نشده', 'woocommerce'),
            $hasUrl
        );
        $this->statusRow(
            __('نتیجه', 'woocommerce'),
            $ready ? esc_html__('آماده‌ی ارسال', 'woocommerce') : esc_html__('پیکربندی ناقص است', 'woocommerce'),
            $ready
        );
        echo '</div>';

        echo '<form method="post">';
        wp_nonce_field('dp_crawler_test_webhook');
        echo '<input type="hidden" name="dp_action" value="test_webhook" />';
        echo '<div class="dp-actions">';
        submit_button(__('ارسال وب‌هوک تستی', 'woocommerce'), 'secondary', 'submit', false, $ready ? [] : ['disabled' => 'disabled']);
        echo '</div>';
        echo '</form>';
        $this->closeCard();
    }

    private function renderDiagnostics(): void
    {
        $this->openCard(
            __('وضعیت و تشخیص', 'woocommerce'),
            __('مواردی که معمولاً کراولر را روی سایت مرچنت می‌شکنند. سبز یعنی مشکلی نیست؛ در غیر این صورت متن راهنما را دنبال کنید.', 'woocommerce')
        );
        echo '<div class="dp-list">';

        // --- informational context (always shown) ---
        $endpoint = rest_url(ProductFeedController::NAMESPACE . ProductFeedController::ROUTE);
        $this->statusRow(__('آدرس فید محصولات', 'woocommerce'), '<code class="dp-inline">' . esc_html($endpoint) . '</code>', true);

        $audience = TokenValidator::currentAudience();
        $this->statusRow(__('دامنه‌ی مورد انتظار (aud)', 'woocommerce'), esc_html($audience), $audience !== '');

        $keyConfigured = false;
        foreach (TokenValidator::describePublicKeys() as $label => $info) {
            if (!empty($info['valid'])) {
                $keyConfigured = true;
                if (!empty($info['fingerprint'])) {
                    $this->statusRow(
                        __('اثرانگشت کلید', 'woocommerce'),
                        esc_html(sprintf(/* translators: 1: key label, 2: fingerprint */ __('%1$s — %2$s', 'woocommerce'), $label, $info['fingerprint'])),
                        true
                    );
                }
            }
        }

        // Behavioural cache probe: fetch our own /version WITHOUT a token, using the same unique
        // `_dpnc` cache-buster the crawler adds to every request. A correct setup returns 401; a
        // 200 here means the cache serves stored responses even for a unique URL (rare — e.g. the
        // cache is configured to drop query strings), which is the only case that could still
        // leak, so it is worth flagging.
        $versionUrl = add_query_arg('_dpnc', (string) time(), rest_url(VersionController::NAMESPACE . VersionController::ROUTE));
        $versionCode = $this->probe($versionUrl);
        $endpointCached = $versionCode === 200 ? true : ($versionCode === 401 ? false : null);

        // --- actionable self-diagnostic checks (the environment gotchas from acceptance) ---
        $checks = self::environmentChecks(
            function_exists('rest_get_server') && in_array('digipay/v1', (array) rest_get_server()->get_namespaces(), true),
            function_exists('sodium_crypto_sign_verify_detached'),
            get_option('permalink_structure') !== '',
            $keyConfigured,
            self::duplicatePluginFolders(),
            $endpointCached
        );
        foreach ($checks as $check) {
            $prefix = $check['status'] === 'warn' ? '⚠️ ' : '';
            $this->statusRow(esc_html($check['label']), esc_html($prefix . $check['detail']), $check['status'] === 'ok');
        }

        echo '</div>';
        $this->closeCard();
    }

    /**
     * Pure decision core for the self-diagnostic (unit-testable, no WordPress). Returns a list
     * of {@code ['label' => string, 'status' => 'ok'|'warn'|'fail', 'detail' => string]}.
     *
     * @param list<string> $duplicatePlugins stale duplicate plugin folders of this plugin
     * @param ?bool         $endpointCached  behavioural probe of /version WITHOUT a token:
     *                                        true = a cache served a 200 (leak), false = 401
     *                                        (not cached / correctly excluded), null = unknown.
     * @return list<array{label:string,status:string,detail:string}>
     */
    public static function environmentChecks(
        bool $routeRegistered,
        bool $libsodium,
        bool $prettyPermalinks,
        bool $keyConfigured,
        array $duplicatePlugins,
        ?bool $endpointCached
    ): array {
        $checks = [];

        $checks[] = [
            'label' => 'endpointهای digipay/v1',
            'status' => $routeRegistered ? 'ok' : 'fail',
            'detail' => $routeRegistered
                ? 'ثبت شده‌اند'
                : 'ثبت نشده‌اند — افزونه کامل بارگذاری نشده. نسخه‌ی تکراری را حذف کنید و خطای بارگذاری را در debug.log بررسی کنید.',
        ];

        $checks[] = [
            'label' => 'libsodium (Ed25519)',
            'status' => $libsodium ? 'ok' : 'fail',
            'detail' => $libsodium ? 'فعال' : 'در دسترس نیست — احراز هویت توکن کار نمی‌کند.',
        ];

        $checks[] = [
            'label' => 'پیوندهای یکتا',
            'status' => $prettyPermalinks ? 'ok' : 'fail',
            'detail' => $prettyPermalinks ? 'مناسب' : 'روی حالت ساده (Plain) است — REST و آدرس محصولات خراب می‌شود.',
        ];

        $checks[] = [
            'label' => 'کلید عمومی دیجی‌پی',
            'status' => $keyConfigured ? 'ok' : 'fail',
            'detail' => $keyConfigured ? 'پیکربندی شده' : 'هیچ کلید معتبری پیکربندی نشده است.',
        ];

        $checks[] = [
            'label' => 'نسخه‌ی تکراری افزونه',
            'status' => $duplicatePlugins === [] ? 'ok' : 'warn',
            'detail' => $duplicatePlugins === []
                ? 'یافت نشد'
                : 'نسخه‌ی قدیمی هم‌زمان نصب است (' . implode('، ', $duplicatePlugins)
                    . ') — فقط یک نسخه را نگه دارید تا تداخل ثابت‌ها رخ ندهد.',
        ];

        if ($endpointCached === true) {
            $cache = ['status' => 'warn',
                'detail' => 'حتی یک آدرسِ یکتا (با _dpnc) هم از کش سرو شد — احتمالاً کش طوری تنظیم شده که query string را حذف می‌کند. مسیر /wp-json/digipay/v1 را از کش مستثنا کنید. (دیجی‌پی به هر درخواست یک پارامترِ یکتا می‌افزاید، پس در حالت عادی نیازی به این کار نیست.)'];
        } elseif ($endpointCached === false) {
            $cache = ['status' => 'ok', 'detail' => 'کش مشکلی ایجاد نمی‌کند (دیجی‌پی هر درخواست را با پارامترِ یکتا cache-bust می‌کند)'];
        } else {
            $cache = ['status' => 'ok', 'detail' => 'قابل بررسی نبود (بررسی دسترسی‌پذیری را اجرا کنید)'];
        }
        $checks[] = ['label' => 'کش اندپوینت‌ها'] + $cache;

        return $checks;
    }

    /** Active plugins whose folder looks like a stale versioned copy of this plugin. */
    private static function duplicatePluginFolders(): array
    {
        $found = [];
        foreach ((array) get_option('active_plugins', []) as $plugin) {
            $dir = strtok((string) $plugin, '/');
            // The stable slug is "wc-digipay"; any active "wp-digipay-V*" folder is a leftover.
            if ($dir !== 'wc-digipay' && preg_match('/^wp-digipay-V/i', $dir)) {
                $found[$dir] = true;
            }
        }

        return array_keys($found);
    }

    private function renderReachability(): void
    {
        $this->openCard(
            __('بررسی دسترسی‌پذیری', 'woocommerce'),
            __('یک درخواست حلقه‌ی برگشتی به endpointهای خود سایت می‌زند تا مطمئن شود دیجی‌پی می‌تواند به آن‌ها برسد.', 'woocommerce')
        );

        echo '<form method="post">';
        wp_nonce_field('dp_crawler_reachability_check');
        echo '<input type="hidden" name="dp_action" value="reachability" />';
        echo '<div class="dp-actions">';
        submit_button(__('بررسی دسترسی‌پذیری', 'woocommerce'), 'secondary', 'submit', false);
        echo '</div>';
        echo '</form>';

        $result = get_transient(self::REACHABILITY_TRANSIENT);
        if (is_array($result)) {
            delete_transient(self::REACHABILITY_TRANSIENT);

            $verdicts = [
                'ready' => [true, __('endpoint در دسترس است و لایه‌ی احراز هویت فعال است.', 'woocommerce')],
                'auth_not_enforced' => [false, __('فید بدون توکن پاسخ داد — احراز هویت اعمال نمی‌شود؛ پیکربندی را بررسی کنید.', 'woocommerce')],
                'blocked' => [false, __('به نظر می‌رسد چیزی مسیر را بلاک می‌کند (کدهای زیر را ببینید): WAF، افزونه‌ی امنیتی، غیرفعال بودن REST یا permalink.', 'woocommerce')],
                'loopback_failed' => [false, __('سرور نتوانست به خودش وصل شود (loopback). این لزوماً به معنای نرسیدن دیجی‌پی نیست؛ دسترسی‌پذیری را از بیرون با آدرس health بررسی کنید.', 'woocommerce')],
            ];
            $verdict = (string) ($result['verdict'] ?? 'blocked');
            [$ok, $message] = $verdicts[$verdict] ?? $verdicts['blocked'];

            echo '<div class="dp-list" style="margin-top:14px">';
            $this->statusRow(__('نتیجه', 'woocommerce'), esc_html($message), $ok);
            $this->statusRow(__('کد پاسخ health', 'woocommerce'), esc_html((string) ($result['health'] ?? 0)), (int) ($result['health'] ?? 0) === 200);
            $this->statusRow(__('کد پاسخ فید (بدون توکن)', 'woocommerce'), esc_html((string) ($result['feed'] ?? 0)), (int) ($result['feed'] ?? 0) === 401);
            echo '</div>';
        }

        $this->closeCard();
    }

    private function renderAltCron(): void
    {
        $endpoint = rest_url(\DigiPay\Crawler\Webhook\CronTrigger::NAMESPACE . \DigiPay\Crawler\Webhook\CronTrigger::ROUTE);
        $token = \DigiPay\Crawler\Webhook\CronTrigger::token();
        $command = "*/5 * * * * curl -sS -X POST '" . $endpoint . "' -H 'X-DP-Cron-Token: " . $token . "' >/dev/null 2>&1";

        $this->openCard(
            __('اجرای جایگزین (کران سرور)', 'woocommerce'),
            __('اگر WP-Cron خودکار اجرا نمی‌شود، این دستور را در کران سرور بگذارید. توکن داخلی است و فقط پردازش صف را اجرا می‌کند (هیچ داده‌ی محصولی برنمی‌گرداند).', 'woocommerce')
        );

        if (defined('DISABLE_WP_CRON') && DISABLE_WP_CRON) {
            echo '<div class="notice notice-warning inline" style="margin:0 0 12px"><p>' . esc_html__('WP-Cron خودکار روی این سایت غیرفعال است؛ برای اجرای صف حتماً کران زیر را روی سرور تنظیم کنید.', 'woocommerce') . '</p></div>';
        }

        $this->renderCopyBlock('altcron', $command);
        $this->closeCard();
    }

    private function renderPreview(): void
    {
        $this->openCard(
            __('پیش‌نمایش محصولات', 'woocommerce'),
            __('چند محصول اول، دقیقاً همان‌طور که در فید به دیجی‌پی ارسال می‌شوند.', 'woocommerce')
        );

        $products = $this->previewProducts(5);
        if ($products === []) {
            echo '<p>' . esc_html__('محصولی برای نمایش یافت نشد.', 'woocommerce') . '</p>';
            $this->closeCard();

            return;
        }

        echo '<table class="widefat striped"><thead><tr>';
        foreach (['#', __('عنوان', 'woocommerce'), __('قیمت', 'woocommerce'), __('موجودی', 'woocommerce'), __('قابل خرید قسطی', 'woocommerce')] as $head) {
            echo '<th>' . esc_html($head) . '</th>';
        }
        echo '</tr></thead><tbody>';

        foreach ($products as $product) {
            echo '<tr>';
            echo '<td>' . esc_html((string) $product['id']) . '</td>';
            echo '<td>' . esc_html((string) $product['title']) . '</td>';
            echo '<td>' . esc_html((string) ($product['price'] ?? '—')) . '</td>';
            echo '<td>' . esc_html((string) $product['availability']) . '</td>';
            echo '<td>' . ($product['installment_eligible'] ? '<span class="dp-pill dp-pill--ok">✓</span>' : '—') . '</td>';
            echo '</tr>';
        }

        echo '</tbody></table>';

        echo '<details><summary>' . esc_html__('نمایش خروجی کامل اولین محصول (JSON)', 'woocommerce') . '</summary>';
        echo '<pre class="dp-code" dir="ltr">' . esc_html((string) wp_json_encode($products[0], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) . '</pre>';
        echo '</details>';

        $this->closeCard();
    }

    /* --------------------------------------------------------------------- */
    /* Handlers                                                              */
    /* --------------------------------------------------------------------- */

    /**
     * Handle the panel's own POST actions (test webhook, reachability check)
     * on admin_init, then redirect back (PRG). Runs only for our page's posts.
     */
    public function maybe_handle_actions(): void
    {
        if (empty($_POST['dp_action']) || !current_user_can('manage_woocommerce')) {
            return;
        }

        $action = sanitize_key(wp_unslash($_POST['dp_action']));
        $nonce = isset($_POST['_wpnonce']) ? sanitize_text_field(wp_unslash($_POST['_wpnonce'])) : '';
        // Redirect back to the exact page the browser posted from, preserving
        // scheme/host behind proxies rather than trusting admin_url()'s scheme.
        $target = wp_get_referer() ?: $this->pageUrl();

        if ($action === 'test_webhook') {
            if (!wp_verify_nonce($nonce, 'dp_crawler_test_webhook')) {
                wp_safe_redirect(add_query_arg('dp_test', 'nonce', $target));
                exit;
            }

            $result = 'noproduct';
            $productId = $this->newestProductId();
            if ($productId > 0) {
                $ok = (new \DigiPay\Crawler\Webhook\WebhookSender())->send([
                    ['product_id' => $productId, 'action' => 'update'],
                ]);
                $result = $ok ? 'ok' : 'fail';
            }

            wp_safe_redirect(add_query_arg('dp_test', $result, $target));
            exit;
        }

        if ($action === 'reachability') {
            if (!wp_verify_nonce($nonce, 'dp_crawler_reachability_check')) {
                wp_safe_redirect(add_query_arg('dp_test', 'nonce', $target));
                exit;
            }

            $health = $this->probe(rest_url(HealthController::NAMESPACE . HealthController::ROUTE));
            $feed = $this->probe(rest_url(ProductFeedController::NAMESPACE . ProductFeedController::ROUTE));

            set_transient(self::REACHABILITY_TRANSIENT, [
                'health' => $health,
                'feed' => $feed,
                'verdict' => HealthController::interpretReachability($health, $feed),
            ], 5 * MINUTE_IN_SECONDS);

            wp_safe_redirect($target);
            exit;
        }
    }

    /* --------------------------------------------------------------------- */
    /* Helpers                                                               */
    /* --------------------------------------------------------------------- */

    private function renderTestNotice(): void
    {
        $result = isset($_GET['dp_test']) ? sanitize_key((string) $_GET['dp_test']) : '';
        if ($result === '') {
            return;
        }

        $map = [
            'ok' => ['success', __('وب‌هوک تستی با موفقیت به دیجی‌پی ارسال شد.', 'woocommerce')],
            'fail' => ['error', __('ارسال وب‌هوک تستی ناموفق بود؛ توکن دسترسی و اتصال را بررسی کنید.', 'woocommerce')],
            'noproduct' => ['warning', __('محصول منتشرشده‌ای برای ارسال تستی یافت نشد.', 'woocommerce')],
            'nonce' => ['warning', __('درخواست منقضی شده بود؛ لطفاً دوباره تلاش کنید.', 'woocommerce')],
        ];
        if (!isset($map[$result])) {
            return;
        }

        [$type, $message] = $map[$result];
        echo '<div class="notice notice-' . esc_attr($type) . ' is-dismissible"><p>' . esc_html($message) . '</p></div>';
    }

    private function statusRow(string $label, string $valueHtml, bool $ok): void
    {
        $pill = $ok
            ? '<span class="dp-pill dp-pill--ok">✓</span>'
            : '<span class="dp-pill dp-pill--warn">!</span>';

        echo '<div class="dp-row">';
        echo '<span class="dp-row-icon">' . $pill . '</span>';
        echo '<span class="dp-row-label">' . esc_html($label) . '</span>';
        echo '<span class="dp-row-value">' . $valueHtml . '</span>';
        echo '</div>';
    }

    private function openCard(string $title, string $desc = ''): void
    {
        echo '<div class="dp-card">';
        echo '<h2>' . esc_html($title) . '</h2>';
        if ($desc !== '') {
            echo '<p class="dp-desc">' . esc_html($desc) . '</p>';
        }
    }

    private function closeCard(): void
    {
        echo '</div>';
    }

    /**
     * A dark code block with a one-click copy button. $id must be unique per page.
     * The click handler is attached once by {@see renderCopyScript()}.
     */
    private function renderCopyBlock(string $id, string $text): void
    {
        $preId = 'dp-copy-pre-' . $id;

        echo '<pre id="' . esc_attr($preId) . '" class="dp-code" dir="ltr">' . esc_html($text) . '</pre>';
        echo '<div class="dp-actions"><button type="button" class="button button-secondary dp-copy-btn" data-target="' . esc_attr($preId) . '">' . esc_html__('کپی', 'woocommerce') . '</button></div>';
    }

    /**
     * One delegated copy handler for every .dp-copy-btn, with an execCommand
     * fallback for non-HTTPS admin where navigator.clipboard is unavailable.
     */
    private function renderCopyScript(): void
    {
        $copied = esc_js(__('کپی شد', 'woocommerce'));
        echo "<script>(function(){document.addEventListener('click',function(e){var b=e.target.closest('.dp-copy-btn');if(!b)return;var p=document.getElementById(b.getAttribute('data-target'));if(!p)return;var t=p.textContent,done=function(){var o=b.textContent;b.textContent='{$copied}';setTimeout(function(){b.textContent=o;},1500);};var fb=function(){var a=document.createElement('textarea');a.value=t;a.style.position='fixed';a.style.top='-1000px';document.body.appendChild(a);a.focus();a.select();try{document.execCommand('copy');done();}catch(err){}document.body.removeChild(a);};if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(t).then(done).catch(fb);}else{fb();}});})();</script>";
    }

    /**
     * Loopback GET returning the HTTP status, or 0 when the request itself failed.
     */
    private function probe(string $url): int
    {
        $response = wp_remote_get($url, ['timeout' => 10, 'sslverify' => false]);
        if (is_wp_error($response)) {
            return 0;
        }

        return (int) wp_remote_retrieve_response_code($response);
    }

    private function newestProductId(): int
    {
        if (!function_exists('wc_get_products')) {
            return 0;
        }

        $ids = wc_get_products([
            'limit' => 1,
            'status' => 'publish',
            'return' => 'ids',
            'orderby' => 'ID',
            'order' => 'DESC',
        ]);

        return is_array($ids) && $ids !== [] ? (int) $ids[0] : 0;
    }

    private function dateTimeFormat(): string
    {
        return get_option('date_format') . ' ' . get_option('time_format');
    }

    /**
     * Format a Unix timestamp in WordPress' configured local timezone
     * (wp_date applies the site timezone; date_i18n is the pre-5.3 fallback).
     */
    private function formatLocal(int $timestamp): string
    {
        if (function_exists('wp_date')) {
            return (string) wp_date($this->dateTimeFormat(), $timestamp);
        }

        return date_i18n($this->dateTimeFormat(), $timestamp);
    }

    private function formatUtc(?string $utc): string
    {
        if (!$utc) {
            return '—';
        }
        $timestamp = strtotime($utc . ' UTC');
        if (!$timestamp) {
            return '—';
        }

        return $this->formatLocal($timestamp);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function previewProducts(int $limit): array
    {
        if (!function_exists('wc_get_products')) {
            return [];
        }

        $products = wc_get_products([
            'limit' => $limit,
            'status' => 'publish',
            'orderby' => 'ID',
            'order' => 'DESC',
        ]);

        $rows = [];
        foreach ($products as $product) {
            $rows[] = $this->mapper->map($product, null);
        }

        return $rows;
    }

    private function renderStyles(): void
    {
        echo '<style>
.dp-crawler{max-width:960px}
.dp-crawler h1{margin:0 0 18px}
.dp-card{background:#fff;border:1px solid #e2e4e7;border-radius:10px;padding:18px 20px;margin:0 0 18px;box-shadow:0 1px 2px rgba(0,0,0,.04)}
.dp-card>h2{margin:0 0 4px;padding:0;font-size:15px;font-weight:600;color:#1d2327}
.dp-card .dp-desc{margin:0 0 14px;color:#646970;font-size:13px}
.dp-list{display:flex;flex-direction:column}
.dp-row{display:flex;align-items:center;gap:12px;padding:11px 2px;border-bottom:1px solid #f0f0f1}
.dp-row:last-child{border-bottom:0}
.dp-row-icon{flex:0 0 auto}
.dp-row-label{flex:0 0 240px;font-weight:600;color:#1d2327}
.dp-row-value{flex:1;color:#3c434a;word-break:break-word}
.dp-inline{background:#f0f0f1;border-radius:4px;padding:2px 6px;direction:ltr;unicode-bidi:embed}
.dp-pill{display:inline-flex;align-items:center;justify-content:center;min-width:22px;height:22px;border-radius:999px;font-size:13px;font-weight:700;line-height:1;padding:0 6px}
.dp-pill--ok{background:#e6f4ea;color:#1a7f37}
.dp-pill--warn{background:#fcf0e6;color:#bb5a00}
.dp-actions{margin-top:14px;display:flex;gap:10px;flex-wrap:wrap}
.dp-actions .button{border-radius:6px}
.dp-toggle{display:inline-flex;align-items:center;gap:8px;font-weight:600}
.dp-code{margin:2px 0 0;padding:14px 16px;background:#1d2327;color:#f0f0f1;border-radius:8px;white-space:pre-wrap;overflow:auto;font-size:12.5px;line-height:1.7}
.dp-crawler details summary{cursor:pointer;color:#2271b1;margin-top:6px}
.dp-crawler table.widefat{border:1px solid #e2e4e7;border-radius:8px;overflow:hidden}
@media(max-width:600px){.dp-row{flex-wrap:wrap}.dp-row-label{flex-basis:calc(100% - 34px)}.dp-row-value{flex-basis:100%;padding-inline-start:34px}}
</style>';
    }
}

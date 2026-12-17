<?php
/**
 * Plugin Name:       Phone SMS Gateway for WooCommerce
 * Plugin URI:        https://smsgateway.simpapp.net
 * Description:       Sends SMS notifications to customers and to the shop owner when WooCommerce orders change status, through your own Android phone with the SMS Gateway API app. Delivery status is reported back to your store. Learn more about the app at smsgateway.simpapp.net.
 * Version:           1.2.1
 * Requires at least: 5.8
 * Requires PHP:      7.2
 * Author:            Simpapp
 * Author URI:        https://simpapp.net
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       phone-sms-gateway-for-woocommerce
 * Requires Plugins:  woocommerce
 */

if (!defined('ABSPATH')) {
    exit;
}

class ASGW_WooCommerce
{
    const VERSION        = '1.2.1';
    const OPTION         = 'asgw_settings';
    const LOG_OPTION     = 'asgw_log';
    const SECRET_OPTION  = 'asgw_webhook_secret';
    const PAGE           = 'asgw-woocommerce';
    const API_BASE       = 'https://europe-west1-sms-gateway-api-simpapp.cloudfunctions.net/';
    const SEND_ENDPOINT  = 'api_v2_sms_send';
    const CHECK_ENDPOINT = 'api_v2_sms_getStatistics';
    const LOG_SIZE       = 30;
    const ORDER_META     = '_asgw_sms';

    /** Order statuses a customer SMS can be configured for. */
    private static function statuses()
    {
        return array(
            'pending'    => 'Pending payment',
            'processing' => 'Processing',
            'on-hold'    => 'On hold',
            'completed'  => 'Completed',
            'cancelled'  => 'Cancelled',
            'refunded'   => 'Refunded',
            'failed'     => 'Failed',
        );
    }

    private static function defaults()
    {
        return array(
            'api_key'              => '',
            'country_code'         => '+40',
            'allowed_prefixes'     => '',
            'delivery_status'      => '1',
            'admin_phone'          => '',
            'admin_enabled'        => '1',
            'admin_template'       => 'New order #{order_number} from {customer_name}: {order_total}',
            'enabled_processing'   => '1',
            'template_processing'  => 'Hi {customer_first_name}, we received your order #{order_number} ({order_total}). Thank you! - {shop_name}',
            'enabled_completed'    => '1',
            'template_completed'   => 'Hi {customer_first_name}, your order #{order_number} has been shipped/completed. - {shop_name}',
            'enabled_on-hold'      => '',
            'template_on-hold'     => 'Hi {customer_first_name}, your order #{order_number} is on hold. We will contact you soon. - {shop_name}',
            'enabled_cancelled'    => '',
            'template_cancelled'   => 'Hi {customer_first_name}, your order #{order_number} was cancelled. - {shop_name}',
            'enabled_refunded'     => '',
            'template_refunded'    => 'Hi {customer_first_name}, your order #{order_number} was refunded. - {shop_name}',
            'enabled_failed'       => '',
            'template_failed'      => 'Hi {customer_first_name}, the payment for order #{order_number} failed. - {shop_name}',
            'enabled_pending'      => '',
            'template_pending'     => 'Hi {customer_first_name}, your order #{order_number} is awaiting payment. - {shop_name}',
        );
    }

    public static function settings()
    {
        return wp_parse_args(get_option(self::OPTION, array()), self::defaults());
    }

    public static function init()
    {
        add_action('admin_menu', array(__CLASS__, 'menu'));
        add_action('admin_init', array(__CLASS__, 'register'));
        add_action('admin_enqueue_scripts', array(__CLASS__, 'assets'));
        add_action('admin_post_asgw_test', array(__CLASS__, 'send_test'));
        add_action('wp_ajax_asgw_check', array(__CLASS__, 'ajax_check'));
        add_action('rest_api_init', array(__CLASS__, 'rest_routes'));
        add_action('woocommerce_order_status_changed', array(__CLASS__, 'on_status_changed'), 10, 3);
        // Classic checkout, block (Store API) checkout, and orders created in admin or via the REST API
        add_action('woocommerce_checkout_order_processed', array(__CLASS__, 'on_new_order'), 20, 1);
        add_action('woocommerce_store_api_checkout_order_processed', array(__CLASS__, 'on_new_order'), 20, 1);
        add_action('woocommerce_new_order', array(__CLASS__, 'on_new_order'), 20, 1);
        add_filter('plugin_action_links_' . plugin_basename(__FILE__), array(__CLASS__, 'action_links'));
        // "SMS" column in the orders list: HPOS and legacy (posts) screens
        add_filter('manage_woocommerce_page_wc-orders_columns', array(__CLASS__, 'add_orders_column'));
        add_action('manage_woocommerce_page_wc-orders_custom_column', array(__CLASS__, 'render_orders_column'), 10, 2);
        add_filter('manage_edit-shop_order_columns', array(__CLASS__, 'add_orders_column'));
        add_action('manage_shop_order_posts_custom_column', array(__CLASS__, 'render_orders_column_legacy'), 10, 2);
        add_action('admin_enqueue_scripts', array(__CLASS__, 'orders_assets'));
    }

    private static function page_url($tab = '')
    {
        $url = admin_url('admin.php?page=' . self::PAGE);
        return $tab ? $url . '#' . $tab : $url;
    }

    public static function action_links($links)
    {
        array_unshift($links, '<a href="' . esc_url(self::page_url()) . '">Settings</a>');
        return $links;
    }

    public static function menu()
    {
        $parent = class_exists('WooCommerce') ? 'woocommerce' : 'options-general.php';
        add_submenu_page($parent, 'Phone SMS Gateway', 'Phone SMS Gateway', 'manage_options', self::PAGE, array(__CLASS__, 'page'));
    }

    public static function register()
    {
        register_setting('asgw', self::OPTION, array(__CLASS__, 'sanitize'));
    }

    public static function sanitize($input)
    {
        $out = array();
        foreach (self::defaults() as $key => $default) {
            if (strpos($key, 'enabled') === 0 || in_array($key, array('admin_enabled', 'delivery_status'), true)) {
                $out[$key] = empty($input[$key]) ? '' : '1';
            } elseif (strpos($key, 'template') !== false) {
                $out[$key] = sanitize_textarea_field(isset($input[$key]) ? $input[$key] : '');
            } else {
                $out[$key] = sanitize_text_field(isset($input[$key]) ? $input[$key] : '');
            }
        }
        delete_transient('asgw_connection');
        return $out;
    }

    public static function assets($hook)
    {
        if (strpos($hook, self::PAGE) === false) {
            return;
        }
        $base = plugin_dir_url(__FILE__) . 'assets/';
        wp_enqueue_style('asgw-admin', $base . 'admin.css', array(), self::VERSION);
        wp_enqueue_script('asgw-admin', $base . 'admin.js', array(), self::VERSION, true);

        $total = '149.90';
        if (function_exists('wc_price')) {
            $total = html_entity_decode(wp_strip_all_tags(wc_price(149.90)));
        }
        wp_add_inline_script('asgw-admin', 'window.asgwData = ' . wp_json_encode(array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce'   => wp_create_nonce('asgw_check'),
            'cached'  => get_transient('asgw_connection'),
            'sample'  => array(
                '{customer_first_name}' => 'Maria',
                '{customer_name}'       => 'Maria Popescu',
                '{customer_phone}'      => '+40712345678',
                '{order_number}'        => '1234',
                '{order_total}'         => $total,
                '{order_status}'        => 'Processing',
                '{shop_name}'           => get_bloginfo('name'),
            ),
        )) . ';', 'before');
    }

    /**
     * Converts a phone number to the international format the API requires (+40712345678).
     * "0712 345 678" → "+40712345678" using the default country code, "0040..." → "+40...".
     */
    public static function normalize_phone($phone, $country_code)
    {
        $phone = trim((string) $phone);
        if ($phone === '') {
            return '';
        }
        $plus   = substr($phone, 0, 1) === '+';
        $digits = preg_replace('/\D+/', '', $phone);
        if ($plus) {
            return '+' . $digits;
        }
        if (substr($digits, 0, 2) === '00') {
            return '+' . substr($digits, 2);
        }
        $cc = preg_replace('/\D+/', '', (string) $country_code);
        if (substr($digits, 0, 1) === '0') {
            $digits = substr($digits, 1);
        }
        return '+' . $cc . $digits;
    }

    /**
     * Prefixes from the "Allowed prefixes" setting, e.g. "+40, +373" → array('+40', '+373').
     * An empty list means every number is allowed.
     */
    private static function allowed_prefixes($setting)
    {
        $prefixes = array();
        foreach (preg_split('/[\s,;]+/', (string) $setting) as $prefix) {
            $digits = preg_replace('/\D+/', '', $prefix);
            if ($digits !== '') {
                $prefixes[] = '+' . $digits;
            }
        }
        return $prefixes;
    }

    /** Secret token that authenticates delivery status callbacks from the phone. */
    private static function webhook_secret()
    {
        $secret = get_option(self::SECRET_OPTION);
        if (!$secret) {
            $secret = wp_generate_password(32, false);
            update_option(self::SECRET_OPTION, $secret, false);
        }
        return $secret;
    }

    /** URL the phone calls with delivery status updates, or '' when the site is not reachable over HTTPS. */
    private static function webhook_url($order_id = 0)
    {
        $url = rest_url('asgw/v1/status');
        if (strpos($url, 'https://') !== 0) {
            return '';
        }
        $args = array('token' => self::webhook_secret());
        if ($order_id) {
            $args['order'] = (int) $order_id;
        }
        return add_query_arg($args, $url);
    }

    /**
     * Sends one SMS through the SMS Gateway API.
     *
     * @param array $context 'label' shown in the log, 'order_id' to add delivery notes to
     */
    public static function send($phone, $message, $context = array())
    {
        $s = self::settings();
        if (empty($s['api_key']) || $phone === '' || trim($message) === '') {
            return new WP_Error('asgw_config', 'Missing API key, phone number or message.');
        }

        $prefixes = self::allowed_prefixes($s['allowed_prefixes']);
        if ($prefixes) {
            $allowed = false;
            foreach ($prefixes as $prefix) {
                if (strpos($phone, $prefix) === 0) {
                    $allowed = true;
                    break;
                }
            }
            if (!$allowed) {
                $error = 'Not sent: ' . $phone . ' does not start with an allowed prefix (' . implode(', ', $prefixes) . ').';
                self::log_add('', $phone, $context, 'blocked', $error);
                return new WP_Error('asgw_prefix', $error);
            }
        }

        $payload = array(
            'phoneNumber' => $phone,
            'message'     => mb_substr($message, 0, 1600),
        );
        $webhook = !empty($s['delivery_status']) ? self::webhook_url(isset($context['order_id']) ? $context['order_id'] : 0) : '';
        if ($webhook) {
            $payload['serverWebhookUrl'] = $webhook;
        }

        $response = wp_remote_post(self::API_BASE . self::SEND_ENDPOINT, array(
            'timeout' => 15,
            'headers' => array(
                'Authorization' => 'Bearer ' . trim($s['api_key']),
                'Content-Type'  => 'application/json',
            ),
            'body'    => wp_json_encode($payload),
        ));

        if (is_wp_error($response)) {
            self::log_add('', $phone, $context, 'failed', $response->get_error_message());
            return $response;
        }
        $code = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);
        if ($code < 200 || $code >= 300) {
            $error = isset($body['error']) ? $body['error'] : 'HTTP ' . $code;
            self::log_add('', $phone, $context, 'failed', $error);
            return new WP_Error('asgw_api', $error);
        }
        $sms_id = isset($body['smsId']) ? sanitize_text_field($body['smsId']) : '';
        self::log_add($sms_id, $phone, $context, 'queued', '');
        return $body;
    }

    // ── Recent SMS log ───────────────────────────────────────────────────────

    private static function log_add($sms_id, $phone, $context, $status, $error)
    {
        $entry = array(
            'id'       => $sms_id,
            'time'     => time(),
            'phone'    => $phone,
            'label'    => isset($context['label']) ? $context['label'] : '',
            'order_id' => isset($context['order_id']) ? (int) $context['order_id'] : 0,
            'status'   => $status,
            'error'    => $error,
        );
        $log = get_option(self::LOG_OPTION, array());
        array_unshift($log, $entry);
        update_option(self::LOG_OPTION, array_slice($log, 0, self::LOG_SIZE), false);

        // Keep the last SMS of each order on the order itself (shown in the orders list)
        if ($entry['order_id'] && function_exists('wc_get_order')) {
            $order = wc_get_order($entry['order_id']);
            if ($order) {
                $sms = $order->get_meta(self::ORDER_META);
                $sms = is_array($sms) ? $sms : array();
                array_unshift($sms, array(
                    'id'     => $sms_id,
                    'time'   => $entry['time'],
                    'phone'  => $phone,
                    'status' => $status,
                    'error'  => $error,
                ));
                $order->update_meta_data(self::ORDER_META, array_slice($sms, 0, 10));
                $order->save_meta_data();
            }
        }
    }

    // ── Delivery status webhook ──────────────────────────────────────────────

    public static function rest_routes()
    {
        register_rest_route('asgw/v1', '/status', array(
            'methods'             => array('GET', 'POST'),
            'callback'            => array(__CLASS__, 'on_status_webhook'),
            // Public endpoint: the phone authenticates with the secret token checked in the callback
            'permission_callback' => '__return_true',
        ));
    }

    public static function on_status_webhook(WP_REST_Request $request)
    {
        $token = (string) $request->get_param('token');
        if ($token === '' || !hash_equals(self::webhook_secret(), $token)) {
            return new WP_REST_Response(array('ok' => false), 403);
        }
        $sms_id   = sanitize_text_field((string) $request->get_param('id'));
        $status   = sanitize_key((string) $request->get_param('status'));
        $error    = sanitize_text_field((string) $request->get_param('error'));
        $order_id = absint($request->get_param('order'));
        if ($sms_id === '' || $status === '') {
            return new WP_REST_Response(array('ok' => false), 400);
        }

        $log = get_option(self::LOG_OPTION, array());
        foreach ($log as $i => $entry) {
            if ($entry['id'] === $sms_id) {
                $log[$i]['status'] = $status;
                $log[$i]['error']  = $error;
                update_option(self::LOG_OPTION, $log, false);
                $order_id = $order_id ? $order_id : $entry['order_id'];
                break;
            }
        }

        $order = ($order_id && function_exists('wc_get_order')) ? wc_get_order($order_id) : false;
        $sms   = $order ? $order->get_meta(self::ORDER_META) : '';
        if (is_array($sms)) {
            foreach ($sms as $i => $entry) {
                if ($entry['id'] !== $sms_id) {
                    continue;
                }
                $sms[$i]['status'] = $status;
                $sms[$i]['error']  = $error;
                $sms[$i]['time']   = time();
                $order->update_meta_data(self::ORDER_META, $sms);
                $order->save_meta_data();

                // "sending" is only an intermediate step; note the final results on the order
                if (in_array($status, array('sent', 'delivered', 'failed', 'expired'), true)) {
                    self::note($order, 'SMS to ' . $entry['phone'] . ' ' . $status . ($error !== '' ? ': ' . $error : '') . '.');
                }
                break;
            }
        }
        return new WP_REST_Response(array('ok' => true), 200);
    }

    // ── Orders list column ───────────────────────────────────────────────────

    /** Inserts the "SMS" column right after "Status". */
    public static function add_orders_column($columns)
    {
        $out = array();
        foreach ($columns as $key => $label) {
            $out[$key] = $label;
            if ($key === 'order_status') {
                $out['asgw_sms'] = 'SMS';
            }
        }
        if (!isset($out['asgw_sms'])) {
            $out['asgw_sms'] = 'SMS';
        }
        return $out;
    }

    /** HPOS orders screen: receives the order object. */
    public static function render_orders_column($column, $order)
    {
        if ($column === 'asgw_sms') {
            self::orders_column_badge($order);
        }
    }

    /** Legacy (posts) orders screen: receives the post ID. */
    public static function render_orders_column_legacy($column, $post_id)
    {
        if ($column === 'asgw_sms') {
            self::orders_column_badge(wc_get_order($post_id));
        }
    }

    private static function orders_column_badge($order)
    {
        $sms = $order ? $order->get_meta(self::ORDER_META) : '';
        if (!is_array($sms) || !$sms) {
            echo '<span class="asgw-none">&ndash;</span>';
            return;
        }
        $last = $sms[0];
        $tip  = $last['phone'] . ' · ' . wp_date(get_option('date_format') . ' H:i', $last['time']);
        if ($last['error'] !== '') {
            $tip .= ' · ' . $last['error'];
        }
        self::status_badge($last['status'], $tip);
    }

    public static function orders_assets()
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ($screen && in_array($screen->id, array('woocommerce_page_wc-orders', 'edit-shop_order'), true)) {
            wp_enqueue_style('asgw-orders', plugin_dir_url(__FILE__) . 'assets/orders.css', array(), self::VERSION);
        }
    }

    // ── Connection check ─────────────────────────────────────────────────────

    public static function ajax_check()
    {
        check_ajax_referer('asgw_check');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'Not allowed'), 403);
        }
        $key = isset($_POST['api_key']) ? trim(sanitize_text_field(wp_unslash($_POST['api_key']))) : '';
        $saved = trim(self::settings()['api_key']);
        if ($key === '') {
            $key = $saved;
        }
        if ($key === '') {
            wp_send_json_success(array('state' => 'missing', 'message' => 'Add your API key to connect.'));
        }

        $response = wp_remote_get(self::API_BASE . self::CHECK_ENDPOINT, array(
            'timeout' => 15,
            'headers' => array('Authorization' => 'Bearer ' . $key),
        ));
        if (is_wp_error($response)) {
            $result = array('state' => 'error', 'message' => 'Could not reach the SMS Gateway API: ' . $response->get_error_message());
        } elseif (wp_remote_retrieve_response_code($response) === 200) {
            $result = array('state' => 'ok', 'message' => 'Connected. Your phone will send the SMS.');
        } else {
            $body   = json_decode(wp_remote_retrieve_body($response), true);
            $result = array('state' => 'error', 'message' => isset($body['error']) ? $body['error'] : 'HTTP ' . wp_remote_retrieve_response_code($response));
        }
        if ($key === $saved) {
            set_transient('asgw_connection', $result, 10 * MINUTE_IN_SECONDS);
        }
        wp_send_json_success($result);
    }

    // ── Order hooks ──────────────────────────────────────────────────────────

    private static function render($template, $order)
    {
        $vars = array(
            '{order_number}'        => $order->get_order_number(),
            '{order_total}'         => html_entity_decode(wp_strip_all_tags(wc_price($order->get_total(), array('currency' => $order->get_currency())))),
            '{order_status}'        => wc_get_order_status_name($order->get_status()),
            '{customer_name}'       => trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()),
            '{customer_first_name}' => $order->get_billing_first_name(),
            '{customer_phone}'      => $order->get_billing_phone(),
            '{shop_name}'           => get_bloginfo('name'),
        );
        return strtr($template, $vars);
    }

    private static function note($order, $text)
    {
        $order->add_order_note('Phone SMS Gateway: ' . $text);
    }

    public static function on_status_changed($order_id, $old_status, $new_status)
    {
        // Orders created in admin start as drafts; notify the shop owner when they get a real status
        if (self::is_draft_status($old_status) && !self::is_draft_status($new_status)) {
            self::on_new_order($order_id);
        }

        $s = self::settings();
        if (empty($s['enabled_' . $new_status]) || empty($s['template_' . $new_status])) {
            return;
        }
        $order = wc_get_order($order_id);
        if (!$order) {
            return;
        }

        $country_code = $s['country_code'];
        if (function_exists('WC') && WC()->countries && $order->get_billing_country()) {
            $calling = WC()->countries->get_country_calling_code($order->get_billing_country());
            if ($calling) {
                $country_code = is_array($calling) ? $calling[0] : $calling;
            }
        }

        $phone = self::normalize_phone($order->get_billing_phone(), $country_code);
        if ($phone === '') {
            self::note($order, 'customer has no phone number, SMS not sent.');
            return;
        }
        $result = self::send($phone, self::render($s['template_' . $new_status], $order), array(
            'label'    => 'Order #' . $order->get_order_number() . ' · ' . wc_get_order_status_name($new_status),
            'order_id' => $order->get_id(),
        ));
        self::note($order, is_wp_error($result)
            ? 'SMS to ' . $phone . ' failed: ' . $result->get_error_message()
            : 'SMS to ' . $phone . ' queued (' . $new_status . ').');
    }

    public static function on_new_order($order_id)
    {
        $s = self::settings();
        if (empty($s['admin_enabled']) || empty($s['admin_phone'])) {
            return;
        }
        $order = is_a($order_id, 'WC_Order') ? $order_id : wc_get_order($order_id);
        // Drafts (admin "Add order" screen, block checkout in progress) are notified once they get a real status
        if (!$order || self::is_draft_status($order->get_status()) || $order->get_meta('_asgw_admin_notified')) {
            return;
        }
        $order->update_meta_data('_asgw_admin_notified', '1');
        $order->save_meta_data();
        $phone  = self::normalize_phone($s['admin_phone'], $s['country_code']);
        $result = self::send($phone, self::render($s['admin_template'], $order), array(
            'label'    => 'Order #' . $order->get_order_number() . ' · shop owner',
            'order_id' => $order->get_id(),
        ));
        self::note($order, is_wp_error($result)
            ? 'admin SMS to ' . $phone . ' failed: ' . $result->get_error_message()
            : 'admin SMS to ' . $phone . ' queued.');
    }

    private static function is_draft_status($status)
    {
        return in_array($status, array('', 'auto-draft', 'draft', 'checkout-draft'), true);
    }

    public static function send_test()
    {
        if (!current_user_can('manage_options') || !check_admin_referer('asgw_test')) {
            wp_die('Not allowed');
        }
        $s      = self::settings();
        $phone  = self::normalize_phone(isset($_POST['test_phone']) ? sanitize_text_field(wp_unslash($_POST['test_phone'])) : '', $s['country_code']);
        $result = self::send($phone, 'Test SMS from ' . get_bloginfo('name') . ' - Phone SMS Gateway for WooCommerce works!', array('label' => 'Test SMS'));
        $status = is_wp_error($result) ? 'error:' . $result->get_error_message() : 'ok';
        set_transient('asgw_test_' . get_current_user_id(), $status, 60);
        wp_safe_redirect(self::page_url('test'));
        exit;
    }

    // ── Settings page ────────────────────────────────────────────────────────

    private static function switch_field($name, $checked, $label)
    {
        ?>
        <label class="asgw-switch">
            <input type="checkbox" name="<?php echo esc_attr(self::OPTION . '[' . $name . ']'); ?>" value="1" <?php checked($checked, '1'); ?> />
            <span class="asgw-slider" aria-hidden="true"></span>
            <span class="screen-reader-text"><?php echo esc_html($label); ?></span>
        </label>
        <?php
    }

    private static function template_field($name, $value)
    {
        $id = 'asgw_' . str_replace('-', '_', $name);
        ?>
        <div class="asgw-editor">
            <div class="asgw-editor-input">
                <label class="asgw-label" for="<?php echo esc_attr($id); ?>">Message</label>
                <textarea id="<?php echo esc_attr($id); ?>" class="asgw-template" rows="4" name="<?php echo esc_attr(self::OPTION . '[' . $name . ']'); ?>"><?php echo esc_textarea($value); ?></textarea>
                <div class="asgw-counter" aria-live="polite"></div>
            </div>
            <div class="asgw-preview">
                <span class="asgw-label">Preview</span>
                <div class="asgw-phone"><div class="asgw-bubble"></div></div>
            </div>
        </div>
        <?php
    }

    private static function status_badge($status, $tip = '')
    {
        $labels = array(
            'queued'    => 'Queued',
            'sending'   => 'Sending',
            'sent'      => 'Sent',
            'delivered' => 'Delivered',
            'failed'    => 'Failed',
            'expired'   => 'Expired',
            'blocked'   => 'Blocked',
        );
        $label = isset($labels[$status]) ? $labels[$status] : ucfirst($status);
        if ($tip !== '') {
            echo '<span class="asgw-badge asgw-badge-' . esc_attr($status) . '" title="' . esc_attr($tip) . '">' . esc_html($label) . '</span>';
        } else {
            echo '<span class="asgw-badge asgw-badge-' . esc_attr($status) . '">' . esc_html($label) . '</span>';
        }
    }

    public static function page()
    {
        $s       = self::settings();
        $o       = self::OPTION;
        $log     = get_option(self::LOG_OPTION, array());
        $https   = strpos(rest_url(), 'https://') === 0;
        $test    = get_transient('asgw_test_' . get_current_user_id());
        if ($test !== false) {
            delete_transient('asgw_test_' . get_current_user_id());
        }
        ?>
        <div class="wrap asgw">
            <div class="asgw-header">
                <div>
                    <h1>Phone SMS Gateway <span class="asgw-version">v<?php echo esc_html(self::VERSION); ?></span></h1>
                    <p class="asgw-subtitle">Order SMS sent from your own Android phone. No per-SMS fees. <a href="https://smsgateway.simpapp.net" target="_blank" rel="noopener">Learn more about the app</a></p>
                </div>
                <div class="asgw-connection" data-state="checking">
                    <span class="asgw-dot" aria-hidden="true"></span>
                    <span class="asgw-connection-text">Checking connection…</span>
                </div>
            </div>

            <?php if (!class_exists('WooCommerce')) : ?>
                <div class="notice notice-warning"><p>WooCommerce is not active. Order SMS will only work when WooCommerce is installed and active.</p></div>
            <?php endif; ?>
            <?php if ($test !== false) : ?>
                <?php if ($test === 'ok') : ?>
                    <div class="notice notice-success is-dismissible"><p>Test SMS queued. Check the phone and the status below.</p></div>
                <?php else : ?>
                    <div class="notice notice-error is-dismissible"><p>Test SMS failed: <?php echo esc_html(substr($test, 6)); ?></p></div>
                <?php endif; ?>
            <?php endif; ?>

            <nav class="nav-tab-wrapper asgw-tabs">
                <a href="#connection" class="nav-tab" data-tab="connection">Connection</a>
                <a href="#notifications" class="nav-tab" data-tab="notifications">Notifications</a>
                <a href="#test" class="nav-tab" data-tab="test">Test &amp; activity</a>
            </nav>

            <form method="post" action="options.php" class="asgw-form">
                <?php settings_fields('asgw'); ?>

                <section class="asgw-panel" data-panel="connection">
                    <div class="asgw-card">
                        <h2>Connect your phone</h2>
                        <ol class="asgw-steps">
                            <li>Install <a href="https://play.google.com/store/apps/details?id=com.simpapp.smsgatewayapi" target="_blank" rel="noopener">SMS Gateway API</a> on an Android phone with a SIM card and sign in.</li>
                            <li>In the app open <strong>API Gateway</strong> and tap <strong>Generate API Key</strong>, then copy it.</li>
                            <li>Paste it below and click <strong>Check connection</strong>.</li>
                        </ol>
                        <?php if (trim($s['api_key']) === '') : ?>
                            <p class="asgw-getapp">
                                <a class="button button-primary" href="https://play.google.com/store/apps/details?id=com.simpapp.smsgatewayapi" target="_blank" rel="noopener">Get the app on Google Play</a>
                                <span class="description">Android phone with a SIM card required. Free trial available.</span>
                            </p>
                        <?php endif; ?>
                        <div class="asgw-field">
                            <label class="asgw-label" for="asgw_api_key">API key</label>
                            <div class="asgw-key">
                                <input id="asgw_api_key" type="password" name="<?php echo esc_attr($o); ?>[api_key]" value="<?php echo esc_attr($s['api_key']); ?>" placeholder="sk_live_..." autocomplete="off" spellcheck="false" />
                                <button type="button" class="button asgw-toggle-key">Show</button>
                                <button type="button" class="button button-secondary asgw-check">Check connection</button>
                            </div>
                        </div>
                    </div>

                    <div class="asgw-card">
                        <h2>Phone numbers</h2>
                        <div class="asgw-grid">
                            <div class="asgw-field">
                                <label class="asgw-label" for="asgw_cc">Default country code</label>
                                <input id="asgw_cc" type="text" class="asgw-short" name="<?php echo esc_attr($o); ?>[country_code]" value="<?php echo esc_attr($s['country_code']); ?>" />
                                <p class="description">Used for numbers written without a country code (e.g. <code>0712 345 678</code>). The customer's billing country is used first when known.</p>
                            </div>
                            <div class="asgw-field">
                                <label class="asgw-label" for="asgw_prefixes">Allowed prefixes <span class="asgw-optional">optional</span></label>
                                <input id="asgw_prefixes" type="text" name="<?php echo esc_attr($o); ?>[allowed_prefixes]" value="<?php echo esc_attr($s['allowed_prefixes']); ?>" placeholder="+40, +373" />
                                <p class="description">Only send to numbers starting with these prefixes, so no SMS goes abroad. Leave empty to allow all numbers.</p>
                            </div>
                        </div>
                    </div>

                    <div class="asgw-card">
                        <div class="asgw-card-head">
                            <div>
                                <h2>Delivery status</h2>
                                <p class="description">The phone reports back when each SMS is sent and delivered. Results appear in the order notes and under Test &amp; activity.</p>
                            </div>
                            <?php self::switch_field('delivery_status', $s['delivery_status'], 'Delivery status'); ?>
                        </div>
                        <?php if (!$https) : ?>
                            <p class="asgw-warning">Your site does not use HTTPS, so the phone cannot report the status back. SMS are still sent.</p>
                        <?php endif; ?>
                    </div>
                </section>

                <section class="asgw-panel" data-panel="notifications">
                    <div class="asgw-chips">
                        <span class="asgw-label">Click to insert:</span>
                        <?php foreach (array('{customer_first_name}', '{customer_name}', '{order_number}', '{order_total}', '{order_status}', '{shop_name}') as $tag) : ?>
                            <button type="button" class="asgw-chip" data-tag="<?php echo esc_attr($tag); ?>"><?php echo esc_html($tag); ?></button>
                        <?php endforeach; ?>
                    </div>

                    <div class="asgw-card asgw-toggle-card<?php echo $s['admin_enabled'] ? '' : ' is-off'; ?>">
                        <div class="asgw-card-head">
                            <div>
                                <h2>New order <span class="asgw-tag">to you</span></h2>
                                <p class="description">An SMS to the shop owner for every new order, also for orders created in admin or via the REST API.</p>
                            </div>
                            <?php self::switch_field('admin_enabled', $s['admin_enabled'], 'New order SMS to the shop owner'); ?>
                        </div>
                        <div class="asgw-card-body">
                            <div class="asgw-field">
                                <label class="asgw-label" for="asgw_admin_phone">Your phone number</label>
                                <input id="asgw_admin_phone" type="text" name="<?php echo esc_attr($o); ?>[admin_phone]" value="<?php echo esc_attr($s['admin_phone']); ?>" placeholder="+40712345678" />
                            </div>
                            <?php self::template_field('admin_template', $s['admin_template']); ?>
                        </div>
                    </div>

                    <h2 class="asgw-section-title">Customer SMS by order status</h2>
                    <?php foreach (self::statuses() as $key => $label) : ?>
                        <div class="asgw-card asgw-toggle-card<?php echo $s['enabled_' . $key] ? '' : ' is-off'; ?>">
                            <div class="asgw-card-head">
                                <div>
                                    <h2><?php echo esc_html($label); ?> <span class="asgw-tag">to customer</span></h2>
                                </div>
                                <?php self::switch_field('enabled_' . $key, $s['enabled_' . $key], $label . ' SMS to the customer'); ?>
                            </div>
                            <div class="asgw-card-body">
                                <?php self::template_field('template_' . $key, $s['template_' . $key]); ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </section>

                <div class="asgw-savebar">
                    <?php submit_button('Save settings', 'primary', 'submit', false); ?>
                </div>
            </form>

            <section class="asgw-panel" data-panel="test">
                <div class="asgw-card">
                    <h2>Send a test SMS</h2>
                    <p class="description">Save your settings first. The phone with the app must be online and signed in.</p>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="asgw-test">
                        <input type="hidden" name="action" value="asgw_test" />
                        <?php wp_nonce_field('asgw_test'); ?>
                        <input type="text" name="test_phone" placeholder="+40712345678" required />
                        <?php submit_button('Send test SMS', 'primary', 'submit', false); ?>
                    </form>
                </div>

                <div class="asgw-card">
                    <div class="asgw-card-head">
                        <h2>Recent SMS</h2>
                        <a class="button" href="<?php echo esc_url(add_query_arg('refresh', time(), self::page_url()) . '#test'); ?>">Refresh</a>
                    </div>
                    <?php if (!$log) : ?>
                        <p class="asgw-empty">No SMS sent yet. Send a test SMS to see it here.</p>
                    <?php else : ?>
                        <table class="widefat striped asgw-log">
                            <thead><tr><th>Time</th><th>To</th><th>Message</th><th>Status</th></tr></thead>
                            <tbody>
                            <?php foreach ($log as $entry) : ?>
                                <tr>
                                    <td><?php echo esc_html(wp_date(get_option('date_format') . ' H:i', $entry['time'])); ?></td>
                                    <td><?php echo esc_html($entry['phone']); ?></td>
                                    <td>
                                        <?php if ($entry['order_id'] && function_exists('wc_get_order') && ($order = wc_get_order($entry['order_id']))) : ?>
                                            <a href="<?php echo esc_url($order->get_edit_order_url()); ?>"><?php echo esc_html($entry['label']); ?></a>
                                        <?php else : ?>
                                            <?php echo esc_html($entry['label']); ?>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php self::status_badge($entry['status']); ?>
                                        <?php if ($entry['error'] !== '') : ?>
                                            <div class="asgw-error"><?php echo esc_html($entry['error']); ?></div>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>
            </section>
        </div>
        <?php
    }
}

ASGW_WooCommerce::init();

<?php
/**
 * Plugin Name:       MassData OTP Pro
 * Plugin URI:        https://onexusdev.xyz/
 * Description:       SMS OTP verification for WooCommerce registration + order status SMS notifications via the MassData SMS gateway.
 * Version:           5.1.0
 * Requires at least: 5.8
 * Requires PHP:      8.0
 * Requires Plugins:  woocommerce
 * Author:            Moursalin Islam
 * Author URI:        https://onexusdev.xyz
 * Developer:         Moursalin Islam
 * Developer URI:     https://onexusdev.xyz
 * Text Domain:       massdata-otp-pro
 * Domain Path:       /languages
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package   MassData_OTP_Pro
 * @author    Moursalin Islam
 * @copyright 2026 OnexusDev
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

// WooCommerce HPOS (custom order tables) compatibility.
add_action('before_woocommerce_init', function () {
    if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

class MassData_OTP_Pro {

    const VERSION           = '5.1.0';
    const OTP_TTL           = 120;   // seconds the OTP is valid (SMS text is generated from this)
    const VERIFIED_TTL      = 600;   // seconds a verified phone may be used to register
    const MAX_ATTEMPTS      = 5;     // wrong OTP guesses allowed per OTP
    const RESEND_COOLDOWN   = 60;    // seconds between OTP requests for one phone
    const MAX_PER_PHONE_HR  = 5;     // OTP requests per phone per hour
    const MAX_PER_IP_HR     = 10;    // OTP requests per IP per hour
    const LOG_LIMIT         = 200;

    private $option_name      = 'massdata_pro_settings';
    private $sms_option_name  = 'massdata_order_sms_settings';
    private $tpl_option_name  = 'massdata_sms_templates';
    private $logs_option_name = 'massdata_sms_logs';
    private $api_url          = 'https://smsmassdata.massdata.xyz/api/sms/send';
    private $balance_url      = 'https://smsmassdata.massdata.xyz/api/sms/balance';

    /* WooCommerce order statuses with Bengali/English labels (draft excluded on purpose) */
    private $wc_statuses = [
        'pending'    => 'Pending Payment (অপেক্ষমাণ পেমেন্ট)',
        'processing' => 'Processing (প্রসেসিং)',
        'on-hold'    => 'On Hold (হোল্ড)',
        'completed'  => 'Completed (সম্পন্ন)',
        'cancelled'  => 'Cancelled (বাতিল)',
        'refunded'   => 'Refunded (ফেরত)',
        'failed'     => 'Failed (ব্যর্থ)',
    ];

    private $default_templates = [
        'pending'    => "প্রিয় {customer_name},\nআপনার অর্ডার #{order_id} পেমেন্টের জন্য অপেক্ষমাণ।\nমোট: {order_total}\n{shop_name}",
        'processing' => "প্রিয় {customer_name},\nআপনার অর্ডার #{order_id} প্রসেস হচ্ছে।\nমোট: {order_total}\nধন্যবাদ, {shop_name}",
        'on-hold'    => "প্রিয় {customer_name},\nআপনার অর্ডার #{order_id} হোল্ডে আছে।\nবিস্তারিত জানতে যোগাযোগ করুন।\n{shop_name}",
        'completed'  => "প্রিয় {customer_name},\nআপনার অর্ডার #{order_id} সফলভাবে ডেলিভারি হয়েছে।\nআমাদের সাথে থাকুন।\n{shop_name}",
        'cancelled'  => "প্রিয় {customer_name},\nআপনার অর্ডার #{order_id} বাতিল করা হয়েছে।\nসমস্যার জন্য দুঃখিত।\n{shop_name}",
        'refunded'   => "প্রিয় {customer_name},\nআপনার অর্ডার #{order_id} এর পেমেন্ট ফেরত দেওয়া হয়েছে।\nধন্যবাদ, {shop_name}",
        'failed'     => "প্রিয় {customer_name},\nআপনার অর্ডার #{order_id} এর পেমেন্ট ব্যর্থ হয়েছে।\nপুনরায় চেষ্টা করুন।\n{shop_name}",
    ];

    private $default_admin_template = "নতুন অর্ডার পেয়েছেন!\nঅর্ডার নং: #{order_id}\nকাস্টমার: {customer_name}\nমোট: {order_total}\nপেমেন্ট: {payment_method}";

    public function __construct() {
        add_action('init',       [$this, 'load_textdomain']);
        add_action('admin_init', [$this, 'maybe_upgrade']);

        // Admin
        add_action('admin_menu', [$this, 'admin_menu']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('wp_ajax_test_massdata_pro',            [$this, 'test_api']);
        add_action('wp_ajax_massdata_send_test_order_sms', [$this, 'ajax_send_test_order_sms']);
        add_action('wp_ajax_massdata_get_sms_logs',        [$this, 'ajax_get_sms_logs']);
        add_action('wp_ajax_massdata_clear_sms_logs',      [$this, 'ajax_clear_sms_logs']);
        add_filter('admin_footer_text', [$this, 'add_admin_footer_credit']);

        // Frontend OTP
        add_action('woocommerce_register_form', [$this, 'add_otp_field']);
        add_action('wp_enqueue_scripts',        [$this, 'enqueue_scripts']);
        add_action('wp_footer',                 [$this, 'add_footer_credit']);

        // AJAX OTP (guests + logged-in)
        add_action('wp_ajax_nopriv_pro_send_otp',   [$this, 'send_otp']);
        add_action('wp_ajax_pro_send_otp',          [$this, 'send_otp']);
        add_action('wp_ajax_nopriv_pro_verify_otp', [$this, 'verify_otp']);
        add_action('wp_ajax_pro_verify_otp',        [$this, 'verify_otp']);

        // Validation & save
        add_action('woocommerce_register_post',    [$this, 'validate_otp'], 10, 3);
        add_action('woocommerce_created_customer', [$this, 'save_phone'],   10, 1);

        // Order SMS
        add_action('woocommerce_order_status_changed',                 [$this, 'order_status_changed_sms'], 10, 4);
        add_action('woocommerce_checkout_order_processed',             [$this, 'new_order_sms_classic'],    10, 3);
        add_action('woocommerce_store_api_checkout_order_processed',   [$this, 'new_order_sms_block'],      10, 1);
        add_action('massdata_send_order_sms',                          [$this, 'process_queued_sms'],       10, 3);
    }

    public function load_textdomain() {
        load_plugin_textdomain('massdata-otp-pro', false, dirname(plugin_basename(__FILE__)) . '/languages');
    }

    /** One-time cleanup of the removed "footer integrity" system from older versions. */
    public function maybe_upgrade() {
        if (get_option('massdata_pro_version') === self::VERSION) return;
        delete_option('massdata_footer_hash');
        $old_log = WP_CONTENT_DIR . '/massdata-security.log';
        if (file_exists($old_log)) @unlink($old_log);
        update_option('massdata_pro_version', self::VERSION, false);
    }

    public static function uninstall() {
        foreach (['massdata_pro_settings', 'massdata_order_sms_settings', 'massdata_sms_templates', 'massdata_sms_logs', 'massdata_footer_hash', 'massdata_pro_version'] as $opt) {
            delete_option($opt);
        }
        $old_log = WP_CONTENT_DIR . '/massdata-security.log';
        if (file_exists($old_log)) @unlink($old_log);
    }

    // ================================================================
    //  SETTINGS HELPERS
    // ================================================================

    private function get_settings() {
        $s = get_option($this->option_name, []);
        return wp_parse_args(is_array($s) ? $s : [], [
            'enabled'      => 0,
            'company_name' => 'Your Company',
            'api_key'      => '',
            'sender_id'    => '',
            'show_credit'  => 1,
        ]);
    }

    private function get_sms_settings() {
        $s = get_option($this->sms_option_name, []);
        return wp_parse_args(is_array($s) ? $s : [], [
            'enabled'         => 0,
            'notify_admin'    => 0,
            'admin_phone'     => '',
            'admin_template'  => $this->default_admin_template,
            'active_statuses' => array_keys($this->wc_statuses),
        ]);
    }

    private function get_templates() {
        $t = get_option($this->tpl_option_name, []);
        return wp_parse_args(is_array($t) ? $t : [], $this->default_templates);
    }

    private function is_active() {
        $s = $this->get_settings();
        return !empty($s['enabled']) && !empty($s['api_key']) && !empty($s['sender_id']);
    }

    public function register_settings() {
        register_setting('massdata_pro_settings', $this->option_name, [
            'type' => 'array', 'sanitize_callback' => [$this, 'sanitize_otp_settings'],
        ]);
        register_setting('massdata_order_sms_group', $this->sms_option_name, [
            'type' => 'array', 'sanitize_callback' => [$this, 'sanitize_sms_settings'],
        ]);
        register_setting('massdata_sms_templates_group', $this->tpl_option_name, [
            'type' => 'array', 'sanitize_callback' => [$this, 'sanitize_templates'],
        ]);
    }

    public function sanitize_otp_settings($in) {
        $in = is_array($in) ? $in : [];
        return [
            'enabled'      => empty($in['enabled']) ? 0 : 1,
            'show_credit'  => empty($in['show_credit']) ? 0 : 1,
            'company_name' => sanitize_text_field($in['company_name'] ?? ''),
            'api_key'      => sanitize_text_field(trim($in['api_key'] ?? '')),
            'sender_id'    => sanitize_text_field(trim($in['sender_id'] ?? '')),
        ];
    }

    public function sanitize_sms_settings($in) {
        $in    = is_array($in) ? $in : [];
        $phone = trim((string)($in['admin_phone'] ?? ''));
        $admin = $phone === '' ? '' : $this->normalize_phone($phone);
        if ($phone !== '' && $admin === '') {
            add_settings_error($this->sms_option_name, 'bad_admin_phone', 'Admin ফোন নম্বর সঠিক নয় (01XXXXXXXXX)।');
        }
        $statuses = array_values(array_intersect(array_keys($this->wc_statuses), (array)($in['active_statuses'] ?? [])));
        return [
            'enabled'         => empty($in['enabled']) ? 0 : 1,
            'notify_admin'    => empty($in['notify_admin']) ? 0 : 1,
            'admin_phone'     => $admin,
            'admin_template'  => sanitize_textarea_field($in['admin_template'] ?? ''),
            'active_statuses' => $statuses,
        ];
    }

    public function sanitize_templates($in) {
        $in  = is_array($in) ? $in : [];
        $out = [];
        foreach (array_keys($this->wc_statuses) as $status) {
            $out[$status]              = sanitize_textarea_field($in[$status] ?? '');
            $out[$status . '_enabled'] = empty($in[$status . '_enabled']) ? 0 : 1;
        }
        return $out;
    }

    // ================================================================
    //  GENERIC HELPERS
    // ================================================================

    /** Returns 01XXXXXXXXX or '' when the number is not a valid Bangladeshi mobile. */
    private function normalize_phone($raw) {
        $d = preg_replace('/\D+/', '', (string)$raw);
        if (strlen($d) === 13 && strpos($d, '880') === 0) {
            $d = '0' . substr($d, 3);
        }
        return preg_match('/^01[3-9]\d{8}$/', $d) ? $d : '';
    }

    private function gateway_number($phone) {
        return '880' . substr($phone, 1);
    }

    private function client_ip() {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        // Behind Cloudflare/proxy, filter this to return the real client IP.
        return (string) apply_filters('massdata_client_ip', $ip);
    }

    /** Simple counter-based rate limit. Returns false when the limit is already reached. */
    private function rate_hit($key, $max, $ttl) {
        $n = (int) get_transient($key);
        if ($n >= $max) return false;
        set_transient($key, $n + 1, $ttl);
        return true;
    }

    private function phone_in_use($phone) {
        $variants = [$phone, '88' . $phone, '+88' . $phone, $this->gateway_number($phone)];
        $ids = get_users([
            'number'     => 1,
            'fields'     => 'ID',
            'meta_query' => [[ 'key' => 'billing_phone', 'value' => $variants, 'compare' => 'IN' ]],
        ]);
        return !empty($ids);
    }

    private function redact($text) {
        $s = $this->get_settings();
        if (!empty($s['api_key'])) {
            $text = str_replace([$s['api_key'], rawurlencode($s['api_key']), urlencode($s['api_key'])], '***', (string)$text);
        }
        return (string)$text;
    }

    private function checkbox($name, $checked, $label, $extra = '') {
        echo '<input type="hidden" name="' . esc_attr($name) . '" value="0">';
        echo '<label><input type="checkbox" name="' . esc_attr($name) . '" value="1" ' . checked((bool)$checked, true, false) . ' ' . $extra . '> ' . esc_html($label) . '</label>';
    }

    // ================================================================
    //  GATEWAY
    // ================================================================

    /**
     * Send one SMS through the MassData gateway.
     * $phone must be 01XXXXXXXXX. Returns ['success'=>bool,'error'=>string].
     */
    private function gateway_send($phone, $message) {
        $s = $this->get_settings();
        if (empty($s['api_key']) || empty($s['sender_id'])) {
            return ['success' => false, 'error' => 'API Key বা Sender ID সেট করা নেই'];
        }
        $phone = $this->normalize_phone($phone);
        if ($phone === '') {
            return ['success' => false, 'error' => 'ফোন নম্বর সঠিক নয়'];
        }

        $url = $this->api_url . '?' . http_build_query([
            'apiKey'         => $s['api_key'],
            'contactNumbers' => $this->gateway_number($phone),
            'senderId'       => $s['sender_id'],
            'textBody'       => $message,
            'type'           => apply_filters('massdata_sms_type', 'text'),
            'label'          => 'transactional',
        ]);

        $response = wp_remote_get($url, [
            'timeout'   => 15,
            'sslverify' => (bool) apply_filters('massdata_sslverify', true),
        ]);

        if (is_wp_error($response)) {
            return ['success' => false, 'error' => $this->redact($response->get_error_message())];
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if ($code >= 200 && $code < 300 && is_array($data) && isset($data['dlrRef'])) {
            return ['success' => true, 'error' => ''];
        }
        return ['success' => false, 'error' => 'HTTP ' . $code . ': ' . mb_substr($this->redact($body), 0, 200)];
    }

    private function log_sms($entry) {
        $logs = get_option($this->logs_option_name, []);
        if (!is_array($logs)) $logs = [];
        $entry['time'] = wp_date('Y-m-d H:i:s');
        $logs[] = $entry;
        if (count($logs) > self::LOG_LIMIT) {
            $logs = array_slice($logs, -self::LOG_LIMIT);
        }
        update_option($this->logs_option_name, $logs, false); // autoload = false
    }

    // ================================================================
    //  STATUS HELPERS
    // ================================================================

    private function get_status_icon($status) {
        $icons = ['pending' => '⏳', 'processing' => '🔄', 'on-hold' => '⏸️', 'completed' => '✅', 'cancelled' => '❌', 'refunded' => '↩️', 'failed' => '❗'];
        return $icons[$status] ?? '📦';
    }

    private function get_status_color($status) {
        $colors = [
            'pending' => '#f39c12', 'processing' => '#3498db', 'on-hold' => '#9b59b6', 'completed' => '#27ae60',
            'cancelled' => '#e74c3c', 'refunded' => '#1abc9c', 'failed' => '#c0392b', 'new' => '#2980b9',
        ];
        return $colors[$status] ?? '#7f8c8d';
    }

    // ================================================================
    //  ADMIN MENU & CREDIT
    // ================================================================

    public function admin_menu() {
        add_menu_page('MassData OTP Pro', 'MassData SMS Pro', 'manage_options', 'massdata-pro', [$this, 'admin_page'], 'dashicons-phone', 56);
        add_submenu_page('massdata-pro', 'OTP Settings',  'OTP সেটিংস',   'manage_options', 'massdata-pro',           [$this, 'admin_page']);
        add_submenu_page('massdata-pro', 'Order SMS',     'অর্ডার SMS',    'manage_options', 'massdata-order-sms',     [$this, 'order_sms_page']);
        add_submenu_page('massdata-pro', 'SMS Templates', 'SMS টেমপ্লেট',  'manage_options', 'massdata-sms-templates', [$this, 'sms_templates_page']);
        add_submenu_page('massdata-pro', 'SMS Logs',      'SMS লগ',        'manage_options', 'massdata-sms-logs',      [$this, 'sms_logs_page']);
    }

    /** Only shown on this plugin's own admin screens. */
    public function add_admin_footer_credit($text) {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ($screen && strpos($screen->id, 'massdata') !== false) {
            $text .= '<br><span style="color:#666;font-size:11px;">MassData OTP Pro by <a href="https://onexusdev.xyz" target="_blank" rel="noopener">OnexusDev</a> | Developed by Moursalin Islam</span>';
        }
        return $text;
    }

    // ================================================================
    //  ADMIN PAGE — OTP SETTINGS
    // ================================================================

    public function admin_page() {
        if (!current_user_can('manage_options')) return;
        $s = $this->get_settings();
        $n = $this->option_name;
        ?>
        <div class="wrap">
            <h1>📱 MassData OTP Pro — সেটিংস</h1>
            <?php settings_errors(); ?>

            <div style="background:#fff;padding:20px;max-width:650px;border-radius:6px;margin-top:20px;border:1px solid #ddd;">
                <form method="post" action="options.php">
                    <?php settings_fields('massdata_pro_settings'); ?>
                    <table class="form-table">
                        <tr>
                            <th>Status</th>
                            <td><?php $this->checkbox($n . '[enabled]', $s['enabled'], 'OTP Verification চালু করুন'); ?></td>
                        </tr>
                        <tr>
                            <th>Company Name</th>
                            <td>
                                <input type="text" name="<?php echo esc_attr($n); ?>[company_name]" value="<?php echo esc_attr($s['company_name']); ?>" class="regular-text" style="width:100%;">
                                <p class="description">SMS-এ এই নাম দেখাবে</p>
                            </td>
                        </tr>
                        <tr>
                            <th>API Key</th>
                            <td><input type="password" id="md_api_key" autocomplete="new-password" name="<?php echo esc_attr($n); ?>[api_key]" value="<?php echo esc_attr($s['api_key']); ?>" class="regular-text" style="width:100%;"></td>
                        </tr>
                        <tr>
                            <th>Sender ID</th>
                            <td><input type="text" name="<?php echo esc_attr($n); ?>[sender_id]" value="<?php echo esc_attr($s['sender_id']); ?>" class="regular-text" style="width:100%;"></td>
                        </tr>
                        <tr>
                            <th>ক্রেডিট</th>
                            <td>
                                <?php $this->checkbox($n . '[show_credit]', $s['show_credit'], 'রেজিস্ট্রেশন পেজে ডেভেলপার ক্রেডিট দেখান'); ?>
                            </td>
                        </tr>
                        <tr>
                            <th>API Test</th>
                            <td>
                                <button type="button" id="test_api_btn" class="button button-primary">🔌 API Test করুন</button>
                                <span id="test_result" style="margin-left:10px;font-weight:bold;"></span>
                            </td>
                        </tr>
                    </table>
                    <?php submit_button('সেটিংস সেভ করুন'); ?>
                </form>

                <div style="margin-top:25px;padding:15px;background:#f0f8ff;border-left:4px solid #0073aa;">
                    <h3>📱 OTP SMS প্রিভিউ</h3>
                    <pre style="background:#fff;padding:15px;border:1px solid #ddd;"><?php echo esc_html($s['company_name']); ?>

Your OTP Is: 123456
Valid <?php echo (int)(self::OTP_TTL / 60); ?> Minutes
Thanks From
<?php echo esc_html($s['company_name']); ?></pre>
                </div>

                <div style="margin-top:20px;padding:15px;background:#f9f9f9;border-left:4px solid #46b450;">
                    <h3>👨‍💻 Developer Information</h3>
                    <p><strong>Moursalin Islam</strong><br>Email: <a href="mailto:morsalinislam.net@gmail.com">morsalinislam.net@gmail.com</a></p>
                    <p><strong>OnexusDev</strong><br>
                    Website: <a href="https://onexusdev.xyz" target="_blank" rel="noopener">onexusdev.xyz</a> |
                    Email: <a href="mailto:onexusdev@gmail.com">onexusdev@gmail.com</a> |
                    Facebook: <a href="https://facebook.com/onexusdev" target="_blank" rel="noopener">facebook.com/onexusdev</a></p>
                    <p style="font-family:monospace;color:#666;">&lt;Code The Future, Live The Dream/&gt;</p>
                </div>
            </div>
        </div>
        <script>
        jQuery(function($){
            function show($el, msg, color){ $el.empty().append($('<span>').css('color', color).text(msg)); }
            $('#test_api_btn').on('click', function(){
                var key = $('#md_api_key').val();
                if(!key){ alert('API Key দিন'); return; }
                show($('#test_result'), 'Testing...', '#3498db');
                $.post(ajaxurl, {action:'test_massdata_pro', key:key, nonce:'<?php echo esc_js(wp_create_nonce('test_pro')); ?>'}, function(res){
                    if(res.success) show($('#test_result'), '✅ সফল! Balance: ৳' + res.data, '#27ae60');
                    else show($('#test_result'), '❌ ' + res.data, '#e74c3c');
                }).fail(function(){ show($('#test_result'), '❌ Connection Failed', '#e74c3c'); });
            });
        });
        </script>
        <?php
    }

    // ================================================================
    //  ADMIN PAGE — ORDER SMS SETTINGS
    // ================================================================

    public function order_sms_page() {
        if (!current_user_can('manage_options')) return;
        $s = $this->get_sms_settings();
        $n = $this->sms_option_name;
        ?>
        <div class="wrap">
            <h1>🛒 অর্ডার SMS নোটিফিকেশন সেটিংস</h1>
            <?php settings_errors(); ?>
            <div style="display:flex;gap:20px;flex-wrap:wrap;margin-top:20px;">

                <div style="flex:1;min-width:380px;background:#fff;padding:20px;border-radius:6px;border:1px solid #ddd;">
                    <form method="post" action="options.php">
                        <?php settings_fields('massdata_order_sms_group'); ?>
                        <h2 style="border-bottom:2px solid #0073aa;padding-bottom:8px;">⚙️ সাধারণ সেটিংস</h2>
                        <table class="form-table">
                            <tr>
                                <th>Order SMS চালু করুন</th>
                                <td><?php $this->checkbox($n . '[enabled]', $s['enabled'], 'অর্ডার SMS পাঠানো সক্রিয় করুন'); ?></td>
                            </tr>
                            <tr>
                                <th>Admin নোটিফিকেশন</th>
                                <td>
                                    <?php $this->checkbox($n . '[notify_admin]', $s['notify_admin'], 'নতুন অর্ডার হলে Admin কে SMS পাঠান'); ?><br>
                                    <input type="text" name="<?php echo esc_attr($n); ?>[admin_phone]" value="<?php echo esc_attr($s['admin_phone']); ?>" placeholder="01XXXXXXXXX" class="regular-text" style="margin-top:6px;">
                                    <p class="description">Admin এর ফোন নম্বর (বাংলাদেশ ফরম্যাট)</p>
                                </td>
                            </tr>
                            <tr>
                                <th>Admin অর্ডার টেমপ্লেট</th>
                                <td>
                                    <textarea name="<?php echo esc_attr($n); ?>[admin_template]" rows="5" style="width:100%;font-family:monospace;"><?php echo esc_textarea($s['admin_template']); ?></textarea>
                                    <p class="description">ভেরিয়েবল: {order_id} {customer_name} {order_total} {payment_method} {shop_name}</p>
                                </td>
                            </tr>
                            <tr>
                                <th>কাস্টমারকে SMS যাবে যেসব স্ট্যাটাসে</th>
                                <td>
                                    <?php foreach ($this->wc_statuses as $status => $label): ?>
                                    <label style="display:block;margin-bottom:6px;">
                                        <input type="checkbox" name="<?php echo esc_attr($n); ?>[active_statuses][]" value="<?php echo esc_attr($status); ?>" <?php checked(in_array($status, (array)$s['active_statuses'], true)); ?>>
                                        <?php echo esc_html($label); ?>
                                    </label>
                                    <?php endforeach; ?>
                                </td>
                            </tr>
                        </table>
                        <?php submit_button('সেটিংস সেভ করুন'); ?>
                    </form>

                    <div style="margin-top:20px;padding:15px;background:#fff8e1;border-left:4px solid #ffa000;border-radius:4px;">
                        <h3>🧪 টেস্ট SMS পাঠান</h3>
                        <input type="text" id="test_sms_phone" placeholder="01XXXXXXXXX" class="regular-text" style="width:60%;"><br><br>
                        <select id="test_sms_status" style="width:60%;padding:6px;margin-bottom:10px;">
                            <?php foreach ($this->wc_statuses as $k => $v): ?>
                                <option value="<?php echo esc_attr($k); ?>"><?php echo esc_html($v); ?></option>
                            <?php endforeach; ?>
                        </select><br>
                        <button type="button" id="btn_test_order_sms" class="button button-primary">📤 টেস্ট SMS পাঠান</button>
                        <span id="test_sms_result" style="margin-left:10px;font-weight:bold;"></span>
                    </div>
                </div>

                <div style="min-width:260px;max-width:320px;">
                    <div style="background:#e8f5e9;padding:15px;border-radius:6px;border:1px solid #a5d6a7;margin-bottom:15px;">
                        <h3 style="margin-top:0;color:#2e7d32;">📌 ভেরিয়েবল তালিকা</h3>
                        <table style="width:100%;font-size:13px;">
                            <tr><td><code>{customer_name}</code></td><td>কাস্টমারের নাম</td></tr>
                            <tr><td><code>{order_id}</code></td><td>অর্ডার নম্বর</td></tr>
                            <tr><td><code>{order_total}</code></td><td>মোট টাকা</td></tr>
                            <tr><td><code>{order_status}</code></td><td>অর্ডার স্ট্যাটাস</td></tr>
                            <tr><td><code>{payment_method}</code></td><td>পেমেন্ট পদ্ধতি</td></tr>
                            <tr><td><code>{shop_name}</code></td><td>শপের নাম</td></tr>
                            <tr><td><code>{order_date}</code></td><td>অর্ডারের তারিখ</td></tr>
                            <tr><td><code>{billing_address}</code></td><td>বিলিং ঠিকানা</td></tr>
                            <tr><td><code>{shipping_address}</code></td><td>শিপিং ঠিকানা</td></tr>
                            <tr><td><code>{items_list}</code></td><td>পণ্যের তালিকা</td></tr>
                            <tr><td><code>{customer_note}</code></td><td>কাস্টমারের নোট</td></tr>
                        </table>
                    </div>
                    <div style="background:#e3f2fd;padding:15px;border-radius:6px;border:1px solid #90caf9;">
                        <h3 style="margin-top:0;color:#1565c0;">💡 টিপস</h3>
                        <ul style="font-size:13px;padding-left:18px;">
                            <li>SMS টেমপ্লেট "SMS টেমপ্লেট" মেনু থেকে কাস্টমাইজ করুন</li>
                            <li>কাস্টমার SMS শুধু স্ট্যাটাস বদলালে যায় (একই স্ট্যাটাসে ডুপ্লিকেট যায় না)</li>
                            <li>বাংলা SMS-এ ৭০ অক্ষর = ১ সেগমেন্ট, তাই টেমপ্লেট ছোট রাখুন</li>
                            <li>Bangladeshi নম্বর ফরম্যাট: 01XXXXXXXXX</li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>

        <script>
        jQuery(function($){
            function show($el, msg, color){ $el.empty().append($('<span>').css('color', color).text(msg)); }
            $('#btn_test_order_sms').on('click', function(){
                var $b = $(this), phone = $.trim($('#test_sms_phone').val()), status = $('#test_sms_status').val();
                if(!/^01[3-9]\d{8}$/.test(phone)){ alert('সঠিক বাংলাদেশি নম্বর দিন (01XXXXXXXXX)'); return; }
                $b.text('পাঠানো হচ্ছে...').prop('disabled', true);
                show($('#test_sms_result'), '⏳ পাঠানো হচ্ছে...', '#3498db');
                $.post(ajaxurl, {action:'massdata_send_test_order_sms', phone:phone, status:status, nonce:'<?php echo esc_js(wp_create_nonce('massdata_order_sms')); ?>'}, function(res){
                    if(res.success) show($('#test_sms_result'), '✅ ' + res.data, '#27ae60');
                    else show($('#test_sms_result'), '❌ ' + res.data, '#e74c3c');
                }).fail(function(){ show($('#test_sms_result'), '❌ Error', '#e74c3c'); })
                  .always(function(){ $b.text('📤 টেস্ট SMS পাঠান').prop('disabled', false); });
            });
        });
        </script>
        <?php
    }

    // ================================================================
    //  ADMIN PAGE — SMS TEMPLATES
    // ================================================================

    public function sms_templates_page() {
        if (!current_user_can('manage_options')) return;
        $templates = $this->get_templates();
        ?>
        <div class="wrap">
            <h1>✉️ SMS টেমপ্লেট সেটিংস</h1>
            <?php settings_errors(); ?>
            <p style="color:#666;">প্রতিটি অর্ডার স্ট্যাটাসের জন্য আলাদা SMS টেমপ্লেট তৈরি করুন। টেমপ্লেটে ভেরিয়েবল ব্যবহার করুন।</p>

            <div style="background:#e3f2fd;padding:12px 20px;border-radius:6px;margin-bottom:20px;border:1px solid #90caf9;max-width:900px;">
                <strong>📌 ভেরিয়েবল:</strong>
                <code>{customer_name}</code> <code>{order_id}</code> <code>{order_total}</code>
                <code>{order_status}</code> <code>{payment_method}</code> <code>{shop_name}</code>
                <code>{order_date}</code> <code>{billing_address}</code> <code>{shipping_address}</code>
                <code>{items_list}</code> <code>{customer_note}</code>
            </div>

            <form method="post" action="options.php">
                <?php settings_fields('massdata_sms_templates_group'); ?>
                <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(420px,1fr));gap:18px;max-width:1100px;">
                    <?php foreach ($this->wc_statuses as $status => $label):
                        $color = $this->get_status_color($status);
                        $field = $this->tpl_option_name . '[' . $status . ']';
                        $on    = !isset($templates[$status . '_enabled']) || !empty($templates[$status . '_enabled']);
                    ?>
                    <div class="massdata-tpl" style="background:#fff;border:1px solid #ddd;border-radius:8px;overflow:hidden;box-shadow:0 1px 4px rgba(0,0,0,.06);">
                        <div style="background:<?php echo esc_attr($color); ?>;color:#fff;padding:10px 15px;display:flex;justify-content:space-between;align-items:center;">
                            <strong><?php echo esc_html($this->get_status_icon($status) . ' ' . $label); ?></strong>
                            <span style="font-weight:normal;font-size:12px;">
                                <input type="hidden" name="<?php echo esc_attr($field); ?>_enabled" value="0">
                                <label style="cursor:pointer;"><input type="checkbox" name="<?php echo esc_attr($field); ?>_enabled" value="1" <?php checked($on); ?> style="margin-right:4px;">সক্রিয়</label>
                            </span>
                        </div>
                        <div style="padding:15px;">
                            <textarea name="<?php echo esc_attr($field); ?>" rows="6"
                                style="width:100%;font-family:monospace;font-size:12px;border:1px solid #ccc;border-radius:4px;padding:8px;box-sizing:border-box;"
                                placeholder="<?php echo esc_attr($this->default_templates[$status] ?? ''); ?>"><?php echo esc_textarea($templates[$status] ?? ''); ?></textarea>
                            <div style="display:flex;justify-content:space-between;align-items:center;margin-top:6px;">
                                <small style="color:#888;">ভেরিয়েবল ব্যবহার করুন উপরের তালিকা থেকে</small>
                                <button type="button" class="button button-small btn-reset-template" data-default="<?php echo esc_attr($this->default_templates[$status] ?? ''); ?>">↩ রিসেট</button>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <div style="margin-top:25px;"><?php submit_button('সকল টেমপ্লেট সেভ করুন', 'primary large'); ?></div>
            </form>
        </div>

        <script>
        jQuery(function($){
            $('.btn-reset-template').on('click', function(){
                $(this).closest('.massdata-tpl').find('textarea').val($(this).attr('data-default'));
            });
        });
        </script>
        <?php
    }

    // ================================================================
    //  ADMIN PAGE — SMS LOGS
    // ================================================================

    public function sms_logs_page() {
        if (!current_user_can('manage_options')) return;
        $logs = get_option($this->logs_option_name, []);
        $logs = is_array($logs) ? array_reverse($logs) : [];
        ?>
        <div class="wrap">
            <h1>📋 SMS লগ</h1>
            <div style="display:flex;justify-content:space-between;align-items:center;max-width:1000px;margin-bottom:15px;">
                <p style="color:#666;margin:0;">মোট লগ: <strong><?php echo (int) count($logs); ?></strong> টি (সর্বশেষ <?php echo (int) self::LOG_LIMIT; ?>টি রাখা হয়)</p>
                <button type="button" id="btn_clear_logs" class="button button-secondary">🗑️ সব লগ মুছুন</button>
            </div>

            <?php if (empty($logs)): ?>
            <div style="background:#fff;padding:40px;text-align:center;border-radius:6px;border:1px solid #ddd;max-width:1000px;">
                <span style="font-size:48px;">📭</span>
                <p style="color:#666;font-size:16px;">এখনো কোনো SMS লগ নেই।</p>
            </div>
            <?php else: ?>
            <table class="widefat striped" style="max-width:1000px;">
                <thead>
                    <tr>
                        <th width="160">তারিখ/সময়</th>
                        <th width="80">অর্ডার</th>
                        <th width="120">ফোন</th>
                        <th width="110">স্ট্যাটাস</th>
                        <th>বার্তা</th>
                        <th width="80">ফলাফল</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($logs as $log):
                        $oid   = (int)($log['order_id'] ?? 0);
                        $order = $oid ? wc_get_order($oid) : false;
                    ?>
                    <tr>
                        <td style="font-size:12px;"><?php echo esc_html($log['time'] ?? ''); ?></td>
                        <td>
                            <?php if ($order): ?>
                                <a href="<?php echo esc_url($order->get_edit_order_url()); ?>" target="_blank" rel="noopener">#<?php echo esc_html($order->get_order_number()); ?></a>
                            <?php else: ?>
                                #<?php echo esc_html($oid ?: '—'); ?>
                            <?php endif; ?>
                        </td>
                        <td><?php echo esc_html($log['phone'] ?? ''); ?></td>
                        <td>
                            <span style="padding:2px 8px;border-radius:3px;font-size:11px;background:<?php echo esc_attr($this->get_status_color($log['status'] ?? '')); ?>;color:#fff;">
                                <?php echo esc_html(($log['status'] ?? '') . (($log['target'] ?? '') === 'admin' ? ' (admin)' : '')); ?>
                            </span>
                        </td>
                        <td style="font-size:12px;white-space:pre-wrap;max-width:380px;"><?php echo esc_html($log['message'] ?? ''); ?></td>
                        <td>
                            <?php if (!empty($log['success'])): ?>
                                <span style="color:#27ae60;">✅ সফল</span>
                            <?php else: ?>
                                <span style="color:#e74c3c;" title="<?php echo esc_attr($log['error'] ?? ''); ?>">❌ ব্যর্থ</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </div>

        <script>
        jQuery(function($){
            $('#btn_clear_logs').on('click', function(){
                if(!confirm('সব SMS লগ মুছে ফেলবেন?')) return;
                $(this).text('মুছছে...').prop('disabled', true);
                $.post(ajaxurl, {action:'massdata_clear_sms_logs', nonce:'<?php echo esc_js(wp_create_nonce('massdata_logs')); ?>'}, function(res){
                    if(res.success) location.reload();
                    else alert('Error: ' + res.data);
                });
            });
        });
        </script>
        <?php
    }

    // ================================================================
    //  ADMIN AJAX
    // ================================================================

    public function test_api() {
        check_ajax_referer('test_pro', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error('অনুমতি নেই');

        $key = isset($_POST['key']) ? sanitize_text_field(wp_unslash($_POST['key'])) : '';
        if ($key === '') wp_send_json_error('API Key দিন');

        $response = wp_remote_get($this->balance_url . '?apiKey=' . rawurlencode($key), [
            'timeout'   => 15,
            'sslverify' => (bool) apply_filters('massdata_sslverify', true),
        ]);
        if (is_wp_error($response)) wp_send_json_error('Connection failed');

        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (is_array($data) && isset($data['balance']) && is_scalar($data['balance'])) {
            wp_send_json_success((string) $data['balance']);
        }
        wp_send_json_error('Invalid API Key');
    }

    public function ajax_send_test_order_sms() {
        check_ajax_referer('massdata_order_sms', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error('অনুমতি নেই');

        $phone  = $this->normalize_phone(isset($_POST['phone']) ? wp_unslash($_POST['phone']) : '');
        $status = isset($_POST['status']) ? sanitize_key(wp_unslash($_POST['status'])) : 'processing';

        if ($phone === '') wp_send_json_error('সঠিক বাংলাদেশি নম্বর দিন (01XXXXXXXXX)');
        if (!isset($this->wc_statuses[$status])) wp_send_json_error('অবৈধ স্ট্যাটাস');

        $templates = $this->get_templates();
        $template  = $templates[$status] !== '' ? $templates[$status] : "Test SMS for status: $status";

        $vars = [
            '{customer_name}'    => 'Test কাস্টমার',
            '{order_id}'         => '12345',
            '{order_total}'      => '৳ 1,500.00',
            '{order_status}'     => $status,
            '{payment_method}'   => 'bKash',
            '{shop_name}'        => get_bloginfo('name'),
            '{order_date}'       => wp_date('d/m/Y'),
            '{billing_address}'  => 'ঢাকা, বাংলাদেশ',
            '{shipping_address}' => 'ঢাকা, বাংলাদেশ',
            '{items_list}'       => 'Test Product x1',
            '{customer_note}'    => 'Test নোট',
        ];

        $result = $this->gateway_send($phone, strtr($template, $vars));
        if ($result['success']) {
            wp_send_json_success("SMS সফলভাবে পাঠানো হয়েছে: $phone");
        }
        wp_send_json_error('SMS ব্যর্থ: ' . ($result['error'] ?: 'অজানা ত্রুটি'));
    }

    public function ajax_get_sms_logs() {
        check_ajax_referer('massdata_logs', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error('অনুমতি নেই');
        $logs = get_option($this->logs_option_name, []);
        wp_send_json_success(array_reverse(is_array($logs) ? $logs : []));
    }

    public function ajax_clear_sms_logs() {
        check_ajax_referer('massdata_logs', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error('অনুমতি নেই');
        update_option($this->logs_option_name, [], false);
        wp_send_json_success('লগ মুছে ফেলা হয়েছে');
    }

    // ================================================================
    //  FRONTEND — OTP FORM, SCRIPT, CREDIT
    // ================================================================

    public function add_otp_field() {
        if (!$this->is_active()) return;
        ?>
        <div style="margin:15px 0;padding:15px;background:#f9f9f9;border:1px solid #eee;border-radius:4px;">
            <p><strong>📱 ফোন যাচাইকরণ (প্রয়োজনীয়)</strong></p>
            <input type="tel" id="pro_phone" name="pro_phone" placeholder="01XXXXXXXXX" autocomplete="tel" style="width:100%;padding:8px;margin-bottom:10px;border:1px solid #ddd;border-radius:3px;">
            <div style="margin:10px 0;">
                <button type="button" id="pro_send" style="padding:8px 15px;background:#333;color:#fff;border:none;border-radius:3px;cursor:pointer;">📨 OTP পাঠান</button>
                <span id="pro_send_status" style="margin-left:8px;"></span>
            </div>
            <div id="pro_verify_box" style="display:none;margin-top:10px;">
                <input type="text" id="pro_otp" inputmode="numeric" maxlength="6" autocomplete="one-time-code" placeholder="৬ সংখ্যার OTP দিন" style="width:100%;padding:8px;margin-bottom:10px;border:1px solid #ddd;border-radius:3px;">
                <div>
                    <button type="button" id="pro_verify" style="padding:8px 15px;background:#333;color:#fff;border:none;border-radius:3px;cursor:pointer;">✓ যাচাই করুন</button>
                    <span id="pro_verify_status" style="margin-left:8px;"></span>
                </div>
            </div>
            <?php /* Client-side UX flag only. The server independently re-checks the verification. */ ?>
            <input type="hidden" id="pro_verified" value="no">
        </div>
        <?php
    }

    public function enqueue_scripts() {
        if (!function_exists('is_account_page') || !is_account_page() || is_user_logged_in() || !$this->is_active()) return;

        $cfg = [
            'ajax'     => admin_url('admin-ajax.php'),
            'nonce'    => wp_create_nonce('pro_nonce'),
            'cooldown' => self::RESEND_COOLDOWN,
            'i'        => [
                'send'     => '📨 OTP পাঠান',
                'resend'   => '📨 আবার পাঠান',
                'sending'  => 'পাঠানো হচ্ছে...',
                'sent'     => '✅ OTP পাঠানো হয়েছে',
                'verifying'=> 'যাচাই হচ্ছে...',
                'verify'   => '✓ যাচাই করুন',
                'done'     => '✅ ফোন যাচাই সম্পন্ন!',
                'badPhone' => 'সঠিক বাংলাদেশি নম্বর দিন',
                'badOtp'   => '৬ সংখ্যার OTP দিন',
                'network'  => 'নেটওয়ার্ক সমস্যা',
                'refresh'  => 'পেজটি রিফ্রেশ করে আবার চেষ্টা করুন',
                'needVerify' => 'প্রথমে ফোন নম্বর যাচাই করুন',
                'error'    => 'কিছু ভুল হয়েছে',
            ],
        ];

        $js = <<<'JS'
jQuery(function($){
    var C = window.MDOTP || {}, T = C.i || {};
    function say($el, msg, color){ $el.empty().append($('<span>').css('color', color).text(msg)); }

    function cooldown($btn, secs){
        var left = secs;
        $btn.prop('disabled', true).text(T.resend + ' (' + left + ')');
        var t = setInterval(function(){
            left--;
            if (left <= 0) { clearInterval(t); $btn.prop('disabled', false).text(T.send); }
            else { $btn.text(T.resend + ' (' + left + ')'); }
        }, 1000);
    }

    $('#pro_send').on('click', function(){
        var $b = $(this), phone = $.trim($('#pro_phone').val());
        if (!/^01[3-9]\d{8}$/.test(phone)) { alert(T.badPhone); return; }
        $b.prop('disabled', true).text(T.sending);
        say($('#pro_send_status'), T.sending, '#3498db');
        $.post(C.ajax, {action:'pro_send_otp', phone:phone, nonce:C.nonce}, function(res){
            if (res && res.success) {
                say($('#pro_send_status'), T.sent, '#27ae60');
                $('#pro_verify_box').show(); $('#pro_otp').trigger('focus');
                cooldown($b, C.cooldown);
            } else {
                say($('#pro_send_status'), '❌ ' + ((res && res.data) || T.error), '#e74c3c');
                $b.prop('disabled', false).text(T.send);
            }
        }).fail(function(xhr){
            say($('#pro_send_status'), '❌ ' + (xhr.status === 403 ? T.refresh : T.network), '#e74c3c');
            $b.prop('disabled', false).text(T.send);
        });
    });

    $('#pro_verify').on('click', function(){
        var $b = $(this), phone = $.trim($('#pro_phone').val()), otp = $.trim($('#pro_otp').val());
        if (!/^\d{6}$/.test(otp)) { alert(T.badOtp); return; }
        $b.prop('disabled', true).text(T.verifying);
        $.post(C.ajax, {action:'pro_verify_otp', phone:phone, otp:otp, nonce:C.nonce}, function(res){
            if (res && res.success) {
                say($('#pro_verify_status'), T.done, '#27ae60');
                $('#pro_verified').val('yes');
                $('#pro_verify, #pro_send').hide();
                $('#pro_otp').prop('disabled', true);
                $('#pro_phone').prop('readonly', true);
            } else {
                say($('#pro_verify_status'), '❌ ' + ((res && res.data) || T.error), '#e74c3c');
                $b.prop('disabled', false).text(T.verify);
            }
        }).fail(function(xhr){
            say($('#pro_verify_status'), '❌ ' + (xhr.status === 403 ? T.refresh : T.network), '#e74c3c');
            $b.prop('disabled', false).text(T.verify);
        });
    });

    $('form.register').on('submit', function(e){
        if ($('#pro_verified').val() !== 'yes') {
            e.preventDefault();
            alert(T.needVerify);
            $('#pro_verify_box').show();
        }
    });
});
JS;

        wp_enqueue_script('jquery');
        wp_add_inline_script('jquery', 'window.MDOTP=' . wp_json_encode($cfg) . ';' . $js);
    }

    public function add_footer_credit() {
        if (is_admin() || !function_exists('is_account_page') || !is_account_page() || is_user_logged_in()) return;
        $s = $this->get_settings();
        if (empty($s['enabled']) || empty($s['show_credit'])) return;
        ?>
        <div id="massdata-credit" style="text-align:center;padding:10px;background:#f9f9f9;border-top:1px solid #eee;font-size:12px;color:#666;margin-top:20px;">
            <div style="max-width:600px;margin:0 auto;">
                <p style="margin:5px 0;">This Plugin Developed By <strong>Moursalin Islam</strong> (<a href="mailto:morsalinislam.net@gmail.com" style="color:#0073aa;text-decoration:none;">morsalinislam.net@gmail.com</a>)</p>
                <p style="margin:5px 0;">Thanks From <strong>OnexusDev</strong></p>
                <p style="margin:5px 0;font-family:monospace;">&lt;Code The Future, Live The Dream/&gt;</p>
                <p style="margin:5px 0;">
                    <a href="https://onexusdev.xyz" target="_blank" rel="noopener" style="color:#0073aa;text-decoration:none;">onexusdev.xyz</a> |
                    <a href="mailto:onexusdev@gmail.com" style="color:#0073aa;text-decoration:none;">onexusdev@gmail.com</a> |
                    <a href="https://facebook.com/onexusdev" target="_blank" rel="noopener" style="color:#0073aa;text-decoration:none;">facebook.com/onexusdev</a>
                </p>
            </div>
        </div>
        <?php
    }

    // ================================================================
    //  OTP SEND / VERIFY (server-side enforced)
    // ================================================================

    public function send_otp() {
        check_ajax_referer('pro_nonce', 'nonce');

        if (!$this->is_active()) wp_send_json_error('OTP সেবা বর্তমানে বন্ধ আছে');

        $phone = $this->normalize_phone(isset($_POST['phone']) ? wp_unslash($_POST['phone']) : '');
        if ($phone === '') wp_send_json_error('সঠিক বাংলাদেশি নম্বর দিন');

        if ($this->phone_in_use($phone)) wp_send_json_error('এই নম্বর দিয়ে ইতিমধ্যে অ্যাকাউন্ট আছে');

        $gw = $this->gateway_number($phone);

        // Rate limiting (cost protection + SMS-bombing protection)
        if (get_transient('pro_cd_' . md5($gw))) {
            wp_send_json_error('কিছুক্ষণ পরে আবার OTP চান');
        }
        if (!$this->rate_hit('pro_rl_ip_' . md5($this->client_ip()), self::MAX_PER_IP_HR, HOUR_IN_SECONDS)
            || !$this->rate_hit('pro_rl_ph_' . md5($gw), self::MAX_PER_PHONE_HR, HOUR_IN_SECONDS)) {
            wp_send_json_error('অনেকবার চেষ্টা করা হয়েছে। এক ঘণ্টা পরে আবার চেষ্টা করুন');
        }
        set_transient('pro_cd_' . md5($gw), 1, self::RESEND_COOLDOWN);

        $s       = $this->get_settings();
        $otp     = (string) random_int(100000, 999999);
        $company = $s['company_name'] !== '' ? $s['company_name'] : 'Your Company';
        $minutes = max(1, (int) ceil(self::OTP_TTL / 60));
        $message = "$company\nYour OTP Is: $otp\nValid $minutes Minutes\nThanks From\n$company";

        $result = $this->gateway_send($phone, $message);
        if (!$result['success']) {
            delete_transient('pro_otp_' . $gw);
            if (defined('WP_DEBUG') && WP_DEBUG) error_log('[MassData OTP] send failed: ' . $result['error']);
            wp_send_json_error('SMS পাঠানো যায়নি, পরে চেষ্টা করুন');
        }

        set_transient('pro_otp_' . $gw, [
            'h' => hash_hmac('sha256', $otp, wp_salt('auth')),
            'a' => 0,
            'e' => time() + self::OTP_TTL,
        ], self::OTP_TTL);

        wp_send_json_success('OTP Sent');
    }

    public function verify_otp() {
        check_ajax_referer('pro_nonce', 'nonce');

        $phone = $this->normalize_phone(isset($_POST['phone']) ? wp_unslash($_POST['phone']) : '');
        if ($phone === '') wp_send_json_error('সঠিক বাংলাদেশি নম্বর দিন');

        $gw  = $this->gateway_number($phone);
        $key = 'pro_otp_' . $gw;
        $d   = get_transient($key);

        if (!is_array($d) || $d['e'] <= time()) {
            delete_transient($key);
            wp_send_json_error('OTP মেয়াদ শেষ, নতুন OTP নিন');
        }
        if ($d['a'] >= self::MAX_ATTEMPTS) {
            delete_transient($key);
            wp_send_json_error('অনেকবার ভুল দেওয়া হয়েছে, নতুন OTP নিন');
        }

        $input = preg_replace('/\D+/', '', isset($_POST['otp']) ? wp_unslash($_POST['otp']) : '');

        if (strlen($input) === 6 && hash_equals($d['h'], hash_hmac('sha256', $input, wp_salt('auth')))) {
            delete_transient($key); // one-time use
            set_transient('pro_verified_' . $gw, 'yes', self::VERIFIED_TTL);
            wp_send_json_success('Verified');
        }

        $d['a']++;
        set_transient($key, $d, max(1, $d['e'] - time()));
        wp_send_json_error('ভুল OTP');
    }

    // ================================================================
    //  REGISTRATION VALIDATION & SAVE
    // ================================================================

    public function validate_otp($username, $email, $errors) {
        // Only the My Account registration form carries the OTP field; checkout account creation is not affected.
        if (empty($_POST['register']) || !$this->is_active()) return;

        $phone = $this->normalize_phone(isset($_POST['pro_phone']) ? wp_unslash($_POST['pro_phone']) : '');
        if ($phone === '' || !get_transient('pro_verified_' . $this->gateway_number($phone))) {
            $errors->add('otp_error', 'ফোন যাচাইকরণ প্রয়োজন');
            return;
        }
        if ($this->phone_in_use($phone)) {
            $errors->add('otp_phone_used', 'এই নম্বর দিয়ে ইতিমধ্যে অ্যাকাউন্ট আছে');
        }
    }

    public function save_phone($customer_id) {
        if (empty($_POST['register']) || !$this->is_active()) return;

        $phone = $this->normalize_phone(isset($_POST['pro_phone']) ? wp_unslash($_POST['pro_phone']) : '');
        if ($phone === '') return;

        $key = 'pro_verified_' . $this->gateway_number($phone);
        if (!get_transient($key)) return;

        update_user_meta($customer_id, 'billing_phone', $phone);
        delete_transient($key); // verification is single-use
    }

    // ================================================================
    //  ORDER SMS
    // ================================================================

    /** Customer SMS: only on real status transitions (no duplicate "new order" message). */
    public function order_status_changed_sms($order_id, $old_status, $new_status, $order) {
        $s = $this->get_sms_settings();
        if (empty($s['enabled'])) return;
        if (!in_array($new_status, (array)$s['active_statuses'], true)) return;

        $templates = $this->get_templates();
        if (isset($templates[$new_status . '_enabled']) && empty($templates[$new_status . '_enabled'])) return;
        if (empty($templates[$new_status])) return;

        $this->queue_sms($order_id, 'customer', $new_status);
    }

    public function new_order_sms_classic($order_id, $posted = [], $order = null) {
        $this->maybe_notify_admin($order_id);
    }

    public function new_order_sms_block($order) {
        if ($order instanceof WC_Order) $this->maybe_notify_admin($order->get_id());
    }

    private function maybe_notify_admin($order_id) {
        $s = $this->get_sms_settings();
        if (empty($s['enabled']) || empty($s['notify_admin']) || $this->normalize_phone($s['admin_phone']) === '') return;
        $this->queue_sms($order_id, 'admin', '');
    }

    /** Send in the background (Action Scheduler ships with WooCommerce) so checkout never waits on the SMS API. */
    private function queue_sms($order_id, $target, $status) {
        if (function_exists('as_enqueue_async_action')) {
            as_enqueue_async_action('massdata_send_order_sms', [(int)$order_id, $target, $status], 'massdata-sms');
        } else {
            $this->process_queued_sms($order_id, $target, $status);
        }
    }

    public function process_queued_sms($order_id, $target = 'customer', $status = '') {
        $order = wc_get_order($order_id);
        if (!$order) return;

        $s = $this->get_sms_settings();
        if (empty($s['enabled'])) return;

        if ($target === 'admin') {
            if (empty($s['notify_admin']) || $order->get_meta('_massdata_admin_sms_sent')) return;
            $phone = $this->normalize_phone($s['admin_phone']);
            if ($phone === '') return;
            $template = $s['admin_template'] !== '' ? $s['admin_template'] : $this->default_admin_template;
            $log_status = 'new';
        } else {
            if (!isset($this->wc_statuses[$status])) return;
            $templates = $this->get_templates();
            if (isset($templates[$status . '_enabled']) && empty($templates[$status . '_enabled'])) return;
            $template = $templates[$status] ?? '';
            if ($template === '') return;
            $phone = $this->get_order_phone($order);
            if ($phone === '') return;
            $log_status = $status;
        }

        $message = $this->parse_template($template, $order, $target === 'customer' ? $status : '');
        $result  = $this->gateway_send($phone, $message);

        if ($target === 'admin' && $result['success']) {
            $order->update_meta_data('_massdata_admin_sms_sent', 1);
            $order->save_meta_data();
        }

        $this->log_sms([
            'order_id' => (int)$order_id,
            'phone'    => $phone,
            'status'   => $log_status,
            'target'   => $target,
            'message'  => $message,
            'success'  => $result['success'],
            'error'    => $result['error'],
        ]);
    }

    private function get_order_phone($order) {
        return $this->normalize_phone($order->get_billing_phone());
    }

    private function parse_template($template, $order, $status = '') {
        $name = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
        if ($name === '') $name = 'কাস্টমার';

        $items = [];
        foreach ($order->get_items() as $item) {
            $items[] = wp_strip_all_tags($item->get_name()) . ' x' . $item->get_quantity();
        }

        $billing  = array_filter([$order->get_billing_address_1(),  $order->get_billing_city(),  $order->get_billing_state()]);
        $shipping = array_filter([$order->get_shipping_address_1(), $order->get_shipping_city(), $order->get_shipping_state()]);

        $total = html_entity_decode(wp_strip_all_tags(wc_price($order->get_total(), ['currency' => $order->get_currency()])), ENT_QUOTES, 'UTF-8');
        $total = trim(str_replace("\xC2\xA0", ' ', $total));

        $created = $order->get_date_created();
        $status  = $status !== '' ? $status : $order->get_status();

        $vars = [
            '{customer_name}'    => $name,
            '{order_id}'         => $order->get_order_number(),
            '{order_total}'      => $total,
            '{order_status}'     => wc_get_order_status_name($status),
            '{payment_method}'   => $order->get_payment_method_title(),
            '{shop_name}'        => wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES),
            '{order_date}'       => $created ? $created->date_i18n('d/m/Y') : wp_date('d/m/Y'),
            '{billing_address}'  => implode(', ', $billing),
            '{shipping_address}' => implode(', ', $shipping),
            '{items_list}'       => implode(', ', $items),
            '{customer_note}'    => wp_strip_all_tags((string)$order->get_customer_note()),
        ];

        // strtr() replaces in a single pass, so placeholder-like text inside customer data is never re-expanded.
        $message = strtr($template, $vars);
        return mb_substr($message, 0, (int) apply_filters('massdata_sms_max_length', 500));
    }
}

register_uninstall_hook(__FILE__, ['MassData_OTP_Pro', 'uninstall']);

add_action('plugins_loaded', function () {
    if (!class_exists('WooCommerce')) {
        add_action('admin_notices', function () {
            echo '<div class="notice notice-error"><p><strong>MassData OTP Pro</strong> চালাতে WooCommerce ইনস্টল ও সক্রিয় থাকতে হবে।</p></div>';
        });
        return;
    }
    new MassData_OTP_Pro();
}, 20);

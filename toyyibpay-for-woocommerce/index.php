<?php
/**
 * Plugin Name: toyyibPay for WooCommerce
 * Plugin URI: https://wordpress.org/plugins/toyyibpay-for-woocommerce/#installation
 * Description: Integrate your WooCommerce site with toyyibPay Payment Gateway.
 * Version: 2.0.2
 * Author: toyyibPay
 * Author URI: https://toyyibpay.com
 * Requires at least: 6.0
 * Requires PHP: 7.0
 * Requires Plugins: woocommerce
 * WC requires at least: 7.0
 * WC tested up to: 11.0.1
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: toyyibpay-for-woocommerce
 * Domain Path: /languages
 **/

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

define('TFW_PLUGIN_VER', '2.0.2');
define('TFW_MIN_PHP_VER', '7.0');
define('TFW_MIN_WOOCOMMERCE_VER', '7.0');
define('TFW_PLUGIN_FILE', __FILE__);
define('TFW_PLUGIN_DIR', dirname(TFW_PLUGIN_FILE));
define('TFW_PLUGIN_URL', plugin_dir_url(__FILE__));
define('TFW_BASENAME', plugin_basename(TFW_PLUGIN_FILE));
define('TFW_STATUS_OPTION', 'tfw_account_status');
define('TFW_CALLBACK_HASH_OPTION', 'tfw_callback_hash_mismatch');

/**
 * Declare HPOS compatibility
 */
add_action('before_woocommerce_init', function() {
	if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
	}
});

/**
 * Admin notices storage
 */
global $tfw_admin_notices;
$tfw_admin_notices = array();

/**
 * Add admin notice
 */
function tfw_add_admin_notice($slug, $class, $message) {
	global $tfw_admin_notices;
	$tfw_admin_notices[$slug] = array(
		'class' => $class,
		'message' => $message,
	);
}

/**
 * Display admin notices
 */
add_action('admin_notices', function() {
	global $tfw_admin_notices;
	if (!empty($tfw_admin_notices)) {
		foreach ($tfw_admin_notices as $slug => $notice) {
			printf('<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
				esc_attr($notice['class']),
				wp_kses_post($notice['message'])
			);
		}
	}

	tfw_render_account_notices();
});

/**
 * Show the account warnings on every admin screen.
 *
 * These are deliberately not one-shot and not dismissible: each condition below
 * stops payments working entirely, so the warning has to stay put until the
 * merchant fixes it rather than vanishing after a single page view.
 */
function tfw_render_account_notices() {
	if (!current_user_can('manage_woocommerce')) {
		return;
	}

	$settings = get_option('woocommerce_toyyibpay_settings', array());

	if (!isset($settings['enabled']) || 'yes' !== $settings['enabled']) {
		return;
	}

	$status_data  = get_option(TFW_STATUS_OPTION, array());
	$status       = isset($status_data['status']) ? $status_data['status'] : '';
	$api_message  = isset($status_data['message']) ? $status_data['message'] : '';
	$duitnowqr_on = isset($settings['enable_duitnowqr']) && 'yes' === $settings['enable_duitnowqr'];
	$notices      = array();

	if ('key_missing' === $status) {
		$notices[] = __('The gateway is enabled but no User SecretKey has been saved, so no payment can be created.', 'toyyibpay-for-woocommerce');
	} elseif ('key_invalid' === $status) {
		$message = __('Your User SecretKey was not accepted by toyyibPay. Every checkout will fail until a valid key is saved.', 'toyyibpay-for-woocommerce');

		if ('' !== $api_message) {
			/* translators: %s: Message returned by the toyyibPay API */
			$message .= ' ' . sprintf(__('toyyibPay replied: %s', 'toyyibpay-for-woocommerce'), $api_message);
		}

		$notices[] = $message;
	} elseif ('duitnowqr_inactive' === $status && $duitnowqr_on) {
		$notices[] = __('DuitNow QR is enabled but your toyyibPay account does not have it activated. This fails every checkout, including FPX and card, because the bill itself is rejected. Contact toyyibPay support to register a POS ID for your account, or switch DuitNow QR off.', 'toyyibpay-for-woocommerce');
	}

	// Set when toyyibPay sent a genuine callback whose hash did not match the
	// saved key. Payments still complete through the API check, but the merchant
	// should fix the key. Cleared by the next signed callback or a settings save.
	$hash_mismatch = get_option(TFW_CALLBACK_HASH_OPTION, array());

	if (!empty($hash_mismatch['time'])) {
		$notices[] = sprintf(
			/* translators: 1: Sandbox or Production, 2: Date and time */
			__('A payment callback from toyyibPay on %2$s was not signed with your saved %1$s User SecretKey. The payment was confirmed through the toyyibPay API instead, but check that the key in your settings matches the one in your toyyibPay account.', 'toyyibpay-for-woocommerce'),
			!empty($hash_mismatch['sandbox']) ? __('Sandbox', 'toyyibpay-for-woocommerce') : __('Production', 'toyyibpay-for-woocommerce'),
			wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $hash_mismatch['time'])
		);
	}

	// Evaluated live rather than cached — it depends only on saved settings.
	if ($duitnowqr_on && isset($settings['universal_channel']) && '1' === (string) $settings['universal_channel']) {
		$notices[] = __('DuitNow QR is enabled but your Payment Channel is set to "Credit/Debit Card only", which hides the DuitNow QR option from customers. Choose "FPX only" or "FPX and Credit/Debit Card" to offer DuitNow QR.', 'toyyibpay-for-woocommerce');
	}

	foreach ($notices as $notice) {
		printf(
			'<div class="notice notice-warning"><p><strong>%s</strong> %s <a href="%s">%s</a></p></div>',
			esc_html__('toyyibPay:', 'toyyibpay-for-woocommerce'),
			esc_html($notice),
			esc_url(admin_url('admin.php?page=wc-settings&tab=checkout&section=toyyibpay')),
			esc_html__('Review settings', 'toyyibpay-for-woocommerce')
		);
	}
}

/**
 * Refresh the cached account verdict while the merchant is on the gateway
 * settings screen, so a key that stops working is noticed without a re-save.
 */
add_action('admin_init', 'tfw_maybe_refresh_account_status');

function tfw_maybe_refresh_account_status() {
	if (!class_exists('WC_ToyyibPay_Gateway') || !current_user_can('manage_woocommerce')) {
		return;
	}

	// Saving the settings runs the check itself; don't duplicate the API call.
	if (!empty($_POST)) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only checks whether this is a form submission; no data is read
		return;
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen check
	if (!isset($_GET['page']) || !isset($_GET['section']) || 'wc-settings' !== $_GET['page'] || 'toyyibpay' !== $_GET['section']) {
		return;
	}

	$status_data = get_option(TFW_STATUS_OPTION, array());
	$checked     = isset($status_data['checked']) ? (int) $status_data['checked'] : 0;

	if ((time() - $checked) < HOUR_IN_SECONDS) {
		return;
	}

	$gateway = new WC_ToyyibPay_Gateway();
	$gateway->validate_account_settings();
}

/**
 * Check environment on admin init
 */
add_action('admin_init', 'tfw_check_environment');

/**
 * Initialize plugin
 */
add_action('plugins_loaded', 'toyyibpay_init', 0);

/**
 * Register blocks support
 */
add_action('woocommerce_blocks_loaded', 'tfw_blocks_support');

/**
 * Initialize toyyibPay gateway
 */
function toyyibpay_init() {
	if (!class_exists('WooCommerce')) {
		return false;
	}

	if (is_admin()) {
		require_once TFW_PLUGIN_DIR . '/src/admin/tfw_action_links.php';
		require_once TFW_PLUGIN_DIR . '/src/admin/tfw_settings.php';
	}

	require_once TFW_PLUGIN_DIR . '/src/wc_toyyibpay_gateway.php';
	require_once TFW_PLUGIN_DIR . '/src/wc_requery_bill.php';
}

/**
 * Register WooCommerce Blocks support
 */
function tfw_blocks_support() {
	if (class_exists('Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType')) {
		require_once TFW_PLUGIN_DIR . '/src/wc_toyyibpay_blocks_support.php';

		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			function(Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $payment_method_registry) {
				$payment_method_registry->register(new WC_ToyyibPay_Blocks_Support());
			}
		);
	}
}

/**
 * Check environment requirements
 */
function tfw_check_environment() {
	$environment_warning = tfw_get_environment_warning();

	if ($environment_warning && is_plugin_active(TFW_BASENAME)) {
		deactivate_plugins(TFW_BASENAME);
		tfw_add_admin_notice('bad_environment', 'error', $environment_warning);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Standard WP plugin activation flow
		if (isset($_GET['activate'])) {
			unset($_GET['activate']);
		}
		return false;
	}

	$is_woocommerce_active = class_exists('WooCommerce');

	if (is_admin() && current_user_can('activate_plugins') && !$is_woocommerce_active) {
		tfw_add_admin_notice(
			'prompt_tfw_activate',
			'error',
			sprintf(
				/* translators: %s: WooCommerce URL */
				__('<strong>Activation Error:</strong> You must have the <a href="%s" target="_blank">WooCommerce</a> plugin installed and activated for toyyibPay to activate.', 'toyyibpay-for-woocommerce'),
				'https://woocommerce.com'
			)
		);
		deactivate_plugins(TFW_BASENAME);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Standard WP plugin activation flow
		if (isset($_GET['activate'])) {
			unset($_GET['activate']);
		}
		return false;
	}

	if (defined('WC_VERSION') && version_compare(WC_VERSION, TFW_MIN_WOOCOMMERCE_VER, '<')) {
		tfw_add_admin_notice(
			'prompt_woocommerce_version_update',
			'error',
			sprintf(
				/* translators: 1: WooCommerce URL, 2: Minimum WooCommerce version */
				__('<strong>Activation Error:</strong> You must have the <a href="%1$s" target="_blank">WooCommerce</a> core version %2$s+ for the toyyibPay for WooCommerce add-on to activate.', 'toyyibpay-for-woocommerce'),
				'https://woocommerce.com',
				TFW_MIN_WOOCOMMERCE_VER
			)
		);
		deactivate_plugins(TFW_BASENAME);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Standard WP plugin activation flow
		if (isset($_GET['activate'])) {
			unset($_GET['activate']);
		}
		return false;
	}

	return true;
}

/**
 * Get environment warning message
 */
function tfw_get_environment_warning($during_activation = false) {
	if (version_compare(phpversion(), TFW_MIN_PHP_VER, '<')) {
		if ($during_activation) {
			/* translators: 1: Minimum PHP version, 2: Current PHP version */
			$message = __('The plugin could not be activated. The minimum PHP version required for this plugin is %1$s. You are running %2$s. Please contact your web host to upgrade your server\'s PHP version.', 'toyyibpay-for-woocommerce');
		} else {
			/* translators: 1: Minimum PHP version, 2: Current PHP version */
			$message = __('The plugin has been deactivated. The minimum PHP version required for this plugin is %1$s. You are running %2$s.', 'toyyibpay-for-woocommerce');
		}
		return sprintf($message, TFW_MIN_PHP_VER, phpversion());
	}

	if (!class_exists('WC_Payment_Gateway')) {
		if ($during_activation) {
			return __('The plugin could not be activated. toyyibPay for WooCommerce depends on the latest version of <a href="https://wordpress.org/plugins/woocommerce/">WooCommerce</a> to work.', 'toyyibpay-for-woocommerce');
		}
		return __('The plugin has been deactivated. toyyibPay for WooCommerce depends on the latest version of <a href="https://wordpress.org/plugins/woocommerce/">WooCommerce</a> to work.', 'toyyibpay-for-woocommerce');
	}

	return false;
}

/**
 * Check toyyibPay response on init
 */
add_action('init', 'toyyibpay_check_response', 15);

function toyyibpay_check_response() {
	// If the parent WC_Payment_Gateway class doesn't exist it means WooCommerce is not installed
	if (!class_exists('WC_Payment_Gateway')) {
		return;
	}

	// Only the toyyibPay return URL carries these, so skip constructing the
	// gateway (and loading its settings) on every other request.
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- External payment gateway return URL
	if (!isset($_GET['status_id']) || !isset($_GET['order_id'])) {
		return;
	}

	require_once TFW_PLUGIN_DIR . '/src/wc_toyyibpay_gateway.php';
	require_once TFW_PLUGIN_DIR . '/src/wc_requery_bill.php';

	$toyyibpay = new WC_ToyyibPay_Gateway();
	$toyyibpay->check_toyyibpay_response();
	// Callback is handled exclusively via WC-API endpoint (/wc-api/callback/)
	// to preserve POST data. See woocommerce_api_callback action in gateway class.
}

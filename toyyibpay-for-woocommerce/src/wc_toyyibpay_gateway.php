<?php
/**
 * toyyibPay Payment Gateway Class
 *
 * @package toyyibPay_WooCommerce
 * @since 1.0.0
 */

defined('ABSPATH') || exit;

/**
 * Add toyyibPay gateway to WooCommerce
 */
function ty_add_gateway($methods) {
	$methods[] = 'WC_ToyyibPay_Gateway';
	return $methods;
}
add_filter('woocommerce_payment_gateways', 'ty_add_gateway');

/**
 * WC_ToyyibPay_Gateway Class
 */
class WC_ToyyibPay_Gateway extends WC_Payment_Gateway {

	/**
	 * Gateway ID
	 * @var string
	 */
	public static $gateway_id = 'toyyibpay';

	/**
	 * Attribution code sent to toyyibPay. Deliberately carries no version
	 * number: it is a free-text reporting field, and bumping it per release
	 * fragments toyyibPay's reporting.
	 */
	const ASP_CODE = 'toyyibPay-WooCommerce';

	/**
	 * toyyibPay rejects payment at the bank page below RM1.00, even though
	 * createBill itself accepts any amount above zero.
	 */
	const MIN_AMOUNT_CENTS = 100;

	/**
	 * Settings properties
	 */
	public $display_logo = '';
	public $secretkey_prod = '';
	public $universal_category_prod = '';
	public $universal_channel = '0';
	public $universal_charge = '0';
	public $enable_duitnowqr = 'no';
	public $duitnowqr_charge = '1';
	public $content_email = '';
	public $enablesplit = 'no';
	public $splitmethod = '0';
	public $splitusername = '';
	public $splitpercent = '';
	public $splitfixamount = '';
	public $enabledev = 'no';
	public $secretkey_dev = '';
	public $universal_category_dev = '';
	public $splitusername_dev = '';
	public $checkout = '';
	public $split = '';
	public $develop = '';

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->id                 = self::$gateway_id;
		$this->method_title       = __('toyyibPay', 'toyyibpay-for-woocommerce');
		$this->method_description = __('Enable your customers to make payments securely via toyyibPay.', 'toyyibpay-for-woocommerce');
		$this->title              = __('toyyibPay', 'toyyibpay-for-woocommerce');
		$this->order_button_text  = __('Pay with toyyibPay', 'toyyibpay-for-woocommerce');
		$this->has_fields         = true;
		$this->supports           = array('products');

		// Load settings
		if (is_admin()) {
			$this->init_form_fields();
		}
		$this->init_settings();

		// Set settings to properties
		foreach ($this->settings as $setting_key => $value) {
			if (property_exists($this, $setting_key)) {
				$this->$setting_key = $value;
			}
		}

		// Set checkout icon based on payment channel and logo preference
		$this->set_checkout_icon();

		// Admin hooks
		if (is_admin()) {
			add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
			add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'validate_account_settings'), 20);
		}

		$this->woocommerce_add_action();
	}

	private function woocommerce_add_action()
	{
		add_action('woocommerce_api_callback', array($this, 'check_toyyibpay_callback'));
	}

	/**
	 * toyyibPay settles in MYR only — there is no currency field anywhere in
	 * the createBill API — so hide the gateway on stores using anything else.
	 */
	public function is_available()
	{
		if (!$this->is_valid_for_use()) {
			return false;
		}

		return parent::is_available();
	}

	/**
	 * Check if this gateway is available in the store's currency.
	 * @return bool
	 */
	public function is_valid_for_use()
	{
		return in_array(get_woocommerce_currency(), array('MYR'), true);
	}

	/**
	 * Set checkout icon based on payment channel and logo preference
	 */
	private function set_checkout_icon()
	{
		$assets_url = TFW_PLUGIN_URL . 'src/assets/';

		// FPX only channel (0) uses FPX logos, otherwise use all-payment logos
		if ($this->universal_channel == '0') {
			if ($this->display_logo == 'mini') {
				$this->icon = $assets_url . 'mini-fpx.png';
			} elseif ($this->display_logo == 'horiz') {
				$this->icon = $assets_url . 'hor-fpx.png';
			} else {
				$this->icon = $assets_url . 'ver-fpx.png';
			}
		} else {
			if ($this->display_logo == 'mini') {
				$this->icon = $assets_url . 'mini-all.png';
			} elseif ($this->display_logo == 'horiz') {
				$this->icon = $assets_url . 'hor-all.png';
			} else {
				$this->icon = $assets_url . 'ver-all.png';
			}
		}
	}

	# Build the administration fields for this specific Gateway
	public function init_form_fields()
	{
		$this->form_fields = apply_filters('tfw_form_fields', tfw_get_settings());
	}

	/**
	 * Whether the gateway is pointed at the sandbox.
	 * @return bool
	 */
	public static function is_sandbox()
	{
		$settings = get_option('woocommerce_toyyibpay_settings', array());
		return isset($settings['enabledev']) && 'yes' === $settings['enabledev'];
	}

	/**
	 * Secret key for the active environment.
	 * @return string
	 */
	public static function get_secret_key()
	{
		$settings = get_option('woocommerce_toyyibpay_settings', array());

		if (self::is_sandbox()) {
			return isset($settings['secretkey_dev']) ? $settings['secretkey_dev'] : '';
		}

		return isset($settings['secretkey_prod']) ? $settings['secretkey_prod'] : '';
	}

	/**
	 * API base URL for the active environment.
	 * @return string
	 */
	public static function get_api_base()
	{
		return self::is_sandbox() ? 'https://dev.toyyibpay.com' : 'https://toyyibpay.com';
	}

	/**
	 * Fetch every transaction recorded against a bill.
	 *
	 * Note: billpaymentStatus is deliberately NOT sent. toyyibPay treats it as a
	 * server-side filter, so passing '1' returns only successful transactions and
	 * makes failed/abandoned payments indistinguishable from "no response yet".
	 * userSecretKey is sent so the query is scoped to this merchant's account.
	 *
	 * @param string $bill_code
	 * @param int    $timeout HTTP timeout in seconds.
	 * @return array|WP_Error List of transaction rows, or WP_Error when none exist.
	 */
	public static function api_get_bill_transactions($bill_code, $timeout = 30)
	{
		$request = wp_remote_post(self::get_api_base() . '/index.php/api/getBillTransactions', array(
			'timeout' => (int) $timeout,
			'body'    => array(
				'billCode'      => $bill_code,
				'userSecretKey' => self::get_secret_key(),
			),
		));

		if (is_wp_error($request)) {
			return $request;
		}

		$body = trim(wp_remote_retrieve_body($request));
		$data = json_decode($body, true);

		// When a bill has no transactions the API replies with the literal
		// string "No data found!" rather than JSON, so json_decode returns null.
		if (!is_array($data) || !isset($data[0]['billpaymentStatus'])) {
			return new WP_Error('tfw_no_transactions', $body);
		}

		return $data;
	}

	/**
	 * Reduce a list of transactions to a single payment status.
	 *
	 * A bill can hold several attempts, so a success anywhere wins, then an
	 * explicit failure, and anything else is still in progress.
	 *
	 * @param array $transactions
	 * @return array{status:string,invoice_no:string}
	 */
	public static function resolve_bill_status($transactions)
	{
		$resolved = array('status' => '', 'invoice_no' => '');

		foreach ($transactions as $transaction) {
			$status = isset($transaction['billpaymentStatus']) ? (string) $transaction['billpaymentStatus'] : '';

			if ('1' === $status) {
				return array(
					'status'     => '1',
					'invoice_no' => isset($transaction['billpaymentInvoiceNo']) ? sanitize_text_field($transaction['billpaymentInvoiceNo']) : '',
				);
			}

			if ('' === $resolved['status'] || '3' === $status) {
				$resolved = array(
					'status'     => $status,
					'invoice_no' => isset($transaction['billpaymentInvoiceNo']) ? sanitize_text_field($transaction['billpaymentInvoiceNo']) : '',
				);
			}
		}

		return $resolved;
	}

	/**
	 * Normalise a billing phone to the format toyyibPay accepts.
	 *
	 * The API strips hyphens and whitespace itself, then requires ^\+?[0-9]{5,}$
	 * — so parentheses, dots and extensions have to go before we send it.
	 *
	 * @param string $phone
	 * @return string Empty string when the number cannot be made valid.
	 */
	private static function normalize_phone($phone)
	{
		$phone    = trim((string) $phone);
		$has_plus = (0 === strpos($phone, '+'));
		$digits   = preg_replace('/\D/', '', $phone);

		if ('' === $digits) {
			return '';
		}

		$normalized = ($has_plus ? '+' : '') . $digits;

		return preg_match('/^\+?[0-9]{5,}$/', $normalized) ? $normalized : '';
	}

	/**
	 * Re-check the merchant's toyyibPay account and cache the verdict.
	 *
	 * The result is stored rather than flashed through a transient, because both
	 * failure states it detects break every checkout on the store and must stay
	 * visible until the merchant actually resolves them.
	 *
	 * `checkDuitNowQRStatus` takes the secret key as its only input, so it doubles
	 * as the one read-only way to tell whether that key is accepted at all.
	 */
	public function validate_account_settings()
	{
		$settings = get_option('woocommerce_toyyibpay_settings', array());

		// Saving the settings is the merchant's answer to the hash warning.
		// The check runs on page views too, so clear it only on an actual save.
		if (!empty($_POST)) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the settings nonce before this hook runs
			delete_option(TFW_CALLBACK_HASH_OPTION);
		}

		// Nothing to warn about while the gateway is switched off.
		if (!isset($settings['enabled']) || 'yes' !== $settings['enabled']) {
			delete_option(TFW_STATUS_OPTION);
			return;
		}

		if ('' === self::get_secret_key()) {
			self::store_account_status('key_missing');
			return;
		}

		// The sandbox has no DuitNow QR credentials configured, so this endpoint
		// cannot report anything there — including whether the key is valid.
		if (self::is_sandbox()) {
			self::store_account_status('unknown');
			return;
		}

		$response = wp_remote_post(self::get_api_base() . '/index.php/api/checkDuitNowQRStatus', array(
			'timeout' => 15,
			'body'    => array(
				'userSecretKey' => self::get_secret_key(),
			),
		));

		if (is_wp_error($response)) {
			self::store_account_status('unreachable');
			return;
		}

		$result = json_decode(wp_remote_retrieve_body($response), true);

		if (!is_array($result) || !isset($result['status'])) {
			self::store_account_status('unreachable');
			return;
		}

		// The secret key is the only thing this endpoint is given, so a
		// non-success reply means the key itself was not accepted.
		if ('success' !== $result['status']) {
			self::store_account_status('key_invalid', isset($result['message']) ? $result['message'] : '');
			return;
		}

		// duitnowqr_activated is a real JSON boolean.
		if (isset($result['duitnowqr_activated']) && false === $result['duitnowqr_activated']) {
			self::store_account_status('duitnowqr_inactive');
			return;
		}

		self::store_account_status('ok');
	}

	/**
	 * Cache the account verdict for the admin notices to read.
	 *
	 * @param string $status
	 * @param string $message Message returned by toyyibPay, when there was one.
	 */
	private static function store_account_status($status, $message = '')
	{
		update_option(TFW_STATUS_OPTION, array(
			'status'  => $status,
			'message' => $message,
			'checked' => time(),
		), false);
	}

	# Submit payment
	public function process_payment($order_id)
	{
		$customer_order = wc_get_order($order_id);

		if (!$customer_order) {
			wc_add_notice(__('Error! Order could not be found.', 'toyyibpay-for-woocommerce'), 'error');
			return array('result' => 'failure');
		}

		$order_id     = $customer_order->get_id();
		$order_total  = (float) $customer_order->get_total();
		$amount_cents = (int) round($order_total * 100);

		if ($amount_cents < self::MIN_AMOUNT_CENTS) {
			wc_add_notice(__('Error! The minimum payment amount for toyyibPay is RM1.00.', 'toyyibpay-for-woocommerce'), 'error');
			return array('result' => 'failure');
		}

		$name  = trim($customer_order->get_billing_first_name() . ' ' . $customer_order->get_billing_last_name());
		$email = $customer_order->get_billing_email();
		$phone = self::normalize_phone($customer_order->get_billing_phone());

		if ('' === $name || '' === $email || '' === $phone) {
			wc_add_notice(__('Error! Please complete your details (Name, phone, and e-mail are compulsory).', 'toyyibpay-for-woocommerce'), 'error');
			return array('result' => 'failure');
		}

		$redirect = self::get_api_base() . '/';

		// toyyibPay has no idempotency key: calling createBill twice produces two
		// separate payable bills. Reuse the bill already attached to this order
		// while the amount is unchanged and it has not been paid.
		$existing_bill = $customer_order->get_meta('_tfw_bill_code');

		if ($existing_bill && (string) $customer_order->get_meta('_tfw_bill_amount') === (string) $amount_cents) {
			$transactions = self::api_get_bill_transactions($existing_bill);
			$resolved     = is_wp_error($transactions) ? array('status' => '', 'invoice_no' => '') : self::resolve_bill_status($transactions);

			// The bill was already paid — most likely the callback has not landed
			// yet. Complete the order instead of asking the customer to pay twice.
			if ('1' === $resolved['status']) {
				if (!tfw_is_refno_processed($customer_order, $resolved['invoice_no'], '1')) {
					$customer_order->add_order_note('Payment for this order was already completed at toyyibPay.<br>
					Ref. No: ' . esc_html($resolved['invoice_no']) . '
					<br>Bill Code: ' . esc_html($existing_bill));
					$customer_order->payment_complete($resolved['invoice_no']);
					tfw_mark_refno_processed($customer_order, $resolved['invoice_no'], '1');
				}

				return array(
					'result'   => 'success',
					'redirect' => $customer_order->get_checkout_order_received_url(),
				);
			}

			// Record the retry: without this the merchant sees no trace of the
			// second attempt at all.
			$customer_order->add_order_note('Customer returned to checkout and was sent back to the existing toyyibPay bill rather than a new one.<br>Bill Code : ' . esc_html($existing_bill));
			$customer_order->save();

			// Restart polling — the previous chain may have already finished.
			tfw_schedule_bill_inquiry($existing_bill, $order_id, 0, 5 * MINUTE_IN_SECONDS);

			return array(
				'result'   => 'success',
				'redirect' => $redirect . $existing_bill,
			);
		}

		$settings     = get_option('woocommerce_toyyibpay_settings', array());
		$channel      = isset($settings['universal_channel']) ? (string) $settings['universal_channel'] : '0';
		$charge_mode  = isset($settings['universal_charge']) ? (string) $settings['universal_charge'] : '0';
		$secretkey    = self::get_secret_key();
		$categorycode = self::is_sandbox()
			? (isset($settings['universal_category_dev']) ? $settings['universal_category_dev'] : '')
			: (isset($settings['universal_category_prod']) ? $settings['universal_category_prod'] : '');

		/**
		 * billChargeToCustomer covers FPX and card independently:
		 *   1 (or empty) - merchant absorbs both
		 *   0            - customer pays the FPX fee, merchant still pays the card fee
		 *   2            - customer pays both
		 * Sending 0 on a store that accepts cards silently leaves the card fee
		 * with the merchant, so escalate to 2 whenever cards are enabled.
		 */
		if ('1' === $charge_mode) {
			$bill_charge_to_customer = ('0' === $channel) ? '0' : '2';
		} else {
			$bill_charge_to_customer = '1';
		}

		$post_body = array(
			'userSecretKey'            => $secretkey,
			'categoryCode'             => $categorycode,
			'billName'                 => $this->truncate('Order No ' . $order_id, 30),
			'billDescription'          => $this->truncate('Payment for Order No ' . $order_id, 100),
			'billPriceSetting'         => 1,
			'billPayorInfo'            => 1,
			'billAmount'               => $amount_cents,
			'billReturnUrl'            => add_query_arg('key', $customer_order->get_order_key(), wc_get_endpoint_url('order-received', '', wc_get_checkout_url())),
			'billCallbackUrl'          => WC()->api_request_url('callback'),
			'billExternalReferenceNo'  => $order_id,
			'billTo'                   => $name,
			'billEmail'                => $email,
			'billPhone'                => $phone,
			'billPaymentChannel'       => $channel,
			'billDisplayMerchant'      => 1,
			'billContentEmail'         => isset($settings['content_email']) ? $settings['content_email'] : '',
			'billChargeToCustomer'     => $bill_charge_to_customer,
			'billASPCode'              => self::ASP_CODE,
			// Turns every failure into {"status":"failed","message":"..."} instead
			// of the ~20 different bare-string error shapes the default path emits.
			'standardizedResponse'     => 1,
		);

		# DUITNOW QR
		$duitnowqr_enabled = isset($settings['enable_duitnowqr']) && 'yes' === $settings['enable_duitnowqr'];

		if ($duitnowqr_enabled) {
			$post_body['enableDuitNowQR'] = '1';
			// 1 = charge the admin fee to the customer, 0 = bill owner pays.
			$post_body['chargeDuitNowQR'] = (isset($settings['duitnowqr_charge']) && '0' === (string) $settings['duitnowqr_charge']) ? '1' : '0';
		}

		# SPLIT PAYMENT
		$split_args = $this->build_split_args($settings, $order_total);

		if ('' !== $split_args) {
			$post_body['billSplitPayment']     = '1';
			$post_body['billSplitPaymentArgs'] = $split_args;
		}

		$request = wp_remote_post(self::get_api_base() . '/index.php/api/createBill', array(
			// createBill runs several queries plus synchronous log writes; the
			// WordPress 5s default is too aggressive.
			'timeout' => 30,
			'body'    => $post_body,
		));

		// A transport failure is "unknown", not "failed" — the bill has probably
		// been created, so do not silently produce a second one on retry.
		if (is_wp_error($request)) {
			$customer_order->add_order_note(
				'toyyibPay bill creation did not return a response: ' . esc_html($request->get_error_message()) .
				'<br>The bill may still have been created. Check your toyyibPay account before creating another one.'
			);
			wc_add_notice(__('Error! We could not confirm your payment request with toyyibPay. Please check your e-mail for a bill before trying again.', 'toyyibpay-for-woocommerce'), 'error');
			return array('result' => 'failure');
		}

		$response  = trim(wp_remote_retrieve_body($request));
		$arr       = json_decode($response, true);
		$bill_code = (is_array($arr) && isset($arr[0]['BillCode'])) ? sanitize_text_field($arr[0]['BillCode']) : '';

		if ('' === $bill_code) {
			// Branch on the presence of the status key, never on message text.
			$message = '';

			if (is_array($arr) && isset($arr['status'])) {
				$message = isset($arr['message']) ? $arr['message'] : (isset($arr['msg']) ? $arr['msg'] : '');
			}

			if ('' === $message) {
				$message = $response;
			}

			wc_add_notice(esc_html__('Error! Please check the following: ', 'toyyibpay-for-woocommerce') . esc_html($message), 'error');
			return array('result' => 'failure');
		}

		$customer_order->update_meta_data('_tfw_bill_code', $bill_code);
		$customer_order->update_meta_data('_tfw_bill_amount', (string) $amount_cents);
		$customer_order->add_order_note('Customer made a payment attempt via toyyibPay.<br>Bill Code : ' . esc_html($bill_code) . '<br>You can check the payment status of this bill in toyyibPay account.');
		$customer_order->save();

		// DuitNow QR codes expire after exactly 5 minutes; FPX and card sessions
		// run on the bank's own clock, so start polling a little later.
		$requery_delay = $duitnowqr_enabled ? 6 * MINUTE_IN_SECONDS : 5 * MINUTE_IN_SECONDS;

		tfw_schedule_bill_inquiry($bill_code, $order_id, 0, $requery_delay);

		return array(
			'result'   => 'success',
			'redirect' => $redirect . $bill_code,
		);
	}

	/**
	 * Build billSplitPaymentArgs, or an empty string when split is off.
	 *
	 * Amounts must be whole cents: toyyibPay accepts a fractional value such as
	 * "999.9" and then lets MySQL round it into a decimal(15,2) column, which
	 * quietly moves the remainder onto the merchant.
	 *
	 * @param array $settings
	 * @param float $order_total
	 * @return string
	 */
	private function build_split_args($settings, $order_total)
	{
		if (!isset($settings['enablesplit']) || 'yes' !== $settings['enablesplit']) {
			return '';
		}

		$username = self::is_sandbox()
			? (isset($settings['splitusername_dev']) ? $settings['splitusername_dev'] : '')
			: (isset($settings['splitusername']) ? $settings['splitusername'] : '');

		if ('' === $username) {
			return '';
		}

		if (!isset($settings['splitmethod']) || '0' === (string) $settings['splitmethod']) {
			$percent      = isset($settings['splitpercent']) ? (float) $settings['splitpercent'] : 0;
			$split_cents  = (int) round(($percent / 100) * $order_total * 100);
		} else {
			$split_cents = (int) round((float) (isset($settings['splitfixamount']) ? $settings['splitfixamount'] : 0) * 100);
		}

		if ($split_cents < 1) {
			return '';
		}

		return wp_json_encode(array(
			array(
				'id'     => $username,
				'amount' => (string) $split_cents,
			),
		));
	}

	/**
	 * Truncate a value to the API's column width.
	 *
	 * @param string $value
	 * @param int    $length
	 * @return string
	 */
	private function truncate($value, $length)
	{
		return function_exists('mb_substr') ? mb_substr($value, 0, $length) : substr($value, 0, $length);
	}

	/**
	 * Handle toyyibPay return URL response
	 *
	 * Note: Nonce verification is not applicable here as this handles
	 * external payment gateway return redirects from toyyibPay.
	 */
	public function check_toyyibpay_response()
	{
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- External payment gateway return URL
		// Use $_GET only — the return URL is a browser redirect (GET).
		// Using $_REQUEST would also match callback POST data and intercept it.
		//
		// billcode is deliberately NOT required: merchants with user.userWP set
		// receive a return URL without it, and requiring it made this handler a
		// silent no-op for those stores.
		if (!isset($_GET['status_id']) || !isset($_GET['order_id'])) {
			return;
		}

		$order_id_raw = absint(wp_unslash($_GET['order_id']));
		$status_id    = sanitize_text_field(wp_unslash($_GET['status_id']));
		$order_key    = isset($_GET['key']) ? sanitize_text_field(wp_unslash($_GET['key'])) : '';

		$order = wc_get_order($order_id_raw);

		if (!$order || $order->get_id() === 0) {
			return;
		}

		// Validate order key to prevent spoofed return URLs
		if (!$order->key_is_valid($order_key)) {
			wc_add_notice(__('Invalid order key. Please contact the site administrator.', 'toyyibpay-for-woocommerce'), 'error');
			wp_safe_redirect(wc_get_checkout_url());
			exit;
		}

		if ('1' === $status_id) {
			// The return URL is not signed, so status_id alone proves nothing.
			// But the customer is here because the payment went through, and the
			// callback may never arrive — confirm it with the API now so the
			// order is complete before the thank-you page renders. A short
			// timeout keeps the customer from waiting on a slow API.
			if (in_array($order->get_status(), array('cancelled', 'pending'), true)) {
				$bill_code = (string) $order->get_meta('_tfw_bill_code');

				if ('' === $bill_code && isset($_GET['billcode'])) {
					$bill_code = sanitize_text_field(wp_unslash($_GET['billcode']));
				}

				tfw_sync_bill($order, $bill_code, false, 10);
			}

			if (in_array($order->get_status(), array('cancelled', 'pending', 'processing', 'completed', 'on-hold'), true)) {
				wp_safe_redirect($order->get_checkout_order_received_url());
				exit;
			}
		} elseif ('3' === $status_id) {
			if (in_array($order->get_status(), array('cancelled', 'pending', 'processing'), true)) {
				wc_add_notice(__('Payment was declined. Reason: Bank error / insufficient fund', 'toyyibpay-for-woocommerce'), 'error');
				wp_safe_redirect(wc_get_checkout_url());
				exit;
			}
		} elseif ('4' === $status_id) {
			// DuitNow QR passes the stored status straight through: the customer
			// opened the bill but never completed payment.
			if (in_array($order->get_status(), array('cancelled', 'pending'), true)) {
				wc_add_notice(__('Payment was not completed. Please try again.', 'toyyibpay-for-woocommerce'), 'error');
				wp_safe_redirect(wc_get_checkout_url());
				exit;
			}
		} else {
			if (in_array($order->get_status(), array('pending', 'processing'), true)) {
				wc_add_notice(__('Payment was declined. Reason: Payment is pending, please contact site admin to get your payment status', 'toyyibpay-for-woocommerce'), 'error');
				wp_safe_redirect(wc_get_checkout_url());
				exit;
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	# Validate fields, do nothing for the moment
	public function validate_fields()
	{
		return true;
	}

	/**
	 * Handle toyyibPay server-to-server callback
	 *
	 * Nonce verification is not applicable: this is an external server-to-server
	 * callback. Authentication is the MD5 hash, which covers POST values only —
	 * so every value read here comes from $_POST, never $_REQUEST. Reading
	 * $_REQUEST would let a query-string parameter override an authenticated one.
	 */
	public function check_toyyibpay_callback()
	{
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- External payment gateway callback
		if (!isset($_POST['status'], $_POST['billcode'], $_POST['order_id'], $_POST['refno'])) {
			return;
		}

		$status       = sanitize_text_field(wp_unslash($_POST['status']));
		$billcode     = sanitize_text_field(wp_unslash($_POST['billcode']));
		$order_id_raw = sanitize_text_field(wp_unslash($_POST['order_id']));
		$refno        = sanitize_text_field(wp_unslash($_POST['refno']));
		$reason       = isset($_POST['reason']) ? sanitize_text_field(wp_unslash($_POST['reason'])) : '';
		$hash         = isset($_POST['hash']) ? sanitize_text_field(wp_unslash($_POST['hash'])) : '';
		$amount       = isset($_POST['amount']) ? wc_format_decimal(sanitize_text_field(wp_unslash($_POST['amount']))) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$order = wc_get_order(absint($order_id_raw));

		if (!$order || $order->get_payment_method() !== $this->id) {
			return;
		}

		$order_id = $order->get_id();

		$signed = ($hash !== '' && hash_equals(md5(self::get_secret_key() . $status . $order_id_raw . $refno . 'ok'), $hash));

		if (!$signed) {
			// Either no hash (three of the four DuitNow QR delivery paths send
			// none) or one that does not match the secret key. Neither payload
			// can be trusted, but dropping it leaves a paid order pending — and
			// toyyibPay does not retry. Ask the API instead, for a bill that
			// belongs to this order.
			$resolved = tfw_sync_bill($order, $billcode);

			if (is_wp_error($resolved)) {
				// Do not write an order note: an unauthenticated request must not
				// be able to append to the order history.
				wc_get_logger()->warning(
					sprintf('toyyibPay callback for order %d could not be verified (%s): %s', $order_id, $hash === '' ? 'unsigned' : 'hash mismatch', $resolved->get_error_message()),
					array('source' => 'toyyibpay')
				);
				$this->finish_callback();
			}

			// The reference is on the bill, so toyyibPay really sent this — the
			// hash failed because the saved secret key is not the one toyyibPay
			// signs with. Warn the merchant rather than only logging it.
			if ($hash !== '' && in_array($refno, $resolved['invoice_nos'], true)) {
				update_option(TFW_CALLBACK_HASH_OPTION, array(
					'time'    => time(),
					'sandbox' => self::is_sandbox(),
				), false);
			}

			// tfw_sync_bill() has already noted and applied the API's view.
			$this->finish_callback();
		}

		// A correctly signed callback proves the key is right again.
		delete_option(TFW_CALLBACK_HASH_OPTION);

		// The same payment can arrive more than once: the retry queue, the poller
		// and the reconciler are all separate producers.
		if (tfw_is_refno_processed($order, $refno, $status)) {
			$this->finish_callback();
		}

		if ('1' === $status) {
			// amount is the gross the payer paid, inclusive of the transaction
			// charge when that is billed to the customer.
			if ('' !== $amount && (int) round((float) $amount * 100) < (int) round((float) $order->get_total() * 100)) {
				$order->add_order_note(sprintf(
					'toyyibPay reported a successful payment of RM%s, which is less than the order total of RM%s. The order has NOT been completed — please review it manually.<br>Ref. No: %s<br>Bill Code: %s',
					esc_html($amount),
					esc_html($order->get_total()),
					esc_html($refno),
					esc_html($billcode)
				));
				tfw_mark_refno_processed($order, $refno, $status);
				$this->finish_callback();
			}

			if (in_array($order->get_status(), array('cancelled', 'pending'), true)) {
				$order->add_order_note('Payment is successfully made through toyyibPay!<br>
				Ref. No: ' . esc_html($refno) . '
				<br>Bill Code: ' . esc_html($billcode) . '
				<br>Order ID: ' . $order_id);
				$order->payment_complete($refno);
			}
		} elseif ('3' === $status) {
			if (in_array($order->get_status(), array('cancelled', 'pending'), true)) {
				$order->add_order_note('Payment attempt was failed.<br>
				Ref. No: ' . esc_html($refno) . '
				<br>Bill Code: ' . esc_html($billcode) . '
				<br>Order ID: ' . $order_id . '
				<br>Reason: ' . esc_html($reason));
			}
		} elseif ('5' === $status) {
			$order->add_order_note('toyyibPay reported this DuitNow QR payment as refunded.<br>
			Ref. No: ' . esc_html($refno) . '
			<br>Bill Code: ' . esc_html($billcode));
		} else {
			// 2 = pending, 4 = idle/abandoned.
			if (in_array($order->get_status(), array('cancelled', 'pending'), true)) {
				$order->add_order_note('Payment status pending. Please check in your toyyibPay account for the latest status.<br>
				Ref. No: ' . esc_html($refno) . '
				<br>Bill Code: ' . esc_html($billcode) . '
				<br>Order ID: ' . $order_id . '
				<br>Reason: ' . esc_html($reason));
			}
		}

		tfw_mark_refno_processed($order, $refno, $status);
		$this->finish_callback();
	}

	/**
	 * Acknowledge the callback explicitly.
	 *
	 * A non-2xx reply queues a retry that, in practice, never fires — so the
	 * first delivery has to be treated as the only one.
	 */
	private function finish_callback()
	{
		status_header(200);
		exit;
	}
}

<?php
/**
 * One payment gateway per method, all from this class.
 *
 * @package OutlinePay\WooCommerce
 */

namespace OutlinePay\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * A WooCommerce gateway for one OutlinePay method, e.g. outlinepay_card.
 */
class Gateway extends \WC_Payment_Gateway {

	/**
	 * Most characters in the product name sent to the provider.
	 */
	const PRODUCT_NAME_MAX = 40;

	/**
	 * Most bytes in a checkout redirect URL.
	 */
	const MAX_REDIRECT_URL = 2048;

	/**
	 * Test seam for the API client.
	 *
	 * @var callable|null
	 */
	private static $client_factory = null;

	/**
	 * Method key, e.g. card.
	 *
	 * @var string
	 */
	public $outlinepay_method;

	/**
	 * Constructor.
	 *
	 * @param string $method Method key from Settings::METHODS.
	 */
	public function __construct( $method ) {
		$this->outlinepay_method = $method;
		$this->id                = Settings::gateway_id( $method );
		$this->has_fields        = false;
		$this->supports          = self::features( $method );
		$this->icon              = self::icon_url();
		$this->set_admin_title( $method );

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = Settings::method_name( $method );
		$this->description = self::method_description( $method );
		if ( Settings::collapse_payments_tab() && 'card' === $method ) {
			$this->enabled = Settings::is_connected() && Setup::is_done() && Settings::any_method_shown() ? 'yes' : 'no';
		} else {
			$this->enabled = Settings::is_connected() && Settings::shown( $method ) ? 'yes' : 'no';
		}
	}

	/**
	 * The title and description WooCommerce shows on Settings > Payments.
	 * When WooCommerce collapses the tab, the card gateway is the one
	 * OutlinePay row and the other methods have none, so WooCommerce hides
	 * them. Otherwise each method has its own row.
	 *
	 * @param string $method Method key.
	 * @return void
	 */
	private function set_admin_title( $method ) {
		$description = __( 'Get paid through your preferred local payment providers.', 'outlinepay-for-woocommerce' );
		if ( Brand::connected() ) {
			/* translators: %s: payment provider name, such as CookiePay. */
			$description .= ' ' . sprintf( __( 'Connected to %s.', 'outlinepay-for-woocommerce' ), Brand::user_name() );
		}
		if ( ! Settings::collapse_payments_tab() ) {
			$this->method_title = sprintf(
				/* translators: %s: payment method name, such as Credit or debit card. */
				__( 'OutlinePay: %s', 'outlinepay-for-woocommerce' ),
				Settings::method_name( $method )
			);
			$this->method_description = $description;
			return;
		}
		if ( 'card' !== $method ) {
			$this->method_title       = '';
			$this->method_description = '';
			return;
		}
		if ( Settings::is_connected() ) {
			$this->method_title       = __( 'OutlinePay', 'outlinepay-for-woocommerce' );
			$this->method_description = $description;
			return;
		}
		$this->method_title       = __( 'OutlinePay (not connected)', 'outlinepay-for-woocommerce' );
		$this->method_description = __( 'Connect the store on the OutlinePay page to take payments.', 'outlinepay-for-woocommerce' );
	}

	/**
	 * The OutlinePay mark, shown next to the row on Settings > Payments.
	 *
	 * @return string URL.
	 */
	public static function icon_url() {
		return plugins_url( 'assets/images/icon.svg', OUTLINEPAY_PLUGIN_FILE );
	}

	/**
	 * The method's own icon URL for checkout, or '' for an unknown method.
	 *
	 * @param string $method Method key.
	 * @return string URL.
	 */
	public static function method_icon_url( $method ) {
		if ( ! is_string( $method ) || ! in_array( $method, Settings::METHODS, true ) ) {
			return '';
		}
		return plugins_url( 'assets/images/methods/' . $method . '.svg', OUTLINEPAY_PLUGIN_FILE );
	}

	/**
	 * Calm one-line reassurance shown under the selected method at checkout.
	 *
	 * @param string $method Method key.
	 * @return string
	 */
	public static function method_description( $method ) {
		if ( 'virtual_account' === $method ) {
			return __( 'You will get a deposit account number after you place your order.', 'outlinepay-for-woocommerce' );
		}
		return __( 'A secure payment window opens after you place your order.', 'outlinepay-for-woocommerce' );
	}

	/**
	 * The method icon at checkout and on the order-pay page. The OutlinePay
	 * mark in $this->icon stays for the Settings > Payments row only.
	 *
	 * @return string
	 */
	public function get_icon() {
		if ( function_exists( 'is_admin' ) && is_admin() && ( ! function_exists( 'wp_doing_ajax' ) || ! wp_doing_ajax() ) ) {
			return '';
		}
		$url = self::method_icon_url( $this->outlinepay_method );
		if ( '' === $url ) {
			return '';
		}
		return '<img src="' . esc_url( $url ) . '" alt="" class="outlinepay-method-icon" width="24" height="24" aria-hidden="true" />';
	}

	/**
	 * Features for a method. Refunds only when the provider turned them on for
	 * this store and can refund the method through its API. Otherwise
	 * WooCommerce offers a manual refund only.
	 *
	 * @param string $method Method key.
	 * @return string[]
	 */
	public static function features( $method ) {
		return Settings::refundable( $method ) ? array( 'products', 'refunds' ) : array( 'products' );
	}

	/**
	 * Refund button in the order screen. WooCommerce has saved its refund row
	 * and deletes it when this answers an error.
	 *
	 * @param int        $order_id Order id.
	 * @param float|null $amount   Amount.
	 * @param string     $reason   Reason. Stays in WooCommerce, never sent.
	 * @return bool|\WP_Error
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		unset( $reason );
		return Refunds::process( $order_id, $amount );
	}

	/**
	 * Whether the order screen offers "Refund via OutlinePay": the same rule
	 * Refunds::process applies, so the button never leads to a refusal. The
	 * order is paid, through an OutlinePay payment, and not settled outside
	 * the store (a hold for mismatch, review or foreign card, or a double
	 * payment, is refunded in the provider's dashboard). A pending order the
	 * shopper never paid gets WooCommerce's manual refund only.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	public function can_refund_order( $order ) {
		if ( ! $order || ! Settings::is_connected() || ! $this->supports( 'refunds' ) || ! $order->get_date_paid() ) {
			return false;
		}
		return Api_Client::valid_payment_id( $order->get_meta( Order_Sync::META_PAYMENT_ID ) )
			&& '' === (string) $order->get_meta( Order_Sync::META_SETTLED );
	}

	/**
	 * Whether the store is connected to OutlinePay. WooCommerce's Payments
	 * settings read this method to distinguish connected from disconnected gateways.
	 *
	 * @return bool
	 */
	public function is_account_connected() {
		return Settings::is_connected();
	}

	/**
	 * Whether the store still needs setup before taking payments.
	 *
	 * @return bool
	 */
	public function needs_setup() {
		return ! Settings::is_connected() || ! Setup::is_done();
	}

	/**
	 * Updates a single gateway option. When WooCommerce collapses Settings >
	 * Payments onto the card row, toggling enabled applies to every OutlinePay
	 * method so the single switch turns the plugin on or off as a whole.
	 *
	 * @param string $key   Option key.
	 * @param mixed  $value Option value.
	 * @return bool
	 */
	public function update_option( $key, $value = '' ) {
		if ( Settings::collapse_payments_tab() && 'card' === $this->outlinepay_method && 'enabled' === $key && in_array( $value, array( 'yes', 'no' ), true ) ) {
			$this->settings[ $key ] = $value;
			$this->enabled          = $value;
			return Settings::set_all_shown( 'yes' === $value );
		}
		return parent::update_option( $key, $value );
	}

	/**
	 * Whether the store runs in test mode. WooCommerce's Payments settings
	 * read this method to show its "Test mode" badge on the gateway's row.
	 *
	 * @return bool
	 */
	public function is_test_mode() {
		return Settings::is_test_mode();
	}

	/**
	 * Only the show switch lives here. Everything else is on the OutlinePay page.
	 *
	 * @return void
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'enabled' => array(
				'title'   => __( 'Show at checkout', 'outlinepay-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Show this method at checkout when your provider has it enabled', 'outlinepay-for-woocommerce' ),
				'default' => 'yes',
			),
		);
	}

	/**
	 * Settings screen: a pointer to the OutlinePay page, then the show switch.
	 *
	 * @return void
	 */
	public function admin_options() {
		echo '<h2>' . esc_html( $this->get_method_title() ) . '</h2>';
		echo '<p>' . esc_html( $this->get_method_description() ) . '</p>';
		echo '<p><a class="button" href="' . esc_url( Admin_Page::url() ) . '">' . esc_html__( 'Open the OutlinePay page', 'outlinepay-for-woocommerce' ) . '</a></p>';
		echo '<table class="form-table">';
		$this->generate_settings_html();
		echo '</table>';
	}

	/**
	 * Shown only when connected, setup is done (see Setup), the store sells in
	 * a currency the provider takes, the provider has the method enabled and
	 * the merchant has not hidden it.
	 *
	 * @return bool
	 */
	public function is_available() {
		if ( ! parent::is_available() ) {
			return false;
		}
		if ( ! Settings::is_connected() || ! Setup::is_done() ) {
			return false;
		}
		if ( ! Settings::shown( $this->outlinepay_method ) ) {
			return false;
		}
		if ( ! Settings::provider_takes( get_woocommerce_currency() ) ) {
			return false;
		}
		return Settings::method_enabled_by_server( $this->outlinepay_method );
	}

	/**
	 * One pay click: open a provider window and send the shopper there.
	 *
	 * @param int $order_id Order id.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return $this->refuse( __( 'This order could not be found.', 'outlinepay-for-woocommerce' ) );
		}
		if ( ! Settings::is_connected() || ! Setup::is_done() ) {
			// Disconnected, revoked, a copy of the store (see Site_Identity), or setup not finished.
			return $this->refuse( __( 'This payment method is not available right now. Choose another method.', 'outlinepay-for-woocommerce' ) );
		}
		if ( ! Settings::provider_takes( $order->get_currency() ) ) {
			/* translators: %s: currency codes, such as KRW. */
			return $this->refuse( sprintf( __( 'This payment method takes %s only.', 'outlinepay-for-woocommerce' ), implode( ', ', Settings::provider_currencies() ) ) );
		}
		$amount = Amount::to_krw( $order->get_total() );
		if ( null === $amount ) {
			Order_Sync::note_refused( $order, 'not_whole_won', $this->outlinepay_method );
			return $this->refuse( __( 'The order total must be a whole number of won. Contact the store.', 'outlinepay-for-woocommerce' ) );
		}

		$product_name = self::product_name( Launch_Page::store_name(), (string) $order->get_order_number() );
		$buyer        = self::buyer( $order );
		$fields       = array(
			'order_id'       => $order->get_id(),
			'order_number'   => (string) $order->get_order_number(),
			'amount'         => $amount,
			'currency'       => strtoupper( (string) $order->get_currency() ),
			'payment_method' => $this->outlinepay_method,
			'return_url'     => self::return_url( $order ),
			// Some providers serve their desktop page to a phone unless asked for the phone one.
			'device'         => wp_is_mobile() ? 'mobile' : 'desktop',
		);
		if ( ! empty( $buyer ) ) {
			$fields['buyer'] = $buyer;
		}
		if ( '' !== $product_name ) {
			$fields['product_name'] = $product_name;
		}
		// The payment gateway the merchant chose for the method's contract. None
		// when the server sent no contracts (a server older than 0.7.0).
		$pg = Settings::pg_for_contract( Settings::contract_for_method( $this->outlinepay_method ) );
		if ( null !== $pg ) {
			$fields['pg'] = $pg;
		}

		try {
			$payment = self::client()->create_payment( $fields );
		} catch ( Api_Error $error ) {
			return $this->handle_refusal( $order, $error );
		}

		if ( ! isset( $payment['id'] ) || ! Api_Client::valid_payment_id( $payment['id'] ) ) {
			Logger::error( 'Payment answer missing id or redirect', array( 'order_id' => $order->get_id() ) );
			Order_Sync::note_refused( $order, 'bad_answer', $this->outlinepay_method );
			return $this->refuse( __( 'The payment could not be started. Try again in a moment.', 'outlinepay-for-woocommerce' ) );
		}

		$launch   = null;
		$redirect = '';
		$window   = isset( $payment['window'] ) && is_array( $payment['window'] ) ? $payment['window'] : array();
		if ( isset( $window['type'] ) && 'form' === $window['type'] ) {
			// The provider's window opens with a form: the store's launch page posts it.
			$launch = Launch_Page::from_window( $window, $payment['id'], $product_name, time() );
			if ( null === $launch ) {
				Logger::error(
					'Payment answer has a payment form this store cannot post',
					array(
						'order_id'   => $order->get_id(),
						'payment_id' => $payment['id'],
					)
				);
				Order_Sync::note_refused( $order, 'bad_answer', $this->outlinepay_method );
				return $this->refuse( __( 'The payment could not be started. Try again in a moment.', 'outlinepay-for-woocommerce' ) );
			}
		} else {
			$redirect = isset( $payment['redirect_url'] ) && is_string( $payment['redirect_url'] ) ? $payment['redirect_url'] : '';
			if ( ! self::safe_redirect_url( $redirect ) ) {
				Logger::error( 'Payment answer missing id or redirect', array( 'order_id' => $order->get_id() ) );
				Order_Sync::note_refused( $order, 'bad_answer', $this->outlinepay_method );
				return $this->refuse( __( 'The payment could not be started. Try again in a moment.', 'outlinepay-for-woocommerce' ) );
			}
		}

		$order_id = $order->get_id();
		if ( ! Order_Lock::acquire( $order_id ) ) {
			return $this->refuse( __( 'This order is being updated. Try again in a moment.', 'outlinepay-for-woocommerce' ) );
		}

		try {
			Order_Sync::forget_cached_order( $order_id );
			$fresh = wc_get_order( $order_id );
			$fresh = $fresh instanceof \WC_Order ? $fresh : $order;

			Order_Sync::add_attempt( $fresh, $payment['id'] );
			if ( $fresh->is_paid() || $fresh->has_status( 'on-hold' ) ) {
				$fresh->save();
				if ( $fresh->is_paid() || 'deposit' === $fresh->get_meta( Order_Sync::META_HOLD ) ) {
					return array(
						'result'   => 'success',
						'redirect' => $this->get_return_url( $fresh ),
					);
				}
				return $this->refuse( __( 'This order cannot be paid right now. Contact the store.', 'outlinepay-for-woocommerce' ) );
			}

			if ( null !== $launch ) {
				$fresh->update_meta_data( Order_Sync::META_LAUNCH, $launch );
				$redirect = Launch_Page::url( $fresh, $payment['id'] );
			} else {
				// One launch slot per order: an earlier attempt's form is not posted again.
				Launch_Page::forget( $fresh );
			}

			$fresh->update_meta_data( Order_Sync::META_PAYMENT_ID, $payment['id'] );
			Order_Sync::note_attempt( $fresh, $payment['id'], 'started' );
			$fresh->save();
		} finally {
			Order_Lock::release( $order_id );
		}

		Logger::info(
			'Payment opened',
			array(
				'order_id'   => $order_id,
				'payment_id' => $payment['id'],
				'method'     => $this->outlinepay_method,
			)
		);

		return array(
			'result'   => 'success',
			'redirect' => $redirect,
		);
	}

	/**
	 * True when a checkout redirect URL is safe to send the shopper to:
	 * absolute https:// with a host and no control characters, whitespace,
	 * quotes, backslashes or embedded credentials. Plain http:// is allowed
	 * only when its host matches a configured http:// OutlinePay API base.
	 *
	 * @param mixed       $url      Candidate redirect URL.
	 * @param string|null $api_base Optional API base override for testing.
	 * @return bool
	 */
	public static function safe_redirect_url( $url, $api_base = null ) {
		if ( ! is_string( $url ) || '' === $url || strlen( $url ) > self::MAX_REDIRECT_URL ) {
			return false;
		}
		if ( preg_match( '/[\x00-\x20\x7F"\'<>\\\\`\s]/', $url ) ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}
		$scheme = strtolower( (string) $parts['scheme'] );
		if ( 'https' === $scheme ) {
			return true;
		}
		if ( 'http' !== $scheme ) {
			return false;
		}
		$base = wp_parse_url( null !== $api_base ? $api_base : Api_Client::configured_base() );
		return is_array( $base )
			&& ! empty( $base['scheme'] )
			&& 'http' === strtolower( (string) $base['scheme'] )
			&& ! empty( $base['host'] )
			&& strtolower( (string) $base['host'] ) === strtolower( (string) $parts['host'] );
	}

	/**
	 * Replaces the API client, for tests. Null restores the default.
	 *
	 * @param callable|null $factory Returns an Api_Client.
	 * @return void
	 */
	public static function set_client_factory( $factory ) {
		self::$client_factory = $factory;
	}

	/**
	 * The API client.
	 *
	 * @return Api_Client
	 */
	private static function client() {
		return self::$client_factory ? call_user_func( self::$client_factory ) : new Api_Client();
	}

	/**
	 * What the provider shows the shopper as the item: the store name and the
	 * order number, at most PRODUCT_NAME_MAX characters, no control or format characters.
	 * '' when nothing is left, and then none is sent.
	 *
	 * @param string $store_name   Store name, plain text.
	 * @param string $order_number Order number.
	 * @return string
	 */
	public static function product_name( $store_name, $order_number ) {
		// \p{C} is every control, format, private-use and unassigned character: the
		// server refuses all of them, as Ruby's [[:cntrl:]] does.
		$name = preg_replace( '/[\p{C}\s]+/u', ' ', trim( $store_name . ' #' . $order_number ) );
		if ( ! is_string( $name ) ) {
			// Not valid UTF-8: send none rather than a broken name.
			return '';
		}
		$name = trim( $name );
		$name = function_exists( 'mb_substr' ) ? mb_substr( $name, 0, self::PRODUCT_NAME_MAX, 'UTF-8' ) : substr( $name, 0, self::PRODUCT_NAME_MAX );
		return trim( $name );
	}

	/**
	 * Where the shopper comes back: our wc-api endpoint, carrying the order key.
	 *
	 * @param \WC_Order $order Order.
	 * @return string
	 */
	public static function return_url( $order ) {
		return add_query_arg( array( 'key' => $order->get_order_key() ), WC()->api_request_url( 'outlinepay_return' ) );
	}

	/**
	 * Buyer details for the provider. Passed through, never stored, never logged.
	 *
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	public static function buyer( $order ) {
		$address = implode(
			' ',
			array_filter(
				array(
					$order->get_billing_postcode(),
					$order->get_billing_state(),
					$order->get_billing_city(),
					$order->get_billing_address_1(),
					$order->get_billing_address_2(),
				),
				'strlen'
			)
		);
		$fields  = array(
			'name'    => array( trim( $order->get_billing_last_name() . ' ' . $order->get_billing_first_name() ), 200 ),
			'email'   => array( (string) $order->get_billing_email(), 254 ),
			'phone'   => array( (string) $order->get_billing_phone(), 50 ),
			'address' => array( $address, 500 ),
		);
		$buyer   = array();
		foreach ( $fields as $key => $field ) {
			$value = trim( $field[0] );
			if ( '' !== $value ) {
				$buyer[ $key ] = function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $field[1] ) : substr( $value, 0, $field[1] );
			}
		}
		return $buyer;
	}

	/**
	 * Maps a refused pay click to an order change and a notice.
	 *
	 * @param \WC_Order $order Order.
	 * @param Api_Error $error Refusal.
	 * @return array
	 */
	private function handle_refusal( $order, Api_Error $error ) {
		$code = $error->get_error_code();
		Logger::warning(
			'Payment refused',
			array(
				'order_id'    => $order->get_id(),
				'code'        => $code,
				'http_status' => $error->get_http_status(),
				'method'      => $this->outlinepay_method,
			)
		);

		if ( 'invalid_request' === $code && $error->has_param( 'pg' ) ) {
			// The provider changed the contract's payment gateways since the last refresh.
			$code = 'payment_method_not_enabled';
		}

		switch ( $code ) {
			case 'order_already_paid':
				$payment = $error->get_payment();
				if ( $payment ) {
					Order_Sync::apply( $order, $payment );
				}
				$order = wc_get_order( $order->get_id() );
				if ( $order instanceof \WC_Order && $order->is_paid() ) {
					return array(
						'result'   => 'success',
						'redirect' => $this->get_return_url( $order ),
					);
				}
				// A paid payment this store did not open puts the order on hold instead (see Order_Sync).
				return $this->refuse( __( 'This order cannot be paid right now. Contact the store.', 'outlinepay-for-woocommerce' ) );

			case 'order_needs_review':
				$payment = $error->get_payment();
				if ( $payment ) {
					Order_Sync::apply( $order, $payment );
				}
				return $this->refuse( __( 'A payment for this order is being reviewed. The store will contact you. Do not pay again.', 'outlinepay-for-woocommerce' ) );

			case 'order_in_progress':
				return $this->refuse( __( 'A payment for this order is already being opened. Wait a moment and try again.', 'outlinepay-for-woocommerce' ) );

			case 'payment_method_not_enabled':
				Order_Sync::note_refused( $order, 'method_not_enabled', $this->outlinepay_method );
				Scheduler::queue_methods_refresh();
				return $this->refuse( __( 'This payment method is not available right now. Choose another method.', 'outlinepay-for-woocommerce' ) );

			default:
				Order_Sync::note_refused( $order, self::refusal_reason( $error ), $this->outlinepay_method );
				return $this->refuse( __( 'The payment could not be started. Try again in a moment.', 'outlinepay-for-woocommerce' ) );
		}
	}

	/**
	 * The note reason for a refusal: the site could not reach OutlinePay, the
	 * answer could not be read, the provider returned an error (OutlinePay's
	 * processor_error), or OutlinePay's own error code.
	 *
	 * @param Api_Error $error Error.
	 * @return string
	 */
	private static function refusal_reason( Api_Error $error ) {
		if ( 'network_error' === $error->get_error_code() ) {
			return 'unreachable';
		}
		if ( 'invalid_response' === $error->get_error_code() ) {
			return 'bad_answer';
		}
		if ( 'processor_error' === $error->get_error_code() ) {
			return 'provider_error';
		}
		if ( 'invalid_request' === $error->get_error_code() && $error->has_param( 'pg' ) ) {
			return 'method_not_enabled';
		}
		return sanitize_key( $error->get_error_code() );
	}

	/**
	 * Adds a shopper notice and answers failure.
	 *
	 * @param string $message Notice.
	 * @return array
	 */
	private function refuse( $message ) {
		wc_add_notice( $message, 'error' );
		return array( 'result' => 'failure' );
	}
}

<?php
/**
 * Shows virtual account details, the card approval number and the card
 * receipt link on the thank-you page, the My Account order page and in
 * customer emails, a test payment notice on the thank-you page and in
 * customer emails, and the provider's order number, the approval number, the
 * receipt and test mode lines in the admin order screen.
 *
 * @package OutlinePay\WooCommerce
 */

namespace OutlinePay\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Order display.
 */
final class Order_Display {

	const SCRIPT_COPY = 'outlinepay-shopper-copy';
	const STYLE_FRONT = 'outlinepay-checkout';

	/**
	 * Hooks the display.
	 *
	 * @return void
	 */
	public static function register() {
		foreach ( Settings::gateway_ids() as $gateway_id ) {
			add_action( 'woocommerce_thankyou_' . $gateway_id, array( self::class, 'thankyou' ) );
		}
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue_front_assets' ) );
		add_action( 'woocommerce_view_order', array( self::class, 'view_order' ), 5 );
		add_action( 'woocommerce_email_before_order_table', array( self::class, 'email_test_payment' ), 5, 3 );
		add_action( 'woocommerce_email_before_order_table', array( self::class, 'email' ), 10, 3 );
		add_action( 'woocommerce_email_after_order_table', array( self::class, 'email_approval_number' ), 5, 4 );
		add_action( 'woocommerce_email_after_order_table', array( self::class, 'email_receipt' ), 10, 4 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_admin_assets' ) );
		add_action( 'woocommerce_admin_order_data_after_payment_info', array( self::class, 'admin_test_mode' ), 5 );
		add_action( 'woocommerce_admin_order_data_after_payment_info', array( self::class, 'admin_order_number' ), 10 );
	}

	/**
	 * Enqueues admin styles on WooCommerce order edit screens (HPOS and legacy).
	 *
	 * @return void
	 */
	public static function enqueue_admin_assets() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || empty( $screen->id ) ) {
			return;
		}
		$targets = array( 'shop_order' );
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$targets[] = wc_get_page_screen_id( 'shop-order' );
		}
		if ( in_array( $screen->id, $targets, true ) ) {
			self::enqueue_admin_style();
		}
	}

	/**
	 * Enqueues the plugin's admin stylesheet (idempotent).
	 *
	 * @return void
	 */
	private static function enqueue_admin_style() {
		wp_enqueue_style( Admin_Page::SCRIPT, plugins_url( 'assets/css/admin.css', OUTLINEPAY_PLUGIN_FILE ), array(), OUTLINEPAY_VERSION );
	}

	/**
	 * A receipt URL fit to show, or ''. Only https, or the OutlinePay API's
	 * own host (a development server may run without https).
	 *
	 * @param mixed $url Candidate from the payment.
	 * @return string
	 */
	public static function safe_receipt_url( $url ) {
		if ( ! is_string( $url ) || '' === $url || strlen( $url ) > 2000 || preg_match( '/[\s<>"\'\\\\]/', $url ) ) {
			return '';
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return '';
		}
		$scheme = strtolower( $parts['scheme'] );
		if ( 'https' === $scheme ) {
			return $url;
		}
		$base = wp_parse_url( Api_Client::configured_base() );
		if ( 'http' === $scheme && is_array( $base ) && isset( $base['host'] ) && strtolower( $base['host'] ) === strtolower( $parts['host'] ) ) {
			return $url;
		}
		return '';
	}

	/**
	 * The order's card receipt URL, or ''.
	 *
	 * @param mixed $order Order.
	 * @return string
	 */
	public static function receipt_url( $order ) {
		if ( ! $order instanceof \WC_Order || null === Settings::method_for_gateway( $order->get_payment_method() ) ) {
			return '';
		}
		return self::safe_receipt_url( $order->get_meta( Order_Sync::META_RECEIPT ) );
	}

	/**
	 * A card approval number fit to show, or ''. Letters, digits and hyphens,
	 * 1 to 32 characters. It stays a string, so leading zeros are kept.
	 *
	 * @param mixed $value Candidate from the payment.
	 * @return string
	 */
	public static function safe_approval_number( $value ) {
		if ( ! is_string( $value ) || ! preg_match( '/\A[A-Za-z0-9-]{1,32}\z/', $value ) ) {
			return '';
		}
		return $value;
	}

	/**
	 * The order's card approval number, or ''. Points payments have none.
	 *
	 * @param mixed $order Order.
	 * @return string
	 */
	public static function approval_number( $order ) {
		if ( ! $order instanceof \WC_Order || null === Settings::method_for_gateway( $order->get_payment_method() ) ) {
			return '';
		}
		return self::safe_approval_number( $order->get_meta( Order_Sync::META_APPROVAL ) );
	}

	/**
	 * The receipt link, opening in a new tab, or '' when there is none.
	 *
	 * @param mixed $order Order.
	 * @return string
	 */
	public static function receipt_link( $order ) {
		$url = self::receipt_url( $order );
		if ( '' === $url ) {
			return '';
		}
		return '<a class="outlinepay-receipt-link" href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'View card receipt', 'outlinepay-for-woocommerce' ) . '</a>';
	}

	/**
	 * Receipt line in the admin order view.
	 *
	 * @param \WC_Order $order Order.
	 * @return void
	 */
	public static function admin_receipt( $order ) {
		$link = self::receipt_link( $order );
		if ( '' === $link ) {
			return;
		}
		echo '<p class="form-field form-field-wide outlinepay-receipt">' . $link . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_url and esc_html in receipt_link().
	}

	/**
	 * Enqueues checkout and order-page styles on storefront pages that show
	 * OutlinePay methods or virtual account deposit details.
	 *
	 * @return void
	 */
	public static function enqueue_front_assets() {
		if ( ( function_exists( 'is_checkout' ) && is_checkout() ) || ( function_exists( 'is_account_page' ) && is_account_page() ) ) {
			wp_enqueue_style( self::STYLE_FRONT, plugins_url( 'assets/css/checkout.css', OUTLINEPAY_PLUGIN_FILE ), array(), OUTLINEPAY_VERSION );
		}
	}

	/**
	 * Deposit details, the approval number and the receipt on the My Account
	 * order page.
	 *
	 * @param int $order_id Order id.
	 * @return void
	 */
	public static function view_order( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( self::is_test_payment( $order ) ) {
			echo '<p class="woocommerce-info outlinepay-test-payment">' . esc_html( self::test_payment_notice() ) . '</p>';
		}
		$account = self::account( $order );
		if ( $account ) {
			self::render_deposit( $account, $order );
		}
		self::render_approval_number( $order );
		self::render_receipt( $order );
	}

	/**
	 * The approval number in the processing-order and completed-order emails
	 * to the shopper. It runs before the receipt link.
	 *
	 * @param \WC_Order $order         Order.
	 * @param bool      $sent_to_admin Whether the email goes to the admin.
	 * @param bool      $plain_text    Plain text email.
	 * @param object    $email         The email.
	 * @return void
	 */
	public static function email_approval_number( $order, $sent_to_admin = false, $plain_text = false, $email = null ) {
		if ( $sent_to_admin || ! is_object( $email ) || ! isset( $email->id ) || ! in_array( $email->id, array( 'customer_processing_order', 'customer_completed_order' ), true ) ) {
			return;
		}
		$number = self::approval_number( $order );
		if ( '' === $number ) {
			return;
		}
		if ( $plain_text ) {
			// A blank line first: WooCommerce's totals rows end right above.
			echo "\n" . wp_strip_all_tags( __( 'Approval number:', 'outlinepay-for-woocommerce' ) . ' ' . $number ) . "\n\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain text email, tags stripped.
			return;
		}
		echo '<p class="outlinepay-approval-number">' . esc_html__( 'Approval number:', 'outlinepay-for-woocommerce' ) . ' <strong>' . esc_html( $number ) . '</strong></p>';
	}

	/**
	 * Receipt link in the completed-order email to the shopper.
	 *
	 * @param \WC_Order $order         Order.
	 * @param bool      $sent_to_admin Whether the email goes to the admin.
	 * @param bool      $plain_text    Plain text email.
	 * @param object    $email         The email.
	 * @return void
	 */
	public static function email_receipt( $order, $sent_to_admin = false, $plain_text = false, $email = null ) {
		if ( $sent_to_admin || ! is_object( $email ) || ! isset( $email->id ) || 'customer_completed_order' !== $email->id ) {
			return;
		}
		$url = self::receipt_url( $order );
		if ( '' === $url ) {
			return;
		}
		if ( $plain_text ) {
			echo wp_strip_all_tags( __( 'View card receipt', 'outlinepay-for-woocommerce' ) ) . ': ' . esc_url_raw( $url ) . "\n\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain text email, tags stripped.
			return;
		}
		echo '<p>' . self::receipt_link( $order ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_url and esc_html in receipt_link().
	}

	/**
	 * The approval number paragraph for shopper pages.
	 *
	 * @param mixed $order Order.
	 * @return void
	 */
	private static function render_approval_number( $order ) {
		$number = self::approval_number( $order );
		if ( '' !== $number ) {
			echo '<p class="outlinepay-approval-number">' . esc_html__( 'Approval number:', 'outlinepay-for-woocommerce' ) . ' <strong>' . esc_html( $number ) . '</strong></p>';
		}
	}

	/**
	 * The receipt paragraph for shopper pages.
	 *
	 * @param mixed $order Order.
	 * @return void
	 */
	private static function render_receipt( $order ) {
		$link = self::receipt_link( $order );
		if ( '' !== $link ) {
			echo '<p class="outlinepay-receipt">' . $link . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_url and esc_html in receipt_link().
		}
	}

	/**
	 * The account, when the order waits for a deposit.
	 *
	 * @param \WC_Order $order Order.
	 * @return array|null
	 */
	public static function account( $order ) {
		if ( ! Order_Sync::is_ours( $order ) || ! $order->has_status( 'on-hold' ) || 'deposit' !== $order->get_meta( Order_Sync::META_HOLD ) ) {
			return null;
		}
		$account = $order->get_meta( Order_Sync::META_VA );
		if ( ! is_array( $account ) || empty( $account['account_number'] ) ) {
			return null;
		}
		return $account;
	}

	/**
	 * Formats an ISO 8601 deadline in the site's timezone.
	 *
	 * @param string $deadline ISO 8601.
	 * @return string
	 */
	public static function deadline( $deadline ) {
		$time = strtotime( (string) $deadline );
		if ( false === $time ) {
			return '';
		}
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time );
	}

	/**
	 * True when the order's OutlinePay payment is a test payment.
	 *
	 * @param mixed $order Order.
	 * @return bool
	 */
	public static function is_test_payment( $order ) {
		// The mode is written when OutlinePay completes the order (META_MODE)
		// or issues a virtual account (META_VA['mode']). The gateway check
		// keeps an order that later moved to another method from showing it.
		if ( ! $order instanceof \WC_Order || null === Settings::method_for_gateway( $order->get_payment_method() ) ) {
			return false;
		}
		if ( 'test' === $order->get_meta( Order_Sync::META_MODE ) ) {
			return true;
		}
		if ( 'deposit' === $order->get_meta( Order_Sync::META_HOLD ) ) {
			$va = $order->get_meta( Order_Sync::META_VA );
			return is_array( $va ) && isset( $va['mode'] ) && 'test' === $va['mode'];
		}
		return false;
	}

	/**
	 * The payment id of the order's paid OutlinePay payment, or ''. It is the
	 * order number the payment provider knows the payment by.
	 *
	 * @param mixed $order Order.
	 * @return string
	 */
	public static function paid_payment_id( $order ) {
		// The mode is written only when OutlinePay took the payment, so an
		// order with attempts but no payment has none (see is_test_payment).
		if ( ! $order instanceof \WC_Order
			|| null === Settings::method_for_gateway( $order->get_payment_method() )
			|| ! in_array( $order->get_meta( Order_Sync::META_MODE ), array( 'test', 'live' ), true ) ) {
			return '';
		}
		$payment_id = $order->get_meta( Order_Sync::META_PAYMENT_ID );
		return Api_Client::valid_payment_id( $payment_id ) ? $payment_id : '';
	}

	/**
	 * The provider's order number at the top of the admin order view, with a
	 * Copy button: the provider's admin finds a payment by this number.
	 * WooCommerce's own transaction id stays where WooCommerce shows it. The
	 * card approval number follows when the payment has one.
	 *
	 * @param \WC_Order $order Order.
	 * @return void
	 */
	public static function admin_order_number( $order ) {
		$payment_id = self::paid_payment_id( $order );
		if ( '' === $payment_id ) {
			return;
		}
		self::enqueue_admin_style();
		wp_enqueue_script( Admin_Page::SCRIPT, plugins_url( 'assets/js/admin.js', OUTLINEPAY_PLUGIN_FILE ), array(), OUTLINEPAY_VERSION, true );
		$name = Brand::user_name();
		echo '<div class="outlinepay-order-number">';
		echo '<p class="outlinepay-order-number-row">';
		/* translators: %s: payment provider name, such as CookiePay. */
		echo '<strong>' . esc_html( sprintf( __( '%s order number:', 'outlinepay-for-woocommerce' ), $name ) ) . '</strong> ';
		echo '<code id="outlinepay-order-number" class="outlinepay-code-select">' . esc_html( $payment_id ) . '</code>';
		echo '<button type="button" class="button button-small" data-outlinepay-copy data-target="outlinepay-order-number" data-status="outlinepay-order-number-status" data-copied="' . esc_attr__( 'Copied', 'outlinepay-for-woocommerce' ) . '" data-manual="' . esc_attr__( 'Selected. Press Ctrl+C to copy.', 'outlinepay-for-woocommerce' ) . '">' . esc_html__( 'Copy', 'outlinepay-for-woocommerce' ) . '</button>';
		echo '<span id="outlinepay-order-number-status" class="outlinepay-copy-status" aria-live="polite"></span></p>';
		if ( Brand::connected() ) {
			/* translators: %s: payment provider name, such as CookiePay. */
			echo '<p class="outlinepay-order-number-hint">' . esc_html( sprintf( __( 'To find this payment in the %s admin, search by this order number.', 'outlinepay-for-woocommerce' ), $name ) ) . '</p>';
		}
		$approval = self::approval_number( $order );
		$receipt  = self::receipt_link( $order );
		if ( '' !== $approval && '' !== $receipt ) {
			echo '<p class="outlinepay-approval-number"><span><strong>' . esc_html__( 'Approval number:', 'outlinepay-for-woocommerce' ) . '</strong> <code class="outlinepay-code-select">' . esc_html( $approval ) . '</code></span> ' . $receipt . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_url and esc_html in receipt_link().
		} elseif ( '' !== $approval ) {
			echo '<p class="outlinepay-approval-number"><strong>' . esc_html__( 'Approval number:', 'outlinepay-for-woocommerce' ) . '</strong> <code class="outlinepay-code-select">' . esc_html( $approval ) . '</code></p>';
		} elseif ( '' !== $receipt ) {
			echo '<p class="outlinepay-receipt">' . $receipt . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_url and esc_html in receipt_link().
		}
		echo '</div>';
	}

	/**
	 * "Test payment" banner at the top of the admin order view.
	 *
	 * @param \WC_Order $order Order.
	 * @return void
	 */
	public static function admin_test_mode( $order ) {
		if ( ! self::is_test_payment( $order ) ) {
			return;
		}
		self::enqueue_admin_style();
		echo '<div class="outlinepay-test-payment">';
		echo '<p class="outlinepay-test-payment-text"><strong>' . esc_html__( 'Test payment: Do not ship goods.', 'outlinepay-for-woocommerce' ) . '</strong><br>' . esc_html__( 'OutlinePay took this payment in test mode. It is not a real sale.', 'outlinepay-for-woocommerce' ) . '</p>';
		echo '</div>';
	}

	/**
	 * The shopper's notice for a test payment. It never says no money moved:
	 * a provider's test system may still charge the card.
	 *
	 * @return string
	 */
	public static function test_payment_notice() {
		return __( 'Test payment. This order was paid through the payment provider\'s test system and is not a real sale.', 'outlinepay-for-woocommerce' );
	}

	/**
	 * The test payment notice in customer and admin emails.
	 *
	 * @param \WC_Order $order         Order.
	 * @param bool      $sent_to_admin Whether the email goes to the admin.
	 * @param bool      $plain_text    Plain text email.
	 * @return void
	 */
	public static function email_test_payment( $order, $sent_to_admin = false, $plain_text = false ) {
		if ( ! self::is_test_payment( $order ) ) {
			return;
		}
		if ( $sent_to_admin ) {
			$title = __( 'Test payment: Do not ship goods.', 'outlinepay-for-woocommerce' );
			$body  = __( 'OutlinePay took this payment in test mode. It is not a real sale.', 'outlinepay-for-woocommerce' );
			if ( $plain_text ) {
				echo wp_strip_all_tags( $title . ' ' . $body ) . "\n\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain text email, tags stripped.
				return;
			}
			echo '<p class="outlinepay-test-payment"><strong>' . esc_html( $title ) . '</strong><br>' . esc_html( $body ) . '</p>';
			return;
		}
		if ( $plain_text ) {
			// Plain text, so no HTML escaping: WooCommerce's plain_search does not decode &#039;, so an apostrophe escaped by esc_html would not come out as an apostrophe.
			echo wp_strip_all_tags( self::test_payment_notice() ) . "\n\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain text email, tags stripped.
			return;
		}
		echo '<p class="outlinepay-test-payment"><strong>' . esc_html( self::test_payment_notice() ) . '</strong></p>';
	}

	/**
	 * Thank-you page block.
	 *
	 * @param int $order_id Order id.
	 * @return void
	 */
	public static function thankyou( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( self::is_test_payment( $order ) ) {
			echo '<p class="woocommerce-info outlinepay-test-payment">' . esc_html( self::test_payment_notice() ) . '</p>';
		}
		$account = self::account( $order );
		if ( $account ) {
			self::render_deposit( $account, $order );
		}
		self::render_approval_number( $order );
		self::render_receipt( $order );
	}

	/**
	 * The deposit details card for shopper pages.
	 *
	 * @param array          $account bank, account_number, deadline.
	 * @param \WC_Order|null $order   Order, when available, to show the exact deposit amount.
	 * @return void
	 */
	private static function render_deposit( array $account, $order = null ) {
		wp_enqueue_style( self::STYLE_FRONT, plugins_url( 'assets/css/checkout.css', OUTLINEPAY_PLUGIN_FILE ), array(), OUTLINEPAY_VERSION );
		wp_enqueue_script( self::SCRIPT_COPY, plugins_url( 'assets/js/shopper-copy.js', OUTLINEPAY_PLUGIN_FILE ), array(), OUTLINEPAY_VERSION, true );

		$amount_html = '';
		if ( $order instanceof \WC_Order && function_exists( 'wc_price' ) ) {
			$amount_html = wc_price( $order->get_total(), array( 'currency' => $order->get_currency() ) );
		}

		echo '<section class="outlinepay-virtual-account">';
		echo '<h2 class="outlinepay-va-title">' . esc_html__( 'Deposit details', 'outlinepay-for-woocommerce' ) . '</h2>';
		echo '<p class="outlinepay-va-intro">' . esc_html__( 'Your order ships after the deposit arrives. Deposit the exact order total to this account.', 'outlinepay-for-woocommerce' ) . '</p>';
		echo '<div class="outlinepay-va-account-box">';
		echo '<div class="outlinepay-va-account-label">' . esc_html__( 'Account number', 'outlinepay-for-woocommerce' ) . '</div>';
		echo '<div class="outlinepay-va-account-row">';
		echo '<code id="outlinepay-va-account-number" class="outlinepay-va-account-number">' . esc_html( $account['account_number'] ) . '</code>';
		echo '<button type="button" class="button outlinepay-va-copy-btn" data-outlinepay-copy data-target="outlinepay-va-account-number" data-status="outlinepay-va-copy-status" data-copied="' . esc_attr__( 'Copied', 'outlinepay-for-woocommerce' ) . '" data-manual="' . esc_attr__( 'Selected. Press Ctrl+C to copy.', 'outlinepay-for-woocommerce' ) . '">' . esc_html__( 'Copy account number', 'outlinepay-for-woocommerce' ) . '</button>';
		echo '</div>';
		echo '<span id="outlinepay-va-copy-status" class="outlinepay-va-copy-status" aria-live="polite"></span>';
		echo '</div>';
		echo '<dl class="outlinepay-va-details">';
		echo '<div class="outlinepay-va-row"><dt>' . esc_html__( 'Bank', 'outlinepay-for-woocommerce' ) . '</dt><dd>' . esc_html( $account['bank'] ) . '</dd></div>';
		if ( '' !== $amount_html ) {
			echo '<div class="outlinepay-va-row"><dt>' . esc_html__( 'Amount', 'outlinepay-for-woocommerce' ) . '</dt><dd class="outlinepay-va-amount">' . wp_kses_post( $amount_html ) . '</dd></div>';
		}
		echo '<div class="outlinepay-va-row"><dt>' . esc_html__( 'Deposit by', 'outlinepay-for-woocommerce' ) . '</dt><dd class="outlinepay-va-deadline">' . esc_html( self::deadline( $account['deadline'] ) ) . '</dd></div>';
		echo '</dl>';
		echo '</section>';
	}

	/**
	 * Customer email block.
	 *
	 * @param \WC_Order $order         Order.
	 * @param bool      $sent_to_admin Whether the email goes to the admin.
	 * @param bool      $plain_text    Plain text email.
	 * @return void
	 */
	public static function email( $order, $sent_to_admin = false, $plain_text = false ) {
		if ( $sent_to_admin ) {
			return;
		}
		$account = self::account( $order );
		if ( ! $account ) {
			return;
		}
		$rows = array(
			__( 'Bank', 'outlinepay-for-woocommerce' ) => $account['bank'],
			__( 'Account number', 'outlinepay-for-woocommerce' ) => $account['account_number'],
			__( 'Deposit by', 'outlinepay-for-woocommerce' ) => self::deadline( $account['deadline'] ),
		);
		if ( $plain_text ) {
			echo wp_strip_all_tags( __( 'Deposit details', 'outlinepay-for-woocommerce' ) ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain text email, tags stripped.
			foreach ( $rows as $label => $value ) {
				echo wp_strip_all_tags( $label . ': ' . $value ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain text email, tags stripped.
			}
			echo "\n";
			return;
		}
		echo '<h2>' . esc_html__( 'Deposit details', 'outlinepay-for-woocommerce' ) . '</h2><ul>';
		foreach ( $rows as $label => $value ) {
			echo '<li>' . esc_html( $label ) . ': <strong>' . esc_html( $value ) . '</strong></li>';
		}
		echo '</ul>';
	}
}

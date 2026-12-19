<?php
/**
 * Where the shopper lands after the provider window: ?wc-api=outlinepay_return.
 *
 * Nothing in the URL is believed except as a pointer. The order key proves the
 * shopper owns the order, and the outcome comes from GET /payments/:id.
 *
 * @package OutlinePay\WooCommerce
 */

namespace OutlinePay\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Handles the shopper's return.
 */
final class Return_Handler {

	const ASSET_HANDLE = 'outlinepay-return';

	/**
	 * Hooks the endpoint.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'woocommerce_api_outlinepay_return', array( self::class, 'handle' ) );
		add_action( 'before_woocommerce_pay_form', array( self::class, 'pay_page_notice' ), 10, 1 );
	}

	/**
	 * True when the key in the URL is this order's key.
	 *
	 * @param mixed $order_key Key stored on the order.
	 * @param mixed $given     Key from the URL.
	 * @return bool
	 */
	public static function key_matches( $order_key, $given ) {
		if ( ! is_string( $order_key ) || ! is_string( $given ) || '' === $order_key || '' === $given ) {
			return false;
		}
		return hash_equals( $order_key, $given );
	}

	/**
	 * True when the payment id belongs to an attempt this store opened for the order.
	 *
	 * @param \WC_Order $order      Order.
	 * @param string    $payment_id Payment id.
	 * @return bool
	 */
	public static function payment_belongs_to_order( $order, $payment_id ) {
		if ( ! $order instanceof \WC_Order || ! Api_Client::valid_payment_id( $payment_id ) ) {
			return false;
		}
		if ( in_array( $payment_id, Order_Sync::attempts( $order ), true ) ) {
			return true;
		}
		$stored_id = $order->get_meta( Order_Sync::META_PAYMENT_ID );
		return is_string( $stored_id ) && '' !== $stored_id && hash_equals( $stored_id, $payment_id );
	}

	/**
	 * HTTP headers sent with the standalone return page.
	 *
	 * @return string[]
	 */
	public static function response_headers() {
		return array(
			'Content-Type: text/html; charset=UTF-8',
			'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private',
			'X-Frame-Options: DENY',
			'X-Robots-Tag: noindex, nofollow',
			'Referrer-Policy: no-referrer',
		);
	}

	/**
	 * Reads the return, syncs the order and redirects the shopper.
	 *
	 * @return void
	 */
	public static function handle() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the shopper returns from an external provider; the order key is the proof of ownership.
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		$key    = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		$pid    = isset( $_GET['payment_id'] ) ? sanitize_text_field( wp_unslash( $_GET['payment_id'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( 'GET' !== $method || '' === $key || ! Api_Client::valid_payment_id( $pid ) ) {
			self::reject();
		}

		$order = wc_get_order( wc_get_order_id_by_order_key( $key ) );
		if ( ! $order instanceof \WC_Order || ! self::key_matches( $order->get_order_key(), $key ) || ! Order_Sync::is_ours( $order ) ) {
			self::reject();
		}

		if ( ! self::payment_belongs_to_order( $order, $pid ) ) {
			self::reject();
		}

		$decision = null;
		$outcome  = null;
		if ( Site_Identity::is_copy() ) {
			// A copy of the store does not call OutlinePay. The live store settles the order.
			Logger::warning( 'Shopper return on a copy of the store, not applied', array( 'order_id' => $order->get_id() ) );
			self::finish( $order->get_checkout_order_received_url() );
		}
		try {
			$payment  = ( new Api_Client() )->get_payment( $pid );
			$decision = Order_Sync::apply( $order, $payment );
			$outcome  = Order_Sync::window_outcome( $payment, $decision );
		} catch ( Api_Error $error ) {
			Logger::warning(
				'Return could not read the payment',
				array(
					'order_id'   => $order->get_id(),
					'payment_id' => $pid,
					'code'       => $error->get_error_code(),
				)
			);
		}

		$order = wc_get_order( $order->get_id() );
		if ( Launch_Page::forget( $order, $pid ) ) {
			// The shopper is back: this attempt's payment form is not posted again.
			$order->save();
		}
		self::finish( self::destination( $order, $decision, $outcome ) );
	}

	/**
	 * Sends the shopper on. The return may load inside the payment window the
	 * launch page opened: then the store's tab goes to the destination and the
	 * window closes. Otherwise this tab goes there.
	 *
	 * @param string $url Destination on this site.
	 * @return void
	 */
	private static function finish( $url ) {
		$url    = wp_validate_redirect( $url, home_url( '/' ) );
		$assets = self::render_assets();
		nocache_headers();
		foreach ( self::response_headers() as $header ) {
			header( $header );
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- finish_page() escapes every value it prints.
		echo self::finish_page( $url, $assets['head_html'], $assets['foot_html'] );
		exit;
	}

	/**
	 * Inline stylesheet for the standalone return page.
	 *
	 * @return string
	 */
	public static function inline_css() {
		return ':root{color-scheme:light dark}body{margin:0;padding:48px 16px;font:16px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,"Apple SD Gothic Neo","Malgun Gothic",sans-serif;text-align:center}a{color:inherit}';
	}

	/**
	 * Inline script for the standalone return page. Reads the destination URL
	 * from the anchor element so no PHP value is interpolated into JavaScript.
	 *
	 * @return string
	 */
	public static function inline_js() {
		return '(function () {'
			. 'var link = document.getElementById("outlinepay-return-link");'
			. 'var destination = link ? link.getAttribute("data-destination") : "";'
			. 'if (!destination) { return; }'
			. 'try {'
			. 'var opener = window.opener;'
			. 'if (opener && opener !== window && !opener.closed && opener.location.host === window.location.host) {'
			. 'opener.location.href = destination;'
			. 'window.close();'
			. 'return;'
			. '}'
			. '} catch (e) {}'
			. 'window.location.replace(destination);'
			. '})();';
	}

	/**
	 * Registers src-less style and script handles with inline code via WordPress
	 * so the return page stays self-contained with zero external fetch race.
	 *
	 * @return array array( 'head_html' => string, 'foot_html' => string ).
	 */
	private static function render_assets() {
		wp_register_style( self::ASSET_HANDLE, false, array(), OUTLINEPAY_VERSION );
		wp_add_inline_style( self::ASSET_HANDLE, self::inline_css() );

		wp_register_script( self::ASSET_HANDLE, false, array(), OUTLINEPAY_VERSION, true );
		wp_add_inline_script( self::ASSET_HANDLE, self::inline_js() );

		ob_start();
		wp_styles()->do_items( array( self::ASSET_HANDLE ) );
		$head_html = (string) ob_get_clean();

		ob_start();
		wp_scripts()->do_items( array( self::ASSET_HANDLE ) );
		$foot_html = (string) ob_get_clean();

		return array(
			'head_html' => $head_html,
			'foot_html' => $foot_html,
		);
	}

	/**
	 * The page that sends the shopper on: to the store's tab when it opened this
	 * window (same site only), else in place. A meta refresh and a link cover
	 * browsers without JavaScript.
	 *
	 * @param string $url       Destination.
	 * @param string $head_html Rendered style tags for head.
	 * @param string $foot_html Rendered script tags for body end.
	 * @return string
	 */
	public static function finish_page( $url, $head_html = '', $foot_html = '' ) {
		return '<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<meta http-equiv="refresh" content="2;url=' . esc_url( $url ) . '">
<title>' . esc_html__( 'Payment', 'outlinepay-for-woocommerce' ) . '</title>
' . $head_html . '</head>
<body>
<p><a id="outlinepay-return-link" href="' . esc_url( $url ) . '" data-destination="' . Launch_Page::attr( $url ) . '">' . esc_html__( 'Continue to the store', 'outlinepay-for-woocommerce' ) . '</a></p>
' . $foot_html . '</body>
</html>
';
	}

	/**
	 * Thank-you page for a paid or held order, the pay page otherwise, with a
	 * notice that says what happened in the window when the payment tells.
	 *
	 * A cancel or a refusal is told by the pay page itself, from the order
	 * (see pay_page_notice): a session notice can miss the page, since
	 * WooCommerce saves the session after this request ends, and the window
	 * may already have sent the store's tab on. The other notices stay
	 * session notices.
	 *
	 * @param \WC_Order   $order    Order after the sync.
	 * @param string|null $decision Sync decision, null when the payment could not be read.
	 * @param string|null $outcome  Window outcome (see Order_Sync::window_outcome), null when unknown.
	 * @return string
	 */
	public static function destination( $order, $decision, $outcome = null ) {
		if ( $order->is_paid() || $order->has_status( 'on-hold' ) ) {
			return $order->get_checkout_order_received_url();
		}

		if ( in_array( $outcome, Order_Sync::WINDOW_OUTCOMES, true ) ) {
			// The pay page tells it (see pay_page_notice).
			return $order->get_checkout_payment_url();
		}
		if ( Order_Sync::RETRY === $decision ) {
			self::notice( __( 'Your payment was not completed. Try again or choose another method.', 'outlinepay-for-woocommerce' ) );
		} else {
			self::notice( __( 'We could not confirm your payment yet. If you paid, this order updates in a few minutes. Otherwise, pay again below.', 'outlinepay-for-woocommerce' ) );
		}
		return $order->get_checkout_payment_url();
	}

	/**
	 * The shopper's message for a window outcome.
	 *
	 * @param string $outcome cancelled or failed.
	 * @return string
	 */
	public static function outcome_message( $outcome ) {
		return 'cancelled' === $outcome
			? __( 'You cancelled the payment. Pay again or choose another method.', 'outlinepay-for-woocommerce' )
			: __( 'The payment was refused. Try another card or payment method.', 'outlinepay-for-woocommerce' );
	}

	/**
	 * The message the pay page owes the shopper, or null: the order's latest
	 * attempt ended cancelled or failed in the window (see
	 * Order_Sync::note_window) and the page has not shown it yet. Never for
	 * a paid or held order, or once a newer attempt started.
	 *
	 * @param \WC_Order $order Order.
	 * @return string|null
	 */
	public static function owed_message( $order ) {
		$tell = $order->get_meta( Order_Sync::META_TELL );
		if ( ! is_array( $tell ) || ! isset( $tell['payment_id'], $tell['outcome'] ) || ! in_array( $tell['outcome'], Order_Sync::WINDOW_OUTCOMES, true ) ) {
			return null;
		}
		if ( $order->is_paid() || $order->has_status( 'on-hold' ) ) {
			return null;
		}
		$attempts = Order_Sync::attempts( $order );
		if ( end( $attempts ) !== $tell['payment_id'] ) {
			return null;
		}
		return self::outcome_message( $tell['outcome'] );
	}

	/**
	 * On the pay page (before_woocommerce_pay_form, after WooCommerce checked
	 * the order key and that the order needs payment): shows the message the
	 * order owes the shopper, once. Showing it removes it from the order, so
	 * a reload or a later Pay click does not repeat it. No session needed.
	 *
	 * @param mixed $order Order being paid.
	 * @return void
	 */
	public static function pay_page_notice( $order ) {
		if ( ! $order instanceof \WC_Order || '' === $order->get_meta( Order_Sync::META_TELL ) ) {
			return;
		}
		$message = self::owed_message( $order );
		$order->delete_meta_data( Order_Sync::META_TELL );
		$order->save();
		if ( null !== $message && function_exists( 'wc_print_notice' ) ) {
			wc_print_notice( $message, 'error' );
		}
	}

	/**
	 * Adds a notice when a shopper session exists.
	 *
	 * @param string $message Notice.
	 * @return void
	 */
	private static function notice( $message ) {
		if ( function_exists( 'wc_add_notice' ) && WC()->session ) {
			wc_add_notice( $message, 'error' );
		}
	}

	/**
	 * Refuses a return that does not name a known order and payment.
	 *
	 * @return void
	 */
	private static function reject() {
		wp_die(
			esc_html__( 'This payment link is not valid.', 'outlinepay-for-woocommerce' ),
			esc_html__( 'Payment', 'outlinepay-for-woocommerce' ),
			array( 'response' => 400 )
		);
	}
}

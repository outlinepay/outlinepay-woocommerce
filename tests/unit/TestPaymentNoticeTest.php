<?php
namespace OutlinePay\WooCommerce\Tests;

use OutlinePay\WooCommerce\Order_Display;
use OutlinePay\WooCommerce\Order_Sync;

/**
 * The shopper's test payment notice: on the order received page and in
 * customer emails, only for an order OutlinePay completed in test mode.
 */
class TestPaymentNoticeTest extends RefundTestCase {

	const NOTICE = 'Test payment. This order was paid through the payment provider\'s test system and is not a real sale.';

	/** The notice as esc_html prints it. */
	const NOTICE_HTML = 'Test payment. This order was paid through the payment provider&#039;s test system and is not a real sale.';

	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
	}

	private function thankyou() {
		ob_start();
		Order_Display::thankyou( 42 );
		return ob_get_clean();
	}

	private function email( $sent_to_admin = false, $plain_text = false ) {
		ob_start();
		Order_Display::email_test_payment( $this->order, $sent_to_admin, $plain_text );
		return ob_get_clean();
	}

	public function test_a_test_order_shows_the_notice_on_the_order_received_page() {
		$this->order->meta[ Order_Sync::META_MODE ] = 'test';

		$html = $this->thankyou();

		$this->assertSame( 1, substr_count( $html, self::NOTICE_HTML ) );
		$this->assertStringContainsString( 'class="woocommerce-info outlinepay-test-payment"', $html );
	}

	public function test_a_test_order_shows_the_notice_in_customer_and_admin_emails() {
		$this->order->meta[ Order_Sync::META_MODE ] = 'test';

		$this->assertStringContainsString( '<strong>' . self::NOTICE_HTML . '</strong>', $this->email() );
		$this->assertSame( self::NOTICE . "\n\n", $this->email( false, true ), 'plain text keeps the apostrophe' );

		$admin_html = $this->email( true, false );
		$this->assertStringContainsString( '<strong>Test payment: Do not ship goods.</strong>', $admin_html );
		$this->assertStringContainsString( 'OutlinePay took this payment in test mode. It is not a real sale.', $admin_html );

		$admin_plain = $this->email( true, true );
		$this->assertSame( "Test payment: Do not ship goods. OutlinePay took this payment in test mode. It is not a real sale.\n\n", $admin_plain );
	}

	public function test_a_test_order_shows_the_notice_on_view_order_page() {
		$this->order->meta[ Order_Sync::META_MODE ] = 'test';

		ob_start();
		Order_Display::view_order( 42 );
		$html = ob_get_clean();

		$this->assertSame( 1, substr_count( $html, self::NOTICE_HTML ) );
		$this->assertStringContainsString( 'class="woocommerce-info outlinepay-test-payment"', $html );
	}

	public function test_a_live_order_or_one_never_completed_shows_nothing() {
		$this->order->meta[ Order_Sync::META_MODE ] = 'live';
		$this->assertStringNotContainsString( 'Test payment', $this->thankyou() );
		$this->assertSame( '', $this->email() );

		unset( $this->order->meta[ Order_Sync::META_MODE ] );
		$this->assertStringNotContainsString( 'Test payment', $this->thankyou() );
		$this->assertSame( '', $this->email() );
	}

	public function test_the_store_being_in_test_mode_now_does_not_mark_a_live_order() {
		$this->options['outlinepay_installation']['mode'] = 'test';
		$this->order->meta[ Order_Sync::META_MODE ]       = 'live';

		$this->assertStringNotContainsString( 'Test payment', $this->thankyou() );
		$this->assertSame( '', $this->email() );
	}

	public function test_an_order_moved_to_another_method_shows_nothing() {
		$this->order->meta[ Order_Sync::META_MODE ] = 'test';
		$this->order->payment_method                = 'bacs';

		$this->assertSame( '', $this->email() );
	}

	public function test_a_test_completion_records_the_mode_for_the_notice() {
		$this->order->status                           = 'pending';
		$this->order->date_paid                        = null;
		$this->order->meta[ Order_Sync::META_APPLIED ] = array();

		Order_Sync::apply( $this->order, self::payment( array( 'mode' => 'test' ) ) );

		$this->assertSame( 'test', $this->order->meta[ Order_Sync::META_MODE ] );
		$this->assertStringContainsString( self::NOTICE_HTML, $this->email() );
	}

	public function test_the_notice_never_says_no_money_was_charged() {
		$this->assertStringNotContainsString( 'no money', strtolower( Order_Display::test_payment_notice() ) );
		$this->assertStringNotContainsString( 'not charged', strtolower( Order_Display::test_payment_notice() ) );
	}

	public function test_admin_order_screen_shows_the_amber_test_payment_banner_only_for_test_orders() {
		\Brain\Monkey\Functions\expect( 'wp_enqueue_style' )->once()->with( 'outlinepay-admin', \Mockery::type( 'string' ), array(), OUTLINEPAY_VERSION );
		$this->order->meta[ Order_Sync::META_MODE ] = 'test';
		ob_start();
		Order_Display::admin_test_mode( $this->order );
		$html = ob_get_clean();

		$this->assertStringContainsString( '<div class="outlinepay-test-payment">', $html );
		$this->assertStringNotContainsString( 'style="', $html );
		$this->assertStringContainsString( '<strong>Test payment: Do not ship goods.</strong>', $html );
		$this->assertStringContainsString( 'OutlinePay took this payment in test mode. It is not a real sale.', $html );

		$this->order->meta[ Order_Sync::META_MODE ] = 'live';
		ob_start();
		Order_Display::admin_test_mode( $this->order );
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_admin_enqueue_assets_loads_admin_css_on_hpos_and_legacy_order_screens() {
		\Brain\Monkey\Functions\when( 'wc_get_page_screen_id' )->justReturn( 'woocommerce_page_wc-orders' );
		$enqueued = array();
		\Brain\Monkey\Functions\when( 'wp_enqueue_style' )->alias(
			static function ( $handle, $src, $deps, $ver ) use ( &$enqueued ) {
				$enqueued[] = array( $handle, $src, $deps, $ver );
			}
		);

		$screen_id = 'shop_order';
		\Brain\Monkey\Functions\when( 'get_current_screen' )->alias(
			static function () use ( &$screen_id ) {
				return (object) array( 'id' => $screen_id );
			}
		);

		Order_Display::enqueue_admin_assets();
		$screen_id = 'woocommerce_page_wc-orders';
		Order_Display::enqueue_admin_assets();
		$screen_id = 'dashboard';
		Order_Display::enqueue_admin_assets();

		$this->assertCount( 2, $enqueued );
		$this->assertSame( 'outlinepay-admin', $enqueued[0][0] );
		$this->assertStringEndsWith( '/assets/css/admin.css', $enqueued[0][1] );
		$this->assertSame( OUTLINEPAY_VERSION, $enqueued[0][3] );
		$this->assertSame( 'outlinepay-admin', $enqueued[1][0] );
	}

	public function test_admin_test_mode_hooks_above_order_number_and_receipt_is_not_hooked_separately() {
		$hooks = array();
		\Brain\Monkey\Functions\when( 'add_action' )->alias(
			static function ( $hook, $callback, $priority = 10, $accepted_args = 1 ) use ( &$hooks ) {
				$hooks[] = array( $hook, $callback[1], $priority, $accepted_args );
			}
		);
		Order_Display::register();

		$this->assertContains( array( 'admin_enqueue_scripts', 'enqueue_admin_assets', 10, 1 ), $hooks );
		$this->assertContains( array( 'woocommerce_admin_order_data_after_payment_info', 'admin_test_mode', 5, 1 ), $hooks );
		$this->assertContains( array( 'woocommerce_admin_order_data_after_payment_info', 'admin_order_number', 10, 1 ), $hooks );
		$this->assertNotContains( array( 'woocommerce_admin_order_data_after_order_details', 'admin_receipt', 10, 1 ), $hooks );
		$this->assertNotContains( array( 'woocommerce_admin_order_data_after_order_details', 'admin_test_mode', 10, 1 ), $hooks );
	}
}

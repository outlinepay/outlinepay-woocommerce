<?php
namespace OutlinePay\WooCommerce\Tests;

use Brain\Monkey\Functions;
use OutlinePay\WooCommerce\Order_Display;
use OutlinePay\WooCommerce\Order_Sync;

/**
 * The card approval number: stored on apply, shown escaped on the admin
 * order screen, the shopper's order pages and the shopper's order emails.
 */
class ApprovalNumberTest extends RefundTestCase {

	const NUMBER = '12345678';

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		Functions\when( 'wp_enqueue_script' )->justReturn( null );
		Functions\when( 'plugins_url' )->justReturn( 'https://shop.example/wp-content/plugins/outlinepay/assets/js/admin.js' );
		Functions\when( 'get_user_locale' )->justReturn( 'en_US' );
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
	}

	public function test_a_paid_payment_with_an_approval_number_stores_it() {
		Order_Sync::apply( $this->order, self::payment( array( 'approval_number' => '01234567' ) ) );
		$this->assertSame( '01234567', $this->order->meta[ Order_Sync::META_APPROVAL ] );
	}

	public function test_the_receipt_and_the_approval_number_are_saved_together() {
		$saves = $this->order->saves;
		Order_Sync::apply(
			$this->order,
			self::payment(
				array(
					'receipt_url'     => 'https://x.example/receipt',
					'approval_number' => self::NUMBER,
				)
			)
		);
		$this->assertSame( self::NUMBER, $this->order->meta[ Order_Sync::META_APPROVAL ] );
		$this->assertSame( 'https://x.example/receipt', $this->order->meta[ Order_Sync::META_RECEIPT ] );
		$this->assertSame( $saves + 1, $this->order->saves );
	}

	public function test_an_unchanged_approval_number_does_not_save_again() {
		$this->order->meta[ Order_Sync::META_APPROVAL ] = self::NUMBER;
		$saves = $this->order->saves;
		Order_Sync::apply( $this->order, self::payment( array( 'approval_number' => self::NUMBER ) ) );
		$this->assertSame( $saves, $this->order->saves );
	}

	public function test_the_approval_number_of_a_payment_that_did_not_pay_the_order_is_not_stored() {
		$this->order->meta[ Order_Sync::META_ATTEMPTS ] = array( 'ppay_mine', 'ppay_dup' );
		Order_Sync::apply(
			$this->order,
			self::payment(
				array(
					'id'              => 'ppay_dup',
					'status'          => 'duplicate',
					'approval_number' => self::NUMBER,
				)
			)
		);
		$this->assertArrayNotHasKey( Order_Sync::META_APPROVAL, $this->order->meta );
	}

	public function test_a_later_null_does_not_erase_a_stored_number() {
		$this->order->meta[ Order_Sync::META_APPROVAL ] = self::NUMBER;
		Order_Sync::apply( $this->order, self::payment( array( 'approval_number' => null ) ) );
		$this->assertSame( self::NUMBER, $this->order->meta[ Order_Sync::META_APPROVAL ] );
		Order_Sync::apply( $this->order, self::payment() );
		$this->assertSame( self::NUMBER, $this->order->meta[ Order_Sync::META_APPROVAL ] );
	}

	/**
	 * @dataProvider invalid_numbers
	 */
	public function test_an_invalid_approval_number_is_not_stored( $value ) {
		Order_Sync::apply( $this->order, self::payment( array( 'approval_number' => $value ) ) );
		$this->assertArrayNotHasKey( Order_Sync::META_APPROVAL, $this->order->meta );
	}

	public function invalid_numbers() {
		return array(
			'space'      => array( '1234 5678' ),
			'script'     => array( '<script>' ),
			'33 chars'   => array( str_repeat( '1', 33 ) ),
			'int'        => array( 12345678 ),
			'array'      => array( array( self::NUMBER ) ),
			'empty'      => array( '' ),
			'newline'    => array( "12345678\n" ),
			'non ascii'  => array( '１２３４' ),
		);
	}

	/**
	 * @dataProvider numbers
	 */
	public function test_safe_approval_number( $value, $expected ) {
		$this->assertSame( $expected, Order_Display::safe_approval_number( $value ) );
	}

	public function numbers() {
		return array(
			'eight digits'   => array( self::NUMBER, self::NUMBER ),
			'leading zero'   => array( '01234567', '01234567' ),
			'letters'        => array( 'AB12cd34', 'AB12cd34' ),
			'hyphen'         => array( '1234-5678', '1234-5678' ),
			'one char'       => array( '7', '7' ),
			'32 chars'       => array( str_repeat( '9', 32 ), str_repeat( '9', 32 ) ),
			'33 chars'       => array( str_repeat( '9', 33 ), '' ),
			'empty'          => array( '', '' ),
			'space'          => array( '1234 5678', '' ),
			'script'         => array( '<script>', '' ),
			'quote'          => array( '1234"5678', '' ),
			'trailing line'  => array( "12345678\n", '' ),
			'int'            => array( 12345678, '' ),
			'float'          => array( 1.5, '' ),
			'null'           => array( null, '' ),
			'array'          => array( array( self::NUMBER ), '' ),
		);
	}

	public function test_a_stored_value_that_is_not_safe_is_never_shown() {
		$this->order->meta[ Order_Sync::META_APPROVAL ] = '<b>1</b>';
		$this->assertSame( '', Order_Display::approval_number( $this->order ) );
		$this->assertSame( '', Order_Display::approval_number( null ) );
	}

	private function paid_with( $number ) {
		$this->order->meta[ Order_Sync::META_MODE ] = 'live';
		if ( null !== $number ) {
			$this->order->meta[ Order_Sync::META_APPROVAL ] = $number;
		}
	}

	private function admin_html() {
		ob_start();
		Order_Display::admin_order_number( $this->order );
		return ob_get_clean();
	}

	public function test_the_admin_order_screen_shows_the_number_under_the_order_number() {
		$this->paid_with( self::NUMBER );
		$html = $this->admin_html();
		$this->assertStringContainsString(
			'<p class="outlinepay-approval-number"><strong>Approval number:</strong> <code class="outlinepay-code-select">12345678</code></p></div>',
			$html
		);
		$this->assertLessThan( strpos( $html, 'Approval number:' ), strpos( $html, 'order number:' ) );
		$this->assertSame( 1, substr_count( $html, '<button' ), 'no copy button for the approval number' );
	}

	public function test_the_admin_order_screen_has_no_line_without_a_number() {
		$this->paid_with( null );
		$html = $this->admin_html();
		$this->assertStringContainsString( 'order number:', $html );
		$this->assertStringNotContainsString( 'Approval number', $html );
	}

	public function test_the_admin_order_screen_places_view_card_receipt_beside_the_approval_number() {
		$this->paid_with( self::NUMBER );
		$this->order->meta[ Order_Sync::META_RECEIPT ] = 'https://x.example/receipt';
		$html = $this->admin_html();

		$this->assertStringContainsString( 'Approval number:', $html );
		$this->assertStringContainsString( '12345678', $html );
		$this->assertStringContainsString( 'View card receipt', $html );
		$this->assertMatchesRegularExpression( '/<p class="outlinepay-approval-number"[^>]*>.*12345678.*View card receipt.*<\/p>/', $html );
	}

	public function test_the_admin_order_screen_shows_receipt_when_there_is_no_approval_number() {
		$this->paid_with( null );
		$this->order->meta[ Order_Sync::META_RECEIPT ] = 'https://x.example/receipt';
		$html = $this->admin_html();

		$this->assertStringNotContainsString( 'Approval number:', $html );
		$this->assertStringContainsString( '<p class="outlinepay-receipt"><a class="outlinepay-receipt-link"', $html );
		$this->assertStringContainsString( 'View card receipt', $html );
	}

	public function test_the_admin_block_stays_hidden_without_a_paid_payment_id() {
		$this->order->meta[ Order_Sync::META_APPROVAL ] = self::NUMBER;
		$this->assertSame( '', $this->admin_html(), 'no mode, so no paid payment' );
	}

	public function test_the_thank_you_page_shows_the_number_before_the_receipt() {
		$this->order->meta[ Order_Sync::META_APPROVAL ] = self::NUMBER;
		$this->order->meta[ Order_Sync::META_RECEIPT ]  = 'https://x.example/receipt';
		ob_start();
		Order_Display::thankyou( 42 );
		$html = ob_get_clean();
		$this->assertStringContainsString( '<p class="outlinepay-approval-number">Approval number: <strong>12345678</strong></p>', $html );
		$this->assertLessThan( strpos( $html, 'View card receipt' ), strpos( $html, 'Approval number:' ) );
	}

	public function test_the_my_account_order_page_shows_the_number() {
		$this->order->meta[ Order_Sync::META_APPROVAL ] = '01234567';
		ob_start();
		Order_Display::view_order( 42 );
		$this->assertStringContainsString( '<p class="outlinepay-approval-number">Approval number: <strong>01234567</strong></p>', ob_get_clean() );
	}

	public function test_shopper_pages_show_nothing_without_a_number() {
		ob_start();
		Order_Display::thankyou( 42 );
		Order_Display::view_order( 42 );
		$this->assertStringNotContainsString( 'Approval number', ob_get_clean() );
	}

	public function test_an_order_moved_to_another_gateway_shows_nothing() {
		$this->paid_with( self::NUMBER );
		$this->order->payment_method = 'bacs';
		$processing                  = (object) array( 'id' => 'customer_processing_order' );
		ob_start();
		Order_Display::thankyou( 42 );
		Order_Display::view_order( 42 );
		Order_Display::admin_order_number( $this->order );
		Order_Display::email_approval_number( $this->order, false, false, $processing );
		$this->assertSame( '', ob_get_clean() );
		$this->assertSame( '', Order_Display::approval_number( $this->order ) );
	}

	private function email( $id, $plain_text = false, $sent_to_admin = false ) {
		ob_start();
		Order_Display::email_approval_number( $this->order, $sent_to_admin, $plain_text, (object) array( 'id' => $id ) );
		return ob_get_clean();
	}

	public function test_the_processing_and_completed_emails_carry_the_number() {
		$this->order->meta[ Order_Sync::META_APPROVAL ] = self::NUMBER;
		foreach ( array( 'customer_processing_order', 'customer_completed_order' ) as $id ) {
			$this->assertSame( '<p class="outlinepay-approval-number">Approval number: <strong>12345678</strong></p>', $this->email( $id ), $id );
			$this->assertSame( "\nApproval number: 12345678\n\n", $this->email( $id, true ), $id . ' plain' );
		}
	}

	public function test_admin_and_other_emails_do_not_carry_the_number() {
		$this->order->meta[ Order_Sync::META_APPROVAL ] = self::NUMBER;
		$this->assertSame( '', $this->email( 'customer_processing_order', false, true ) );
		$this->assertSame( '', $this->email( 'customer_completed_order', true, true ) );
		$this->assertSame( '', $this->email( 'new_order' ) );
		$this->assertSame( '', $this->email( 'customer_invoice' ) );
		$this->assertSame( '', $this->email( 'customer_refunded_order' ) );
		ob_start();
		Order_Display::email_approval_number( $this->order, false, false, null );
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_emails_carry_nothing_without_a_number() {
		$this->assertSame( '', $this->email( 'customer_processing_order' ) );
		$this->assertSame( '', $this->email( 'customer_completed_order', true ) );
	}

	public function test_the_email_number_hooks_in_before_the_receipt_link() {
		$hooks = array();
		Functions\when( 'add_action' )->alias(
			static function ( $hook, $callback, $priority = 10, $accepted_args = 1 ) use ( &$hooks ) {
				$hooks[] = array( $hook, $callback[1], $priority, $accepted_args );
			}
		);
		Order_Display::register();
		$this->assertContains( array( 'woocommerce_email_after_order_table', 'email_approval_number', 5, 4 ), $hooks );
		$this->assertContains( array( 'woocommerce_email_after_order_table', 'email_receipt', 10, 4 ), $hooks );
	}

	/** An order that waits for its payment, with attempts this store opened. */
	private function pending_order( array $attempts = array( 'ppay_mine' ) ) {
		$this->order->status                            = 'pending';
		$this->order->date_paid                         = null;
		$this->order->meta[ Order_Sync::META_ATTEMPTS ] = $attempts;
		unset( $this->order->meta[ Order_Sync::META_APPLIED ] );
	}

	public function test_the_processing_email_sent_from_payment_complete_carries_the_number() {
		$this->pending_order();
		$printed                          = null;
		$this->order->on_payment_complete = static function ( $order ) use ( &$printed ) {
			// What WooCommerce's processing email prints, at the moment it is sent.
			ob_start();
			Order_Display::email_approval_number( $order, false, false, (object) array( 'id' => 'customer_processing_order' ) );
			$printed = ob_get_clean();
		};
		$this->assertSame( Order_Sync::COMPLETE, Order_Sync::apply( $this->order, self::payment( array( 'approval_number' => '01234567' ) ) ) );
		$this->assertSame( 1, $this->order->completed_calls );
		$this->assertSame( '<p class="outlinepay-approval-number">Approval number: <strong>01234567</strong></p>', $printed );
	}

	public function test_a_new_payment_without_a_number_clears_the_earlier_number() {
		$this->pending_order( array( 'ppay_first', 'ppay_mine' ) );
		$this->order->meta[ Order_Sync::META_PAYMENT_ID ] = 'ppay_first';
		$this->order->meta[ Order_Sync::META_APPROVAL ]   = self::NUMBER;
		$this->assertSame( Order_Sync::COMPLETE, Order_Sync::apply( $this->order, self::payment() ) );
		$this->assertSame( 'ppay_mine', $this->order->meta[ Order_Sync::META_PAYMENT_ID ] );
		$this->assertArrayNotHasKey( Order_Sync::META_APPROVAL, $this->order->meta );
	}

	public function test_a_new_payment_without_a_number_clears_it_after_a_launch_moved_the_payment_id() {
		// The gateway writes each new attempt's id at launch, so the paying
		// payment's id may already be stored when it completes.
		$this->pending_order( array( 'ppay_first', 'ppay_mine' ) );
		$this->order->meta[ Order_Sync::META_APPROVAL ] = self::NUMBER;
		Order_Sync::apply( $this->order, self::payment( array( 'approval_number' => null ) ) );
		$this->assertArrayNotHasKey( Order_Sync::META_APPROVAL, $this->order->meta );
	}

	public function test_a_new_payment_with_its_own_number_replaces_the_earlier_number() {
		$this->pending_order( array( 'ppay_first', 'ppay_mine' ) );
		$this->order->meta[ Order_Sync::META_PAYMENT_ID ] = 'ppay_first';
		$this->order->meta[ Order_Sync::META_APPROVAL ]   = self::NUMBER;
		Order_Sync::apply( $this->order, self::payment( array( 'approval_number' => '01234567' ) ) );
		$this->assertSame( '01234567', $this->order->meta[ Order_Sync::META_APPROVAL ] );
	}

	public function test_a_number_only_change_saves() {
		$saves = $this->order->saves;
		Order_Sync::apply( $this->order, self::payment( array( 'approval_number' => self::NUMBER ) ) );
		$this->assertSame( $saves + 1, $this->order->saves );
	}

	public function test_a_receipt_only_change_saves() {
		$saves = $this->order->saves;
		Order_Sync::apply( $this->order, self::payment( array( 'receipt_url' => 'https://x.example/receipt' ) ) );
		$this->assertSame( $saves + 1, $this->order->saves );
		$this->assertArrayNotHasKey( Order_Sync::META_APPROVAL, $this->order->meta );
	}

	public function test_another_paid_payment_on_a_paid_order_does_not_store_its_number() {
		$this->order->meta[ Order_Sync::META_ATTEMPTS ] = array( 'ppay_mine', 'ppay_two' );
		$decision = Order_Sync::apply(
			$this->order,
			self::payment(
				array(
					'id'              => 'ppay_two',
					'approval_number' => self::NUMBER,
				)
			)
		);
		$this->assertSame( Order_Sync::COMPLETE, $decision, 'only the payment id gate stops it' );
		$this->assertArrayNotHasKey( Order_Sync::META_APPROVAL, $this->order->meta );
	}

	public function test_a_decision_other_than_complete_does_not_store_the_number() {
		$decision = Order_Sync::apply(
			$this->order,
			self::payment(
				array(
					'status'          => 'failed',
					'approval_number' => self::NUMBER,
				)
			)
		);
		$this->assertSame( Order_Sync::RETRY, $decision, 'reaches after_status, so only the decision gate stops it' );
		$this->assertArrayNotHasKey( Order_Sync::META_APPROVAL, $this->order->meta );
	}

	public function test_a_settled_order_does_not_store_the_number() {
		$this->order->meta[ Order_Sync::META_SETTLED ] = 'double';
		$decision = Order_Sync::apply( $this->order, self::payment( array( 'approval_number' => self::NUMBER ) ) );
		$this->assertSame( Order_Sync::COMPLETE, $decision, 'only the settled gate stops it' );
		$this->assertArrayNotHasKey( Order_Sync::META_APPROVAL, $this->order->meta );
	}

	/**
	 * @dataProvider later_bad_values
	 */
	public function test_a_later_bad_value_does_not_erase_or_replace_a_stored_number( $value ) {
		$this->order->meta[ Order_Sync::META_APPROVAL ] = self::NUMBER;
		$saves = $this->order->saves;
		Order_Sync::apply( $this->order, self::payment( array( 'approval_number' => $value ) ) );
		$this->assertSame( self::NUMBER, $this->order->meta[ Order_Sync::META_APPROVAL ] );
		$this->assertSame( $saves, $this->order->saves );
	}

	public function later_bad_values() {
		return array(
			'empty'     => array( '' ),
			'space'     => array( '0123 4567' ),
			'script'    => array( '<script>' ),
			'too long'  => array( str_repeat( '1', 33 ) ),
		);
	}
}

<?php
namespace OutlinePay\WooCommerce\Tests;

use Brain\Monkey\Functions;
use OutlinePay\WooCommerce\Credentials;
use OutlinePay\WooCommerce\Gateway;
use OutlinePay\WooCommerce\Order_Sync;
use OutlinePay\WooCommerce\Settings;
use OutlinePay\WooCommerce\Site_Identity;

/**
 * The order screen offers "Refund via OutlinePay" only when money was taken.
 */
class RefundButtonTest extends TestCase {

	private $gateway;

	/** @var \WC_Order */
	private $order;

	/** @var array Options in memory. */
	private $options = array();

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_salt' )->justReturn( 'salt' );
		Functions\when( 'home_url' )->justReturn( 'https://shop.example.com/' );
		Credentials::reset_cache();
		$this->options = array(
			Settings::OPTION_INSTALLATION => array(
				'status' => 'connected',
			),
			Credentials::OPTION           => Credentials::seal(
				json_encode(
					array(
						'token'          => 'olp_it_test_token',
						'signing_secret' => 'olp_isec_test',
					)
				),
				Credentials::key()
			),
			Site_Identity::OPTION         => 'https://shop.example.com/',
		);
		$options = &$this->options;
		Functions\when( 'get_option' )->alias(
			static function ( $name, $fallback = false ) use ( &$options ) {
				return array_key_exists( $name, $options ) ? $options[ $name ] : $fallback;
			}
		);

		$this->order            = new \WC_Order( 42 );
		$this->order->status    = 'pending';
		$this->order->date_paid = null;
		$this->order->meta      = array( Order_Sync::META_PAYMENT_ID => 'ppay_abc123' );

		$this->gateway                    = ( new \ReflectionClass( Gateway::class ) )->newInstanceWithoutConstructor();
		$this->gateway->outlinepay_method = 'card';
		$this->gateway->supports          = array( 'products', 'refunds' );
	}

	protected function tearDown(): void {
		Credentials::reset_cache();
		parent::tearDown();
	}

	public function test_a_pending_order_the_shopper_never_paid_gets_no_button() {
		$this->assertFalse( $this->gateway->can_refund_order( $this->order ) );
	}

	public function test_a_paid_order_gets_the_button() {
		$this->order->status    = 'processing';
		$this->order->date_paid = '2026-10-18 07:28:00';
		$this->assertTrue( $this->gateway->can_refund_order( $this->order ) );
	}

	public function test_a_hold_settled_outside_the_store_gets_no_button() {
		$this->order->status = 'on-hold';
		foreach ( array( 'mismatch', 'review', 'foreign' ) as $hold ) {
			$this->order->meta[ Order_Sync::META_HOLD ]    = $hold;
			$this->order->meta[ Order_Sync::META_SETTLED ] = $hold;
			$this->assertFalse( $this->gateway->can_refund_order( $this->order ), $hold );
		}
	}

	public function test_a_paid_order_settled_as_a_double_payment_gets_no_button() {
		$this->order->status                          = 'processing';
		$this->order->date_paid                       = '2026-10-18 07:28:00';
		$this->order->meta[ Order_Sync::META_SETTLED ] = 'double';
		$this->assertFalse( $this->gateway->can_refund_order( $this->order ) );
	}

	public function test_a_virtual_account_waiting_for_its_deposit_gets_no_button() {
		$this->order->status                       = 'on-hold';
		$this->order->meta[ Order_Sync::META_HOLD ] = 'deposit';
		$this->assertFalse( $this->gateway->can_refund_order( $this->order ) );
	}

	public function test_an_order_without_an_outlinepay_payment_gets_no_button() {
		$this->order->status    = 'processing';
		$this->order->date_paid = '2026-10-18 07:28:00';
		$this->order->meta      = array();
		$this->assertFalse( $this->gateway->can_refund_order( $this->order ) );
	}

	public function test_a_method_without_refunds_gets_no_button() {
		$this->order->status      = 'processing';
		$this->order->date_paid   = '2026-10-18 07:28:00';
		$this->gateway->supports  = array( 'products' );
		$this->assertFalse( $this->gateway->can_refund_order( $this->order ) );
	}

	public function test_a_revoked_or_copy_store_gets_no_button() {
		$this->order->status    = 'processing';
		$this->order->date_paid = '2026-10-18 07:28:00';

		$this->options[ Settings::OPTION_INSTALLATION ]['status'] = 'revoked';
		$this->assertFalse( $this->gateway->can_refund_order( $this->order ) );

		$this->options[ Settings::OPTION_INSTALLATION ]['status'] = 'connected';
		$this->options[ Site_Identity::OPTION ]                   = 'https://other.example.com/';
		$this->assertFalse( $this->gateway->can_refund_order( $this->order ) );
	}
}

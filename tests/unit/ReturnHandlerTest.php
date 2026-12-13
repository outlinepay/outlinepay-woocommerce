<?php
namespace OutlinePay\WooCommerce\Tests;

use Brain\Monkey\Functions;
use OutlinePay\WooCommerce\Api_Client;
use OutlinePay\WooCommerce\Credentials;
use OutlinePay\WooCommerce\Order_Lock;
use OutlinePay\WooCommerce\Order_Sync;
use OutlinePay\WooCommerce\Return_Handler;

class ReturnHandlerTest extends TestCase {

	protected function tearDown(): void {
		Order_Lock::set_store( null );
		parent::tearDown();
	}

	public function test_the_matching_key_passes() {
		$this->assertTrue( Return_Handler::key_matches( 'wc_order_abc123', 'wc_order_abc123' ) );
	}

	public function test_another_key_fails() {
		$this->assertFalse( Return_Handler::key_matches( 'wc_order_abc123', 'wc_order_abc124' ) );
		$this->assertFalse( Return_Handler::key_matches( 'wc_order_abc123', 'wc_order_abc12' ) );
		$this->assertFalse( Return_Handler::key_matches( 'wc_order_abc123', 'WC_ORDER_ABC123' ) );
	}

	public function test_empty_or_missing_keys_fail() {
		$this->assertFalse( Return_Handler::key_matches( 'wc_order_abc123', '' ) );
		$this->assertFalse( Return_Handler::key_matches( '', '' ) );
		$this->assertFalse( Return_Handler::key_matches( 'wc_order_abc123', null ) );
		$this->assertFalse( Return_Handler::key_matches( null, 'wc_order_abc123' ) );
		$this->assertFalse( Return_Handler::key_matches( 'wc_order_abc123', array( 'wc_order_abc123' ) ) );
	}

	public function test_only_well_formed_payment_ids_are_followed() {
		$this->assertTrue( Api_Client::valid_payment_id( 'ppay_2bXk9Qw' ) );
		$this->assertFalse( Api_Client::valid_payment_id( 'ppay_' ) );
		$this->assertFalse( Api_Client::valid_payment_id( 'ppay_abc/../installation' ) );
		$this->assertFalse( Api_Client::valid_payment_id( 'pay_abc' ) );
		$this->assertFalse( Api_Client::valid_payment_id( 'ppay_abc?x=1' ) );
		$this->assertFalse( Api_Client::valid_payment_id( 42 ) );
	}

	public function test_payment_belongs_to_order_checks_attempts_and_payment_id_meta() {
		$order                                   = new \WC_Order( 42 );
		$order->meta[ Order_Sync::META_ATTEMPTS ] = array( 'ppay_first', 'ppay_second' );

		$this->assertTrue( Return_Handler::payment_belongs_to_order( $order, 'ppay_first' ) );
		$this->assertTrue( Return_Handler::payment_belongs_to_order( $order, 'ppay_second' ) );
		$this->assertFalse( Return_Handler::payment_belongs_to_order( $order, 'ppay_stranger' ) );

		$legacy                                     = new \WC_Order( 43 );
		$legacy->meta[ Order_Sync::META_PAYMENT_ID ] = 'ppay_legacy';
		$this->assertTrue( Return_Handler::payment_belongs_to_order( $legacy, 'ppay_legacy' ) );
		$this->assertFalse( Return_Handler::payment_belongs_to_order( $legacy, 'ppay_other' ) );
	}

	public function test_handle_rejects_unknown_payment_id_without_calling_api() {
		$order                                   = new \WC_Order( 42 );
		$order->meta[ Order_Sync::META_ATTEMPTS ] = array( 'ppay_mine' );

		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wc_get_order_id_by_order_key' )->justReturn( 42 );
		Functions\when( 'wc_get_order' )->justReturn( $order );
		Functions\expect( 'wp_remote_request' )->never();
		Functions\when( 'wp_die' )->alias(
			static function ( $message, $title, $args ) {
				throw new \RuntimeException( 'wp_die:' . $args['response'] );
			}
		);

		$prev_method = isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : null;
		$prev_get    = $_GET;
		try {
			$_SERVER['REQUEST_METHOD'] = 'GET';
			$_GET                      = array(
				'key'        => 'wc_order_abc123',
				'payment_id' => 'ppay_stranger',
			);
			$this->expectException( \RuntimeException::class );
			$this->expectExceptionMessage( 'wp_die:400' );
			Return_Handler::handle();
		} finally {
			if ( null === $prev_method ) {
				unset( $_SERVER['REQUEST_METHOD'] );
			} else {
				$_SERVER['REQUEST_METHOD'] = $prev_method;
			}
			$_GET = $prev_get;
		}
	}

	public function test_handle_syncs_and_finishes_for_legitimate_attempt() {
		$order                                   = new \WC_Order( 42 );
		$order->meta[ Order_Sync::META_ATTEMPTS ] = array( 'ppay_mine' );
		$locks                                   = new ArrayLockStore();
		Order_Lock::set_store( $locks );

		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wc_get_order_id_by_order_key' )->justReturn( 42 );
		Functions\when( 'wc_get_order' )->justReturn( $order );
		Functions\when( 'wp_cache_supports' )->justReturn( true );
		Functions\when( 'wp_cache_flush_runtime' )->justReturn( true );
		Functions\when( 'home_url' )->justReturn( 'https://shop.example/' );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_salt' )->justReturn( 'test-salt-value-for-return-handler' );
		$options = array(
			'outlinepay_installation' => array(
				'id'       => 'inst_1',
				'status'   => 'active',
				'site_url' => 'https://shop.example',
			),
		);
		Functions\when( 'get_option' )->alias(
			static function ( $name, $fallback = false ) use ( &$options ) {
				return array_key_exists( $name, $options ) ? $options[ $name ] : $fallback;
			}
		);
		Functions\when( 'delete_option' )->alias(
			static function ( $name ) use ( &$options ) {
				unset( $options[ $name ] );
				return true;
			}
		);
		Functions\when( 'add_option' )->alias(
			static function ( $name, $value ) use ( &$options ) {
				$options[ $name ] = $value;
				return true;
			}
		);
		Credentials::save( 'olp_it_test', 'olp_isec_test' );
		$api_calls = 0;
		Functions\when( 'wp_remote_request' )->alias(
			static function () use ( &$api_calls ) {
				++$api_calls;
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => json_encode(
						array(
							'id'             => 'ppay_mine',
							'installation'   => 'inst_1',
							'mode'           => 'live',
							'order_id'       => '42',
							'amount'         => 25000,
							'currency'       => 'KRW',
							'payment_method' => 'card',
							'status'         => 'paid',
							'transaction_id' => 'CP123',
						)
					),
				);
			}
		);
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			static function ( $response ) {
				return $response['response']['code'];
			}
		);
		Functions\when( 'wp_remote_retrieve_body' )->alias(
			static function ( $response ) {
				return $response['body'];
			}
		);
		Functions\when( 'wp_validate_redirect' )->alias(
			static function ( $url ) {
				throw new \RuntimeException( 'finish:' . $url );
			}
		);

		$prev_method = isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : null;
		$prev_get    = $_GET;
		try {
			$_SERVER['REQUEST_METHOD'] = 'GET';
			$_GET                      = array(
				'key'        => 'wc_order_abc123',
				'payment_id' => 'ppay_mine',
			);
			try {
				Return_Handler::handle();
				$this->fail( 'Expected finish() to run' );
			} catch ( \RuntimeException $e ) {
				$this->assertSame( 'finish:https://shop.example/checkout/order-received/42/', $e->getMessage() );
			}
			$this->assertSame( 1, $api_calls );
			$this->assertSame( 'processing', $order->status );
		} finally {
			if ( null === $prev_method ) {
				unset( $_SERVER['REQUEST_METHOD'] );
			} else {
				$_SERVER['REQUEST_METHOD'] = $prev_method;
			}
			$_GET = $prev_get;
			Credentials::clear();
		}
	}

	public function test_return_endpoint_emits_referrer_cache_and_frame_headers_and_meta() {
		$headers = Return_Handler::response_headers();
		$this->assertContains( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private', $headers );
		$this->assertContains( 'X-Frame-Options: DENY', $headers );
		$this->assertContains( 'X-Robots-Tag: noindex, nofollow', $headers );
		$this->assertContains( 'Referrer-Policy: no-referrer', $headers );

		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		$html = Return_Handler::finish_page( 'https://shop.example/checkout/order-received/42/' );
		$this->assertStringContainsString( '<meta name="referrer" content="no-referrer">', $html );
	}
}

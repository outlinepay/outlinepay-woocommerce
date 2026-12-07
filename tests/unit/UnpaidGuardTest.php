<?php
namespace OutlinePay\WooCommerce\Tests;

use Brain\Monkey\Functions;
use OutlinePay\WooCommerce\Credentials;
use OutlinePay\WooCommerce\Order_Lock;
use OutlinePay\WooCommerce\Order_Sync;
use OutlinePay\WooCommerce\Unpaid_Guard;

class UnpaidGuardTest extends TestCase {

	const NOW = 1790000000;

	private function p( $status, $expires_at = null ) {
		return array(
			'id'         => 'ppay_' . $status,
			'status'     => $status,
			'expires_at' => $expires_at,
		);
	}

	public function test_all_attempts_expired_lets_the_order_cancel() {
		$this->assertSame( Unpaid_Guard::CANCEL, Unpaid_Guard::decide( array( $this->p( 'expired' ), $this->p( 'failed' ) ), self::NOW ) );
		$this->assertSame( Unpaid_Guard::CANCEL, Unpaid_Guard::decide( array(), self::NOW ) );
	}

	public function test_a_superseded_attempt_still_payable_keeps_the_order() {
		$future = gmdate( 'c', self::NOW + 3600 );
		$this->assertSame( Unpaid_Guard::KEEP, Unpaid_Guard::decide( array( $this->p( 'expired' ), $this->p( 'superseded', $future ) ), self::NOW ) );
	}

	public function test_a_superseded_attempt_past_its_expiry_does_not_keep_the_order() {
		$past = gmdate( 'c', self::NOW - 60 );
		$this->assertSame( Unpaid_Guard::CANCEL, Unpaid_Guard::decide( array( $this->p( 'expired' ), $this->p( 'superseded', $past ) ), self::NOW ) );
	}

	public function test_a_superseded_attempt_without_a_readable_expiry_keeps_the_order() {
		$this->assertSame( Unpaid_Guard::KEEP, Unpaid_Guard::decide( array( $this->p( 'superseded' ) ), self::NOW ) );
		$this->assertSame( Unpaid_Guard::KEEP, Unpaid_Guard::decide( array( $this->p( 'superseded', 'soon' ) ), self::NOW ) );
	}

	public function test_an_attempt_that_did_not_expire_keeps_the_order() {
		$this->assertSame( Unpaid_Guard::KEEP, Unpaid_Guard::decide( array( $this->p( 'awaiting_payment' ) ), self::NOW ) );
	}

	public function test_a_paid_review_or_deposit_attempt_keeps_and_settles() {
		foreach ( array( 'paid', 'needs_review', 'awaiting_deposit' ) as $status ) {
			$this->assertSame( Unpaid_Guard::KEEP_SETTLE, Unpaid_Guard::decide( array( $this->p( 'expired' ), $this->p( $status ) ), self::NOW ), $status );
		}
	}

	public function test_awaiting_deposit_is_waiting_but_not_expirable() {
		$this->assertSame( array( 'awaiting_payment' ), Unpaid_Guard::EXPIRABLE );
		$this->assertContains( 'awaiting_deposit', Unpaid_Guard::WAITING );
		$this->assertNotContains( 'awaiting_deposit', Unpaid_Guard::EXPIRABLE );
	}

	public function test_filter_does_not_expire_awaiting_deposit_and_moves_order_to_on_hold() {
		$order                                    = new \WC_Order( 42 );
		$order->status                            = 'pending';
		$order->meta[ Order_Sync::META_ATTEMPTS ] = array( 'ppay_va', 'ppay_card' );

		$locks = new ArrayLockStore();
		Order_Lock::set_store( $locks );

		Functions\stubTranslationFunctions();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_salt' )->justReturn( 'salt' );
		Functions\when( 'wp_cache_supports' )->justReturn( true );
		Functions\when( 'wp_cache_flush_runtime' )->justReturn( true );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wc_get_order' )->alias(
			static function ( $id ) use ( $order ) {
				return (int) $id === $order->get_id() ? $order : false;
			}
		);

		Credentials::reset_cache();
		$options = array(
			'outlinepay_installation' => array(
				'id'     => 'inst_1',
				'status' => 'connected',
			),
			'outlinepay_credentials'  => Credentials::seal(
				json_encode(
					array(
						'token'          => 'olp_it_test_token',
						'signing_secret' => 'olp_isec_test',
					)
				),
				Credentials::key()
			),
		);
		Functions\when( 'get_option' )->alias(
			static function ( $name, $fallback = false ) use ( $options ) {
				return array_key_exists( $name, $options ) ? $options[ $name ] : $fallback;
			}
		);

		$requests = array();
		Functions\when( 'wp_remote_request' )->alias(
			static function ( $url, $args ) use ( &$requests ) {
				$requests[] = array( $args['method'], $url );
				if ( 'GET' === $args['method'] ) {
					return array(
						'status' => 200,
						'body'   => json_encode(
							array(
								'data' => array(
									array(
										'id'              => 'ppay_va',
										'installation'    => 'inst_1',
										'order_id'        => '42',
										'amount'          => 25000,
										'currency'        => 'KRW',
										'status'          => 'awaiting_deposit',
										'virtual_account' => array(
											'bank'           => 'KB',
											'account_number' => '123456',
											'deadline'       => '2026-12-10T15:00:00Z',
										),
									),
									array(
										'id'           => 'ppay_card',
										'installation' => 'inst_1',
										'order_id'     => '42',
										'amount'       => 25000,
										'currency'     => 'KRW',
										'status'       => 'awaiting_payment',
									),
								),
							)
						),
					);
				}
				return array(
					'status' => 200,
					'body'   => json_encode(
						array(
							'id'           => 'ppay_card',
							'installation' => 'inst_1',
							'order_id'     => '42',
							'status'       => 'expired',
						)
					),
				);
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			static function ( $response ) {
				return $response['status'];
			}
		);
		Functions\when( 'wp_remote_retrieve_body' )->alias(
			static function ( $response ) {
				return $response['body'];
			}
		);

		try {
			$result = Unpaid_Guard::filter( true, $order );
		} finally {
			Order_Lock::set_store( null );
			Credentials::reset_cache();
		}

		$this->assertFalse( $result, 'order with awaiting_deposit is kept' );
		$this->assertSame( 'on-hold', $order->status );
		$this->assertSame( 'deposit', $order->meta[ Order_Sync::META_HOLD ] );
		$this->assertCount( 2, $requests, 'list_payments plus expire for awaiting_payment only' );
		$this->assertStringContainsString( '/payments/ppay_card/expire', $requests[1][1] );
	}
}

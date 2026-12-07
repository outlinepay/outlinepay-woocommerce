<?php
namespace OutlinePay\WooCommerce\Tests;

use Brain\Monkey\Functions;
use OutlinePay\WooCommerce\Api_Error;
use OutlinePay\WooCommerce\Gateway;
use OutlinePay\WooCommerce\Order_Sync;
use OutlinePay\WooCommerce\Refunds;
use OutlinePay\WooCommerce\Settings;

/**
 * The Refund button: Gateway::process_refund through Refunds::process.
 */
class ProcessRefundTest extends RefundTestCase {

	public function test_a_succeeded_refund_returns_true_and_is_recorded_on_the_woocommerce_refund() {
		$row             = $this->wc_refund_row( 5000 );
		$this->answers[] = self::json( 200, self::refund( array( 'amount' => 5000, 'refund_id' => (string) $row->get_id() ) ) );

		$this->assertTrue( Refunds::process( 42, '5000.00' ) );

		$request = $this->requests[0];
		$this->assertSame( 'POST', $request['method'] );
		$this->assertSame( 'https://api.example.test/plugin/v1/payments/ppay_mine/refunds', $request['url'] );
		$this->assertSame( 5000, $request['body']['amount'], 'a JSON number' );
		$this->assertSame( (string) $row->get_id(), $request['body']['refund_id'] );
		$this->assertSame( 'store', $request['body']['requested_by'] );

		$this->assertSame( 'pref_one', $row->meta[ Refunds::META_REFUND_ID ] );
		$this->assertSame( 'succeeded', $row->meta[ Refunds::META_REFUND_STATUS ] );
		$this->assertStringContainsString( '5,000 won', $this->notes() );
		$this->assertStringContainsString( 'pref_one', $this->notes() );
		$this->assertSame( array(), $this->locks->rows, 'the lock is released' );
	}

	public function test_the_gateway_hands_the_refund_to_refunds() {
		$this->wc_refund_row( 25000 );
		$this->answers[] = self::json( 200, self::refund() );
		$gateway         = ( new \ReflectionClass( Gateway::class ) )->newInstanceWithoutConstructor();
		$this->assertTrue( $gateway->process_refund( 42, 25000, 'damaged' ) );
		$this->assertArrayNotHasKey( 'reason', $this->requests[0]['body'], 'the reason stays in WooCommerce' );
	}

	public function test_the_newest_unrecorded_refund_of_that_amount_is_the_one_just_saved() {
		$older = $this->wc_refund_row( 5000, 800 );
		$taken = $this->wc_refund_row( 5000, 850 );
		$taken->meta[ Refunds::META_REFUND_ID ] = 'pref_old';
		$other = $this->wc_refund_row( 7000, 870 );
		$new   = $this->wc_refund_row( 5000, 860 );

		$this->assertSame( $new, Refunds::find_new_refund( $this->order, 5000 ) );
		$this->assertSame( $other, Refunds::find_new_refund( $this->order, 7000 ) );
		$this->assertNull( Refunds::find_new_refund( $this->order, 9000 ) );
		unset( $older );
	}

	public function test_no_matching_row_refuses_without_calling_outlinepay() {
		$result = Refunds::process( 42, 5000 );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( array(), $this->requests );
	}

	/**
	 * @dataProvider failures
	 */
	public function test_a_failed_refund_is_an_error_with_a_plain_sentence( $failure_code, $needle ) {
		$this->wc_refund_row( 5000 );
		$this->answers[] = self::json( 200, self::refund( array( 'amount' => 5000, 'status' => 'failed', 'failure_code' => $failure_code ) ) );

		$result = Refunds::process( 42, 5000 );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( $needle, $result->get_error_message() );
		$this->assertStringContainsString( 'Nothing was refunded', $this->notes() );
		$this->assertContains( 'pref_one', $this->order->meta[ Refunds::META_DONE ] );
	}

	public function failures() {
		return array(
			'not cancellable' => array( 'not_cancellable', 'refused this refund' ),
			'invalid amount'  => array( 'invalid_amount', 'did not accept this amount. Nothing was refunded. If this was a partial refund, try the full amount instead.' ),
		);
	}

	public function test_a_payment_already_cancelled_at_the_provider_says_so_and_points_at_the_manual_refund() {
		$this->wc_refund_row( 5000 );
		$this->answers[] = self::json( 200, self::refund( array( 'amount' => 5000, 'status' => 'failed', 'failure_code' => 'already_cancelled' ) ) );

		$result = Refunds::process( 42, 5000 );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( Refunds::failure_sentence( 'already_cancelled' ), $result->get_error_message() );
		$this->assertStringContainsString( 'The payment provider says this payment was already cancelled. The refund of 5,000 won was not made (refund pref_one).', $this->notes() );
		$this->assertStringNotContainsString( 'refused a refund', $this->notes() );
		$this->assertContains( 'pref_one', $this->order->meta[ Refunds::META_DONE ] );
	}

	public function test_the_already_cancelled_sentence() {
		$this->assertSame(
			'The payment provider says this payment was already cancelled. This refund was not made. If the shopper has the money back, record it on this order with the manual refund button.',
			Refunds::failure_sentence( 'already_cancelled' )
		);
	}

	/**
	 * @dataProvider open_statuses
	 */
	public function test_a_refund_still_being_confirmed_is_remembered_and_reported( $status ) {
		$this->wc_refund_row( 5000 );
		$this->answers[] = self::json( 200, self::refund( array( 'amount' => 5000, 'status' => $status ) ) );

		$result = Refunds::process( 42, 5000 );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'OutlinePay is confirming this refund with the payment provider. It will appear on this order automatically once confirmed.', $result->get_error_message() );
		$this->assertSame(
			array(
				'pref_one' => array(
					'amount' => 5000,
					'by'     => 'store',
				),
			),
			Refunds::pending( $this->order )
		);
		$this->assertStringContainsString( 'confirming a refund of 5,000 won', $this->notes() );
	}

	public function open_statuses() {
		return array(
			'pending' => array( 'pending' ),
			'unknown' => array( 'unknown' ),
		);
	}

	public function test_a_held_refund_tells_the_merchant_to_check_their_email_and_is_still_followed() {
		$this->wc_refund_row( 5000 );
		$this->answers[] = self::json( 200, self::refund( array( 'amount' => 5000, 'status' => 'pending', 'awaiting_approval' => true ) ) );

		$result = Refunds::process( 42, 5000 );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( Refunds::held_sentence(), $result->get_error_message() );
		$this->assertStringContainsString( 'We emailed an approval link to the merchant email on file with your payment provider.', $result->get_error_message() );
		$this->assertStringNotContainsString( 'confirming', $result->get_error_message() );
		$this->assertSame( 5000, Refunds::pending( $this->order )['pref_one']['amount'], 'the approval mirrors onto the order later' );
		$this->assertStringContainsString( 'A refund of 5,000 won is waiting for your approval (refund pref_one).', $this->notes() );
		$this->assertStringContainsString( 'We emailed an approval link to the merchant email on file with your payment provider. Open that email to approve or decline. If nobody decides within 7 days, it is declined.', $this->notes() );
		$this->assertStringNotContainsString( 'confirming a refund', $this->notes() );
	}

	public function test_a_held_refund_writes_its_note_in_the_site_locale_and_returns_the_error_in_the_request_locale() {
		$locales = array( 'en_US' );
		Functions\when( 'get_locale' )->justReturn( 'ko_KR' );
		Functions\when( 'switch_to_locale' )->alias(
			static function ( $locale ) use ( &$locales ) {
				if ( end( $locales ) === $locale ) {
					return false;
				}
				$locales[] = $locale;
				return true;
			}
		);
		Functions\when( 'restore_previous_locale' )->alias(
			static function () use ( &$locales ) {
				array_pop( $locales );
				return end( $locales );
			}
		);
		$korean = array(
			'%s won' => '%s원',
			'A refund of %1$s is waiting for your approval (refund %2$s). It came from a server address this store has not used before, so nothing was sent to the payment provider. We emailed an approval link to the merchant email on file with your payment provider. Open that email to approve or decline. If nobody decides within 7 days, it is declined.' => 'KO NOTE %1$s %2$s',
			'This refund needs your approval because it came from a server address this store has not used before. Nothing was refunded yet. We emailed an approval link to the merchant email on file with your payment provider. Once approved, the refund appears on this order automatically.' => 'KO ERROR',
		);
		Functions\when( '__' )->alias(
			static function ( $text ) use ( &$locales, $korean ) {
				return 'ko_KR' === end( $locales ) && isset( $korean[ $text ] ) ? $korean[ $text ] : $text;
			}
		);

		$this->wc_refund_row( 5000 );
		$this->answers[] = self::json( 200, self::refund( array( 'amount' => 5000, 'status' => 'pending', 'awaiting_approval' => true ) ) );

		$result = Refunds::process( 42, 5000 );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( array( 'KO NOTE 5,000원 pref_one' ), $this->order->notes );
		$this->assertSame(
			'This refund needs your approval because it came from a server address this store has not used before. Nothing was refunded yet. We emailed an approval link to the merchant email on file with your payment provider. Once approved, the refund appears on this order automatically.',
			$result->get_error_message()
		);
		$this->assertSame( array( 'en_US' ), $locales, 'the request runs in English again' );
	}

	public function test_a_second_refund_of_the_same_amount_is_refused_while_a_store_refund_is_pending() {
		Refunds::remember_pending( $this->order, 'pref_one', 5000, 'store' );
		$this->wc_refund_row( 5000 );

		$result = Refunds::process( 42, 5000 );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame(
			'A refund of 5,000 won is already waiting on this order (refund pref_one). Wait until it is approved, declined or confirmed before refunding the same amount again.',
			$result->get_error_message()
		);
		$this->assertSame( array(), $this->requests );
	}

	public function test_a_second_refund_of_the_same_amount_is_refused_while_a_shopper_cancel_is_pending() {
		Refunds::remember_pending( $this->order, 'pref_shopper', 25000, 'shopper' );
		$this->wc_refund_row( 25000 );

		$result = Refunds::process( 42, 25000 );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame(
			'A refund of 25,000 won is already waiting on this order (refund pref_shopper). Wait until it is approved, declined or confirmed before refunding the same amount again.',
			$result->get_error_message()
		);
		$this->assertSame( array(), $this->requests );
	}

	public function test_a_refund_of_a_different_amount_is_allowed_while_another_refund_is_pending() {
		Refunds::remember_pending( $this->order, 'pref_one', 5000, 'store' );
		$row             = $this->wc_refund_row( 7000 );
		$this->answers[] = self::json( 200, self::refund( array( 'id' => 'pref_two', 'amount' => 7000, 'refund_id' => (string) $row->get_id() ) ) );

		$this->assertTrue( Refunds::process( 42, 7000 ) );
		$this->assertCount( 1, $this->requests );
		$this->assertSame( 'pref_two', $row->meta[ Refunds::META_REFUND_ID ] );
	}

	public function test_the_same_amount_is_allowed_again_after_the_pending_refund_resolves() {
		Refunds::remember_pending( $this->order, 'pref_one', 5000, 'store' );
		Order_Sync::apply(
			$this->order,
			self::payment(),
			array(
				self::refund(
					array(
						'id'           => 'pref_one',
						'amount'       => 5000,
						'status'       => 'failed',
						'failure_code' => 'approval_declined',
					)
				),
			)
		);
		$this->assertSame( array(), Refunds::pending( $this->order ) );

		$row             = $this->wc_refund_row( 5000 );
		$this->answers[] = self::json( 200, self::refund( array( 'id' => 'pref_two', 'amount' => 5000, 'refund_id' => (string) $row->get_id() ) ) );

		$this->assertTrue( Refunds::process( 42, 5000 ) );
		$this->assertCount( 1, $this->requests );
		$this->assertSame( 'pref_two', $row->meta[ Refunds::META_REFUND_ID ] );
	}

	public function test_retrying_an_unanswered_request_still_reuses_its_first_id_even_with_pending_check() {
		Refunds::remember_unanswered( $this->order, '777', 5000 );
		$row             = $this->wc_refund_row( 5000 );
		$this->answers[] = self::json( 200, self::refund( array( 'id' => 'pref_retry', 'amount' => 5000, 'refund_id' => '777' ) ) );

		$this->assertTrue( Refunds::process( 42, 5000 ) );
		$this->assertCount( 1, $this->requests );
		$this->assertSame( '777', $this->requests[0]['body']['refund_id'] );
		$this->assertSame( 'pref_retry', $row->meta[ Refunds::META_REFUND_ID ] );
	}

	public function test_a_retried_refund_that_was_declined_does_not_blame_the_provider() {
		$this->wc_refund_row( 5000 );
		$this->answers[] = self::json(
			200,
			self::refund(
				array(
					'amount'       => 5000,
					'status'       => 'failed',
					'failure_code' => 'approval_declined',
				)
			)
		);

		$result = Refunds::process( 42, 5000 );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'This held refund was declined. Nothing was refunded.', $result->get_error_message() );
		$this->assertStringNotContainsString( 'payment provider', $result->get_error_message() );
		$this->assertStringContainsString( 'The held refund of 5,000 won was declined (refund pref_one).', $this->notes() );
		$this->assertStringNotContainsString( 'refused a refund', $this->notes() );
	}

	/**
	 * @dataProvider refusals
	 */
	public function test_each_refusal_is_one_plain_sentence_and_one_private_note( $status, $code, $needle ) {
		$this->wc_refund_row( 5000 );
		$this->answers[] = self::refusal( $status, $code );

		$result = Refunds::process( 42, 5000 );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( $needle, $result->get_error_message() );
		$this->assertStringNotContainsString( $code, $result->get_error_message(), 'no technical codes' );
		$this->assertSame( array( 'Refund of 5,000 won was refused: ' . $result->get_error_message() ), $this->order->notes );
		$this->assertSame( array(), Refunds::pending( $this->order ) );
		$this->assertArrayNotHasKey( Refunds::META_UNANSWERED, $this->order->meta );
	}

	public function refusals() {
		return array(
			array( 409, 'refunds_paused', 'Refunds are paused' ),
			array( 409, 'payment_not_refundable', 'cannot refund this payment' ),
			array( 409, 'refund_not_supported', 'cannot be refunded from WooCommerce' ),
			array( 409, 'partial_refund_not_supported', 'This payment can only be refunded in full. Refund the full amount instead.' ),
			array( 409, 'refund_exceeds_remaining', 'This is more than what is left to refund.' ),
			array( 409, 'refund_cap_reached', 'Today\'s refund limit for this store is reached. Ask your payment provider.' ),
			array( 409, 'refund_id_reused', 'already has a different refund' ),
			array( 409, 'shopper_cancel_not_full', 'everything that is left' ),
			array( 409, 'some_new_code', 'did not accept this refund' ),
			array( 403, 'permission_denied', 'has not turned on refunds' ),
			array( 400, 'invalid_request', 'whole number of won' ),
			array( 404, 'not_found', 'does not know this payment' ),
		);
	}

	public function test_no_answer_is_reported_honestly_and_a_retry_of_the_same_amount_reuses_the_first_id() {
		$first           = $this->wc_refund_row( 5000 );
		$this->answers[] = new Api_Error( 0, 'network_error' );

		$result = Refunds::process( 42, 5000 );
		$this->assertStringContainsString( 'may or may not have gone through', $result->get_error_message() );
		$this->assertSame( array( (string) $first->get_id() => 5000 ), $this->order->meta[ Refunds::META_UNANSWERED ] );

		// WooCommerce deleted the first row. The merchant clicks Refund again.
		$this->order->refunds = array();
		$second               = $this->wc_refund_row( 5000 );
		$this->answers[]      = self::json( 200, self::refund( array( 'amount' => 5000 ) ) );

		$this->assertTrue( Refunds::process( 42, 5000 ) );
		$this->assertSame( (string) $first->get_id(), $this->requests[1]['body']['refund_id'], 'OutlinePay answers the refund it already made' );
		$this->assertSame( 'pref_one', $second->meta[ Refunds::META_REFUND_ID ] );
		$this->assertArrayNotHasKey( Refunds::META_UNANSWERED, $this->order->meta );
	}

	public function test_server_trouble_is_treated_like_no_answer() {
		$this->wc_refund_row( 5000 );
		$this->answers[] = self::refusal( 502, 'processor_error' );
		$this->assertStringContainsString( 'may or may not have gone through', Refunds::process( 42, 5000 )->get_error_message() );
	}

	public function test_a_retry_answered_with_a_refund_the_order_already_shows_is_not_recorded_twice() {
		$recorded                                  = $this->wc_refund_row( 5000, 700 );
		$recorded->meta[ Refunds::META_REFUND_ID ] = 'pref_one';
		$this->wc_refund_row( 5000 );
		$this->answers[] = self::json( 200, self::refund( array( 'amount' => 5000 ) ) );

		$result = Refunds::process( 42, 5000 );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( 'already on this order', $result->get_error_message() );
	}

	public function test_nothing_is_sent_when_the_store_is_not_connected_or_the_order_cannot_be_refunded() {
		$this->wc_refund_row( 5000 );

		$this->assertInstanceOf( \WP_Error::class, Refunds::process( 42, '5000.50' ), 'not whole won' );
		$this->assertInstanceOf( \WP_Error::class, Refunds::process( 99, 5000 ), 'no such order' );

		$this->order->meta['_outlinepay_settled'] = 'double';
		$this->assertInstanceOf( \WP_Error::class, Refunds::process( 42, 5000 ), 'the payment did not pay this order' );
		unset( $this->order->meta['_outlinepay_settled'] );

		$this->disconnect();
		$this->assertStringContainsString( 'not connected', Refunds::process( 42, 5000 )->get_error_message() );
		$this->assertSame( array(), $this->requests );
	}

	public function test_refunds_are_offered_only_with_the_permission_and_a_method_the_provider_can_refund() {
		foreach ( array( 'card', 'foreign_card_krw', 'bank_transfer', 'kakaopay', 'naverpay' ) as $method ) {
			$this->assertSame( array( 'products', 'refunds' ), Gateway::features( $method ), $method );
		}
		foreach ( array( 'virtual_account', 'carrier_billing' ) as $method ) {
			$this->assertSame( array( 'products' ), Gateway::features( $method ), $method );
		}
		$this->refunds_off();
		$this->assertSame( array( 'products' ), Gateway::features( 'card' ) );
		$this->assertFalse( Settings::refunds_permitted() );
	}

	public function test_the_installation_keeps_the_refund_fields() {
		$saved = null;
		\Brain\Monkey\Functions\when( 'update_option' )->alias(
			static function ( $name, $value ) use ( &$saved ) {
				$saved = $value;
				return true;
			}
		);
		Settings::save_installation(
			array(
				'id'               => 'inst_1',
				'refunds_enabled'  => true,
				'refund_daily_cap' => 500000,
				'merchant_email'   => 'kept-out@example.com',
				'token'            => 'olp_it_secret',
			)
		);
		$this->assertTrue( $saved['refunds_enabled'] );
		$this->assertSame( 500000, $saved['refund_daily_cap'] );
		$this->assertArrayNotHasKey( 'merchant_email', $saved );
		$this->assertArrayNotHasKey( 'token', $saved );
	}

	public function test_process_reloads_fresh_order_under_lock_and_refuses_when_settled_changed() {
		$stale = $this->order;
		$fresh = new \WC_Order( 42 );
		$fresh->status                              = 'processing';
		$fresh->meta[ Order_Sync::META_PAYMENT_ID ] = 'ppay_mine';
		$fresh->meta[ Order_Sync::META_SETTLED ]    = 'double';
		$fresh->refunds[]                           = new \WC_Order_Refund( 900, '5000' );

		$flushed = 0;
		Functions\when( 'wp_cache_flush_runtime' )->alias(
			static function () use ( &$flushed ) {
				++$flushed;
				return true;
			}
		);
		$reads = 0;
		Functions\when( 'wc_get_order' )->alias(
			static function ( $id ) use ( &$reads, $stale, $fresh ) {
				if ( 42 !== (int) $id ) {
					return false;
				}
				++$reads;
				return 1 === $reads ? $stale : $fresh;
			}
		);

		$result = Refunds::process( 42, 5000 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( 'no OutlinePay payment that can be refunded here', $result->get_error_message() );
		$this->assertSame( array(), $this->requests );
		$this->assertSame( 1, $flushed );
		$this->assertSame( array(), $this->locks->rows );
	}

	public function test_process_reloads_fresh_order_under_lock_and_sees_concurrent_pending_refund() {
		$stale = $this->order;
		$fresh = new \WC_Order( 42 );
		$fresh->status                              = 'processing';
		$fresh->meta[ Order_Sync::META_PAYMENT_ID ] = 'ppay_mine';
		$fresh->refunds[]                           = new \WC_Order_Refund( 900, '5000' );
		Refunds::remember_pending( $fresh, 'pref_concurrent', 5000, 'store' );

		$reads = 0;
		Functions\when( 'wc_get_order' )->alias(
			static function ( $id ) use ( &$reads, $stale, $fresh ) {
				if ( 42 !== (int) $id ) {
					return false;
				}
				++$reads;
				return 1 === $reads ? $stale : $fresh;
			}
		);

		$result = Refunds::process( 42, 5000 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( 'pref_concurrent', $result->get_error_message() );
		$this->assertSame( array(), $this->requests );
		$this->assertSame( array(), $this->locks->rows );
	}

	public function test_process_returns_order_not_found_when_fresh_reload_under_lock_fails() {
		$stale = $this->order;
		$reads = 0;
		Functions\when( 'wc_get_order' )->alias(
			static function ( $id ) use ( &$reads, $stale ) {
				if ( 42 !== (int) $id ) {
					return false;
				}
				++$reads;
				return 1 === $reads ? $stale : false;
			}
		);

		$result = Refunds::process( 42, 5000 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'This order could not be found.', $result->get_error_message() );
		$this->assertSame( array(), $this->requests );
		$this->assertSame( array(), $this->locks->rows );
	}
}

<?php
namespace OutlinePay\WooCommerce\Tests;

use Brain\Monkey\Functions;
use OutlinePay\WooCommerce\Api_Error;
use OutlinePay\WooCommerce\Order_Sync;
use OutlinePay\WooCommerce\Refunds;
use OutlinePay\WooCommerce\Shopper_Cancel;

/**
 * "Cancel order" in My Account.
 */
class ShopperCancelTest extends RefundTestCase {

	const USER = 7;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_verify_nonce' )->alias(
			static function ( $nonce, $action ) {
				return 'good-' . $action === $nonce ? 1 : false;
			}
		);
		Functions\when( 'get_current_user_id' )->justReturn( self::USER );
	}

	private function cancel( $nonce = 'good-outlinepay_cancel_order_42', $user = self::USER ) {
		return Shopper_Cancel::cancel( 42, $user, $nonce );
	}

	public function test_a_paid_card_order_of_this_shopper_can_be_cancelled() {
		$this->assertTrue( Shopper_Cancel::can_cancel( $this->order, self::USER ) );
	}

	/**
	 * @dataProvider hidden_cases
	 */
	public function test_the_button_is_hidden_unless_every_rule_holds( $change ) {
		$change( $this );
		$this->assertFalse( Shopper_Cancel::can_cancel( $this->order, self::USER ) );
	}

	public function hidden_cases() {
		return array(
			'setting off'          => array(
				static function ( $t ) {
					$t->options['outlinepay_shopper_cancel']['enabled'] = 'no';
				},
			),
			'status not chosen'    => array(
				static function ( $t ) {
					$t->order->status = 'completed';
				},
			),
			'on hold not chosen'   => array(
				static function ( $t ) {
					$t->order->status = 'on-hold';
				},
			),
			'method not refundable' => array(
				static function ( $t ) {
					$t->order->payment_method = 'outlinepay_virtual_account';
				},
			),
			'another gateway'      => array(
				static function ( $t ) {
					$t->order->payment_method = 'bacs';
				},
			),
			'no refund permission' => array(
				static function ( $t ) {
					$t->options['outlinepay_installation']['permissions'] = array( 'payments.read' );
				},
			),
			'not connected'        => array(
				static function ( $t ) {
					$t->options['outlinepay_installation']['status'] = 'revoked';
				},
			),
			'not paid'             => array(
				static function ( $t ) {
					$t->order->date_paid = null;
				},
			),
			'held for review'      => array(
				static function ( $t ) {
					$t->order->meta[ Order_Sync::META_SETTLED ] = 'review';
				},
			),
			'already refunded'     => array(
				static function ( $t ) {
					$t->order->refunds[] = new \WC_Order_Refund( 1, '1000' );
				},
			),
			'refund pending'       => array(
				static function ( $t ) {
					Refunds::remember_pending( $t->order, 'pref_one', 25000, 'shopper' );
				},
			),
			'someone else\'s order' => array(
				static function ( $t ) {
					$t->order->customer_id = 8;
				},
			),
			'guest order'          => array(
				static function ( $t ) {
					$t->order->customer_id = 0;
				},
			),
		);
	}

	public function test_on_hold_can_be_offered_by_the_merchant() {
		$this->options['outlinepay_shopper_cancel']['statuses'] = array( 'processing', 'on-hold' );
		$this->order->status                                    = 'on-hold';
		$this->assertTrue( Shopper_Cancel::can_cancel( $this->order, self::USER ) );
	}

	public function test_the_setting_is_off_by_default_and_keeps_known_statuses_only() {
		unset( $this->options['outlinepay_shopper_cancel'] );
		$setting = \OutlinePay\WooCommerce\Settings::shopper_cancel();
		$this->assertFalse( $setting['enabled'] );
		$this->assertSame( array( 'processing' ), $setting['statuses'] );

		$this->options['outlinepay_shopper_cancel'] = array(
			'enabled'  => 'yes',
			'statuses' => array( 'completed', 'on-hold', 'refunded' ),
		);
		$this->assertSame( array( 'on-hold' ), \OutlinePay\WooCommerce\Settings::shopper_cancel()['statuses'] );
	}

	public function test_the_orders_list_links_to_the_order_page_never_to_a_cancel_url() {
		$actions = Shopper_Cancel::list_action( array( 'view' => array() ), $this->order );
		$this->assertSame( 'https://shop.example/my-account/view-order/42/#outlinepay-cancel', $actions['outlinepay-cancel']['url'] );
		$this->assertSame( 'Cancel', $actions['outlinepay-cancel']['name'], 'WooCommerce\'s own label' );
		$this->assertSame( 'Cancel order 42', $actions['outlinepay-cancel']['aria-label'] );

		$this->order->customer_id = 8;
		$this->assertSame( array( 'view' => array() ), Shopper_Cancel::list_action( array( 'view' => array() ), $this->order ) );
	}

	public function test_the_order_page_shows_only_the_form_not_a_second_cancel_link() {
		Functions\when( 'is_wc_endpoint_url' )->alias(
			static function ( $endpoint ) {
				return 'view-order' === $endpoint;
			}
		);
		$this->assertSame( array(), Shopper_Cancel::list_action( array(), $this->order ) );
	}

	public function test_woocommerce_native_cancel_is_removed_and_refused_for_a_paid_outlinepay_order() {
		$native = array(
			'view'   => array( 'url' => 'v' ),
			'cancel' => array( 'url' => 'https://shop.example/?cancel_order=true' ),
		);
		// Even with shopper cancel off and a status list widened by another plugin.
		$this->options['outlinepay_shopper_cancel']['enabled'] = 'no';
		$this->assertSame( array( 'view' => array( 'url' => 'v' ) ), Shopper_Cancel::list_action( $native, $this->order ) );
		$this->assertSame( array(), Shopper_Cancel::native_cancel_statuses( array( 'pending', 'failed', 'processing' ), $this->order ) );
	}

	public function test_an_unpaid_outlinepay_order_keeps_the_native_cancel() {
		$native                 = array( 'cancel' => array( 'url' => 'https://shop.example/?cancel_order=true' ) );
		$this->order->status    = 'pending';
		$this->order->date_paid = null;
		$this->assertSame( $native, Shopper_Cancel::list_action( $native, $this->order ) );
		$this->assertSame( array( 'pending', 'failed' ), Shopper_Cancel::native_cancel_statuses( array( 'pending', 'failed' ), $this->order ) );

		$other = new \WC_Order( 50 );
		$other->payment_method = 'bacs';
		$other->date_paid      = '2026-10-17T10:00:00+00:00';
		$this->assertSame( array( 'pending', 'failed' ), Shopper_Cancel::native_cancel_statuses( array( 'pending', 'failed' ), $other ), 'another gateway\'s order is not ours' );
		$this->assertSame( array( 'pending' ), Shopper_Cancel::native_cancel_statuses( array( 'pending' ), null ) );
	}

	public function test_the_form_is_a_post_with_a_nonce_and_a_confirm() {
		$enqueued = array();
		Functions\when( 'plugins_url' )->returnArg();
		Functions\when( 'wp_enqueue_script' )->alias(
			static function ( $handle ) use ( &$enqueued ) {
				$enqueued[] = $handle;
			}
		);
		Functions\when( 'wp_nonce_field' )->alias(
			static function ( $action, $name ) {
				echo '<input type="hidden" name="' . $name . '" value="good-' . $action . '">';
			}
		);
		ob_start();
		Shopper_Cancel::render_form( 42 );
		$html = ob_get_clean();
		$this->assertStringContainsString( 'method="post"', $html );
		$this->assertStringContainsString( 'name="_outlinepay_cancel_nonce" value="good-outlinepay_cancel_order_42"', $html );
		$this->assertStringContainsString( 'data-outlinepay-confirm="Cancel this order? The full payment goes back to your card or account."', $html );
		$this->assertStringNotContainsString( 'onsubmit=', $html );
		$this->assertStringContainsString( '>Cancel</button>', $html );
		$this->assertSame( array( Shopper_Cancel::SCRIPT ), $enqueued );

		$this->order->customer_id = 8;
		ob_start();
		Shopper_Cancel::render_form( 42 );
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_a_refund_on_the_order_shows_why_cancel_is_gone() {
		$this->order->refunds[] = new \WC_Order_Refund( 1, '1000' );
		$this->assertFalse( Shopper_Cancel::can_cancel( $this->order, self::USER ) );
		$this->assertTrue( Shopper_Cancel::blocked_by_refund( $this->order, self::USER ) );

		ob_start();
		Shopper_Cancel::render_form( 42 );
		$html = ob_get_clean();
		$this->assertStringContainsString( 'Cancellation is not available for this order. Contact the store.', $html );
		$this->assertStringNotContainsString( '<form', $html );
	}

	public function test_a_pending_shopper_cancel_shows_pending_status_and_store_pending_refund_shows_unavailable() {
		Refunds::remember_pending( $this->order, 'pref_one', 25000, 'shopper' );
		$this->assertTrue( Shopper_Cancel::is_pending( $this->order, self::USER ) );
		$this->assertFalse( Shopper_Cancel::blocked_by_refund( $this->order, self::USER ) );

		ob_start();
		Shopper_Cancel::render_form( 42 );
		$html = ob_get_clean();
		$this->assertStringContainsString( 'outlinepay-cancel-pending', $html );
		$this->assertStringContainsString( 'Your cancellation is being confirmed. We will email you.', $html );

		// Unanswered shopper cancel also shows pending.
		$this->order->meta[ Refunds::META_PENDING ] = array();
		Refunds::remember_unanswered( $this->order, Refunds::SHOPPER_PREFIX . '42', 25000 );
		$this->assertTrue( Shopper_Cancel::is_pending( $this->order, self::USER ) );

		// A store-initiated pending refund is still unavailable (not pending shopper cancel).
		$this->order->meta[ Refunds::META_UNANSWERED ] = array();
		Refunds::remember_pending( $this->order, 'pref_two', 10000, 'store' );
		$this->assertFalse( Shopper_Cancel::is_pending( $this->order, self::USER ) );
		$this->assertTrue( Shopper_Cancel::blocked_by_refund( $this->order, self::USER ) );
	}

	public function test_rate_limited_429_does_not_mark_cancel_as_unanswered() {
		$this->answers[] = self::json( 429, array( 'error' => array( 'code' => 'rate_limited' ) ) );

		$result = $this->cancel();

		$this->assertSame( 'error', $result['type'] );
		$this->assertSame( 'This order is being updated. Try again in a moment.', $result['message'] );
		$this->assertArrayNotHasKey( Refunds::META_UNANSWERED, $this->order->meta );
		$this->assertTrue( Shopper_Cancel::can_cancel( $this->order, self::USER ) );
	}

	/**
	 * @dataProvider hidden_cases
	 */
	public function test_the_refund_line_shows_only_where_cancel_would_otherwise_show( $change ) {
		$change( $this );
		$this->order->refunds[] = new \WC_Order_Refund( 1, '1000' );
		$blocked                = Shopper_Cancel::blocked_by_refund( $this->order, self::USER );
		$pending                = Shopper_Cancel::is_pending( $this->order, self::USER );
		ob_start();
		Shopper_Cancel::render_form( 42 );
		$html = ob_get_clean();
		// Only the refund rules leave a message showing: every other rule hides it too.
		$this->assertSame( 'already refunded' === $this->dataName(), $blocked, (string) $this->dataName() );
		$this->assertSame( 'refund pending' === $this->dataName(), $pending, (string) $this->dataName() );
		$this->assertSame( $blocked || $pending, '' !== $html );
		if ( $blocked ) {
			$this->assertStringContainsString( 'Cancellation is not available', $html );
		}
		if ( $pending ) {
			$this->assertStringContainsString( 'Your cancellation is being confirmed', $html );
		}
	}

	public function test_no_refund_line_on_an_order_without_a_refund() {
		$this->assertFalse( Shopper_Cancel::blocked_by_refund( $this->order, self::USER ) );
	}

	public function test_no_refund_line_on_an_order_paid_another_way() {
		$this->order->payment_method = 'bacs';
		$this->order->refunds[]      = new \WC_Order_Refund( 1, '1000' );
		$this->assertFalse( Shopper_Cancel::blocked_by_refund( $this->order, self::USER ) );
	}

	public function test_a_bad_nonce_or_another_shopper_is_refused_before_anything_is_sent() {
		$this->assertSame( 'error', $this->cancel( 'stale' )['type'] );
		$this->assertSame( 'error', $this->cancel( 'good-outlinepay_cancel_order_42', 8 )['type'] );
		$this->assertSame( array(), $this->requests );
		$this->assertSame( 'processing', $this->order->status );
	}

	public function test_handle_post_redirects_logged_out_visitor_posting_guest_order_to_my_account() {
		$this->order->customer_id = 0;

		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'absint' )->alias( 'intval' );
		Functions\when( 'wc_add_notice' )->justReturn( null );
		Functions\when( 'wc_get_page_permalink' )->justReturn( 'https://shop.example/my-account/' );
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( $url ) {
				throw new \RuntimeException( 'redirect:' . $url );
			}
		);

		$prev_method = isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : null;
		$prev_post   = $_POST;
		try {
			$_SERVER['REQUEST_METHOD']   = 'POST';
			$_POST[ Shopper_Cancel::FIELD ] = '42';
			$_POST[ Shopper_Cancel::NONCE ] = 'invalid';

			try {
				Shopper_Cancel::handle_post();
				$this->fail( 'Expected redirect' );
			} catch ( \RuntimeException $e ) {
				$this->assertSame( 'redirect:https://shop.example/my-account/', $e->getMessage() );
			}
		} finally {
			if ( null === $prev_method ) {
				unset( $_SERVER['REQUEST_METHOD'] );
			} else {
				$_SERVER['REQUEST_METHOD'] = $prev_method;
			}
			$_POST = $prev_post;
		}
	}

	public function test_handle_post_redirects_logged_in_owner_back_to_order_page() {
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'absint' )->alias( 'intval' );
		Functions\when( 'wc_add_notice' )->justReturn( null );
		Functions\when( 'wc_get_page_permalink' )->justReturn( 'https://shop.example/my-account/' );
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( $url ) {
				throw new \RuntimeException( 'redirect:' . $url );
			}
		);

		$prev_method = isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : null;
		$prev_post   = $_POST;
		try {
			$_SERVER['REQUEST_METHOD']      = 'POST';
			$_POST[ Shopper_Cancel::FIELD ] = '42';
			$_POST[ Shopper_Cancel::NONCE ] = 'invalid';

			try {
				Shopper_Cancel::handle_post();
				$this->fail( 'Expected redirect' );
			} catch ( \RuntimeException $e ) {
				$this->assertSame( 'redirect:https://shop.example/my-account/view-order/42/', $e->getMessage() );
			}
		} finally {
			if ( null === $prev_method ) {
				unset( $_SERVER['REQUEST_METHOD'] );
			} else {
				$_SERVER['REQUEST_METHOD'] = $prev_method;
			}
			$_POST = $prev_post;
		}
	}

	public function test_a_confirmed_cancel_refunds_in_full_and_cancels_the_order() {
		$this->answers[] = self::json( 200, self::refund( array( 'requested_by' => 'shopper', 'refund_id' => 'shopper-cancel-42' ) ) );

		$result = $this->cancel();
		$this->assertSame( 'success', $result['type'] );
		$this->assertSame( 'Your order is cancelled. The full payment goes back to your card or account.', $result['message'] );

		$body = $this->requests[0]['body'];
		$this->assertSame( 25000, $body['amount'] );
		$this->assertSame( 'shopper-cancel-42', $body['refund_id'] );
		$this->assertSame( 'shopper', $body['requested_by'] );

		$this->assertSame( 'cancelled', $this->order->status, 'Cancelled, not Refunded' );
		$this->assertCount( 1, $this->order->refunds );
		$this->assertSame( 'Cancelled by the shopper', $this->order->refunds[0]->get_reason() );
		$this->assertSame( 'pref_one', $this->order->refunds[0]->meta[ Refunds::META_REFUND_ID ] );
		$this->assertSame( 'Order cancelled by customer. 25,000 won refunded through OutlinePay (refund pref_one).', $this->find_note( 'Order cancelled by customer.' ) );
		$this->assertSame( array(), $this->locks->rows );

		$this->assertSame( 'error', $this->cancel()['type'], 'a second click is refused' );
		$this->assertCount( 1, $this->requests );
	}

	public function test_a_cancel_being_confirmed_tells_the_shopper_and_completes_from_the_mirror() {
		$this->answers[] = self::json( 200, self::refund( array( 'status' => 'unknown', 'requested_by' => 'shopper', 'refund_id' => 'shopper-cancel-42' ) ) );

		$result = $this->cancel();
		$this->assertSame( 'notice', $result['type'] );
		$this->assertSame( 'Your cancellation is being confirmed. We will email you.', $result['message'] );
		$this->assertSame( 'processing', $this->order->status );
		$this->assertSame( 'shopper', Refunds::pending( $this->order )['pref_one']['by'] );
		$this->assertSame( 'Order cancelled by customer. The refund is being confirmed with the payment provider (refund pref_one).', $this->find_note( 'Order cancelled by customer.' ) );
		$this->assertFalse( Shopper_Cancel::can_cancel( $this->order, self::USER ), 'no second request while it is confirmed' );

		Order_Sync::apply( $this->order, self::payment(), array( self::refund( array( 'requested_by' => 'shopper', 'refund_id' => 'shopper-cancel-42' ) ) ) );
		$this->assertSame( 'cancelled', $this->order->status );
		$this->assertStringContainsString( 'OutlinePay confirmed a refund of 25,000 won (refund pref_one): Cancelled by the shopper.', $this->notes() );
	}

	public function test_a_held_cancel_keeps_the_shopper_notice_and_tells_the_merchant_to_approve() {
		$this->answers[] = self::json( 200, self::refund( array( 'status' => 'pending', 'awaiting_approval' => true, 'requested_by' => 'shopper', 'refund_id' => 'shopper-cancel-42' ) ) );

		$result = $this->cancel();
		$this->assertSame( 'notice', $result['type'] );
		$this->assertSame( 'Your cancellation is being confirmed. We will email you.', $result['message'] );
		$this->assertSame( 'processing', $this->order->status );
		$this->assertSame( 'shopper', Refunds::pending( $this->order )['pref_one']['by'] );
		$this->assertSame(
			'The shopper asked to cancel this order. The refund of 25,000 won is waiting for your approval (refund pref_one). We emailed an approval link to the merchant email on file with your payment provider. Open that email to approve or decline. Do not ship the order until it is decided.',
			$this->find_note( 'The shopper asked to cancel this order.' )
		);
		$this->assertNull( $this->find_note( 'Order cancelled by customer.' ), 'nothing is cancelled until it is approved' );
	}

	public function test_a_cancel_answered_already_cancelled_tells_the_shopper_to_contact_the_store_and_notes_it_for_the_merchant() {
		$this->answers[] = self::json( 200, self::refund( array( 'amount' => 25000, 'status' => 'failed', 'failure_code' => 'already_cancelled', 'requested_by' => 'shopper', 'refund_id' => 'shopper-cancel-42' ) ) );

		$result = $this->cancel();
		$this->assertSame( 'error', $result['type'] );
		$this->assertSame( 'This order cannot be cancelled online. Contact the store.', $result['message'] );
		$this->assertSame( 'processing', $this->order->status );
		$this->assertCount( 0, $this->order->refunds );
		$this->assertSame( 'The payment provider says this payment was already cancelled. The refund of 25,000 won was not made (refund pref_one).', $this->find_note( 'The payment provider says' ) );
		$this->assertNull( $this->find_note( 'The shopper tried to cancel' ) );
	}

	private function find_note( $prefix ) {
		foreach ( $this->order->notes as $note ) {
			if ( 0 === strpos( $note, $prefix ) ) {
				return $note;
			}
		}
		return null;
	}

	/**
	 * @dataProvider refusals
	 */
	public function test_a_refused_cancel_leaves_the_order_and_shows_no_codes( $answer, $needle ) {
		$this->answers[] = $answer;
		$result          = $this->cancel();
		$this->assertSame( 'error', $result['type'] );
		$this->assertStringContainsString( $needle, $result['message'] );
		$this->assertStringNotContainsString( '_', $result['message'] );
		$this->assertSame( 'processing', $this->order->status );
		$this->assertCount( 0, $this->order->refunds );
	}

	public function refusals() {
		return array(
			'paused'      => array( self::refusal( 409, 'refunds_paused' ), 'Contact the store' ),
			'cap'         => array( self::refusal( 409, 'refund_cap_reached' ), 'Contact the store' ),
			'not full'    => array( self::refusal( 409, 'shopper_cancel_not_full' ), 'Contact the store' ),
			'provider no' => array( self::json( 200, self::refund( array( 'status' => 'failed', 'failure_code' => 'not_cancellable' ) ) ), 'Contact the store' ),
			'cancelled'   => array( self::json( 200, self::refund( array( 'status' => 'failed', 'failure_code' => 'already_cancelled' ) ) ), 'Contact the store' ),
		);
	}

	public function test_cancel_flushes_order_cache_before_reloading_under_lock() {
		$stale = $this->order;
		$fresh = new \WC_Order( 42 );
		$fresh->status                              = 'processing';
		$fresh->customer_id                         = self::USER;
		$fresh->date_paid                           = '2026-10-17T10:00:00+00:00';
		$fresh->meta[ Order_Sync::META_PAYMENT_ID ] = 'ppay_mine';
		$fresh->refunds[]                           = new \WC_Order_Refund( 1, '1000' );

		$events = array();
		Functions\when( 'wp_cache_flush_runtime' )->alias(
			static function () use ( &$events ) {
				$events[] = 'flush';
				return true;
			}
		);
		$reads = 0;
		Functions\when( 'wc_get_order' )->alias(
			static function ( $id ) use ( &$reads, &$events, $stale, $fresh ) {
				if ( 42 !== (int) $id ) {
					return false;
				}
				++$reads;
				$events[] = 'read-' . $reads;
				return 1 === $reads ? $stale : $fresh;
			}
		);

		$result = $this->cancel();

		$this->assertSame( 'error', $result['type'] );
		$this->assertSame( array(), $this->requests );
		$this->assertSame( array( 'read-1', 'flush', 'read-2' ), $events );
		$this->assertSame( array(), $this->locks->rows );
	}

	public function test_cancel_does_not_duplicate_refund_or_note_when_succeeded_refund_is_already_done() {
		$fresh                              = new \WC_Order( 42 );
		$fresh->status                      = 'cancelled';
		$fresh->meta[ Refunds::META_DONE ]  = array( 'pref_one' );
		$flushed                            = $this->stub_post_http_fresh_order( $fresh );
		$this->answers[]                    = self::json( 200, self::refund( array( 'requested_by' => 'shopper', 'refund_id' => 'shopper-cancel-42' ) ) );

		$result = $this->cancel();

		$this->assertSame( 'success', $result['type'] );
		$this->assertSame( 'Your order is cancelled. The full payment goes back to your card or account.', $result['message'] );
		$this->assertSame( 2, $flushed->count, 'flushed before pre-HTTP and post-HTTP reloads' );
		$this->assertCount( 0, $fresh->refunds, 'add_wc_refund was not called again' );
		$this->assertSame( array(), $fresh->notes, 'no duplicate note' );
		$this->assertSame( array(), $this->order->notes, 'stale order untouched' );
	}

	public function test_cancel_returns_refused_when_succeeded_refund_is_already_done_but_order_not_cancelled() {
		$fresh                             = new \WC_Order( 42 );
		$fresh->status                     = 'processing';
		$fresh->meta[ Refunds::META_DONE ] = array( 'pref_one' );
		$this->stub_post_http_fresh_order( $fresh );
		$this->answers[] = self::json( 200, self::refund( array( 'requested_by' => 'shopper', 'refund_id' => 'shopper-cancel-42' ) ) );

		$result = $this->cancel();

		$this->assertSame( 'error', $result['type'] );
		$this->assertSame( 'This order cannot be cancelled online. Contact the store.', $result['message'] );
		$this->assertCount( 0, $fresh->refunds );
		$this->assertSame( array(), $fresh->notes );
	}

	public function test_cancel_does_not_duplicate_note_when_failed_refund_is_already_done() {
		$fresh                             = new \WC_Order( 42 );
		$fresh->status                     = 'processing';
		$fresh->meta[ Refunds::META_DONE ] = array( 'pref_one' );
		$this->stub_post_http_fresh_order( $fresh );
		$this->answers[] = self::json( 200, self::refund( array( 'status' => 'failed', 'failure_code' => 'not_cancellable', 'requested_by' => 'shopper', 'refund_id' => 'shopper-cancel-42' ) ) );

		$result = $this->cancel();

		$this->assertSame( 'error', $result['type'] );
		$this->assertSame( 'This order cannot be cancelled online. Contact the store.', $result['message'] );
		$this->assertSame( array(), $fresh->notes );
		$this->assertSame( 0, $fresh->saves );
	}

	public function test_cancel_does_not_duplicate_note_when_pending_refund_is_already_pending() {
		$fresh         = new \WC_Order( 42 );
		$fresh->status = 'processing';
		Refunds::remember_pending( $fresh, 'pref_one', 25000, 'shopper' );
		$this->stub_post_http_fresh_order( $fresh );
		$this->answers[] = self::json( 200, self::refund( array( 'status' => 'pending', 'requested_by' => 'shopper', 'refund_id' => 'shopper-cancel-42' ) ) );

		$result = $this->cancel();

		$this->assertSame( 'notice', $result['type'] );
		$this->assertSame( 'Your cancellation is being confirmed. We will email you.', $result['message'] );
		$this->assertSame( array(), $fresh->notes );
		$this->assertSame( 0, $fresh->saves );
	}

	public function test_cancel_does_not_readd_pending_when_default_status_refund_is_already_done_and_cancelled() {
		$fresh                             = new \WC_Order( 42 );
		$fresh->status                     = 'cancelled';
		$fresh->meta[ Refunds::META_DONE ] = array( 'pref_one' );
		$this->stub_post_http_fresh_order( $fresh );
		$this->answers[] = self::json( 200, self::refund( array( 'status' => 'pending', 'requested_by' => 'shopper', 'refund_id' => 'shopper-cancel-42' ) ) );

		$result = $this->cancel();

		$this->assertSame( 'success', $result['type'] );
		$this->assertSame( 'Your order is cancelled. The full payment goes back to your card or account.', $result['message'] );
		$this->assertSame( array(), Refunds::pending( $fresh ), 'already-done refund is not re-added to pending' );
		$this->assertSame( array(), $fresh->notes );
		$this->assertSame( 0, $fresh->saves );
	}

	public function test_cancel_does_not_readd_pending_when_default_status_refund_is_already_done_and_not_cancelled() {
		$fresh                             = new \WC_Order( 42 );
		$fresh->status                     = 'processing';
		$fresh->meta[ Refunds::META_DONE ] = array( 'pref_one' );
		$this->stub_post_http_fresh_order( $fresh );
		$this->answers[] = self::json( 200, self::refund( array( 'status' => 'pending', 'requested_by' => 'shopper', 'refund_id' => 'shopper-cancel-42' ) ) );

		$result = $this->cancel();

		$this->assertSame( 'error', $result['type'] );
		$this->assertSame( 'This order cannot be cancelled online. Contact the store.', $result['message'] );
		$this->assertSame( array(), Refunds::pending( $fresh ), 'already-done refund is not re-added to pending' );
		$this->assertSame( array(), $fresh->notes );
		$this->assertSame( 0, $fresh->saves );
	}

	private function stub_post_http_fresh_order( \WC_Order $fresh ) {
		$stale   = $this->order;
		$reads   = 0;
		$flushed = (object) array( 'count' => 0 );
		Functions\when( 'wp_cache_flush_runtime' )->alias(
			static function () use ( $flushed ) {
				++$flushed->count;
				return true;
			}
		);
		Functions\when( 'wc_get_order' )->alias(
			static function ( $id ) use ( &$reads, $stale, $fresh ) {
				if ( 42 !== (int) $id ) {
					return false;
				}
				++$reads;
				// Calls 1 and 2 happen before create_refund(); call 3 is the post-HTTP reload.
				return $reads <= 2 ? $stale : $fresh;
			}
		);
		return $flushed;
	}
}

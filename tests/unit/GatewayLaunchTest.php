<?php
namespace OutlinePay\WooCommerce\Tests;

use Brain\Monkey\Functions;
use OutlinePay\WooCommerce\Api_Client;
use OutlinePay\WooCommerce\Gateway;
use OutlinePay\WooCommerce\Launch_Page;
use OutlinePay\WooCommerce\Order_Sync;
use OutlinePay\WooCommerce\Return_Handler;

/**
 * The pay click: a form window goes through the store's launch page, a
 * redirect window goes straight to the provider.
 */
class GatewayLaunchTest extends RefundTestCase {

	use ContractsFixture;

	/** @var Gateway */
	private $gateway;

	/** @var string[] Notices shown to the shopper. */
	private $notices = array();

	protected function setUp(): void {
		parent::setUp();
		$this->order->status    = 'pending';
		$this->order->date_paid = null;
		$this->order->meta      = array();

		$this->gateway                    = ( new \ReflectionClass( Gateway::class ) )->newInstanceWithoutConstructor();
		$this->gateway->outlinepay_method = 'card';

		$requests = &$this->requests;
		$answers  = &$this->answers;
		Gateway::set_client_factory(
			static function () use ( &$requests, &$answers ) {
				return new Api_Client(
					static function () {
						return 'olp_it_test_token';
					},
					static function ( $method, $url, $headers, $body ) use ( &$requests, &$answers ) {
						$requests[] = array(
							'method' => $method,
							'url'    => $url,
							'body'   => null === $body ? null : json_decode( $body, true ),
						);
						$answer = array_shift( $answers );
						if ( $answer instanceof \OutlinePay\WooCommerce\Api_Error ) {
							throw $answer;
						}
						return $answer;
					},
					'https://api.example.test/plugin/v1'
				);
			}
		);

		$notices = &$this->notices;
		Functions\when( 'wc_add_notice' )->alias(
			static function ( $message ) use ( &$notices ) {
				$notices[] = $message;
			}
		);
		Functions\when( 'get_bloginfo' )->justReturn( '쿠키 &amp; 상점' );
		Functions\when( 'wp_is_mobile' )->justReturn( false );
		Functions\when( 'add_query_arg' )->alias(
			static function ( $args, $url ) {
				return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . http_build_query( $args );
			}
		);
		Functions\when( 'WC' )->justReturn(
			new class() {
				public function api_request_url( $endpoint ) {
					return 'https://shop.example/?wc-api=' . $endpoint;
				}
			}
		);
	}

	protected function tearDown(): void {
		Gateway::set_client_factory( null );
		parent::tearDown();
	}

	private static function form_window( array $overrides = array() ) {
		return array_merge(
			array(
				'type'           => 'form',
				'action'         => 'https://pay.example.test/pay/start',
				'method'         => 'post',
				'accept_charset' => 'euc-kr',
				'width'          => 548,
				'height'         => 550,
				'fields'         => array( array( 'ORDERNO', '42' ), array( 'AMOUNT', '25000' ) ),
				'expires_at'     => gmdate( 'Y-m-d\TH:i:s\Z', time() + 1800 ),
			),
			$overrides
		);
	}

	private static function opened( array $extra ) {
		return self::json(
			201,
			array_merge(
				self::payment(
					array(
						'id'     => 'ppay_new',
						'status' => 'awaiting_payment',
					)
				),
				$extra
			)
		);
	}

	public function test_a_computer_asks_for_the_desktop_page() {
		$this->answers[] = self::opened( array( 'window' => self::form_window() ) );

		$this->gateway->process_payment( 42 );

		$this->assertSame( 'desktop', $this->requests[0]['body']['device'] );
	}

	public function test_empty_buyer_fields_omit_buyer_from_payment_request() {
		$this->order->billing = array(
			'first_name' => '',
			'last_name'  => '',
			'email'      => '',
			'phone'      => '',
			'postcode'   => '',
			'state'      => '',
			'city'       => '',
			'address_1'  => '',
			'address_2'  => '',
		);
		$this->answers[] = self::opened( array( 'window' => self::form_window() ) );

		$this->gateway->process_payment( 42 );

		$this->assertArrayNotHasKey( 'buyer', $this->requests[0]['body'] );
	}

	public function test_pg_in_second_error_detail_entry_triggers_methods_refresh() {
		$queued = false;
		Functions\when( 'as_enqueue_async_action' )->alias(
			static function ( $hook ) use ( &$queued ) {
				if ( 'outlinepay_refresh_methods_now' === $hook ) {
					$queued = true;
				}
			}
		);
		Functions\when( 'as_has_scheduled_action' )->justReturn( false );
		$this->answers[] = self::json(
			400,
			array(
				'error' => array(
					'code'    => 'invalid_request',
					'details' => array(
						array(
							'param'   => 'amount',
							'message' => 'bad amount',
						),
						array(
							'param'   => 'pg',
							'message' => 'pg not enabled',
						),
					),
				),
			)
		);

		$result = $this->gateway->process_payment( 42 );

		$this->assertSame( 'failure', $result['result'] );
		$this->assertTrue( $queued, 'pg in second detail entry still queues methods refresh' );
		$this->assertSame( array( 'This payment method is not available right now. Choose another method.' ), $this->notices );
	}

	public function test_a_phone_asks_for_the_mobile_page() {
		Functions\when( 'wp_is_mobile' )->justReturn( true );
		$this->answers[] = self::opened( array( 'window' => self::form_window() ) );

		$this->gateway->process_payment( 42 );

		$this->assertSame( 'mobile', $this->requests[0]['body']['device'] );
	}

	public function test_the_gateway_reports_test_mode_to_woocommerce() {
		$this->options['outlinepay_installation']['mode'] = 'test';
		$this->assertTrue( $this->gateway->is_test_mode() );

		$this->options['outlinepay_installation']['mode'] = 'live';
		$this->assertFalse( $this->gateway->is_test_mode() );

		unset( $this->options['outlinepay_installation']['mode'] );
		$this->assertFalse( $this->gateway->is_test_mode(), 'no mode saved reads as live' );
	}

	public function test_a_form_window_goes_through_the_launch_page() {
		$this->answers[] = self::opened( array( 'window' => self::form_window() ) );

		$result = $this->gateway->process_payment( 42 );

		$this->assertSame( 'success', $result['result'] );
		$this->assertSame( 'https://shop.example/?wc-api=outlinepay_launch&key=wc_order_abc123&payment_id=ppay_new', $result['redirect'] );
		$launch = $this->order->meta[ Order_Sync::META_LAUNCH ];
		$this->assertSame( 'ppay_new', $launch['payment_id'] );
		$this->assertSame( 'https://pay.example.test/pay/start', $launch['action'] );
		$this->assertSame( array( array( 'ORDERNO', '42' ), array( 'AMOUNT', '25000' ) ), $launch['fields'] );
		$this->assertSame( '쿠키 & 상점 #42', $launch['product_name'] );
		$this->assertSame( 'ppay_new', $this->order->meta[ Order_Sync::META_PAYMENT_ID ] );
		$this->assertSame( array( 'ppay_new' ), Order_Sync::attempts( $this->order ) );
		$this->assertSame( '쿠키 & 상점 #42', $this->requests[0]['body']['product_name'] );
		$this->assertStringNotContainsString( 'ORDERNO', implode( "\n", $this->log_lines ), 'form fields are never logged' );
	}

	public function test_a_redirect_window_goes_straight_to_the_provider_and_drops_an_old_form() {
		$this->order->meta[ Order_Sync::META_LAUNCH ] = array( 'payment_id' => 'ppay_old' );
		$this->answers[]                               = self::opened(
			array(
				'redirect_url' => 'https://pay.example.test/window/abc',
				'window'       => array(
					'type' => 'redirect',
					'url'  => 'https://pay.example.test/window/abc',
				),
			)
		);

		$result = $this->gateway->process_payment( 42 );

		$this->assertSame( 'success', $result['result'] );
		$this->assertSame( 'https://pay.example.test/window/abc', $result['redirect'] );
		$this->assertArrayNotHasKey( Order_Sync::META_LAUNCH, $this->order->meta );
	}

	public function test_an_answer_with_only_redirect_url_still_works() {
		$this->answers[] = self::opened( array( 'redirect_url' => 'https://pay.example.test/window/abc' ) );

		$result = $this->gateway->process_payment( 42 );

		$this->assertSame( 'https://pay.example.test/window/abc', $result['redirect'] );
	}

	public function test_a_form_this_store_cannot_post_is_refused() {
		$this->answers[] = self::opened( array( 'window' => self::form_window( array( 'action' => 'javascript:alert(1)' ) ) ) );

		$result = $this->gateway->process_payment( 42 );

		$this->assertSame( 'failure', $result['result'] );
		$this->assertSame( array( 'The payment could not be started. Try again in a moment.' ), $this->notices );
		$this->assertArrayNotHasKey( Order_Sync::META_LAUNCH, $this->order->meta );
		$this->assertArrayNotHasKey( Order_Sync::META_PAYMENT_ID, $this->order->meta );
		$this->assertStringContainsString( 'payment form this store cannot post', implode( "\n", $this->log_lines ) );
	}

	public function test_an_answer_with_neither_form_nor_redirect_is_refused() {
		$this->answers[] = self::opened( array() );

		$result = $this->gateway->process_payment( 42 );

		$this->assertSame( 'failure', $result['result'] );
		$this->assertStringContainsString( 'missing id or redirect', implode( "\n", $this->log_lines ) );
	}

	/**
	 * @dataProvider redirect_url_cases
	 */
	public function test_safe_redirect_url_enforces_strict_https_validation( $url, $expected, $api_base = null ) {
		$this->assertSame( $expected, Gateway::safe_redirect_url( $url, $api_base ) );
	}

	public function redirect_url_cases() {
		return array(
			'https url'               => array( 'https://pay.example.test/window/abc?x=1', true ),
			'uppercase https'         => array( 'HTTPS://pay.example.test/window/abc', true ),
			'external http'           => array( 'http://pay.example.test/window/abc', false ),
			'http on https api host'  => array( 'http://api.outlinepay.com/window/abc', false, 'https://api.outlinepay.com/plugin/v1' ),
			'local http api host'     => array( 'http://localhost:3000/window/abc', true, 'http://localhost:3000/plugin/v1' ),
			'http other host'         => array( 'http://evil.example/window/abc', false, 'http://localhost:3000/plugin/v1' ),
			'userinfo user:pass'      => array( 'https://user:pass@pay.example.test/window', false ),
			'userinfo user only'      => array( 'https://user@pay.example.test/window', false ),
			'missing host'            => array( 'https:///no-host', false ),
			'whitespace'              => array( 'https://pay.example.test/win dow', false ),
			'control char'            => array( "https://pay.example.test/window\r\nX: 1", false ),
			'double quote'            => array( 'https://pay.example.test/"onclick=1', false ),
			'single quote'            => array( "https://pay.example.test/'onclick=1", false ),
			'backslash'               => array( 'https://pay.example.test\\evil', false ),
			'oversized url'           => array( 'https://pay.example.test/' . str_repeat( 'a', 2048 ), false ),
			'javascript scheme'       => array( 'javascript:alert(1)', false ),
			'empty'                   => array( '', false ),
		);
	}

	public function test_process_payment_rejects_plain_http_or_userinfo_redirect_url() {
		$this->answers[] = self::opened( array( 'redirect_url' => 'http://pay.example.test/window/abc' ) );
		$http_result     = $this->gateway->process_payment( 42 );
		$this->assertSame( 'failure', $http_result['result'] );
		$this->assertArrayNotHasKey( Order_Sync::META_PAYMENT_ID, $this->order->meta );

		$this->answers[] = self::opened( array( 'redirect_url' => 'https://user:pass@pay.example.test/window/abc' ) );
		$user_result     = $this->gateway->process_payment( 42 );
		$this->assertSame( 'failure', $user_result['result'] );
		$this->assertArrayNotHasKey( Order_Sync::META_PAYMENT_ID, $this->order->meta );
	}

	public function test_the_product_name_is_cut_to_forty_characters_not_bytes() {
		$store = str_repeat( '가나다라마바사아자차', 5 );
		$name  = Gateway::product_name( $store, '1234' );

		$this->assertSame( 40, mb_strlen( $name, 'UTF-8' ) );
		$this->assertSame( mb_substr( $store, 0, 40, 'UTF-8' ), $name );
		$this->assertTrue( mb_check_encoding( $name, 'UTF-8' ) );
	}

	public function test_a_short_product_name_keeps_the_order_number() {
		$this->assertSame( '쿠키 상점 #1234', Gateway::product_name( '쿠키 상점', '1234' ) );
		$this->assertSame( '#1234', Gateway::product_name( '', '1234' ) );
		$this->assertSame( 'Shop Two #7', Gateway::product_name( "Shop\t\x01Two", '7' ), 'control characters become one space' );
		$this->assertSame( 'A B #7', Gateway::product_name( "A\xE2\x80\x8DB", '7' ), 'a zero-width joiner (a format character) becomes a space' );
		$this->assertSame( str_repeat( 'a', 39 ), Gateway::product_name( str_repeat( 'a', 39 ) . ' b', '7' ), 'no trailing space after the cut' );
		$this->assertSame( '', Gateway::product_name( "\xC3\x28", '' ), 'invalid UTF-8 sends no name' );
	}

	public function test_a_paid_order_drops_its_form() {
		$this->order->meta[ Order_Sync::META_LAUNCH ]   = array( 'payment_id' => 'ppay_mine' );
		$this->order->meta[ Order_Sync::META_ATTEMPTS ] = array( 'ppay_mine' );

		Order_Sync::apply( $this->order, self::payment() );

		$this->assertTrue( $this->order->is_paid() );
		$this->assertArrayNotHasKey( Order_Sync::META_LAUNCH, $this->order->meta );
	}

	public function test_a_failed_attempt_keeps_the_form() {
		$this->order->meta[ Order_Sync::META_LAUNCH ]   = array( 'payment_id' => 'ppay_mine' );
		$this->order->meta[ Order_Sync::META_ATTEMPTS ] = array( 'ppay_mine' );

		Order_Sync::apply( $this->order, self::payment( array( 'status' => 'failed' ) ) );

		$this->assertArrayHasKey( Order_Sync::META_LAUNCH, $this->order->meta );
	}

	public function test_the_return_page_hands_the_destination_to_the_store_tab() {
		Functions\when( 'wp_json_encode' )->alias(
			static function ( $value, $flags = 0 ) {
				return json_encode( $value, $flags );
			}
		);
		Functions\when( 'esc_url' )->alias(
			static function ( $url ) {
				// Like WordPress: characters outside a URL are dropped, & and ' encoded.
				$url = preg_replace( '|[^a-z0-9-~+_.?#=!&;,/:%@$\|*\'()\[\]\x80-\xff]|i', '', $url );
				return str_replace( array( '&', "'" ), array( '&#038;', '&#039;' ), $url );
			}
		);
		$html = Return_Handler::finish_page(
			'https://shop.example/checkout/order-received/42/?key=wc_order_abc123&x="</script>',
			'<style id="outlinepay-return-inline-css">' . Return_Handler::inline_css() . '</style>' . "\n",
			'<script id="outlinepay-return-js-after">' . Return_Handler::inline_js() . '</script>' . "\n"
		);

		$this->assertStringContainsString( 'id="outlinepay-return-link"', $html );
		$this->assertStringContainsString( 'data-destination="https://shop.example/checkout/order-received/42/?key=wc_order_abc123&amp;x=&quot;&lt;/script&gt;"', $html );
		$this->assertStringContainsString( 'opener.location.host === window.location.host', $html );
		$this->assertStringContainsString( 'window.close();', $html );
		$this->assertStringContainsString( 'window.location.replace(destination);', $html );
		$this->assertStringContainsString( '<meta http-equiv="refresh" content="2;url=https://shop.example/checkout/order-received/42/?key=wc_order_abc123&#038;x=/script">', $html );
		$this->assertSame( 1, substr_count( $html, '</script>' ) );
	}

	public function test_the_launch_url_carries_the_order_key_and_payment() {
		$this->assertSame(
			'https://shop.example/?wc-api=outlinepay_launch&key=wc_order_abc123&payment_id=ppay_new',
			Launch_Page::url( $this->order, 'ppay_new' )
		);
	}

	public function test_a_started_attempt_gets_one_private_note() {
		$this->answers[] = self::opened( array( 'window' => self::form_window() ) );
		$this->gateway->process_payment( 42 );
		$this->assertSame( array( 'OutlinePay payment ppay_new started. Waiting for the shopper.' ), $this->order->notes );

		// The server answers the same attempt again: no second note.
		$this->answers[] = self::opened( array( 'window' => self::form_window() ) );
		$this->gateway->process_payment( 42 );
		$this->assertCount( 1, $this->order->notes );
	}

	public function test_a_provider_error_gets_one_note_however_often_the_shopper_presses() {
		$error = self::json( 502, array( 'error' => array( 'code' => 'processor_error', 'message' => 'Upstream failed.' ) ) );
		$this->answers[] = $error;
		$this->answers[] = $error;
		$this->answers[] = $error;

		$this->gateway->process_payment( 42 );
		$this->gateway->process_payment( 42 );
		$result = $this->gateway->process_payment( 42 );

		$this->assertSame( 'failure', $result['result'] );
		$this->assertCount( 1, $this->order->notes, 'one note for three presses' );
		$this->assertStringContainsString( 'An OutlinePay payment by Credit or debit card could not start:', $this->order->notes[0] );
		$this->assertStringContainsString( 'returned an error. The shopper saw an error and can try again.', $this->order->notes[0] );
	}

	public function test_a_method_the_provider_has_not_enabled_gets_its_own_note() {
		Functions\when( 'as_has_scheduled_action' )->justReturn( true );
		$this->answers[] = self::json( 400, array( 'error' => array( 'code' => 'payment_method_not_enabled', 'message' => 'No.' ) ) );

		$this->gateway->process_payment( 42 );

		$this->assertCount( 1, $this->order->notes );
		$this->assertStringContainsString( 'has not enabled this method for the store. The shopper was asked to choose another method.', $this->order->notes[0] );
	}

	public function test_another_outlinepay_error_names_its_code() {
		Functions\when( 'sanitize_key' )->returnArg();
		$this->answers[] = self::json( 400, array( 'error' => array( 'code' => 'invalid_request', 'message' => 'Bad.' ) ) );

		$this->gateway->process_payment( 42 );

		$this->assertSame( array( 'An OutlinePay payment by Credit or debit card could not start (invalid_request). The shopper saw an error and can try again.' ), $this->order->notes );
	}

	public function test_an_answer_the_store_cannot_use_gets_a_note() {
		$this->answers[] = self::opened( array( 'window' => self::form_window( array( 'action' => 'javascript:alert(1)' ) ) ) );

		$this->gateway->process_payment( 42 );

		$this->assertSame( array( "An OutlinePay payment by Credit or debit card could not start: OutlinePay's answer could not be used. The shopper saw an error and can try again." ), $this->order->notes );
	}

	public function test_a_site_that_cannot_reach_outlinepay_gets_its_own_note() {
		$this->answers[] = new \OutlinePay\WooCommerce\Api_Error( 0, 'network_error', 'OutlinePay could not be reached.' );
		$this->answers[] = new \OutlinePay\WooCommerce\Api_Error( 0, 'network_error', 'OutlinePay could not be reached.' );

		$this->gateway->process_payment( 42 );
		$this->gateway->process_payment( 42 );

		$this->assertSame( array( 'The payment could not be started. Try again in a moment.', 'The payment could not be started. Try again in a moment.' ), $this->notices, 'the shopper sees the same message as before' );
		$this->assertSame( array( 'An OutlinePay payment by Credit or debit card could not start: this site could not reach OutlinePay. The shopper saw an error and can try again.' ), $this->order->notes );
	}

	public function test_an_answer_without_a_payment_id_gets_the_answer_note() {
		$this->answers[] = self::json( 201, array( 'status' => 'awaiting_payment' ) );

		$this->gateway->process_payment( 42 );

		$this->assertSame( array( "An OutlinePay payment by Credit or debit card could not start: OutlinePay's answer could not be used. The shopper saw an error and can try again." ), $this->order->notes );
	}

	public function test_a_total_that_is_not_whole_won_gets_a_note_and_calls_nothing() {
		$this->order->total = '1000.50';

		$result = $this->gateway->process_payment( 42 );

		$this->assertSame( 'failure', $result['result'] );
		$this->assertSame( array(), $this->requests );
		$this->assertSame( array( 'An OutlinePay payment by Credit or debit card could not start: the order total is not a whole number of won. Check the product prices.' ), $this->order->notes );
	}

	public function test_a_failure_after_a_started_payment_is_noted_again() {
		$error = self::json( 502, array( 'error' => array( 'code' => 'processor_error', 'message' => 'Upstream failed.' ) ) );
		$this->answers[] = $error;
		$this->answers[] = self::opened( array( 'window' => self::form_window() ) );
		$this->answers[] = $error;

		$this->gateway->process_payment( 42 );
		$this->gateway->process_payment( 42 );
		$this->gateway->process_payment( 42 );

		$this->assertCount( 3, $this->order->notes, 'refused, started, refused again' );
	}

	public function test_a_started_attempt_after_a_refusal_keeps_both_notes() {
		$this->answers[] = self::json( 502, array( 'error' => array( 'code' => 'processor_error', 'message' => 'Upstream failed.' ) ) );
		$this->answers[] = self::opened( array( 'window' => self::form_window() ) );

		$this->gateway->process_payment( 42 );
		$this->gateway->process_payment( 42 );

		$this->assertCount( 2, $this->order->notes );
		$this->assertSame( 'OutlinePay payment ppay_new started. Waiting for the shopper.', $this->order->notes[1] );
	}

	public function test_the_payment_names_the_pg_chosen_for_the_method_contract() {
		$this->options['outlinepay_methods'] = self::methods_option();
		$this->options['outlinepay_pg']      = array( '3' => 'TS' );
		$this->answers[]                     = self::opened( array( 'window' => self::form_window() ) );

		$this->gateway->process_payment( 42 );

		$this->assertSame( 'TS', $this->requests[0]['body']['pg'] );
	}

	public function test_the_payment_names_the_first_pg_when_none_was_chosen() {
		$this->options['outlinepay_methods'] = self::methods_option();
		$this->gateway->outlinepay_method    = 'foreign_card_krw';
		$this->answers[]                     = self::opened( array( 'window' => self::form_window() ) );

		$this->gateway->process_payment( 42 );

		$this->assertSame( 'KW', $this->requests[0]['body']['pg'] );
	}

	public function test_an_unnamed_pg_is_sent_as_an_empty_string() {
		$option                                 = self::methods_option();
		$option['contracts'][1]['pgs'][0]['pg'] = '';
		$this->options['outlinepay_methods']    = $option;
		$this->gateway->outlinepay_method       = 'foreign_card_krw';
		$this->answers[]                        = self::opened( array( 'window' => self::form_window() ) );

		$this->gateway->process_payment( 42 );

		$this->assertArrayHasKey( 'pg', $this->requests[0]['body'] );
		$this->assertSame( '', $this->requests[0]['body']['pg'] );
	}

	public function test_without_contracts_the_payment_sends_no_pg() {
		$this->answers[] = self::opened( array( 'window' => self::form_window() ) );

		$this->gateway->process_payment( 42 );

		$this->assertArrayNotHasKey( 'pg', $this->requests[0]['body'] );
	}

	public function test_a_refused_pg_refreshes_the_methods_like_a_method_not_enabled() {
		$queued = array();
		Functions\when( 'as_has_scheduled_action' )->justReturn( false );
		Functions\when( 'as_enqueue_async_action' )->alias(
			static function ( $hook ) use ( &$queued ) {
				$queued[] = $hook;
				return 1;
			}
		);
		$this->options['outlinepay_methods'] = self::methods_option();
		$this->answers[]                     = self::json(
			400,
			array(
				'error' => array(
					'code'    => 'invalid_request',
					'param'   => 'pg',
					'message' => 'Unknown pg.',
				),
			)
		);

		$this->gateway->process_payment( 42 );

		$this->assertSame( array( \OutlinePay\WooCommerce\Scheduler::HOOK_METHODS_NOW ), $queued );
		$this->assertSame( array( 'This payment method is not available right now. Choose another method.' ), $this->notices );
		$this->assertStringContainsString( 'has not enabled this method for the store.', $this->order->notes[0] );
	}

	public function test_process_payment_refuses_calmly_when_order_lock_is_held() {
		$this->locks->rows['outlinepay_lock_42'] = time() . '|other';
		$this->answers[]                         = self::opened( array( 'window' => self::form_window() ) );

		$result = $this->gateway->process_payment( 42 );

		$this->assertSame( 'failure', $result['result'] );
		$this->assertSame( array( 'This order is being updated. Try again in a moment.' ), $this->notices );
		$this->assertArrayNotHasKey( Order_Sync::META_PAYMENT_ID, $this->order->meta );
		$this->assertArrayNotHasKey( Order_Sync::META_LAUNCH, $this->order->meta );
	}

	public function test_process_payment_reloads_fresh_order_and_redirects_when_paid_mid_flight() {
		$stale  = $this->order;
		$fresh  = new \WC_Order( 42 );
		$fresh->status = 'processing';
		$fresh->meta[ Order_Sync::META_PAYMENT_ID ] = 'ppay_earlier';
		$fresh->meta[ Order_Sync::META_ATTEMPTS ]   = array( 'ppay_earlier' );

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

		$this->answers[] = self::opened( array( 'window' => self::form_window() ) );
		$result          = $this->gateway->process_payment( 42 );

		$this->assertSame( 'success', $result['result'] );
		$this->assertSame( $fresh->get_checkout_order_received_url(), $result['redirect'] );
		$this->assertSame( 'ppay_earlier', $fresh->meta[ Order_Sync::META_PAYMENT_ID ], 'paid payment id is not overwritten' );
		$this->assertArrayNotHasKey( Order_Sync::META_LAUNCH, $fresh->meta );
		$this->assertSame( array( 'ppay_earlier', 'ppay_new' ), Order_Sync::attempts( $fresh ) );
		$this->assertSame( array(), $this->locks->rows, 'lock is released' );
	}

	public function test_process_payment_redirects_when_order_moved_to_deposit_hold_mid_flight() {
		$stale = $this->order;
		$fresh = new \WC_Order( 42 );
		$fresh->status = 'on-hold';
		$fresh->meta[ Order_Sync::META_HOLD ]       = 'deposit';
		$fresh->meta[ Order_Sync::META_PAYMENT_ID ] = 'ppay_va';
		$fresh->meta[ Order_Sync::META_ATTEMPTS ]   = array( 'ppay_va' );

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

		$this->answers[] = self::opened( array( 'window' => self::form_window() ) );
		$result          = $this->gateway->process_payment( 42 );

		$this->assertSame( 'success', $result['result'] );
		$this->assertSame( $fresh->get_checkout_order_received_url(), $result['redirect'] );
		$this->assertSame( 'ppay_va', $fresh->meta[ Order_Sync::META_PAYMENT_ID ] );
		$this->assertArrayNotHasKey( Order_Sync::META_LAUNCH, $fresh->meta );
		$this->assertSame( array( 'ppay_va', 'ppay_new' ), Order_Sync::attempts( $fresh ) );
		$this->assertSame( array(), $this->locks->rows );
	}

	public function test_process_payment_refuses_when_order_moved_to_review_hold_mid_flight() {
		$stale = $this->order;
		$fresh = new \WC_Order( 42 );
		$fresh->status = 'on-hold';
		$fresh->meta[ Order_Sync::META_HOLD ]       = 'review';
		$fresh->meta[ Order_Sync::META_PAYMENT_ID ] = 'ppay_rev';
		$fresh->meta[ Order_Sync::META_ATTEMPTS ]   = array( 'ppay_rev' );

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

		$this->answers[] = self::opened( array( 'window' => self::form_window() ) );
		$result          = $this->gateway->process_payment( 42 );

		$this->assertSame( 'failure', $result['result'] );
		$this->assertSame( array( 'This order cannot be paid right now. Contact the store.' ), $this->notices );
		$this->assertSame( 'ppay_rev', $fresh->meta[ Order_Sync::META_PAYMENT_ID ] );
		$this->assertArrayNotHasKey( Order_Sync::META_LAUNCH, $fresh->meta );
		$this->assertSame( array( 'ppay_rev', 'ppay_new' ), Order_Sync::attempts( $fresh ) );
		$this->assertSame( array(), $this->locks->rows );
	}
}

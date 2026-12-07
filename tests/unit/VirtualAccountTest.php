<?php
namespace OutlinePay\WooCommerce\Tests;

use Brain\Monkey\Functions;
use OutlinePay\WooCommerce\Order_Display;
use OutlinePay\WooCommerce\Order_Sync;

/**
 * Virtual account deposit card on Order received and My Account > View order,
 * with one-tap copy button, exact order amount, and clean email output.
 */
class VirtualAccountTest extends RefundTestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_date' )->justReturn( '2026-10-20 09:00' );
		Functions\when( 'wc_price' )->justReturn( '<span class="amount">25,000원</span>' );
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );

		$this->order->status                        = 'on-hold';
		$this->order->meta[ Order_Sync::META_HOLD ] = 'deposit';
		$this->order->meta[ Order_Sync::META_VA ]   = array(
			'bank'           => 'KB Kookmin Bank',
			'account_number' => '110-222-333444',
			'deadline'       => '2026-10-20T00:00:00Z',
		);
	}

	public function test_thankyou_renders_deposit_card_with_copy_button_and_amount() {
		Functions\expect( 'wp_enqueue_style' )
			->once()
			->with( Order_Display::STYLE_FRONT, \Mockery::type( 'string' ), array(), OUTLINEPAY_VERSION );
		Functions\expect( 'wp_enqueue_script' )
			->once()
			->with( Order_Display::SCRIPT_COPY, \Mockery::type( 'string' ), array(), OUTLINEPAY_VERSION, true );

		ob_start();
		Order_Display::thankyou( 42 );
		$html = ob_get_clean();

		$this->assertStringContainsString( '<section class="outlinepay-virtual-account">', $html );
		$this->assertStringContainsString( 'Deposit details', $html );
		$this->assertStringContainsString( '<code id="outlinepay-va-account-number" class="outlinepay-va-account-number">110-222-333444</code>', $html );
		$this->assertStringContainsString( 'data-outlinepay-copy', $html );
		$this->assertStringContainsString( 'data-target="outlinepay-va-account-number"', $html );
		$this->assertStringContainsString( 'data-status="outlinepay-va-copy-status"', $html );
		$this->assertStringContainsString( 'data-copied="Copied"', $html );
		$this->assertStringContainsString( '>Copy account number</button>', $html );
		$this->assertStringContainsString( 'id="outlinepay-va-copy-status"', $html );
		$this->assertStringContainsString( 'aria-live="polite"', $html );
		$this->assertStringContainsString( 'KB Kookmin Bank', $html );
		$this->assertStringContainsString( '<span class="amount">25,000원</span>', $html );
		$this->assertStringContainsString( '2026-10-20 09:00', $html );
	}

	public function test_view_order_renders_deposit_card_with_copy_button_and_amount() {
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		Functions\when( 'wp_enqueue_script' )->justReturn( null );

		ob_start();
		Order_Display::view_order( 42 );
		$html = ob_get_clean();

		$this->assertStringContainsString( '<section class="outlinepay-virtual-account">', $html );
		$this->assertStringContainsString( '110-222-333444', $html );
		$this->assertStringContainsString( 'Copy account number', $html );
		$this->assertStringContainsString( '<span class="amount">25,000원</span>', $html );
	}

	public function test_email_blocks_stay_clean_without_buttons_or_scripts() {
		ob_start();
		Order_Display::email( $this->order, false, false );
		$html = ob_get_clean();

		$this->assertStringContainsString( 'Deposit details', $html );
		$this->assertStringContainsString( '110-222-333444', $html );
		$this->assertStringNotContainsString( '<button', $html );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( 'data-outlinepay-copy', $html );

		ob_start();
		Order_Display::email( $this->order, false, true );
		$plain = ob_get_clean();

		$this->assertStringContainsString( "Deposit details\n", $plain );
		$this->assertStringContainsString( "Account number: 110-222-333444\n", $plain );
		$this->assertStringNotContainsString( '<button', $plain );
	}

	public function test_plain_text_email_does_not_html_escape_special_characters() {
		$this->order->meta[ Order_Sync::META_VA ]['bank'] = "K & B's Bank";

		ob_start();
		Order_Display::email( $this->order, false, true );
		$plain = ob_get_clean();

		$this->assertStringContainsString( "Bank: K & B's Bank\n", $plain );
		$this->assertStringNotContainsString( '&amp;', $plain );
		$this->assertStringNotContainsString( '&#039;', $plain );
	}

	public function test_test_mode_virtual_account_shows_test_warning_without_setting_meta_mode() {
		$this->order->status                       = 'pending';
		$this->order->date_paid                    = null;
		$this->order->meta                         = array( Order_Sync::META_ATTEMPTS => array( 'ppay_mine' ) );
		$this->order->payment_method               = 'outlinepay_virtual_account';

		Order_Sync::apply(
			$this->order,
			self::payment(
				array(
					'status'          => 'awaiting_deposit',
					'mode'            => 'test',
					'virtual_account' => array(
						'bank'           => 'KB',
						'account_number' => '110-999-888',
						'deadline'       => '2026-10-20T00:00:00Z',
					),
				)
			)
		);

		$this->assertArrayNotHasKey( Order_Sync::META_MODE, $this->order->meta, 'META_MODE stays reserved for completed payments' );
		$this->assertSame( '', Order_Display::paid_payment_id( $this->order ) );
		$this->assertSame( 'test', $this->order->meta[ Order_Sync::META_VA ]['mode'] );
		$this->assertTrue( Order_Display::is_test_payment( $this->order ) );
	}
}

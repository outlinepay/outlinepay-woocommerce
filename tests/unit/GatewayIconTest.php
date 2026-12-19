<?php
namespace OutlinePay\WooCommerce\Tests;

use Brain\Monkey\Functions;
use OutlinePay\WooCommerce\Blocks_Method;
use OutlinePay\WooCommerce\Gateway;
use OutlinePay\WooCommerce\Settings;

/**
 * The OutlinePay mark stays on $gateway->icon for Settings > Payments, while
 * checkout (Classic and Blocks) shows each method's own icon and reassurance.
 */
class GatewayIconTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
	}

	public function test_the_icon_is_the_mark_in_the_plugin() {
		$url = Gateway::icon_url();

		$this->assertStringStartsWith( 'https://', $url );
		$this->assertStringEndsWith( '/assets/images/icon.svg', $url );
		$this->assertFileExists( dirname( OUTLINEPAY_PLUGIN_FILE ) . '/assets/images/icon.svg' );
	}

	public function test_every_method_has_a_local_svg_icon() {
		foreach ( Settings::METHODS as $method ) {
			$url  = Gateway::method_icon_url( $method );
			$path = dirname( OUTLINEPAY_PLUGIN_FILE ) . '/assets/images/methods/' . $method . '.svg';
			$this->assertStringEndsWith( '/assets/images/methods/' . $method . '.svg', $url, $method );
			$this->assertFileExists( $path, $method );
			$svg = (string) file_get_contents( $path );
			$this->assertStringContainsString( 'viewBox="0 0 48 28"', $svg, $method );
			$this->assertStringContainsString( 'width="48" height="28"', $svg, $method );
			$this->assertStringNotContainsString( '<text', $svg, $method . ' must use paths only' );
		}
		$this->assertSame( '', Gateway::method_icon_url( 'unknown_method' ) );
	}

	public function test_classic_checkout_returns_the_method_icon_img_and_keeps_payments_tab_mark() {
		Functions\when( 'is_admin' )->justReturn( false );

		foreach ( Settings::METHODS as $method ) {
			$gateway                    = ( new \ReflectionClass( Gateway::class ) )->newInstanceWithoutConstructor();
			$gateway->outlinepay_method = $method;
			$gateway->icon              = Gateway::icon_url();

			$this->assertStringEndsWith( '/assets/images/icon.svg', $gateway->icon, $method );
			$img = $gateway->get_icon();
			$this->assertStringContainsString( '<img ', $img, $method );
			$this->assertStringContainsString( '/assets/images/methods/' . $method . '.svg', $img, $method );
			$this->assertStringContainsString( 'class="outlinepay-method-icon"', $img, $method );
			$this->assertStringContainsString( 'width="48" height="28"', $img, $method );
		}
	}

	public function test_get_icon_is_empty_in_wp_admin_non_ajax() {
		Functions\when( 'is_admin' )->justReturn( true );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );

		$gateway                    = ( new \ReflectionClass( Gateway::class ) )->newInstanceWithoutConstructor();
		$gateway->outlinepay_method = 'card';

		$this->assertSame( '', $gateway->get_icon() );
	}

	public function test_method_descriptions_match_the_reassurance_copy() {
		$this->assertSame(
			'You will get a deposit account number after you place your order.',
			Gateway::method_description( 'virtual_account' )
		);
		foreach ( Settings::METHODS as $method ) {
			if ( 'virtual_account' === $method ) {
				continue;
			}
			$this->assertSame(
				'A secure payment window opens after you place your order.',
				Gateway::method_description( $method ),
				$method
			);
		}
	}

	public function test_blocks_method_data_exposes_icon_and_description() {
		Functions\when( 'get_option' )->justReturn( array() );

		foreach ( Settings::METHODS as $method ) {
			$data = ( new Blocks_Method( $method ) )->get_payment_method_data();
			$this->assertSame( Settings::method_name( $method ), $data['title'], $method );
			$this->assertSame( Gateway::method_description( $method ), $data['description'], $method );
			$this->assertSame( Gateway::method_icon_url( $method ), $data['icon'], $method );
		}
	}
}

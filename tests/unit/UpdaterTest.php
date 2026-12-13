<?php
namespace OutlinePay\WooCommerce\Tests;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use OutlinePay\WooCommerce\Updater;

class UpdaterTest extends TestCase {

	const PLUGIN_BASENAME = 'outlinepay-for-woocommerce/outlinepay-for-woocommerce.php';

	/** @var array<string, array{value: mixed, ttl: int}> */
	private $transients = array();

	protected function setUp(): void {
		parent::setUp();
		$this->transients = array();

		Functions\when( 'determine_locale' )->justReturn( 'en_US' );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'plugin_basename' )->justReturn( self::PLUGIN_BASENAME );
		Functions\when( 'wp_strip_all_tags' )->alias(
			static function ( $text ) {
				$cleaned = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $text );
				return trim( strip_tags( (string) $cleaned ) );
			}
		);
		Functions\when( 'add_query_arg' )->alias(
			static function ( $key, $value, $url ) {
				$sep = false === strpos( $url, '?' ) ? '?' : '&';
				return $url . $sep . rawurlencode( $key ) . '=' . rawurlencode( $value );
			}
		);
		Functions\when( 'wp_kses_post' )->alias(
			static function ( $html ) {
				return preg_replace( '#<script\b[^>]*>.*?</script>#is', '', $html );
			}
		);

		$transients = &$this->transients;
		Functions\when( 'get_site_transient' )->alias(
			static function ( $key ) use ( &$transients ) {
				return isset( $transients[ $key ] ) ? $transients[ $key ]['value'] : false;
			}
		);
		Functions\when( 'set_site_transient' )->alias(
			static function ( $key, $value, $ttl ) use ( &$transients ) {
				$transients[ $key ] = array(
					'value' => $value,
					'ttl'   => $ttl,
				);
				return true;
			}
		);
		Functions\when( 'delete_site_transient' )->alias(
			static function ( $key ) use ( &$transients ) {
				unset( $transients[ $key ] );
				return true;
			}
		);
	}

	private static function sample_manifest( array $overrides = array() ) {
		return array_merge(
			array(
				'slug'           => 'outlinepay-for-woocommerce',
				'name'           => 'OutlinePay for WooCommerce',
				'version'        => '0.8.0',
				'url'            => 'https://outlinepay.com/woocommerce',
				'package'        => 'https://github.com/outlinepay/outlinepay-woocommerce/releases/download/v0.8.0/outlinepay-for-woocommerce.zip',
				'tested'         => '6.7',
				'requires'       => '6.2',
				'requires_php'   => '7.4',
				'author'         => 'OutlinePay',
				'author_profile' => 'https://outlinepay.com',
				'homepage'       => 'https://outlinepay.com',
				'last_updated'   => '2026-12-12',
				'sections'       => array(
					'description' => '<p>Accept Korean payments.</p>',
					'changelog'   => '<h4>0.8.0</h4><ul><li>Added auto-updates.</li></ul>',
				),
			),
			$overrides
		);
	}

	private static function stub_http_response( $status, $body, &$requests = null ) {
		Functions\when( 'wp_remote_get' )->alias(
			static function ( $url, $args ) use ( $status, $body, &$requests ) {
				if ( is_array( $requests ) ) {
					$requests[] = array(
						'url'  => $url,
						'args' => $args,
					);
				}
				return array(
					'response' => array( 'code' => $status ),
					'body'     => $body,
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
	}

	public function test_register_wires_update_and_cache_hooks() {
		Filters\expectAdded( 'update_plugins_' . Updater::UPDATE_HOST )
			->once()
			->with( array( Updater::class, 'filter_update' ), 10, 4 );
		Filters\expectAdded( 'plugins_api' )
			->once()
			->with( array( Updater::class, 'filter_plugin_info' ), 10, 3 );
		Actions\expectAdded( 'upgrader_process_complete' )
			->once()
			->with( array( Updater::class, 'on_upgrade_complete' ), 10, 2 );
		Actions\expectAdded( 'delete_site_transient_update_plugins' )
			->once()
			->with( array( Updater::class, 'clear_cache' ) );

		Updater::register();
		$this->assertTrue( true );
	}

	public function test_filter_update_returns_payload_for_newer_and_same_version() {
		$requests = array();
		self::stub_http_response( 200, json_encode( self::sample_manifest( array( 'version' => '0.8.0' ) ) ), $requests );

		$newer = Updater::filter_update( false, array(), self::PLUGIN_BASENAME, array( 'en_US' ) );

		$this->assertSame(
			array(
				'slug'         => 'outlinepay-for-woocommerce',
				'version'      => '0.8.0',
				'url'          => 'https://outlinepay.com/woocommerce',
				'package'      => 'https://github.com/outlinepay/outlinepay-woocommerce/releases/download/v0.8.0/outlinepay-for-woocommerce.zip',
				'tested'       => '6.7',
				'requires'     => '6.2',
				'requires_php' => '7.4',
			),
			$newer
		);
		$this->assertCount( 1, $requests );
		$this->assertSame( Updater::DEFAULT_MANIFEST_URL . '?locale=en', $requests[0]['url'] );
		$this->assertSame( Updater::REQUEST_TIMEOUT, $requests[0]['args']['timeout'] );
		$this->assertSame( 0, $requests[0]['args']['redirection'] );

		Updater::clear_cache();
		self::stub_http_response( 200, json_encode( self::sample_manifest( array( 'version' => '0.7.9' ) ) ), $requests );

		$same = Updater::filter_update( false, array(), self::PLUGIN_BASENAME, array( 'en_US' ) );
		$this->assertSame( '0.7.9', $same['version'] );
		$this->assertSame( 'outlinepay-for-woocommerce', $same['slug'] );
	}

	public function test_filter_update_ignores_unrelated_plugin_files() {
		Functions\expect( 'wp_remote_get' )->never();

		$result = Updater::filter_update( false, array(), 'woocommerce/woocommerce.php', array( 'en_US' ) );
		$this->assertFalse( $result );
	}

	public function test_filter_plugin_info_returns_modal_object_with_sanitized_sections() {
		$manifest = self::sample_manifest(
			array(
				'sections' => array(
					'description' => '<p>Safe</p><script>alert(1)</script>',
					'changelog'   => '<ul><li>Fixed bug</li></ul><script>evil()</script>',
				),
			)
		);
		self::stub_http_response( 200, json_encode( $manifest ) );

		$info = Updater::filter_plugin_info( false, 'plugin_information', (object) array( 'slug' => 'outlinepay-for-woocommerce' ) );

		$this->assertIsObject( $info );
		$this->assertSame( 'OutlinePay for WooCommerce', $info->name );
		$this->assertSame( 'outlinepay-for-woocommerce', $info->slug );
		$this->assertSame( '0.8.0', $info->version );
		$this->assertSame( 'OutlinePay', $info->author );
		$this->assertSame( 'https://outlinepay.com', $info->author_profile );
		$this->assertSame( 'https://outlinepay.com', $info->homepage );
		$this->assertSame( '6.2', $info->requires );
		$this->assertSame( '6.7', $info->tested );
		$this->assertSame( '7.4', $info->requires_php );
		$this->assertSame( '2026-12-12', $info->last_updated );
		$this->assertSame( $manifest['package'], $info->download_link );
		$this->assertSame( '<p>Safe</p>', $info->sections['description'] );
		$this->assertSame( '<ul><li>Fixed bug</li></ul>', $info->sections['changelog'] );
	}

	public function test_filter_plugin_info_ignores_unrelated_actions_and_slugs() {
		Functions\expect( 'wp_remote_get' )->never();

		$this->assertFalse( Updater::filter_plugin_info( false, 'query_plugins', (object) array( 'slug' => 'outlinepay-for-woocommerce' ) ) );
		$this->assertFalse( Updater::filter_plugin_info( false, 'plugin_information', (object) array( 'slug' => 'other-plugin' ) ) );
		$this->assertFalse( Updater::filter_plugin_info( false, 'plugin_information', array( 'slug' => 'outlinepay-for-woocommerce' ) ) );
	}

	public function test_valid_response_is_cached_for_six_hours_and_avoids_second_http_call() {
		$requests = array();
		self::stub_http_response( 200, json_encode( self::sample_manifest() ), $requests );

		$first  = Updater::filter_update( false, array(), self::PLUGIN_BASENAME, array() );
		$second = Updater::filter_update( false, array(), self::PLUGIN_BASENAME, array() );

		$this->assertSame( $first, $second );
		$this->assertCount( 1, $requests );
		$this->assertArrayHasKey( 'outlinepay_update_manifest_en', $this->transients );
		$this->assertSame( Updater::CACHE_TTL, $this->transients['outlinepay_update_manifest_en']['ttl'] );
	}

	public function test_wp_error_caches_failure_sentinel_for_fifteen_minutes() {
		$calls = 0;
		Functions\when( 'wp_remote_get' )->alias(
			static function () use ( &$calls ) {
				++$calls;
				return new \stdClass();
			}
		);
		Functions\when( 'is_wp_error' )->justReturn( true );

		$this->assertFalse( Updater::filter_update( false, array(), self::PLUGIN_BASENAME, array() ) );
		$this->assertFalse( Updater::filter_update( false, array(), self::PLUGIN_BASENAME, array() ) );
		$this->assertSame( 1, $calls );
		$this->assertSame(
			array(
				'error'  => true,
				'source' => Updater::DEFAULT_MANIFEST_URL,
			),
			$this->transients['outlinepay_update_manifest_en']['value']
		);
		$this->assertSame( Updater::FAILURE_TTL, $this->transients['outlinepay_update_manifest_en']['ttl'] );
	}

	public function test_http_500_caches_failure_sentinel_and_returns_update_unchanged() {
		$requests = array();
		self::stub_http_response( 500, 'Internal Server Error', $requests );

		$sentinel = array( 'existing' => true );
		$this->assertSame( $sentinel, Updater::filter_update( $sentinel, array(), self::PLUGIN_BASENAME, array() ) );
		$this->assertSame( $sentinel, Updater::filter_update( $sentinel, array(), self::PLUGIN_BASENAME, array() ) );
		$this->assertCount( 1, $requests );
		$this->assertSame( Updater::FAILURE_TTL, $this->transients['outlinepay_update_manifest_en']['ttl'] );
	}

	public function test_malformed_json_caches_failure_sentinel_and_returns_update_unchanged() {
		$requests = array();
		self::stub_http_response( 200, '{not valid json', $requests );

		$this->assertFalse( Updater::filter_update( false, array(), self::PLUGIN_BASENAME, array() ) );
		$this->assertFalse( Updater::filter_update( false, array(), self::PLUGIN_BASENAME, array() ) );
		$this->assertCount( 1, $requests );
		$this->assertSame( Updater::FAILURE_TTL, $this->transients['outlinepay_update_manifest_en']['ttl'] );
	}

	public function test_locale_selection_and_separate_cache_keys() {
		$requests = array();
		self::stub_http_response( 200, json_encode( self::sample_manifest() ), $requests );

		Functions\when( 'determine_locale' )->justReturn( 'ko_KR' );
		$this->assertSame( 'ko', Updater::current_locale() );
		Updater::fetch_manifest();

		Functions\when( 'determine_locale' )->justReturn( 'en_US' );
		$this->assertSame( 'en', Updater::current_locale() );
		Updater::fetch_manifest();

		Functions\when( 'determine_locale' )->justReturn( 'ja' );
		$this->assertSame( 'en', Updater::current_locale() );

		$this->assertCount( 2, $requests );
		$this->assertSame( Updater::DEFAULT_MANIFEST_URL . '?locale=ko', $requests[0]['url'] );
		$this->assertSame( Updater::DEFAULT_MANIFEST_URL . '?locale=en', $requests[1]['url'] );
		$this->assertArrayHasKey( 'outlinepay_update_manifest_ko', $this->transients );
		$this->assertArrayHasKey( 'outlinepay_update_manifest_en', $this->transients );
	}

	public function test_on_upgrade_complete_clears_cache_only_for_plugin_updates() {
		$this->transients['outlinepay_update_manifest_en'] = array(
			'value' => self::sample_manifest(),
			'ttl'   => Updater::CACHE_TTL,
		);
		$this->transients['outlinepay_update_manifest_ko'] = array(
			'value' => self::sample_manifest(),
			'ttl'   => Updater::CACHE_TTL,
		);

		Updater::on_upgrade_complete(
			new \stdClass(),
			array(
				'action' => 'update',
				'type'   => 'theme',
			)
		);
		$this->assertArrayHasKey( 'outlinepay_update_manifest_en', $this->transients );
		$this->assertArrayHasKey( 'outlinepay_update_manifest_ko', $this->transients );

		Updater::on_upgrade_complete(
			new \stdClass(),
			array(
				'action' => 'update',
				'type'   => 'plugin',
			)
		);
		$this->assertArrayNotHasKey( 'outlinepay_update_manifest_en', $this->transients );
		$this->assertArrayNotHasKey( 'outlinepay_update_manifest_ko', $this->transients );
	}

	/**
	 * @dataProvider allowed_package_urls
	 */
	public function test_is_allowed_package_url_accepts_trusted_https_hosts( $url ) {
		$this->assertTrue( Updater::is_allowed_package_url( $url ) );
	}

	public function allowed_package_urls() {
		return array(
			'checkout.outlinepay.com'     => array( 'https://checkout.outlinepay.com/releases/outlinepay-0.8.0.zip' ),
			'github.com'                  => array( 'https://github.com/outlinepay/outlinepay-woocommerce/releases/download/v0.8.0/outlinepay.zip' ),
			'github mixed case repo'      => array( 'https://GITHUB.COM/OutlinePay/OutlinePay-WooCommerce/releases/download/v0.8.0/outlinepay.zip' ),
			'objects.githubusercontent'   => array( 'https://objects.githubusercontent.com/github-production-release-asset-123/outlinepay.zip' ),
			'downloads.wordpress.org'     => array( 'https://downloads.wordpress.org/plugin/outlinepay-for-woocommerce.0.8.0.zip' ),
			'uppercase host normalized'   => array( 'HTTPS://GITHUB.COM/outlinepay/outlinepay-woocommerce/releases/download/v0.8.0/outlinepay.zip' ),
		);
	}

	/**
	 * @dataProvider rejected_package_urls
	 */
	public function test_is_allowed_package_url_rejects_untrusted_urls( $url ) {
		$this->assertFalse( Updater::is_allowed_package_url( $url ) );
	}

	public function rejected_package_urls() {
		return array(
			'empty'               => array( '' ),
			'non-string'          => array( null ),
			'http scheme'         => array( 'http://github.com/outlinepay/outlinepay-woocommerce/releases/download/v0.8.0/outlinepay.zip' ),
			'lookalike suffix'    => array( 'https://github.com.evil.com/outlinepay.zip' ),
			'lookalike prefix'    => array( 'https://evilgithub.com/outlinepay.zip' ),
			'untrusted host'      => array( 'https://evil.example.com/outlinepay.zip' ),
			'credentials in url'  => array( 'https://user:pass@github.com/outlinepay.zip' ),
			'user only in url'    => array( 'https://user@github.com/outlinepay.zip' ),
			'non-standard port'   => array( 'https://github.com:8443/outlinepay.zip' ),
			'javascript scheme'   => array( 'javascript:alert(1)' ),
			'crlf injection'      => array( "https://github.com/outlinepay.zip\r\nX-Injected: 1" ),
			'nul byte'            => array( "https://github.com/outlinepay.zip\x00.txt" ),
			'space in url'        => array( 'https://github.com/outlinepay 0.8.0.zip' ),
			'leading space'       => array( ' https://github.com/outlinepay.zip' ),
			'del char'            => array( "https://github.com/outlinepay\x7f.zip" ),
			'fragment'            => array( 'https://github.com/outlinepay.zip#frag' ),
			'missing path'                => array( 'https://github.com' ),
			'root path only'              => array( 'https://github.com/' ),
			'github other owner'          => array( 'https://github.com/other/repo/releases/download/v1.0.0/evil.zip' ),
			'github other repo'           => array( 'https://github.com/outlinepay/other-repo/releases/download/v1.0.0/evil.zip' ),
			'github repo prefix lookalike' => array( 'https://github.com/outlinepay/outlinepay-woocommerce-evil/releases/download/v1.0.0/evil.zip' ),
			'github repo root only'       => array( 'https://github.com/outlinepay/outlinepay-woocommerce/' ),
			'github path traversal'       => array( 'https://github.com/outlinepay/outlinepay-woocommerce/../../other/repo/evil.zip' ),
			'github encoded traversal'    => array( 'https://github.com/outlinepay/outlinepay-woocommerce/%2e%2e/%2e%2e/other/repo/evil.zip' ),
		);
	}

	public function test_is_allowed_package_url_accepts_explicit_override_host() {
		$override = 'http://localhost:3000/plugin/updates/woocommerce.json';

		$this->assertTrue( Updater::is_allowed_package_url( 'http://localhost:3000/releases/outlinepay.zip', $override ) );
		$this->assertFalse( Updater::is_allowed_package_url( 'http://localhost:4000/releases/outlinepay.zip', $override ) );
		$this->assertFalse( Updater::is_allowed_package_url( 'https://localhost:3000/releases/outlinepay.zip', $override ) );
		$this->assertFalse( Updater::is_allowed_package_url( 'http://evil.example:3000/releases/outlinepay.zip', $override ) );
		$this->assertFalse( Updater::is_allowed_package_url( 'http://localhost:3000/releases/outlinepay.zip', 'http://localhost:3000/manifest.json#frag' ) );
		$this->assertFalse( Updater::is_allowed_package_url( 'http://localhost:3000/releases/outlinepay.zip', "http://localhost:3000/manifest.json\r\n" ) );
	}

	public function test_is_allowed_package_url_normalizes_override_default_ports() {
		$this->assertTrue(
			Updater::is_allowed_package_url(
				'http://localhost:80/releases/outlinepay.zip',
				'http://localhost/plugin/updates/woocommerce.json'
			)
		);
		$this->assertTrue(
			Updater::is_allowed_package_url(
				'http://localhost/releases/outlinepay.zip',
				'http://localhost:80/plugin/updates/woocommerce.json'
			)
		);
		$this->assertTrue(
			Updater::is_allowed_package_url(
				'https://staging.example:443/releases/outlinepay.zip',
				'https://staging.example/plugin/updates/woocommerce.json'
			)
		);
		$this->assertTrue(
			Updater::is_allowed_package_url(
				'https://staging.example/releases/outlinepay.zip',
				'https://staging.example:443/plugin/updates/woocommerce.json'
			)
		);
	}

	public function test_parse_manifest_rejects_bad_versions_and_mismatched_slugs() {
		foreach ( array( '', 'latest', 'v0.8.0', '0.8.0;rm', '1', 80 ) as $bad_version ) {
			$raw = json_encode( self::sample_manifest( array( 'version' => $bad_version ) ) );
			$this->assertNull( Updater::parse_manifest( $raw ) );
		}

		$bad_slug = json_encode( self::sample_manifest( array( 'slug' => 'other-plugin' ) ) );
		$this->assertNull( Updater::parse_manifest( $bad_slug ) );

		$prerelease = json_encode( self::sample_manifest( array( 'version' => '0.8.0-rc.1' ) ) );
		$parsed     = Updater::parse_manifest( $prerelease );
		$this->assertIsArray( $parsed );
		$this->assertSame( '0.8.0-rc.1', $parsed['version'] );
	}

	public function test_parse_manifest_falls_back_on_unsafe_info_urls() {
		$raw = json_encode(
			self::sample_manifest(
				array(
					'url'            => 'javascript:alert(1)',
					'author_profile' => 'http://outlinepay.com',
					'homepage'       => 'https://user:pass@outlinepay.com',
				)
			)
		);

		$parsed = Updater::parse_manifest( $raw );
		$this->assertIsArray( $parsed );
		$this->assertSame( 'https://outlinepay.com', $parsed['url'] );
		$this->assertSame( 'https://outlinepay.com', $parsed['author_profile'] );
		$this->assertSame( 'https://outlinepay.com', $parsed['homepage'] );

		$raw_quotes = json_encode(
			self::sample_manifest(
				array(
					'url'            => 'https://outlinepay.com/"onclick="alert(1)',
					'author_profile' => "https://outlinepay.com/'><script>",
					'homepage'       => "https://outlinepay.com/path\r\nHeader: bad",
				)
			)
		);

		$parsed_quotes = Updater::parse_manifest( $raw_quotes );
		$this->assertIsArray( $parsed_quotes );
		$this->assertSame( 'https://outlinepay.com', $parsed_quotes['url'] );
		$this->assertSame( 'https://outlinepay.com', $parsed_quotes['author_profile'] );
		$this->assertSame( 'https://outlinepay.com', $parsed_quotes['homepage'] );
	}

	public function test_parse_manifest_strips_html_from_metadata_fields() {
		$raw = json_encode(
			self::sample_manifest(
				array(
					'name'         => '<b>OutlinePay</b><script>alert(1)</script>',
					'author'       => '<a href="https://evil.example">OutlinePay</a><script>xss()</script>',
					'tested'       => '<span>6.7</span>',
					'requires'     => '<em>6.2</em>',
					'requires_php' => '<b>7.4</b>',
					'last_updated' => '2026-12-12<img src=x onerror=alert(1)>',
				)
			)
		);

		$parsed = Updater::parse_manifest( $raw );
		$this->assertIsArray( $parsed );
		$this->assertSame( 'OutlinePay', $parsed['name'] );
		$this->assertSame( 'OutlinePay', $parsed['author'] );
		$this->assertSame( '6.7', $parsed['tested'] );
		$this->assertSame( '6.2', $parsed['requires'] );
		$this->assertSame( '7.4', $parsed['requires_php'] );
		$this->assertSame( '2026-12-12', $parsed['last_updated'] );
	}

	public function test_cache_invalidates_when_manifest_source_changes() {
		$requests = array();
		self::stub_http_response( 200, json_encode( self::sample_manifest() ), $requests );

		$first = Updater::fetch_manifest();
		$this->assertIsArray( $first );
		$this->assertCount( 1, $requests );

		$override = 'http://localhost:3000/plugin/updates/woocommerce.json';
		self::stub_http_response(
			200,
			json_encode(
				self::sample_manifest(
					array(
						'version' => '0.9.0',
						'package' => 'http://localhost:3000/releases/outlinepay-0.9.0.zip',
					)
				)
			),
			$requests
		);

		$second = Updater::fetch_manifest( $override );
		$this->assertIsArray( $second );
		$this->assertSame( '0.9.0', $second['version'] );
		$this->assertCount( 2, $requests );
		$this->assertSame( $override . '?locale=en', $requests[1]['url'] );
	}

	public function test_incomplete_cached_manifest_is_treated_as_cache_miss() {
		$this->transients['outlinepay_update_manifest_en'] = array(
			'value' => array(
				'source'  => Updater::DEFAULT_MANIFEST_URL,
				'version' => '0.8.0',
				'package' => 'https://github.com/outlinepay/outlinepay-woocommerce/releases/download/v0.8.0/outlinepay.zip',
			),
			'ttl'   => Updater::CACHE_TTL,
		);

		$requests = array();
		self::stub_http_response( 200, json_encode( self::sample_manifest( array( 'version' => '0.8.1' ) ) ), $requests );

		$manifest = Updater::fetch_manifest();
		$this->assertIsArray( $manifest );
		$this->assertSame( '0.8.1', $manifest['version'] );
		$this->assertCount( 1, $requests );
	}
}

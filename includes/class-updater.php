<?php
/**
 * Native WordPress plugin update checks and details modal.
 *
 * @package OutlinePay\WooCommerce
 */

namespace OutlinePay\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Feeds OutlinePay release metadata to WordPress core's Update URI updater.
 */
final class Updater {

	const UPDATE_HOST           = 'checkout.outlinepay.com';
	const DEFAULT_MANIFEST_URL  = 'https://checkout.outlinepay.com/plugin/updates/woocommerce.json';
	const PLUGIN_SLUG           = 'outlinepay-for-woocommerce';
	const TRANSIENT_PREFIX      = 'outlinepay_update_manifest_';
	const CACHE_TTL             = 21600;
	const FAILURE_TTL           = 900;
	const REQUEST_TIMEOUT       = 5;
	const ALLOWED_PACKAGE_HOSTS = array(
		'checkout.outlinepay.com',
		'github.com',
		'objects.githubusercontent.com',
		'downloads.wordpress.org',
	);
	const ALLOWED_GITHUB_PREFIX = '/outlinepay/outlinepay-woocommerce/';

	/**
	 * Registers update and plugin information hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_filter( 'update_plugins_' . self::UPDATE_HOST, array( self::class, 'filter_update' ), 10, 4 );
		add_filter( 'plugins_api', array( self::class, 'filter_plugin_info' ), 10, 3 );
		add_action( 'upgrader_process_complete', array( self::class, 'on_upgrade_complete' ), 10, 2 );
		add_action( 'delete_site_transient_update_plugins', array( self::class, 'clear_cache' ) );
	}

	/**
	 * Returns the manifest override URL from wp-config when valid, or null.
	 *
	 * @return string|null
	 */
	public static function override_url() {
		if ( ! defined( 'OUTLINEPAY_UPDATE_URL' ) || ! is_string( OUTLINEPAY_UPDATE_URL ) ) {
			return null;
		}
		return self::is_valid_override_url( OUTLINEPAY_UPDATE_URL ) ? OUTLINEPAY_UPDATE_URL : null;
	}

	/**
	 * Returns the manifest URL to query: OUTLINEPAY_UPDATE_URL when valid, or production.
	 *
	 * @param string|null $override_url Optional override URL for testing.
	 * @return string
	 */
	public static function configured_manifest_url( $override_url = null ) {
		if ( null !== $override_url ) {
			return self::is_valid_override_url( $override_url ) ? $override_url : self::DEFAULT_MANIFEST_URL;
		}
		$configured = self::override_url();
		return null !== $configured ? $configured : self::DEFAULT_MANIFEST_URL;
	}

	/**
	 * Resolves the active locale to 'ko' or 'en'.
	 *
	 * @return string
	 */
	public static function current_locale() {
		$raw = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
		if ( is_string( $raw ) && 0 === strpos( strtolower( $raw ), 'ko' ) ) {
			return 'ko';
		}
		return 'en';
	}

	/**
	 * Supplies update metadata for this plugin to WordPress core.
	 *
	 * @param array|false $update      Existing update payload.
	 * @param array       $plugin_data Plugin headers.
	 * @param string      $plugin_file Plugin basename relative to plugins directory.
	 * @param string[]    $locales     Installed locales.
	 * @return array|false
	 */
	public static function filter_update( $update, $plugin_data, $plugin_file, $locales ) {
		unset( $plugin_data, $locales );

		if ( plugin_basename( OUTLINEPAY_PLUGIN_FILE ) !== $plugin_file ) {
			return $update;
		}

		$manifest = self::fetch_manifest();
		if ( null === $manifest ) {
			return $update;
		}

		return array(
			'slug'         => $manifest['slug'],
			'version'      => $manifest['version'],
			'url'          => $manifest['url'],
			'package'      => $manifest['package'],
			'tested'       => $manifest['tested'],
			'requires'     => $manifest['requires'],
			'requires_php' => $manifest['requires_php'],
		);
	}

	/**
	 * Supplies plugin details for the WordPress "View details" modal.
	 *
	 * @param false|object|array $result Existing result.
	 * @param string             $action API action.
	 * @param object             $args   Request arguments.
	 * @return false|object|array
	 */
	public static function filter_plugin_info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! is_object( $args ) || ! isset( $args->slug ) || self::PLUGIN_SLUG !== $args->slug ) {
			return $result;
		}

		$manifest = self::fetch_manifest();
		if ( null === $manifest ) {
			return $result;
		}

		return (object) array(
			'name'           => $manifest['name'],
			'slug'           => $manifest['slug'],
			'version'        => $manifest['version'],
			'author'         => $manifest['author'],
			'author_profile' => $manifest['author_profile'],
			'homepage'       => $manifest['homepage'],
			'requires'       => $manifest['requires'],
			'tested'         => $manifest['tested'],
			'requires_php'   => $manifest['requires_php'],
			'last_updated'   => $manifest['last_updated'],
			'download_link'  => $manifest['package'],
			'sections'       => $manifest['sections'],
		);
	}

	/**
	 * Clears cached update manifests after a plugin upgrade completes.
	 *
	 * @param object $upgrader   Upgrader instance.
	 * @param array  $hook_extra Upgrade context.
	 * @return void
	 */
	public static function on_upgrade_complete( $upgrader, $hook_extra ) {
		unset( $upgrader );

		if ( ! is_array( $hook_extra ) ) {
			return;
		}
		if ( 'update' !== ( $hook_extra['action'] ?? '' ) || 'plugin' !== ( $hook_extra['type'] ?? '' ) ) {
			return;
		}

		self::clear_cache();
	}

	/**
	 * Deletes cached update manifests for all supported locales.
	 *
	 * @return void
	 */
	public static function clear_cache() {
		delete_site_transient( self::TRANSIENT_PREFIX . 'en' );
		delete_site_transient( self::TRANSIENT_PREFIX . 'ko' );
	}

	/**
	 * Fetches and caches the validated update manifest for the active locale.
	 *
	 * @param string|null $override_url Optional override URL for testing.
	 * @return array|null
	 */
	public static function fetch_manifest( $override_url = null ) {
		$locale             = self::current_locale();
		$cache_key          = self::TRANSIENT_PREFIX . $locale;
		$effective_override = null !== $override_url ? $override_url : self::override_url();
		$manifest_url       = self::configured_manifest_url( $effective_override );
		$cached             = get_site_transient( $cache_key );

		if ( is_array( $cached ) && isset( $cached['source'] ) && $manifest_url === $cached['source'] ) {
			if ( ! empty( $cached['error'] ) ) {
				return null;
			}
			if ( self::is_valid_cached_manifest( $cached, $effective_override ) ) {
				return $cached;
			}
		}

		$request_url = add_query_arg( 'locale', $locale, $manifest_url );

		$response = wp_remote_get(
			$request_url,
			array(
				'timeout'     => self::REQUEST_TIMEOUT,
				'redirection' => 0,
				'headers'     => array(
					'Accept'     => 'application/json',
					'User-Agent' => 'OutlinePay-WooCommerce/' . OUTLINEPAY_VERSION,
				),
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			set_site_transient(
				$cache_key,
				array(
					'error'  => true,
					'source' => $manifest_url,
				),
				self::FAILURE_TTL
			);
			return null;
		}

		$manifest = self::parse_manifest( wp_remote_retrieve_body( $response ), $effective_override );
		if ( null === $manifest ) {
			set_site_transient(
				$cache_key,
				array(
					'error'  => true,
					'source' => $manifest_url,
				),
				self::FAILURE_TTL
			);
			return null;
		}

		$cached_entry           = $manifest;
		$cached_entry['source'] = $manifest_url;
		set_site_transient( $cache_key, $cached_entry, self::CACHE_TTL );
		return $manifest;
	}

	/**
	 * Parses and strictly validates a raw JSON update manifest.
	 *
	 * @param string      $raw_body     Raw JSON response body.
	 * @param string|null $override_url Optional override URL for testing.
	 * @return array|null
	 */
	public static function parse_manifest( $raw_body, $override_url = null ) {
		if ( ! is_string( $raw_body ) || '' === trim( $raw_body ) ) {
			return null;
		}

		$data = json_decode( $raw_body, true );
		if ( ! is_array( $data ) ) {
			return null;
		}

		if ( isset( $data['slug'] ) && self::PLUGIN_SLUG !== $data['slug'] ) {
			return null;
		}

		$version = isset( $data['version'] ) && is_string( $data['version'] ) ? trim( $data['version'] ) : '';
		if ( '' === $version || ! preg_match( '/^\d+\.\d+(?:\.\d+)*(?:-[A-Za-z0-9.]+)?$/', $version ) ) {
			return null;
		}

		$package = isset( $data['package'] ) && is_string( $data['package'] ) ? $data['package'] : '';
		if ( ! self::is_allowed_package_url( $package, $override_url ) ) {
			return null;
		}

		$url            = self::sanitize_https_url( isset( $data['url'] ) ? $data['url'] : '' );
		$author_profile = self::sanitize_https_url( isset( $data['author_profile'] ) ? $data['author_profile'] : '' );
		$homepage       = self::sanitize_https_url( isset( $data['homepage'] ) ? $data['homepage'] : $url, $url );

		$sections    = isset( $data['sections'] ) && is_array( $data['sections'] ) ? $data['sections'] : array();
		$description = self::sanitize_section_html( isset( $sections['description'] ) ? $sections['description'] : '' );
		$changelog   = self::sanitize_section_html( isset( $sections['changelog'] ) ? $sections['changelog'] : '' );

		return array(
			'slug'           => self::PLUGIN_SLUG,
			'name'           => self::string_or_default( $data, 'name', 'OutlinePay for WooCommerce' ),
			'version'        => $version,
			'url'            => $url,
			'package'        => $package,
			'tested'         => self::string_or_default( $data, 'tested', '' ),
			'requires'       => self::string_or_default( $data, 'requires', '' ),
			'requires_php'   => self::string_or_default( $data, 'requires_php', '' ),
			'author'         => self::string_or_default( $data, 'author', 'OutlinePay' ),
			'author_profile' => $author_profile,
			'homepage'       => $homepage,
			'last_updated'   => self::string_or_default( $data, 'last_updated', '' ),
			'sections'       => array(
				'description' => $description,
				'changelog'   => $changelog,
			),
		);
	}

	/**
	 * Checks whether a package download URL points to a trusted host.
	 *
	 * @param mixed       $url          Candidate package URL.
	 * @param string|null $override_url Optional override URL for testing.
	 * @return bool
	 */
	public static function is_allowed_package_url( $url, $override_url = null ) {
		if ( ! is_string( $url ) || '' === $url || preg_match( '/[\x00-\x20\x7f]/', $url ) ) {
			return false;
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) ) {
			return false;
		}

		$scheme = isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : '';
		$host   = isset( $parts['host'] ) ? strtolower( (string) $parts['host'] ) : '';
		$path   = isset( $parts['path'] ) ? (string) $parts['path'] : '';
		$port   = isset( $parts['port'] ) ? (int) $parts['port'] : null;

		if ( '' === $scheme || '' === $host || '' === $path || '/' === $path ) {
			return false;
		}

		if ( 'https' === $scheme && in_array( $host, self::ALLOWED_PACKAGE_HOSTS, true ) && 443 === self::normalized_port( $scheme, $port ) ) {
			if ( 'github.com' === $host && ! self::is_allowed_github_path( $path ) ) {
				return false;
			}
			return true;
		}

		$effective_override = null !== $override_url ? $override_url : self::override_url();
		if ( is_string( $effective_override ) && self::is_valid_override_url( $effective_override ) ) {
			$override_parts  = wp_parse_url( $effective_override );
			$override_scheme = strtolower( (string) $override_parts['scheme'] );
			$override_host   = strtolower( (string) $override_parts['host'] );
			$override_port   = isset( $override_parts['port'] ) ? (int) $override_parts['port'] : null;

			if ( $scheme === $override_scheme
				&& $host === $override_host
				&& self::normalized_port( $scheme, $port ) === self::normalized_port( $override_scheme, $override_port )
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Checks whether a github.com path stays inside the OutlinePay plugin repository.
	 *
	 * @param string $path URL path component.
	 * @return bool
	 */
	private static function is_allowed_github_path( $path ) {
		$lower = strtolower( $path );
		if ( 0 !== strpos( $lower, self::ALLOWED_GITHUB_PREFIX ) || strlen( $lower ) <= strlen( self::ALLOWED_GITHUB_PREFIX ) ) {
			return false;
		}
		$decoded = rawurldecode( $lower );
		if ( false !== strpos( $decoded, '..' ) || false !== strpos( $decoded, '\\' ) ) {
			return false;
		}
		$segments = explode( '/', trim( $decoded, '/' ) );
		if ( count( $segments ) < 3 || 'outlinepay' !== $segments[0] || 'outlinepay-woocommerce' !== $segments[1] ) {
			return false;
		}
		foreach ( $segments as $segment ) {
			if ( '.' === $segment || '..' === $segment ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Validates an override URL as http:// or https:// with a non-empty host and no credentials.
	 *
	 * @param mixed $url Candidate URL.
	 * @return bool
	 */
	private static function is_valid_override_url( $url ) {
		if ( ! is_string( $url ) || '' === $url || preg_match( '/[\x00-\x20\x7f]/', $url ) ) {
			return false;
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) ) {
			return false;
		}

		$scheme = isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : '';
		$host   = isset( $parts['host'] ) ? strtolower( (string) $parts['host'] ) : '';

		return in_array( $scheme, array( 'http', 'https' ), true ) && '' !== $host;
	}

	/**
	 * Normalizes an omitted port to the scheme default (80 for http, 443 for https).
	 *
	 * @param string   $scheme Lowercased URL scheme.
	 * @param int|null $port   Explicit port or null.
	 * @return int
	 */
	private static function normalized_port( $scheme, $port ) {
		if ( null !== $port ) {
			return (int) $port;
		}
		return 'https' === $scheme ? 443 : 80;
	}

	/**
	 * Validates a cached manifest entry has every required key and a trusted package URL.
	 *
	 * @param array       $cached       Cached transient array.
	 * @param string|null $override_url Optional override URL.
	 * @return bool
	 */
	private static function is_valid_cached_manifest( array $cached, $override_url = null ) {
		$string_keys = array(
			'slug',
			'name',
			'version',
			'url',
			'package',
			'tested',
			'requires',
			'requires_php',
			'author',
			'author_profile',
			'homepage',
			'last_updated',
		);

		foreach ( $string_keys as $key ) {
			if ( ! isset( $cached[ $key ] ) || ! is_string( $cached[ $key ] ) ) {
				return false;
			}
		}

		if ( self::PLUGIN_SLUG !== $cached['slug'] ) {
			return false;
		}

		if ( ! isset( $cached['sections'] ) || ! is_array( $cached['sections'] ) ) {
			return false;
		}

		if ( ! isset( $cached['sections']['description'], $cached['sections']['changelog'] )
			|| ! is_string( $cached['sections']['description'] )
			|| ! is_string( $cached['sections']['changelog'] )
		) {
			return false;
		}

		return self::is_allowed_package_url( $cached['package'], $override_url );
	}

	/**
	 * Validates a safe https:// URL, falling back to a trusted default.
	 *
	 * @param mixed  $url      Candidate URL.
	 * @param string $fallback Fallback URL.
	 * @return string
	 */
	private static function sanitize_https_url( $url, $fallback = 'https://outlinepay.com' ) {
		if ( ! is_string( $url ) || '' === $url || preg_match( '/[\x00-\x20\x7f<>"\']/', $url ) ) {
			return $fallback;
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return $fallback;
		}

		$scheme = isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : '';
		$host   = isset( $parts['host'] ) ? strtolower( (string) $parts['host'] ) : '';

		if ( 'https' !== $scheme || '' === $host ) {
			return $fallback;
		}

		return $url;
	}

	/**
	 * Sanitizes HTML for plugin modal sections.
	 *
	 * @param mixed $html Raw HTML string.
	 * @return string
	 */
	private static function sanitize_section_html( $html ) {
		if ( ! is_string( $html ) ) {
			return '';
		}
		if ( function_exists( 'wp_kses_post' ) ) {
			return wp_kses_post( $html );
		}
		return self::strip_tags_safe( $html );
	}

	/**
	 * Strips all HTML tags, using wp_strip_all_tags when available.
	 *
	 * @param mixed $value Candidate string.
	 * @return string
	 */
	private static function strip_tags_safe( $value ) {
		if ( ! is_string( $value ) ) {
			return '';
		}
		if ( function_exists( 'wp_strip_all_tags' ) ) {
			return trim( wp_strip_all_tags( $value ) );
		}
		$cleaned = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $value );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Fallback when called outside WordPress.
		return trim( strip_tags( (string) $cleaned ) );
	}

	/**
	 * Reads a trimmed plain-text string key from an array or returns a fallback.
	 *
	 * @param array  $data     Source array.
	 * @param string $key      Key name.
	 * @param string $fallback Fallback value.
	 * @return string
	 */
	private static function string_or_default( array $data, $key, $fallback ) {
		if ( ! isset( $data[ $key ] ) || ! is_string( $data[ $key ] ) ) {
			return $fallback;
		}
		$value = self::strip_tags_safe( $data[ $key ] );
		return '' !== $value ? $value : $fallback;
	}
}

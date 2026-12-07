<?php
/**
 * Plugin options: the installation summary and the cached method list.
 *
 * @package OutlinePay\WooCommerce
 */

namespace OutlinePay\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Option access in one place.
 */
final class Settings {

	const OPTION_INSTALLATION = 'outlinepay_installation';
	const OPTION_METHODS      = 'outlinepay_methods';
	const OPTION_VERSION      = 'outlinepay_reported_version';
	const OPTION_CANCEL       = 'outlinepay_shopper_cancel';
	const OPTION_PG           = 'outlinepay_pg';

	/**
	 * Every method key the server may offer, in checkout order.
	 */
	const METHODS = array( 'card', 'foreign_card_krw', 'bank_transfer', 'virtual_account', 'kakaopay', 'naverpay', 'carrier_billing' );

	/**
	 * Installation fields kept locally. Never credentials.
	 */
	const INSTALLATION_FIELDS = array( 'id', 'mode', 'status', 'provider', 'permissions', 'refunds_enabled', 'refund_daily_cap', 'connected_at', 'token_last4', 'currencies', 'brand' );

	/**
	 * The permission a store token needs to refund.
	 */
	const REFUND_PERMISSION = 'refunds.create';

	/**
	 * Methods the payment provider can refund through its API. Only used to
	 * decide whether to offer the Refund button and the shopper Cancel. OutlinePay
	 * decides every refund and refuses what the provider cannot do.
	 */
	const REFUNDABLE_METHODS = array( 'card', 'foreign_card_krw', 'bank_transfer', 'kakaopay', 'naverpay' );

	/**
	 * Order statuses a shopper may cancel from, when the merchant allows it.
	 */
	const CANCEL_STATUSES = array( 'processing', 'on-hold' );

	/**
	 * The oldest WooCommerce this plugin supports. The plugin header's
	 * "WC requires at least" says the same, and a test holds them equal.
	 */
	const MIN_WC = '9.9';

	/**
	 * From this WooCommerce version, Settings > Payments hides a gateway with
	 * no admin title and no admin description when the same plugin has a
	 * gateway with them.
	 */
	const WC_HIDES_SHELL_GATEWAYS = '9.9';

	/**
	 * Digits after the decimal point, by ISO currency code, for the currencies
	 * a provider may settle in. Any other currency has 2.
	 */
	const MINOR_UNITS = array(
		'KRW' => 0,
		'JPY' => 0,
		'VND' => 0,
		'CLP' => 0,
		'PYG' => 0,
		'USD' => 2,
		'EUR' => 2,
		'GBP' => 2,
	);

	/**
	 * price_decimals() answers for this request, by store currency: the
	 * currency's digits, or null to leave WooCommerce's value.
	 *
	 * @var array
	 */
	private static $price_decimals = array();

	/**
	 * Re-entrancy guard while set_shown() writes a gateway's enabled option.
	 *
	 * @var bool
	 */
	private static $syncing_shown = false;

	/**
	 * The installation summary, or an empty array.
	 *
	 * @return array
	 */
	public static function installation() {
		$value = get_option( self::OPTION_INSTALLATION, array() );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Saves the non-secret installation fields from an API answer.
	 *
	 * @param array $installation Installation JSON.
	 * @return void
	 */
	public static function save_installation( array $installation ) {
		$keep = array();
		foreach ( self::INSTALLATION_FIELDS as $field ) {
			if ( array_key_exists( $field, $installation ) ) {
				$keep[ $field ] = $installation[ $field ];
			}
		}
		update_option( self::OPTION_INSTALLATION, $keep, true );
		self::forget_price_decimals();
	}

	/**
	 * Marks the local installation revoked after the server refused the token.
	 *
	 * @return void
	 */
	public static function mark_revoked() {
		$installation = self::installation();
		if ( empty( $installation ) ) {
			return;
		}
		$installation['status'] = 'revoked';
		update_option( self::OPTION_INSTALLATION, $installation, true );
		self::forget_price_decimals();
	}

	/**
	 * Forgets everything about the connection, credentials included.
	 *
	 * @return void
	 */
	public static function clear_connection() {
		Credentials::clear();
		delete_option( self::OPTION_INSTALLATION );
		delete_option( self::OPTION_METHODS );
		delete_option( self::OPTION_VERSION );
		delete_option( Scheduler::OPTION_CURSOR );
		delete_option( Scheduler::OPTION_FAILURES );
		delete_option( Site_Identity::OPTION );
		delete_option( Self_Check::OPTION_LAST );
		delete_option( Self_Check::OPTION_DAILY );
		delete_option( Self_Check::OPTION_EMAILED_AT );
		delete_option( Setup::OPTION_DONE );
		self::forget_price_decimals();
	}

	/**
	 * True when this store holds working credentials for a connected
	 * installation, at the address it was connected at. A copy of the store
	 * (see Site_Identity) is never connected: it takes no payments and calls
	 * nothing.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		$installation = self::installation();
		return isset( $installation['status'] ) && 'connected' === $installation['status'] && Credentials::present() && ! Site_Identity::is_copy();
	}

	/**
	 * True when the installation runs in test mode.
	 *
	 * @return bool
	 */
	public static function is_test_mode() {
		$installation = self::installation();
		return isset( $installation['mode'] ) && 'test' === $installation['mode'];
	}

	/**
	 * True when this store's token may refund (the provider turned refunds on).
	 *
	 * @return bool
	 */
	public static function refunds_permitted() {
		$installation = self::installation();
		return isset( $installation['permissions'] ) && is_array( $installation['permissions'] ) && in_array( self::REFUND_PERMISSION, $installation['permissions'], true );
	}

	/**
	 * True when payments made with this method can be refunded from the store.
	 *
	 * @param string $method Method key.
	 * @return bool
	 */
	public static function refundable( $method ) {
		return in_array( $method, self::REFUNDABLE_METHODS, true ) && self::refunds_permitted();
	}

	/**
	 * The shopper cancel setting: enabled and the statuses it applies to.
	 *
	 * @return array array( 'enabled' => bool, 'statuses' => string[] ).
	 */
	public static function shopper_cancel() {
		$value    = get_option( self::OPTION_CANCEL, array() );
		$value    = is_array( $value ) ? $value : array();
		$statuses = isset( $value['statuses'] ) && is_array( $value['statuses'] ) ? array_values( array_intersect( self::CANCEL_STATUSES, $value['statuses'] ) ) : array( 'processing' );
		return array(
			'enabled'  => isset( $value['enabled'] ) && 'yes' === $value['enabled'],
			'statuses' => $statuses,
		);
	}

	/**
	 * Saves the shopper cancel setting. Unknown statuses are dropped.
	 *
	 * @param bool  $enabled  On or off.
	 * @param array $statuses Statuses.
	 * @return void
	 */
	public static function save_shopper_cancel( $enabled, array $statuses ) {
		update_option(
			self::OPTION_CANCEL,
			array(
				'enabled'  => $enabled ? 'yes' : 'no',
				'statuses' => array_values( array_intersect( self::CANCEL_STATUSES, $statuses ) ),
			),
			true
		);
	}

	/**
	 * Cached method list from the server.
	 *
	 * @return array List of array( 'method' => ..., 'label_ko' => ... ).
	 */
	public static function methods() {
		$value = get_option( self::OPTION_METHODS, array() );
		return is_array( $value ) && isset( $value['methods'] ) && is_array( $value['methods'] ) ? $value['methods'] : array();
	}

	/**
	 * Unix time the method list was last fetched, 0 if never.
	 *
	 * @return int
	 */
	public static function methods_fetched_at() {
		$value = get_option( self::OPTION_METHODS, array() );
		return is_array( $value ) && isset( $value['fetched_at'] ) ? (int) $value['fetched_at'] : 0;
	}

	/**
	 * Saves the method list, keeping only keys this plugin knows, and the
	 * methods grouped by contract when the server sent them.
	 *
	 * @param array      $methods   From Api_Client::get_method_catalog().
	 * @param array|null $contracts From Api_Client::get_method_catalog(), null when the server sent none.
	 * @return void
	 */
	public static function save_methods( array $methods, $contracts = null ) {
		$known = array();
		foreach ( $methods as $row ) {
			if ( isset( $row['method'] ) && in_array( $row['method'], self::METHODS, true ) ) {
				$known[] = array(
					'method'   => $row['method'],
					'label_ko' => isset( $row['label_ko'] ) ? (string) $row['label_ko'] : '',
				);
			}
		}
		$value     = array(
			'fetched_at' => time(),
			'methods'    => $known,
		);
		$contracts = Api_Client::parse_contracts( $contracts );
		if ( $contracts ) {
			$value['contracts'] = $contracts;
		}
		update_option( self::OPTION_METHODS, $value, true );
	}

	/**
	 * Cached methods grouped by contract, in the server's order. Empty when
	 * the server sent none: the flat list then decides alone.
	 *
	 * @return array See Api_Client::parse_contracts().
	 */
	public static function contracts() {
		$value = get_option( self::OPTION_METHODS, array() );
		return is_array( $value ) && isset( $value['contracts'] ) && is_array( $value['contracts'] ) ? $value['contracts'] : array();
	}

	/**
	 * The current user's locale when WordPress has one, else the site locale.
	 *
	 * @return string
	 */
	private static function admin_locale() {
		return (string) ( function_exists( 'get_user_locale' ) ? get_user_locale() : get_locale() );
	}

	/**
	 * The name of a contract in the current locale: the server's Korean name on
	 * a Korean locale, its English name elsewhere, the number when it sent none.
	 *
	 * @param array $contract One entry of contracts().
	 * @return string
	 */
	public static function contract_name( array $contract ) {
		$ko = isset( $contract['label_ko'] ) ? (string) $contract['label_ko'] : '';
		$en = isset( $contract['label'] ) ? (string) $contract['label'] : '';
		if ( 0 === strpos( self::admin_locale(), 'ko' ) && '' !== $ko ) {
			return $ko;
		}
		if ( '' !== $en ) {
			return $en;
		}
		return '' !== $ko ? $ko : (string) $contract['contract_type'];
	}

	/**
	 * The one-line description of a contract in the current locale, picked
	 * like contract_name(). Empty when the server sent none.
	 *
	 * @param array $contract One entry of contracts().
	 * @return string
	 */
	public static function contract_description( array $contract ) {
		$ko = isset( $contract['description_ko'] ) ? (string) $contract['description_ko'] : '';
		$en = isset( $contract['description'] ) ? (string) $contract['description'] : '';
		if ( 0 === strpos( self::admin_locale(), 'ko' ) && '' !== $ko ) {
			return $ko;
		}
		return '' !== $en ? $en : $ko;
	}

	/**
	 * The name of a payment gateway (PG) in the current locale: the server's
	 * Korean name on a Korean locale, its English name elsewhere, then the raw
	 * PG code, or Default when empty.
	 *
	 * @param array $pg One entry of a contract's pgs list.
	 * @return string
	 */
	public static function pg_name( array $pg ) {
		$ko   = isset( $pg['pg_name_ko'] ) ? (string) $pg['pg_name_ko'] : '';
		$en   = isset( $pg['pg_name'] ) ? (string) $pg['pg_name'] : '';
		$code = isset( $pg['pg'] ) ? (string) $pg['pg'] : '';
		if ( 0 === strpos( self::admin_locale(), 'ko' ) && '' !== $ko ) {
			return $ko;
		}
		if ( '' !== $en ) {
			return $en;
		}
		if ( '' !== $ko ) {
			return $ko;
		}
		return '' !== $code ? $code : __( 'Default', 'outlinepay-for-woocommerce' );
	}

	/**
	 * One cached contract, or null.
	 *
	 * @param int|string|null $contract_type Contract number.
	 * @return array|null
	 */
	private static function contract( $contract_type ) {
		if ( null === $contract_type ) {
			return null;
		}
		foreach ( self::contracts() as $contract ) {
			if ( (string) $contract['contract_type'] === (string) $contract_type ) {
				return $contract;
			}
		}
		return null;
	}

	/**
	 * The payment gateway (PG) the merchant chose for a contract. The first
	 * PG when the merchant chose none, or chose one the provider no longer
	 * lists. Null when there is no such contract.
	 *
	 * @param int|string|null $contract_type Contract number.
	 * @return string|null
	 */
	public static function pg_for_contract( $contract_type ) {
		$contract = self::contract( $contract_type );
		if ( null === $contract ) {
			return null;
		}
		$chosen = get_option( self::OPTION_PG, array() );
		$key    = (string) $contract['contract_type'];
		if ( is_array( $chosen ) && isset( $chosen[ $key ] ) && is_string( $chosen[ $key ] ) ) {
			foreach ( $contract['pgs'] as $pg ) {
				if ( $pg['pg'] === $chosen[ $key ] ) {
					return $pg['pg'];
				}
			}
		}
		return $contract['pgs'][0]['pg'];
	}

	/**
	 * The methods of the chosen PG of a contract.
	 *
	 * @param array $contract A cached contract.
	 * @return string[] Method keys.
	 */
	private static function chosen_methods( array $contract ) {
		$chosen = self::pg_for_contract( $contract['contract_type'] );
		foreach ( $contract['pgs'] as $pg ) {
			if ( $pg['pg'] === $chosen ) {
				return array_column( $pg['methods'], 'method' );
			}
		}
		return array();
	}

	/**
	 * Saves the merchant's PG choices. A choice for an unknown contract, or
	 * of a PG the contract does not list, is ignored and the earlier choice stays.
	 *
	 * @param array $choices Contract number => PG name.
	 * @return void
	 */
	public static function save_pgs( array $choices ) {
		$stored = get_option( self::OPTION_PG, array() );
		$stored = is_array( $stored ) ? $stored : array();
		foreach ( self::contracts() as $contract ) {
			$key = (string) $contract['contract_type'];
			if ( ! isset( $choices[ $key ] ) || ! is_string( $choices[ $key ] ) ) {
				continue;
			}
			foreach ( $contract['pgs'] as $pg ) {
				if ( $pg['pg'] === $choices[ $key ] ) {
					$stored[ $key ] = $pg['pg'];
				}
			}
		}
		update_option( self::OPTION_PG, $stored, true );
	}

	/**
	 * The contract a method belongs to: the first contract whose chosen PG
	 * lists it, else the first contract with any PG that lists it. Null when
	 * no contract lists it, or the server sent no contracts.
	 *
	 * @param string $method Method key.
	 * @return int|null Contract number.
	 */
	public static function contract_for_method( $method ) {
		$fallback = null;
		foreach ( self::contracts() as $contract ) {
			if ( in_array( $method, self::chosen_methods( $contract ), true ) ) {
				return (int) $contract['contract_type'];
			}
			if ( null === $fallback ) {
				foreach ( $contract['pgs'] as $pg ) {
					if ( in_array( $method, array_column( $pg['methods'], 'method' ), true ) ) {
						$fallback = (int) $contract['contract_type'];
						break;
					}
				}
			}
		}
		return $fallback;
	}

	/**
	 * True when the server has the method enabled for this store. With
	 * contracts, only when the chosen PG of a contract lists it.
	 *
	 * @param string $method Method key.
	 * @return bool
	 */
	public static function method_enabled_by_server( $method ) {
		$contracts = self::contracts();
		if ( $contracts ) {
			foreach ( $contracts as $contract ) {
				if ( in_array( $method, self::chosen_methods( $contract ), true ) ) {
					return true;
				}
			}
			return false;
		}
		foreach ( self::methods() as $row ) {
			if ( $row['method'] === $method ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Method name in the site language, or the method key when unknown.
	 * Called at runtime so the translation is loaded by then.
	 *
	 * @param string $method Method key.
	 * @return string
	 */
	public static function method_name( $method ) {
		switch ( $method ) {
			case 'card':
				return __( 'Credit or debit card', 'outlinepay-for-woocommerce' );
			case 'foreign_card_krw':
				return __( 'International card (KRW)', 'outlinepay-for-woocommerce' );
			case 'bank_transfer':
				return __( 'Bank transfer', 'outlinepay-for-woocommerce' );
			case 'virtual_account':
				return __( 'Virtual account', 'outlinepay-for-woocommerce' );
			case 'kakaopay':
				return __( 'KakaoPay', 'outlinepay-for-woocommerce' );
			case 'naverpay':
				return __( 'Naver Pay', 'outlinepay-for-woocommerce' );
			case 'carrier_billing':
				return __( 'Mobile carrier billing', 'outlinepay-for-woocommerce' );
			default:
				return (string) $method;
		}
	}

	/**
	 * Display name of a provider key, e.g. CookiePay.
	 *
	 * @param string $provider Provider key.
	 * @return string
	 */
	public static function provider_name( $provider ) {
		$provider = (string) $provider;
		return 'cookiepay' === $provider ? __( 'CookiePay', 'outlinepay-for-woocommerce' ) : ucfirst( $provider );
	}

	/**
	 * Support pages of the providers this plugin knows, for stores whose
	 * installation record has no support_url yet.
	 */
	const PROVIDER_SUPPORT_URLS = array(
		'cookiepay' => 'https://www.cookiepayments.com/iroboard/list?bId=contact',
	);

	/**
	 * The payment provider's support page: the brand's support_url, then
	 * the installation record's, when it is an https address, else the
	 * known page for the provider, else an empty string.
	 *
	 * @return string
	 */
	public static function provider_support_url() {
		$installation = self::installation();
		$brand        = isset( $installation['brand'] ) && is_array( $installation['brand'] ) ? $installation['brand'] : array();
		foreach ( array( $brand, $installation ) as $record ) {
			if ( isset( $record['support_url'] ) && Brand::https_url( $record['support_url'] ) ) {
				return $record['support_url'];
			}
		}
		$provider = isset( $installation['provider'] ) ? (string) $installation['provider'] : '';
		return isset( self::PROVIDER_SUPPORT_URLS[ $provider ] ) ? self::PROVIDER_SUPPORT_URLS[ $provider ] : '';
	}

	/**
	 * The currencies the payment provider takes payments in, from the saved
	 * installation. KRW when the record has none: a store connected before
	 * OutlinePay sent the list behaves as it always did.
	 *
	 * @return string[] ISO codes, the provider's first choice first.
	 */
	public static function provider_currencies() {
		$installation = self::installation();
		$currencies   = array();
		if ( isset( $installation['currencies'] ) && is_array( $installation['currencies'] ) ) {
			foreach ( $installation['currencies'] as $currency ) {
				if ( is_string( $currency ) && preg_match( '/^[A-Z]{3}$/', $currency ) && ! in_array( $currency, $currencies, true ) ) {
					$currencies[] = $currency;
				}
			}
		}
		return $currencies ? $currencies : array( 'KRW' );
	}

	/**
	 * True when the payment provider takes payments in this currency.
	 *
	 * @param string $currency ISO code.
	 * @return bool
	 */
	public static function provider_takes( $currency ) {
		return in_array( strtoupper( (string) $currency ), self::provider_currencies(), true );
	}

	/**
	 * Digits after the decimal point for a currency.
	 *
	 * @param string $currency ISO code.
	 * @return int
	 */
	public static function minor_units( $currency ) {
		$currency = strtoupper( (string) $currency );
		return isset( self::MINOR_UNITS[ $currency ] ) ? self::MINOR_UNITS[ $currency ] : 2;
	}

	/**
	 * Filter on wc_get_price_decimals: while connected and selling in a
	 * currency the provider takes, prices show that currency's number of
	 * decimals, none for the won. The saved option is left as it is.
	 *
	 * @param int $decimals Decimals WooCommerce would use.
	 * @return int
	 */
	public static function price_decimals( $decimals ) {
		$currency = (string) get_woocommerce_currency();
		if ( ! array_key_exists( $currency, self::$price_decimals ) ) {
			// WooCommerce asks for every price shown: work it out once per request and currency.
			self::$price_decimals[ $currency ] = self::provider_takes( $currency ) && self::is_connected() ? self::minor_units( $currency ) : null;
		}
		return null === self::$price_decimals[ $currency ] ? $decimals : self::$price_decimals[ $currency ];
	}

	/**
	 * Drops price_decimals() answers, after the connection or the currency changed.
	 *
	 * @return void
	 */
	public static function forget_price_decimals() {
		self::$price_decimals = array();
	}

	/**
	 * The provider's name for the merchant, or "Your payment provider".
	 * The brand's name while connected (see Brand).
	 *
	 * @return string
	 */
	public static function provider_display_name() {
		if ( Brand::connected() ) {
			return Brand::site_name();
		}
		$installation = self::installation();
		$name         = isset( $installation['provider'] ) ? self::provider_name( (string) $installation['provider'] ) : '';
		return '' !== $name ? $name : __( 'Your payment provider', 'outlinepay-for-woocommerce' );
	}

	/**
	 * Sets the store currency to the provider's first currency, with that
	 * currency's number of decimals. Only on the merchant's click.
	 *
	 * @return string The currency set.
	 */
	public static function set_store_currency() {
		$currency = self::provider_currencies()[0];
		update_option( 'woocommerce_currency', $currency );
		update_option( 'woocommerce_price_num_decimals', self::minor_units( $currency ) );
		self::forget_price_decimals();
		return $currency;
	}

	/**
	 * True when the running WooCommerce shows one OutlinePay row on Settings >
	 * Payments: the card gateway carries the admin title, the others carry
	 * none and WooCommerce hides them.
	 *
	 * @param string|null $wc_version WooCommerce version, null for the running one.
	 * @return bool
	 */
	public static function collapse_payments_tab( $wc_version = null ) {
		if ( null === $wc_version ) {
			$wc_version = defined( 'WC_VERSION' ) ? WC_VERSION : '';
		}
		return '' !== (string) $wc_version && version_compare( (string) $wc_version, self::WC_HIDES_SHELL_GATEWAYS, '>=' );
	}

	/**
	 * Gateway id for a method key.
	 *
	 * @param string $method Method key.
	 * @return string
	 */
	public static function gateway_id( $method ) {
		return 'outlinepay_' . $method;
	}

	/**
	 * All gateway ids.
	 *
	 * @return string[]
	 */
	public static function gateway_ids() {
		return array_map( array( self::class, 'gateway_id' ), self::METHODS );
	}

	/**
	 * Method key for a gateway id, or null when it is not ours.
	 *
	 * @param string $gateway_id Gateway id.
	 * @return string|null
	 */
	public static function method_for_gateway( $gateway_id ) {
		$gateway_id = (string) $gateway_id;
		if ( 0 !== strpos( $gateway_id, 'outlinepay_' ) ) {
			return null;
		}
		$method = substr( $gateway_id, strlen( 'outlinepay_' ) );
		return in_array( $method, self::METHODS, true ) ? $method : null;
	}

	/**
	 * Whether the merchant shows the method at checkout (the gateway's enabled setting).
	 *
	 * @param string $method Method key.
	 * @return bool
	 */
	public static function shown( $method ) {
		$settings = get_option( 'woocommerce_' . self::gateway_id( $method ) . '_settings', array() );
		return ! is_array( $settings ) || ! isset( $settings['enabled'] ) || 'no' !== $settings['enabled'];
	}

	/**
	 * True when at least one method the server has enabled is shown at checkout.
	 * Falls back to checking all known methods only before the catalog has ever
	 * been fetched.
	 *
	 * @return bool
	 */
	public static function any_method_shown() {
		$methods = self::methods();
		if ( self::methods_fetched_at() > 0 || ! empty( $methods ) || ! empty( self::contracts() ) ) {
			foreach ( self::METHODS as $method ) {
				if ( self::method_enabled_by_server( $method ) && self::shown( $method ) ) {
					return true;
				}
			}
			return false;
		}
		foreach ( self::METHODS as $method ) {
			if ( self::shown( $method ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Shows or hides every OutlinePay method at checkout. Returns true when at
	 * least one method's stored setting changed.
	 *
	 * @param bool $shown Show them.
	 * @return bool
	 */
	public static function set_all_shown( $shown ) {
		$target  = $shown ? 'yes' : 'no';
		$changed = false;
		foreach ( self::METHODS as $method ) {
			$option   = 'woocommerce_' . self::gateway_id( $method ) . '_settings';
			$settings = get_option( $option, array() );
			$current  = is_array( $settings ) && isset( $settings['enabled'] ) ? $settings['enabled'] : null;
			if ( $current !== $target ) {
				$changed = true;
			}
			self::set_shown( $method, $shown );
		}
		return $changed;
	}

	/**
	 * Shows or hides a method at checkout by writing the gateway's enabled setting.
	 *
	 * @param string $method Method key.
	 * @param bool   $shown  Show it.
	 * @return void
	 */
	public static function set_shown( $method, $shown ) {
		$option   = 'woocommerce_' . self::gateway_id( $method ) . '_settings';
		$settings = get_option( $option, array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}
		$settings['enabled'] = $shown ? 'yes' : 'no';
		$previous            = self::$syncing_shown;
		self::$syncing_shown = true;
		try {
			update_option( $option, $settings );
		} finally {
			self::$syncing_shown = $previous;
		}
	}

	/**
	 * Filter on pre_update_option_woocommerce_outlinepay_card_settings.
	 * When WooCommerce's collapsed Settings > Payments row toggles the card
	 * gateway on or off, applies that toggle to every sibling OutlinePay method
	 * even when card's stored option already matched the target state.
	 *
	 * @param mixed $new_value New option value.
	 * @param mixed $old_value Previous option value.
	 * @return mixed Unmodified $new_value.
	 */
	public static function sync_collapsed_toggle( $new_value, $old_value = null ) {
		if ( self::$syncing_shown || ! self::collapse_payments_tab() || ! is_array( $new_value ) || ! isset( $new_value['enabled'] ) ) {
			return $new_value;
		}
		if ( ! in_array( $new_value['enabled'], array( 'yes', 'no' ), true ) ) {
			return $new_value;
		}
		$old_enabled = is_array( $old_value ) && isset( $old_value['enabled'] ) ? $old_value['enabled'] : null;
		$any_enabled = self::any_method_shown() ? 'yes' : 'no';
		if ( $new_value['enabled'] === $old_enabled && $new_value['enabled'] === $any_enabled ) {
			return $new_value;
		}
		$shown = 'yes' === $new_value['enabled'];
		foreach ( self::METHODS as $method ) {
			if ( 'card' === $method ) {
				continue;
			}
			self::set_shown( $method, $shown );
		}
		return $new_value;
	}

	/**
	 * Action on add_option_woocommerce_outlinepay_card_settings for direct
	 * add_option() callers.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  Option value.
	 * @return void
	 */
	public static function sync_collapsed_toggle_added( $option, $value ) {
		unset( $option );
		self::sync_collapsed_toggle( $value, null );
	}

	/**
	 * Host versions as the server wants them: short strings under known keys.
	 *
	 * @return array
	 */
	public static function platform_versions() {
		$versions = array(
			'php'         => PHP_VERSION,
			'wordpress'   => (string) get_bloginfo( 'version' ),
			'woocommerce' => defined( 'WC_VERSION' ) ? WC_VERSION : '',
			'plugin'      => OUTLINEPAY_VERSION,
		);
		foreach ( $versions as $key => $value ) {
			$versions[ $key ] = substr( (string) $value, 0, 50 );
		}
		return $versions;
	}

	/**
	 * Callback URL sent on connect.
	 *
	 * @return string
	 */
	public static function callback_url() {
		return rest_url( 'outlinepay/v1/callback' );
	}
}

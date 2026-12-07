<?php
/**
 * HTTP client for the OutlinePay plugin API.
 *
 * @package OutlinePay\WooCommerce
 */

namespace OutlinePay\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * One method per endpoint. Every call returns the decoded JSON object or throws Api_Error.
 */
class Api_Client {

	const DEFAULT_BASE  = 'https://api.outlinepay.com/plugin/v1';
	const TIMEOUT       = 20;
	const SHORT_TIMEOUT = 5;

	/**
	 * Sends one request. Receives ( method, url, headers, body|null, timeout ) and
	 * returns array( 'status' => int, 'body' => string ), or throws Api_Error on a
	 * network failure.
	 *
	 * @var callable
	 */
	private $transport;

	/**
	 * Returns the store token, or null when not connected.
	 *
	 * @var callable
	 */
	private $token_provider;

	/**
	 * API base URL without a trailing slash.
	 *
	 * @var string
	 */
	private $base;

	/**
	 * Seconds to wait for an answer.
	 *
	 * @var int
	 */
	private $timeout = self::TIMEOUT;

	/**
	 * Constructor.
	 *
	 * @param callable|null $token_provider Returns the store token or null.
	 * @param callable|null $transport      Test seam; defaults to wp_remote_request.
	 * @param string|null   $base           API base; defaults to OUTLINEPAY_API_BASE or production.
	 */
	public function __construct( $token_provider = null, $transport = null, $base = null ) {
		$this->token_provider = $token_provider ? $token_provider : array( Credentials::class, 'token' );
		$this->transport      = $transport ? $transport : array( self::class, 'wp_transport' );
		$this->base           = rtrim( null !== $base ? $base : self::configured_base(), '/' );
	}

	/**
	 * A copy of this client that waits at most $seconds per request. For calls
	 * made inside another gateway's checkout, where a slow answer holds the shopper.
	 *
	 * @param int $seconds Timeout.
	 * @return Api_Client
	 */
	public function with_timeout( $seconds ) {
		$copy          = clone $this;
		$copy->timeout = max( 1, (int) $seconds );
		return $copy;
	}

	/**
	 * Seconds this client waits per request.
	 *
	 * @return int
	 */
	public function timeout() {
		return $this->timeout;
	}

	/**
	 * The API base: OUTLINEPAY_API_BASE from wp-config when set to an http(s) URL,
	 * production otherwise.
	 *
	 * @return string
	 */
	public static function configured_base() {
		if ( defined( 'OUTLINEPAY_API_BASE' ) && is_string( OUTLINEPAY_API_BASE ) && preg_match( '#^https?://#i', OUTLINEPAY_API_BASE ) ) {
			return OUTLINEPAY_API_BASE;
		}
		return self::DEFAULT_BASE;
	}

	/**
	 * POST /connect. Unauthenticated: the connect code is the credential.
	 *
	 * @param string $connect_code      Code from the payment provider.
	 * @param string $site_url          Store home URL.
	 * @param string $callback_url      REST callback URL.
	 * @param array  $platform_versions php, WordPress, woocommerce, plugin.
	 * @return array Installation including token and signing_secret.
	 * @throws Api_Error On any refusal.
	 */
	public function connect( $connect_code, $site_url, $callback_url, array $platform_versions ) {
		return $this->request(
			'POST',
			'/connect',
			array(
				'connect_code'      => $connect_code,
				'site_url'          => $site_url,
				'callback_url'      => $callback_url,
				'platform_versions' => $platform_versions,
			),
			false
		);
	}

	/**
	 * GET /installation.
	 *
	 * @return array
	 * @throws Api_Error On any refusal.
	 */
	public function get_installation() {
		return $this->request( 'GET', '/installation' );
	}

	/**
	 * PATCH /installation.
	 *
	 * @param array $fields callback_url and/or platform_versions.
	 * @return array
	 * @throws Api_Error On any refusal.
	 */
	public function update_installation( array $fields ) {
		return $this->request( 'PATCH', '/installation', $fields );
	}

	/**
	 * DELETE /installation: disconnect this store.
	 *
	 * @return array
	 * @throws Api_Error On any refusal.
	 */
	public function disconnect() {
		return $this->request( 'DELETE', '/installation' );
	}

	/**
	 * GET /methods, the flat list only.
	 *
	 * @return array List of array( 'method' => ..., 'label_ko' => ... ).
	 * @throws Api_Error On any refusal.
	 */
	public function get_methods() {
		$catalog = $this->get_method_catalog();
		return $catalog['methods'];
	}

	/**
	 * GET /methods, the flat list and the methods grouped by contract.
	 *
	 * @return array array( 'methods' => list, 'contracts' => list|null ). Contracts
	 *               is null when the server sent none (a server older than 0.7.0).
	 * @throws Api_Error On any refusal.
	 */
	public function get_method_catalog() {
		$response = $this->request( 'GET', '/methods' );
		$methods  = array();
		$data     = isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : array();
		foreach ( $data as $row ) {
			if ( is_array( $row ) && isset( $row['method'] ) && is_string( $row['method'] ) ) {
				$methods[] = array(
					'method'   => $row['method'],
					'label_ko' => isset( $row['label_ko'] ) && is_string( $row['label_ko'] ) ? $row['label_ko'] : '',
				);
			}
		}
		return array(
			'methods'   => $methods,
			'contracts' => isset( $response['contracts'] ) && is_array( $response['contracts'] ) ? self::parse_contracts( $response['contracts'] ) : null,
		);
	}

	/**
	 * The contracts of a /methods answer, keeping only what this plugin can
	 * use: a contract needs a positive contract_type and a pg with a method,
	 * a pg needs a string name, a method must be one of Settings::METHODS.
	 * Repeats of a contract, a pg or a method keep the first.
	 *
	 * @param mixed $raw The contracts value.
	 * @return array List of array( 'contract_type' => int, 'label' => string, 'label_ko' => string, 'description' => string, 'description_ko' => string, 'pgs' => list of array( 'pg' => string, 'pg_name' => string, 'pg_name_ko' => string, 'methods' => list ) ).
	 */
	public static function parse_contracts( $raw ) {
		$contracts = array();
		if ( ! is_array( $raw ) ) {
			return $contracts;
		}
		$seen = array();
		foreach ( $raw as $contract ) {
			if ( ! is_array( $contract ) || ! isset( $contract['contract_type'] ) ) {
				continue;
			}
			$type = $contract['contract_type'];
			if ( is_string( $type ) && ctype_digit( $type ) ) {
				$type = (int) $type;
			}
			if ( ! is_int( $type ) || $type <= 0 || isset( $seen[ $type ] ) ) {
				continue;
			}
			$pgs     = array();
			$raw_pgs = isset( $contract['pgs'] ) && is_array( $contract['pgs'] ) ? $contract['pgs'] : array();
			foreach ( $raw_pgs as $pg ) {
				if ( ! is_array( $pg ) || ! isset( $pg['pg'] ) || ! is_string( $pg['pg'] ) || isset( $pgs[ $pg['pg'] ] ) ) {
					continue;
				}
				$methods     = array();
				$raw_methods = isset( $pg['methods'] ) && is_array( $pg['methods'] ) ? $pg['methods'] : array();
				foreach ( $raw_methods as $row ) {
					if ( ! is_array( $row ) || ! isset( $row['method'] ) || ! is_string( $row['method'] ) || ! in_array( $row['method'], Settings::METHODS, true ) || isset( $methods[ $row['method'] ] ) ) {
						continue;
					}
					$methods[ $row['method'] ] = array(
						'method'   => $row['method'],
						'label_ko' => isset( $row['label_ko'] ) && is_string( $row['label_ko'] ) ? $row['label_ko'] : '',
					);
				}
				if ( $methods ) {
					$pgs[ $pg['pg'] ] = array(
						'pg'         => $pg['pg'],
						'pg_name'    => isset( $pg['pg_name'] ) && is_string( $pg['pg_name'] ) ? $pg['pg_name'] : '',
						'pg_name_ko' => isset( $pg['pg_name_ko'] ) && is_string( $pg['pg_name_ko'] ) ? $pg['pg_name_ko'] : '',
						'methods'    => array_values( $methods ),
					);
				}
			}
			if ( ! $pgs ) {
				continue;
			}
			$seen[ $type ] = true;
			$contracts[]   = array(
				'contract_type'  => $type,
				'label'          => isset( $contract['label'] ) && is_string( $contract['label'] ) ? $contract['label'] : '',
				'label_ko'       => isset( $contract['label_ko'] ) && is_string( $contract['label_ko'] ) ? $contract['label_ko'] : '',
				'description'    => isset( $contract['description'] ) && is_string( $contract['description'] ) ? $contract['description'] : '',
				'description_ko' => isset( $contract['description_ko'] ) && is_string( $contract['description_ko'] ) ? $contract['description_ko'] : '',
				'pgs'            => array_values( $pgs ),
			);
		}
		return $contracts;
	}

	/**
	 * POST /payments: one pay click.
	 *
	 * @param array $fields order_id, order_number, amount, currency, payment_method, return_url, buyer.
	 * @return array Payment including redirect_url.
	 * @throws Api_Error On any refusal; 409 refusals carry the payment.
	 */
	public function create_payment( array $fields ) {
		return $this->request( 'POST', '/payments', $fields );
	}

	/**
	 * GET /payments/:id.
	 *
	 * @param string $payment_id Payment id (ppay_...).
	 * @return array
	 * @throws Api_Error On any refusal.
	 */
	public function get_payment( $payment_id ) {
		return $this->request( 'GET', '/payments/' . self::path_id( $payment_id ) );
	}

	/**
	 * GET /payments?order_id=: every attempt for an order, newest first.
	 *
	 * @param int|string $order_id WooCommerce order id.
	 * @return array List of payments.
	 * @throws Api_Error On any refusal.
	 */
	public function list_payments( $order_id ) {
		$response = $this->request( 'GET', '/payments?order_id=' . rawurlencode( (string) $order_id ) );
		$list     = isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : array();
		return array_values( array_filter( $list, 'is_array' ) );
	}

	/**
	 * POST /payments/:id/expire.
	 *
	 * @param string $payment_id Payment id.
	 * @return array The payment after expiry (it may come back paid).
	 * @throws Api_Error On any refusal.
	 */
	public function expire_payment( $payment_id ) {
		return $this->request( 'POST', '/payments/' . self::path_id( $payment_id ) . '/expire' );
	}

	/**
	 * POST /payments/:id/refunds: refunds part or all of a paid payment.
	 *
	 * The server is the authority on what can be refunded. It answers 200 with
	 * the refund whenever one was saved, whatever the provider said, and a
	 * refusal (nothing moved) otherwise.
	 *
	 * @param string $payment_id   Payment id (ppay_...).
	 * @param int    $amount       Whole KRW, sent as a JSON number.
	 * @param string $refund_id    This store's own id for the refund. The idempotency key.
	 * @param string $requested_by store or shopper.
	 * @return array The refund (pref_...).
	 * @throws Api_Error On any refusal.
	 */
	public function create_refund( $payment_id, $amount, $refund_id, $requested_by = 'store' ) {
		return $this->request(
			'POST',
			'/payments/' . self::path_id( $payment_id ) . '/refunds',
			array(
				'amount'       => (int) $amount,
				'refund_id'    => (string) $refund_id,
				'requested_by' => 'shopper' === $requested_by ? 'shopper' : 'store',
			)
		);
	}

	/**
	 * GET /refunds/:id.
	 *
	 * @param string $refund_id Refund id (pref_...).
	 * @return array
	 * @throws Api_Error On any refusal.
	 */
	public function get_refund( $refund_id ) {
		if ( ! self::valid_refund_id( $refund_id ) ) {
			throw new Api_Error( 0, 'invalid_refund_id', 'Malformed refund id.' );
		}
		return $this->request( 'GET', '/refunds/' . $refund_id );
	}

	/**
	 * POST /self_checks: one self-check run. The server adds its own checks
	 * (including a signed test call to this store's callback) and answers the
	 * whole run.
	 *
	 * @param string $trigger page or daily.
	 * @param array  $checks  List of array( code, ok, side, detail? ).
	 * @return array The run: id (chk_...), failed_count, worst_side, checks.
	 * @throws Api_Error On any refusal; 429 with rate_limited when a run happened in the last minute.
	 */
	public function create_self_check( $trigger, array $checks ) {
		return $this->request(
			'POST',
			'/self_checks',
			array(
				'trigger' => (string) $trigger,
				'checks'  => $checks,
			)
		);
	}

	/**
	 * True for a payment id we are willing to put in a URL path.
	 *
	 * @param mixed $payment_id Candidate.
	 * @return bool
	 */
	public static function valid_payment_id( $payment_id ) {
		return is_string( $payment_id ) && 1 === preg_match( '/^ppay_[A-Za-z0-9]{1,64}$/', $payment_id );
	}

	/**
	 * True for a refund id we are willing to put in a URL path.
	 *
	 * @param mixed $refund_id Candidate.
	 * @return bool
	 */
	public static function valid_refund_id( $refund_id ) {
		return is_string( $refund_id ) && 1 === preg_match( '/^pref_[A-Za-z0-9]{1,64}$/', $refund_id );
	}

	/**
	 * Validates a payment id for a path segment.
	 *
	 * @param mixed $payment_id Candidate.
	 * @return string
	 * @throws Api_Error When the id is malformed.
	 */
	private static function path_id( $payment_id ) {
		if ( ! self::valid_payment_id( $payment_id ) ) {
			throw new Api_Error( 0, 'invalid_payment_id', 'Malformed payment id.' );
		}
		return $payment_id;
	}

	/**
	 * Sends a request and maps the answer.
	 *
	 * @param string     $method HTTP method.
	 * @param string     $path   Path under the base.
	 * @param array|null $body   JSON body.
	 * @param bool       $auth   Whether to send the store token.
	 * @return array
	 * @throws Api_Error On any non-2xx answer or network failure.
	 */
	public function request( $method, $path, $body = null, $auth = true ) {
		$operation = strtolower( $method ) . ' ' . preg_replace( '#/(ppay|pref)_[A-Za-z0-9]+#', '/:id', strtok( $path, '?' ) );
		$headers   = array(
			'Accept'     => 'application/json',
			'User-Agent' => 'OutlinePay-WooCommerce/' . ( defined( 'OUTLINEPAY_VERSION' ) ? OUTLINEPAY_VERSION : '0' ),
		);
		if ( null !== $body ) {
			$headers['Content-Type'] = 'application/json';
		}
		if ( $auth ) {
			$token = call_user_func( $this->token_provider );
			if ( ! is_string( $token ) || '' === $token ) {
				throw new Api_Error( 0, 'not_connected', 'This store is not connected to OutlinePay.' );
			}
			$headers['Authorization'] = 'Bearer ' . $token;
		}

		$encoded = null;
		if ( null !== $body ) {
			$encoded = function_exists( 'wp_json_encode' ) ? wp_json_encode( $body ) : json_encode( $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- fallback for unit tests only.
		}

		try {
			$response = call_user_func( $this->transport, $method, $this->base . $path, $headers, $encoded, $this->timeout );
		} catch ( Api_Error $error ) {
			Logger::warning( 'API network failure on ' . $operation, array( 'code' => $error->get_error_code() ) );
			throw $error;
		}

		$status  = isset( $response['status'] ) ? (int) $response['status'] : 0;
		$raw     = isset( $response['body'] ) ? (string) $response['body'] : '';
		$decoded = json_decode( $raw, true );

		if ( $status >= 200 && $status < 300 ) {
			if ( ! is_array( $decoded ) ) {
				Logger::warning( 'API answer unreadable on ' . $operation, array( 'http_status' => $status ) );
				throw new Api_Error( $status, 'invalid_response', 'The OutlinePay answer could not be read.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- never output; callers map codes to fixed notices.
			}
			return $decoded;
		}

		$envelope = is_array( $decoded ) && isset( $decoded['error'] ) && is_array( $decoded['error'] ) ? $decoded['error'] : array();
		$code     = isset( $envelope['code'] ) && is_string( $envelope['code'] ) ? $envelope['code'] : 'http_' . $status;
		$details  = array();
		if ( isset( $envelope['details'] ) && is_array( $envelope['details'] ) ) {
			foreach ( $envelope['details'] as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$entry = array();
				if ( isset( $item['param'] ) && is_string( $item['param'] ) ) {
					$entry['param'] = $item['param'];
				}
				if ( isset( $item['message'] ) && is_string( $item['message'] ) ) {
					$entry['message'] = $item['message'];
				}
				if ( ! empty( $entry ) ) {
					$details[] = $entry;
				}
			}
		}
		$message = isset( $details[0]['message'] ) ? $details[0]['message'] : ( isset( $envelope['message'] ) && is_string( $envelope['message'] ) ? $envelope['message'] : '' );
		$param   = isset( $details[0]['param'] ) ? $details[0]['param'] : ( isset( $envelope['param'] ) && is_string( $envelope['param'] ) ? $envelope['param'] : null );
		$payment = is_array( $decoded ) && isset( $decoded['payment'] ) && is_array( $decoded['payment'] ) ? $decoded['payment'] : null;

		Logger::warning(
			'API error on ' . $operation,
			array(
				'http_status' => $status,
				'code'        => $code,
				'payment_id'  => $payment && isset( $payment['id'] ) ? $payment['id'] : null,
			)
		);

		if ( 401 === $status && $auth && function_exists( 'do_action' ) ) {
			do_action( 'outlinepay_token_rejected' );
		}

		throw new Api_Error( $status, $code, $message, $param, $payment, $details ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- never output; callers map codes to fixed notices.
	}

	/**
	 * Default transport over the WordPress HTTP API.
	 *
	 * @param string      $method  HTTP method.
	 * @param string      $url     Full URL.
	 * @param array       $headers Headers.
	 * @param string|null $body    Encoded body.
	 * @param int         $timeout Seconds.
	 * @return array
	 * @throws Api_Error On a network failure.
	 */
	public static function wp_transport( $method, $url, array $headers, $body, $timeout ) {
		$args = array(
			'method'      => $method,
			'headers'     => $headers,
			'timeout'     => $timeout,
			'redirection' => 0,
			'user-agent'  => $headers['User-Agent'],
		);
		if ( null !== $body ) {
			$args['body'] = $body;
		}
		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			throw new Api_Error( 0, 'network_error', 'OutlinePay could not be reached.' );
		}
		return array(
			'status' => (int) wp_remote_retrieve_response_code( $response ),
			'body'   => (string) wp_remote_retrieve_body( $response ),
		);
	}
}

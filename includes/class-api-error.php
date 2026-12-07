<?php
/**
 * An error answer from the OutlinePay plugin API, or a network failure.
 *
 * @package OutlinePay\WooCommerce
 */

namespace OutlinePay\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Carries the HTTP status, the error code and, for 409 refusals, the payment.
 */
class Api_Error extends \Exception {

	/**
	 * HTTP status, or 0 for a network failure.
	 *
	 * @var int
	 */
	private $http_status;

	/**
	 * Error code from the envelope, e.g. order_already_paid.
	 *
	 * @var string
	 */
	private $error_code;

	/**
	 * Parameter the error names, if any.
	 *
	 * @var string|null
	 */
	private $param;

	/**
	 * Normalized detail entries from error.details[], if any.
	 *
	 * @var array
	 */
	private $details;

	/**
	 * Payment carried by a 409 refusal, if any.
	 *
	 * @var array|null
	 */
	private $payment;

	/**
	 * Constructor.
	 *
	 * @param int         $http_status HTTP status or 0.
	 * @param string      $error_code  Error code.
	 * @param string      $message     Server message (never logged).
	 * @param string|null $param       Named parameter.
	 * @param array|null  $payment     Payment from a refusal.
	 * @param array       $details     Normalized detail entries from error.details[].
	 */
	public function __construct( $http_status, $error_code, $message = '', $param = null, $payment = null, array $details = array() ) {
		$this->details = $details;
		if ( '' === (string) $message && isset( $details[0]['message'] ) && is_string( $details[0]['message'] ) ) {
			$message = $details[0]['message'];
		}
		if ( null === $param && isset( $details[0]['param'] ) && is_string( $details[0]['param'] ) ) {
			$param = $details[0]['param'];
		}
		parent::__construct( (string) $message );
		$this->http_status = (int) $http_status;
		$this->error_code  = (string) $error_code;
		$this->param       = $param;
		$this->payment     = is_array( $payment ) ? $payment : null;
	}

	/**
	 * HTTP status, 0 for a network failure.
	 *
	 * @return int
	 */
	public function get_http_status() {
		return $this->http_status;
	}

	/**
	 * Error code.
	 *
	 * @return string
	 */
	public function get_error_code() {
		return $this->error_code;
	}

	/**
	 * Parameter name.
	 *
	 * @return string|null
	 */
	public function get_param() {
		return $this->param;
	}

	/**
	 * Normalized detail entries from error.details[].
	 *
	 * @return array
	 */
	public function get_details() {
		return $this->details;
	}

	/**
	 * True when any detail entry (or the direct param) names $name.
	 *
	 * @param string $name Parameter name.
	 * @return bool
	 */
	public function has_param( $name ) {
		if ( ! is_string( $name ) || '' === $name ) {
			return false;
		}
		if ( $this->param === $name ) {
			return true;
		}
		foreach ( $this->details as $entry ) {
			if ( isset( $entry['param'] ) && $entry['param'] === $name ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Payment carried by a refusal.
	 *
	 * @return array|null
	 */
	public function get_payment() {
		return $this->payment;
	}

	/**
	 * True when retrying later may succeed (network, rate limit, provider trouble).
	 *
	 * @return bool
	 */
	public function is_transient() {
		return 0 === $this->http_status || 429 === $this->http_status || $this->http_status >= 500;
	}
}

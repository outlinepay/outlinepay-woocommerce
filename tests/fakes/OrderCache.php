<?php
namespace Automattic\WooCommerce\Caches;

/**
 * A minimal stand-in for WooCommerce HPOS OrderCache.
 */
class OrderCache {
	/** @var array */
	public $removed = array();

	public function remove( $order_id ) {
		$this->removed[] = $order_id;
	}
}

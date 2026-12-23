<?php
/**
 * The Store API classes PHPStan can't see (WooCommerce has no stubs here, no new dependency).
 *
 * @package Performant\CustomerPortal
 */

namespace Automattic\WooCommerce\StoreApi\Exceptions;

/**
 * The Store API's route exception.
 */
class RouteException extends \Exception { // phpcs:ignore
	public function __construct( string $error_code, string $message, int $http_status_code = 400 ) {
		parent::__construct( $message, $http_status_code );
	}
}

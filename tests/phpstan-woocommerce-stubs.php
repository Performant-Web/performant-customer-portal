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

namespace Automattic\WooCommerce\Blocks\Integrations;

/**
 * The Checkout block's integration contract.
 */
interface IntegrationInterface { // phpcs:ignore
	public function get_name();
	public function initialize();
	public function get_script_handles();
	public function get_editor_script_handles();
	public function get_script_data();
}

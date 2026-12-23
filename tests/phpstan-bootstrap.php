<?php
/**
 * Constants PHPStan can't see (defined by WordPress at runtime).
 *
 * @package Performant\CustomerPortal
 */

define( 'WP_UNINSTALL_PLUGIN', 'performant-customer-portal-for-woocommerce/performant-customer-portal-for-woocommerce.php' );

/**
 * The few WC_Order methods we call; WooCommerce has no stubs here (no new dependency).
 */
class WC_Order { // phpcs:ignore
	public function get_id(): int {
		return 0;
	}
	public function get_status(): string {
		return '';
	}
	public function get_customer_id(): int {
		return 0;
	}
	/**
	 * @return array<string,mixed>
	 */
	public function get_changes(): array {
		return array();
	}
	public function get_date_created(): ?\DateTimeInterface {
		return null;
	}
}


<?php
/**
 * Public functions for developers (SPEC §9 "Hooks for developers").
 *
 * @package Performant\CustomerPortal
 */

use Performant\CustomerPortal\OrderLinks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'perfportal_get_order_site' ) ) {
	/**
	 * The job site of an order, for invoices and exports. Null unless the link, the job site and the order's
	 * own customer agree (the three-way check); a link whose job site row is gone counts as no link.
	 *
	 * @param int $order_id Order id.
	 * @return array<string,mixed>|null The job site row.
	 */
	function perfportal_get_order_site( int $order_id ): ?array {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return null;
		}
		$order = wc_get_order( $order_id );
		return $order instanceof WC_Order ? OrderLinks::site_for_order( $order ) : null;
	}
}

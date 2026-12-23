<?php
/**
 * The job site page in My Account: its details and actions (SPEC §8 F1, F2). Its orders table is F2's.
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Account;

use Performant\CustomerPortal\OrderLinks;

/**
 * Draws one job site, already loaded for the current customer by Endpoint.
 */
final class SiteOrdersPage {

	/**
	 * Draw the job site page.
	 *
	 * @param array<string,mixed> $route  The route from Endpoint, with the customer's job site.
	 * @param string              $notice A notice above the details, e.g. on the edit route of an archived job site.
	 */
	public static function render( array $route, string $notice = '' ): void {
		if ( ! isset( $route['site'] ) || ! is_array( $route['site'] ) ) {
			return;
		}
		$site   = $route['site'];
		$page   = max( 1, (int) ( $route['orders_page'] ?? 1 ) );
		$listed = OrderLinks::order_ids_for_site( get_current_user_id(), (int) $site['id'], $page );
		SitesPage::template(
			'job-site.php',
			array(
				'site'         => $site,
				'has_links'    => $listed['any'] > 0,
				'orders'       => self::orders( $listed['ids'], get_current_user_id() ),
				'orders_page'  => $page,
				'orders_pages' => max( 1, (int) ceil( $listed['total'] / OrderLinks::PER_PAGE ) ),
				'notice'       => $notice,
				'address'      => self::address( $site ),
				'nonce'        => wp_create_nonce( SitesPage::NONCE ),
			)
		);
	}

	/**
	 * The job site's address in the country's format, as WooCommerce writes it (HTML with line breaks).
	 *
	 * @param array<string,mixed> $site The job site.
	 */
	private static function address( array $site ): string {
		$parts = array();
		foreach ( array( 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' ) as $column ) {
			$parts[ $column ] = (string) ( $site[ $column ] ?? '' );
		}
		return (string) WC()->countries->get_formatted_address( $parts );
	}

	/**
	 * The rows of the orders table. An order is left out unless it is a real order of this customer.
	 *
	 * @param int[] $ids         Order ids from the link table.
	 * @param int   $customer_id The customer.
	 * @return array<int,array<string,string>>
	 */
	private static function orders( array $ids, int $customer_id ): array {
		$rows = array();
		foreach ( $ids as $id ) {
			$order = wc_get_order( $id );
			if ( ! $order instanceof \WC_Order || (int) $order->get_customer_id() !== $customer_id ) {
				continue;
			}
			$rows[] = array(
				'number' => '#' . $order->get_order_number(), // @phpstan-ignore method.notFound
				'url'    => $order->get_view_order_url(), // @phpstan-ignore method.notFound
				'date'   => (string) wc_format_datetime( $order->get_date_created() ),
				'status' => wc_get_order_status_name( $order->get_status() ),
				'total'  => $order->get_formatted_order_total(), // @phpstan-ignore method.notFound
			);
		}
		return $rows;
	}
}

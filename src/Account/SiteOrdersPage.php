<?php
/**
 * The job site page in My Account: its details and actions (SPEC §8 F1, F2). Its orders table comes with F2.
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
		$site = $route['site'];
		SitesPage::template(
			'job-site.php',
			array(
				'site'      => $site,
				'has_links' => OrderLinks::has_links( (int) $site['id'] ),
				'notice'    => $notice,
				'address'   => self::address( $site ),
				'nonce'     => wp_create_nonce( SitesPage::NONCE ),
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
}

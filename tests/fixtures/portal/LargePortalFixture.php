<?php
/**
 * The large product fixture of the portal lab (SPEC §12), for the nightly budgets.
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests;

use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\OrderLinks;

/**
 * One customer with 200 job sites and 2,000 linked orders on one of them, and 1,000 job sites across 50 customers.
 * Dev and test only: tests/ never ships. Orders are made here because the factory's 20,000-order base fixture is not
 * provided by bin/dev; they are the only orders there are.
 */
final class LargePortalFixture {

	const OPTION    = 'perfportal_large_fixture';
	const SITES     = 200;
	const ORDERS    = 2000;
	const CUSTOMERS = 50;
	const PER_CUST  = 20;

	/**
	 * Make everything and remember the ids for destroy().
	 *
	 * @return array{big:int, big_site:int, big_sites:int[], customers:int[], orders:int[]}
	 */
	public static function create(): array {
		self::destroy();
		$big       = self::user( 'largecustomer' );
		$big_sites = self::sites( $big, self::SITES, 'Big site' );
		$ids       = array(
			'big'       => $big,
			'big_site'  => $big_sites[0],
			'big_sites' => $big_sites,
			'customers' => array(),
			'orders'    => array(),
		);
		update_option( self::OPTION, $ids, false );
		for ( $i = 1; $i <= self::CUSTOMERS; $i++ ) {
			$id                  = self::user( 'largecustomer' . $i );
			$ids['customers'][]  = $id;
			self::sites( $id, self::PER_CUST, 'Site' );
			update_option( self::OPTION, $ids, false );
		}
		$ids['orders'] = self::orders( $big, $ids['big_site'] );
		update_option( self::OPTION, $ids, false );
		return $ids;
	}

	/**
	 * Remove what create() made. Safe to call when nothing is there.
	 */
	public static function destroy(): void {
		$ids = get_option( self::OPTION );
		if ( ! is_array( $ids ) ) {
			return;
		}
		global $wpdb;
		foreach ( array_map( 'intval', (array) ( $ids['orders'] ?? array() ) ) as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( $order ) {
				$order->delete( true );
			}
		}
		$users = array_map( 'intval', array_merge( array( $ids['big'] ?? 0 ), (array) ( $ids['customers'] ?? array() ) ) );
		foreach ( array_filter( $users ) as $user_id ) {
			$wpdb->delete( Lifecycle::sites_table(), array( 'customer_id' => $user_id ) ); // phpcs:ignore WordPress.DB
			$wpdb->delete( Lifecycle::links_table(), array( 'customer_id' => $user_id ) ); // phpcs:ignore WordPress.DB
			self::delete_user( $user_id );
		}
		delete_option( self::OPTION );
	}

	/**
	 * Delete a user; on a network the user itself is global.
	 *
	 * @param int $user_id User id.
	 */
	private static function delete_user( int $user_id ): void {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		if ( is_multisite() ) {
			require_once ABSPATH . 'wp-admin/includes/ms.php';
			wpmu_delete_user( $user_id );
			return;
		}
		wp_delete_user( $user_id );
	}

	/**
	 * One customer.
	 *
	 * @param string $login Login.
	 */
	private static function user( string $login ): int {
		$old = get_user_by( 'login', $login );
		if ( $old ) {
			self::delete_user( (int) $old->ID );
		}
		$id = wp_insert_user(
			array(
				'user_login' => $login,
				'user_pass'  => 'password',
				'user_email' => $login . '@example.test',
				'role'       => 'customer',
			)
		);
		if ( is_wp_error( $id ) ) {
			throw new \RuntimeException( 'Large fixture user ' . $login . ': ' . $id->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		return (int) $id;
	}

	/**
	 * Active job sites for a customer, in one prepared INSERT.
	 *
	 * @param int    $customer_id Customer.
	 * @param int    $count       How many.
	 * @param string $prefix      Name prefix.
	 * @return int[] The new ids.
	 */
	private static function sites( int $customer_id, int $count, string $prefix ): array {
		global $wpdb;
		$table = Lifecycle::sites_table();
		$now   = gmdate( 'Y-m-d H:i:s' );
		$rows  = array();
		for ( $n = 1; $n <= $count; $n++ ) {
			$rows[] = $wpdb->prepare( "(%d, 'active', %s, '', '', %s, '', 'Toronto', 'ON', 'M4C 1A1', 'CA', %s, %s)", $customer_id, sprintf( '%s %03d', $prefix, $n ), $n . ' Oak St', $now, $now );
		}
		$wpdb->query( "INSERT INTO `{$table}` (customer_id, status, name, reference, company, address_1, address_2, city, state, postcode, country, created_gmt, updated_gmt) VALUES " . implode( ',', $rows ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table name, rows prepared above.
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM `{$table}` WHERE customer_id = %d ORDER BY name ASC", $customer_id ) ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table name.
	}

	/**
	 * The orders, all linked to one job site.
	 *
	 * @param int $customer_id Customer.
	 * @param int $site_id     Job site.
	 * @return int[] Order ids.
	 */
	private static function orders( int $customer_id, int $site_id ): array {
		global $wpdb;
		$links = Lifecycle::links_table();
		$ids   = array();
		$rows  = array();
		for ( $n = 0; $n < self::ORDERS; $n++ ) {
			$order = wc_create_order(
				array(
					'customer_id' => $customer_id,
					'status'      => 'completed',
				)
			);
			if ( ! $order instanceof \WC_Order ) {
				throw new \RuntimeException( 'Large fixture: an order could not be made.' );
			}
			$ids[]  = $order->get_id();
			$rows[] = $wpdb->prepare( '(%d, %d, %d, %s, %s)', $order->get_id(), $site_id, $customer_id, 'completed', OrderLinks::created_gmt( $order ) );
		}
		foreach ( array_chunk( $rows, 500 ) as $chunk ) {
			$wpdb->query( "INSERT INTO `{$links}` (order_id, site_id, customer_id, status, created_gmt) VALUES " . implode( ',', $chunk ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table name, rows prepared above.
		}
		return $ids;
	}
}

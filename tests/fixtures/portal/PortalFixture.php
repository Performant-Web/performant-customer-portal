<?php
/**
 * The product fixture of the portal lab (SPEC §12), shared by PHPUnit and the Playwright specs.
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests;

use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\SiteRepository;
use WC_Order;
use WC_Product_Simple;
use WC_Product_Variable;
use WC_Product_Variation;
use WC_Tax;

/**
 * Customers alice and bob, shop manager sam, an administrator, two products, taxes on, job sites and orders.
 * Dev and test only: tests/ never ships.
 */
final class PortalFixture {

	const OPTION   = 'perfportal_lab_fixture';
	const PASSWORD = 'password';

	/**
	 * Make everything and remember the ids for destroy().
	 *
	 * @return array<string,mixed> Ids by name: users, sites, products, orders, tax_rate.
	 */
	public static function create(): array {
		self::destroy();
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$ids          = array(
			'users' => array(),
			'sites' => array(),
		);
		$ids['users'] = array(
			'alice' => self::user( 'alice', 'customer' ),
			'bob'   => self::user( 'bob', 'customer' ),
			'sam'   => self::user( 'sam', 'shop_manager' ),
			'admin' => self::user( 'portaladmin', 'administrator' ),
		);
		$ids['sites'] = self::sites( $ids['users'] );
		$ids['tax']   = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country' => 'CA',
				'tax_rate'         => '13.0000',
				'tax_rate_name'    => 'HST',
				'tax_rate_order'   => 1,
			)
		);
		$ids['products'] = self::products();
		$ids['orders']   = self::orders( $ids );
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
		foreach ( (array) ( $ids['orders'] ?? array() ) as $order_ids ) {
			foreach ( (array) $order_ids as $order_id ) {
				$order = wc_get_order( $order_id );
				if ( $order ) {
					$order->delete( true );
				}
			}
		}
		$user_ids = array_map( 'intval', (array) ( $ids['users'] ?? array() ) );
		foreach ( $user_ids as $user_id ) {
			$wpdb->delete( Lifecycle::sites_table(), array( 'customer_id' => $user_id ) ); // phpcs:ignore WordPress.DB
			$wpdb->delete( Lifecycle::links_table(), array( 'customer_id' => $user_id ) ); // phpcs:ignore WordPress.DB
		}
		foreach ( (array) ( $ids['products'] ?? array() ) as $product_id ) {
			$product = wc_get_product( $product_id );
			if ( $product ) {
				$product->delete( true );
			}
		}
		if ( ! empty( $ids['tax'] ) ) {
			WC_Tax::_delete_tax_rate( (int) $ids['tax'] );
		}
		foreach ( $user_ids as $user_id ) {
			self::delete_user( $user_id );
		}
		delete_option( self::OPTION );
	}

	/**
	 * Delete a user; on a network the user itself is global, so wp_delete_user() would only remove it from this site.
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
	 * One user with the shared test password.
	 *
	 * @param string $login Login (and the start of the email).
	 * @param string $role  Role.
	 */
	private static function user( string $login, string $role ): int {
		$old = get_user_by( 'login', $login );
		if ( $old ) {
			self::delete_user( (int) $old->ID );
		}
		$id = wp_insert_user(
			array(
				'user_login' => $login,
				'user_pass'  => self::PASSWORD,
				'user_email' => $login . '@example.test',
				'role'       => $role,
			)
		);
		if ( is_wp_error( $id ) ) {
			throw new \RuntimeException( 'Fixture user ' . $login . ': ' . $id->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		return (int) $id;
	}

	/**
	 * The job sites, by name.
	 *
	 * @param array<string,int> $users User ids.
	 * @return array<string,int>
	 */
	private static function sites( array $users ): array {
		$ids   = array();
		$sites = array(
			'smith'     => array( 'alice', 'Smith residence', 'J-104', '12 Oak St', 'Toronto', 'M4C 1A1' ),
			'lake'      => array( 'alice', 'Lake house', '', '3 Shore Rd', 'Kingston', 'K7L 1A1' ),
			'old'       => array( 'alice', 'Old job', '', '9 Mill Ln', 'Ottawa', 'K1A 0B1' ),
			'bob_depot' => array( 'bob', 'Bob depot', '', '1 Dock St', 'Ottawa', 'K1A 0A1' ),
			'bob_yard'  => array( 'bob', 'Bob yard', '', '2 Dock St', 'Ottawa', 'K1A 0A2' ),
			'sam_shed'  => array( 'sam', 'Sam shed', '', '5 Back Rd', 'Toronto', 'M5V 1A1' ),
		);
		foreach ( $sites as $key => $s ) {
			$ids[ $key ] = SiteRepository::insert(
				$users[ $s[0] ],
				array(
					'name'      => $s[1],
					'reference' => $s[2],
					'address_1' => $s[3],
					'city'      => $s[4],
					'state'     => 'ON',
					'postcode'  => $s[5],
					'country'   => 'CA',
				)
			);
		}
		SiteRepository::set_status( $ids['old'], $users['alice'], 'archived' );
		return $ids;
	}

	/**
	 * A simple and a variable product.
	 *
	 * @return array<string,int>
	 */
	private static function products(): array {
		$simple = new WC_Product_Simple();
		$simple->set_name( 'Lab widget' );
		$simple->set_regular_price( '20' );
		$simple->set_status( 'publish' );
		$simple->save();

		$variable = new WC_Product_Variable();
		$variable->set_name( 'Lab shirt' );
		$variable->set_status( 'publish' );
		$variable->save();
		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $variable->get_id() );
		$variation->set_regular_price( '30' );
		$variation->set_status( 'publish' );
		$variation->save();
		return array(
			'simple'    => $simple->get_id(),
			'variable'  => $variable->get_id(),
			'variation' => $variation->get_id(),
		);
	}

	/**
	 * Alice's seven orders (five linked, one of them trashed) and bob's two linked orders.
	 *
	 * @param array<string,mixed> $ids Ids so far.
	 * @return array<string,int[]>
	 */
	private static function orders( array $ids ): array {
		$alice = $ids['users']['alice'];
		$bob   = $ids['users']['bob'];
		$s     = $ids['sites'];
		$plan  = array(
			'alice' => array(
				array( $alice, $s['smith'], 'processing' ),
				array( $alice, $s['smith'], 'completed' ),
				array( $alice, $s['lake'], 'on-hold' ),
				array( $alice, $s['old'], 'completed' ),
				array( $alice, 0, 'processing' ),
				array( $alice, 0, 'completed' ),
				array( $alice, $s['smith'], 'trash' ),
			),
			'bob'   => array(
				array( $bob, $s['bob_depot'], 'processing' ),
				array( $bob, $s['bob_yard'], 'completed' ),
			),
		);
		$out   = array();
		foreach ( $plan as $who => $rows ) {
			$out[ $who ] = array();
			foreach ( $rows as $row ) {
				$out[ $who ][] = self::order( $row[0], $row[1], $row[2], $ids['products']['simple'] );
			}
		}
		return $out;
	}

	/**
	 * One order, with its link row when a job site is given. The rows are written directly until OrderLinks has a writer.
	 *
	 * @param int    $customer_id Customer.
	 * @param int    $site_id     Job site, 0 for none.
	 * @param string $status      Order status, or trash.
	 * @param int    $product_id  Product to add.
	 */
	private static function order( int $customer_id, int $site_id, string $status, int $product_id ): int {
		$order = wc_create_order( array( 'customer_id' => $customer_id ) );
		if ( ! $order instanceof WC_Order ) {
			return 0;
		}
		$order->set_billing_country( 'CA' );
		$order->set_billing_state( 'ON' );
		$order->add_product( wc_get_product( $product_id ), 1 );
		$order->calculate_totals( true );
		$order->set_status( 'trash' === $status ? 'completed' : $status );
		$order->save();
		if ( $site_id > 0 ) {
			global $wpdb;
			$wpdb->insert( // phpcs:ignore WordPress.DB
				Lifecycle::links_table(),
				array(
					'order_id'    => $order->get_id(),
					'site_id'     => $site_id,
					'customer_id' => $customer_id,
					'status'      => $status,
					'created_gmt' => gmdate( 'Y-m-d H:i:s' ),
				)
			);
		}
		$order_id = $order->get_id();
		if ( 'trash' === $status ) {
			$order->delete( false );
		}
		return $order_id;
	}
}

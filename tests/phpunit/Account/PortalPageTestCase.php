<?php
/**
 * Shared set-up for the My Account page tests: fresh tables and a customer.
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests\Account;

use Performant\CustomerPortal\Account\Endpoint;
use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\SiteRepository;
use WP_UnitTestCase;

/**
 * Real tables, alice logged in, helpers to add job sites and link rows and capture output.
 */
abstract class PortalPageTestCase extends WP_UnitTestCase {

	/**
	 * The customer.
	 *
	 * @var int
	 */
	protected $alice;

	public function set_up() {
		parent::set_up();
		\Performant\CustomerPortal\Core\Jobs::remove_all();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::sites_table() . '`, `' . Lifecycle::links_table() . '`' ); // phpcs:ignore WordPress.DB
		Lifecycle::install();
		$this->alice = self::factory()->user->create();
		wp_set_current_user( $this->alice );
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::sites_table() . '`, `' . Lifecycle::links_table() . '`' ); // phpcs:ignore WordPress.DB
		delete_option( Lifecycle::OPT_VERSION );
		delete_option( Lifecycle::OPT_STATE );
		\Performant\CustomerPortal\Core\Jobs::remove_all();
		Endpoint::set_route( null );
		parent::tear_down();
	}

	protected function smith( array $extra = array() ) {
		return SiteRepository::insert(
			$this->alice,
			array_merge(
				array(
					'name'      => 'Smith residence',
					'reference' => 'J-104',
					'address_1' => '12 Main St',
					'city'      => 'Toronto',
					'state'     => 'ON',
					'postcode'  => 'M4C 1A1',
					'country'   => 'CA',
				),
				$extra
			)
		);
	}

	protected function link( $order, $site, $status, $created ) {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB
			Lifecycle::links_table(),
			array(
				'order_id'    => $order,
				'site_id'     => $site,
				'customer_id' => $this->alice,
				'status'      => $status,
				'created_gmt' => $created,
			)
		);
	}

	protected function many( $count, $status = 'active' ) {
		global $wpdb;
		$rows = array();
		for ( $i = 1; $i <= $count; $i++ ) {
			$rows[] = $wpdb->prepare( "(%d, %s, '', '', '1 Road', '', 'Leeds', '', 'LS1 1AA', 'GB', %s, %s, %s)", $this->alice, sprintf( 'Site %03d', $i ), $status, '2026-01-01 00:00:00', '2026-01-01 00:00:00' );
		}
		$table = Lifecycle::sites_table();
		$wpdb->query( "INSERT INTO `{$table}` (customer_id, name, reference, company, address_1, address_2, city, state, postcode, country, status, created_gmt, updated_gmt) VALUES " . implode( ',', $rows ) ); // phpcs:ignore WordPress.DB
	}

	protected function capture( callable $draw ) {
		ob_start();
		$draw();
		return (string) ob_get_clean();
	}

	protected function row_count( $html ) {
		return substr_count( $html, 'class="woocommerce-orders-table__row"' );
	}
}

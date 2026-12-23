<?php
/**
 * OrderLinks read methods (SPEC §9, F1).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests;

use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\OrderLinks;
use WP_UnitTestCase;

/**
 * Covers OrderLinks counts with rows inserted directly.
 */
class OrderLinksReadTest extends WP_UnitTestCase {

	const ALICE = 11;
	const BOB   = 12;

	/**
	 * Queries seen by the filter.
	 *
	 * @var string[]
	 */
	private $queries = array();

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::sites_table() . '`, `' . Lifecycle::links_table() . '`' ); // phpcs:ignore WordPress.DB
		Lifecycle::install();
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::sites_table() . '`, `' . Lifecycle::links_table() . '`' ); // phpcs:ignore WordPress.DB
		delete_option( Lifecycle::OPT_VERSION );
		delete_option( Lifecycle::OPT_STATE );
		parent::tear_down();
	}

	private function link( $order, $site, $customer, $status, $created ) {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB
			Lifecycle::links_table(),
			array(
				'order_id'    => $order,
				'site_id'     => $site,
				'customer_id' => $customer,
				'status'      => $status,
				'created_gmt' => $created,
			)
		);
	}

	private function seed() {
		$this->link( 1, 5, self::ALICE, 'processing', '2026-01-01 10:00:00' );
		$this->link( 2, 5, self::ALICE, 'completed', '2026-02-01 10:00:00' );
		$this->link( 3, 5, self::ALICE, 'trash', '2026-03-01 10:00:00' );
		$this->link( 4, 5, self::ALICE, 'checkout-draft', '2026-04-01 10:00:00' );
		$this->link( 5, 5, self::BOB, 'processing', '2026-05-01 10:00:00' );
	}

	public function test_counts_for_sites_in_one_query() {
		$this->seed();
		$this->queries = array();
		add_filter(
			'query',
			function ( $sql ) {
				$this->queries[] = $sql;
				return $sql;
			}
		);
		$counts = OrderLinks::counts_for_sites( self::ALICE, array( 5, 6 ) );
		$this->assertCount( 1, $this->queries );
		$this->assertSame(
			array(
				'orders' => 2,
				'open'   => 1,
				'last'   => '2026-02-01 10:00:00',
			),
			$counts[5]
		);
		$this->assertSame(
			array(
				'orders' => 0,
				'open'   => 0,
				'last'   => null,
			),
			$counts[6]
		);
		$this->queries = array();
		$this->assertSame( array(), OrderLinks::counts_for_sites( self::ALICE, array() ) );
		$this->assertCount( 0, $this->queries );
	}

	public function test_has_links_counts_every_status_and_count_listed_only_listed() {
		$this->seed();
		$this->link( 9, 8, self::ALICE, 'trash', '2026-01-01 10:00:00' );
		$this->assertTrue( OrderLinks::has_links( 8 ) );
		$this->assertFalse( OrderLinks::has_links( 99 ) );
		$this->assertSame( 3, OrderLinks::count_listed() );
	}

	public function test_without_tables_every_method_is_empty_and_silent() {
		delete_option( Lifecycle::OPT_VERSION );
		$this->queries = array();
		add_filter(
			'query',
			function ( $sql ) {
				$this->queries[] = $sql;
				return $sql;
			}
		);
		$this->assertSame( 0, OrderLinks::counts_for_sites( 1, array( 5 ) )[5]['orders'] );
		$this->assertFalse( OrderLinks::has_links( 5 ) );
		$this->assertSame( 0, OrderLinks::count_listed() );
		$this->assertCount( 0, $this->queries );
	}
}

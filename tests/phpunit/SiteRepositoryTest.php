<?php
/**
 * SiteRepository: customer-scoped job site queries (SPEC §9, §13).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests;

use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\SiteRepository;
use WP_UnitTestCase;

/**
 * Covers SiteRepository against real tables.
 */
class SiteRepositoryTest extends WP_UnitTestCase {

	const ALICE = 11;
	const BOB   = 12;

	/**
	 * The guarded insert reports 0 at the cap and never inserts past it.
	 */
	public function test_insert_under_cap() {
		$fields = array(
			'name'    => 'One',
			'country' => 'CA',
		);
		$first  = SiteRepository::insert_under_cap( self::ALICE, $fields, 2 );
		$this->assertGreaterThan( 0, $first );
		$this->assertGreaterThan( $first, SiteRepository::insert_under_cap( self::ALICE, array_merge( $fields, array( 'name' => 'Two' ) ), 2 ) );
		$this->assertSame( 0, SiteRepository::insert_under_cap( self::ALICE, array_merge( $fields, array( 'name' => 'Three' ) ), 2 ) );
		$this->assertSame( 2, SiteRepository::counts_for_customer( self::ALICE )['total'] );
		$this->assertGreaterThan( 0, SiteRepository::insert_under_cap( self::BOB, $fields, 2 ), 'Another customer is unaffected.' );
		$this->assertSame( array( 'customer' => 2, 'store' => 3 ), SiteRepository::cap_counts( self::ALICE ) ); // phpcs:ignore
	}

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

	private function fields( $name ) {
		return array(
			'name'      => $name,
			'address_1' => '1 Main St',
			'city'      => 'Leeds',
			'country'   => 'GB',
		);
	}

	private function add( $customer, $name, $status = 'active' ) {
		$id = SiteRepository::insert( $customer, $this->fields( $name ) );
		if ( 'active' !== $status ) {
			SiteRepository::set_status( $id, $customer, $status );
		}
		return $id;
	}

	private function row( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM `' . Lifecycle::sites_table() . '` WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
	}

	private function capture() {
		$this->queries = array();
		add_filter(
			'query',
			function ( $sql ) {
				$this->queries[] = $sql;
				return $sql;
			}
		);
	}

	public function test_find_is_scoped_to_the_customer_and_never_says_why() {
		$id = $this->add( self::ALICE, 'Home' );
		$this->capture();
		$found = SiteRepository::find_for_customer( $id, self::ALICE );
		$this->assertSame( $id, $found['id'] );
		$this->assertSame( self::ALICE, $found['customer_id'] );
		$this->assertNull( SiteRepository::find_for_customer( $id, self::BOB ) );
		$this->assertNull( SiteRepository::find_for_customer( 999, self::BOB ) );
		$count = count( $this->queries );
		$this->assertNull( SiteRepository::find_for_customer( 0, self::ALICE ) );
		$this->assertNull( SiteRepository::find_for_customer( $id, 0 ) );
		$this->assertCount( $count, $this->queries );
		foreach ( $this->queries as $sql ) {
			$this->assertStringContainsString( 'customer_id =', $sql );
		}
	}

	public function test_every_customer_query_names_the_customer() {
		$id = $this->add( self::ALICE, 'Home' );
		$this->capture();
		SiteRepository::page_for_customer( self::ALICE, 'active', 1 );
		SiteRepository::active_for_customer( self::ALICE );
		SiteRepository::counts_for_customer( self::ALICE );
		SiteRepository::name_in_use( self::ALICE, 'home' );
		SiteRepository::update( $id, self::ALICE, array( 'city' => 'York' ) );
		SiteRepository::set_status( $id, self::ALICE, 'archived' );
		SiteRepository::remove( $id, self::ALICE );
		$this->assertNotEmpty( $this->queries );
		foreach ( $this->queries as $sql ) {
			$this->assertStringContainsString( 'customer_id =', $sql );
		}
	}

	public function test_pages_of_20_ordered_case_insensitively() {
		$this->add( self::ALICE, 'cherry' );
		$this->add( self::ALICE, 'Banana' );
		$this->add( self::ALICE, 'apple' );
		for ( $i = 1; $i <= 18; $i++ ) {
			$this->add( self::ALICE, sprintf( 'zone %02d', $i ) );
		}
		$this->add( self::BOB, 'Bobs' );
		$one = SiteRepository::page_for_customer( self::ALICE, 'active', 1 );
		$two = SiteRepository::page_for_customer( self::ALICE, 'active', 2 );
		$this->assertCount( 20, $one );
		$this->assertCount( 1, $two );
		$this->assertSame( array( 'apple', 'Banana', 'cherry' ), array_column( array_slice( $one, 0, 3 ), 'name' ) );
		$this->assertCount( 21, SiteRepository::active_for_customer( self::ALICE ) );
	}

	public function test_all_for_customer_is_active_then_archived_in_one_query() {
		$this->add( self::ALICE, 'Zed' );
		$this->add( self::ALICE, 'Old job', 'archived' );
		$this->add( self::ALICE, 'Alpha' );
		$this->add( self::BOB, 'Bobs' );
		$this->capture();
		$names = wp_list_pluck( SiteRepository::all_for_customer( self::ALICE ), 'name' );
		$this->assertSame( array( 'Alpha', 'Zed', 'Old job' ), $names );
		$this->assertCount( 1, $this->queries );
		$this->assertSame( array(), SiteRepository::all_for_customer( 0 ) );
	}

	public function test_counts_come_from_one_query() {
		$this->add( self::ALICE, 'a' );
		$this->add( self::ALICE, 'b' );
		$this->add( self::ALICE, 'c', 'archived' );
		$this->add( self::BOB, 'd' );
		$this->capture();
		$counts = SiteRepository::counts_for_customer( self::ALICE );
		$this->assertCount( 1, $this->queries );
		$this->assertSame(
			array(
				'active'   => 2,
				'archived' => 1,
				'total'    => 3,
			),
			$counts
		);
		$this->assertSame( 4, SiteRepository::store_count() );
		$this->queries = array();
		SiteRepository::store_counts();
		$this->assertCount( 1, $this->queries );
		$this->assertSame(
			array(
				'sites'     => 4,
				'customers' => 2,
				'active'    => 3,
				'archived'  => 1,
			),
			SiteRepository::store_counts()
		);
	}

	public function test_name_in_use() {
		$id = $this->add( self::ALICE, 'Smith Residence' );
		$this->assertTrue( SiteRepository::name_in_use( self::ALICE, 'smith residence' ) );
		$this->assertFalse( SiteRepository::name_in_use( self::ALICE, 'smith residence', $id ) );
		$this->assertFalse( SiteRepository::name_in_use( self::BOB, 'smith residence' ) );
		SiteRepository::set_status( $id, self::ALICE, 'archived' );
		$this->assertFalse( SiteRepository::name_in_use( self::ALICE, 'smith residence' ) );
	}

	public function test_update_and_set_status_rules() {
		$id    = $this->add( self::ALICE, 'Home' );
		$saved = 0;
		add_action(
			'perfportal_site_saved',
			function () use ( &$saved ) {
				++$saved;
			}
		);
		$this->assertTrue( SiteRepository::update( $id, self::ALICE, array( 'name' => 'Home' ) ) );
		$this->assertTrue( SiteRepository::update( $id, self::ALICE, array( 'name' => 'Home' ) ) );
		$this->assertSame( 2, $saved );

		SiteRepository::update( $id, self::BOB, array( 'name' => 'Hacked' ) );
		SiteRepository::set_status( $id, self::BOB, 'archived' );
		$this->assertSame( 'Home', $this->row( $id )['name'] );
		$this->assertSame( 'active', $this->row( $id )['status'] );

		SiteRepository::set_status( $id, self::ALICE, 'archived' );
		SiteRepository::update( $id, self::ALICE, array( 'name' => 'Changed' ) );
		$this->assertSame( 'Home', $this->row( $id )['name'] );
		$this->assertFalse( SiteRepository::set_status( $id, self::ALICE, 'trash' ) );
	}

	public function test_insert_drops_unknown_keys() {
		$id = SiteRepository::insert( self::ALICE, $this->fields( 'X' ) + array( 'customer_id' => self::BOB ) );
		$this->assertSame( self::ALICE, SiteRepository::find_for_customer( $id, self::ALICE )['customer_id'] );
	}

	public function test_remove_needs_exactly_one_row_and_no_links() {
		global $wpdb;
		$free   = $this->add( self::ALICE, 'Free' );
		$linked = $this->add( self::ALICE, 'Linked' );
		$this->assertFalse( SiteRepository::remove( $free, self::BOB ) );
		$this->assertTrue( SiteRepository::remove( $free, self::ALICE ) );
		$this->assertNull( $this->row( $free ) );
		$this->assertFalse( SiteRepository::remove( $free, self::ALICE ) );

		foreach ( array( 'trash', 'checkout-draft' ) as $n => $status ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB
				Lifecycle::links_table(),
				array(
					'order_id'    => 100 + $n,
					'site_id'     => $linked,
					'customer_id' => self::ALICE,
					'status'      => $status,
					'created_gmt' => '2026-01-01 00:00:00',
				)
			);
			$this->assertFalse( SiteRepository::remove( $linked, self::ALICE ) );
			$this->assertNotNull( $this->row( $linked ) );
			$wpdb->delete( Lifecycle::links_table(), array( 'order_id' => 100 + $n ) ); // phpcs:ignore WordPress.DB
		}
	}

	public function test_without_tables_every_method_is_empty_and_silent() {
		delete_option( Lifecycle::OPT_VERSION );
		$this->capture();
		$this->assertNull( SiteRepository::find_for_customer( 1, 1 ) );
		$this->assertSame( array(), SiteRepository::page_for_customer( 1, 'active', 1 ) );
		$this->assertSame( array(), SiteRepository::active_for_customer( 1 ) );
		$this->assertSame( 0, SiteRepository::counts_for_customer( 1 )['total'] );
		$this->assertFalse( SiteRepository::name_in_use( 1, 'x' ) );
		$this->assertSame( 0, SiteRepository::store_count() );
		$this->assertSame( 0, SiteRepository::store_counts()['sites'] );
		$this->assertSame( 0, SiteRepository::insert( 1, $this->fields( 'x' ) ) );
		$this->assertFalse( SiteRepository::update( 1, 1, array( 'name' => 'x' ) ) );
		$this->assertFalse( SiteRepository::set_status( 1, 1, 'archived' ) );
		$this->assertFalse( SiteRepository::remove( 1, 1 ) );
		$this->assertCount( 0, $this->queries );
	}

	public function test_insert_many_adds_active_rows_for_the_given_customer_only() {
		$row  = array(
			'name'      => 'One',
			'address_1' => '1 Road',
			'city'      => 'Leeds',
			'country'   => 'GB',
		);
		$seen = array();
		add_action(
			'perfportal_site_saved',
			static function ( $id, $customer ) use ( &$seen ) {
				$seen[] = array( $id, $customer );
			},
			10,
			2
		);
		$ids = SiteRepository::insert_many( self::ALICE, array( $row, array_merge( $row, array( 'name' => 'Two' ) ) ) );
		$this->assertCount( 2, $ids );
		$this->assertSame( array( 'One', 'Two' ), array( SiteRepository::find_for_customer( $ids[0], self::ALICE )['name'], SiteRepository::find_for_customer( $ids[1], self::ALICE )['name'] ) );
		$this->assertSame( 'active', SiteRepository::find_for_customer( $ids[0], self::ALICE )['status'] );
		$this->assertNull( SiteRepository::find_for_customer( $ids[0], self::BOB ) );
		$this->assertSame( array( array( $ids[0], self::ALICE ), array( $ids[1], self::ALICE ) ), $seen );
		$this->assertSame( array(), SiteRepository::insert_many( self::ALICE, array() ) );
	}

	public function test_import_context_reads_store_total_and_active_names_in_one_query() {
		SiteRepository::insert( self::ALICE, array( 'name' => 'Alpha' ) );
		$gone = SiteRepository::insert( self::ALICE, array( 'name' => 'Gone' ) );
		SiteRepository::set_status( $gone, self::ALICE, 'archived' );
		SiteRepository::insert( self::BOB, array( 'name' => 'Bobs' ) );
		$context = SiteRepository::import_context( self::ALICE );
		$this->assertSame( 3, $context['store'] );
		$this->assertSame( 2, $context['total'] );
		$this->assertSame( array( 'alpha' ), $context['names'] );
	}
}

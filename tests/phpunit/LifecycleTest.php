<?php
/**
 * Lifecycle: tables, version, activation, deactivation, uninstall (SPEC §9, §14).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests;

use Performant\CustomerPortal\Lifecycle;
use WP_UnitTestCase;

/**
 * Covers Lifecycle on a single site.
 */
class LifecycleTest extends WP_UnitTestCase {

	/**
	 * Real tables are needed: SHOW TABLES does not list the temporary ones the test suite makes.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_tables();
		delete_option( Lifecycle::OPT_VERSION );
		delete_option( Lifecycle::OPT_STATE );
	}

	public function tear_down() {
		$this->drop_tables();
		foreach ( array( Lifecycle::OPT_VERSION, Lifecycle::OPT_STATE, Lifecycle::OPT_KEEP, Lifecycle::OPT_SETTINGS ) as $option ) {
			delete_option( $option );
		}
		parent::tear_down();
	}

	private function drop_tables() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::sites_table() . '`, `' . Lifecycle::links_table() . '`' ); // phpcs:ignore WordPress.DB
	}

	private function table_exists( $table ) {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB
	}

	private function columns( $table ) {
		global $wpdb;
		return $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`" ); // phpcs:ignore WordPress.DB
	}

	private function index_names( $table ) {
		global $wpdb;
		return array_values( array_unique( $wpdb->get_col( "SHOW INDEX FROM `{$table}`", 2 ) ) ); // phpcs:ignore WordPress.DB
	}

	public function test_install_creates_both_tables_with_the_spec_columns_and_indexes() {
		$this->assertSame( '', Lifecycle::install() );

		$this->assertSame(
			array( 'id', 'customer_id', 'status', 'name', 'reference', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'created_gmt', 'updated_gmt' ),
			$this->columns( Lifecycle::sites_table() )
		);
		$this->assertSame( array( 'order_id', 'site_id', 'customer_id', 'status', 'created_gmt' ), $this->columns( Lifecycle::links_table() ) );
		$this->assertEqualsCanonicalizing( array( 'PRIMARY', 'customer_status_name' ), $this->index_names( Lifecycle::sites_table() ) );
		$this->assertEqualsCanonicalizing( array( 'PRIMARY', 'customer_site_created', 'site_id' ), $this->index_names( Lifecycle::links_table() ) );
		$this->assertSame( 1, (int) get_option( Lifecycle::OPT_VERSION ) );
		$this->assertArrayHasKey( Lifecycle::OPT_VERSION, wp_load_alloptions(), 'Autoloaded.' );
	}

	public function test_a_second_install_changes_nothing() {
		Lifecycle::install();
		$columns = $this->columns( Lifecycle::sites_table() );
		$this->assertSame( '', Lifecycle::install() );
		$this->assertSame( $columns, $this->columns( Lifecycle::sites_table() ) );
		$this->assertSame( 1, (int) get_option( Lifecycle::OPT_VERSION ) );
	}

	public function test_ready_makes_no_query_and_admin_init_installs() {
		global $wpdb;
		Lifecycle::install();
		get_option( Lifecycle::OPT_VERSION );
		$before = $wpdb->num_queries;
		$this->assertTrue( Lifecycle::ready() );
		$this->assertSame( $before, $wpdb->num_queries );

		delete_option( Lifecycle::OPT_VERSION );
		$this->assertFalse( Lifecycle::ready() );
		$this->assertNotFalse( has_action( 'admin_init', array( Lifecycle::class, 'maybe_install' ) ) );
		Lifecycle::maybe_install();
		$this->assertTrue( Lifecycle::ready() );
		$this->assertTrue( $this->table_exists( Lifecycle::sites_table() ) );
	}

	public function test_a_failed_create_is_reported_and_not_retried_by_admin_init() {
		$calls  = 0;
		$reject = function ( $sql ) use ( &$calls ) {
			if ( 0 === stripos( ltrim( $sql ), 'CREATE TABLE' ) ) {
				++$calls;
				return 'SELECT * FROM `perfportal_does_not_exist`';
			}
			return $sql;
		};
		add_filter( 'query', $reject, 100 );

		ob_start();
		$error = Lifecycle::install();
		$out   = ob_get_clean();
		$this->assertNotSame( '', $error );
		$this->assertSame( '', $out );
		$this->assertSame( $error, Lifecycle::state()['table_error'] );
		$this->assertFalse( get_option( Lifecycle::OPT_VERSION ) );

		$calls = 0;
		Lifecycle::maybe_install();
		$this->assertSame( 0, $calls );
		remove_filter( 'query', $reject, 100 );
	}

	public function test_activation_flags_a_flush_and_deactivation_keeps_data() {
		global $wp_rewrite;
		Lifecycle::activate();
		$this->assertTrue( Lifecycle::state()['flush_rewrite'] );

		add_rewrite_endpoint( 'job-sites', EP_ROOT | EP_PAGES );
		$this->assertNotEmpty( $this->endpoints_named( 'job-sites' ) );
		Lifecycle::deactivate();
		$this->assertEmpty( $this->endpoints_named( 'job-sites' ) );
		$this->assertTrue( $this->table_exists( Lifecycle::sites_table() ) );
		$this->assertTrue( $this->table_exists( Lifecycle::links_table() ) );
		$this->assertSame( 1, (int) get_option( Lifecycle::OPT_VERSION ) );
		unset( $wp_rewrite );
	}

	private function endpoints_named( $name ) {
		global $wp_rewrite;
		return array_filter(
			$wp_rewrite->endpoints,
			static function ( $endpoint ) use ( $name ) {
				return $name === $endpoint[1];
			}
		);
	}

	public function test_uninstall_removes_tables_and_options() {
		Lifecycle::install();
		update_option( Lifecycle::OPT_SETTINGS, array( 'slug' => 'x' ) );
		update_option( Lifecycle::OPT_KEEP, 0 );
		Lifecycle::uninstall();

		$this->assertFalse( $this->table_exists( Lifecycle::sites_table() ) );
		$this->assertFalse( $this->table_exists( Lifecycle::links_table() ) );
		foreach ( array( Lifecycle::OPT_VERSION, Lifecycle::OPT_SETTINGS, Lifecycle::OPT_STATE, Lifecycle::OPT_KEEP ) as $option ) {
			$this->assertFalse( get_option( $option ), $option );
		}
	}

	public function test_uninstall_with_keep_data_keeps_tables_and_options_but_not_state() {
		Lifecycle::activate();
		update_option( Lifecycle::OPT_SETTINGS, array( 'slug' => 'x' ) );
		update_option( Lifecycle::OPT_KEEP, 1 );
		Lifecycle::uninstall();

		$this->assertTrue( $this->table_exists( Lifecycle::sites_table() ) );
		$this->assertTrue( $this->table_exists( Lifecycle::links_table() ) );
		$this->assertSame( 1, (int) get_option( Lifecycle::OPT_VERSION ) );
		$this->assertNotFalse( get_option( Lifecycle::OPT_SETTINGS ) );
		$this->assertNotFalse( get_option( Lifecycle::OPT_KEEP ) );
		$this->assertFalse( get_option( Lifecycle::OPT_STATE ) );
	}

	public function test_uninstall_always_removes_the_jobs_and_the_events_unless_keep_data() {
		foreach ( array( 0, 1 ) as $keep ) {
			Lifecycle::install();
			update_option( 'perfportal_jobs', array( 'repair' => array() ), false );
			update_option( 'perfportal_events', array( array() ), false );
			update_option( Lifecycle::OPT_KEEP, $keep );
			Lifecycle::uninstall();
			$this->assertFalse( get_option( 'perfportal_jobs' ), "keep={$keep}" );
			$this->assertSame( $keep ? array( array() ) : false, get_option( 'perfportal_events' ), "keep={$keep}" );
		}
	}
}

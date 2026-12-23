<?php
/**
 * The multisite rules of SPEC §11 not covered by LifecycleMultisiteTest.
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests;

use Performant\CustomerPortal\Account\Endpoint;
use Performant\CustomerPortal\Checkout\SiteChoice;
use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\OrderLinks;
use Performant\CustomerPortal\Settings;
use Performant\CustomerPortal\SiteRepository;
use WP_UnitTestCase;

/**
 * Each site has its own job sites; a site set up later never errors; deactivation touches no data.
 *
 * @group ms-required
 */
class MultisiteTest extends WP_UnitTestCase {

	/**
	 * The customer.
	 *
	 * @var int
	 */
	private $alice;

	/**
	 * Ids of the sites created by a test.
	 *
	 * @var int[]
	 */
	private $blogs = array();

	public function set_up() {
		parent::set_up();
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->alice = self::factory()->user->create();
		wp_set_current_user( $this->alice );
		Settings::forget_cache();
		SiteChoice::forget();
		Endpoint::set_route( null );
	}

	public function tear_down() {
		foreach ( $this->blogs as $id ) {
			wp_delete_site( $id );
		}
		SiteChoice::forget();
		Endpoint::set_route( null );
		parent::tear_down();
	}

	private function new_blog(): int {
		$id            = self::factory()->blog->create();
		$this->blogs[] = $id;
		return $id;
	}

	private function add_site( string $name ): int {
		return SiteRepository::insert(
			$this->alice,
			array(
				'name'      => $name,
				'address_1' => '12 Main St',
				'city'      => 'Toronto',
				'country'   => 'CA',
			)
		);
	}

	private function add_link( int $order_id, int $site_id ): void {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB
			Lifecycle::links_table(),
			array(
				'order_id'    => $order_id,
				'site_id'     => $site_id,
				'customer_id' => $this->alice,
				'status'      => 'completed',
				'created_gmt' => '2026-01-01 00:00:00',
			)
		);
	}

	private function table_exists( string $table ): bool {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB
	}

	private function drop_everything(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::sites_table() . '`, `' . Lifecycle::links_table() . '`' ); // phpcs:ignore WordPress.DB
		delete_option( Lifecycle::OPT_VERSION );
		delete_option( Lifecycle::OPT_STATE );
	}

	public function test_each_site_has_its_own_job_sites_and_orders() {
		$one = $this->new_blog();
		$two = $this->new_blog();

		switch_to_blog( $one );
		$site_one = $this->add_site( 'Alpha' );
		$this->add_link( 1001, $site_one );
		restore_current_blog();

		switch_to_blog( $two );
		$this->add_site( 'Filler' ); // So the two sites' ids differ and a leak cannot hide behind equal ids.
		$site_two = $this->add_site( 'Beta' );
		$this->add_link( 2001, $site_two );
		$this->add_link( 2002, $site_two );
		restore_current_blog();

		$this->assertNotSame( $site_one, 0 );
		$this->assertNotSame( $site_two, 0 );

		switch_to_blog( $one );
		$this->assertSame( array( 'Alpha' ), array_column( SiteRepository::page_for_customer( $this->alice, 'active', 1 ), 'name' ) );
		$this->assertSame( 1, OrderLinks::counts_for_sites( $this->alice, array( $site_one ) )[ $site_one ]['orders'] );
		$this->assertSame( 0, OrderLinks::counts_for_sites( $this->alice, array( $site_two ) )[ $site_two ]['orders'] );
		$this->assertNull( SiteRepository::find_for_customer( $site_two + 1000, $this->alice ) );
		restore_current_blog();

		switch_to_blog( $two );
		$this->assertSame( array( 'Beta', 'Filler' ), array_column( SiteRepository::page_for_customer( $this->alice, 'active', 1 ), 'name' ) );
		$this->assertSame( 2, OrderLinks::counts_for_sites( $this->alice, array( $site_two ) )[ $site_two ]['orders'] );
		$this->assertSame( 0, OrderLinks::counts_for_sites( $this->alice, array( $site_one ) )[ $site_one ]['orders'] );
		restore_current_blog();
	}

	public function test_another_sites_id_is_the_same_answer_as_a_missing_id() {
		$one = $this->new_blog();
		$two = $this->new_blog();

		// Both sites' tables count ids from 1, so make site two's id one that site one never issued.
		switch_to_blog( $one );
		$this->add_site( 'Alpha' );
		restore_current_blog();
		switch_to_blog( $two );
		$this->add_site( 'Filler' );
		$site_two = $this->add_site( 'Beta' );
		restore_current_blog();

		switch_to_blog( $one );
		$this->assertNull( SiteRepository::find_for_customer( $site_two, $this->alice ) );
		$this->assertNull( SiteRepository::find_for_customer( 999999, $this->alice ) );
		restore_current_blog();
	}

	public function test_a_site_that_existed_before_activation_is_unavailable_until_admin_init() {
		global $wpdb;
		$id = $this->new_blog();
		switch_to_blog( $id );
		$this->drop_everything();
		get_option( Lifecycle::OPT_VERSION );

		$before = $wpdb->num_queries;
		$this->assertFalse( Lifecycle::ready() );
		$this->assertSame( $before, $wpdb->num_queries );

		$route = Endpoint::route( '' );
		$this->assertSame( 'unavailable', $route['view'] );
		$this->assertSame( 200, $route['status'] );
		Endpoint::set_route( $route );
		ob_start();
		Endpoint::content();
		$html = ob_get_clean();
		$this->assertStringContainsString( "Job sites aren't available right now. Please try again later.", html_entity_decode( $html, ENT_QUOTES ) );
		$this->assertStringNotContainsString( 'perfportal', $html );

		$this->assertSame( array(), SiteChoice::offered( $this->alice ) );
		$result = SiteChoice::check( '5', $this->alice );
		$this->assertSame( 'refused', $result['state'] );
		$this->assertSame( 0, $result['site_id'] );
		$this->assertFalse( $this->table_exists( Lifecycle::links_table() ) );

		// Core's own admin_init callbacks (update checks) need the network; only ours is under test.
		remove_all_actions( 'admin_init' );
		Lifecycle::register();
		do_action( 'admin_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
		$this->assertTrue( Lifecycle::ready() );
		$this->assertTrue( $this->table_exists( Lifecycle::sites_table() ) );
		$this->assertTrue( $this->table_exists( Lifecycle::links_table() ) );
		$this->assertSame( Lifecycle::DB_VERSION, (int) get_option( Lifecycle::OPT_VERSION ) );

		$this->assertNotSame( 0, $this->add_site( 'Gamma' ) );
		$this->assertSame( 'list', Endpoint::route( '' )['view'] );
		restore_current_blog();
	}

	public function test_the_version_is_recorded_only_after_the_tables_are_verified() {
		$bad = $this->new_blog();
		$ok  = $this->new_blog();

		$reject = function ( $sql ) {
			return 0 === stripos( ltrim( $sql ), 'CREATE TABLE' ) ? 'SELECT * FROM `perfportal_does_not_exist`' : $sql;
		};

		switch_to_blog( $bad );
		$this->drop_everything();
		add_filter( 'query', $reject, 100 );
		$error = Lifecycle::install();
		remove_filter( 'query', $reject, 100 );
		$this->assertNotSame( '', $error );
		$this->assertFalse( get_option( Lifecycle::OPT_VERSION ) );
		$this->assertFalse( Lifecycle::ready() );
		restore_current_blog();

		switch_to_blog( $ok );
		$this->assertTrue( Lifecycle::ready() );
		$this->assertTrue( $this->table_exists( Lifecycle::sites_table() ) );
		$this->assertEmpty( Lifecycle::state()['table_error'] ?? '' );
		restore_current_blog();
	}

	public function test_deactivation_flushes_the_current_site_only_and_removes_no_data() {
		$other = $this->new_blog();
		switch_to_blog( $other );
		$this->add_site( 'Other' );
		update_option( 'rewrite_rules', array( 'sentinel' => 'index.php' ) );
		restore_current_blog();

		Lifecycle::install();
		$this->add_site( 'Here' );
		Lifecycle::deactivate();

		switch_to_blog( $other );
		$this->assertSame( array( 'sentinel' => 'index.php' ), get_option( 'rewrite_rules' ) );
		$this->assertTrue( $this->table_exists( Lifecycle::sites_table() ) );
		$this->assertSame( array( 'Other' ), array_column( SiteRepository::page_for_customer( $this->alice, 'active', 1 ), 'name' ) );
		restore_current_blog();

		$this->assertTrue( $this->table_exists( Lifecycle::sites_table() ) );
		$this->assertSame( array( 'Here' ), array_column( SiteRepository::page_for_customer( $this->alice, 'active', 1 ), 'name' ) );
		Lifecycle::uninstall_site();
	}
}

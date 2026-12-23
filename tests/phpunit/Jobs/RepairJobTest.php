<?php
/**
 * The link repair (SPEC F6).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests\Jobs;

use Performant\CustomerPortal\Core\Events;
use Performant\CustomerPortal\Core\Jobs;
use Performant\CustomerPortal\Jobs\RepairJob;
use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\OrderLinks;
use WP_UnitTestCase;

/**
 * Links built correctly, broken by direct writes, then repaired.
 */
class RepairJobTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WC_Order' ) ) {
			$this->markTestSkipped( 'WooCommerce is not loaded.' );
		}
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::sites_table() . '`, `' . Lifecycle::links_table() . '`' ); // phpcs:ignore WordPress.DB
		Lifecycle::install();
		wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class )->create_database_tables();
		delete_option( Jobs::OPTION );
		Events::clear();
		RepairJob::register();
	}

	public function tear_down() {
		global $wpdb;
		Jobs::remove_all();
		Events::clear();
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::sites_table() . '`, `' . Lifecycle::links_table() . '`' ); // phpcs:ignore WordPress.DB
		delete_option( Lifecycle::OPT_VERSION );
		delete_option( Lifecycle::OPT_STATE );
		remove_all_filters( 'perfportal_repair_batch_secs' );
		parent::tear_down();
	}

	private function site( int $customer ): int {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB
			Lifecycle::sites_table(),
			array(
				'customer_id' => $customer,
				'name'        => 'Site',
			)
		);
		return (int) $wpdb->insert_id;
	}

	private function linked( int $customer, int $site, string $status = 'processing' ): int {
		$order = new \WC_Order();
		$order->set_customer_id( $customer );
		$order->set_status( $status );
		$order->save();
		OrderLinks::link( $order, $site, $customer );
		return $order->get_id();
	}

	/**
	 * Break an order the way a database write or an inactive plugin would: the upkeep hooks unlink it, so put the row back.
	 *
	 * @param int      $order_id Order id.
	 * @param callable $change    Changes the order.
	 */
	private function drift( int $order_id, callable $change ): void {
		$row = $this->row( $order_id );
		$change();
		global $wpdb;
		$wpdb->replace( Lifecycle::links_table(), $row ); // phpcs:ignore WordPress.DB
	}

	private function reassign( int $order_id, int $customer ): void {
		$order = wc_get_order( $order_id );
		$order->set_customer_id( $customer );
		$order->save();
	}

	private function row( int $order_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM `' . Lifecycle::links_table() . '` WHERE order_id = %d', $order_id ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return $row ? $row : null;
	}

	private function sql( string $sql ): void {
		global $wpdb;
		$wpdb->query( $sql ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Add bulk link rows for orders that do not exist, with a valid owner (they are deleted by the repair).
	 *
	 * @param int $count How many.
	 */
	private function bulk( int $count ): void {
		$site = $this->site( 1 );
		$t    = Lifecycle::links_table();
		$vals = array();
		for ( $i = 1; $i <= $count; $i++ ) {
			$vals[] = '(' . ( 900000 + $i ) . ",{$site},1,'processing','2020-01-01 00:00:00')";
		}
		$this->sql( "INSERT INTO `{$t}` (order_id, site_id, customer_id, status, created_gmt) VALUES " . implode( ',', $vals ) );
	}

	private function count_rows(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . Lifecycle::links_table() . '`' ); // phpcs:ignore WordPress.DB
	}

	public function test_repairs_the_broken_links_and_keeps_the_right_one() {
		$alice  = self::factory()->user->create();
		$bob    = self::factory()->user->create();
		$as     = $this->site( $alice );
		$gone   = $this->linked( $alice, $as );
		$moved  = $this->linked( $alice, $as );
		$nosite = $this->linked( $alice, $as );
		$stolen = $this->linked( $alice, $as );
		$stale  = $this->linked( $alice, $as, 'completed' );
		$good   = $this->linked( $alice, $as );

		$this->drift( $gone, fn() => wc_get_order( $gone )->delete( true ) );
		$this->drift( $moved, fn() => $this->reassign( $moved, $bob ) );
		$t = Lifecycle::links_table();
		// A job site row deleted; another now owned by bob.
		$orphan = $this->site( $alice );
		$this->sql( "UPDATE `{$t}` SET site_id = {$orphan} WHERE order_id = {$nosite}" );
		$this->sql( 'DELETE FROM `' . Lifecycle::sites_table() . "` WHERE id = {$orphan}" );
		$taken = $this->site( $bob );
		$this->sql( "UPDATE `{$t}` SET site_id = {$taken} WHERE order_id = {$stolen}" );
		$this->sql( "UPDATE `{$t}` SET status = 'processing' WHERE order_id = {$stale}" );
		$before = $this->row( $good );

		$counts = RepairJob::run_to_end();

		foreach ( array( $gone, $moved, $nosite, $stolen ) as $id ) {
			$this->assertNull( $this->row( $id ) );
		}
		$this->assertSame( 'completed', $this->row( $stale )['status'] );
		$this->assertSame( $before, $this->row( $good ) );
		$this->assertSame(
			array(
				'checked' => 6,
				'fixed'   => 1,
				'deleted' => 4,
			),
			$counts
		);
		$events = Events::recent( 10 );
		$this->assertCount( 1, $events );
		$this->assertSame( 'links_repaired', $events[0]['type'] );
		$this->assertSame( $counts, $events[0]['context'] );
		$this->assertSame( 'done', RepairJob::last()['result'] );
		$this->assertFalse( RepairJob::status()['running'] );
	}

	public function test_batches_of_200() {
		$this->bulk( 450 );
		$this->assertTrue( RepairJob::start() );
		$done = array();
		for ( $i = 0; $i < 3; $i++ ) {
			Jobs::run( RepairJob::NAME, false );
			$done[] = RepairJob::status()['done'];
		}
		$this->assertSame( array( 200, 400, 0 ), $done, 'The finished run clears its status.' );
		$this->assertSame( 450, RepairJob::last()['checked'] );
	}

	public function test_cancel_after_the_first_batch() {
		$this->bulk( 450 );
		RepairJob::start();
		Jobs::run( RepairJob::NAME, false );
		$this->assertFalse( RepairJob::start() );
		RepairJob::cancel();
		$this->assertSame( 'cancelled', RepairJob::last()['result'] );
		$this->assertSame( 200, RepairJob::last()['checked'] );
		$this->assertSame( 250, $this->count_rows() );
		$this->assertFalse( Jobs::is_scheduled( RepairJob::NAME ) );
	}

	/**
	 * A batch cut short by the time limit must not look finished: the rows after the cut are still to do.
	 */
	public function test_a_batch_cut_short_by_time_is_not_finished() {
		$this->bulk( 3 );
		add_filter( 'perfportal_repair_batch_secs', '__return_zero' );
		$this->assertTrue( RepairJob::start() );
		Jobs::run( RepairJob::NAME, false );
		$this->assertTrue( RepairJob::status()['running'], 'One row fits in the time limit; two are left.' );
		do {
			Jobs::run( RepairJob::NAME, false );
		} while ( RepairJob::status()['running'] );
		$this->assertSame( 3, RepairJob::last()['checked'] );
		$this->assertSame( 3, RepairJob::last()['deleted'] );
		$this->assertSame( 'done', RepairJob::last()['result'] );
	}

	/**
	 * Deactivating the plugin cancels a repair that is under way and keeps what was done.
	 */
	public function test_deactivation_cancels_a_running_repair() {
		$this->bulk( 450 );
		$this->assertTrue( RepairJob::start() );
		Jobs::run( RepairJob::NAME, false );
		Lifecycle::deactivate();
		$this->assertFalse( RepairJob::status()['running'] );
		$this->assertSame( 'cancelled', RepairJob::last()['result'] );
		$this->assertSame( 200, RepairJob::last()['checked'] );
		$this->assertFalse( Jobs::is_scheduled( RepairJob::NAME ) );
	}

	public function test_activation_starts_a_repair_only_when_links_exist() {
		Lifecycle::activate();
		$this->assertFalse( Jobs::is_scheduled( RepairJob::NAME ) );

		$alice = self::factory()->user->create();
		$bob   = self::factory()->user->create();
		$site  = $this->site( $alice );
		$gone  = $this->linked( $alice, $site );
		$moved = $this->linked( $alice, $site );
		$this->drift( $gone, fn() => wc_get_order( $gone )->delete( true ) );
		$this->drift( $moved, fn() => $this->reassign( $moved, $bob ) );

		Lifecycle::activate();
		$this->assertTrue( Jobs::is_scheduled( RepairJob::NAME ) );
		do {
			Jobs::run( RepairJob::NAME, false );
		} while ( RepairJob::status()['running'] );
		$this->assertNull( $this->row( $gone ) );
		$this->assertNull( $this->row( $moved ) );
		$this->assertSame( 0, OrderLinks::counts_for_sites( $alice, array( $site ) )[ $site ]['orders'] );
	}

	public function test_missing_tables_end_the_run_with_the_error() {
		$this->bulk( 1 );
		RepairJob::start();
		delete_option( Lifecycle::OPT_VERSION );
		Jobs::run( RepairJob::NAME, false );
		$this->assertSame( "The plugin's tables are missing.", RepairJob::last()['result'] );
		$events = Events::recent( 5 );
		$this->assertCount( 1, $events );
		$this->assertSame( 'links_repair_failed', $events[0]['type'] );
		$this->assertFalse( $events[0]['ok'] );
	}
}

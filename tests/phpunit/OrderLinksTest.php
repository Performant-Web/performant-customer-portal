<?php
/**
 * OrderLinks writes, upkeep through order hooks and the three-way check (SPEC §9, F2).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests;

use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\OrderLinks;
use WP_UnitTestCase;

/**
 * Runs every case with HPOS on and with the posts storage.
 */
class OrderLinksTest extends WP_UnitTestCase {

	/**
	 * Whether this run uses HPOS.
	 *
	 * @var bool
	 */
	private $hpos = true;

	/**
	 * The storage modes.
	 *
	 * @return array<string,array{bool}>
	 */
	public function storages(): array {
		return array(
			'hpos'  => array( true ),
			'posts' => array( false ),
		);
	}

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
		// The test database has no HPOS tables unless something creates them.
		wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class )->create_database_tables();
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::sites_table() . '`, `' . Lifecycle::links_table() . '`' ); // phpcs:ignore WordPress.DB
		delete_option( Lifecycle::OPT_VERSION );
		delete_option( Lifecycle::OPT_STATE );
		parent::tear_down();
	}

	private function storage( bool $hpos ): void {
		$this->hpos = $hpos;
		// A filter, not the option: WooCommerce refuses to switch storage while orders are out of sync.
		add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', fn() => $hpos ? 'yes' : 'no' );
	}

	private function site( int $customer ): int {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB
			Lifecycle::sites_table(),
			array(
				'customer_id' => $customer,
				'name'        => 'Site',
			)
		); // phpcs:ignore WordPress.DB
		return (int) $wpdb->insert_id;
	}

	private function order( int $customer, string $status = 'processing' ): \WC_Order {
		$order = new \WC_Order();
		$order->set_customer_id( $customer );
		$order->set_status( $status );
		$order->save();
		return $order;
	}

	private function row( int $order_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM `' . Lifecycle::links_table() . '` WHERE order_id = %d', $order_id ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return $row ? $row : null;
	}

	private function count_ours( callable $callback ): int {
		$n      = 0;
		$filter = function ( $sql ) use ( &$n ) {
			if ( false !== strpos( $sql, Lifecycle::links_table() ) ) {
				++$n;
			}
			return $sql;
		};
		add_filter( 'query', $filter );
		$callback();
		remove_filter( 'query', $filter );
		return $n;
	}

	/**
	 * Runs on both storages.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_link_and_unlink( bool $hpos ) {
		$this->storage( $hpos );
		$alice = self::factory()->user->create();
		$site  = $this->site( $alice );
		$order = $this->order( $alice );
		$id    = $order->get_id();
		$fired = 0;
		add_action(
			'perfportal_order_linked',
			function () use ( &$fired ) {
				++$fired;
			}
		);
		$this->assertTrue( OrderLinks::link( $order, $site, $alice ) );
		$this->assertSame( 1, $fired );
		$row = $this->row( $id );
		$this->assertSame( 'processing', $row['status'] );
		$this->assertTrue( OrderLinks::link( $order, $site, $alice ) );
		$site2 = $this->site( $alice );
		$this->assertTrue( OrderLinks::link( $order, $site2, $alice ) );
		$this->assertSame( (string) $site2, $this->row( $id )['site_id'] );
		$this->assertTrue( OrderLinks::unlink( $id ) );
		$this->assertNull( $this->row( $id ) );
		$this->assertTrue( OrderLinks::unlink( $id ) );
	}

	/**
	 * A checkout draft placed: the status and the creation date follow the order, on both storages.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_placed_draft_takes_new_status_and_date( bool $hpos ) {
		$this->storage( $hpos );
		$alice = self::factory()->user->create();
		$order = $this->order( $alice, 'checkout-draft' );
		$id    = $order->get_id();
		OrderLinks::link( $order, $this->site( $alice ), $alice );
		$this->assertSame( 'checkout-draft', $this->row( $id )['status'] );

		$order->set_date_created( 1614834367 ); // 2021-03-04 05:06:07 UTC.
		$order->update_status( 'pending' );
		$this->assertSame( 'pending', $this->row( $id )['status'] );
		$this->assertSame( '2021-03-04 05:06:07', $this->row( $id )['created_gmt'] );
	}

	/**
	 * HPOS: trash, untrash and delete go through the order's own calls, which fire WooCommerce's hooks.
	 */
	public function test_hpos_trash_untrash_delete() {
		$this->storage( true );
		$alice = self::factory()->user->create();
		$order = $this->order( $alice );
		$id    = $order->get_id();
		OrderLinks::link( $order, $this->site( $alice ), $alice );

		$this->assertSame( 1, $this->count_ours( fn() => $order->update_status( 'completed' ) ) );
		$this->assertSame( 'completed', $this->row( $id )['status'] );
		$order->update_status( 'processing' );
		$this->assertSame( 'processing', $this->row( $id )['status'] );

		// Trashing leaves the object we hold with id 0, so the next steps use a fresh copy of the order.
		$order->delete( false );
		$this->assertSame( 'trash', $this->row( $id )['status'] );

		wc_get_order( $id )->untrash();
		$this->assertSame( 'processing', $this->row( $id )['status'] );

		$this->assertInstanceOf( \WC_Order::class, wc_get_order( $id ) );
		wc_get_order( $id )->delete( true );
		$this->assertNull( $this->row( $id ) );
	}

	/**
	 * Posts storage: trash, untrash and delete go through the post functions, which the orders list uses.
	 */
	public function test_posts_trash_untrash_delete() {
		$this->storage( false );
		$alice = self::factory()->user->create();
		$order = $this->order( $alice );
		$id    = $order->get_id();
		OrderLinks::link( $order, $this->site( $alice ), $alice );

		$this->assertSame( 1, $this->count_ours( fn() => $order->update_status( 'completed' ) ) );
		$this->assertSame( 'completed', $this->row( $id )['status'] );
		$order->update_status( 'processing' );
		$this->assertSame( 'processing', $this->row( $id )['status'] );

		wp_trash_post( $id );
		$this->assertSame( 'trash', $this->row( $id )['status'] );

		wp_untrash_post( $id );
		$this->assertSame( 'processing', $this->row( $id )['status'] );

		$this->assertInstanceOf( \WC_Order::class, wc_get_order( $id ) );
		wp_delete_post( $id, true );
		$this->assertNull( $this->row( $id ) );
	}

	/**
	 * Runs on both storages.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_unlinked_status_change_costs_one_query( bool $hpos ) {
		$this->storage( $hpos );
		$order = $this->order( self::factory()->user->create() );
		$this->assertSame( 1, $this->count_ours( fn() => $order->update_status( 'completed' ) ) );
		$this->assertNull( $this->row( $order->get_id() ) );
	}

	/**
	 * Runs on both storages.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_save_costs_a_query_only_when_the_date_changes( bool $hpos ) {
		$this->storage( $hpos );
		$alice = self::factory()->user->create();
		$order = $this->order( $alice );
		OrderLinks::link( $order, $this->site( $alice ), $alice );
		$order->set_billing_phone( '555' );
		$this->assertSame( 0, $this->count_ours( fn() => $order->save() ) );
		$order->set_date_created( '2020-01-02 03:04:05' );
		$this->assertSame( 1, $this->count_ours( fn() => $order->save() ) );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', $order->get_date_created()->getTimestamp() ), $this->row( $order->get_id() )['created_gmt'] );
	}

	/**
	 * Runs on both storages.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_three_way_check( bool $hpos ) {
		global $wpdb;
		$this->storage( $hpos );
		$alice = self::factory()->user->create();
		$bob   = self::factory()->user->create();
		$site  = $this->site( $alice );
		$order = $this->order( $alice );
		$id    = $order->get_id();
		OrderLinks::link( $order, $site, $alice );
		$this->assertSame( 1, $this->count_ours( fn() => $this->assertSame( $site, perfportal_get_order_site( $id )['id'] ) ) );

		$wpdb->update( Lifecycle::links_table(), array( 'customer_id' => $bob ), array( 'order_id' => $id ) ); // phpcs:ignore WordPress.DB
		$this->assertNull( perfportal_get_order_site( $id ) );
		$this->assertNotContains( $id, OrderLinks::order_ids_for_site( $alice, $site, 1 )['ids'] );

		$wpdb->update( Lifecycle::links_table(), array( 'customer_id' => $alice ), array( 'order_id' => $id ) ); // phpcs:ignore WordPress.DB
		$wpdb->delete( Lifecycle::sites_table(), array( 'id' => $site ) ); // phpcs:ignore WordPress.DB
		$this->assertNull( perfportal_get_order_site( $id ) );

		$guest = $this->order( 0 );
		$this->assertSame( 0, $this->count_ours( fn() => $this->assertNull( perfportal_get_order_site( $guest->get_id() ) ) ) );
	}

	public function test_order_ids_for_site_pages() {
		global $wpdb;
		$alice = self::factory()->user->create();
		$site  = $this->site( $alice );
		for ( $i = 1; $i <= 47; $i++ ) {
			$status = 46 === $i ? 'trash' : ( 47 === $i ? 'checkout-draft' : 'completed' );
			$wpdb->insert( // phpcs:ignore WordPress.DB
				Lifecycle::links_table(),
				array(
					'order_id'    => 1000 + $i,
					'site_id'     => $site,
					'customer_id' => $alice,
					'status'      => $status,
					'created_gmt' => gmdate( 'Y-m-d H:i:s', 1700000000 + $i ),
				)
			); // phpcs:ignore WordPress.DB
		}
		$sizes = array();
		foreach ( array( 1, 2, 3 ) as $page ) {
			$res     = array();
			$n       = $this->count_ours(
				function () use ( &$res, $alice, $site, $page ) {
					$res = OrderLinks::order_ids_for_site( $alice, $site, $page );
				}
			);
			$sizes[] = count( $res['ids'] );
			$this->assertSame( 45, $res['total'] );
			$this->assertSame( 47, $res['any'] );
			$this->assertSame( 2, $n );
		}
		$this->assertSame( array( 20, 20, 5 ), $sizes );
		$this->assertSame( 1045, OrderLinks::order_ids_for_site( $alice, $site, 1 )['ids'][0] );
	}

	public function test_nothing_without_tables() {
		$alice = self::factory()->user->create();
		$order = $this->order( $alice );
		delete_option( Lifecycle::OPT_VERSION );
		$empty = array(
			'ids'   => array(),
			'total' => 0,
			'any'   => 0,
		);
		$n     = $this->count_ours(
			function () use ( $order, $alice, $empty ) {
				$this->assertFalse( OrderLinks::link( $order, 1, $alice ) );
				$this->assertNull( OrderLinks::site_for_order( $order ) );
				$this->assertSame( $empty, OrderLinks::order_ids_for_site( $alice, 1, 1 ) );
				$order->update_status( 'completed' );
			}
		);
		$this->assertSame( 0, $n );
	}
}

<?php
/**
 * The customer-changed rule: an order that moves to another customer loses its job site (SPEC F4).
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
class CustomerChangedTest extends WP_UnitTestCase {

	const NOTE = 'Job site removed: the order now belongs to another customer.';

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
		);
		return (int) $wpdb->insert_id;
	}

	private function order( int $customer ): \WC_Order {
		$order = new \WC_Order();
		$order->set_customer_id( $customer );
		$order->set_status( 'processing' );
		$order->save();
		return $order;
	}

	private function linked( int $customer, int $site ): \WC_Order {
		$order = $this->order( $customer );
		OrderLinks::link( $order, $site, $customer );
		return $order;
	}

	private function has_link( int $order_id ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT order_id FROM `' . Lifecycle::links_table() . '` WHERE order_id = %d', $order_id ) ); // phpcs:ignore WordPress.DB
	}

	private function notes( int $order_id ): array {
		return array_values(
			array_filter(
				wc_get_order_notes( array( 'order_id' => $order_id ) ),
				fn( $n ) => self::NOTE === $n->content && ! $n->customer_note
			)
		);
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
	public function test_reassigned_order_loses_its_link( bool $hpos ) {
		$this->storage( $hpos );
		$alice = self::factory()->user->create();
		$bob   = self::factory()->user->create();
		$site  = $this->site( $alice );
		$this->linked( $alice, $site );
		$order = $this->linked( $alice, $site );
		$this->assertSame( 2, OrderLinks::counts_for_sites( $alice, array( $site ) )[ $site ]['orders'] );

		$order->set_customer_id( $bob );
		$order->save();

		$this->assertFalse( $this->has_link( $order->get_id() ) );
		$this->assertCount( 1, $this->notes( $order->get_id() ) );
		$this->assertSame( 1, OrderLinks::counts_for_sites( $alice, array( $site ) )[ $site ]['orders'] );
	}

	/**
	 * Runs on both storages.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_rest_update_removes_link( bool $hpos ) {
		$this->storage( $hpos );
		$alice = self::factory()->user->create();
		$bob   = self::factory()->user->create();
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		// The test site has no shop manager role; give this administrator what WooCommerce asks for.
		add_filter(
			'user_has_cap',
			function ( $allcaps ) {
				return array_merge(
					$allcaps,
					array(
						'edit_shop_orders'        => true,
						'edit_others_shop_orders' => true,
						'read_shop_orders'        => true,
						'manage_woocommerce'      => true,
					)
				);
			}
		);
		wp_set_current_user( $admin );
		$order = $this->linked( $alice, $this->site( $alice ) );

		$request = new \WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
		$request->set_body_params( array( 'customer_id' => $bob ) );
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );

		$this->assertFalse( $this->has_link( $order->get_id() ) );
		$this->assertCount( 1, $this->notes( $order->get_id() ) );
	}

	/**
	 * Runs on both storages.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_guest_order_loses_its_link( bool $hpos ) {
		$this->storage( $hpos );
		$alice = self::factory()->user->create();
		$order = $this->linked( $alice, $this->site( $alice ) );
		$order->set_customer_id( 0 );
		$order->save();
		$this->assertFalse( $this->has_link( $order->get_id() ) );
		$this->assertCount( 1, $this->notes( $order->get_id() ) );
	}

	/**
	 * Runs on both storages.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_unchanged_customer_keeps_link_and_costs_nothing( bool $hpos ) {
		$this->storage( $hpos );
		$alice = self::factory()->user->create();
		$order = $this->linked( $alice, $this->site( $alice ) );
		$n     = $this->count_ours(
			function () use ( $order ) {
				$order->add_meta_data( 'x', 'y' );
				$order->save();
			}
		);
		$this->assertSame( 0, $n );
		$this->assertTrue( $this->has_link( $order->get_id() ) );
		$this->assertCount( 0, $this->notes( $order->get_id() ) );
	}

	/**
	 * Runs on both storages.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_unlinked_order_one_delete_no_note( bool $hpos ) {
		$this->storage( $hpos );
		$alice = self::factory()->user->create();
		$bob   = self::factory()->user->create();
		$order = $this->order( $alice );
		$n     = $this->count_ours(
			function () use ( $order, $bob ) {
				$order->set_customer_id( $bob );
				$order->save();
			}
		);
		$this->assertSame( 1, $n );
		$this->assertCount( 0, $this->notes( $order->get_id() ) );
	}

	/**
	 * Runs on both storages.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_missing_tables_do_nothing( bool $hpos ) {
		$this->storage( $hpos );
		$alice = self::factory()->user->create();
		$bob   = self::factory()->user->create();
		$order = $this->order( $alice );
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::sites_table() . '`, `' . Lifecycle::links_table() . '`' ); // phpcs:ignore WordPress.DB
		delete_option( Lifecycle::OPT_VERSION );
		$order->set_customer_id( $bob );
		$this->assertNotEmpty( $order->save() );
		$this->assertCount( 0, $this->notes( $order->get_id() ) );
		$this->assertSame( '', $wpdb->last_error );
	}
}

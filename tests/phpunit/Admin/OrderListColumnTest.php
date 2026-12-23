<?php
/**
 * Admin\OrderScreen: the Job site column on the HPOS and posts Orders lists (SPEC §8 F4).
 *
 * Kept apart from OrderScreenTest so each file stays under the size limit.
 *
 * @package Performant\CustomerPortal
 */

// phpcs:disable WordPress.NamingConventions -- WooCommerce's own hook names, which the tests fire.

namespace Performant\CustomerPortal\Tests\Admin;

use Performant\CustomerPortal\Admin\OrderScreen;
use Performant\CustomerPortal\Lifecycle;
use WP_UnitTestCase;

/**
 * The column is added by the same hooks on both storages; each case checks both filter pairs.
 */
class OrderListColumnTest extends WP_UnitTestCase {

	/**
	 * WooCommerce's default columns, as far as the placement matters.
	 *
	 * @return array<string,string>
	 */
	private function base_columns(): array {
		return array(
			'cb'               => '<input type="checkbox" />',
			'order_number'     => 'Order',
			'order_date'       => 'Date',
			'shipping_address' => 'Ship to',
			'order_total'      => 'Total',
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
		OrderScreen::register();
	}

	public function tear_down() {
		remove_all_filters( 'manage_woocommerce_page_wc-orders_columns' );
		remove_all_filters( 'manage_edit-shop_order_columns' );
		remove_all_actions( 'manage_woocommerce_page_wc-orders_custom_column' );
		remove_all_actions( 'manage_shop_order_posts_custom_column' );
		remove_all_filters( 'perfportal_site_label' );
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::sites_table() . '`, `' . Lifecycle::links_table() . '`' ); // phpcs:ignore WordPress.DB
		delete_option( Lifecycle::OPT_VERSION );
		delete_option( Lifecycle::OPT_STATE );
		parent::tear_down();
	}

	private function site( int $customer, string $name ): int {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB
			Lifecycle::sites_table(),
			array(
				'customer_id' => $customer,
				'name'        => $name,
				'status'      => 'active',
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

	/**
	 * What a cell prints, through the HPOS hook (the order) and the posts hook (the post id).
	 *
	 * @param \WC_Order $order The order.
	 * @return array{string,string}
	 */
	private function cells( \WC_Order $order ): array {
		ob_start();
		do_action( 'manage_woocommerce_page_wc-orders_custom_column', 'perfportal_job_site', $order );
		$hpos = (string) ob_get_clean();
		ob_start();
		do_action( 'manage_shop_order_posts_custom_column', 'perfportal_job_site', $order->get_id() );
		$posts = (string) ob_get_clean();
		return array( $hpos, $posts );
	}

	public function test_column_follows_ship_to_on_both_storages() {
		$expected = array( 'cb', 'order_number', 'order_date', 'shipping_address', 'perfportal_job_site', 'order_total' );
		$this->assertSame( $expected, array_keys( apply_filters( 'manage_woocommerce_page_wc-orders_columns', $this->base_columns() ) ) );
		$this->assertSame( $expected, array_keys( apply_filters( 'manage_edit-shop_order_columns', $this->base_columns() ) ) );
	}

	public function test_column_is_last_when_ship_to_is_absent() {
		$columns = $this->base_columns();
		unset( $columns['shipping_address'] );
		$expected = array( 'cb', 'order_number', 'order_date', 'order_total', 'perfportal_job_site' );
		$this->assertSame( $expected, array_keys( apply_filters( 'manage_woocommerce_page_wc-orders_columns', $columns ) ) );
		$this->assertSame( $expected, array_keys( apply_filters( 'manage_edit-shop_order_columns', $columns ) ) );
	}

	public function test_column_title_is_job_site() {
		$columns = apply_filters( 'manage_woocommerce_page_wc-orders_columns', $this->base_columns() );
		$this->assertSame( 'Job site', $columns['perfportal_job_site'] );
	}

	public function test_linked_order_shows_the_site_name_on_both_storages() {
		$site  = $this->site( 21, 'Smith residence' );
		$order = $this->order( 21 );
		\Performant\CustomerPortal\OrderLinks::link( $order, $site, 21 );

		list( $hpos, $posts ) = $this->cells( $order );
		$this->assertSame( 'Smith residence', $hpos );
		$this->assertSame( 'Smith residence', $posts );
	}

	public function test_unlinked_guest_and_foreign_orders_show_a_dash() {
		$this->site( 21, 'Smith residence' );
		$unlinked = $this->order( 21 );

		list( $hpos, $posts ) = $this->cells( $unlinked );
		$this->assertSame( '—', $hpos );
		$this->assertSame( '—', $posts );

		$guest = $this->order( 0 );

		list( $hpos, $posts ) = $this->cells( $guest );
		$this->assertSame( '—', $hpos );
		$this->assertSame( '—', $posts );

		// A link row for customer 21 whose order now belongs to customer 22: the three-way check fails.
		$site  = $this->site( 21, 'Moved' );
		$order = $this->order( 21 );
		\Performant\CustomerPortal\OrderLinks::link( $order, $site, 21 );
		$order->set_customer_id( 22 );
		$order->save();
		list( $hpos, $posts ) = $this->cells( wc_get_order( $order->get_id() ) );
		$this->assertSame( '—', $hpos );
		$this->assertSame( '—', $posts );
	}

	public function test_label_filter_runs_in_the_orders_context() {
		$site  = $this->site( 21, 'Smith residence' );
		$order = $this->order( 21 );
		\Performant\CustomerPortal\OrderLinks::link( $order, $site, 21 );
		add_filter(
			'perfportal_site_label',
			fn( $label, $s, $context ) => $context . ':' . $label,
			10,
			3
		);

		list( $hpos, $posts ) = $this->cells( $order );
		$this->assertSame( 'orders:Smith residence', $hpos );
		$this->assertSame( 'orders:Smith residence', $posts );
	}

	public function test_name_is_escaped() {
		$site  = $this->site( 21, 'Bob & "Sons" <b>yard</b> 🏗' );
		$order = $this->order( 21 );
		\Performant\CustomerPortal\OrderLinks::link( $order, $site, 21 );

		list( $hpos, $posts ) = $this->cells( $order );
		foreach ( array( $hpos, $posts ) as $cell ) {
			$this->assertStringNotContainsString( '<b>', $cell );
			$this->assertStringContainsString( '&lt;b&gt;yard', $cell );
			$this->assertStringContainsString( '&amp;', $cell );
			$this->assertStringContainsString( '🏗', $cell );
		}
	}

	public function test_tables_missing_shows_a_dash_and_no_query() {
		$site  = $this->site( 21, 'Smith residence' );
		$order = $this->order( 21 );
		\Performant\CustomerPortal\OrderLinks::link( $order, $site, 21 );
		delete_option( Lifecycle::OPT_VERSION );

		global $wpdb;
		$n      = 0;
		$filter = function ( $sql ) use ( &$n ) {
			if ( false !== strpos( $sql, Lifecycle::sites_table() ) || false !== strpos( $sql, Lifecycle::links_table() ) ) {
				++$n;
			}
			return $sql;
		};
		add_filter( 'query', $filter );
		list( $hpos, $posts ) = $this->cells( $order );
		remove_filter( 'query', $filter );

		$this->assertSame( '—', $hpos );
		$this->assertSame( '—', $posts );
		$this->assertSame( 0, $n );
	}

	public function test_ten_cells_cost_at_most_ten_queries_of_ours() {
		$site   = $this->site( 21, 'Smith residence' );
		$orders = array();
		for ( $i = 0; $i < 10; $i++ ) {
			$order = $this->order( 21 );
			\Performant\CustomerPortal\OrderLinks::link( $order, $site, 21 );
			$orders[] = $order;
		}

		global $wpdb;
		$n      = 0;
		$filter = function ( $sql ) use ( &$n ) {
			if ( false !== strpos( $sql, Lifecycle::sites_table() ) || false !== strpos( $sql, Lifecycle::links_table() ) ) {
				++$n;
			}
			return $sql;
		};
		add_filter( 'query', $filter );
		foreach ( $orders as $order ) {
			ob_start();
			do_action( 'manage_shop_order_posts_custom_column', 'perfportal_job_site', $order->get_id() );
			ob_end_clean();
		}
		remove_filter( 'query', $filter );

		$this->assertLessThanOrEqual( 10, $n );
	}
}

<?php
/**
 * OrderDisplay: the Job site column and the view-order line (SPEC §8 F2).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests\Account;

use Performant\CustomerPortal\Account\Endpoint;
use Performant\CustomerPortal\Account\OrderDisplay;
use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\Settings;

require_once __DIR__ . '/PortalPageTestCase.php';

/**
 * Calls the hook callbacks the way WooCommerce's templates do.
 */
class OrderDisplayTest extends PortalPageTestCase {

	/**
	 * Another customer.
	 *
	 * @var int
	 */
	private $bob;

	/**
	 * Queries of ours seen.
	 *
	 * @var int
	 */
	private $queries = 0;

	public function set_up() {
		parent::set_up();
		$this->bob = self::factory()->user->create();
		OrderDisplay::register();
		Settings::forget_cache();
	}

	public function tear_down() {
		global $wp;
		$wp->query_vars = array();
		remove_all_filters( 'perfportal_enabled_for_user' );
		remove_all_filters( 'perfportal_site_label' );
		remove_filter( 'query', array( $this, 'count_query' ) );
		Settings::forget_cache();
		parent::tear_down();
	}

	public function count_query( $sql ) {
		if ( false !== strpos( $sql, Lifecycle::links_table() ) || false !== strpos( $sql, Lifecycle::sites_table() ) ) {
			++$this->queries;
		}
		return $sql;
	}

	private function order( $customer = null ) {
		$order = new \WC_Order();
		$order->set_customer_id( $customer ?? $this->alice );
		$order->set_status( 'processing' );
		$order->save();
		return $order;
	}

	private function linked_order( $site ) {
		$order = $this->order();
		$this->link( $order->get_id(), $site, 'processing', '2026-01-01 00:00:00' );
		return $order;
	}

	private function cell( $order ) {
		// phpcs:ignore WordPress.NamingConventions
		return $this->capture( fn() => do_action( 'woocommerce_my_account_my_orders_column_' . OrderDisplay::COLUMN, $order ) );
	}

	private function columns( array $columns ) {
		return apply_filters( 'woocommerce_account_orders_columns', $columns ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
	}

	private function line( $order, $endpoint = 'view-order' ) {
		global $wp;
		$wp->query_vars = array( $endpoint => (string) $order->get_id() );
		return $this->capture( fn() => do_action( 'woocommerce_order_details_after_order_table', $order ) );
	}

	public function test_column_after_date() {
		$cols = $this->columns(
			array(
				'order-number' => 'Order',
				'order-date'   => 'Date',
				'order-status' => 'Status',
			)
		);
		$this->assertSame( array( 'order-number', 'order-date', 'perfportal-job-site', 'order-status' ), array_keys( $cols ) );
		$this->assertSame( 'Job site', $cols['perfportal-job-site'] );
		$cols = $this->columns( array( 'order-number' => 'Order' ) );
		$this->assertSame( 'perfportal-job-site', array_key_last( $cols ) );
	}

	public function test_cell_name_or_dash() {
		$site = $this->smith();
		$this->assertSame( 'Smith residence', $this->cell( $this->linked_order( $site ) ) );
		$this->assertSame( '—', $this->cell( $this->order() ) );
	}

	public function test_line_with_and_without_reference() {
		$site = $this->smith();
		$html = $this->line( $this->linked_order( $site ) );
		$this->assertStringContainsString( 'Job site: <a href="', $html );
		$this->assertStringContainsString( esc_url( Endpoint::url( $site . '/' ) ), $html );
		$this->assertStringContainsString( '>Smith residence (J-104)</a>', $html );
		$extra = array(
			'name'      => 'Lake house',
			'reference' => '',
		);
		$lake  = $this->smith( $extra );
		$this->assertStringContainsString( '>Lake house</a>', $this->line( $this->linked_order( $lake ) ) );
	}

	public function test_other_endpoints_print_nothing() {
		$order = $this->linked_order( $this->smith() );
		foreach ( array( $this->alice, $this->bob, 0 ) as $user ) {
			wp_set_current_user( $user );
			foreach ( array( 'order-received', 'order-pay' ) as $endpoint ) {
				$this->assertSame( '', $this->line( $order, $endpoint ), "$user $endpoint" );
			}
		}
	}

	public function test_another_customer_sees_nothing_and_no_query() {
		$order = $this->linked_order( $this->smith() );
		wp_set_current_user( $this->bob );
		add_filter( 'query', array( $this, 'count_query' ) );
		$this->assertSame( '', $this->line( $order ) );
		$this->assertSame( '—', $this->cell( $order ) );
		$this->assertSame( 0, $this->queries );
	}

	public function test_link_with_other_customer_shows_nothing() {
		global $wpdb;
		$order = $this->linked_order( $this->smith() );
		$wpdb->update( Lifecycle::links_table(), array( 'customer_id' => $this->bob ), array( 'order_id' => $order->get_id() ) ); // phpcs:ignore WordPress.DB
		foreach ( array( $this->alice, $this->bob ) as $user ) {
			wp_set_current_user( $user );
			$this->assertSame( '—', $this->cell( $order ) );
			$this->assertSame( '', $this->line( $order ) );
		}
	}

	public function test_disabled_user_and_label_filter() {
		$order = $this->linked_order( $this->smith() );
		add_filter( 'perfportal_site_label', fn( $label, $site, $context ) => $context . ':' . $label, 10, 3 );
		$this->assertSame( 'orders:Smith residence', $this->cell( $order ) );
		$this->assertStringContainsString( '>view-order:Smith residence (J-104)</a>', $this->line( $order ) );
		add_filter( 'perfportal_enabled_for_user', '__return_false' );
		Settings::forget_cache();
		$this->assertArrayNotHasKey( 'perfportal-job-site', $this->columns( array( 'order-date' => 'Date' ) ) );
		$this->assertSame( '—', $this->cell( $order ) );
		$this->assertSame( '', $this->line( $order ) );
	}

	public function test_query_counts() {
		$order = $this->linked_order( $this->smith() );
		add_filter( 'query', array( $this, 'count_query' ) );
		$this->cell( $order );
		$this->assertSame( 1, $this->queries );
		$this->queries = 0;
		$this->line( $order );
		$this->assertSame( 1, $this->queries );
	}
}

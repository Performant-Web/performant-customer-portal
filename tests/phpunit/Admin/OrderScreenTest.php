<?php
/**
 * Admin\OrderScreen: the box and its save, on both order storages (SPEC §8 F4).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests\Admin;

use Performant\CustomerPortal\Admin\OrderScreen;
use Performant\CustomerPortal\Lifecycle;
use WP_UnitTestCase;

/**
 * Each case runs with HPOS on, off, and on with compatibility sync.
 */
class OrderScreenTest extends WP_UnitTestCase {

	/**
	 * The storage modes: HPOS, sync on.
	 *
	 * @return array<string,array{bool,bool}>
	 */
	public function storages(): array {
		return array(
			'hpos'      => array( true, false ),
			'posts'     => array( false, false ),
			'hpos+sync' => array( true, true ),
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
		// The test site has no WooCommerce roles; give sam the capability WooCommerce gives shop managers.
		$sam = self::factory()->user->create_and_get( array( 'role' => 'shop_manager' ) );
		$sam->add_cap( 'edit_shop_orders' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
		wp_set_current_user( $sam->ID );
		\WC_Admin_Meta_Boxes::$meta_box_errors = array();
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::sites_table() . '`, `' . Lifecycle::links_table() . '`' ); // phpcs:ignore WordPress.DB
		delete_option( Lifecycle::OPT_VERSION );
		delete_option( Lifecycle::OPT_STATE );
		$_POST = array();
		parent::tear_down();
	}

	private function storage( bool $hpos, bool $sync ): void {
		// Filters, not options: WooCommerce refuses to switch storage while orders are out of sync.
		add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', fn() => $hpos ? 'yes' : 'no' );
		add_filter( 'pre_option_woocommerce_custom_orders_table_data_sync_enabled', fn() => $sync ? 'yes' : 'no' );
	}

	private function site( int $customer, string $name, string $status = 'active' ): int {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB
			Lifecycle::sites_table(),
			array(
				'customer_id' => $customer,
				'name'        => $name,
				'status'      => $status,
			)
		);
		return (int) $wpdb->insert_id;
	}

	private function order( int $customer, string $status = 'processing' ): \WC_Order {
		$order = new \WC_Order();
		$order->set_customer_id( $customer );
		$order->set_status( $status );
		$order->save();
		return $order;
	}

	private function linked( int $order_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT site_id FROM `' . Lifecycle::links_table() . '` WHERE order_id = %d', $order_id ) ); // phpcs:ignore WordPress.DB
	}

	private function notes( int $order_id ): array {
		$all = array_map( fn( $n ) => $n->content, wc_get_order_notes( array( 'order_id' => $order_id ) ) );
		return array_values( array_filter( $all, fn( $c ) => 0 === strpos( $c, 'Job site' ) ) );
	}

	private function post( int $chosen, int $was, string $nonce = '' ): void {
		$_POST = array(
			OrderScreen::NONCE    => '' === $nonce ? wp_create_nonce( OrderScreen::NONCE ) : $nonce,
			'perfportal_site_id'  => (string) $chosen,
			'perfportal_site_was' => (string) $was,
		);
	}

	private function box( \WC_Order $order ): string {
		ob_start();
		OrderScreen::render( $order );
		return (string) ob_get_clean();
	}

	/**
	 * One case per storage.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether HPOS is on.
	 * @param bool $sync Whether compatibility sync is on.
	 */
	public function test_box_is_registered_on_the_storage_screen( bool $hpos, bool $sync ) {
		$this->storage( $hpos, $sync );
		$screen = $hpos ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		$this->assertSame( $screen, OrderScreen::screen_id() );
		global $wp_meta_boxes;
		unset( $wp_meta_boxes[ $screen ] );
		OrderScreen::add_box();
		$this->assertArrayHasKey( 'perfportal-job-site', $wp_meta_boxes[ $screen ]['side']['default'] );
	}

	/**
	 * One case per storage.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether HPOS is on.
	 * @param bool $sync Whether compatibility sync is on.
	 */
	public function test_box_offers_only_the_customers_sites_and_draws_in_two_queries( bool $hpos, bool $sync ) {
		$this->storage( $hpos, $sync );
		$this->site( 21, 'Smith residence' );
		$this->site( 21, 'Old job', 'archived' );
		$this->site( 21, 'Alpha' );
		$this->site( 22, "Bob's yard" );
		$order = $this->order( 21, 'processing' );

		$n      = 0;
		$filter = function ( $sql ) use ( &$n ) {
			if ( false !== strpos( $sql, Lifecycle::sites_table() ) || false !== strpos( $sql, Lifecycle::links_table() ) ) {
				++$n;
			}
			return $sql;
		};
		add_filter( 'query', $filter );
		$html = $this->box( $order );
		remove_filter( 'query', $filter );

		$this->assertSame( 2, $n );
		$this->assertStringNotContainsString( 'Bob', $html );
		$this->assertSame( 4, substr_count( $html, '<option' ) );
		$this->assertLessThan( strpos( $html, 'Smith residence' ), strpos( $html, 'Alpha' ) );
		$this->assertLessThan( strpos( $html, 'Old job (archived)' ), strpos( $html, 'Smith residence' ) );
		$this->assertLessThan( strpos( $html, 'Alpha' ), strpos( $html, 'No job site' ) );
	}

	/**
	 * One case per storage.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether HPOS is on.
	 * @param bool $sync Whether compatibility sync is on.
	 */
	public function test_set_change_and_remove( bool $hpos, bool $sync ) {
		$this->storage( $hpos, $sync );
		$one   = $this->site( 21, 'Smith residence' );
		$two   = $this->site( 21, 'Other' );
		$order = $this->order( 21 );

		$this->post( $one, 0 );
		OrderScreen::save( $order->get_id() );
		$this->assertSame( $one, $this->linked( $order->get_id() ) );
		$this->assertSame( array( "Job site set to #$one." ), $this->notes( $order->get_id() ) );

		$this->post( $two, $one );
		OrderScreen::save( $order->get_id() );
		$this->assertSame( $two, $this->linked( $order->get_id() ) );
		$this->assertContains( "Job site changed from #$one to #$two.", $this->notes( $order->get_id() ) );

		$this->post( 0, $two );
		OrderScreen::save( $order->get_id() );
		$this->assertSame( 0, $this->linked( $order->get_id() ) );
		$this->assertContains( 'Job site removed.', $this->notes( $order->get_id() ) );
	}

	/**
	 * One case per storage.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether HPOS is on.
	 * @param bool $sync Whether compatibility sync is on.
	 */
	public function test_another_customers_site_is_refused( bool $hpos, bool $sync ) {
		$this->storage( $hpos, $sync );
		$mine  = $this->site( 21, 'Mine' );
		$bobs  = $this->site( 22, 'Bobs' );
		$order = $this->order( 21 );
		$this->post( $mine, 0 );
		OrderScreen::save( $order->get_id() );

		$this->post( $bobs, $mine );
		OrderScreen::save( $order->get_id() );
		$this->assertSame( $mine, $this->linked( $order->get_id() ) );
		$this->assertCount( 1, $this->notes( $order->get_id() ) );
		$this->assertContains( "That job site belongs to another customer, so the order's job site wasn't changed.", \WC_Admin_Meta_Boxes::$meta_box_errors );
	}

	/**
	 * One case per storage.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether HPOS is on.
	 * @param bool $sync Whether compatibility sync is on.
	 */
	public function test_unchanged_bad_nonce_and_no_capability_do_nothing( bool $hpos, bool $sync ) {
		$this->storage( $hpos, $sync );
		$one   = $this->site( 21, 'One' );
		$order = $this->order( 21 );

		global $wpdb;
		$n      = 0;
		$filter = function ( $sql ) use ( &$n ) {
			if ( false !== strpos( $sql, Lifecycle::sites_table() ) || false !== strpos( $sql, Lifecycle::links_table() ) ) {
				++$n;
			}
			return $sql;
		};
		add_filter( 'query', $filter );
		$this->post( 0, 0 );
		OrderScreen::save( $order->get_id() );
		remove_filter( 'query', $filter );
		$this->assertSame( 0, $n );

		$this->post( $one, 0, 'bad' );
		OrderScreen::save( $order->get_id() );
		$this->assertSame( 0, $this->linked( $order->get_id() ) );

		$this->post( $one, 0 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );
		$_POST[ OrderScreen::NONCE ] = wp_create_nonce( OrderScreen::NONCE );
		OrderScreen::save( $order->get_id() );
		$this->assertSame( 0, $this->linked( $order->get_id() ) );
		$this->assertSame( array(), $this->notes( $order->get_id() ) );
	}

	/**
	 * One case per storage.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether HPOS is on.
	 * @param bool $sync Whether compatibility sync is on.
	 */
	public function test_guest_and_new_orders_show_text_and_no_select( bool $hpos, bool $sync ) {
		$this->storage( $hpos, $sync );
		$guest = $this->box( $this->order( 0 ) );
		$this->assertStringContainsString( "Guest orders can't have a job site.", html_entity_decode( $guest, ENT_QUOTES ) );
		$this->assertStringNotContainsString( '<select', $guest );
		$this->assertStringNotContainsString( 'perfportal-customer-sites', $guest );

		$new = $this->box( $this->order( 0, 'auto-draft' ) );
		$this->assertStringContainsString( 'Save the order with its customer first, then choose a job site.', $new );
		$this->assertStringNotContainsString( '<select', $new );
		$this->assertStringNotContainsString( 'perfportal-customer-sites', $new );
	}

	/**
	 * One case per storage.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether HPOS is on.
	 * @param bool $sync Whether compatibility sync is on.
	 */
	public function test_box_links_to_the_orders_customers_job_sites( bool $hpos, bool $sync ) {
		$this->storage( $hpos, $sync );
		$html = $this->box( $this->order( 21 ) );
		$this->assertStringContainsString( 'page=perfportal-customer-sites&#038;customer=21', $html );
		$this->assertStringNotContainsString( 'customer=22', $html );
		$this->assertStringContainsString( "Edit this customer's job sites", html_entity_decode( $html, ENT_QUOTES ) );
	}
}

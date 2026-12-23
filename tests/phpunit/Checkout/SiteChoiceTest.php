<?php
/**
 * SiteChoice: the check and the link on the classic checkout (SPEC F3).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests\Checkout;

use Performant\CustomerPortal\Checkout\SiteChoice;
use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\Settings;
use Performant\CustomerPortal\SiteRepository;
use WP_UnitTestCase;

/**
 * Calls the two hook callbacks with real orders.
 */
class SiteChoiceTest extends WP_UnitTestCase {

	use CheckoutLab;

	private const NOTE = 'Job site not recorded: it was archived or removed during checkout.';

	/**
	 * Customer alice.
	 *
	 * @var int
	 */
	private int $alice;

	/**
	 * Customer bob.
	 *
	 * @var int
	 */
	private int $bob;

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
		$this->alice = self::factory()->user->create();
		$this->bob   = self::factory()->user->create();
		SiteChoice::forget();
		Settings::forget_cache();
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::sites_table() . '`, `' . Lifecycle::links_table() . '`' ); // phpcs:ignore WordPress.DB
		delete_option( Lifecycle::OPT_VERSION );
		delete_option( Lifecycle::OPT_STATE );
		delete_option( Lifecycle::OPT_SETTINGS );
		SiteChoice::forget();
		Settings::forget_cache();
		unset( $_POST['perfportal_site_id'] );
		$this->lab_down();
		$_POST = array();
		parent::tear_down();
	}

	private function site( int $customer, string $name = 'Site', string $status = 'active' ): int {
		$id = SiteRepository::insert(
			$customer,
			array(
				'name'    => $name,
				'country' => 'CA',
			)
		);
		if ( 'active' !== $status ) {
			SiteRepository::set_status( $id, $customer, $status );
		}
		return $id;
	}

	private function order( int $customer ): \WC_Order {
		$order = new \WC_Order();
		$order->set_customer_id( $customer );
		$order->set_status( 'pending' );
		$order->save();
		return $order;
	}

	private function row( int $order_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM `' . Lifecycle::links_table() . '` WHERE order_id = %d', $order_id ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return $row ? $row : null;
	}

	/**
	 * Run the validation callback as the current user.
	 *
	 * @param mixed $posted The posted value.
	 */
	private function validate( $posted ): \WP_Error {
		$_POST['perfportal_site_id'] = (string) $posted;
		$errors                      = new \WP_Error();
		SiteChoice::on_validation( array(), $errors );
		return $errors;
	}

	private function process( \WC_Order $order ): void {
		SiteChoice::on_processed( $order->get_id(), array(), $order );
	}

	/**
	 * Count the queries issued from our own classes (not tests, WooCommerce or the status upkeep).
	 *
	 * @param callable $callback What to run.
	 */
	private function queries( callable $callback ): int {
		$n      = 0;
		$filter = function ( $sql ) use ( &$n ) {
			foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions
				$class = $frame['class'] ?? '';
				if ( 0 === strpos( $class, 'Performant\\CustomerPortal\\' ) && false === strpos( $class, '\\Tests\\' ) && false === strpos( $class, 'OrderLinkUpkeep' ) ) {
					++$n;
					break;
				}
			}
			return $sql;
		};
		add_filter( 'query', $filter );
		$callback();
		remove_filter( 'query', $filter );
		return $n;
	}

	public function test_offered_lists_active_sites_a_to_z_and_costs_one_query(): void {
		$b = $this->site( $this->alice, 'Beta' );
		$a = $this->site( $this->alice, 'Alpha' );
		$this->site( $this->alice, 'Gone', 'archived' );
		$this->site( $this->bob, 'Bobs' );
		$n = $this->queries(
			function () use ( &$one, &$two ) {
				$one = SiteChoice::offered( $this->alice );
				$two = SiteChoice::offered( $this->alice );
			}
		);
		$this->assertSame( array( $a, $b ), array_column( $one, 'id' ) );
		$this->assertSame( $one, $two );
		$this->assertSame( 1, $n );
	}

	private function ship_only_to( array $countries ): void {
		update_option( 'woocommerce_allowed_countries', 'specific' );
		update_option( 'woocommerce_specific_allowed_countries', $countries );
	}

	public function test_offered_leaves_out_sites_in_countries_the_store_no_longer_ships_to(): void {
		$this->ship_only_to( array( 'CA' ) );
		$ca = SiteRepository::insert(
			$this->alice,
			array(
				'name'    => 'Smith residence',
				'country' => 'CA',
			)
		);
		SiteRepository::insert(
			$this->alice,
			array(
				'name'    => 'Miami yard',
				'country' => 'US',
			)
		);
		$n = $this->queries(
			function () use ( &$offered ) {
				$offered = SiteChoice::offered( $this->alice );
			}
		);
		$this->assertSame( array( $ca ), array_column( $offered, 'id' ) );
		$this->assertSame( 1, $n );
	}

	public function test_offered_is_empty_when_every_site_is_in_an_unshipped_country(): void {
		$this->ship_only_to( array( 'CA' ) );
		SiteRepository::insert(
			$this->alice,
			array(
				'name'    => 'Miami yard',
				'country' => 'US',
			)
		);
		$this->assertSame( array(), SiteChoice::offered( $this->alice ) );
	}

	public function test_a_posted_site_in_an_unshipped_country_is_still_accepted_and_linked(): void {
		$this->ship_only_to( array( 'CA' ) );
		$us = SiteRepository::insert(
			$this->alice,
			array(
				'name'    => 'Miami yard',
				'country' => 'US',
			)
		);
		$this->assertSame(
			array(
				'state'   => 'accepted',
				'site_id' => $us,
			),
			SiteChoice::check( (string) $us, $this->alice )
		);
	}

	public function test_offered_is_empty_without_a_query_when_off(): void {
		$this->site( $this->alice );
		$this->assertSame( 0, $this->queries( fn() => $this->assertSame( array(), SiteChoice::offered( 0 ) ) ) );
		Settings::save(
			array(
				'label'    => Settings::default_label(),
				'slug'     => Lifecycle::DEFAULT_SLUG,
				'checkout' => false,
				'emails'   => false,
			),
			false
		);
		$this->assertSame( 0, $this->queries( fn() => $this->assertSame( array(), SiteChoice::offered( $this->alice ) ) ) );
		delete_option( Lifecycle::OPT_SETTINGS );
		add_filter( 'perfportal_enabled_for_user', '__return_false' );
		Settings::forget_cache();
		$this->assertSame( 0, $this->queries( fn() => $this->assertSame( array(), SiteChoice::offered( $this->alice ) ) ) );
	}

	public function test_another_customers_and_archived_sites_are_refused(): void {
		wp_set_current_user( $this->alice );
		$bobs     = $this->site( $this->bob );
		$archived = $this->site( $this->alice, 'Old', 'archived' );
		foreach ( array( $bobs, $archived, 99999 ) as $id ) {
			$errors = $this->validate( $id );
			$this->assertSame( array( "That job site can't be used. Choose another, or No job site." ), $errors->get_error_messages( 'perfportal_site' ) );
		}
	}

	public function test_guest_value_is_ignored(): void {
		$alices = $this->site( $this->alice );
		wp_set_current_user( 0 );
		$this->assertFalse( $this->validate( $alices )->has_errors() );
		$order = $this->order( 0 );
		$this->process( $order );
		$this->assertNull( $this->row( $order->get_id() ) );
	}

	public function test_setting_off_or_filter_leaves_links_alone(): void {
		wp_set_current_user( $this->alice );
		$site  = $this->site( $this->alice );
		$order = $this->order( $this->alice );
		$this->validate( $site );
		$this->process( $order );
		$this->assertNotNull( $this->row( $order->get_id() ) );

		add_filter( 'perfportal_enabled_for_user', '__return_false' );
		Settings::forget_cache();
		$this->assertFalse( $this->validate( $this->site( $this->bob ) )->has_errors() );
		$this->process( $order );
		$this->assertNotNull( $this->row( $order->get_id() ) );
	}

	public function test_latest_choice_wins_and_a_retry_is_quiet(): void {
		wp_set_current_user( $this->alice );
		$smith = $this->site( $this->alice, 'Smith residence' );
		$lake  = $this->site( $this->alice, 'Lake house' );
		$order = $this->order( $this->alice );

		$this->validate( $smith );
		$this->process( $order );
		$this->assertSame( $smith, (int) $this->row( $order->get_id() )['site_id'] );
		$this->validate( $lake );
		$this->process( $order );
		$this->validate( $lake );
		$this->process( $order );
		$this->assertSame( $lake, (int) $this->row( $order->get_id() )['site_id'] );
		$this->assertSame( array(), wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) );
		$this->validate( 0 );
		$this->process( $order );
		$this->assertNull( $this->row( $order->get_id() ) );
	}

	public function test_account_created_during_checkout_writes_nothing(): void {
		$site = $this->site( $this->alice );
		wp_set_current_user( 0 );
		$this->validate( $site );
		wp_set_current_user( $this->alice );
		$order = $this->order( $this->alice );
		$this->process( $order );
		$this->assertNull( $this->row( $order->get_id() ) );
		$this->assertSame( array(), wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) );
	}

	public function test_site_removed_before_writing_leaves_a_note(): void {
		wp_set_current_user( $this->alice );
		$site  = $this->site( $this->alice );
		$order = $this->order( $this->alice );
		$this->validate( $site );
		// Stands in for a callback of another plugin that runs before ours.
		SiteRepository::set_status( $site, $this->alice, 'archived' );
		$this->process( $order );
		$this->assertNull( $this->row( $order->get_id() ) );
		$notes = wc_get_order_notes( array( 'order_id' => $order->get_id() ) );
		$this->assertSame( self::NOTE, $notes[0]->content );
	}

	public function test_order_of_another_customer_loses_its_link(): void {
		wp_set_current_user( $this->alice );
		$order = $this->order( $this->bob );
		\Performant\CustomerPortal\OrderLinks::link( $order, $this->site( $this->bob ), $this->bob );
		$this->validate( $this->site( $this->alice ) );
		$this->process( $order );
		$this->assertNull( $this->row( $order->get_id() ) );
	}

	/**
	 * An order's data without notes, dates and meta.
	 *
	 * @param \WC_Order $order The order.
	 * @return array<string,mixed>
	 */
	private function strip( \WC_Order $order ): array {
		$data = $order->get_data();
		unset( $data['date_modified'], $data['date_created'], $data['meta_data'] );
		return json_decode( (string) wp_json_encode( $data ), true );
	}

	public function test_write_does_not_change_the_order_and_costs_are_bounded(): void {
		wp_set_current_user( $this->alice );
		$site   = $this->site( $this->alice );
		$order  = $this->order( $this->alice );
		$before = $this->strip( wc_get_order( $order->get_id() ) );
		$with   = $this->queries(
			function () use ( $site, $order ) {
				$this->validate( $site );
				$this->process( $order );
			}
		);
		$this->assertSame( $before, $this->strip( wc_get_order( $order->get_id() ) ) );
		$none = $this->queries(
			function () use ( $order ) {
				$this->validate( 0 );
				$this->process( $order );
			}
		);
		wp_set_current_user( 0 );
		$guest = $this->queries(
			function () use ( $site, $order ) {
				$this->validate( $site );
				$this->process( $order );
			}
		);
		$this->assertSame( array( 3, 1, 0 ), array( $with, $none, $guest ) );
	}

	/**
	 * The setups of SPEC §11 for the classic checkout.
	 *
	 * @return array<string,array{0:string,1:string,2:bool}>
	 */
	public function setups(): array {
		return array(
			'force shipping to the billing address' => array( 'billing_only', 'simple', false ),
			'a cart that needs no shipping'         => array( 'shipping', 'virtual', false ),
			'a different delivery address'          => array( 'shipping', 'simple', true ),
		);
	}

	/**
	 * One case per setup of the provider.
	 *
	 * @dataProvider setups
	 *
	 * @param string $destination woocommerce_ship_to_destination.
	 * @param string $product     Key of the product in the cart.
	 * @param bool   $elsewhere   Whether a delivery address is posted.
	 */
	public function test_each_setup_places_and_links_the_order_and_keeps_the_addresses( string $destination, string $product, bool $elsewhere ): void {
		$this->lab_up();
		update_option( 'woocommerce_ship_to_destination', $destination );
		$smith    = $this->site( $this->alice, 'Smith residence' );
		$baseline = $this->place_classic( 0, array( $this->lab[ $product ] ), $elsewhere );
		$linked   = $this->place_classic( $smith, array( $this->lab[ $product ] ), $elsewhere );
		$this->assert_linked_and_addresses_untouched( $linked->get_id(), $baseline->get_id(), $smith );
		if ( $elsewhere ) {
			$this->assertSame( '9 Pine Rd', $linked->get_shipping_address_1() );
		}
	}

	/**
	 * The three tax modes of SPEC §11.
	 *
	 * @return array<string,array{0:string}>
	 */
	public function tax_modes(): array {
		return array(
			'taxes off'                    => array( 'off' ),
			'prices entered excluding tax' => array( 'excl' ),
			'prices entered including tax' => array( 'incl' ),
		);
	}

	/**
	 * One case per setup of the provider.
	 *
	 * @dataProvider tax_modes
	 *
	 * @param string $mode off|excl|incl.
	 */
	public function test_totals_are_the_same_with_and_without_a_job_site( string $mode ): void {
		$this->lab_up();
		$this->tax_mode( $mode );
		$smith    = $this->site( $this->alice, 'Smith residence' );
		$cart     = array( $this->lab['simple'], $this->lab['variation'] );
		$without  = $this->place_classic( 0, $cart );
		$with     = $this->place_classic( $smith, $cart );
		$expected = $this->money( $without );
		$this->assertGreaterThan( 0, (float) $expected['total'] );
		$this->assertCount( 2, $expected['lines'] );
		$this->assertGreaterThan( 0, (float) $expected['shipping'], 'The cart pays for shipping, so the comparison covers it.' );
		$this->assertSame( 'off' === $mode, 0.0 === (float) $expected['tax'] );
		$this->assertSame( (string) wp_json_encode( $expected ), (string) wp_json_encode( $this->money( $with ) ) );
	}
}

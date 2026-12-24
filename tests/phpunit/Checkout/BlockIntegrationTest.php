<?php
/**
 * BlockIntegration: the Store API schema, the check and the link on the Checkout block (SPEC F3).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests\Checkout;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Performant\CustomerPortal\Checkout\BlockIntegration;
use Performant\CustomerPortal\Checkout\BlockScripts;
use Performant\CustomerPortal\Checkout\SiteChoice;
use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\Settings;
use Performant\CustomerPortal\SiteRepository;
use WP_UnitTestCase;

/**
 * Calls the hook callbacks with real orders and requests.
 */
class BlockIntegrationTest extends WP_UnitTestCase {

	use CheckoutLab;

	private const REFUSAL = "That job site can't be used. Choose another, or No job site.";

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
		if ( ! class_exists( 'WC_Order' ) || ! class_exists( RouteException::class ) ) {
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
		BlockIntegration::forget();
		Settings::forget_cache();
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::sites_table() . '`, `' . Lifecycle::links_table() . '`' ); // phpcs:ignore WordPress.DB
		// The next separate process deletes the orders earlier tests committed, and our upkeep needs the tables for that.
		Lifecycle::install();
		delete_option( Lifecycle::OPT_VERSION );
		delete_option( Lifecycle::OPT_STATE );
		delete_option( Lifecycle::OPT_SETTINGS );
		SiteChoice::forget();
		BlockIntegration::forget();
		Settings::forget_cache();
		$this->lab_down();
		parent::tear_down();
	}

	private function site( int $customer, string $name = 'Site', string $status = 'active' ): int {
		$id = SiteRepository::insert( $customer, array( 'name' => $name ) );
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

	/**
	 * Start a checkout request as the current user, then run the hook.
	 *
	 * @param \WC_Order $order The order.
	 * @param mixed     $value The site_id sent, or null to send none.
	 */
	private function submit( \WC_Order $order, $value ): void {
		$request = new \WP_REST_Request( 'POST', BlockIntegration::ROUTE );
		BlockIntegration::record_user( null, array(), $request );
		if ( null !== $value ) {
			$request->set_param( 'extensions', array( BlockIntegration::NAMESPACE_ID => array( 'site_id' => $value ) ) );
		}
		BlockIntegration::on_update_order( $order, $request );
	}

	private function rows( int $order_id ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM `' . Lifecycle::links_table() . '` WHERE order_id = %d', $order_id ), ARRAY_A ); // phpcs:ignore WordPress.DB
	}

	private function refused( \WC_Order $order, $value ): void {
		try {
			$this->submit( $order, $value );
			$this->fail( 'Expected a refusal.' );
		} catch ( RouteException $e ) {
			$this->assertSame( self::REFUSAL, $e->getMessage() );
			$this->assertSame( 'perfportal_site', $e->getErrorCode() );
			$this->assertSame( 400, $e->getCode() );
		}
		$this->assertSame( array(), $this->rows( $order->get_id() ) );
	}

	/**
	 * Without the RouteException in on_update_order, refused() fails on 'Expected a refusal.' (#62).
	 */
	public function test_another_customers_or_archived_site_is_refused(): void {
		wp_set_current_user( $this->alice );
		$order = $this->order( $this->alice );
		$this->refused( $order, $this->site( $this->bob ) );
		$this->refused( $order, $this->site( $this->alice, 'Old', 'archived' ) );
	}

	public function test_a_guest_value_is_ignored(): void {
		$site  = $this->site( $this->alice );
		$order = $this->order( 0 );
		wp_set_current_user( 0 );
		$this->submit( $order, $site );
		$this->assertSame( array(), $this->rows( $order->get_id() ) );
	}

	public function test_resubmitting_the_draft_replaces_then_removes_the_link(): void {
		wp_set_current_user( $this->alice );
		$smith = $this->site( $this->alice, 'Smith residence' );
		$lake  = $this->site( $this->alice, 'Lake house' );
		$order = $this->order( $this->alice );
		$this->submit( $order, $smith );
		$this->assertSame( $smith, (int) $this->rows( $order->get_id() )[0]['site_id'] );
		$this->submit( $order, $lake );
		$rows = $this->rows( $order->get_id() );
		$this->assertCount( 1, $rows );
		$this->assertSame( $lake, (int) $rows[0]['site_id'] );
		$this->submit( $order, 0 );
		$this->assertSame( array(), $this->rows( $order->get_id() ) );
	}

	public function test_the_same_choice_twice_is_one_row_and_no_note(): void {
		wp_set_current_user( $this->alice );
		$site  = $this->site( $this->alice );
		$order = $this->order( $this->alice );
		$this->submit( $order, $site );
		$this->submit( $order, $site );
		$this->assertCount( 1, $this->rows( $order->get_id() ) );
		$this->assertCount( 0, wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) );
	}

	public function test_a_user_logged_in_during_the_request_is_a_guest(): void {
		wp_set_current_user( 0 );
		$site    = $this->site( $this->alice );
		$order   = $this->order( $this->alice );
		$request = new \WP_REST_Request( 'POST', BlockIntegration::ROUTE );
		BlockIntegration::record_user( null, array(), $request );
		wp_set_current_user( $this->alice );
		$request->set_param( 'extensions', array( BlockIntegration::NAMESPACE_ID => array( 'site_id' => $site ) ) );
		BlockIntegration::on_update_order( $order, $request );
		$this->assertSame( array(), $this->rows( $order->get_id() ) );
	}

	/**
	 * Without SiteChoice::write's `! $reread` branch the block path reads the site again: [3, 1, 0] (#62).
	 */
	public function test_queries_are_two_one_and_zero(): void {
		wp_set_current_user( $this->alice );
		$site  = $this->site( $this->alice );
		$order = $this->order( $this->alice );
		$with  = $this->queries( fn() => $this->submit( $order, $site ) );
		$none  = $this->queries( fn() => $this->submit( $order, 0 ) );
		wp_set_current_user( 0 );
		$guest = $this->queries( fn() => $this->submit( $order, $site ) );
		$this->assertSame( array( 2, 1, 0 ), array( $with, $none, $guest ) );
	}

	public function test_the_checkout_schema_lists_site_id(): void {
		wp_set_current_user( $this->alice );
		$response = rest_do_request( new \WP_REST_Request( 'OPTIONS', '/wc/store/v1/checkout' ) );
		$schema   = $response->get_data()['schema'] ?? array();
		$this->assertArrayHasKey( 'site_id', $schema['properties']['extensions']['properties'][ BlockIntegration::NAMESPACE_ID ]['properties'] ?? array() );
	}

	/**
	 * Count the queries issued from our own classes.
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

	private function script_data(): array {
		global $wpdb;
		$before             = $wpdb->num_queries;
		$data               = ( new BlockScripts() )->get_script_data();
		$this->last_queries = $wpdb->num_queries - $before;
		return $data['sites'];
	}

	/**
	 * Queries the last script_data() call made.
	 *
	 * @var int
	 */
	private int $last_queries = 0;

	public function test_script_data_holds_only_the_customers_active_sites(): void {
		SiteRepository::insert(
			$this->alice,
			array(
				'name'      => 'Smith residence',
				'address_1' => '12 Oak St',
				'city'      => 'Toronto',
				'state'     => 'ON',
				'postcode'  => 'M4C 1A1',
				'country'   => 'CA',
			)
		);
		$this->site( $this->alice, 'Old', 'archived' );
		$this->site( $this->bob, 'Bob site' );
		wp_set_current_user( $this->alice );
		$sites = $this->script_data();
		$this->assertCount( 1, $sites );
		$this->assertSame( array( 'id', 'label', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' ), array_keys( $sites[0] ) );
		$this->assertSame( 'Smith residence — Toronto', $sites[0]['label'] );
		$this->assertSame( '12 Oak St', $sites[0]['address_1'] );
		$this->assertSame( array( BlockIntegration::NAMESPACE_ID ), array( ( new BlockScripts() )->get_name() ) );
		$this->assertSame( array( BlockScripts::HANDLE ), ( new BlockScripts() )->get_script_handles() );
	}

	public function test_no_data_and_no_queries_for_a_guest_nobody_to_offer_to_or_a_refusal(): void {
		$this->site( $this->alice, 'Smith residence' );
		wp_set_current_user( 0 );
		$this->assertSame( array(), $this->script_data() );
		$this->assertSame( 0, $this->last_queries );
		$this->assertSame( array(), ( new BlockScripts() )->get_script_handles() );

		wp_set_current_user( $this->bob );
		$this->assertSame( array(), $this->script_data() );

		wp_set_current_user( $this->alice );
		add_filter( 'perfportal_enabled_for_user', '__return_false' );
		SiteChoice::forget();
		Settings::forget_cache();
		$this->assertSame( array(), $this->script_data() );
		$this->assertSame( 0, $this->last_queries );
		remove_filter( 'perfportal_enabled_for_user', '__return_false' );

		update_option( Lifecycle::OPT_SETTINGS, array( 'checkout' => 0 ) );
		SiteChoice::forget();
		Settings::forget_cache();
		$this->assertSame( array(), $this->script_data() );
	}

	public function test_the_script_is_small(): void {
		$file = dirname( __DIR__, 3 ) . '/assets/js/checkout-block.js';
		$code = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- A local file.
		$this->assertLessThanOrEqual( 6144, strlen( (string) gzencode( $code, 9 ) ) );
	}

	/**
	 * The setups of SPEC §11 for the Checkout block.
	 *
	 * @return array<string,array{0:string,1:string,2:string[]}>
	 */
	public function setups(): array {
		return array(
			'force shipping to the billing address' => array( 'billing_only', 'simple', array() ),
			'a cart that needs no shipping'         => array( 'shipping', 'virtual', array() ),
			'local pickup'                          => array( 'shipping', 'simple', array( 'pickup' ) ),
			'billing different from delivery'       => array( 'shipping', 'simple', array( 'other_billing' ) ),
		);
	}

	/**
	 * A Store API checkout leaves global state behind, so each case has its own process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @dataProvider setups
	 *
	 * @param string   $destination woocommerce_ship_to_destination.
	 * @param string   $product     Key of the product in the cart.
	 * @param string[] $options     Options of place_block().
	 */
	public function test_each_setup_places_and_links_the_order_and_keeps_the_addresses( string $destination, string $product, array $options ): void {
		$this->lab_up();
		update_option( 'woocommerce_ship_to_destination', $destination );
		if ( in_array( 'pickup', $options, true ) ) {
			$this->enable_pickup();
		}
		$smith    = $this->site( $this->alice, 'Smith residence' );
		$baseline = $this->place_block( 0, array( $this->lab[ $product ] ), $options );
		$linked   = $this->place_block( $smith, array( $this->lab[ $product ] ), $options );
		$this->assert_linked_and_addresses_untouched( $linked->get_id(), $baseline->get_id(), $smith );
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
	 * One case per tax mode.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @dataProvider tax_modes
	 *
	 * @param string $mode off|excl|incl.
	 */
	public function test_totals_are_the_same_with_and_without_a_job_site( string $mode ): void {
		$this->lab_up();
		$this->tax_mode( $mode );
		$smith    = $this->site( $this->alice, 'Smith residence' );
		$cart     = array( $this->lab['simple'], $this->lab['variation'] );
		$without  = $this->place_block( 0, $cart, array( 'other_billing' ) );
		$with     = $this->place_block( $smith, $cart, array( 'other_billing' ) );
		$expected = $this->money( $without );
		$this->assertGreaterThan( 0, (float) $expected['total'] );
		$this->assertCount( 2, $expected['lines'] );
		$this->assertGreaterThan( 0, (float) $expected['shipping'], 'The cart pays for shipping, so the comparison covers it.' );
		$this->assertSame( 'off' === $mode, 0.0 === (float) $expected['tax'] );
		$this->assertSame( (string) wp_json_encode( $expected ), (string) wp_json_encode( $this->money( $with ) ) );
	}
}

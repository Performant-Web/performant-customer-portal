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
use Performant\CustomerPortal\Checkout\SiteSaver;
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
		// The DDL above commits, so an earlier test's settings can survive its rollback.
		delete_option( Lifecycle::OPT_SETTINGS );
		wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class )->create_database_tables();
		$this->alice = self::factory()->user->create();
		$this->bob   = self::factory()->user->create();
		SiteChoice::forget();
		BlockIntegration::forget();
		SiteSaver::forget();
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
	 * @param callable $callback   What to run.
	 * @param bool     $own_tables Count only the queries on our own tables.
	 */
	private function queries( callable $callback, bool $own_tables = false ): int {
		$n      = 0;
		$filter = function ( $sql ) use ( &$n, $own_tables ) {
			if ( $own_tables && false === strpos( $sql, 'perfportal_' ) ) {
				return $sql;
			}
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
		return $data['sites'] ?? array();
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

	public function test_a_customer_with_no_job_site_gets_the_script_and_can_save(): void {
		wp_set_current_user( $this->alice );
		$data = ( new BlockScripts() )->get_script_data();
		$this->assertSame( array(), $data['sites'] );
		$this->assertTrue( $data['canSave'] );
		$this->assertSame( array( BlockScripts::HANDLE ), ( new BlockScripts() )->get_script_handles() );

		wp_set_current_user( 0 );
		$this->assertSame( array(), ( new BlockScripts() )->get_script_data() );
		$this->assertSame( array(), ( new BlockScripts() )->get_script_handles() );
		wp_set_current_user( $this->alice );
		add_filter( 'perfportal_max_sites_per_customer', '__return_zero' );
		$this->assertFalse( ( new BlockScripts() )->get_script_data()['canSave'] );
		remove_filter( 'perfportal_max_sites_per_customer', '__return_zero' );
	}

	public function test_the_script_is_small(): void {
		$file = dirname( __DIR__, 3 ) . '/assets/js/checkout-block.js';
		$code = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- A local file.
		$this->assertLessThanOrEqual( 8192, strlen( (string) gzencode( $code, 9 ) ) );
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

	private const NEW_SITE = array(
		'name'      => 'Lake house',
		'reference' => 'J-200',
	);

	/**
	 * A draft order the way the Store API leaves it before our hook: a customer, a delivery address and a shipping line.
	 *
	 * @param int $customer The customer.
	 */
	private function shipped_order( int $customer ): \WC_Order {
		update_option( 'woocommerce_calc_shipping', 'yes' );
		$order = $this->order( $customer );
		$order->set_address( $this->address( 'shipping' ), 'shipping' );
		$line = new \WC_Order_Item_Shipping();
		$line->set_method_id( 'flat_rate' );
		$order->add_item( $line );
		$order->save();
		return $order;
	}

	/**
	 * Run the hook with `new_site` and maybe a site_id.
	 *
	 * @param \WC_Order $order    The order.
	 * @param mixed     $new_site The value of new_site.
	 * @param int       $site_id  The site_id sent.
	 */
	private function submit_new( \WC_Order $order, $new_site, int $site_id = 0 ): void {
		$request = new \WP_REST_Request( 'POST', BlockIntegration::ROUTE );
		BlockIntegration::record_user( null, array(), $request );
		$ours = array(
			'site_id'  => $site_id,
			'new_site' => $new_site,
		);
		$request->set_param( 'extensions', array( BlockIntegration::NAMESPACE_ID => $ours ) );
		BlockIntegration::on_update_order( $order, $request );
	}

	private function site_names( int $customer ): array {
		return array_column( SiteRepository::all_for_customer( $customer ), 'name' );
	}

	/**
	 * A Store API checkout with `new_site` saves the delivery address and changes nothing else (separate process).
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_store_api_checkout_saves_the_job_site_and_changes_nothing_else(): void {
		$this->lab_up();
		$cart     = array( $this->lab['simple'] );
		$baseline = $this->place_block( 0, $cart, array( 'other_billing' ) );
		$this->assertSame( array(), $this->site_names( $this->alice ) );
		$response = $this->block_response( 0, $cart, array( 'other_billing' ), array( 'new_site' => self::NEW_SITE ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$order = wc_get_order( (int) $response->get_data()['order_id'] );
		$sites = SiteRepository::all_for_customer( $this->alice );
		$this->assertCount( 1, $sites );
		$this->assertSame( 'active', $sites[0]['status'] );
		$this->assertSame( 'J-200', $sites[0]['reference'] );
		$this->assertSame( $order->get_shipping_address_1(), $sites[0]['address_1'] );
		$this->assertSame( $order->get_shipping_postcode(), $sites[0]['postcode'] );
		$this->assertSame( array( (int) $sites[0]['id'] ), $this->linked_sites( $order->get_id() ) );
		$this->assertSame( 'Ottawa', $order->get_billing_city() );
		$this->assertSame( (string) wp_json_encode( $baseline->get_address( 'billing' ) ), (string) wp_json_encode( $order->get_address( 'billing' ) ) );
		$this->assertSame( (string) wp_json_encode( $baseline->get_address( 'shipping' ) ), (string) wp_json_encode( $order->get_address( 'shipping' ) ) );
		$this->assertSame( (string) wp_json_encode( $this->money( $baseline ) ), (string) wp_json_encode( $this->money( $order ) ) );
	}

	/**
	 * No name and a duplicate name are 400s with the F8 text, and no order is placed (separate process).
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_refused_new_site_is_a_400_and_places_no_order(): void {
		$this->lab_up();
		$this->site( $this->alice, 'Lake house' );
		foreach ( array(
			array(
				'name'      => '',
				'reference' => 'J-1',
			),
			self::NEW_SITE,
		) as $new_site ) {
			$response = $this->block_response( 0, array( $this->lab['simple'] ), array( 'other_billing' ), array( 'new_site' => $new_site ) );
			$data     = $response->get_data();
			$this->assertSame( 400, $response->get_status() );
			$this->assertSame( 'perfportal_new_site', $data['code'] );
			$this->assertStringStartsWith( "This delivery address can't be saved as a job site. ", $data['message'] );
		}
		$this->assertCount( 1, SiteRepository::all_for_customer( $this->alice ) );
		$placed = wc_get_orders(
			array(
				'status' => array( 'on-hold', 'processing', 'completed' ),
				'return' => 'ids',
			)
		);
		$this->assertCount( 0, $placed );
	}

	public function test_the_cap_is_a_400_with_the_cap_text(): void {
		wp_set_current_user( $this->alice );
		add_filter( 'perfportal_max_sites_per_customer', static fn() => 2 );
		$this->site( $this->alice, 'One' );
		$this->site( $this->alice, 'Two' );
		$order = $this->shipped_order( $this->alice );
		try {
			$this->submit_new( $order, self::NEW_SITE );
			$this->fail( 'Expected a refusal.' );
		} catch ( RouteException $e ) {
			$this->assertStringStartsWith( "You've reached 2 job sites, so this one can't be saved.", $e->getMessage() );
			$this->assertSame( 'perfportal_new_site', $e->getErrorCode() );
		}
		$this->assertCount( 2, SiteRepository::all_for_customer( $this->alice ) );
		remove_all_filters( 'perfportal_max_sites_per_customer' );
	}

	public function test_a_resubmitted_draft_reuses_the_job_site_and_dropping_new_site_keeps_it_unlinked(): void {
		wp_set_current_user( $this->alice );
		$order = $this->shipped_order( $this->alice );
		$this->submit_new( $order, self::NEW_SITE );
		$this->submit_new( $order, array( 'name' => 'LAKE HOUSE' ) );
		$this->assertSame( array( 'Lake house' ), $this->site_names( $this->alice ) );
		$this->assertCount( 1, $this->rows( $order->get_id() ) );
		$this->submit( $order, 0 );
		$this->assertCount( 1, SiteRepository::all_for_customer( $this->alice ) );
		$this->assertSame( array(), $this->rows( $order->get_id() ) );
	}

	public function test_ignored_cases_save_nothing(): void {
		$cases = array(
			'guest'          => function (): int {
				wp_set_current_user( 0 );
				return 0;
			},
			'setting off'    => function (): int {
				Settings::forget_cache();
				update_option( Lifecycle::OPT_SETTINGS, array( 'checkout' => false ) );
				return 0;
			},
			'filter refuses' => function (): int {
				add_filter( 'perfportal_enabled_for_user', '__return_false' );
				return 0;
			},
			'site_id chosen' => fn(): int => $this->site( $this->alice, 'Chosen' ),
			'not an object'  => fn(): int => 0,
			'empty object'   => fn(): int => 0,
		);
		foreach ( $cases as $label => $setup ) {
			wp_set_current_user( $this->alice );
			Settings::forget_cache();
			$order    = $this->shipped_order( $this->alice );
			$site_id  = $setup();
			$new_site = array(
				'not an object' => 'Lake house',
				'empty object'  => array(
					'name'      => '',
					'reference' => '',
				),
			)[ $label ] ?? self::NEW_SITE;
			$this->submit_new( $order, $new_site, $site_id );
			$expected = 'site_id chosen' === $label ? array( 'Chosen' ) : array();
			$this->assertSame( $expected, $this->site_names( $this->alice ), $label );
			remove_all_filters( 'perfportal_enabled_for_user' );
			$GLOBALS['wpdb']->query( 'DELETE FROM `' . Lifecycle::sites_table() . '`' ); // phpcs:ignore WordPress.DB
			delete_option( Lifecycle::OPT_SETTINGS );
			Settings::forget_cache();
		}
	}

	public function test_local_pickup_or_no_shipping_saves_nothing(): void {
		wp_set_current_user( $this->alice );
		$pickup = $this->shipped_order( $this->alice );
		foreach ( $pickup->get_items( 'shipping' ) as $line ) {
			$line->set_method_id( 'pickup_location' );
		}
		$pickup->save();
		$this->submit_new( $pickup, self::NEW_SITE );
		$this->submit_new( $this->order( $this->alice ), self::NEW_SITE );
		$this->assertSame( array(), $this->site_names( $this->alice ) );
	}

	public function test_new_site_costs_four_queries(): void {
		wp_set_current_user( $this->alice );
		$order = $this->shipped_order( $this->alice );
		$this->submit_new( $order, null ); // Warm-up.
		$without = $this->queries( fn() => $this->submit_new( $order, null ), true );
		$with    = $this->queries( fn() => $this->submit_new( $order, self::NEW_SITE ), true );
		$this->assertSame( 4, $with - $without );
	}
}

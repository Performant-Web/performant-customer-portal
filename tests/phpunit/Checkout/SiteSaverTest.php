<?php
/**
 * SiteSaver: save the delivery address as a job site on the classic checkout (SPEC F8).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests\Checkout;

use Performant\CustomerPortal\Checkout\SiteChoice;
use Performant\CustomerPortal\Checkout\SiteSaver;
use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\Settings;
use Performant\CustomerPortal\SiteRepository;
use WP_UnitTestCase;

/**
 * Runs the validation and processed callbacks of both classes with real orders.
 */
class SiteSaverTest extends WP_UnitTestCase {

	use CheckoutLab;

	private const LIMIT_NOTE = 'Job site not saved: the job site limit was reached.';

	/**
	 * Customer alice.
	 *
	 * @var int
	 */
	private int $alice;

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
		SiteChoice::forget();
		SiteSaver::forget();
		Settings::forget_cache();
		$this->lab_up();
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::sites_table() . '`, `' . Lifecycle::links_table() . '`' ); // phpcs:ignore WordPress.DB
		delete_option( Lifecycle::OPT_VERSION );
		delete_option( Lifecycle::OPT_STATE );
		delete_option( Lifecycle::OPT_SETTINGS );
		SiteChoice::forget();
		SiteSaver::forget();
		Settings::forget_cache();
		remove_all_filters( 'perfportal_max_sites_per_customer' );
		remove_all_filters( 'perfportal_enabled_for_user' );
		$this->lab_down();
		$_POST = array();
		parent::tear_down();
	}

	/**
	 * The job sites of a customer, by name.
	 *
	 * @param int $customer Customer id.
	 * @return array<int,array<string,mixed>>
	 */
	private function sites( int $customer ): array {
		return SiteRepository::all_for_customer( $customer );
	}

	/**
	 * Post the classic checkout, ticked unless told otherwise; returns the errors and, when none, the order.
	 *
	 * @param array<string,string> $extra    Posted values added or replaced.
	 * @param int[]                $products Cart contents.
	 * @param callable|null        $between  Runs on processed at priority 15.
	 * @param int                  $awaiting The order awaiting payment in the session.
	 * @return array{errors:string[], order:\WC_Order|null}
	 */
	private function submit( array $extra = array(), ?array $products = null, ?callable $between = null, int $awaiting = 0 ): array {
		SiteChoice::forget();
		SiteSaver::forget();
		$this->fill_cart( $products ?? array( $this->lab['simple'] ) );
		$_POST = array(
			'woocommerce-process-checkout-nonce' => 'x',
			'ship_to_different_address'          => '1',
			'payment_method'                     => 'cheque',
			'perfportal_site_id'                 => '0',
			SiteSaver::TICK                      => '1',
			SiteSaver::NAME                      => 'Lake house',
			SiteSaver::REFERENCE                 => 'J-200',
		);
		foreach ( $this->address( 'billing' ) as $key => $value ) {
			$_POST[ 'billing_' . $key ] = $value;
		}
		foreach ( array_merge( $this->address( 'shipping' ), array( 'address_1' => '5 Shore Rd' ) ) as $key => $value ) {
			$_POST[ 'shipping_' . $key ] = $value;
		}
		$_POST = array_merge( $_POST, $extra ); // phpcs:ignore WordPress.Security.NonceVerification
		WC()->session->set( 'order_awaiting_payment', $awaiting );
		$checkout = WC()->checkout();
		$data     = $checkout->get_posted_data();
		$errors   = new \WP_Error();
		SiteChoice::on_validation( $data, $errors );
		SiteSaver::on_validation( $data, $errors );
		if ( $errors->has_errors() ) {
			return array(
				'errors' => $errors->get_error_messages(),
				'order'  => null,
			);
		}
		$order_id = $checkout->create_order( $data );
		$order    = wc_get_order( $order_id );
		if ( $between ) {
			add_action( 'woocommerce_checkout_order_processed', $between, 15 );
		}
		do_action( 'woocommerce_checkout_order_processed', $order_id, $data, $order ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		if ( $between ) {
			remove_action( 'woocommerce_checkout_order_processed', $between, 15 );
		}
		return array(
			'errors' => array(),
			'order'  => wc_get_order( $order_id ),
		);
	}

	/**
	 * SQL of the last counted run.
	 *
	 * @var string[]
	 */
	private array $seen = array();

	private function as_alice(): void {
		wp_set_current_user( $this->alice );
	}

	public function test_ticked_saves_a_job_site_and_links_the_order() {
		$this->as_alice();
		$placed = $this->submit();
		$this->assertSame( array(), $placed['errors'] );
		$sites = $this->sites( $this->alice );
		$this->assertCount( 1, $sites );
		$this->assertSame( 'Lake house', $sites[0]['name'] );
		$this->assertSame( 'J-200', $sites[0]['reference'] );
		$this->assertSame( '5 Shore Rd', $sites[0]['address_1'] );
		$this->assertSame( 'Kingston', $sites[0]['city'] );
		$this->assertSame( 'ON', $sites[0]['state'] );
		$this->assertSame( 'K7L 1A1', $sites[0]['postcode'] );
		$this->assertSame( 'CA', $sites[0]['country'] );
		$this->assertSame( array( $sites[0]['id'] ), $this->linked_sites( $placed['order']->get_id() ) );

		$this->assertSame( 'active', $sites[0]['status'] );
		$plain = $this->submit( array( SiteSaver::TICK => '0' ) );
		$this->assertCount( 1, $this->sites( $this->alice ) );
		$this->assertSame( $this->money( $plain['order'] ), $this->money( $placed['order'] ) );
		$this->assertSame( (string) wp_json_encode( $plain['order']->get_address( 'shipping' ) ), (string) wp_json_encode( $placed['order']->get_address( 'shipping' ) ) );
		$this->assertSame( (string) wp_json_encode( $plain['order']->get_address( 'billing' ) ), (string) wp_json_encode( $placed['order']->get_address( 'billing' ) ) );
	}

	/**
	 * A customer who leaves the box unticked, as the no-JavaScript form shows it, places the order with the fields empty.
	 * Fails if SiteSaver acts on a posted tick of 0 or requires the name when unticked.
	 */
	public function test_unticked_with_empty_fields_places_the_order_and_saves_no_site() {
		$this->as_alice();
		$placed = $this->submit(
			array(
				SiteSaver::TICK      => '0',
				SiteSaver::NAME      => '',
				SiteSaver::REFERENCE => '',
			)
		);
		$this->assertSame( array(), $placed['errors'] );
		$this->assertNotNull( $placed['order'] );
		$this->assertSame( array(), $this->linked_sites( $placed['order']->get_id() ) );
		$this->assertSame( array(), $this->sites( $this->alice ) );
	}

	public function test_refusals_place_no_order() {
		$this->as_alice();
		SiteRepository::insert(
			$this->alice,
			array(
				'name'    => 'Cabin',
				'country' => 'CA',
			)
		);
		foreach ( array(
			array( SiteSaver::NAME => '' ),
			array( SiteSaver::NAME => 'cabin' ),
			array( 'shipping_postcode' => 'nope' ),
		) as $extra ) {
			$placed = $this->submit( $extra );
			$this->assertNull( $placed['order'], (string) wp_json_encode( $extra ) );
			$this->assertStringContainsString( "This delivery address can't be saved as a job site.", implode( ' ', $placed['errors'] ) );
		}
		$this->assertCount( 1, $this->sites( $this->alice ) );
	}

	public function test_a_country_the_store_does_not_ship_to() {
		$this->as_alice();
		$this->lab_option( 'woocommerce_ship_to_countries', 'specific' );
		$this->lab_option( 'woocommerce_specific_ship_to_countries', array( 'US' ) );
		$placed = $this->submit( array( 'shipping_country' => 'CA' ) );
		$this->assertNull( $placed['order'] );
		$this->assertStringContainsString( "can't be saved as a job site", implode( ' ', $placed['errors'] ) );
	}

	public function test_customer_cap_text() {
		$this->as_alice();
		add_filter( 'perfportal_max_sites_per_customer', fn() => 1 );
		SiteRepository::insert(
			$this->alice,
			array(
				'name'    => 'Cabin',
				'country' => 'CA',
			)
		);
		$placed = $this->submit();
		$this->assertNull( $placed['order'] );
		$this->assertStringContainsString( "You've reached 1 job sites, so this one can't be saved.", implode( ' ', $placed['errors'] ) );
	}

	public function test_cap_reached_between_check_and_insert() {
		$this->as_alice();
		add_filter( 'perfportal_max_sites_per_customer', fn() => 1 );
		$alice  = $this->alice;
		$placed = $this->submit(
			array(),
			null,
			static function () use ( $alice ) {
				SiteRepository::insert(
					$alice,
					array(
						'name'    => 'Sneaky',
						'country' => 'CA',
					)
				);
			}
		);
		$this->assertNotNull( $placed['order'] );
		$this->assertCount( 1, $this->sites( $this->alice ) );
		$this->assertSame( array(), $this->linked_sites( $placed['order']->get_id() ) );
		$notes = array_map( fn( $n ) => $n->content, wc_get_order_notes( array( 'order_id' => $placed['order']->get_id() ) ) );
		$this->assertContains( self::LIMIT_NOTE, $notes );
	}

	public function test_retry_reuses_the_job_site() {
		$this->as_alice();
		$first = $this->submit();
		$again = $this->submit( array( SiteSaver::NAME => 'LAKE HOUSE' ), null, null, $first['order']->get_id() );
		$this->assertSame( array(), $again['errors'] );
		$this->assertCount( 1, $this->sites( $this->alice ) );
		$this->assertSame( $this->linked_sites( $first['order']->get_id() ), $this->linked_sites( $again['order']->get_id() ) );

		$unticked = $this->submit( array( SiteSaver::TICK => '0' ), null, null, $first['order']->get_id() );
		$this->assertSame( $first['order']->get_id(), $unticked['order']->get_id(), 'WooCommerce resumes the order awaiting payment' );
		$this->assertSame( array(), $this->linked_sites( $unticked['order']->get_id() ) );
		$this->assertCount( 1, $this->sites( $this->alice ) );
	}

	public function test_forged_ticks_save_nothing() {
		$this->as_alice();
		$site = SiteRepository::insert(
			$this->alice,
			array(
				'name'    => 'Cabin',
				'country' => 'CA',
			)
		);
		$this->assertGreaterThan( 0, $site );
		$cases = array(
			'job site chosen' => fn() => $this->submit( array( 'perfportal_site_id' => (string) $site ) ),
			'virtual cart'    => fn() => $this->submit( array(), array( $this->lab['virtual'] ) ),
			'other value'     => fn() => $this->submit( array( SiteSaver::TICK => 'yes' ) ),
			'setting off'     => function () {
				update_option( Lifecycle::OPT_SETTINGS, array( 'checkout' => 0 ) );
				Settings::forget_cache();
				return $this->submit();
			},
		);
		foreach ( $cases as $label => $run ) {
			$run();
			$this->assertCount( 1, $this->sites( $this->alice ), $label );
		}
		delete_option( Lifecycle::OPT_SETTINGS );
		Settings::forget_cache();
		add_filter( 'perfportal_enabled_for_user', '__return_false' );
		$this->submit();
		$this->assertCount( 1, $this->sites( $this->alice ), 'filter refusing' );
		remove_all_filters( 'perfportal_enabled_for_user' );

		wp_set_current_user( 0 );
		$this->submit();
		$this->assertCount( 1, $this->sites( $this->alice ), 'guest' );
	}

	public function test_local_pickup_and_forced_billing_save_nothing() {
		$this->as_alice();
		$this->lab_option( 'woocommerce_ship_to_destination', 'billing_only' );
		$this->submit();
		$this->assertCount( 0, $this->sites( $this->alice ), 'forced billing' );
		$this->lab_option( 'woocommerce_ship_to_destination', 'shipping' );
		$this->enable_pickup();
		$this->fill_cart( array( $this->lab['simple'] ) );
		WC()->session->set( 'chosen_shipping_methods', array( 'pickup_location:0' ) );
		$this->assertTrue( WC()->cart->needs_shipping_address() );
		$_POST  = array( SiteSaver::TICK => '1' );
		$errors = new \WP_Error();
		SiteSaver::on_validation( array(), $errors );
		$this->assertCount( 0, $this->sites( $this->alice ), 'local pickup' );
	}

	public function test_budget_ticked_costs_four_queries() {
		$this->as_alice();
		$this->submit( array( SiteSaver::TICK => '0' ) ); // Warm-up.
		$unticked = $this->queries( fn() => $this->submit( array( SiteSaver::TICK => '0' ) ) );
		$ticked   = $this->queries( fn() => $this->submit() );
		$this->assertSame( 4, $ticked - $unticked, implode( "\n", $this->seen ) );
	}

	/**
	 * Count the queries on our own tables issued from our classes. WooCommerce's option and post reads that our code
	 * triggers (its address fields) are warm in a real checkout and are not ours.
	 *
	 * @param callable $callback What to run.
	 */
	private function queries( callable $callback ): int {
		$n          = 0;
		$this->seen = array();
		$filter     = function ( $sql ) use ( &$n ) {
			foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions
				$class = $frame['class'] ?? '';
				if ( false !== strpos( $sql, 'perfportal_' ) && 0 === strpos( $class, 'Performant\\CustomerPortal\\' ) && false === strpos( $class, '\\Tests\\' ) && false === strpos( $class, 'OrderLinkUpkeep' ) ) {
					++$n;
					$this->seen[] = $sql;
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
}

<?php
/**
 * NoCache: which requests get the no-cache headers and DONOTCACHEPAGE (SPEC §6 Must never 2, F1).
 *
 * @package Performant\CustomerPortal
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Tests run WooCommerce's own filters.

namespace Performant\CustomerPortal\Tests\Http;

use Performant\CustomerPortal\Account\Endpoint;
use Performant\CustomerPortal\Http\NoCache;
use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\Settings;
use WP_UnitTestCase;

/**
 * Covers NoCache's decision and its headers. Needs WooCommerce, as the endpoint and checkout do.
 */
class NoCacheTest extends WP_UnitTestCase {

	/**
	 * Customer.
	 *
	 * @var int
	 */
	private $alice;

	/**
	 * The checkout page, so that a request for any other page is not mistaken for it.
	 *
	 * @var int
	 */
	private $checkout_page;

	public function set_up() {
		parent::set_up();
		// Autoloaded, as Lifecycle stores it: Settings reads it with no query (SPEC §11).
		update_option( Lifecycle::OPT_SETTINGS, array() );
		Settings::forget_cache();
		$this->checkout_page = self::factory()->post->create(
			array(
				'post_type'  => 'page',
				'post_title' => 'Checkout',
			)
		);
		update_option( 'woocommerce_checkout_page_id', $this->checkout_page );
		$this->forget_checkout_answer();
		$this->alice = self::factory()->user->create();
		wp_set_current_user( $this->alice );
		global $wp;
		$wp->query_vars = array();
	}

	public function tear_down() {
		global $wp;
		$wp->query_vars = array();
		delete_option( Lifecycle::OPT_SETTINGS );
		Settings::forget_cache();
		parent::tear_down();
	}

	/**
	 * Pretend the request is for a My Account endpoint, as WordPress does when it parses the URL.
	 *
	 * @param string $key   The endpoint key or slug.
	 * @param string $value The value after it, such as an order id.
	 */
	private function on_endpoint( string $key, string $value = '' ) {
		global $wp;
		$wp->query_vars[ $key ] = $value;
	}

	/**
	 * Pretend the request is for the checkout page.
	 */
	private function on_checkout() {
		$this->go_to( get_permalink( $this->checkout_page ) );
		$this->forget_checkout_answer();
	}

	/**
	 * WooCommerce remembers whether this request is the checkout, once per process. Each test is its own request,
	 * so forget the answer before each one.
	 */
	private function forget_checkout_answer() {
		$class = 'Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils';
		if ( class_exists( $class ) && property_exists( $class, 'is_checkout_page' ) ) {
			perfportal_accessible( new \ReflectionProperty( $class, 'is_checkout_page' ) )->setValue( null, null );
		}
	}

	private function set_checkout_offer( bool $on ) {
		update_option( Lifecycle::OPT_SETTINGS, array_merge( Settings::get(), array( 'checkout' => $on ) ) );
		Settings::forget_cache();
	}

	public function test_applies_on_our_endpoint_for_a_customer() {
		// WordPress sets the endpoint's slug as the query var, not its key.
		$this->on_endpoint( Settings::slug() );
		$this->assertTrue( NoCache::applies() );
	}

	public function test_applies_on_the_import_page() {
		$this->on_endpoint( Settings::slug(), 'import/' );
		$this->assertTrue( NoCache::applies() );
	}

	public function test_applies_on_orders_and_view_order() {
		$this->on_endpoint( 'orders' );
		$this->assertTrue( NoCache::applies() );

		global $wp;
		$wp->query_vars = array();
		$this->on_endpoint( 'view-order', '42' );
		$this->assertTrue( NoCache::applies() );
	}

	public function test_applies_on_checkout_when_offered() {
		$this->set_checkout_offer( true );
		$this->on_checkout();
		$this->assertTrue( NoCache::applies() );
	}

	public function test_not_on_checkout_when_not_offered() {
		$this->set_checkout_offer( false );
		$this->on_checkout();
		$this->assertFalse( NoCache::applies() );
	}

	public function test_not_on_other_account_pages() {
		$this->assertFalse( NoCache::applies(), 'dashboard' );
		$this->on_endpoint( 'edit-address' );
		$this->assertFalse( NoCache::applies(), 'edit-address' );
	}

	public function test_not_for_a_logged_out_visitor() {
		$this->on_endpoint( Settings::slug() );
		wp_set_current_user( 0 );
		Settings::forget_cache();
		$this->assertFalse( NoCache::applies() );
	}

	public function test_not_for_a_user_the_filter_refuses() {
		$this->on_endpoint( Settings::slug() );
		add_filter( 'perfportal_enabled_for_user', '__return_false' );
		Settings::forget_cache();
		$this->assertFalse( NoCache::applies() );
		remove_filter( 'perfportal_enabled_for_user', '__return_false' );
	}

	public function test_applies_makes_no_queries() {
		global $wpdb;
		$this->on_endpoint( Settings::slug() );
		$before = $wpdb->num_queries;
		NoCache::applies();
		$this->assertSame( $before, $wpdb->num_queries );
	}

	/**
	 * DONOTCACHEPAGE is a constant, so this runs in its own process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_send_sets_headers_and_the_constant_once() {
		$this->assertFalse( NoCache::sent() );
		NoCache::send();
		$this->assertTrue( NoCache::sent() );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
		$this->assertTrue( (bool) did_filter( 'nocache_headers' ) );

		$count = did_filter( 'nocache_headers' );
		NoCache::send();
		$this->assertSame( $count, did_filter( 'nocache_headers' ) );
	}

	/**
	 * The export response goes out with the no-cache headers and DONOTCACHEPAGE.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_export_response_is_sent_no_cache() {
		ob_start();
		\Performant\CustomerPortal\Account\SiteExport::send( "name\n" );
		ob_end_clean();
		$this->assertTrue( NoCache::sent() );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
		$this->assertTrue( (bool) did_filter( 'nocache_headers' ) );
		$this->assertStringContainsString( 'no-store', wp_get_nocache_headers()['Cache-Control'] );
		$this->assertStringContainsString( 'private', wp_get_nocache_headers()['Cache-Control'] );
	}
}

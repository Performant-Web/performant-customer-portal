<?php
/**
 * Endpoint: query var, menu item, routes, collisions and the pending flush (SPEC §8 F1, F6).
 *
 * @package Performant\CustomerPortal
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Tests run WooCommerce's own filters.

namespace Performant\CustomerPortal\Tests\Account;

use Performant\CustomerPortal\Account\Endpoint;
use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\Settings;
use Performant\CustomerPortal\SiteRepository;
use WP_UnitTestCase;

/**
 * Covers Endpoint against real tables.
 */
class EndpointTest extends WP_UnitTestCase {

	/**
	 * Customer with a job site.
	 *
	 * @var int
	 */
	private $alice;

	/**
	 * Another customer.
	 *
	 * @var int
	 */
	private $bob;

	/**
	 * Alice's job site id.
	 *
	 * @var int
	 */
	private $site;

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::sites_table() . '`, `' . Lifecycle::links_table() . '`' ); // phpcs:ignore WordPress.DB
		Lifecycle::install();
		delete_option( Lifecycle::OPT_SETTINGS );
		Settings::forget_cache();
		$this->alice = self::factory()->user->create();
		$this->bob   = self::factory()->user->create();
		$this->site  = SiteRepository::insert(
			$this->alice,
			array(
				'name'      => 'Depot',
				'address_1' => '1 Main St',
				'city'      => 'Leeds',
				'postcode'  => 'LS1 1AA',
				'country'   => 'GB',
			)
		);
		wp_set_current_user( $this->alice );
		// WooCommerce made our slug a public query var when it registered the endpoint at init; a fresh request has not.
		global $wp;
		$wp->public_query_vars = array_values( array_diff( $wp->public_query_vars, array( 'job-sites', 'projects' ) ) );
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::sites_table() . '`, `' . Lifecycle::links_table() . '`' ); // phpcs:ignore WordPress.DB
		foreach ( array( Lifecycle::OPT_VERSION, Lifecycle::OPT_STATE, Lifecycle::OPT_SETTINGS ) as $option ) {
			delete_option( $option );
		}
		Settings::forget_cache();
		parent::tear_down();
	}

	private function vars() {
		return apply_filters( 'woocommerce_get_query_vars', array( 'orders' => 'orders' ) );
	}

	private function set_slug( $slug ) {
		update_option( Lifecycle::OPT_SETTINGS, array_merge( Settings::get(), array( 'slug' => $slug ) ) );
		Settings::forget_cache();
	}

	public function test_query_var_uses_the_slug() {
		$this->assertSame( 'job-sites', $this->vars()[ Endpoint::KEY ] );
		$this->set_slug( 'projects' );
		$this->assertSame( 'projects', $this->vars()[ Endpoint::KEY ] );
	}

	public function test_menu_item_follows_orders() {
		$items = apply_filters(
			'woocommerce_account_menu_items',
			array(
				'dashboard'       => 'Dashboard',
				'orders'          => 'Orders',
				'downloads'       => 'Downloads',
				'customer-logout' => 'Log out',
			)
		);
		$keys  = array_keys( $items );
		$this->assertSame( array( 'dashboard', 'orders', Endpoint::KEY, 'downloads', 'customer-logout' ), $keys );
		$this->assertSame( 'Job sites', $items[ Endpoint::KEY ] );
	}

	public function test_menu_item_before_logout_without_orders() {
		$items = apply_filters(
			'woocommerce_account_menu_items',
			array(
				'dashboard'       => 'Dashboard',
				'customer-logout' => 'Log out',
			)
		);
		$this->assertSame( array( 'dashboard', Endpoint::KEY, 'customer-logout' ), array_keys( $items ) );
	}

	public function test_routes() {
		$id = (string) $this->site;
		$this->assertSame( 'list', Endpoint::route( '' )['view'] );
		$this->assertSame( 'archived', Endpoint::route( '', array( 'view' => 'archived' ) )['view'] );
		$this->assertSame( 2, Endpoint::route( '', array( 'sites-page' => '2' ) )['page'] );
		$this->assertSame( 1, Endpoint::route( '', array( 'sites-page' => '-4' ) )['page'] );
		$this->assertSame( 'new', Endpoint::route( 'new' )['view'] );
		$site = Endpoint::route( $id );
		$this->assertSame( 'site', $site['view'] );
		$this->assertSame( 'Depot', $site['site']['name'] );
		$this->assertSame( 'edit', Endpoint::route( $id . '/edit' )['view'] );
		$this->assertSame( 'edit', Endpoint::route( $id . '/edit/' )['view'] );
		foreach ( array( '999', 'abc', $id . '/delete', '0' ) as $value ) {
			$route = Endpoint::route( $value );
			$this->assertSame( 404, $route['status'], $value );
		}
		$this->assertSame( 'site-not-found', Endpoint::route( '999' )['view'] );
		$this->assertSame( 'not-found', Endpoint::route( 'abc' )['view'] );
		$this->assertSame( 'not-found', Endpoint::route( '0' )['view'] );
	}

	public function test_another_customers_site_looks_like_a_missing_one() {
		wp_set_current_user( $this->bob );
		Settings::forget_cache();
		$theirs  = Endpoint::route( (string) $this->site );
		$missing = Endpoint::route( '999' );
		$this->assertSame( $missing, $theirs );
		$this->assertSame( 404, $theirs['status'] );
		$this->assertSame( 'site-not-found', $theirs['view'] );
		$edit = Endpoint::route( $this->site . '/edit' );
		$this->assertSame( $missing, $edit );
		ob_start();
		$this->set_view( $theirs );
		Endpoint::content();
		$one = ob_get_clean();
		ob_start();
		$this->set_view( $missing );
		Endpoint::content();
		$two = ob_get_clean();
		$this->assertSame( $one, $two );
	}

	private function set_view( array $route ) {
		$prop = new \ReflectionProperty( Endpoint::class, 'route' );
		$prop->setAccessible( true );
		$prop->setValue( null, $route );
	}

	public function test_logged_out_runs_no_query() {
		wp_set_current_user( 0 );
		global $wpdb;
		$before = $wpdb->num_queries;
		$route  = Endpoint::route( (string) $this->site );
		$this->assertSame( 200, $route['status'] );
		$this->assertSame( 'logged-out', $route['view'] );
		$this->assertSame( $before, $wpdb->num_queries );
	}

	public function test_refused_user_gets_no_menu_item_and_a_404() {
		add_filter( 'perfportal_enabled_for_user', '__return_false' );
		Settings::forget_cache();
		$items = apply_filters( 'woocommerce_account_menu_items', array( 'orders' => 'Orders' ) );
		$this->assertArrayNotHasKey( Endpoint::KEY, $items );
		$this->assertSame( 404, Endpoint::route( '' )['status'] );
		remove_filter( 'perfportal_enabled_for_user', '__return_false' );
	}

	public function test_missing_tables_are_unavailable_without_a_query() {
		delete_option( Lifecycle::OPT_VERSION );
		global $wpdb;
		$wpdb->queries = array();
		$before        = $wpdb->num_queries;
		$route         = Endpoint::route( (string) $this->site );
		$this->assertSame( 'unavailable', $route['view'] );
		$this->assertSame( 200, $route['status'] );
		$this->assertSame( $before, $wpdb->num_queries );
	}

	public function test_slug_collisions_remove_the_query_var_and_menu_item() {
		$this->set_slug( 'orders' );
		$this->assertArrayNotHasKey( Endpoint::KEY, $this->vars() );
		$this->assertTrue( Endpoint::slug_in_use( 'orders', array( 'orders' => 'orders' ) ) );

		$add = static function ( $vars ) {
			$vars['other'] = 'projects';
			return $vars;
		};
		add_filter( 'woocommerce_get_query_vars', $add, 10 );
		$this->set_slug( 'projects' );
		$this->assertArrayNotHasKey( Endpoint::KEY, $this->vars() );
		remove_filter( 'woocommerce_get_query_vars', $add, 10 );
	}

	public function test_a_public_query_var_collides() {
		$this->set_slug( 'page' );
		$this->assertTrue( Endpoint::slug_in_use( 'page', array() ) );
		$this->assertArrayNotHasKey( Endpoint::KEY, $this->vars() );
	}

	public function test_maybe_flush_runs_once() {
		Lifecycle::set_state( 'flush_rewrite', true );
		Endpoint::maybe_flush();
		$this->assertArrayNotHasKey( 'flush_rewrite', Lifecycle::state() );
		$count = did_action( 'generate_rewrite_rules' );
		Endpoint::maybe_flush();
		$this->assertSame( $count, did_action( 'generate_rewrite_rules' ) );
	}
}

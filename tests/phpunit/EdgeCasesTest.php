<?php
/**
 * SPEC §12 edge cases that have no test of their own, each with its expected result.
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests;

use Performant\CustomerPortal\Account\Endpoint;
use Performant\CustomerPortal\Account\OrderDisplay;
use Performant\CustomerPortal\Account\SiteForms;
use Performant\CustomerPortal\Account\SiteOrdersPage;
use Performant\CustomerPortal\Account\SitesPage;
use Performant\CustomerPortal\Admin\OrderScreen;
use Performant\CustomerPortal\Checkout\BlockScripts;
use Performant\CustomerPortal\Checkout\ClassicField;
use Performant\CustomerPortal\Checkout\SiteChoice;
use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\OrderLinks;
use Performant\CustomerPortal\Plugin;
use Performant\CustomerPortal\Settings;
use Performant\CustomerPortal\SiteRepository;
use Performant\CustomerPortal\Tests\Account\PortalPageTestCase;
use Performant\CustomerPortal\Tests\Checkout\CheckoutLab;

require_once __DIR__ . '/Account/PortalPageTestCase.php';
require_once __DIR__ . '/Checkout/CheckoutLab.php';
require_once dirname( __DIR__ ) . '/fixtures/portal/PortalFixture.php';

/**
 * One test per case of the issue; the cases that need WooCommerce skip without it, the "WooCommerce missing" one runs only without.
 */
class EdgeCasesTest extends PortalPageTestCase {

	use CheckoutLab;

	private const TRICKY = 'O\'Brien & "Sons" 🏗';

	/**
	 * Ids made by the portal fixture, when a test asked for it.
	 *
	 * @var array<string,mixed>
	 */
	private array $ids = array();

	public function set_up() {
		parent::set_up();
		SiteChoice::forget();
		Settings::forget_cache();
		if ( class_exists( 'WC_Order' ) ) {
			wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class )->create_database_tables();
			$this->lab_up();
		}
	}

	public function tear_down() {
		if ( $this->ids ) {
			PortalFixture::destroy();
			$this->ids = array();
		}
		if ( class_exists( 'WC_Order' ) ) {
			$this->lab_down();
		}
		delete_option( Lifecycle::OPT_SETTINGS );
		SiteChoice::forget();
		Settings::forget_cache();
		remove_all_actions( 'woocommerce_create_refund' );
		$_POST                     = array();
		$GLOBALS['wp']->query_vars = array();
		parent::tear_down();
	}

	private function needs_woocommerce(): void {
		if ( ! class_exists( 'WC_Order' ) ) {
			$this->markTestSkipped( 'WooCommerce is not loaded.' );
		}
	}

	private function fixture(): array {
		$this->needs_woocommerce();
		$this->ids = PortalFixture::create();
		SiteChoice::forget();
		return $this->ids;
	}

	private function links_of( int $order_id ): array {
		return $this->linked_sites( $order_id );
	}

	private function link_rows(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . Lifecycle::links_table() . '`' ); // phpcs:ignore WordPress.DB
	}

	/**
	 * What WordPress makes of a request path, for the endpoint's query vars.
	 *
	 * @param string $path Path below the site, e.g. my-account/jobs/5/.
	 * @return array<string,mixed> Query vars.
	 */
	private function resolve_path( string $path ): array {
		global $wp;
		$_SERVER['REQUEST_URI'] = '/' . $path;
		$wp->parse_request();
		return $wp->query_vars;
	}

	public function test_1_slug_changed_old_address_is_not_ours_and_the_menu_link_is_new() {
		$this->needs_woocommerce();
		$this->set_permalink_structure( '/%postname%/' );
		$page = self::factory()->post->create(
			array(
				'post_type'  => 'page',
				'post_name'  => 'my-account-edge',
				'post_title' => 'My account',
			)
		);
		$this->lab_option( 'woocommerce_myaccount_page_id', $page );
		$base = 'my-account-edge';

		Settings::save( Settings::sanitize( array_merge( Settings::get(), array( 'slug' => 'jobs' ) ) ), false );
		Settings::forget_cache();
		Endpoint::maybe_flush();
		// A fresh request registers the endpoints at init; do that step again, then flush as the scheduled flush does.
		WC()->query->init_query_vars();
		WC()->query->add_endpoints();
		flush_rewrite_rules( false );

		$new = $this->resolve_path( $base . '/jobs/5/' );
		$this->assertSame( '5', $new[ Endpoint::KEY ] ?? null, 'The new address reaches our endpoint: ' . wp_json_encode( $new ) );
		$old = $this->resolve_path( $base . '/job-sites/5/' );
		$this->assertArrayNotHasKey( Endpoint::KEY, $old, 'The old address no longer reaches our endpoint: ' . wp_json_encode( $old ) );

		wp_set_current_user( $this->alice );
		$items = Endpoint::add_menu_item( array( 'orders' => 'Orders' ) );
		$this->assertArrayHasKey( Endpoint::KEY, $items );
		$this->assertMatchesRegularExpression( '#/jobs/$#', wc_get_account_endpoint_url( Endpoint::KEY ) );
	}

	public function test_2_a_refund_keeps_the_link_and_is_not_an_order_in_the_list() {
		$ids   = $this->fixture();
		$alice = $ids['users']['alice'];
		$order = wc_get_order( $ids['orders']['alice'][0] );
		$site  = $ids['sites']['smith'];
		wp_set_current_user( $alice );

		$before_rows  = $this->link_rows();
		$before_list  = OrderLinks::order_ids_for_site( $alice, $site, 1 );
		$before_count = OrderLinks::counts_for_sites( $alice, array( $site ) );

		$refund = wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => '5.00',
				'reason'   => 'Edge case',
			)
		);
		$this->assertInstanceOf( \WC_Order_Refund::class, $refund );

		$this->assertSame( $before_rows, $this->link_rows(), 'No row is added for the refund.' );
		$this->assertSame( array(), $this->links_of( $refund->get_id() ) );
		$this->assertSame( array( $site ), $this->links_of( $order->get_id() ), 'The order stays linked.' );
		$this->assertSame( $before_list, OrderLinks::order_ids_for_site( $alice, $site, 1 ) );
		$this->assertNotContains( $refund->get_id(), OrderLinks::order_ids_for_site( $alice, $site, 1 )['ids'] );
		$this->assertSame( $before_count, OrderLinks::counts_for_sites( $alice, array( $site ) ) );
	}

	/**
	 * A checkout defines WOOCOMMERCE_CHECKOUT for the rest of the process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_3_order_again_has_no_job_site_until_chosen() {
		$ids         = $this->fixture();
		$this->alice = $ids['users']['alice'];
		$original    = wc_get_order( $ids['orders']['alice'][0] );
		$this->assertSame( array( $ids['sites']['smith'] ), $this->links_of( $original->get_id() ) );

		// What WooCommerce's order-again does: the same products back in the cart. The customer then chooses nothing.
		$products = array();
		foreach ( $original->get_items() as $item ) {
			$products[] = $this->lab['simple'] + 0 * $item->get_product_id();
		}
		$again = $this->place_classic( 0, $products );
		$this->assertNotSame( $original->get_id(), $again->get_id() );
		$this->assertSame( array(), $this->links_of( $again->get_id() ), 'No job site until one is chosen.' );
		$this->assertSame( array( $ids['sites']['smith'] ), $this->links_of( $original->get_id() ) );
	}

	public function test_4_a_switched_user_sees_the_switched_to_users_job_sites_only() {
		$ids = $this->fixture();
		wp_set_current_user( $ids['users']['alice'] );
		$this->assertCount( 2, SiteChoice::offered( get_current_user_id() ) );
		$this->capture( fn() => SitesPage::render_list( array( 'view' => 'active' ) ) );

		wp_set_current_user( $ids['users']['bob'] );
		$names = array_column( SiteChoice::offered( get_current_user_id() ), 'name' );
		sort( $names );
		$this->assertSame( array( 'Bob depot', 'Bob yard' ), $names );

		$html = $this->capture( fn() => SitesPage::render_list( array( 'view' => 'active' ) ) );
		$this->assertStringContainsString( 'Bob depot', $html );
		$this->assertStringNotContainsString( 'Smith residence', $html );
		$this->assertStringNotContainsString( 'Lake house', $html );
	}

	public function test_5_woocommerce_missing_boots_without_a_fatal() {
		if ( class_exists( 'WC_Order' ) ) {
			$this->markTestSkipped( 'WooCommerce is active: this case runs in the WooCommerce-off leg.' );
		}
		$this->assertTrue( class_exists( Plugin::class ) );
		Plugin::boot();
		do_action( 'init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		do_action( 'template_redirect' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		do_action( 'admin_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$this->assertFalse( function_exists( 'WC' ), 'WooCommerce is really absent.' );
		$this->assertSame( array(), SiteRepository::active_for_customer( $this->alice ), 'Our own tables still answer.' );
	}

	public function test_6_two_hundred_job_sites_at_checkout() {
		$this->needs_woocommerce();
		$this->many( 200 );
		SiteChoice::forget();

		$queries = 0;
		$count   = static function ( $sql ) use ( &$queries ) {
			if ( false !== strpos( $sql, Lifecycle::sites_table() ) || false !== strpos( $sql, Lifecycle::links_table() ) ) {
				++$queries;
			}
			return $sql;
		};
		add_filter( 'query', $count );
		$html  = $this->capture( array( ClassicField::class, 'render' ) );
		$block = ( new BlockScripts() )->get_script_data();
		remove_filter( 'query', $count );

		$this->assertSame( 201, substr_count( $html, '<option' ), '200 job sites and No job site.' );
		$this->assertCount( 200, $block['sites'] );
		$this->assertSame( 1, $queries, 'One query of ours for both.' );
	}

	public function test_7_special_characters_are_saved_and_escaped_everywhere() {
		$this->needs_woocommerce();
		$result = SiteForms::handle(
			$this->alice,
			array(
				'perfportal_action'  => 'save',
				'perfportal_site_id' => '0',
				'perfportal_name'    => wp_slash( self::TRICKY ),
				'shipping_country'   => 'CA',
				'shipping_address_1' => '12 Oak St',
				'shipping_city'      => 'Toronto',
				'shipping_state'     => 'ON',
				'shipping_postcode'  => 'M4C 1A1',
			)
		);
		$this->assertSame( 'success', $result['type'], wp_json_encode( $result ) );
		$site = SiteRepository::active_for_customer( $this->alice )[0];
		$this->assertSame( self::TRICKY, $site['name'], 'Saved as entered.' );

		$order = new \WC_Order();
		$order->set_customer_id( $this->alice );
		$order->set_status( 'processing' );
		$order->save();
		$this->link( $order->get_id(), $site['id'], 'processing', '2026-01-01 00:00:00' );

		$escaped = '&amp; &quot;Sons&quot; 🏗';
		OrderDisplay::register();
		OrderScreen::register();
		$route = Endpoint::route( (string) $site['id'] );
		global $wp;
		$wp->query_vars = array( 'view-order' => (string) $order->get_id() );
		$views          = array(
			'select'       => $this->capture( array( ClassicField::class, 'render' ) ),
			'list'         => $this->capture( fn() => SitesPage::render_list( array( 'view' => 'active' ) ) ),
			'site page'    => $this->capture( fn() => SiteOrdersPage::render( $route ) ),
			'orders col'   => $this->capture( fn() => do_action( 'woocommerce_my_account_my_orders_column_' . OrderDisplay::COLUMN, $order ) ),
			'view order'   => $this->capture( fn() => do_action( 'woocommerce_order_details_after_order_table', $order ) ),
			'admin orders' => $this->capture( fn() => do_action( 'manage_woocommerce_page_wc-orders_custom_column', 'perfportal_job_site', $order ) ), // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		);
		foreach ( $views as $view => $html ) {
			$this->assertNotSame( '', $html, $view );
			$this->assertStringContainsString( $escaped, $html, $view );
			$this->assertStringNotContainsString( 'Brien & ', $html, $view );
			$this->assertStringNotContainsString( '"Sons"', $html, $view );
		}

		$json = (string) wp_json_encode( ( new BlockScripts() )->get_script_data() );
		$this->assertStringStartsWith( self::TRICKY, json_decode( $json, true )['sites'][0]['label'] );
	}
}

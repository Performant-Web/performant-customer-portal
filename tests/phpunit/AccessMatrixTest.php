<?php
/**
 * The access matrix for F1 (SPEC §12): every server route, as a logged-out visitor, bob, sam and alice.
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests;

use Performant\CustomerPortal\Account\Endpoint;
use Performant\CustomerPortal\Account\OrderDisplay;
use Performant\CustomerPortal\Account\SiteExport;
use Performant\CustomerPortal\Account\SiteImport;
use Performant\CustomerPortal\Account\SiteForms;
use Performant\CustomerPortal\Account\SitesPage;
use Performant\CustomerPortal\SiteCsv;
use Performant\CustomerPortal\Admin\CustomerSiteForms;
use Performant\CustomerPortal\Admin\CustomerSites;
use Performant\CustomerPortal\Admin\OrderScreen;
use Performant\CustomerPortal\Admin\OrdersFilter;
use Performant\CustomerPortal\Admin\Screen;
use Performant\CustomerPortal\Checkout\BlockIntegration;
use Performant\CustomerPortal\Checkout\BlockScripts;
use Performant\CustomerPortal\Checkout\ClassicField;
use Performant\CustomerPortal\Checkout\SiteChoice;
use Performant\CustomerPortal\Checkout\SiteSaver;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Performant\CustomerPortal\Jobs\RepairJob;
use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\Settings;
use Performant\CustomerPortal\SiteRepository;
use Performant\CustomerPortal\Tests\Account\PortalPageTestCase;
use WPDieException;

require_once __DIR__ . '/Account/PortalPageTestCase.php';
require_once dirname( __DIR__ ) . '/fixtures/portal/PortalFixture.php';

/**
 * One test per matrix row, each run for every column.
 */
class AccessMatrixTest extends PortalPageTestCase {

	/**
	 * Ids by name, from the fixture.
	 *
	 * @var array<string,mixed>
	 */
	private $ids;

	public function set_up() {
		parent::set_up();
		$this->ids   = PortalFixture::create();
		$this->alice = $this->ids['users']['alice'];
		// The test suite's roles lack WooCommerce's capabilities, as ScreenTest finds too.
		get_userdata( $this->ids['users']['sam'] )->add_cap( 'manage_woocommerce' );
	}

	public function tear_down() {
		PortalFixture::destroy();
		delete_option( 'perfportal_settings' );
		parent::tear_down();
	}

	/**
	 * The columns: a user key, or 'visitor' for no one.
	 *
	 * @return array<string,array<int,string>>
	 */
	public static function columns(): array {
		return array(
			'logged-out' => array( 'visitor' ),
			'bob'        => array( 'bob' ),
			'sam'        => array( 'sam' ),
			'alice'      => array( 'alice' ),
		);
	}

	private function act_as( string $who ): void {
		wp_set_current_user( 'visitor' === $who ? 0 : $this->ids['users'][ $who ] );
	}

	/**
	 * Every job site and link row, to compare before and after.
	 *
	 * @return array<string,mixed>
	 */
	private function snapshot(): array {
		global $wpdb;
		return array(
			$wpdb->get_results( 'SELECT * FROM `' . Lifecycle::sites_table() . '` ORDER BY id', ARRAY_A ), // phpcs:ignore WordPress.DB
			$wpdb->get_results( 'SELECT * FROM `' . Lifecycle::links_table() . '` ORDER BY order_id', ARRAY_A ), // phpcs:ignore WordPress.DB
		);
	}

	private function page_html( array $route ): string {
		Endpoint::set_route( $route );
		return $this->capture( array( Endpoint::class, 'content' ) );
	}

	/**
	 * One column.
	 *
	 * @dataProvider columns
	 * @param string $who Column.
	 */
	public function test_list( string $who ) {
		$this->act_as( $who );
		$route = Endpoint::route( '' );
		if ( 'visitor' === $who ) {
			$this->assertSame( 'logged-out', $route['view'] );
			$html = $this->page_html( $route );
			$this->assertSame( '', $html );
			return;
		}
		$html  = $this->page_html( $route );
		$names = array(
			'alice' => 'Smith residence',
			'bob'   => 'Bob depot',
			'sam'   => 'Sam shed',
		);
		$this->assertStringContainsString( $names[ $who ], $html );
		foreach ( array_diff_key( $names, array( $who => 1 ) ) as $other ) {
			$this->assertStringNotContainsString( $other, $html );
		}
		$this->assertSame( 'alice' === $who, str_contains( $html, 'Lake house' ) );
	}

	/**
	 * One column.
	 *
	 * @dataProvider columns
	 * @param string $who Column.
	 */
	public function test_site_page_and_edit_form( string $who ) {
		$id = $this->ids['sites']['smith'];
		$this->act_as( $who );
		foreach ( array( $id . '/', $id . '/edit/' ) as $value ) {
			$route = Endpoint::route( $value );
			if ( 'visitor' === $who ) {
				$this->assertSame( 'logged-out', $route['view'] );
				$this->assertStringNotContainsString( 'Smith residence', $this->page_html( $route ) );
				continue;
			}
			if ( 'alice' === $who ) {
				$this->assertSame( 200, $route['status'], $value );
				$this->assertStringContainsString( 'Smith residence', $this->page_html( $route ), $value );
				continue;
			}
			$missing = Endpoint::route( '999999' . ( str_ends_with( $value, 'edit/' ) ? '/edit/' : '/' ) );
			$this->assertSame( 'site-not-found', $route['view'], $value );
			$this->assertSame( 404, $route['status'], $value );
			$this->assertSame( $missing, $route, $value );
			$html = $this->page_html( $route );
			$this->assertSame( $this->page_html( $missing ), $html, $value );
			$this->assertStringNotContainsString( 'Smith residence', $html );
			$this->assertStringNotContainsString( 'Oak St', $html );
		}
	}

	/**
	 * Post one action the way SiteForms receives it.
	 *
	 * @param string $who    Column.
	 * @param string $action save, archive, restore or remove.
	 * @return array<string,mixed>|null The handle() result; null when the handler does nothing (logged out).
	 */
	private function post( string $who, string $action ): ?array {
		$post = array(
			'perfportal_action'    => $action,
			'perfportal_site_id'   => (string) $this->ids['sites']['smith'],
			'perfportal_name'      => 'Changed by ' . $who,
			'perfportal_reference' => 'X-1',
			'shipping_country'     => 'CA',
			'shipping_address_1'   => '1 Changed St',
			'shipping_city'        => 'Toronto',
			'shipping_state'       => 'ON',
			'shipping_postcode'    => 'M4C 1A1',
		);
		$this->act_as( $who );
		if ( 'visitor' === $who ) {
			$_POST                     = $post;
			$_SERVER['REQUEST_METHOD'] = 'POST';
			SiteForms::maybe_handle();
			unset( $_POST );
			$_SERVER['REQUEST_METHOD'] = 'GET';
			return null;
		}
		return SiteForms::handle( get_current_user_id(), $post );
	}

	/**
	 * One column.
	 *
	 * @dataProvider columns
	 * @param string $who Column.
	 */
	public function test_post_actions( string $who ) {
		foreach ( array( 'save', 'archive', 'restore', 'remove' ) as $action ) {
			$before = $this->snapshot();
			$result = $this->post( $who, $action );
			if ( 'alice' === $who ) {
				// Allowed as F1 says: save and archive change her row; remove is refused only because the job site has orders.
				$this->assertNotSame( 'Job site not found.', $result['notice'], $action );
				continue;
			}
			$this->assertSame( $before, $this->snapshot(), "$who $action changed something" );
			if ( null !== $result ) {
				$this->assertSame( 'Job site not found.', $result['notice'], "$who $action" );
			}
		}
		if ( 'alice' === $who ) {
			$site = SiteRepository::find_for_customer( $this->ids['sites']['smith'], $this->alice );
			$this->assertSame( 'Changed by alice', $site['name'] );
			$this->assertNotNull( $site );
		}
	}

	/**
	 * The F11 staff screen for alice (`customer=` alice, and bob's id): who may see it and what it shows.
	 *
	 * @dataProvider columns
	 * @param string $who Column.
	 */
	public function test_staff_screen( string $who ) {
		get_userdata( $this->ids['users']['sam'] )->add_cap( 'edit_shop_orders' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
		$this->act_as( $who );
		$smith = (string) $this->ids['sites']['smith'];
		$bob   = (string) $this->ids['users']['bob'];
		$alice = (string) $this->alice;
		$edit  = array(
			'view' => 'edit',
			'site' => $smith,
		);
		if ( 'sam' !== $who ) {
			$this->assertFalse( current_user_can( CustomerSites::CAP ) );
			foreach ( array( $alice, $bob ) as $customer ) {
				$html = '';
				try {
					$html = $this->capture( fn() => CustomerSites::render( array( 'customer' => $customer ) + $edit ) );
					$this->fail( 'The staff screen was shown to ' . $who );
				} catch ( WPDieException $e ) {
					$this->assertStringNotContainsString( 'Smith residence', $e->getMessage() );
				}
				$this->assertStringNotContainsString( 'Smith residence', $html );
			}
			return;
		}
		$list = $this->capture( fn() => CustomerSites::render( array( 'customer' => $alice ) ) );
		$this->assertStringContainsString( 'Smith residence', $list );
		$this->assertStringNotContainsString( 'Bob depot', $list );
		$other = $this->capture( fn() => CustomerSites::render( array( 'customer' => $bob ) + $edit ) );
		$this->assertStringContainsString( 'Job site not found.', $other );
		$this->assertStringNotContainsString( 'Smith residence', $other );
		$this->assertStringNotContainsString( 'Oak St', $other );
	}

	/**
	 * The F11 POST actions: refused users change nothing; sam with bob's id in `customer=` finds nothing of alice's.
	 *
	 * @dataProvider columns
	 * @param string $who Column.
	 */
	public function test_staff_post_actions( string $who ) {
		get_userdata( $this->ids['users']['sam'] )->add_cap( 'edit_shop_orders' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
		$this->act_as( $who );
		$bob = $this->ids['users']['bob'];
		foreach ( array( 'save', 'archive', 'restore', 'remove' ) as $action ) {
			$before = $this->snapshot();
			$post   = array(
				'perfportal_action'  => $action,
				'perfportal_site_id' => (string) $this->ids['sites']['smith'],
				'perfportal_name'    => 'Changed by ' . $who,
				'perfportal_nonce'   => wp_create_nonce( CustomerSites::nonce_action( $this->alice, $action ) ),
			);
			if ( 'sam' === $who ) {
				$post['perfportal_nonce'] = wp_create_nonce( CustomerSites::nonce_action( $bob, $action ) );
				$result                   = CustomerSiteForms::handle( $bob, $post );
				$this->assertSame( 'Job site not found.', $result['notice'], $action );
			} else {
				$_POST                     = $post;
				$_GET['customer']          = (string) $this->alice;
				$_SERVER['REQUEST_METHOD'] = 'POST';
				CustomerSiteForms::maybe_handle();
				unset( $_POST, $_GET['customer'] );
				$_SERVER['REQUEST_METHOD'] = 'GET';
				$this->assertNull( CustomerSiteForms::pending(), "$who $action" );
			}
			$this->assertSame( $before, $this->snapshot(), "$who $action changed something" );
		}
	}

	/**
	 * The v0.2 route POST export: it holds only the session customer's job sites (SPEC §12).
	 *
	 * @dataProvider columns
	 * @param string $who Column.
	 */
	public function test_post_export( string $who ) {
		$this->act_as( $who );
		if ( 'visitor' === $who ) {
			$_POST                     = array( 'perfportal_action' => 'export' );
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$out                       = $this->capture( array( SiteExport::class, 'maybe_handle' ) );
			unset( $_POST );
			$_SERVER['REQUEST_METHOD'] = 'GET';
			$this->assertSame( '', $out );
			return;
		}
		$id     = get_current_user_id();
		$result = SiteExport::handle(
			$id,
			array(
				'perfportal_action' => 'export',
				'perfportal_nonce'  => wp_create_nonce( SitesPage::NONCE ),
			)
		);

		$names = array_column( SiteCsv::read( (string) $result['csv'] )['rows'], 'name' );
		sort( $names );
		$this->assertSame( $this->expected_export_names( $who ), $names, "$who's export holds other job sites" );
	}

	/**
	 * The job site names each column's export must hold, sorted: fixed in PortalFixture, not read back from the
	 * repository, so a leak across customers makes this fail.
	 *
	 * @param string $who Column.
	 * @return array<int,string>
	 */
	private function expected_export_names( string $who ): array {
		$names = array(
			'alice' => array( 'Lake house', 'Old job', 'Smith residence' ),
			'bob'   => array( 'Bob depot', 'Bob yard' ),
			'sam'   => array( 'Sam shed' ),
		);
		return $names[ $who ];
	}

	/**
	 * The v0.2 route job-sites/import/ and POST import (SPEC §12): rows go to the session customer only.
	 *
	 * @dataProvider columns
	 * @param string $who Column.
	 */
	public function test_import( string $who ) {
		$this->act_as( $who );
		$route = Endpoint::route( 'import' );
		if ( 'visitor' === $who ) {
			$this->assertSame( 'logged-out', $route['view'] );
			$before                    = $this->snapshot();
			$_POST                     = array( 'perfportal_action' => 'import' );
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$this->capture( array( SiteImport::class, 'maybe_handle' ) );
			unset( $_POST );
			$_SERVER['REQUEST_METHOD'] = 'GET';
			$this->assertSame( $before, $this->snapshot() );
			return;
		}
		$this->assertSame( 'import', $route['view'] );
		$id     = get_current_user_id();
		$before = $this->snapshot();
		$file   = array(
			'error'    => UPLOAD_ERR_OK,
			'name'     => 'sites.csv',
			'tmp_name' => wp_tempnam( 'perfportal' ),
		);
		file_put_contents( $file['tmp_name'], "name,address_1,city,postcode,country\nImported,1 Road,Leeds,LS1 1AA,GB\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$post   = array(
			'perfportal_action' => 'import',
			'perfportal_nonce'  => wp_create_nonce( SitesPage::NONCE ),
		);
		$result = SiteImport::handle( $id, $post, $file, false );
		unlink( $file['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$this->assertSame( 1, $result['imported'] );
		$names = array_column( SiteRepository::all_for_customer( $id ), 'name' );
		$this->assertContains( 'Imported', $names );
		foreach ( $this->ids['users'] as $key => $other ) {
			if ( $other !== $id ) {
				$this->assertNotContains( 'Imported', array_column( SiteRepository::all_for_customer( $other ), 'name' ), $key );
			}
		}
		$this->assertNotSame( $before, $this->snapshot() );
	}

	/**
	 * A user the filter refuses gets 404 for the import page.
	 */
	public function test_import_page_is_404_for_a_refused_user() {
		add_filter( 'perfportal_enabled_for_user', '__return_false' );
		$this->act_as( 'bob' );
		$route = Endpoint::route( 'import' );
		remove_filter( 'perfportal_enabled_for_user', '__return_false' );
		$this->assertSame( 404, $route['status'] );
	}

	/**
	 * One column.
	 *
	 * @dataProvider columns
	 * @param string $who Column.
	 */
	public function test_our_screen( string $who ) {
		$this->act_as( $who );
		$before = get_option( 'perfportal_settings' );
		if ( 'sam' === $who ) {
			$this->assertStringContainsString( 'Customer Portal', $this->capture( array( Screen::class, 'render' ) ) );
			return;
		}
		try {
			Screen::render();
			$this->fail( 'The screen was shown to ' . $who );
		} catch ( WPDieException $e ) {
			$this->assertSame( 403, $e->getCode() ? (int) $e->getCode() : 403 );
		}
		// The save route, with a valid nonce for that user: still refused.
		$_POST = array(
			'_wpnonce' => wp_create_nonce( Screen::ACTION ),
			'label'    => 'Hacked',
			'slug'     => 'hacked',
		);
		try {
			Screen::handle();
			$this->fail( 'The settings were saved for ' . $who );
		} catch ( WPDieException $e ) {
			$this->assertStringContainsString( 'not allowed', $e->getMessage() );
		}
		unset( $_POST );
		Settings::forget_cache();
		$this->assertSame( $before, get_option( 'perfportal_settings' ) );
		$this->assertNotSame( 'hacked', Settings::slug() );
	}

	/**
	 * Run an action, catching its redirect.
	 *
	 * @param callable $handler The handler.
	 * @return string The redirect address, or the die message.
	 */
	private function run_action( callable $handler ): string {
		$catch = static function ( $location ) {
			throw new \RuntimeException( 'redirect:' . $location ); // phpcs:ignore WordPress.Security.EscapeOutput
		};
		add_filter( 'wp_redirect', $catch );
		try {
			$handler();
			return '';
		} catch ( WPDieException $e ) {
			return 'die:' . $e->getCode();
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		} finally {
			remove_filter( 'wp_redirect', $catch );
		}
	}

	/**
	 * Both repair actions with a wrong nonce: 403, nothing starts or stops. Sam with the nonce is let through.
	 *
	 * @dataProvider columns
	 * @param string $who Column.
	 */
	public function test_repair_actions( string $who ) {
		$this->act_as( $who );
		$handlers = array(
			Screen::REPAIR => array( Screen::class, 'handle_repair' ),
			Screen::CANCEL => array( Screen::class, 'handle_cancel' ),
		);
		foreach ( $handlers as $action => $handler ) {
			$_POST = array( '_wpnonce' => 'wrong' );
			$this->assertSame( 'die:403', $this->run_action( $handler ), $who . ' ' . $action );
			$this->assertFalse( RepairJob::status()['running'] );
		}
		if ( 'sam' !== $who ) {
			$_POST = array( '_wpnonce' => wp_create_nonce( Screen::REPAIR ) );
			$this->assertSame( 'die:403', $this->run_action( $handlers[ Screen::REPAIR ] ) );
			$this->assertFalse( RepairJob::status()['running'] );
			unset( $_POST );
			return;
		}
		$_POST = array( '_wpnonce' => wp_create_nonce( Screen::REPAIR ) );
		$this->assertStringStartsWith( 'redirect:', $this->run_action( $handlers[ Screen::REPAIR ] ) );
		$this->assertTrue( RepairJob::status()['running'] );
		$again = $this->run_action( $handlers[ Screen::REPAIR ] );
		$this->assertStringContainsString( 'perfportal_notice=repair_running', $again );
		$_GET['perfportal_notice'] = 'repair_running';
		$this->assertStringContainsString( 'A repair is already running.', $this->capture( array( Screen::class, 'render' ) ) );
		unset( $_GET['perfportal_notice'] );
		$_POST = array( '_wpnonce' => wp_create_nonce( Screen::CANCEL ) );
		$this->assertStringStartsWith( 'redirect:', $this->run_action( $handlers[ Screen::CANCEL ] ) );
		$this->assertFalse( RepairJob::status()['running'] );
		unset( $_POST );
	}

	private const REFUSAL = "That job site can't be used. Choose another, or No job site.";

	/**
	 * Alice's linked order (Smith residence).
	 */
	private function alice_order(): \WC_Order {
		return wc_get_order( $this->ids['orders']['alice'][0] );
	}

	private function links_of( int $order_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM `' . Lifecycle::links_table() . '` WHERE order_id = %d', $order_id ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * The view-order line, as WooCommerce draws it: only when its own view_order check passes.
	 *
	 * @param \WC_Order $order The order.
	 * @param string    $endpoint view-order, order-received or order-pay.
	 */
	private function order_line( \WC_Order $order, string $endpoint ): string {
		global $wp;
		$wp->query_vars = array( $endpoint => (string) $order->get_id() );
		$html           = $this->capture( fn() => do_action( 'woocommerce_order_details_after_order_table', $order ) ); // phpcs:ignore WordPress.NamingConventions
		$wp->query_vars = array();
		return $html;
	}

	/**
	 * One column.
	 *
	 * @dataProvider columns
	 * @param string $who Column.
	 */
	public function test_orders_tab_and_view_order( string $who ) {
		OrderDisplay::register();
		Settings::forget_cache();
		$this->act_as( $who );
		$order = $this->alice_order();
		$cell  = $this->capture( fn() => do_action( 'woocommerce_my_account_my_orders_column_' . OrderDisplay::COLUMN, $order ) ); // phpcs:ignore WordPress.NamingConventions
		$line  = $this->order_line( $order, 'view-order' );
		$can   = current_user_can( 'view_order', $order->get_id() ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's.
		if ( 'alice' === $who ) {
			$this->assertTrue( $can );
			$this->assertSame( 'Smith residence', $cell );
			$this->assertStringContainsString( 'Smith residence', $line );
			return;
		}
		// WooCommerce refuses the page itself; and if it were drawn anyway, ours names nothing.
		$this->assertFalse( $can, $who );
		$this->assertSame( '—', $cell );
		$this->assertSame( '', $line );
	}

	/**
	 * One column.
	 *
	 * @dataProvider columns
	 * @param string $who Column.
	 */
	public function test_order_received_and_order_pay( string $who ) {
		OrderDisplay::register();
		Settings::forget_cache();
		$this->act_as( $who );
		$order = $this->alice_order();
		foreach ( array( 'order-received', 'order-pay' ) as $endpoint ) {
			$this->assertStringNotContainsString( 'Smith residence', $this->order_line( $order, $endpoint ), "$who $endpoint" );
		}
	}

	/**
	 * Classic checkout: validation, then the order is processed (when validation passed).
	 *
	 * @dataProvider columns
	 * @param string $who Column.
	 */
	public function test_classic_checkout_with_alices_site( string $who ) {
		$this->act_as( $who );
		SiteChoice::forget();
		Settings::forget_cache();
		$before = $this->snapshot();
		$order  = new \WC_Order();
		$order->set_customer_id( get_current_user_id() );
		$order->set_status( 'pending' );
		$order->save();
		$before = $this->snapshot();

		$_POST['perfportal_site_id'] = (string) $this->ids['sites']['smith'];
		$errors                      = new \WP_Error();
		SiteChoice::on_validation( array(), $errors );
		unset( $_POST['perfportal_site_id'] );

		if ( in_array( $who, array( 'bob', 'sam' ), true ) ) {
			$this->assertSame( self::REFUSAL, $errors->get_error_message( 'perfportal_site' ), $who );
			$this->assertSame( $before, $this->snapshot(), "$who changed something" );
			return;
		}
		$this->assertSame( array(), $errors->get_error_codes(), $who );
		SiteChoice::on_processed( $order->get_id(), array(), $order );
		$this->assertSame( 'alice' === $who ? 1 : 0, $this->links_of( $order->get_id() ), $who );
	}

	/**
	 * Classic checkout with a ticked "save this delivery address": only ever saved to the shopper.
	 *
	 * @dataProvider columns
	 * @param string $who Column.
	 */
	public function test_classic_checkout_with_new_site( string $who ) {
		$this->act_as( $who );
		SiteChoice::forget();
		SiteSaver::forget();
		Settings::forget_cache();
		wc_load_cart();
		$product = new \WC_Product_Simple();
		$product->set_regular_price( '10' );
		$product->save();
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $product->get_id() );
		$order = new \WC_Order();
		$order->set_customer_id( get_current_user_id() );
		$order->set_shipping_address_1( '5 Shore Rd' );
		$order->set_shipping_city( 'Kingston' );
		$order->set_shipping_state( 'ON' );
		$order->set_shipping_postcode( 'K7L 1A1' );
		$order->set_shipping_country( 'CA' );
		$shipping = new \WC_Order_Item_Shipping();
		$shipping->set_method_id( 'flat_rate' );
		$order->add_item( $shipping );
		$order->set_status( 'pending' );
		$order->save();
		add_filter( 'woocommerce_cart_needs_shipping_address', '__return_true' );
		$_POST = array(
			SiteSaver::TICK => '1',
			SiteSaver::NAME => 'Brand new',
		);
		$data  = array(
			'shipping_address_1' => '5 Shore Rd',
			'shipping_city'      => 'Kingston',
			'shipping_state'     => 'ON',
			'shipping_postcode'  => 'K7L 1A1',
			'shipping_country'   => 'CA',
		);
		SiteSaver::on_validation( $data, new \WP_Error() );
		SiteSaver::on_processed( $order->get_id(), $data, $order );
		remove_filter( 'woocommerce_cart_needs_shipping_address', '__return_true' );
		$_POST = array();
		global $wpdb;
		$owners = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT customer_id FROM `' . Lifecycle::sites_table() . '` WHERE name = %s', 'Brand new' ) ) ); // phpcs:ignore WordPress.DB
		if ( in_array( $who, array( 'alice', 'bob', 'sam' ), true ) ) {
			$this->assertSame( array( get_current_user_id() ), $owners, $who );
		} else {
			$this->assertSame( array(), $owners, $who );
		}
		$this->assertSame( array(), array_diff( $owners, array( get_current_user_id() ) ), $who );
	}

	/**
	 * Store API checkout.
	 *
	 * @dataProvider columns
	 * @param string $who Column.
	 */
	public function test_store_api_checkout_with_alices_site( string $who ) {
		if ( ! class_exists( RouteException::class ) ) {
			$this->markTestSkipped( 'The Store API is not loaded.' );
		}
		$this->act_as( $who );
		SiteChoice::forget();
		BlockIntegration::forget();
		Settings::forget_cache();
		$order = new \WC_Order();
		$order->set_customer_id( get_current_user_id() );
		$order->set_status( 'pending' );
		$order->save();
		$before  = $this->snapshot();
		$request = new \WP_REST_Request( 'POST', BlockIntegration::ROUTE );
		$request->set_param( 'extensions', array( BlockIntegration::NAMESPACE_ID => array( 'site_id' => $this->ids['sites']['smith'] ) ) );
		BlockIntegration::record_user( null, array(), $request );
		try {
			BlockIntegration::on_update_order( $order, $request );
			$refused = false;
		} catch ( RouteException $e ) {
			$refused = true;
			$this->assertSame( self::REFUSAL, $e->getMessage() );
		}
		BlockIntegration::forget();
		$this->assertSame( in_array( $who, array( 'bob', 'sam' ), true ), $refused, $who );
		if ( $refused ) {
			$this->assertSame( $before, $this->snapshot(), "$who changed something" );
		}
		$this->assertSame( 'alice' === $who ? 1 : 0, $this->links_of( $order->get_id() ), $who );
	}

	/**
	 * Store API checkout with `new_site`: the job site goes to the session customer only (SPEC §12, F8).
	 *
	 * @dataProvider columns
	 * @param string $who Column.
	 */
	public function test_store_api_checkout_with_new_site( string $who ) {
		if ( ! class_exists( RouteException::class ) ) {
			$this->markTestSkipped( 'The Store API is not loaded.' );
		}
		$this->act_as( $who );
		SiteChoice::forget();
		SiteSaver::forget();
		BlockIntegration::forget();
		Settings::forget_cache();
		$order = new \WC_Order();
		$order->set_customer_id( get_current_user_id() );
		$order->set_status( 'pending' );
		$order->set_shipping_address_1( '5 Shore Rd' );
		$order->set_shipping_city( 'Kingston' );
		$order->set_shipping_state( 'ON' );
		$order->set_shipping_postcode( 'K7L 1A1' );
		$order->set_shipping_country( 'CA' );
		$line = new \WC_Order_Item_Shipping();
		$line->set_method_id( 'flat_rate' );
		$order->add_item( $line );
		$order->save();
		$request = new \WP_REST_Request( 'POST', BlockIntegration::ROUTE );
		$request->set_param( 'extensions', array( BlockIntegration::NAMESPACE_ID => array( 'new_site' => array( 'name' => 'Brand new' ) ) ) );
		BlockIntegration::record_user( null, array(), $request );
		BlockIntegration::on_update_order( $order, $request );
		BlockIntegration::forget();
		global $wpdb;
		$owners = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT customer_id FROM `' . Lifecycle::sites_table() . '` WHERE name = %s', 'Brand new' ) ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( 'visitor' === $who ? array() : array( get_current_user_id() ), $owners, $who );
		$this->assertSame( 'visitor' === $who ? 0 : 1, $this->links_of( $order->get_id() ), $who );
	}

	/**
	 * What the checkout page is given: the classic select and the block's script data.
	 *
	 * @dataProvider columns
	 * @param string $who Column.
	 */
	public function test_checkout_page_data( string $who ) {
		$this->act_as( $who );
		SiteChoice::forget();
		Settings::forget_cache();
		$expected = array(
			'visitor' => array(),
			'alice'   => array( 'Smith residence', 'Lake house' ),
			'bob'     => array( 'Bob depot', 'Bob yard' ),
			'sam'     => array( 'Sam shed' ),
		)[ $who ];
		$every    = array( 'Smith residence', 'Lake house', 'Old job', 'Bob depot', 'Bob yard', 'Sam shed' );
		$html     = $this->capture( array( ClassicField::class, 'render' ) );
		$data     = wp_json_encode( ( new BlockScripts() )->get_script_data() );
		foreach ( $every as $name ) {
			$in = in_array( $name, $expected, true );
			$this->assertSame( $in, str_contains( $html, $name ), "$who select $name" );
			$this->assertSame( $in, str_contains( (string) $data, $name ), "$who block $name" );
		}
	}

	/**
	 * Sam only: the others have no admin access.
	 */
	public function test_order_screen_meta_box() {
		get_userdata( $this->ids['users']['sam'] )->add_cap( 'edit_shop_orders' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's.
		wp_set_current_user( 0 );
		wp_set_current_user( $this->ids['users']['sam'] );
		$this->assertTrue( current_user_can( 'edit_shop_orders' ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown
		$order = $this->alice_order();
		$html  = $this->capture( fn() => OrderScreen::render( $order ) );
		foreach ( array( 'Smith residence', 'Lake house' ) as $name ) {
			$this->assertStringContainsString( $name, $html );
		}
		foreach ( array( 'Bob depot', 'Bob yard', 'Sam shed' ) as $name ) {
			$this->assertStringNotContainsString( $name, $html );
		}
		\WC_Admin_Meta_Boxes::$meta_box_errors = array();
		$before                                = $this->snapshot();
		$_POST                                 = array(
			OrderScreen::NONCE    => wp_create_nonce( OrderScreen::NONCE ),
			'perfportal_site_id'  => (string) $this->ids['sites']['bob_depot'],
			'perfportal_site_was' => (string) $this->ids['sites']['smith'],
		);
		OrderScreen::save( $order->get_id() );
		$_POST = array();
		$this->assertSame( $before, $this->snapshot() );
		$this->assertContains( "That job site belongs to another customer, so the order's job site wasn't changed.", \WC_Admin_Meta_Boxes::$meta_box_errors );
	}

	/**
	 * The v0.2 row "the Orders list with perfportal_site" (SPEC §12): sam filters; the others run nothing of ours.
	 *
	 * @dataProvider columns
	 * @param string $who Column.
	 */
	public function test_orders_list_with_site_filter( string $who ) {
		get_userdata( $this->ids['users']['sam'] )->add_cap( 'edit_shop_orders' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's.
		$this->act_as( $who );
		$GLOBALS['current_screen'] = \WP_Screen::get( 'edit-shop_order' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- is_admin() without firing current_screen.
		$_GET                      = array( OrdersFilter::PARAM => 'Smith' ); // phpcs:ignore WordPress.Security.NonceVerification
		OrdersFilter::reset();
		$ours  = 0;
		$count = function ( $sql ) use ( &$ours ) {
			$ours += false !== strpos( $sql, Lifecycle::sites_table() ) ? 1 : 0;
			return $sql;
		};
		add_filter( 'query', $count );
		$filter = OrdersFilter::current();
		$html   = $this->capture( array( OrdersFilter::class, 'render_box' ) );
		remove_filter( 'query', $count );
		$_GET                      = array();
		$GLOBALS['current_screen'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		OrdersFilter::reset();
		if ( 'sam' === $who ) {
			$this->assertSame( 'ok', $filter['state'] ?? '' );
			$this->assertContains( 'Smith residence', array_column( $filter['sites'], 'name' ) );
			$this->assertStringContainsString( 'Job site: Smith', $html );
			$this->assertSame( 1, $ours );
			return;
		}
		$this->assertNull( $filter );
		$this->assertSame( '', $html );
		$this->assertSame( 0, $ours );
	}
}

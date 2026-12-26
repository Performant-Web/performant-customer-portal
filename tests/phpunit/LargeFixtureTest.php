<?php
/**
 * The nightly budgets at the caps (SPEC §10, §12; Must never 7), on the large product fixture.
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests;

use Performant\CustomerPortal\Account\SiteForms;
use Performant\CustomerPortal\Account\SiteOrdersPage;
use Performant\CustomerPortal\Account\SitesPage;
use Performant\CustomerPortal\Admin\OrdersFilter;
use Performant\CustomerPortal\Admin\Screen;
use Performant\CustomerPortal\Jobs\RepairJob;
use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\SiteRepository;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fixtures/portal/LargePortalFixture.php';

/**
 * Excluded from bin/check --gate; the nightly (bin/check --full) runs it.
 *
 * @group large
 */
class LargeFixtureTest extends WP_UnitTestCase {

	/**
	 * Ids from the fixture.
	 *
	 * @var array<string,mixed>
	 */
	private static $ids = array();

	public static function set_up_before_class() {
		parent::set_up_before_class();
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::sites_table() . '`, `' . Lifecycle::links_table() . '`' ); // phpcs:ignore WordPress.DB
		Lifecycle::install();
		self::$ids = LargePortalFixture::create();
	}

	public static function tear_down_after_class() {
		LargePortalFixture::destroy();
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::sites_table() . '`, `' . Lifecycle::links_table() . '`' ); // phpcs:ignore WordPress.DB
		delete_option( Lifecycle::OPT_VERSION );
		delete_option( Lifecycle::OPT_STATE );
		parent::tear_down_after_class();
	}

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		wp_set_current_user( self::$ids['big'] );
	}

	/**
	 * Run a callback and return its output, the queries on our tables, and the order loads.
	 *
	 * @param callable $callback What to run.
	 * @return array{html:string, queries:int, loads:int}
	 */
	private function measure( callable $callback ): array {
		$queries = 0;
		$loads   = 0;
		// Ours are the queries on our two tables; WordPress's own option and post lookups on a cold cache are not.
		$count = function ( $sql ) use ( &$queries ) {
			if ( false !== strpos( $sql, Lifecycle::sites_table() ) || false !== strpos( $sql, Lifecycle::links_table() ) ) {
				++$queries;
			}
			return $sql;
		};
		$load  = function ( $order_class ) use ( &$loads ) {
			++$loads;
			return $order_class;
		};
		add_filter( 'query', $count );
		add_filter( 'woocommerce_order_class', $load );
		$start = microtime( true );
		ob_start();
		$callback();
		$html = (string) ob_get_clean();
		fwrite( STDERR, sprintf( "\n[large] %s: %.0f ms, %d queries of ours, %d order loads\n", $this->getName(), ( microtime( true ) - $start ) * 1000, $queries, $loads ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		remove_filter( 'query', $count );
		remove_filter( 'woocommerce_order_class', $load );
		return array(
			'html'    => $html,
			'queries' => $queries,
			'loads'   => $loads,
		);
	}

	public function test_the_fixture_is_the_size_the_spec_says() {
		global $wpdb;
		$this->assertSame( 200, SiteRepository::counts_for_customer( self::$ids['big'] )['total'] );
		$this->assertSame( 1200, SiteRepository::store_count() );
		$this->assertSame( 2000, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM `' . Lifecycle::links_table() . '` WHERE site_id = %d', self::$ids['big_site'] ) ) ); // phpcs:ignore WordPress.DB
	}

	public function test_the_job_sites_list_at_200_job_sites() {
		$m = $this->measure( fn() => SitesPage::render_list( array( 'view' => 'active' ) ) );
		$this->assertSame( 20, substr_count( $m['html'], 'Big site ' ) );
		$this->assertLessThanOrEqual( 3, $m['queries'] );
	}

	public function test_a_job_site_page_with_2000_orders() {
		$site = SiteRepository::find_for_customer( self::$ids['big_site'], self::$ids['big'] );
		$m    = $this->measure(
			fn() => SiteOrdersPage::render(
				array(
					'site'        => $site,
					'orders_page' => 1,
				)
			)
		);
		$this->assertSame( 20, substr_count( $m['html'], 'woocommerce-orders-table__row' ) );
		$this->assertLessThanOrEqual( 3, $m['queries'] );
		$this->assertLessThanOrEqual( 20, $m['loads'] );
	}

	public function test_a_201st_job_site_is_refused() {
		$result = SiteForms::handle(
			self::$ids['big'],
			array(
				'perfportal_action'  => 'save',
				'perfportal_site_id' => '0',
				'perfportal_name'    => 'One too many',
				'shipping_country'   => 'CA',
				'shipping_address_1' => '1 Oak St',
				'shipping_city'      => 'Toronto',
				'shipping_state'     => 'ON',
				'shipping_postcode'  => 'M4C 1A1',
			)
		);
		$this->assertSame( 'error', $result['type'] );
		$this->assertStringContainsString( "You've reached 200 job sites.", $result['notice'] );
		$this->assertSame( 200, SiteRepository::counts_for_customer( self::$ids['big'] )['total'] );
	}

	public function test_one_repair_batch_handles_at_most_200_links() {
		$batch = RepairJob::batch(
			array(
				'cursor'  => 0,
				'checked' => 0,
				'fixed'   => 0,
				'deleted' => 0,
			)
		);
		$this->assertSame( 200, $batch['processed'] );
		$this->assertFalse( $batch['finished'] );
	}

	public function test_our_screen_at_the_large_fixture() {
		// The test install has no WooCommerce roles, so an administrator lacks the screen's capability; grant it, as ScreenTest does.
		$manager = self::factory()->user->create( array( 'role' => 'shop_manager' ) );
		get_userdata( $manager )->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $manager );
		$m = $this->measure( array( Screen::class, 'render' ) );
		$this->assertStringContainsString( 'Customer Portal', $m['html'] );
		$this->assertLessThanOrEqual( 6, $m['queries'] );
	}

	public function test_the_orders_list_filtered_by_a_big_job_site() {
		$sam = self::factory()->user->create_and_get( array( 'role' => 'shop_manager' ) );
		$sam->add_cap( 'edit_shop_orders' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
		wp_set_current_user( $sam->ID );
		$GLOBALS['current_screen'] = \WP_Screen::get( 'edit-shop_order' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- is_admin() without firing current_screen.
		$_GET                      = array( OrdersFilter::PARAM => 'Big site' ); // phpcs:ignore WordPress.Security.NonceVerification
		OrdersFilter::reset();
		OrdersFilter::register();
		$this->assertSame( 'many', OrdersFilter::current()['state'] ?? '' );
		$_GET = array( OrdersFilter::PARAM => '#' . self::$ids['big_site'] ); // phpcs:ignore WordPress.Security.NonceVerification
		OrdersFilter::reset();
		// Ours are the job site lookups; the join rides on WooCommerce's own list query (and its count).
		$lookups = 0;
		$count   = function ( $sql ) use ( &$lookups ) {
			$lookups += false !== strpos( $sql, Lifecycle::sites_table() ) ? 1 : 0;
			return $sql;
		};
		add_filter( 'query', $count );
		$m = $this->measure(
			function () {
				OrdersFilter::render_box();
				$query = array(
					'limit'    => 20,
					'paginate' => true,
					'type'     => 'shop_order',
					'return'   => 'ids',
				);
				$args  = apply_filters( 'woocommerce_shop_order_list_table_prepare_items_query_args', $query ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WooCommerce's hook, as the list fires it.
				echo count( wc_get_orders( $args )->orders ) . ' listed';
			}
		);
		remove_filter( 'query', $count );
		remove_all_filters( 'woocommerce_shop_order_list_table_prepare_items_query_args' );
		remove_all_filters( 'woocommerce_orders_table_query_clauses' );
		$_GET                      = array();
		$GLOBALS['current_screen'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		OrdersFilter::reset();
		$this->assertStringContainsString( '20 listed', $m['html'] );
		$this->assertSame( 1, $lookups );
	}

	/**
	 * Runs last: the file's tests run in order.
	 */
	public function test_zz_destroy_leaves_no_row_of_ours() {
		global $wpdb;
		LargePortalFixture::destroy();
		$this->assertSame( 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . Lifecycle::sites_table() . '`' ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . Lifecycle::links_table() . '`' ) ); // phpcs:ignore WordPress.DB
		$this->assertFalse( get_option( LargePortalFixture::OPTION ) );
		$this->assertFalse( get_user_by( 'login', 'largecustomer' ) );
	}
}

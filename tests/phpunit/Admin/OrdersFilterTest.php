<?php
/**
 * Admin\OrdersFilter: the Job site filter on the Orders list, on both order storages (SPEC §8 F10).
 *
 * @package Performant\CustomerPortal
 */

// phpcs:disable WordPress.NamingConventions, WordPress.Security.NonceVerification, WordPress.WP.GlobalVariablesOverride, WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- WooCommerce's hook names; the tests set the request and the screen globals.

namespace Performant\CustomerPortal\Tests\Admin;

use Performant\CustomerPortal\Admin\OrderScreen;
use Performant\CustomerPortal\Admin\OrdersFilter;
use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\OrderLinks;
use WP_UnitTestCase;

/**
 * Each case runs with HPOS on and off. The list's query is run as WooCommerce's list runs it: through the
 * list's query-args filter (HPOS) or the request filter (posts), so the marker and the join are ours, as on the screen.
 */
class OrdersFilterTest extends WP_UnitTestCase {

	/**
	 * Users by name.
	 *
	 * @var array<string,int>
	 */
	private array $u = array();

	public function storages(): array {
		return array(
			'hpos'  => array( true ),
			'posts' => array( false ),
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
		$sam = self::factory()->user->create_and_get( array( 'role' => 'shop_manager' ) );
		$sam->add_cap( 'edit_shop_orders' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
		$this->u = array(
			'sam'   => $sam->ID,
			'alice' => self::factory()->user->create( array( 'role' => 'subscriber' ) ),
			'bob'   => self::factory()->user->create( array( 'role' => 'subscriber' ) ),
		);
		wp_set_current_user( $sam->ID );
		$GLOBALS['current_screen'] = \WP_Screen::get( 'edit-shop_order' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- is_admin() without firing current_screen.
		OrdersFilter::reset();
		OrdersFilter::register();
	}

	public function tear_down() {
		remove_all_filters( 'woocommerce_shop_order_list_table_prepare_items_query_args' );
		remove_all_filters( 'woocommerce_orders_table_query_clauses' );
		remove_all_actions( 'woocommerce_order_list_table_restrict_manage_orders' );
		remove_filter( 'request', array( OrdersFilter::class, 'mark_posts_request' ), 20 );
		remove_filter( 'posts_clauses', array( OrdersFilter::class, 'posts_clauses' ) );
		remove_action( 'restrict_manage_posts', array( OrdersFilter::class, 'render_posts_box' ) );
		remove_all_filters( 'perfportal_site_label' );
		global $wpdb, $pagenow;
		// DROP TABLE commits: roll this test's orders and users back first, so the tests after it start as before.
		$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::sites_table() . '`, `' . Lifecycle::links_table() . '`' ); // phpcs:ignore WordPress.DB
		delete_option( Lifecycle::OPT_VERSION );
		delete_option( Lifecycle::OPT_STATE );
		$_GET                      = array();
		$pagenow                   = 'index.php';
		$GLOBALS['current_screen'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		OrdersFilter::reset();
		parent::tear_down();
	}

	private function storage( bool $hpos ): void {
		add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', fn() => $hpos ? 'yes' : 'no' );
		add_filter( 'pre_option_woocommerce_custom_orders_table_data_sync_enabled', fn() => 'no' );
	}

	private function site( int $customer, string $name, string $reference = '' ): int {
		global $wpdb;
		$wpdb->insert( Lifecycle::sites_table(), array( 'customer_id' => $customer, 'name' => $name, 'reference' => $reference, 'status' => 'active' ) ); // phpcs:ignore WordPress.DB
		return (int) $wpdb->insert_id;
	}

	private function order( int $customer, int $site = 0, string $status = 'processing' ): int {
		$order = new \WC_Order();
		$order->set_customer_id( $customer );
		$order->set_status( $status );
		$order->save();
		if ( $site ) {
			OrderLinks::link( $order, $site, $customer );
		}
		return $order->get_id();
	}

	/**
	 * The ids the list shows for this request, as WooCommerce's list query fetches them.
	 *
	 * @param bool   $hpos   Whether HPOS is on.
	 * @param string $filter The perfportal_site value, '' for none.
	 * @param bool   $trash  The Trash view instead of All.
	 * @param int    $page   The page.
	 * @return int[]
	 */
	private function listed( bool $hpos, string $filter, bool $trash = false, int $page = 1 ): array {
		global $pagenow;
		$_GET = '' === $filter ? array() : array( OrdersFilter::PARAM => $filter );
		OrdersFilter::reset();
		$statuses = $trash ? array( 'trash' ) : array_keys( wc_get_order_statuses() );
		if ( $hpos ) {
			$args = apply_filters( 'woocommerce_shop_order_list_table_prepare_items_query_args', array( 'limit' => 20, 'page' => $page, 'paginate' => true, 'type' => 'shop_order', 'status' => $statuses, 'return' => 'ids' ) );
			$ids  = wc_get_orders( $args )->orders;
		} else {
			$pagenow = 'edit.php';
			$vars    = apply_filters( 'request', array( 'post_type' => 'shop_order', 'post_status' => $statuses, 'posts_per_page' => 20, 'paged' => $page, 'fields' => 'ids' ) );
			$ids     = ( new \WP_Query( $vars ) )->posts;
		}
		$ids = array_map( 'intval', $ids );
		sort( $ids );
		return $ids;
	}

	private function box( bool $hpos, string $filter ): string {
		$_GET = '' === $filter ? array() : array( OrdersFilter::PARAM => $filter );
		OrdersFilter::reset();
		ob_start();
		if ( $hpos ) {
			do_action( 'woocommerce_order_list_table_restrict_manage_orders', 'shop_order', 'top' );
		} else {
			do_action( 'restrict_manage_posts', 'shop_order', 'top' );
		}
		return (string) ob_get_clean();
	}

	/**
	 * Alice's "Smith residence" (two orders), bob's "Smithfield yard" (one), and an order with no job site.
	 *
	 * @return array<string,mixed>
	 */
	private function smiths(): array {
		$res  = $this->site( $this->u['alice'], 'Smith residence' );
		$yard = $this->site( $this->u['bob'], 'Smithfield yard' );
		return array(
			'res'   => $res,
			'yard'  => $yard,
			'alice' => array( $this->order( $this->u['alice'], $res ), $this->order( $this->u['alice'], $res ) ),
			'bob'   => array( $this->order( $this->u['bob'], $yard ) ),
			'none'  => $this->order( $this->u['alice'] ),
		);
	}

	/**
	 * One case per storage.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_prefix_matches_across_customers_and_narrows( bool $hpos ) {
		$this->storage( $hpos );
		$s   = $this->smiths();
		$all = array_merge( $s['alice'], $s['bob'] );
		sort( $all );
		$this->assertSame( $all, $this->listed( $hpos, 'Smith' ) );
		$this->assertSame( $s['alice'], $this->listed( $hpos, 'Smith res' ) );
		$this->assertContains( $s['none'], $this->listed( $hpos, '' ), 'Without the filter, the list is as before.' );
	}

	/**
	 * One case per storage.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_an_id_selects_one_site_20_per_page_and_the_box_keeps_the_parameter( bool $hpos ) {
		$this->storage( $hpos );
		$site = $this->site( $this->u['alice'], 'Big job' );
		$ids  = array();
		for ( $i = 0; $i < 25; $i++ ) {
			$ids[] = $this->order( $this->u['alice'], $site );
		}
		$this->order( $this->u['alice'] );
		$one = $this->listed( $hpos, '#' . $site, false, 1 );
		$two = $this->listed( $hpos, '#' . $site, false, 2 );
		$this->assertCount( 20, $one );
		$this->assertCount( 5, $two );
		$got = array_merge( $one, $two );
		sort( $got );
		$this->assertSame( $ids, $got );
		// The box is inside the list's GET form, so paging and Filter send the value back.
		$this->assertStringContainsString( 'name="perfportal_site" value="#' . $site . '"', $this->box( $hpos, '#' . $site ) );
	}

	/**
	 * One case per storage.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_a_trashed_order_shows_under_trash_only( bool $hpos ) {
		$this->storage( $hpos );
		$site  = $this->site( $this->u['alice'], 'Smith residence' );
		$live  = $this->order( $this->u['alice'], $site );
		$trash = $this->order( $this->u['alice'], $site );
		wc_get_order( $trash )->delete( false );
		$this->assertSame( array( $live ), $this->listed( $hpos, 'Smith' ) );
		$this->assertSame( array( $trash ), $this->listed( $hpos, 'Smith', true ) );
	}

	/**
	 * One case per storage.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_a_link_failing_the_three_way_check_shows_nothing( bool $hpos ) {
		$this->storage( $hpos );
		$site  = $this->site( $this->u['alice'], 'Smith residence' );
		$order = $this->order( $this->u['alice'], $site );
		// The order now belongs to bob; the link still names alice.
		$o = wc_get_order( $order );
		$o->set_customer_id( $this->u['bob'] );
		$o->save();
		global $wpdb;
		$wpdb->update( Lifecycle::links_table(), array( 'customer_id' => $this->u['alice'] ), array( 'order_id' => $order ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( array(), $this->listed( $hpos, 'Smith' ) );
	}

	/**
	 * One case per storage.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_no_match_and_too_many_give_an_empty_list_and_their_text( bool $hpos ) {
		$this->storage( $hpos );
		$this->smiths();
		$this->assertSame( array(), $this->listed( $hpos, 'Nowhere' ) );
		$this->assertStringContainsString( 'No job site matches “Nowhere”.', $this->box( $hpos, 'Nowhere' ) );
		for ( $i = 0; $i < 21; $i++ ) {
			$site = $this->site( $this->u['bob'], 'Lot ' . $i );
			$this->order( $this->u['bob'], $site );
		}
		$this->assertSame( array(), $this->listed( $hpos, 'Lot' ) );
		$this->assertStringContainsString( 'More than 20 job sites match “Lot”. Type more of the name.', $this->box( $hpos, 'Lot' ) );
		$this->assertStringNotContainsString( 'More than 20', $this->box( $hpos, 'Lot 1' ) );
	}

	/**
	 * One case per storage.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_chip_shows_text_or_the_labelled_name_and_clears( bool $hpos ) {
		$this->storage( $hpos );
		$s = $this->smiths();
		$this->assertStringContainsString( 'Job site: Smith res', $this->box( $hpos, 'Smith res' ) );
		add_filter( 'perfportal_site_label', fn( $label, $site, $context ) => 'orders' === $context ? "[{$label}]" : $label, 10, 3 );
		$html = $this->box( $hpos, '#' . $s['res'] );
		$this->assertStringContainsString( 'Job site: [Smith residence]', $html );
		$this->assertMatchesRegularExpression( '/<a href="[^"]*"[^>]*>✕<\/a>/', $html );
		$this->assertDoesNotMatchRegularExpression( '/<a href="[^"]*perfportal_site[^"]*"[^>]*>✕/', $html );
		$this->assertStringNotContainsString( 'Job site:', $this->box( $hpos, '' ) );
	}

	/**
	 * One case per storage.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_one_query_of_ours_with_the_filter_none_without( bool $hpos ) {
		$this->storage( $hpos );
		$this->smiths();
		$ours  = 0;
		$count = function ( $sql ) use ( &$ours ) {
			if ( false !== strpos( $sql, Lifecycle::sites_table() ) || ( false !== strpos( $sql, Lifecycle::links_table() ) && false === strpos( $sql, 'perfportal_l' ) ) ) {
				++$ours;
			}
			return $sql;
		};
		add_filter( 'query', $count );
		$this->box( $hpos, '' );
		$this->listed( $hpos, '' );
		$this->assertSame( 0, $ours );
		$_GET = array( OrdersFilter::PARAM => 'Smith' );
		OrdersFilter::reset();
		ob_start();
		do_action( $hpos ? 'woocommerce_order_list_table_restrict_manage_orders' : 'restrict_manage_posts', 'shop_order', 'top' );
		ob_end_clean();
		global $pagenow;
		if ( $hpos ) {
			wc_get_orders( apply_filters( 'woocommerce_shop_order_list_table_prepare_items_query_args', array( 'limit' => 20, 'paginate' => true, 'type' => 'shop_order' ) ) );
		} else {
			$pagenow = 'edit.php';
			new \WP_Query( apply_filters( 'request', array( 'post_type' => 'shop_order', 'post_status' => 'any' ) ) );
		}
		remove_filter( 'query', $count );
		$this->assertSame( 1, $ours );
	}

	/**
	 * One case per storage.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_customers_and_visitors_run_nothing_of_ours( bool $hpos ) {
		$this->storage( $hpos );
		$this->smiths();
		foreach ( array( $this->u['alice'], $this->u['bob'], 0 ) as $who ) {
			wp_set_current_user( $who );
			$this->assertSame( '', $this->box( $hpos, 'Smith' ) );
			$this->assertNull( OrdersFilter::current() );
			$this->assertSame( $this->listed( $hpos, '' ), $this->listed( $hpos, 'Smith' ) );
		}
		wp_set_current_user( $this->u['sam'] );
	}

	/**
	 * One case per storage.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_tables_missing_no_box_and_the_parameter_is_ignored( bool $hpos ) {
		$this->storage( $hpos );
		$this->smiths();
		$version = get_option( Lifecycle::OPT_VERSION );
		update_option( Lifecycle::OPT_VERSION, 0 );
		$box    = $this->box( $hpos, 'Smith' );
		$plain  = $this->listed( $hpos, '' );
		$params = $this->listed( $hpos, 'Smith' );
		// tear_down's DROP TABLE commits; leave the version as it was for the tests after this one.
		update_option( Lifecycle::OPT_VERSION, $version );
		$this->assertSame( '', $box );
		$this->assertSame( $plain, $params );
	}

	/**
	 * One case per storage.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_meta_box_links_to_the_filtered_list_only_when_linked( bool $hpos ) {
		$this->storage( $hpos );
		$s = $this->smiths();
		ob_start();
		OrderScreen::render( wc_get_order( $s['alice'][0] ) );
		$linked = (string) ob_get_clean();
		$this->assertStringContainsString( 'Show this job site&#039;s orders', $linked );
		$this->assertStringContainsString( 'perfportal_site=%23' . $s['res'], $linked );
		$this->assertStringContainsString( $hpos ? 'admin.php?page=wc-orders' : 'edit.php?post_type=shop_order', $linked );
		ob_start();
		OrderScreen::render( wc_get_order( $s['none'] ) );
		$this->assertStringNotContainsString( 'perfportal_site=', (string) ob_get_clean() );
	}
}

<?php
/**
 * SPEC §10 budgets for My Account: the pages that are not ours, and the Orders tab with many orders.
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests\Account;

use Performant\CustomerPortal\Account\OrderDisplay;
use Performant\CustomerPortal\Checkout\BlockScripts;
use Performant\CustomerPortal\Checkout\ClassicField;
use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\Settings;

require_once __DIR__ . '/PortalPageTestCase.php';

/**
 * Counts queries of ours with SPEC §10's stack rule, and checks that no script or style of ours is queued.
 */
class MyAccountBudgetTest extends PortalPageTestCase {

	/**
	 * Queries of ours seen while measuring.
	 *
	 * @var int
	 */
	private $ours = 0;

	public function set_up() {
		parent::set_up();
		OrderDisplay::register();
		Settings::forget_cache();
	}

	public function tear_down() {
		global $wp;
		$wp->query_vars = array();
		remove_filter( 'query', array( $this, 'count_ours' ) );
		Settings::forget_cache();
		parent::tear_down();
	}

	/**
	 * The query filter: counts a query when it is ours by SPEC §10.
	 *
	 * @param string $sql The query.
	 * @return string
	 */
	public function count_ours( $sql ) {
		if ( self::is_ours( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) ) ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			++$this->ours;
		}
		return $sql;
	}

	/**
	 * A query is ours when a frame is in Performant\CustomerPortal (not this test suite), unless it is
	 * beneath wc_get_order(), which is WooCommerce loading an order.
	 *
	 * @param array<int,array<string,mixed>> $frames debug_backtrace() frames.
	 */
	public static function is_ours( array $frames ): bool {
		$ours = false;
		foreach ( $frames as $frame ) {
			if ( 'wc_get_order' === ( $frame['function'] ?? '' ) ) {
				return false;
			}
			$class = (string) ( $frame['class'] ?? '' );
			if ( 0 === strpos( $class, 'Performant\\CustomerPortal\\' ) && 0 !== strpos( $class, 'Performant\\CustomerPortal\\Tests\\' ) ) {
				$ours = true;
			}
		}
		return $ours;
	}

	/**
	 * Run a draw and return how many queries of ours it made.
	 *
	 * @param callable $draw What to measure.
	 * @param string   $html Receives what the draw printed, if it prints.
	 */
	private function ours_during( callable $draw, &$html = '' ): int {
		$this->ours = 0;
		add_filter( 'query', array( $this, 'count_ours' ) );
		try {
			$html = $this->capture( $draw );
		} finally {
			remove_filter( 'query', array( $this, 'count_ours' ) );
		}
		return $this->ours;
	}

	/**
	 * Handles of scripts and styles of ours queued for this request.
	 *
	 * @return string[]
	 */
	private function ours_assets(): array {
		do_action( 'wp_enqueue_scripts' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own hook.
		$found = array();
		foreach ( array( wp_scripts()->queue, wp_styles()->queue ) as $queue ) {
			foreach ( $queue as $handle ) {
				if ( 0 === strpos( $handle, 'perfportal' ) || in_array( $handle, array( ClassicField::HANDLE, BlockScripts::HANDLE ), true ) ) {
					$found[] = $handle;
				}
			}
		}
		return $found;
	}

	/**
	 * Rows of WooCommerce's Orders table: each row has the row class plus a status class.
	 *
	 * @param string $html The Orders table.
	 */
	private function order_rows( string $html ): int {
		return preg_match_all( '/class="woocommerce-orders-table__row[ "]/', $html );
	}

	private function order() {
		$order = new \WC_Order();
		$order->set_customer_id( $this->alice );
		$order->set_status( 'processing' );
		$order->save();
		return $order;
	}

	/**
	 * WooCommerce hides the Orders table until the customer's email is verified; mark alice's verified
	 * for this site, as WooCommerce stores it.
	 */
	private function verify_alice_email() {
		global $wpdb;
		$key = '_wc_email_verified_' . rtrim( $wpdb->get_blog_prefix( get_current_blog_id() ), '_' );
		update_user_meta( $this->alice, $key, strtolower( get_userdata( $this->alice )->user_email ) );
	}

	public function test_is_ours_follows_the_stack_rule() {
		$ours = array(
			'class'    => 'Performant\\CustomerPortal\\Account\\OrderDisplay',
			'function' => 'cell',
		);
		$test = array(
			'class'    => __CLASS__,
			'function' => 'test_x',
		);
		$wc   = array(
			'class'    => 'WC_Order',
			'function' => 'wc_get_order',
		);
		$this->assertTrue( self::is_ours( array( $ours ) ) );
		$this->assertFalse( self::is_ours( array( $test, array( 'class' => 'WP_Hook' ) ) ) );
		$this->assertFalse( self::is_ours( array( $ours, $wc ) ) );
	}

	public function test_a_closure_in_the_test_counts_nothing() {
		$option = 'perfportal_budget_probe_' . uniqid();
		$this->assertSame( 0, $this->ours_during( fn() => get_option( $option ) ) );
	}

	public function test_settings_read_counts_one() {
		update_option( Lifecycle::OPT_SETTINGS, array( 'label' => 'Sites' ), false );
		get_option( 'siteurl' ); // Warms the autoloaded options, so only the settings read is measured.
		wp_cache_delete( Lifecycle::OPT_SETTINGS, 'options' );
		$this->assertSame( 1, $this->ours_during( fn() => Settings::get() ) );
	}

	public function test_dashboard_and_address_and_account_pages_make_no_queries_of_ours() {
		global $wp;
		$this->smith();
		foreach ( array( array(), array( 'edit-address' => 'billing' ), array( 'edit-account' => '' ) ) as $vars ) {
			$wp->query_vars = $vars;
			$page           = $vars ? key( $vars ) : 'dashboard';
			$n              = $this->ours_during( fn() => woocommerce_account_content() );
			$this->assertSame( 0, $n, 'queries of ours on ' . $page );
			$this->assertSame( array(), $this->ours_assets(), 'assets of ours on ' . $page );
		}
	}

	public function test_orders_tab_with_ten_linked_orders_makes_ten_queries() {
		$site = $this->smith();
		for ( $i = 0; $i < 10; $i++ ) {
			$this->link( $this->order()->get_id(), $site, 'processing', '2026-01-01 00:00:00' );
		}
		$this->verify_alice_email();
		$n = $this->ours_during( fn() => woocommerce_account_orders( 1 ), $html );
		$this->assertSame( 10, $n );
		$this->assertSame( 10, $this->order_rows( $html ) );
		$this->assertSame( 10, substr_count( $html, 'woocommerce-orders-table__cell-perfportal-job-site' ) );
		$this->assertSame( 10, substr_count( $html, 'Smith residence' ) );
		$this->assertSame( array(), $this->ours_assets() );
	}

	public function test_orders_tab_with_ten_unlinked_orders_makes_at_most_ten_queries() {
		for ( $i = 0; $i < 10; $i++ ) {
			$this->order();
		}
		$this->verify_alice_email();
		$n = $this->ours_during( fn() => woocommerce_account_orders( 1 ), $html );
		$this->assertLessThanOrEqual( 10, $n );
		$this->assertSame( 10, $this->order_rows( $html ) );
		$this->assertSame( 10, substr_count( $html, '—' ) );
	}
}

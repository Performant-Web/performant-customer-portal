<?php
/**
 * ClassicField: the Job site select and its script on the classic checkout (SPEC F3).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests\Checkout;

use Performant\CustomerPortal\Checkout\ClassicField;
use Performant\CustomerPortal\Checkout\SiteChoice;
use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\Settings;
use Performant\CustomerPortal\SiteRepository;
use WP_UnitTestCase;

/**
 * Prints the select and runs the enqueue callback as different users.
 */
class ClassicFieldTest extends WP_UnitTestCase {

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
		$this->alice = self::factory()->user->create();
		SiteChoice::forget();
		Settings::forget_cache();
		add_filter( 'woocommerce_is_checkout', '__return_true' );
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::sites_table() . '`, `' . Lifecycle::links_table() . '`' ); // phpcs:ignore WordPress.DB
		delete_option( Lifecycle::OPT_VERSION );
		delete_option( Lifecycle::OPT_STATE );
		delete_option( Lifecycle::OPT_SETTINGS );
		wp_dequeue_script( ClassicField::HANDLE );
		wp_deregister_script( ClassicField::HANDLE );
		SiteChoice::forget();
		Settings::forget_cache();
		parent::tear_down();
	}

	private function seed(): void {
		SiteRepository::insert(
			$this->alice,
			array(
				'name'      => 'Smith residence',
				'reference' => 'J-104',
				'address_1' => '12 Oak St',
				'city'      => 'Toronto',
				'state'     => 'ON',
				'postcode'  => 'M4C 1A1',
				'country'   => 'CA',
			)
		);
		$old = SiteRepository::insert( $this->alice, array( 'name' => 'Old job' ) );
		SiteRepository::set_status( $old, $this->alice, 'archived' );
	}

	private function html(): string {
		ob_start();
		ClassicField::render();
		return (string) ob_get_clean();
	}

	public function test_select_offers_no_job_site_and_active_sites_only(): void {
		$this->seed();
		wp_set_current_user( $this->alice );
		$html = $this->html();
		$this->assertStringContainsString( 'name="perfportal_site_id"', $html );
		$this->assertStringContainsString( '>No job site</option>', $html );
		$this->assertStringContainsString( 'Smith residence — J-104, Toronto', $html );
		$this->assertStringNotContainsString( 'Old job', $html );
		$this->assertSame( 2, substr_count( $html, '<option' ) );
		$this->assertStringContainsString( 'Orders for the same job site are grouped in My account', $html );
		$this->assertMatchesRegularExpression( '/<option value="0"[^>]*selected/', $html );
	}

	public function test_label_without_reference_and_the_filter(): void {
		SiteRepository::insert(
			$this->alice,
			array(
				'name'    => 'Lake house',
				'city'    => 'Kingston',
				'country' => 'CA',
			)
		);
		wp_set_current_user( $this->alice );
		$this->assertStringContainsString( 'Lake house — Kingston</option>', $this->html() );
		add_filter(
			'perfportal_site_label',
			static function ( $label, $site, $context ) {
				return 'checkout' === $context ? 'X ' . $site['name'] : $label;
			},
			10,
			3
		);
		$this->assertStringContainsString( 'X Lake house</option>', $this->html() );
	}

	public function test_nothing_for_a_guest_nobody_with_sites_the_setting_off_or_the_filter(): void {
		$this->seed();
		$empty = self::factory()->user->create();

		wp_set_current_user( 0 );
		$this->assertSame( '', $this->html() );
		ClassicField::enqueue();
		$this->assertFalse( wp_script_is( ClassicField::HANDLE, 'enqueued' ) );

		wp_set_current_user( $empty );
		SiteChoice::forget();
		$this->assertSame( '', $this->html() );
		ClassicField::enqueue();
		$this->assertFalse( wp_script_is( ClassicField::HANDLE, 'enqueued' ) );

		wp_set_current_user( $this->alice );
		SiteChoice::forget();
		add_filter( 'perfportal_enabled_for_user', '__return_false' );
		$this->assertSame( '', $this->html() );
		ClassicField::enqueue();
		$this->assertFalse( wp_script_is( ClassicField::HANDLE, 'enqueued' ) );
		remove_filter( 'perfportal_enabled_for_user', '__return_false' );

		SiteChoice::forget();
		update_option( Lifecycle::OPT_SETTINGS, array( 'checkout' => false ) );
		Settings::forget_cache();
		$this->assertSame( '', $this->html() );
		ClassicField::enqueue();
		$this->assertFalse( wp_script_is( ClassicField::HANDLE, 'enqueued' ) );
	}

	public function test_inline_data_holds_the_address_only(): void {
		update_option( Lifecycle::OPT_SETTINGS, array( 'checkout' => true ) );
		Settings::forget_cache();
		$this->seed();
		$page = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_content' => '[woocommerce_checkout]',
			)
		);
		$this->go_to( get_permalink( $page ) );
		wp_set_current_user( $this->alice );
		SiteChoice::forget();
		ClassicField::enqueue();
		$this->assertTrue( wp_script_is( ClassicField::HANDLE, 'enqueued' ) );
		$before = (array) wp_scripts()->get_data( ClassicField::HANDLE, 'before' );
		$inline = implode( "\n", array_map( 'strval', $before ) );
		$this->assertStringContainsString( '12 Oak St', $inline );
		$this->assertStringContainsString( 'M4C 1A1', $inline );
		$this->assertStringNotContainsString( 'Smith', $inline );
		$this->assertStringNotContainsString( 'J-104', $inline );
		$this->assertStringNotContainsString( 'customer_id', $inline );
	}

	private function page_with( string $content ): int {
		return self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_content' => $content,
			)
		);
	}

	public function test_nothing_on_a_block_checkout_page_and_the_shortcode_control_enqueues(): void {
		update_option( Lifecycle::OPT_SETTINGS, array( 'checkout' => true ) );
		Settings::forget_cache();
		$this->seed();
		wp_set_current_user( $this->alice );
		SiteChoice::forget();

		$block = $this->page_with( '<!-- wp:woocommerce/checkout /-->' );
		update_option( 'woocommerce_checkout_page_id', $block );
		$this->go_to( get_permalink( $block ) );
		ClassicField::enqueue();
		$this->assertFalse( wp_script_is( ClassicField::HANDLE, 'enqueued' ) );

		$shortcode = $this->page_with( '[woocommerce_checkout]' );
		$this->go_to( get_permalink( $shortcode ) );
		ClassicField::enqueue();
		$this->assertTrue( wp_script_is( ClassicField::HANDLE, 'enqueued' ) );
	}

	public function test_nothing_on_the_order_pay_or_order_received_endpoints(): void {
		update_option( Lifecycle::OPT_SETTINGS, array( 'checkout' => true ) );
		Settings::forget_cache();
		$this->seed();
		wp_set_current_user( $this->alice );
		SiteChoice::forget();
		$this->go_to( get_permalink( $this->page_with( '[woocommerce_checkout]' ) ) );

		global $wp;
		foreach ( array( 'order-pay', 'order-received' ) as $endpoint ) {
			$wp->query_vars[ $endpoint ] = '1';
			ClassicField::enqueue();
			$this->assertFalse( wp_script_is( ClassicField::HANDLE, 'enqueued' ), $endpoint );
			unset( $wp->query_vars[ $endpoint ] );
		}

		ClassicField::enqueue();
		$this->assertTrue( wp_script_is( ClassicField::HANDLE, 'enqueued' ) );
	}

	public function test_script_is_two_kilobytes_or_less_gzipped(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions -- A local file in a test.
		$js = file_get_contents( dirname( __DIR__, 3 ) . '/assets/js/checkout-classic.js' );
		$this->assertLessThanOrEqual( 2048, strlen( (string) gzencode( (string) $js, 9 ) ) );
	}
}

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

	/**
	 * Instance id of the flat rate a test added to the "rest of the world" zone, 0 for none.
	 *
	 * @var int
	 */
	private int $rate_id = 0;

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
		if ( $this->rate_id > 0 ) {
			( new \WC_Shipping_Zone( 0 ) )->delete_shipping_method( $this->rate_id );
			$this->rate_id = 0;
			wc_get_shipping_method_count( true );
		}
		wp_dequeue_script( ClassicField::HANDLE );
		wp_deregister_script( ClassicField::HANDLE );
		SiteChoice::forget();
		Settings::forget_cache();
		parent::tear_down();
	}

	/**
	 * A cart that needs a delivery address, as the classic checkout has.
	 */
	private function shippable_cart(): void {
		if ( null === WC()->cart ) {
			wc_load_cart();
		}
		WC()->cart->empty_cart();
		$product = new \WC_Product_Simple();
		$product->set_regular_price( '10' );
		$product->save();
		WC()->cart->add_to_cart( $product->get_id() );
		update_option( 'woocommerce_ship_to_destination', 'shipping' );
		// A cart needs a delivery address only when a shipping method exists.
		$zone          = new \WC_Shipping_Zone( 0 );
		$this->rate_id = $zone->add_shipping_method( 'flat_rate' );
		WC()->cart->calculate_totals();
		wc_get_shipping_method_count( true );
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

	public function test_a_customer_with_no_job_site_gets_the_control_and_no_select(): void {
		update_option( Lifecycle::OPT_SETTINGS, array( 'checkout' => true ) );
		Settings::forget_cache();
		$this->shippable_cart();
		wp_set_current_user( $this->alice );
		$html = $this->html();
		$this->assertStringNotContainsString( 'perfportal_site_id', $html );
		$this->assertStringContainsString( 'name="perfportal_save_site"', $html );
		$this->assertStringContainsString( 'Save this delivery address as a job site', $html );
		$this->assertStringContainsString( 'name="perfportal_new_site_name"', $html );
		$this->assertStringContainsString( 'maxlength="100"', $html );
		$this->assertStringContainsString( 'Your reference (job or PO number)', $html );
		$this->assertStringContainsString( 'maxlength="50"', $html );
		$this->assertDoesNotMatchRegularExpression( '/name="perfportal_save_site"[^>]*checked/', $html );

		$this->go_to( get_permalink( $this->page_with( '[woocommerce_checkout]' ) ) );
		ClassicField::enqueue();
		$this->assertTrue( wp_script_is( ClassicField::HANDLE, 'enqueued' ) );
	}

	/**
	 * Without JavaScript the fields stay visible, and the Job site name must not carry the HTML required attribute:
	 * WooCommerce marks it with aria-required and a class, so an unticked box still places the order (SPEC F8).
	 *
	 * Source: WooCommerce 11.4.1, includes/wc-template-functions.php:3449-3457, woocommerce_form_field(): a required
	 * field gets $args['custom_attributes']['aria-required'] = 'true' (line 3453) and the class validate-required
	 * (line 3457); the input output at line 3578 prints ' aria-required="true"' and never the HTML required attribute.
	 */
	public function test_the_job_site_name_is_not_html_required_so_no_javascript_checkouts_place(): void {
		update_option( Lifecycle::OPT_SETTINGS, array( 'checkout' => true ) );
		Settings::forget_cache();
		$this->shippable_cart();
		wp_set_current_user( $this->alice );
		$html = $this->html();
		$this->assertSame( 1, preg_match( '/<input[^>]*name="perfportal_new_site_name"[^>]*>/', $html, $tag ), 'The name input is printed.' );
		$this->assertDoesNotMatchRegularExpression( '/\srequired[\s>=]/', $tag[0] );
		$this->assertStringContainsString( 'aria-required="true"', $tag[0] );
	}

	public function test_a_customer_with_job_sites_gets_the_select_and_the_control(): void {
		update_option( Lifecycle::OPT_SETTINGS, array( 'checkout' => true ) );
		Settings::forget_cache();
		$this->seed();
		$this->shippable_cart();
		wp_set_current_user( $this->alice );
		$html = $this->html();
		$this->assertStringContainsString( 'name="perfportal_site_id"', $html );
		$this->assertStringContainsString( 'name="perfportal_save_site"', $html );
	}

	public function test_no_control_for_a_guest_the_setting_off_the_filter_forced_billing_or_a_cart_without_shipping(): void {
		update_option( Lifecycle::OPT_SETTINGS, array( 'checkout' => true ) );
		Settings::forget_cache();
		$this->shippable_cart();

		wp_set_current_user( 0 );
		$this->assertSame( '', $this->html() );

		wp_set_current_user( $this->alice );
		add_filter( 'perfportal_enabled_for_user', '__return_false' );
		$this->assertSame( '', $this->html() );
		remove_filter( 'perfportal_enabled_for_user', '__return_false' );

		update_option( Lifecycle::OPT_SETTINGS, array( 'checkout' => false ) );
		Settings::forget_cache();
		$this->assertSame( '', $this->html() );
		update_option( Lifecycle::OPT_SETTINGS, array( 'checkout' => true ) );
		Settings::forget_cache();

		update_option( 'woocommerce_ship_to_destination', 'billing_only' );
		$this->assertSame( '', $this->html() );
		update_option( 'woocommerce_ship_to_destination', 'shipping' );

		WC()->cart->empty_cart();
		$this->assertSame( '', $this->html() );
	}

	public function test_checkout_page_costs_one_query_of_ours(): void {
		update_option( Lifecycle::OPT_SETTINGS, array( 'checkout' => true ) );
		$this->seed();
		$this->shippable_cart();
		wp_set_current_user( $this->alice );
		$this->go_to( get_permalink( $this->page_with( '[woocommerce_checkout]' ) ) );
		SiteChoice::forget();
		Settings::forget_cache();
		Settings::checkout(); // The settings read is WordPress's options, not ours to count.
		Lifecycle::ready();
		WC()->countries->get_shipping_countries();
		$seen = array();
		$spy  = static function ( $query ) use ( &$seen ) {
			if ( false !== strpos( $query, Lifecycle::sites_table() ) ) {
				$seen[] = $query;
			}
			return $query;
		};
		add_filter( 'query', $spy );
		$this->html();
		ClassicField::enqueue();
		remove_filter( 'query', $spy );
		$this->assertCount( 1, $seen, implode( "\n", $seen ) );
	}

	public function test_script_is_three_kilobytes_or_less_gzipped(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions -- A local file in a test.
		$js = file_get_contents( dirname( __DIR__, 3 ) . '/assets/js/checkout-classic.js' );
		$this->assertLessThanOrEqual( 3072, strlen( (string) gzencode( (string) $js, 9 ) ) );
	}
}

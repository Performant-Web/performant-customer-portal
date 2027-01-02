<?php
/**
 * The REST and Store APIs carry none of our data (SPEC §12 "Must never 1", §13).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests;

use Performant\CustomerPortal\Checkout\BlockIntegration;
use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\Tests\Account\PortalPageTestCase;

require_once __DIR__ . '/Account/PortalPageTestCase.php';
require_once dirname( __DIR__ ) . '/fixtures/portal/PortalFixture.php';

/**
 * Real requests through rest_do_request().
 */
class ApiTest extends PortalPageTestCase {

	/**
	 * Fixture ids.
	 *
	 * @var array
	 */
	private array $ids = array();

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WC_Order' ) ) {
			$this->markTestSkipped( 'WooCommerce is not loaded.' );
		}
		wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class )->create_database_tables();
		\WC_Install::create_roles();
		wp_roles()->for_site();
		$this->ids = PortalFixture::create();
		update_option( 'woocommerce_cheque_settings', array( 'enabled' => 'yes' ) );
		WC()->payment_gateways()->init();
		BlockIntegration::forget();
	}

	public function tear_down() {
		PortalFixture::destroy();
		delete_option( 'woocommerce_cheque_settings' );
		WC()->payment_gateways()->init();
		// A Store API checkout leaves a REST server and WooCommerce's once-per-process "this is the checkout" answer behind.
		global $wp_rest_server;
		$wp_rest_server = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

		$utils = 'Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils';
		if ( class_exists( $utils ) && property_exists( $utils, 'is_checkout_page' ) ) {
			perfportal_accessible( new \ReflectionProperty( $utils, 'is_checkout_page' ) )->setValue( null, null );
		}
		BlockIntegration::forget();
		if ( function_exists( 'WC' ) && WC()->cart ) {
			WC()->cart->empty_cart();
		}
		parent::tear_down();
	}

	private function assert_clean( string $body ): void {
		$this->assertStringNotContainsString( 'Smith residence', $body );
		$this->assertStringNotContainsString( 'J-104', $body );
		$this->assertStringNotContainsStringIgnoringCase( 'perfportal', $body );
		$this->assertStringNotContainsString( 'performant-portal', $body );
	}

	public function test_a_wc_v3_order_and_the_order_list_hold_nothing_of_ours(): void {
		$order = $this->ids['orders']['alice'][0];
		wp_set_current_user( $this->ids['users']['admin'] );

		$one = rest_do_request( new \WP_REST_Request( 'GET', '/wc/v3/orders/' . $order ) );
		$this->assertSame( 200, $one->get_status() );
		$this->assert_clean( (string) wp_json_encode( $one->get_data() ) );

		$request = new \WP_REST_Request( 'GET', '/wc/v3/orders' );
		$request->set_param( 'customer', $this->ids['users']['alice'] );
		$list = rest_do_request( $request );
		$this->assertSame( 200, $list->get_status() );
		$this->assertNotEmpty( $list->get_data() );
		$this->assert_clean( (string) wp_json_encode( $list->get_data() ) );
	}

	/**
	 * A checkout defines WOOCOMMERCE_CHECKOUT for the rest of the process, which would make every later test's page "the checkout", so it runs in its own process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_store_api_checkout_links_the_order_and_returns_nothing_of_ours(): void {
		$alice = $this->ids['users']['alice'];
		$site  = $this->ids['sites']['smith'];
		wp_set_current_user( $alice );
		wc_load_cart();
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $this->ids['products']['simple'] );

		$address = array(
			'first_name' => 'Alice',
			'last_name'  => 'Tester',
			'address_1'  => '12 Oak St',
			'city'       => 'Toronto',
			'state'      => 'ON',
			'postcode'   => 'M4C 1A1',
			'country'    => 'CA',
			'email'      => 'alice@example.test',
			'phone'      => '4165550100',
		);
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'billing_address'  => $address,
				'shipping_address' => $address,
				'payment_method'   => 'cheque',
				'extensions'       => array( BlockIntegration::NAMESPACE_ID => array( 'site_id' => $site ) ),
			)
		);
		$response = rest_do_request( $request );
		$data     = json_decode( (string) wp_json_encode( $response->get_data() ), true );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $data ) );

		global $wpdb;
		$linked = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM `' . Lifecycle::links_table() . '` WHERE order_id = %d AND site_id = %d', $data['order_id'], $site ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( 1, $linked, 'The order is linked.' );

		$this->assert_clean( (string) wp_json_encode( $data ) );
		$ours = $data['extensions'][ BlockIntegration::NAMESPACE_ID ] ?? array();
		$this->assertEmpty( (array) $ours, 'Nothing of ours inside the extensions.' );
	}
}

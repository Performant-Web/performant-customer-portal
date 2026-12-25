<?php
/**
 * The store setups of SPEC §11 for the two checkout tests: products, the 13% rate, shipping, addresses, placing orders.
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests\Checkout;

use Performant\CustomerPortal\Checkout\BlockIntegration;
use Performant\CustomerPortal\Checkout\SiteChoice;
use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\Settings;

/**
 * Shared by SiteChoiceTest (classic) and BlockIntegrationTest (Store API).
 */
trait CheckoutLab {

	/**
	 * Ids of what lab_up() made: tax, shipping instance, products.
	 *
	 * @var array<string,int>
	 */
	private array $lab = array();

	/**
	 * Options lab_up() changed, with their old values, for lab_down().
	 *
	 * @var array<string,mixed>
	 */
	private array $lab_options = array();

	private function lab_option( string $name, $value ): void {
		if ( ! array_key_exists( $name, $this->lab_options ) ) {
			$this->lab_options[ $name ] = get_option( $name, null );
		}
		update_option( $name, $value );
	}

	/**
	 * A 13% rate for Canada, a simple, a virtual and a variable product, flat rate shipping, the Cheque gateway.
	 */
	private function lab_up(): void {
		// A separate process starts from what earlier tests committed (their DROP TABLE commits): the setting must be the default.
		delete_option( Lifecycle::OPT_SETTINGS );
		Settings::forget_cache();
		$this->lab_option( 'woocommerce_default_country', 'CA:ON' );
		$this->lab_option( 'woocommerce_allowed_countries', 'all' );
		$this->lab_option( 'woocommerce_ship_to_countries', '' );
		$this->lab_option( 'woocommerce_ship_to_destination', 'shipping' );
		$this->lab_option( 'woocommerce_cheque_settings', array( 'enabled' => 'yes' ) );
		$this->lab['tax'] = \WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'CA',
				'tax_rate'          => '13.0000',
				'tax_rate_name'     => 'HST',
				'tax_rate_order'    => 1,
				'tax_rate_shipping' => 1,
			)
		);

		$simple = new \WC_Product_Simple();
		$simple->set_name( 'Lab widget' );
		$simple->set_regular_price( '19.99' );
		$simple->set_status( 'publish' );
		$simple->save();
		$virtual = new \WC_Product_Simple();
		$virtual->set_name( 'Lab service' );
		$virtual->set_virtual( true );
		$virtual->set_regular_price( '40' );
		$virtual->set_status( 'publish' );
		$virtual->save();
		$variable = new \WC_Product_Variable();
		$variable->set_name( 'Lab shirt' );
		$variable->set_status( 'publish' );
		$variable->save();
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $variable->get_id() );
		$variation->set_regular_price( '29.95' );
		$variation->set_status( 'publish' );
		$variation->save();
		\WC_Product_Variable::sync( $variable->get_id() );
		$this->lab += array(
			'simple'    => $simple->get_id(),
			'virtual'   => $virtual->get_id(),
			'variable'  => $variable->get_id(),
			'variation' => $variation->get_id(),
		);

		$this->purge_zone();
		$this->lab['flat_rate'] = (int) ( new \WC_Shipping_Zone( 0 ) )->add_shipping_method( 'flat_rate' );
		update_option(
			'woocommerce_flat_rate_' . $this->lab['flat_rate'] . '_settings',
			array(
				'title'      => 'Flat rate',
				'tax_status' => 'taxable',
				'cost'       => '7.50',
			)
		);
		\WC_Cache_Helper::get_transient_version( 'shipping', true );
		WC()->payment_gateways()->init();
	}

	private function lab_down(): void {
		if ( ! $this->lab ) {
			return;
		}
		\WC_Tax::_delete_tax_rate( (int) ( $this->lab['tax'] ?? 0 ) );
		foreach ( array( 'simple', 'virtual', 'variation', 'variable' ) as $key ) {
			$product = wc_get_product( (int) ( $this->lab[ $key ] ?? 0 ) );
			if ( $product ) {
				$product->delete( true );
			}
		}
		delete_option( 'woocommerce_flat_rate_' . ( $this->lab['flat_rate'] ?? 0 ) . '_settings' );
		$this->purge_zone();
		foreach ( $this->lab_options as $name => $old ) {
			null === $old ? delete_option( $name ) : update_option( $name, $old );
		}
		$this->lab_options = array();
		WC()->payment_gateways()->init();
		if ( WC()->cart ) {
			WC()->cart->empty_cart();
		}
	}

	/**
	 * Remove every method of the "rest of the world" zone: the shipping tables are not rolled back between tests, so earlier runs leave methods behind.
	 */
	private function purge_zone(): void {
		global $wpdb;
		$wpdb->delete( $wpdb->prefix . 'woocommerce_shipping_zone_methods', array( 'zone_id' => 0 ) ); // phpcs:ignore WordPress.DB
		\WC_Cache_Helper::get_transient_version( 'shipping', true );
	}

	/**
	 * Taxes off, prices excluding tax, prices including tax.
	 *
	 * @param string $mode off|excl|incl.
	 */
	private function tax_mode( string $mode ): void {
		$this->lab_option( 'woocommerce_calc_taxes', 'off' === $mode ? 'no' : 'yes' );
		$this->lab_option( 'woocommerce_prices_include_tax', 'incl' === $mode ? 'yes' : 'no' );
	}

	/**
	 * What the shopper types.
	 *
	 * @param string $type billing|shipping.
	 * @return array<string,string>
	 */
	private function address( string $type ): array {
		$shared = array(
			'first_name' => 'Alice',
			'last_name'  => 'Tester',
			'country'    => 'CA',
			'state'      => 'ON',
		);
		if ( 'billing' === $type ) {
			return $shared + array(
				'address_1' => '1 Elm St',
				'city'      => 'Ottawa',
				'postcode'  => 'K1A 0B1',
				'email'     => 'alice@example.test',
				'phone'     => '6135550100',
			);
		}
		return $shared + array(
			'address_1' => '9 Pine Rd',
			'city'      => 'Kingston',
			'postcode'  => 'K7L 1A1',
		);
	}

	/**
	 * Fill the cart: product ids, each added once.
	 *
	 * @param int[] $product_ids Product or variation ids.
	 */
	private function fill_cart( array $product_ids ): void {
		wc_load_cart();
		WC()->cart->empty_cart();
		foreach ( $product_ids as $id ) {
			$product = wc_get_product( $id );
			if ( $product instanceof \WC_Product_Variation ) {
				WC()->cart->add_to_cart( $product->get_parent_id(), 1, $id, array() );
			} else {
				WC()->cart->add_to_cart( $id );
			}
		}
		foreach ( array( 'billing', 'shipping' ) as $type ) {
			WC()->customer->{"set_{$type}_country"}( 'CA' );
			WC()->customer->{"set_{$type}_state"}( 'ON' );
		}
		WC()->cart->calculate_totals();
	}

	/**
	 * Place an order through WooCommerce's classic checkout steps, then our two callbacks.
	 *
	 * @param int   $site_id  The job site posted, 0 for none.
	 * @param int[] $products Cart contents.
	 * @param bool  $ship_elsewhere Whether "Ship to a different address" is ticked.
	 */
	private function place_classic( int $site_id, array $products, bool $ship_elsewhere = true ): \WC_Order {
		wp_set_current_user( $this->alice );
		$this->fill_cart( $products );
		$_POST = array( 'woocommerce-process-checkout-nonce' => 'x' );
		foreach ( $this->address( 'billing' ) as $key => $value ) {
			$_POST[ 'billing_' . $key ] = $value;
		}
		if ( $ship_elsewhere ) {
			$_POST['ship_to_different_address'] = '1';
			foreach ( $this->address( 'shipping' ) as $key => $value ) {
				$_POST[ 'shipping_' . $key ] = $value;
			}
		}
		$_POST['payment_method']     = 'cheque';
		$_POST['perfportal_site_id'] = (string) $site_id;

		$checkout = WC()->checkout();
		$data     = $checkout->get_posted_data();
		$errors   = new \WP_Error();
		SiteChoice::on_validation( $data, $errors );
		$this->assertFalse( $errors->has_errors(), (string) wp_json_encode( $errors->get_error_messages() ) );
		$order_id = $checkout->create_order( $data );
		$this->assertIsInt( $order_id );
		$order = wc_get_order( $order_id );
		SiteChoice::on_processed( $order_id, $data, $order );
		return wc_get_order( $order_id );
	}

	/**
	 * Place an order through the Store API checkout route, as the Checkout block does.
	 *
	 * @param int      $site_id  The job site sent, 0 for none.
	 * @param int[]    $products Cart contents.
	 * @param string[] $options  `other_billing` ("Use same address for billing" unticked), `pickup` (local pickup chosen).
	 */
	private function place_block( int $site_id, array $products, array $options = array() ): \WC_Order {
		$response = $this->block_response( $site_id, $products, $options );
		$data     = json_decode( (string) wp_json_encode( $response->get_data() ), true );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $data ) );
		return wc_get_order( (int) $data['order_id'] );
	}

	/**
	 * Send the Store API checkout request and return the response.
	 *
	 * @param int                 $site_id  The job site sent, 0 for none.
	 * @param int[]               $products Cart contents.
	 * @param string[]            $options  As place_block().
	 * @param array<string,mixed> $extra    More of our extension data, such as `new_site`.
	 */
	private function block_response( int $site_id, array $products, array $options = array(), array $extra = array() ): \WP_REST_Response {
		global $wp_rest_server;
		wp_set_current_user( $this->alice );
		$this->fill_cart( $products );
		if ( in_array( 'pickup', $options, true ) ) {
			WC()->session->set( 'chosen_shipping_methods', array( 'pickup_location:0' ) );
			WC()->cart->calculate_totals();
		}
		// A previous checkout of this process leaves a draft order and a REST server behind.
		WC()->session->set( 'store_api_draft_order', 0 );
		WC()->session->set( 'order_awaiting_payment', 0 );
		$wp_rest_server = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
		BlockIntegration::forget();

		$billing  = $this->address( 'billing' );
		$shipping = in_array( 'other_billing', $options, true ) ? $this->address( 'shipping' ) + array( 'phone' => $billing['phone'] ) : $billing;
		$request  = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'billing_address'  => $billing,
				'shipping_address' => $shipping,
				'payment_method'   => 'cheque',
				'extensions'       => array( BlockIntegration::NAMESPACE_ID => array( 'site_id' => $site_id ) + $extra ),
			)
		);
		return rest_do_request( $request );
	}

	/**
	 * WooCommerce's local pickup method, enabled with one location.
	 */
	private function enable_pickup(): void {
		$settings  = array(
			'enabled'    => 'yes',
			'title'      => 'Local pickup',
			'tax_status' => 'taxable',
			'cost'       => '',
		);
		$locations = array(
			array(
				'name'    => 'Depot',
				'address' => array(
					'address_1' => '1 Depot Rd',
					'city'      => 'Ottawa',
					'state'     => 'ON',
					'postcode'  => 'K1A 0B1',
					'country'   => 'CA',
				),
				'details' => '',
				'enabled' => true,
			),
		);
		$this->lab_option( 'woocommerce_pickup_location_settings', $settings );
		$this->lab_option( 'pickup_location_pickup_locations', $locations );
		\WC_Cache_Helper::get_transient_version( 'shipping', true );
	}

	/**
	 * The link rows of an order.
	 *
	 * @param int $order_id Order id.
	 * @return int[] Site ids.
	 */
	private function linked_sites( int $order_id ): array {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT site_id FROM `' . Lifecycle::links_table() . '` WHERE order_id = %d', $order_id ) ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Placed, linked once to the site, and the addresses as a checkout without a job site makes them.
	 *
	 * Ids, not orders: an order in a failure's trace can't be sent back from a separate process.
	 *
	 * @param int $linked_id   The order placed with the job site.
	 * @param int $baseline_id The same cart and addresses, with no job site.
	 * @param int $site_id     The job site.
	 */
	private function assert_linked_and_addresses_untouched( int $linked_id, int $baseline_id, int $site_id ): void {
		$linked   = wc_get_order( $linked_id );
		$baseline = wc_get_order( $baseline_id );
		$this->assertNotSame( $baseline->get_id(), $linked->get_id() );
		$this->assertSame( (string) $site_id, implode( ',', $this->linked_sites( $linked->get_id() ) ), 'Linked once to the job site.' );
		$this->assertSame( '', implode( ',', $this->linked_sites( $baseline->get_id() ) ), 'The order without a job site has no link.' );
		$this->assertSame( (string) wp_json_encode( $baseline->get_address( 'billing' ) ), (string) wp_json_encode( $linked->get_address( 'billing' ) ) );
		$this->assertSame( (string) wp_json_encode( $baseline->get_address( 'shipping' ) ), (string) wp_json_encode( $linked->get_address( 'shipping' ) ) );
		$posted = $this->address( 'billing' );
		$this->assertSame( $posted['address_1'], $linked->get_billing_address_1() );
		$this->assertSame( $posted['city'], $linked->get_billing_city() );
	}

	/**
	 * Everything money in an order.
	 *
	 * @param \WC_Order $order The order.
	 * @return array<string,mixed>
	 */
	private function money( \WC_Order $order ): array {
		$lines = array();
		foreach ( $order->get_items() as $item ) {
			$lines[ $item->get_name() ] = array( $item->get_total(), $item->get_total_tax(), $item->get_subtotal(), $item->get_subtotal_tax() );
		}
		ksort( $lines );
		return array(
			'total'    => $order->get_total(),
			'tax'      => $order->get_total_tax(),
			'shipping' => $order->get_shipping_total(),
			'ship_tax' => $order->get_shipping_tax(),
			'lines'    => $lines,
		);
	}
}

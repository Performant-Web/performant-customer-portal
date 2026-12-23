<?php
/**
 * The classic checkout's Job site select and its script (SPEC §9, F3).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Checkout;

/**
 * Prints the select on woocommerce_before_order_notes and hands the script the addresses; nothing for anyone else.
 */
final class ClassicField {

	const HANDLE = 'perfportal-checkout-classic';

	/**
	 * Address fields the script may set; no name, reference or customer id (SPEC F3).
	 */
	const ADDRESS = array( 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' );

	/**
	 * Hook the classic checkout.
	 */
	public static function register(): void {
		add_action( 'woocommerce_before_order_notes', array( self::class, 'render' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Print the select.
	 */
	public static function render(): void {
		$sites = SiteChoice::offered( get_current_user_id() );
		if ( ! $sites ) {
			return;
		}
		$options = array( 0 => __( 'No job site', 'performant-customer-portal-for-woocommerce' ) );
		foreach ( $sites as $site ) {
			$options[ (int) $site['id'] ] = self::label( $site );
		}
		// @phpstan-ignore function.notFound
		woocommerce_form_field(
			SiteChoice::FIELD,
			array(
				'type'        => 'select',
				'label'       => __( 'Job site', 'performant-customer-portal-for-woocommerce' ),
				'description' => __( 'Orders for the same job site are grouped in My account → Job sites.', 'performant-customer-portal-for-woocommerce' ),
				'class'       => array( 'form-row-wide' ),
				'options'     => $options,
			),
			0
		);
	}

	/**
	 * Load the script and the addresses, on the classic checkout form only.
	 */
	public static function enqueue(): void {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
			return;
		}
		// @phpstan-ignore-next-line
		if ( is_wc_endpoint_url( 'order-pay' ) || is_wc_endpoint_url( 'order-received' ) ) {
			return;
		}
		// The page being shown, which may hold the shortcode on a page other than WooCommerce's checkout page.
		if ( has_block( 'woocommerce/checkout', (int) get_queried_object_id() ) ) {
			return;
		}
		$sites = SiteChoice::offered( get_current_user_id() );
		if ( ! $sites ) {
			return;
		}
		$data = array();
		foreach ( $sites as $site ) {
			$data[ (int) $site['id'] ] = array_intersect_key( $site, array_flip( self::ADDRESS ) );
		}
		wp_enqueue_script( self::HANDLE, plugins_url( 'assets/js/checkout-classic.js', PERFPORTAL_FILE ), array( 'jquery', 'wc-checkout' ), PERFPORTAL_VERSION, true );
		wp_add_inline_script( self::HANDLE, 'var perfportalSites = ' . wp_json_encode( $data ) . ';', 'before' );
	}

	/**
	 * The option text: "<name> — <reference>, <city>", the reference left out when empty.
	 *
	 * @param array<string,mixed> $site The job site.
	 */
	private static function label( array $site ): string {
		$place = trim( ( '' !== $site['reference'] ? $site['reference'] . ', ' : '' ) . $site['city'], ', ' );
		$label = $site['name'] . ( '' !== $place ? ' — ' . $place : '' );
		/**
		 * Filters a job site's text in a choice list.
		 *
		 * @param string              $label   Default text.
		 * @param array<string,mixed> $site    The job site.
		 * @param string              $context Where it is shown: checkout.
		 */
		return (string) apply_filters( 'perfportal_site_label', $label, $site, 'checkout' );
	}
}

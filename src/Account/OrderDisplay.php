<?php
/**
 * The job site on the Orders tab and on an order's page in My Account (SPEC §8 F2).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Account;

use Performant\CustomerPortal\OrderLinks;
use Performant\CustomerPortal\Settings;

/**
 * Adds one column and one line to WooCommerce's own pages. Changes nothing of the order.
 */
final class OrderDisplay {

	const COLUMN = 'perfportal-job-site';

	/**
	 * Hook in on the front end.
	 */
	public static function register(): void {
		add_filter( 'woocommerce_account_orders_columns', array( self::class, 'add_column' ) );
		add_action( 'woocommerce_my_account_my_orders_column_' . self::COLUMN, array( self::class, 'cell' ) );
		add_action( 'woocommerce_order_details_after_order_table', array( self::class, 'line' ) );
	}

	/**
	 * Add the Job site column after Date, unless the plugin is off for this user.
	 *
	 * @param mixed $columns Column id => title.
	 * @return mixed
	 */
	public static function add_column( $columns ) {
		if ( ! is_array( $columns ) || ! Settings::enabled_for_user( get_current_user_id() ) ) {
			return $columns;
		}
		$out   = array();
		$added = false;
		foreach ( $columns as $id => $title ) {
			$out[ $id ] = $title;
			if ( 'order-date' === $id ) {
				$out[ self::COLUMN ] = __( 'Job site', 'performant-customer-portal-for-woocommerce' );
				$added               = true;
			}
		}
		if ( ! $added ) {
			$out[ self::COLUMN ] = __( 'Job site', 'performant-customer-portal-for-woocommerce' );
		}
		return $out;
	}

	/**
	 * Print one cell: the job site's name, or a dash.
	 *
	 * @param mixed $order The order.
	 */
	public static function cell( $order ): void {
		$site = self::site( $order );
		if ( ! $site ) {
			echo '—';
			return;
		}
		echo esc_html( (string) apply_filters( 'perfportal_site_label', (string) $site['name'], $site, 'orders' ) );
	}

	/**
	 * Print the line under the order details table, on WooCommerce's view-order page only.
	 *
	 * @param mixed $order The order.
	 */
	public static function line( $order ): void {
		if ( ! function_exists( 'is_wc_endpoint_url' ) || ! is_wc_endpoint_url( 'view-order' ) ) {
			return;
		}
		$site = self::site( $order );
		if ( ! $site ) {
			return;
		}
		$label = (string) $site['name'];
		if ( '' !== (string) $site['reference'] ) {
			$label .= ' (' . $site['reference'] . ')';
		}
		$label = (string) apply_filters( 'perfportal_site_label', $label, $site, 'view-order' );
		$link  = '<a href="' . esc_url( Endpoint::url( $site['id'] . '/' ) ) . '">' . esc_html( $label ) . '</a>';
		echo '<p class="perfportal-order-job-site">';
		/* translators: %s: the job site's name, linked to its page. */
		echo wp_kses( sprintf( __( 'Job site: %s', 'performant-customer-portal-for-woocommerce' ), $link ), array( 'a' => array( 'href' => true ) ) );
		echo '</p>';
	}

	/**
	 * The job site to show for an order: only for the logged-in customer who owns it. The ownership
	 * check comes before the query, so a page that is not the customer's makes none of ours.
	 *
	 * @param mixed $order The order.
	 * @return array<string,mixed>|null
	 */
	private static function site( $order ): ?array {
		$user = get_current_user_id();
		if ( $user < 1 || ! $order instanceof \WC_Order || (int) $order->get_customer_id() !== $user ) {
			return null;
		}
		if ( ! Settings::enabled_for_user( $user ) ) {
			return null;
		}
		return OrderLinks::site_for_order( $order );
	}
}

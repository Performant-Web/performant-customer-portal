<?php
/**
 * The job site line in WooCommerce's order emails (SPEC §8 F5).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Emails;

use Performant\CustomerPortal\OrderLinks;
use Performant\CustomerPortal\Settings;

/**
 * Prints one line through WooCommerce's own hook. Sends no email of ours.
 */
final class EmailLine {

	/**
	 * Hook in.
	 */
	public static function register(): void {
		add_action( 'woocommerce_email_order_meta', array( self::class, 'print_line' ), 20, 3 );
	}

	/**
	 * Print the line, in HTML or plain text, for the customer and the store alike.
	 *
	 * @param mixed $order       The order.
	 * @param mixed $sent_to_admin Unused: the line is the same for every recipient.
	 * @param mixed $plain_text  Whether the email is plain text.
	 */
	public static function print_line( $order, $sent_to_admin = false, $plain_text = false ): void {
		unset( $sent_to_admin );
		if ( ! Settings::emails() || ! $order instanceof \WC_Order ) {
			return;
		}
		$customer = (int) $order->get_customer_id();
		// Asked about the order's customer, never the recipient or the current user (F1).
		if ( $customer < 1 || ! Settings::enabled_for_user( $customer ) ) {
			return;
		}
		$site = OrderLinks::site_for_order( $order );
		if ( ! $site ) {
			return;
		}
		$label = (string) $site['name'];
		if ( '' !== (string) $site['reference'] ) {
			$label .= ' (' . $site['reference'] . ')';
		}
		$label = (string) apply_filters( 'perfportal_site_label', $label, $site, 'email' );
		/* translators: %s: the job site's name and reference. */
		$text = sprintf( __( 'Job site: %s', 'performant-customer-portal-for-woocommerce' ), $label );
		if ( $plain_text ) {
			// Plain text has no HTML to escape; tags are stripped so the email carries only text.
			echo "\n\n" . wp_strip_all_tags( $text ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			return;
		}
		echo '<p class="perfportal-email-job-site">' . esc_html( $text ) . '</p>';
	}
}

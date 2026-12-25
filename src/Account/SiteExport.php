<?php
/**
 * The job sites CSV download from My Account (SPEC §8 F9, export).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Account;

use Performant\CustomerPortal\Http\NoCache;
use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\Settings;
use Performant\CustomerPortal\SiteCsv;
use Performant\CustomerPortal\SiteRepository;

/**
 * Handles the export POST on template_redirect, before any output: the nonce, then the file for the session's
 * customer only. A request that is not an export is left alone.
 */
final class SiteExport {

	/**
	 * Hook the handler in: after NoCache (1) and Endpoint::resolve() (5), before SiteForms (10).
	 */
	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'maybe_handle' ), 9 );
	}

	/**
	 * Act only on a logged-in customer's export POST to our endpoint.
	 */
	public static function maybe_handle(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification -- The nonce is verified in handle(), once we know the request is ours.
		if ( 'POST' !== $method || ! isset( $_POST['perfportal_action'] ) || 'export' !== $_POST['perfportal_action'] ) {
			return;
		}
		$user_id = get_current_user_id();
		if ( $user_id < 1 || ! function_exists( 'is_wc_endpoint_url' ) || ! is_wc_endpoint_url( Endpoint::KEY ) || ! Settings::enabled_for_user( $user_id ) ) {
			return;
		}
		$result = self::handle( $user_id, wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( null !== $result['csv'] ) {
			self::send( $result['csv'] );
			exit;
		}
		wc_add_notice( $result['notice'], 'error' );
		wp_safe_redirect( Endpoint::url() );
		exit;
	}

	/**
	 * Check the nonce and build the file.
	 *
	 * @param int                 $customer_id Customer id, from the session.
	 * @param array<string,mixed> $post        Unslashed POST data.
	 * @return array{csv: ?string, notice: string} The file, or null and the notice to show instead.
	 */
	public static function handle( int $customer_id, array $post ): array {
		$nonce = isset( $post['perfportal_nonce'] ) && is_string( $post['perfportal_nonce'] ) ? $post['perfportal_nonce'] : '';
		if ( ! wp_verify_nonce( $nonce, SitesPage::NONCE ) ) {
			return array(
				'csv'    => null,
				'notice' => __( 'This page has expired. Please try again.', 'performant-customer-portal-for-woocommerce' ),
			);
		}
		if ( ! Lifecycle::ready() ) {
			return array(
				'csv'    => null,
				'notice' => __( "Job sites aren't available right now. Please try again later.", 'performant-customer-portal-for-woocommerce' ),
			);
		}
		return array(
			'csv'    => SiteCsv::write( SiteRepository::all_for_customer( $customer_id ) ),
			'notice' => '',
		);
	}

	/**
	 * Send the file with its headers.
	 *
	 * @param string $csv The file.
	 */
	public static function send( string $csv ): void {
		NoCache::send();
		if ( ! headers_sent() ) {
			status_header( 200 );
			foreach ( self::headers() as $header ) {
				header( $header );
			}
		}
		echo $csv; // phpcs:ignore WordPress.Security.EscapeOutput -- A CSV file, not HTML.
	}

	/**
	 * The download's own headers (the no-cache ones come from NoCache::send()).
	 *
	 * @return array<int,string>
	 */
	public static function headers(): array {
		return array(
			'Content-Type: text/csv; charset=utf-8',
			'Content-Disposition: attachment; filename="job-sites.csv"',
		);
	}
}

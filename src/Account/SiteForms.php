<?php
/**
 * The POST handler for job site actions: save, archive, restore, remove (SPEC §8 F1).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Account;

use Performant\CustomerPortal\Settings;
use Performant\CustomerPortal\SiteRepository;
use Performant\CustomerPortal\SiteValidator;

/**
 * Runs before any output (template_redirect), then post/redirect/get with a WooCommerce notice.
 * handle() decides and writes; the hook wrapper checks the nonce, redirects or re-shows the form.
 */
final class SiteForms {

	/**
	 * Hook the handler in.
	 */
	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'maybe_handle' ), 10 );
	}

	/**
	 * Act only on a logged-in customer's POST of one of our actions to our endpoint.
	 */
	public static function maybe_handle(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification -- The nonce is verified in process(), once we know the request is ours.
		if ( 'POST' !== $method || ! isset( $_POST['perfportal_action'] ) ) {
			return;
		}
		// Export and import have their own handlers; SiteForms must not answer them with "not found".
		// phpcs:ignore WordPress.Security.NonceVerification
		if ( in_array( $_POST['perfportal_action'], array( 'export', 'import' ), true ) ) {
			return;
		}
		$user_id = get_current_user_id();
		if ( $user_id < 1 || ! function_exists( 'is_wc_endpoint_url' ) || ! is_wc_endpoint_url( Endpoint::KEY ) || ! Settings::enabled_for_user( $user_id ) ) {
			return;
		}
		$post   = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification
		$result = self::process( $user_id, $post );
		if ( '' !== $result['redirect'] ) {
			self::finish( $result );
			return;
		}
		self::reshow( $user_id, $post, $result );
	}

	/**
	 * Check the nonce, then do the action.
	 *
	 * @param int                 $customer_id Customer id.
	 * @param array<string,mixed> $post        Unslashed POST data.
	 * @return array<string,mixed> A handle() result.
	 */
	public static function process( int $customer_id, array $post ): array {
		$nonce = isset( $post['perfportal_nonce'] ) && is_string( $post['perfportal_nonce'] ) ? $post['perfportal_nonce'] : '';
		if ( ! wp_verify_nonce( $nonce, SitesPage::NONCE ) ) {
			return self::result( __( 'This page has expired. Please try again.', 'performant-customer-portal-for-woocommerce' ), 'error', Endpoint::url() );
		}
		return self::handle( $customer_id, $post );
	}

	/**
	 * Do the action for this customer.
	 *
	 * @param int                 $customer_id Customer id.
	 * @param array<string,mixed> $post        Unslashed POST data.
	 * @return array<string,mixed> notice, type, redirect ('' re-shows the form), and errors, values, form_error then.
	 */
	public static function handle( int $customer_id, array $post ): array {
		$action = isset( $post['perfportal_action'] ) && is_string( $post['perfportal_action'] ) ? $post['perfportal_action'] : '';
		if ( ! in_array( $action, array( 'save', 'archive', 'restore', 'remove' ), true ) ) {
			return self::not_found();
		}
		$id = isset( $post['perfportal_site_id'] ) && is_scalar( $post['perfportal_site_id'] ) ? absint( $post['perfportal_site_id'] ) : 0;
		if ( 'save' === $action && 0 === $id ) {
			return self::save_new( $customer_id, $post );
		}
		$site = SiteRepository::find_for_customer( $id, $customer_id );
		if ( null === $site ) {
			return self::not_found();
		}
		if ( 'save' === $action ) {
			return self::save_existing( $customer_id, $site, $post );
		}
		if ( 'remove' === $action ) {
			return SiteRepository::remove( $id, $customer_id )
				? self::result( __( 'Job site removed.', 'performant-customer-portal-for-woocommerce' ), 'success', Endpoint::url() )
				: self::result( __( "This job site has orders in the store's records, so it can't be removed. Archive it instead.", 'performant-customer-portal-for-woocommerce' ), 'error', Endpoint::url( $id . '/' ) );
		}
		return self::change_status( $customer_id, $site, $action, $post );
	}

	/**
	 * Add a job site, unless a cap or a field error stops it.
	 *
	 * @param int                 $customer_id Customer id.
	 * @param array<string,mixed> $post        POST data.
	 * @return array<string,mixed>
	 */
	private static function save_new( int $customer_id, array $post ): array {
		$cap = SiteValidator::cap_reached( $customer_id );
		if ( 'customer' === $cap ) {
			/* translators: %d: the most job sites a customer may have. */
			$text = sprintf( __( "You've reached %d job sites. Only job sites with no orders in the store's records can be removed.", 'performant-customer-portal-for-woocommerce' ), SiteValidator::customer_cap() );
			return self::result( $text, 'error', Endpoint::url() );
		}
		$checked = SiteValidator::validate( $post, $customer_id );
		if ( 'store' === $cap ) {
			$result               = self::result( __( "Job sites can't be added right now. Please contact the store.", 'performant-customer-portal-for-woocommerce' ), 'error', '' );
			$result['values']     = $checked['fields'];
			$result['form_error'] = $result['notice'];
			return $result;
		}
		if ( $checked['errors'] ) {
			return self::field_errors( $checked );
		}
		$new_id = SiteRepository::insert( $customer_id, $checked['fields'] );
		return $new_id > 0 ? self::saved( $new_id ) : self::database_error( Endpoint::url() );
	}

	/**
	 * Change an active job site's fields.
	 *
	 * @param int                 $customer_id Customer id.
	 * @param array<string,mixed> $site        The job site.
	 * @param array<string,mixed> $post        POST data.
	 * @return array<string,mixed>
	 */
	private static function save_existing( int $customer_id, array $site, array $post ): array {
		$id = (int) $site['id'];
		if ( 'active' !== $site['status'] ) {
			return self::result( __( 'Restore it to edit it.', 'performant-customer-portal-for-woocommerce' ), 'notice', Endpoint::url( $id . '/' ) );
		}
		$checked = SiteValidator::validate( $post, $customer_id, $id );
		if ( $checked['errors'] ) {
			return self::field_errors( $checked );
		}
		return SiteRepository::update( $id, $customer_id, $checked['fields'] ) ? self::saved( $id ) : self::database_error( Endpoint::url( $id . '/' ) );
	}

	/**
	 * Archive or restore. A state that already holds answers with its normal notice.
	 *
	 * @param int                 $customer_id Customer id.
	 * @param array<string,mixed> $site        The job site.
	 * @param string              $action      archive or restore.
	 * @param array<string,mixed> $post        POST data.
	 * @return array<string,mixed>
	 */
	private static function change_status( int $customer_id, array $site, string $action, array $post ): array {
		$id       = (int) $site['id'];
		$archive  = 'archive' === $action;
		$back     = isset( $post['perfportal_return'] ) && 'site' === $post['perfportal_return']
			? Endpoint::url( $id . '/' )
			: ( $archive ? Endpoint::url() : Endpoint::url( '', array( 'view' => 'archived' ) ) );
		$target   = $archive ? 'archived' : 'active';
		$restored = __( 'Job site restored.', 'performant-customer-portal-for-woocommerce' );
		$done     = $archive ? __( "Job site archived. It won't be offered at checkout.", 'performant-customer-portal-for-woocommerce' ) : $restored;
		if ( $target === $site['status'] ) {
			return self::result( $done, 'success', $back );
		}
		if ( ! $archive ) {
			$error = SiteValidator::restore_error( $site, $customer_id );
			if ( '' !== $error ) {
				return self::result( $error, 'error', $back );
			}
		}
		return SiteRepository::set_status( $id, $customer_id, $target ) ? self::result( $done, 'success', $back ) : self::database_error( $back );
	}

	/**
	 * Redirect with a notice, then stop.
	 *
	 * @param array<string,mixed> $result A handle() result with a redirect.
	 */
	private static function finish( array $result ): void {
		wc_add_notice( $result['notice'], $result['type'] );
		wp_safe_redirect( $result['redirect'] );
		exit;
	}

	/**
	 * Show the form again with HTTP 200, no redirect.
	 *
	 * @param int                 $customer_id Customer id.
	 * @param array<string,mixed> $post        POST data.
	 * @param array<string,mixed> $result      A handle() result without a redirect.
	 */
	private static function reshow( int $customer_id, array $post, array $result ): void {
		$id    = isset( $post['perfportal_site_id'] ) && is_scalar( $post['perfportal_site_id'] ) ? absint( $post['perfportal_site_id'] ) : 0;
		$site  = $id > 0 ? SiteRepository::find_for_customer( $id, $customer_id ) : null;
		$route = $site ? array(
			'view'   => 'edit',
			'site'   => $site,
			'status' => 200,
		) : array(
			'view'   => 'new',
			'status' => 200,
		);
		Endpoint::set_route( $route );
		SitesPage::set_pending_form( (array) ( $result['values'] ?? array() ), (array) ( $result['errors'] ?? array() ), (string) ( $result['form_error'] ?? '' ) );
	}

	/**
	 * Build a result.
	 *
	 * @param string $notice   Notice text.
	 * @param string $type     success, error or notice.
	 * @param string $redirect Where to go; '' re-shows the form.
	 * @return array<string,mixed>
	 */
	private static function result( string $notice, string $type, string $redirect ): array {
		return array(
			'notice'   => $notice,
			'type'     => $type,
			'redirect' => $redirect,
		);
	}

	/**
	 * The refusal for a missing job site, and for one that is not the customer's.
	 *
	 * @return array<string,mixed>
	 */
	private static function not_found(): array {
		return self::result( __( 'Job site not found.', 'performant-customer-portal-for-woocommerce' ), 'error', Endpoint::url() );
	}

	/**
	 * Saved: on to the job site's page.
	 *
	 * @param int $id Job site id.
	 * @return array<string,mixed>
	 */
	private static function saved( int $id ): array {
		return self::result( __( 'Job site saved.', 'performant-customer-portal-for-woocommerce' ), 'success', Endpoint::url( $id . '/' ) );
	}

	/**
	 * A write failed.
	 *
	 * @param string $redirect Where to go.
	 * @return array<string,mixed>
	 */
	private static function database_error( string $redirect ): array {
		return self::result( __( "Job sites aren't available right now. Please try again later.", 'performant-customer-portal-for-woocommerce' ), 'error', $redirect );
	}

	/**
	 * The form again, with what was entered and what is wrong.
	 *
	 * @param array{fields: array<string,string>, errors: array<string,string>} $checked Validator output.
	 * @return array<string,mixed>
	 */
	private static function field_errors( array $checked ): array {
		$result           = self::result( __( 'Please correct the errors below.', 'performant-customer-portal-for-woocommerce' ), 'error', '' );
		$result['errors'] = $checked['errors'];
		$result['values'] = $checked['fields'];
		return $result;
	}
}

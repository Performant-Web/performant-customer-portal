<?php
/**
 * The POST actions of the staff job-sites screen: save, archive, restore, remove (SPEC §8 F11).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Admin;

use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\Settings;
use Performant\CustomerPortal\SiteRepository;
use Performant\CustomerPortal\SiteValidator;

/**
 * Runs on the page's load-<hook>, before any output, then post/redirect/get with a fixed notice code.
 * It makes the same calls as Account\SiteForms, with the customer from the request, and writes job site rows only.
 */
final class CustomerSiteForms {

	/**
	 * A refused save to show again in this request: values, errors, form_error and the job site id.
	 *
	 * @var array<string,mixed>|null
	 */
	private static ?array $pending = null;

	/**
	 * Act only on a POST of one of our actions, once WordPress has checked the page capability.
	 */
	public static function maybe_handle(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification -- The nonce is verified in handle(), keyed to the customer and the action.
		if ( 'POST' !== $method || ! isset( $_POST['perfportal_action'] ) || ! current_user_can( CustomerSites::CAP ) ) {
			return;
		}
		$customer = absint( wp_unslash( $_GET['customer'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput -- absint().
		$result   = self::handle( $customer, wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput -- Checked in handle().
		if ( '' !== $result['redirect'] ) {
			wp_safe_redirect( $result['redirect'] );
			exit;
		}
		self::$pending = array(
			'site'       => isset( $_POST['perfportal_site_id'] ) ? absint( wp_unslash( $_POST['perfportal_site_id'] ) ) : 0, // phpcs:ignore WordPress.Security.NonceVerification
			'values'     => (array) ( $result['values'] ?? array() ),
			'errors'     => (array) ( $result['errors'] ?? array() ),
			'form_error' => (string) ( $result['form_error'] ?? '' ),
		);
	}

	/**
	 * The refused save to show again, if this request has one.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function pending(): ?array {
		return self::$pending;
	}

	/**
	 * Check the customer, the nonce, then do the action.
	 *
	 * @param int                 $customer Customer user id from the request.
	 * @param array<string,mixed> $post     Unslashed POST data.
	 * @return array<string,mixed> notice, type, redirect ('' re-shows the form), and errors, values, form_error then.
	 */
	public static function handle( int $customer, array $post ): array {
		$home = CustomerSites::url( $customer );
		if ( ! Lifecycle::ready() ) {
			return self::go( $customer, 'unavailable' );
		}
		if ( $customer < 1 || ! get_userdata( $customer ) || ! Settings::enabled_for_user( $customer ) ) {
			// The screen says why ("Customer not found." and so on); nothing changes.
			return self::result( __( 'Customer not found.', 'performant-customer-portal-for-woocommerce' ), 'error', $home );
		}
		$action = isset( $post['perfportal_action'] ) && is_string( $post['perfportal_action'] ) ? $post['perfportal_action'] : '';
		$nonce  = isset( $post['perfportal_nonce'] ) && is_string( $post['perfportal_nonce'] ) ? $post['perfportal_nonce'] : '';
		if ( ! in_array( $action, array( 'save', 'archive', 'restore', 'remove' ), true ) || ! wp_verify_nonce( $nonce, CustomerSites::nonce_action( $customer, $action ) ) ) {
			return self::go( $customer, 'expired' );
		}
		$id = isset( $post['perfportal_site_id'] ) && is_scalar( $post['perfportal_site_id'] ) ? absint( $post['perfportal_site_id'] ) : 0;
		if ( 'save' === $action && 0 === $id ) {
			return self::save_new( $customer, $post );
		}
		$site = SiteRepository::find_for_customer( $id, $customer );
		if ( null === $site ) {
			return self::go( $customer, 'not_found' );
		}
		if ( 'save' === $action ) {
			return self::save_existing( $customer, $site, $post );
		}
		if ( 'remove' === $action ) {
			return SiteRepository::remove( $id, $customer ) ? self::go( $customer, 'removed' ) : self::go( $customer, 'has_orders', $id );
		}
		return self::change_status( $customer, $site, 'archive' === $action );
	}

	/**
	 * The text and type of a notice code, or null for an unknown one (so no text is ever taken from the request).
	 *
	 * @param string $code     The perfportal_notice value.
	 * @param int    $customer Customer user id.
	 * @param int    $site_id  The job site the notice names, 0 for none.
	 * @return array{text:string,type:string}|null
	 */
	public static function notice( string $code, int $customer, int $site_id ): ?array {
		$ok = array(
			'saved'    => __( 'Job site saved.', 'performant-customer-portal-for-woocommerce' ),
			'archived' => __( "Job site archived. It won't be offered at checkout.", 'performant-customer-portal-for-woocommerce' ),
			'restored' => __( 'Job site restored.', 'performant-customer-portal-for-woocommerce' ),
			'removed'  => __( 'Job site removed.', 'performant-customer-portal-for-woocommerce' ),
		);
		if ( isset( $ok[ $code ] ) ) {
			return array(
				'text' => $ok[ $code ],
				'type' => 'success',
			);
		}
		$text = array(
			'not_found'     => __( 'Job site not found.', 'performant-customer-portal-for-woocommerce' ),
			'has_orders'    => __( "This job site has orders in the store's records, so it can't be removed. Archive it instead.", 'performant-customer-portal-for-woocommerce' ),
			'expired'       => __( 'This page has expired. Please try again.', 'performant-customer-portal-for-woocommerce' ),
			'unavailable'   => __( "Job sites aren't available right now. Please try again later.", 'performant-customer-portal-for-woocommerce' ),
			/* translators: %d: the most job sites a customer may have. */
			'cap'           => sprintf( __( "This customer has %d job sites. Only job sites with no orders in the store's records can be removed.", 'performant-customer-portal-for-woocommerce' ), SiteValidator::customer_cap() ),
			'store_cap'     => __( "Job sites can't be added right now. Please contact the store.", 'performant-customer-portal-for-woocommerce' ),
			'restore_first' => __( 'Restore it to edit it.', 'performant-customer-portal-for-woocommerce' ),
		);
		if ( 'restore_name' === $code ) {
			$site = SiteRepository::find_for_customer( $site_id, $customer );
			$text = $site ? SiteValidator::restore_error( $site, $customer ) : '';
			return '' === $text ? null : array(
				'text' => $text,
				'type' => 'error',
			);
		}
		return isset( $text[ $code ] ) ? array(
			'text' => $text[ $code ],
			'type' => 'error',
		) : null;
	}

	/**
	 * Add a job site, unless a cap or a field error stops it.
	 *
	 * @param int                 $customer Customer user id.
	 * @param array<string,mixed> $post     POST data.
	 * @return array<string,mixed>
	 */
	private static function save_new( int $customer, array $post ): array {
		$cap = SiteValidator::cap_reached( $customer );
		if ( 'customer' === $cap ) {
			return self::go( $customer, 'cap' );
		}
		if ( 'store' === $cap ) {
			return self::go( $customer, 'store_cap' );
		}
		$checked = SiteValidator::validate( $post, $customer );
		if ( $checked['errors'] ) {
			return self::field_errors( $checked );
		}
		$new_id = SiteRepository::insert( $customer, $checked['fields'] );
		return $new_id > 0 ? self::go( $customer, 'saved', $new_id ) : self::go( $customer, 'unavailable' );
	}

	/**
	 * Change an active job site's fields.
	 *
	 * @param int                 $customer Customer user id.
	 * @param array<string,mixed> $site     The job site.
	 * @param array<string,mixed> $post     POST data.
	 * @return array<string,mixed>
	 */
	private static function save_existing( int $customer, array $site, array $post ): array {
		$id = (int) $site['id'];
		if ( 'active' !== $site['status'] ) {
			return self::go( $customer, 'restore_first', $id );
		}
		$checked = SiteValidator::validate( $post, $customer, $id );
		if ( $checked['errors'] ) {
			return self::field_errors( $checked );
		}
		return SiteRepository::update( $id, $customer, $checked['fields'] ) ? self::go( $customer, 'saved', $id ) : self::go( $customer, 'unavailable' );
	}

	/**
	 * Archive or restore. A state that already holds answers with its normal notice.
	 *
	 * @param int                 $customer Customer user id.
	 * @param array<string,mixed> $site     The job site.
	 * @param bool                $archive  True to archive, false to restore.
	 * @return array<string,mixed>
	 */
	private static function change_status( int $customer, array $site, bool $archive ): array {
		$id     = (int) $site['id'];
		$target = $archive ? 'archived' : 'active';
		$code   = $archive ? 'archived' : 'restored';
		if ( $target !== $site['status'] ) {
			if ( ! $archive && '' !== SiteValidator::restore_error( $site, $customer ) ) {
				return self::go( $customer, 'restore_name', $id );
			}
			if ( ! SiteRepository::set_status( $id, $customer, $target ) ) {
				return self::go( $customer, 'unavailable' );
			}
		}
		return self::go( $customer, $code, $id );
	}

	/**
	 * A result that redirects to the screen with a notice code.
	 *
	 * @param int    $customer Customer user id.
	 * @param string $code     Notice code.
	 * @param int    $site_id  The job site the notice names, 0 for none.
	 * @return array<string,mixed>
	 */
	private static function go( int $customer, string $code, int $site_id = 0 ): array {
		$args = array( 'perfportal_notice' => $code );
		if ( $site_id > 0 ) {
			$args['site'] = (string) $site_id;
		}
		if ( 'restored' === $code || 'restore_name' === $code ) {
			$args['view'] = 'archived';
		}
		$notice = (array) self::notice( $code, $customer, $site_id );
		return self::result( (string) ( $notice['text'] ?? '' ), (string) ( $notice['type'] ?? 'error' ), CustomerSites::url( $customer, $args ) );
	}

	/**
	 * Build a result.
	 *
	 * @param string $notice   Notice text.
	 * @param string $type     success or error.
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

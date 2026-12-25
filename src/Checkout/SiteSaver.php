<?php
/**
 * Save the delivery address as a job site at the classic checkout: the check, the insert and the link (SPEC §8 F8).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Checkout;

use Performant\CustomerPortal\OrderLinks;
use Performant\CustomerPortal\Settings;
use Performant\CustomerPortal\SiteRepository;
use Performant\CustomerPortal\SiteValidator;

/**
 * Static methods; the block checkout will reuse the pieces (milestone 7).
 */
final class SiteSaver {

	const TICK      = 'perfportal_save_site';
	const NAME      = 'perfportal_new_site_name';
	const REFERENCE = 'perfportal_new_site_reference';

	/**
	 * The last check's decision, kept for the request; saving uses it and never re-reads the request.
	 *
	 * @var array{user_id:int, name:string, reference:string, reuse_id:int}|null
	 */
	private static ?array $decision = null;

	/**
	 * Hook the classic checkout, after SiteChoice (10) on both.
	 */
	public static function register(): void {
		add_action( 'woocommerce_after_checkout_validation', array( self::class, 'on_validation' ), 20, 2 );
		add_action( 'woocommerce_checkout_order_processed', array( self::class, 'on_processed' ), 20, 3 );
	}

	/**
	 * Forget what is kept in memory.
	 */
	public static function forget(): void {
		self::$decision = null;
	}

	/**
	 * Classic checkout validation. WooCommerce has verified its nonce before this hook.
	 *
	 * @param mixed     $data   Posted checkout data.
	 * @param \WP_Error $errors Checkout errors.
	 */
	public static function on_validation( $data, \WP_Error $errors ): void {
		self::$decision = null;
		$data           = is_array( $data ) ? $data : array();
		$user_id        = get_current_user_id();
		if ( ! self::wanted( $user_id ) ) {
			return;
		}
		// phpcs:disable WordPress.Security -- WooCommerce checked the nonce; the values are cleaned below.
		$name      = isset( $_POST[ self::NAME ] ) && is_scalar( $_POST[ self::NAME ] ) ? trim( (string) wc_clean( wp_unslash( $_POST[ self::NAME ] ) ) ) : '';
		$reference = isset( $_POST[ self::REFERENCE ] ) && is_scalar( $_POST[ self::REFERENCE ] ) ? trim( (string) wc_clean( wp_unslash( $_POST[ self::REFERENCE ] ) ) ) : '';
		// phpcs:enable
		$awaiting = WC()->session ? absint( WC()->session->get( 'order_awaiting_payment' ) ) : 0;
		$retry    = $awaiting > 0 ? wc_get_order( $awaiting ) : false;
		$ship     = array();
		foreach ( SiteValidator::ADDRESS_FIELDS as $column ) {
			$ship[ $column ] = isset( $data[ 'shipping_' . $column ] ) && is_scalar( $data[ 'shipping_' . $column ] ) ? (string) $data[ 'shipping_' . $column ] : '';
		}
		$error = self::evaluate( $user_id, $name, $reference, $ship, $retry instanceof \WC_Order ? $retry : null );
		if ( '' !== $error ) {
			$errors->add( 'perfportal_site_save', $error );
		}
	}

	/**
	 * The block checkout: check `new_site` against the draft order and keep the decision for save().
	 *
	 * @param \WC_Order           $order    The draft order, shipping fields as the request set them.
	 * @param array<string,mixed> $new_site The `new_site` object, with a string name.
	 * @param int                 $user_id  The customer logged in when the request started.
	 * @param int                 $chosen   The job site chosen with site_id, 0 for none.
	 * @return string The refusal text, empty when the job site is to be saved or the value is ignored.
	 */
	public static function check_block( \WC_Order $order, array $new_site, int $user_id, int $chosen ): string {
		self::$decision = null;
		if ( $chosen > 0 || ! self::allowed( $user_id ) ) {
			return '';
		}
		// @phpstan-ignore-next-line method.notFound
		if ( ! $order->needs_shipping_address() || self::pickup_chosen_on( $order ) ) {
			return '';
		}
		$name      = trim( (string) wc_clean( (string) $new_site['name'] ) );
		$reference = isset( $new_site['reference'] ) && is_string( $new_site['reference'] ) ? trim( (string) wc_clean( $new_site['reference'] ) ) : '';
		$ship      = (array) $order->get_address( 'shipping' ); // @phpstan-ignore method.notFound
		return self::evaluate( $user_id, $name, $reference, $ship, $order );
	}

	/**
	 * The check shared by both checkouts; keeps the decision when it passes.
	 *
	 * @param int                 $user_id   The customer.
	 * @param string              $name      Cleaned name.
	 * @param string              $reference Cleaned reference.
	 * @param array<string,mixed> $ship      The delivery address, by job site column.
	 * @param \WC_Order|null      $retry     The order a retry would be resubmitting, if any.
	 * @return string The refusal text, empty when it passes.
	 */
	private static function evaluate( int $user_id, string $name, string $reference, array $ship, ?\WC_Order $retry ): string {
		$post = array(
			'perfportal_name'      => $name,
			'perfportal_reference' => $reference,
		);
		foreach ( SiteValidator::ADDRESS_FIELDS as $column ) {
			$post[ 'shipping_' . $column ] = isset( $ship[ $column ] ) && is_scalar( $ship[ $column ] ) ? (string) $ship[ $column ] : '';
		}
		$result = SiteValidator::validate( wp_slash( $post ), $user_id );
		$reuse  = 0;
		// Only a name already in use can be a retry, so the link is read only then (SPEC §10).
		if ( $retry && isset( $result['errors']['name'] ) ) {
			$reuse  = self::retry_site_id( $retry, $user_id, $name );
			$result = $reuse > 0 ? SiteValidator::validate( wp_slash( $post ), $user_id, $reuse ) : $result;
		}
		if ( $result['errors'] ) {
			return self::refusal( (string) reset( $result['errors'] ) );
		}
		$cap = $reuse > 0 ? '' : self::cap_reached( $user_id );
		if ( 'customer' === $cap ) {
			/* translators: %d: the job sites one customer may have. */
			return sprintf( __( "You've reached %d job sites, so this one can't be saved. Untick “Save this delivery address as a job site”, or remove a job site you no longer use.", 'performant-customer-portal-for-woocommerce' ), SiteValidator::customer_cap() );
		}
		if ( 'store' === $cap ) {
			return self::refusal( __( "Job sites can't be added right now. Please contact the store.", 'performant-customer-portal-for-woocommerce' ) );
		}
		self::$decision = array(
			'user_id'   => $user_id,
			'name'      => $result['fields']['name'],
			'reference' => $result['fields']['reference'],
			'reuse_id'  => $reuse,
		);
		return '';
	}

	/**
	 * Classic checkout: the order exists.
	 *
	 * @param mixed $order_id Order id.
	 * @param mixed $posted   Posted data.
	 * @param mixed $order    The order.
	 */
	public static function on_processed( $order_id, $posted, $order ): void {
		unset( $order_id, $posted );
		if ( $order instanceof \WC_Order ) {
			self::save( $order );
		}
	}

	/**
	 * Make the job site from the order's own shipping fields and link the order to it.
	 *
	 * @param \WC_Order $order The order.
	 */
	public static function save( \WC_Order $order ): void {
		$decision       = self::$decision;
		self::$decision = null;
		// @phpstan-ignore-next-line method.notFound
		if ( null === $decision || ! $order->needs_shipping_address() || self::pickup_chosen_on( $order ) ) {
			return;
		}
		$customer = $decision['user_id'];
		if ( (int) $order->get_customer_id() !== $customer ) {
			self::note( $order, __( 'Job site not saved: the order belongs to another customer.', 'performant-customer-portal-for-woocommerce' ) );
			return;
		}
		$site_id = 0;
		if ( $decision['reuse_id'] > 0 ) {
			$site    = SiteRepository::find_for_customer( $decision['reuse_id'], $customer );
			$site_id = $site && 'active' === $site['status'] ? $decision['reuse_id'] : 0;
		}
		if ( 0 === $site_id ) {
			// The order's own shipping fields as saved, never a second read of the request.
			$ship   = (array) $order->get_address( 'shipping' ); // @phpstan-ignore method.notFound
			$fields = array(
				'name'      => $decision['name'],
				'reference' => $decision['reference'],
			);
			foreach ( SiteValidator::ADDRESS_FIELDS as $column ) {
				$fields[ $column ] = isset( $ship[ $column ] ) && is_scalar( $ship[ $column ] ) ? (string) $ship[ $column ] : '';
			}
			$site_id = SiteRepository::insert_under_cap( $customer, $fields, SiteValidator::customer_cap() );
		}
		if ( $site_id < 1 ) {
			self::note( $order, __( 'Job site not saved: the job site limit was reached.', 'performant-customer-portal-for-woocommerce' ) );
			return;
		}
		OrderLinks::link( $order, $site_id, $customer );
	}

	/**
	 * Whether the post asks to save a job site and the shopper and the cart allow it.
	 *
	 * @param int $user_id The current user.
	 */
	private static function wanted( int $user_id ): bool {
		// phpcs:disable WordPress.Security -- WooCommerce checked the nonce; the values are compared, not used.
		$ticked = isset( $_POST[ self::TICK ] ) && is_scalar( $_POST[ self::TICK ] ) && '1' === (string) wp_unslash( $_POST[ self::TICK ] );
		$chosen = isset( $_POST[ SiteChoice::FIELD ] ) && is_scalar( $_POST[ SiteChoice::FIELD ] ) ? absint( wp_unslash( $_POST[ SiteChoice::FIELD ] ) ) : 0;
		// phpcs:enable
		if ( ! $ticked || $chosen > 0 || ! self::allowed( $user_id ) ) {
			return false;
		}
		$cart = WC()->cart;
		return $cart && $cart->needs_shipping_address() && ! self::pickup( (array) wc_get_chosen_shipping_method_ids() );
	}

	/**
	 * Whether this shopper may save a job site: logged in, the checkout setting on, the feature on for them.
	 *
	 * @param int $user_id The customer.
	 */
	private static function allowed( int $user_id ): bool {
		return $user_id > 0 && Settings::checkout() && Settings::enabled_for_user( $user_id );
	}

	/**
	 * Whether any of these shipping method ids is a local pickup method.
	 *
	 * @param string[] $method_ids Method ids (instance suffix already removed).
	 */
	private static function pickup( array $method_ids ): bool {
		$pickup = (array) apply_filters( 'woocommerce_local_pickup_methods', array( 'legacy_local_pickup', 'local_pickup', 'pickup_location' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WooCommerce's own filter.
		return (bool) array_intersect( $method_ids, $pickup );
	}

	/**
	 * Whether the order's shipping line is a local pickup method.
	 *
	 * @param \WC_Order $order The order.
	 */
	private static function pickup_chosen_on( \WC_Order $order ): bool {
		$ids = array();
		foreach ( $order->get_shipping_methods() as $line ) { // @phpstan-ignore method.notFound
			$ids[] = $line->get_method_id();
		}
		return self::pickup( $ids );
	}

	/**
	 * Which cap stops this job site: '', 'customer' or 'store'; one read for both counts.
	 *
	 * @param int $user_id The customer.
	 */
	private static function cap_reached( int $user_id ): string {
		$counts = SiteRepository::cap_counts( $user_id );
		if ( $counts['customer'] >= SiteValidator::customer_cap() ) {
			return 'customer';
		}
		return $counts['store'] >= SiteValidator::store_cap() ? 'store' : '';
	}

	/**
	 * A retry reuses the job site the first try made: the order is this customer's and linked to an active job site
	 * of theirs with this name.
	 *
	 * @param \WC_Order $order   The order awaiting payment, or the draft order itself.
	 * @param int       $user_id The customer.
	 * @param string    $name    The ticked name.
	 * @return int The job site id, 0 when this is not a retry.
	 */
	private static function retry_site_id( \WC_Order $order, int $user_id, string $name ): int {
		if ( (int) $order->get_customer_id() !== $user_id || '' === $name ) {
			return 0;
		}
		$site = OrderLinks::site_for_order( $order );
		if ( $site && 'active' === $site['status'] && mb_strtolower( (string) $site['name'] ) === mb_strtolower( $name ) ) {
			return (int) $site['id'];
		}
		return 0;
	}

	/**
	 * The checkout error for a refused job site.
	 *
	 * @param string $text F1's text for the field.
	 */
	private static function refusal( string $text ): string {
		return __( "This delivery address can't be saved as a job site.", 'performant-customer-portal-for-woocommerce' ) . ' ' . $text;
	}

	/**
	 * A private note on the order.
	 *
	 * @param \WC_Order $order The order.
	 * @param string    $text  The note.
	 */
	private static function note( \WC_Order $order, string $text ): void {
		// @phpstan-ignore method.notFound
		$order->add_order_note( $text, 0, false );
	}
}

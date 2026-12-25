<?php
/**
 * The job site choice at the classic checkout: what is offered, the check and the link (SPEC §9, F3).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Checkout;

use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\OrderLinks;
use Performant\CustomerPortal\Settings;
use Performant\CustomerPortal\SiteRepository;

/**
 * Static methods; the block checkout reuses check() and write() (milestone 3).
 */
final class SiteChoice {

	const FIELD = 'perfportal_site_id';

	/**
	 * Job sites offered, by user id, kept for the request.
	 *
	 * @var array<int,array<int,array<string,mixed>>>
	 */
	private static array $offered = array();

	/**
	 * The last check's decision, kept for the request; write() uses it and never re-reads the request.
	 *
	 * @var array{state:string, site_id:int, user_id:int}|null
	 */
	private static ?array $decision = null;

	/**
	 * Hook the classic checkout.
	 */
	public static function register(): void {
		add_action( 'woocommerce_after_checkout_validation', array( self::class, 'on_validation' ), 10, 2 );
		add_action( 'woocommerce_checkout_order_processed', array( self::class, 'on_processed' ), 10, 3 );
	}

	/**
	 * Forget what is kept in memory.
	 */
	public static function forget(): void {
		self::$offered  = array();
		self::$decision = null;
	}

	/**
	 * The customer's active job sites in countries the store ships to, A–Z; none without a query when the checkout choice is off for them.
	 *
	 * @param int $user_id User id.
	 * @return array<int,array<string,mixed>>
	 */
	public static function offered( int $user_id ): array {
		if ( $user_id < 1 || ! self::active_for( $user_id ) || ! Lifecycle::ready() ) {
			return array();
		}
		if ( ! isset( self::$offered[ $user_id ] ) ) {
			// A site in a country the store no longer ships to stays listed (SPEC §12) but is not offered.
			$shipping                  = WC()->countries->get_shipping_countries();
			self::$offered[ $user_id ] = array_values( array_filter( SiteRepository::active_for_customer( $user_id ), fn( array $site ) => isset( $shipping[ $site['country'] ] ) ) );
		}
		return self::$offered[ $user_id ];
	}

	/**
	 * Check a posted value.
	 *
	 * @param mixed $raw     The posted value, unslashed.
	 * @param int   $user_id The current user.
	 * @return array{state:string, site_id:int} state is ignored, accepted or refused.
	 */
	public static function check( $raw, int $user_id ): array {
		$state   = 'ignored';
		$site_id = 0;
		if ( $user_id > 0 && self::active_for( $user_id ) ) {
			$state   = 'accepted';
			$site_id = is_scalar( $raw ) ? absint( $raw ) : 0;
			if ( $site_id > 0 ) {
				$site = SiteRepository::find_for_customer( $site_id, $user_id );
				if ( ! $site || 'active' !== $site['status'] ) {
					$state   = 'refused';
					$site_id = 0;
				}
			}
		}
		self::$decision = array(
			'state'   => $state,
			'site_id' => $site_id,
			'user_id' => $user_id,
		);
		return array(
			'state'   => $state,
			'site_id' => $site_id,
		);
	}

	/**
	 * Classic checkout validation. WooCommerce has verified its nonce before this hook.
	 *
	 * @param mixed     $data   Posted checkout data.
	 * @param \WP_Error $errors Checkout errors.
	 */
	public static function on_validation( $data, \WP_Error $errors ): void {
		unset( $data );
		$raw    = isset( $_POST[ self::FIELD ] ) ? wp_unslash( $_POST[ self::FIELD ] ) : ''; // phpcs:ignore WordPress.Security -- WooCommerce checked the nonce; the value goes through absint().
		$result = self::check( $raw, get_current_user_id() );
		if ( 'refused' === $result['state'] ) {
			$errors->add( 'perfportal_site', __( "That job site can't be used. Choose another, or No job site.", 'performant-customer-portal-for-woocommerce' ) );
		}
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
			self::write( $order );
		}
	}

	/**
	 * Write or remove the order's link, from the decision the check kept (F3 steps 1 to 4).
	 *
	 * @param \WC_Order $order  The order.
	 * @param bool      $reread Read the job site again (classic); false trusts the check just made (block).
	 */
	public static function write( \WC_Order $order, bool $reread = true ): void {
		$decision = self::$decision;
		if ( null === $decision || 'ignored' === $decision['state'] ) {
			return;
		}
		$customer = $decision['user_id'];
		$order_id = $order->get_id();
		if ( 'accepted' !== $decision['state'] || $decision['site_id'] < 1 || (int) $order->get_customer_id() !== $customer ) {
			OrderLinks::unlink( $order_id );
			return;
		}
		if ( ! $reread ) {
			OrderLinks::link( $order, $decision['site_id'], $customer );
			return;
		}
		$site = SiteRepository::find_for_customer( $decision['site_id'], $customer );
		if ( $site && 'active' === $site['status'] ) {
			OrderLinks::link( $order, $decision['site_id'], $customer );
			return;
		}
		OrderLinks::unlink( $order_id );
		// @phpstan-ignore method.notFound
		$order->add_order_note( __( 'Job site not recorded: it was archived or removed during checkout.', 'performant-customer-portal-for-woocommerce' ), 0, false );
	}

	/**
	 * Whether the choice (and saving a job site, F8) is on for this user: the setting on and the filter allowing.
	 *
	 * @param int $user_id User id.
	 */
	public static function active_for( int $user_id ): bool {
		return $user_id > 0 && Settings::checkout() && Settings::enabled_for_user( $user_id );
	}
}

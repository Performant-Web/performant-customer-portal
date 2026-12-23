<?php
/**
 * Keeps order links current through WooCommerce's order hooks (SPEC §9, F2).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal;

/**
 * Hook handlers; each does one UPDATE or DELETE by primary key, or nothing.
 */
final class OrderLinkUpkeep {

	/**
	 * Ids of orders saved in this request with a changed creation date.
	 *
	 * @var array<int,bool>
	 */
	private static array $redated = array();

	/**
	 * Ids of orders saved in this request with a changed customer.
	 *
	 * @var array<int,bool>
	 */
	private static array $rehomed = array();

	/**
	 * Hook the upkeep onto WooCommerce's order hooks (both storages: SPEC §15 question 1).
	 */
	public static function register(): void {
		add_action( 'woocommerce_order_status_changed', array( self::class, 'on_status_changed' ), 10, 4 );
		add_action( 'woocommerce_before_order_object_save', array( self::class, 'on_before_save' ) );
		add_action( 'woocommerce_update_order', array( self::class, 'on_update' ), 10, 2 );
		add_action( 'woocommerce_trash_order', array( self::class, 'on_trash' ) );
		add_action( 'woocommerce_untrash_order', array( self::class, 'on_untrash' ) );
		add_action( 'woocommerce_delete_order', array( self::class, 'on_delete' ) );
		// The posts orders list trashes and deletes the post itself, and WooCommerce's order hooks do not fire there.
		add_action( 'wp_trash_post', array( self::class, 'on_trash_post' ) );
		add_action( 'untrashed_post', array( self::class, 'on_untrash_post' ) );
		add_action( 'before_delete_post', array( self::class, 'on_delete_post' ) );
	}

	/**
	 * Status and creation date follow the order (one UPDATE by primary key, linked or not).
	 *
	 * @param int    $order_id Order id.
	 * @param string $from     Old status.
	 * @param string $to       New status.
	 * @param mixed  $order    The order.
	 */
	public static function on_status_changed( $order_id, $from, $to, $order ): void {
		unset( $from );
		if ( $order instanceof \WC_Order ) {
			OrderLinks::set_status( (int) $order_id, (string) $to, OrderLinks::created_gmt( $order ) );
		}
	}

	/**
	 * Remember an order whose creation date is about to be saved with a change.
	 *
	 * @param mixed $order The order.
	 */
	public static function on_before_save( $order ): void {
		if ( ! $order instanceof \WC_Order || ! $order->get_id() ) {
			return;
		}
		$changes = $order->get_changes();
		if ( array_key_exists( 'date_created', $changes ) ) {
			self::$redated[ $order->get_id() ] = true;
		}
		if ( array_key_exists( 'customer_id', $changes ) ) {
			self::$rehomed[ $order->get_id() ] = true;
		}
	}

	/**
	 * After a save that changed the creation date, copy it; after one that changed the customer, drop a stale link (a save without that change makes no query of ours).
	 *
	 * @param int       $order_id Order id.
	 * @param \WC_Order $order    The order.
	 */
	public static function on_update( $order_id, $order = null ): void {
		$order_id = (int) $order_id;
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		if ( ! empty( self::$redated[ $order_id ] ) ) {
			unset( self::$redated[ $order_id ] );
			OrderLinks::set_created( $order_id, $order );
		}
		if ( ! empty( self::$rehomed[ $order_id ] ) ) {
			unset( self::$rehomed[ $order_id ] );
			// A link naming another customer is no longer this order's (F4); the note is the evidence.
			if ( OrderLinks::unlink_if_not_customer( $order_id, (int) $order->get_customer_id() ) ) {
				// @phpstan-ignore method.notFound
				$order->add_order_note( __( 'Job site removed: the order now belongs to another customer.', 'performant-customer-portal-for-woocommerce' ), 0, false );
			}
		}
	}

	/**
	 * Trashed.
	 *
	 * @param int $order_id Order id.
	 */
	public static function on_trash( $order_id ): void {
		OrderLinks::set_status( (int) $order_id, 'trash' );
	}

	/**
	 * Untrashed: the order's own status, once WooCommerce has restored it.
	 *
	 * @param int $order_id Order id.
	 */
	public static function on_untrash( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( $order instanceof \WC_Order ) {
			OrderLinks::set_status( (int) $order_id, $order->get_status() );
		}
	}

	/**
	 * Deleted for good.
	 *
	 * @param int $order_id Order id.
	 */
	public static function on_delete( $order_id ): void {
		OrderLinks::unlink( (int) $order_id );
	}

	/**
	 * Posts storage: an order post trashed.
	 *
	 * @param int $post_id Post id.
	 */
	public static function on_trash_post( $post_id ): void {
		if ( 'shop_order' === get_post_type( $post_id ) ) {
			self::on_trash( $post_id );
		}
	}

	/**
	 * Posts storage: an order post untrashed.
	 *
	 * @param int $post_id Post id.
	 */
	public static function on_untrash_post( $post_id ): void {
		if ( 'shop_order' === get_post_type( $post_id ) ) {
			// The post's own status, read fresh: the order object may still be cached as trashed.
			$status = (string) get_post_status( $post_id );
			OrderLinks::set_status( (int) $post_id, preg_replace( '/^wc-/', '', $status ) ?? $status );
		}
	}

	/**
	 * Posts storage: an order post deleted for good.
	 *
	 * @param int $post_id Post id.
	 */
	public static function on_delete_post( $post_id ): void {
		if ( 'shop_order' === get_post_type( $post_id ) ) {
			OrderLinks::unlink( (int) $post_id );
		}
	}
}

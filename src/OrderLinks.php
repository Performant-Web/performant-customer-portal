<?php
/**
 * Order link rows: writes, reads and the three-way check (SPEC §9, F2).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal;

/**
 * The order links table.
 */
final class OrderLinks {

	const UNLISTED = array( 'trash', 'checkout-draft' );
	const OPEN     = array( 'pending', 'on-hold', 'processing' );
	const PER_PAGE = 20;

	/**
	 * Write the link of an order, replacing any earlier one.
	 *
	 * @param \WC_Order $order       The order.
	 * @param int       $site_id     Job site id (checked by the caller).
	 * @param int       $customer_id Customer id (checked by the caller).
	 * @return bool False only on a database error.
	 */
	public static function link( \WC_Order $order, int $site_id, int $customer_id ): bool {
		if ( ! Lifecycle::ready() ) {
			return false;
		}
		global $wpdb;
		$links            = Lifecycle::links_table();
		$wpdb->last_error = '';
		$wpdb->query( $wpdb->prepare( "INSERT INTO `{$links}` (order_id, site_id, customer_id, status, created_gmt) VALUES (%d, %d, %d, %s, %s) ON DUPLICATE KEY UPDATE site_id = VALUES(site_id), customer_id = VALUES(customer_id), status = VALUES(status), created_gmt = VALUES(created_gmt)", $order->get_id(), $site_id, $customer_id, $order->get_status(), self::created_gmt( $order ) ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table name.
		if ( ! empty( $wpdb->last_error ) ) {
			return false;
		}
		/**
		 * Fires after an order's job site link is written.
		 *
		 * @param int $order_id Order id.
		 * @param int $site_id  Job site id.
		 */
		do_action( 'perfportal_order_linked', $order->get_id(), $site_id );
		return true;
	}

	/**
	 * Remove the link of an order. Having none is not an error.
	 *
	 * @param int $order_id Order id.
	 */
	public static function unlink( int $order_id ): bool {
		if ( ! Lifecycle::ready() ) {
			return false;
		}
		global $wpdb;
		$links            = Lifecycle::links_table();
		$wpdb->last_error = '';
		$wpdb->query( $wpdb->prepare( "DELETE FROM `{$links}` WHERE order_id = %d", $order_id ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table name.
		return empty( $wpdb->last_error );
	}

	/**
	 * Remove the link of an order when it names a customer other than this one (SPEC F4).
	 *
	 * @param int $order_id    Order id.
	 * @param int $customer_id The order's customer now (0 for a guest order).
	 * @return bool True when a link was removed.
	 */
	public static function unlink_if_not_customer( int $order_id, int $customer_id ): bool {
		if ( ! Lifecycle::ready() ) {
			return false;
		}
		global $wpdb;
		$links = Lifecycle::links_table();
		$wpdb->query( $wpdb->prepare( "DELETE FROM `{$links}` WHERE order_id = %d AND customer_id <> %d", $order_id, $customer_id ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table name.
		return 1 === $wpdb->rows_affected;
	}

	/**
	 * The job site of an order, only when the link, the job site and the order name the same customer.
	 *
	 * @param \WC_Order $order The order.
	 * @return array<string,mixed>|null
	 */
	public static function site_for_order( \WC_Order $order ): ?array {
		$customer = (int) $order->get_customer_id();
		if ( $customer < 1 || $order->get_id() < 1 || ! Lifecycle::ready() ) {
			return null;
		}
		global $wpdb;
		$links = Lifecycle::links_table();
		$sites = Lifecycle::sites_table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT s.* FROM `{$links}` l JOIN `{$sites}` s ON s.id = l.site_id WHERE l.order_id = %d AND l.customer_id = %d AND s.customer_id = %d", $order->get_id(), $customer, $customer ), ARRAY_A ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table names.
		if ( ! is_array( $row ) ) {
			return null;
		}
		$row['id']          = (int) $row['id'];
		$row['customer_id'] = (int) $row['customer_id'];
		return $row;
	}

	/**
	 * One page of a job site's listed orders, newest first.
	 *
	 * @param int $customer_id Customer id.
	 * @param int $site_id     Job site id.
	 * @param int $page        1-based page.
	 * @return array{ids: int[], total: int, any: int} Total is the listed orders; any counts every link row of the job site.
	 */
	public static function order_ids_for_site( int $customer_id, int $site_id, int $page ): array {
		$empty = array(
			'ids'   => array(),
			'total' => 0,
			'any'   => 0,
		);
		if ( $customer_id < 1 || $site_id < 1 || ! Lifecycle::ready() ) {
			return $empty;
		}
		global $wpdb;
		$links  = Lifecycle::links_table();
		$listed = self::in_list( self::UNLISTED );
		$offset = ( max( 1, $page ) - 1 ) * self::PER_PAGE;
		$ids    = $wpdb->get_col( $wpdb->prepare( "SELECT order_id FROM `{$links}` WHERE customer_id = %d AND site_id = %d AND status NOT IN ({$listed}) ORDER BY created_gmt DESC, order_id DESC LIMIT %d OFFSET %d", $customer_id, $site_id, self::PER_PAGE, $offset ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table name, constant statuses.
		$counts = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS any_links, SUM(status NOT IN ({$listed})) AS listed FROM `{$links}` WHERE customer_id = %d AND site_id = %d", $customer_id, $site_id ), ARRAY_A ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table name, constant statuses.
		return array(
			'ids'   => array_map( 'intval', (array) $ids ),
			'total' => (int) ( $counts['listed'] ?? 0 ),
			'any'   => (int) ( $counts['any_links'] ?? 0 ),
		);
	}

	/**
	 * One UPDATE by primary key; swallows database errors so WooCommerce's work completes.
	 *
	 * @param int         $order_id Order id.
	 * @param string      $status   Status without wc-.
	 * @param string|null $created  UTC creation time, or null to leave it.
	 */
	public static function set_status( int $order_id, string $status, ?string $created = null ): void {
		if ( $order_id < 1 || ! Lifecycle::ready() ) {
			return;
		}
		global $wpdb;
		$links = Lifecycle::links_table();
		if ( null === $created ) {
			$wpdb->query( $wpdb->prepare( "UPDATE `{$links}` SET status = %s WHERE order_id = %d", $status, $order_id ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table name.
			return;
		}
		$wpdb->query( $wpdb->prepare( "UPDATE `{$links}` SET status = %s, created_gmt = %s WHERE order_id = %d", $status, $created, $order_id ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table name.
	}

	/**
	 * Copy a re-dated order's creation time to its link.
	 *
	 * @param int       $order_id Order id.
	 * @param \WC_Order $order    The order.
	 */
	public static function set_created( int $order_id, \WC_Order $order ): void {
		if ( $order_id < 1 || ! Lifecycle::ready() ) {
			return;
		}
		global $wpdb;
		$links = Lifecycle::links_table();
		$wpdb->query( $wpdb->prepare( "UPDATE `{$links}` SET created_gmt = %s WHERE order_id = %d", self::created_gmt( $order ), $order_id ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table name.
	}

	/**
	 * The order's creation time in UTC; now when it has none yet.
	 *
	 * @param \WC_Order $order The order.
	 */
	public static function created_gmt( \WC_Order $order ): string {
		$date = $order->get_date_created();
		return gmdate( 'Y-m-d H:i:s', $date ? $date->getTimestamp() : time() );
	}

	/**
	 * Listed orders, open orders and the newest listed date per job site, in one query.
	 *
	 * @param int   $customer_id Customer id.
	 * @param int[] $site_ids    Job site ids (one page).
	 * @return array<int, array{orders:int, open:int, last:?string}>
	 */
	public static function counts_for_sites( int $customer_id, array $site_ids ): array {
		$site_ids = array_values( array_unique( array_filter( array_map( 'intval', $site_ids ) ) ) );
		if ( $customer_id < 1 || ! $site_ids || ! Lifecycle::ready() ) {
			return self::zeros( $site_ids );
		}
		global $wpdb;
		$links  = Lifecycle::links_table();
		$ids    = implode( ',', $site_ids ); // Integers only.
		$listed = self::in_list( self::UNLISTED );
		$open   = self::in_list( self::OPEN );
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT site_id, SUM(status NOT IN ({$listed})) AS orders, SUM(status IN ({$open})) AS open, MAX(CASE WHEN status NOT IN ({$listed}) THEN created_gmt END) AS last FROM `{$links}` WHERE customer_id = %d AND site_id IN ({$ids}) GROUP BY site_id", $customer_id ), ARRAY_A ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table name, integer ids, constant statuses.

		$out = self::zeros( $site_ids );
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['site_id'] ] = array(
				'orders' => (int) $row['orders'],
				'open'   => (int) $row['open'],
				'last'   => null === $row['last'] ? null : (string) $row['last'],
			);
		}
		return $out;
	}

	/**
	 * Whether any link row of any status points at this job site.
	 *
	 * @param int $site_id Job site id.
	 */
	public static function has_links( int $site_id ): bool {
		if ( $site_id < 1 || ! Lifecycle::ready() ) {
			return false;
		}
		global $wpdb;
		$links = Lifecycle::links_table();
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT order_id FROM `{$links}` WHERE site_id = %d LIMIT 1", $site_id ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table name.
	}

	/**
	 * Link rows of listed status, store-wide.
	 */
	public static function count_listed(): int {
		if ( ! Lifecycle::ready() ) {
			return 0;
		}
		global $wpdb;
		$links  = Lifecycle::links_table();
		$listed = self::in_list( self::UNLISTED );
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$links}` WHERE status NOT IN ({$listed})" ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table name, constant statuses.
	}

	/**
	 * Empty counts for each job site.
	 *
	 * @param int[] $site_ids Job site ids.
	 * @return array<int, array{orders:int, open:int, last:?string}>
	 */
	private static function zeros( array $site_ids ): array {
		$zero = array(
			'orders' => 0,
			'open'   => 0,
			'last'   => null,
		);
		return array_fill_keys( $site_ids, $zero );
	}

	/**
	 * A quoted list of constant statuses.
	 *
	 * @param string[] $statuses Statuses.
	 */
	private static function in_list( array $statuses ): string {
		return "'" . implode( "','", $statuses ) . "'";
	}
}

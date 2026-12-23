<?php
/**
 * Order link rows: the read side (SPEC §9). Writes arrive with the milestone 2 issue.
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal;

/**
 * Counts over the order links table.
 */
final class OrderLinks {

	const UNLISTED = array( 'trash', 'checkout-draft' );
	const OPEN     = array( 'pending', 'on-hold', 'processing' );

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

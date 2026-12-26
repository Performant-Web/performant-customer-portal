<?php
/**
 * The only code that reads or writes job sites (SPEC §9, §13).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal;

/**
 * Customer-scoped queries on the job sites table. Every front-end method puts the customer id in its query.
 * Nothing here decides from an UPDATE's affected-row count (SPEC §9); DELETE counts are exact.
 */
final class SiteRepository {

	const PER_PAGE = 20;
	const FIELDS   = array( 'name', 'reference', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' );

	/**
	 * One job site of this customer; null when missing and when not theirs.
	 *
	 * @param int $id          Job site id.
	 * @param int $customer_id Customer id.
	 * @return array<string,mixed>|null
	 */
	public static function find_for_customer( int $id, int $customer_id ): ?array {
		if ( $id < 1 || $customer_id < 1 || ! Lifecycle::ready() ) {
			return null;
		}
		global $wpdb;
		$table = Lifecycle::sites_table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE id = %d AND customer_id = %d", $id, $customer_id ), ARRAY_A ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table name.
		return is_array( $row ) ? self::typed( $row ) : null;
	}

	/**
	 * One page of a customer's job sites with the given status, by name A–Z.
	 *
	 * @param int    $customer_id Customer id.
	 * @param string $status      active or archived.
	 * @param int    $page        1-based page.
	 * @return array<int,array<string,mixed>>
	 */
	public static function page_for_customer( int $customer_id, string $status, int $page ): array {
		if ( $customer_id < 1 || ! Lifecycle::ready() ) {
			return array();
		}
		global $wpdb;
		$table = Lifecycle::sites_table();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE customer_id = %d AND status = %s ORDER BY name ASC, id ASC LIMIT %d OFFSET %d", $customer_id, $status, self::PER_PAGE, max( 0, $page - 1 ) * self::PER_PAGE ), ARRAY_A ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table name.
		return array_map( array( self::class, 'typed' ), (array) $rows );
	}

	/**
	 * Every active job site of a customer (bounded by the 200 cap), same order.
	 *
	 * @param int $customer_id Customer id.
	 * @return array<int,array<string,mixed>>
	 */
	public static function active_for_customer( int $customer_id ): array {
		if ( $customer_id < 1 || ! Lifecycle::ready() ) {
			return array();
		}
		global $wpdb;
		$table = Lifecycle::sites_table();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE customer_id = %d AND status = 'active' ORDER BY name ASC, id ASC LIMIT 1000", $customer_id ), ARRAY_A ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table name; the limit is a safety net above the cap.
		return array_map( array( self::class, 'typed' ), (array) $rows );
	}

	/**
	 * Every job site of a customer, active A–Z then archived A–Z, in one query (bounded by the cap).
	 *
	 * @param int $customer_id Customer id.
	 * @return array<int,array<string,mixed>>
	 */
	public static function all_for_customer( int $customer_id ): array {
		if ( $customer_id < 1 || ! Lifecycle::ready() ) {
			return array();
		}
		global $wpdb;
		$table = Lifecycle::sites_table();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE customer_id = %d ORDER BY (status = 'archived') ASC, name ASC, id ASC LIMIT 1000", $customer_id ), ARRAY_A ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table name; the limit is a safety net above the cap.
		return array_map( array( self::class, 'typed' ), (array) $rows );
	}

	/**
	 * Active, archived and total counts for a customer, in one query.
	 *
	 * @param int $customer_id Customer id.
	 * @return array{active:int, archived:int, total:int}
	 */
	public static function counts_for_customer( int $customer_id ): array {
		$counts = array(
			'active'   => 0,
			'archived' => 0,
			'total'    => 0,
		);
		if ( $customer_id < 1 || ! Lifecycle::ready() ) {
			return $counts;
		}
		global $wpdb;
		$table = Lifecycle::sites_table();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT status, COUNT(*) AS n FROM `{$table}` WHERE customer_id = %d GROUP BY status", $customer_id ), ARRAY_A ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table name.
		foreach ( (array) $rows as $row ) {
			if ( isset( $counts[ $row['status'] ] ) ) {
				$counts[ $row['status'] ] = (int) $row['n'];
			}
			$counts['total'] += (int) $row['n'];
		}
		return $counts;
	}

	/**
	 * Whether an active job site of this customer already has this name (case-insensitive).
	 *
	 * @param int    $customer_id Customer id.
	 * @param string $name        Name.
	 * @param int    $except_id   A job site to ignore (the one being edited).
	 */
	public static function name_in_use( int $customer_id, string $name, int $except_id = 0 ): bool {
		if ( $customer_id < 1 || ! Lifecycle::ready() ) {
			return false;
		}
		global $wpdb;
		$table = Lifecycle::sites_table();
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM `{$table}` WHERE customer_id = %d AND status = 'active' AND LOWER(name) = LOWER(%s) AND id <> %d LIMIT 1", $customer_id, $name, $except_id ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table name.
		return null !== $found;
	}

	/**
	 * Owners of job sites: id => customer id, in one query. For admin and background work only (the link
	 * repair): it must never back a front-end view, as it is not scoped to a customer.
	 *
	 * @param int[] $ids Job site ids (one batch).
	 * @return array<int,int>
	 */
	public static function owners( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids || ! Lifecycle::ready() ) {
			return array();
		}
		global $wpdb;
		$table = Lifecycle::sites_table();
		$list  = implode( ',', $ids ); // Integers only.
		$out   = array();
		foreach ( (array) $wpdb->get_results( "SELECT id, customer_id FROM `{$table}` WHERE id IN ({$list})", ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table name, integer ids.
			$out[ (int) $row['id'] ] = (int) $row['customer_id'];
		}
		return $out;
	}

	/**
	 * Job sites for staff's Orders-list filter (F10), across all customers, in one query. Admin only: not
	 * customer-scoped, like owners(). "#<id>" is that job site; other text is a prefix of the name or reference.
	 *
	 * @param string $text  The typed text, already sanitized.
	 * @param int    $limit At most this many rows.
	 * @return array<int,array{id:int,customer_id:int,name:string,reference:string}>
	 */
	public static function match_for_staff( string $text, int $limit ): array {
		$text = trim( $text );
		if ( '' === $text || $limit < 1 || ! Lifecycle::ready() ) {
			return array();
		}
		global $wpdb;
		$table = Lifecycle::sites_table();
		if ( preg_match( '/^#(\d+)$/', $text, $m ) ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, customer_id, name, reference FROM `{$table}` WHERE id = %d LIMIT %d", absint( $m[1] ), $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table name.
		} else {
			$like = $wpdb->esc_like( $text ) . '%';
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, customer_id, name, reference FROM `{$table}` WHERE name LIKE %s OR reference LIKE %s ORDER BY name ASC, id ASC LIMIT %d", $like, $like, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table name.
		}
		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'id'          => (int) $row['id'],
				'customer_id' => (int) $row['customer_id'],
				'name'        => (string) $row['name'],
				'reference'   => (string) $row['reference'],
			);
		}
		return $out;
	}

	/**
	 * Every job site on this site of the network (for the 100,000 cap).
	 */
	public static function store_count(): int {
		if ( ! Lifecycle::ready() ) {
			return 0;
		}
		global $wpdb;
		$table = Lifecycle::sites_table();
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table name.
	}

	/**
	 * Job sites and customers with job sites, for the status header.
	 *
	 * @return array{sites:int, customers:int, active:int, archived:int}
	 */
	public static function store_counts(): array {
		$counts = array(
			'sites'     => 0,
			'customers' => 0,
			'active'    => 0,
			'archived'  => 0,
		);
		if ( ! Lifecycle::ready() ) {
			return $counts;
		}
		global $wpdb;
		$table = Lifecycle::sites_table();
		$row   = $wpdb->get_row( "SELECT COUNT(*) AS sites, COUNT(DISTINCT customer_id) AS customers, COALESCE(SUM(status = 'active'),0) AS active, COALESCE(SUM(status = 'archived'),0) AS archived FROM `{$table}`", ARRAY_A ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table name.
		if ( is_array( $row ) ) {
			$counts = array(
				'sites'     => (int) $row['sites'],
				'customers' => (int) $row['customers'],
				'active'    => (int) $row['active'],
				'archived'  => (int) $row['archived'],
			);
		}
		return $counts;
	}

	/**
	 * Add an active job site. Returns its id, 0 on a database error.
	 *
	 * @param int                  $customer_id Customer id.
	 * @param array<string,string> $fields      Validated fields.
	 */
	public static function insert( int $customer_id, array $fields ): int {
		if ( $customer_id < 1 || ! Lifecycle::ready() ) {
			return 0;
		}
		global $wpdb;
		$now    = current_time( 'mysql', true );
		$values = array_merge(
			array_fill_keys( self::FIELDS, '' ),
			self::only_fields( $fields ),
			array(
				'customer_id' => $customer_id,
				'status'      => 'active',
				'created_gmt' => $now,
				'updated_gmt' => $now,
			)
		);
		$done   = $wpdb->insert( Lifecycle::sites_table(), $values ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! $done ) {
			return 0;
		}
		$id = (int) $wpdb->insert_id;
		do_action( 'perfportal_site_saved', $id, $customer_id );
		return $id;
	}

	/**
	 * What an import needs to know in one query: the store's job sites, the customer's total, and the lower-case
	 * names of the customer's active ones (SPEC §10: an import reads once and writes once).
	 *
	 * @param int $customer_id Customer id.
	 * @return array{store:int, total:int, names:array<int,string>}
	 */
	public static function import_context( int $customer_id ): array {
		$out = array(
			'store' => 0,
			'total' => 0,
			'names' => array(),
		);
		if ( $customer_id < 1 || ! Lifecycle::ready() ) {
			return $out;
		}
		global $wpdb;
		$table = Lifecycle::sites_table();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT 'store' AS status, '' AS name, COUNT(*) AS n FROM `{$table}` UNION ALL SELECT status, name, 1 AS n FROM `{$table}` WHERE customer_id = %d", $customer_id ), ARRAY_A ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table name.
		foreach ( (array) $rows as $row ) {
			if ( 'store' === $row['status'] ) {
				$out['store'] = (int) $row['n'];
				continue;
			}
			++$out['total'];
			if ( 'active' === $row['status'] ) {
				$out['names'][] = mb_strtolower( (string) $row['name'] );
			}
		}
		return $out;
	}

	/**
	 * Add many active job sites for one customer with one INSERT. Returns the new ids in row order, empty on a
	 * database error. The ids are read back rather than assumed consecutive.
	 *
	 * @param int                             $customer_id Customer id.
	 * @param array<int,array<string,string>> $rows        Validated fields, one array per job site.
	 * @return int[]
	 */
	public static function insert_many( int $customer_id, array $rows ): array {
		if ( $customer_id < 1 || ! $rows || ! Lifecycle::ready() ) {
			return array();
		}
		global $wpdb;
		$table   = Lifecycle::sites_table();
		$now     = current_time( 'mysql', true );
		$columns = array_merge( self::FIELDS, array( 'customer_id', 'status', 'created_gmt', 'updated_gmt' ) );
		$tuples  = array();
		foreach ( array_values( $rows ) as $fields ) {
			$values = array_merge( array_fill_keys( self::FIELDS, '' ), self::only_fields( $fields ) );
			$args   = array_values( $values );
			array_push( $args, $customer_id, 'active', $now, $now );
			$tuples[] = $wpdb->prepare( '(%s,%s,%s,%s,%s,%s,%s,%s,%s,%d,%s,%s,%s)', ...$args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders -- One placeholder per column.
		}
		$list = '`' . implode( '`,`', $columns ) . '`';
		$done = $wpdb->query( "INSERT INTO `{$table}` ({$list}) VALUES " . implode( ',', $tuples ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table and column names; the values are prepared above.
		if ( ! $done ) {
			return array();
		}
		$first = (int) $wpdb->insert_id;
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM `{$table}` WHERE customer_id = %d AND id >= %d ORDER BY id LIMIT %d", $customer_id, $first, count( $rows ) ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table name.
		$ids   = array_map( 'intval', (array) $ids );
		foreach ( $ids as $id ) {
			do_action( 'perfportal_site_saved', $id, $customer_id );
		}
		return $ids;
	}

	/**
	 * Add an active job site only while the customer has fewer than $cap job sites of any status. One statement,
	 * so two checkouts can't both pass the cap. Returns the id; 0 when the cap was reached or on a database error.
	 *
	 * @param int                  $customer_id Customer id.
	 * @param array<string,string> $fields      Validated fields.
	 * @param int                  $cap         The customer cap.
	 */
	public static function insert_under_cap( int $customer_id, array $fields, int $cap ): int {
		if ( $customer_id < 1 || $cap < 1 || ! Lifecycle::ready() ) {
			return 0;
		}
		global $wpdb;
		$table  = Lifecycle::sites_table();
		$now    = current_time( 'mysql', true );
		$values = array_merge(
			array_fill_keys( self::FIELDS, '' ),
			self::only_fields( $fields ),
			array(
				'customer_id' => $customer_id,
				'status'      => 'active',
				'created_gmt' => $now,
				'updated_gmt' => $now,
			)
		);
		$names  = array_keys( $values );
		$marks  = array();
		foreach ( $values as $value ) {
			$marks[] = is_int( $value ) ? '%d' : '%s';
		}
		$columns          = '`' . implode( '`, `', $names ) . '`';
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table name; columns are our fixed list; values are placeholders.
		$rows = $wpdb->query( $wpdb->prepare( "INSERT INTO `{$table}` ({$columns}) SELECT " . implode( ', ', $marks ) . " FROM DUAL WHERE (SELECT COUNT(*) FROM `{$table}` WHERE customer_id = %d) < %d", array_merge( array_values( $values ), array( $customer_id, $cap ) ) ) );
		if ( 1 !== $rows ) {
			return 0;
		}
		$id = (int) $wpdb->insert_id;
		do_action( 'perfportal_site_saved', $id, $customer_id );
		return $id;
	}

	/**
	 * The customer's job sites of any status and the store's, in one query.
	 *
	 * @param int $customer_id Customer id.
	 * @return array{customer:int, store:int}
	 */
	public static function cap_counts( int $customer_id ): array {
		$counts = array(
			'customer' => 0,
			'store'    => 0,
		);
		if ( $customer_id < 1 || ! Lifecycle::ready() ) {
			return $counts;
		}
		global $wpdb;
		$table = Lifecycle::sites_table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT (SELECT COUNT(*) FROM `{$table}` WHERE customer_id = %d) AS customer, (SELECT COUNT(*) FROM `{$table}`) AS store", $customer_id ), ARRAY_A ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table name.
		if ( is_array( $row ) ) {
			$counts = array(
				'customer' => (int) $row['customer'],
				'store'    => (int) $row['store'],
			);
		}
		return $counts;
	}

	/**
	 * Change the fields of an active job site of this customer. False only on a database error.
	 *
	 * @param int                  $id          Job site id.
	 * @param int                  $customer_id Customer id.
	 * @param array<string,string> $fields      Validated fields.
	 */
	public static function update( int $id, int $customer_id, array $fields ): bool {
		$fields = self::only_fields( $fields );
		if ( $id < 1 || $customer_id < 1 || ! $fields || ! Lifecycle::ready() ) {
			return false;
		}
		$fields['updated_gmt'] = current_time( 'mysql', true );
		$set                   = array();
		global $wpdb;
		foreach ( $fields as $column => $value ) {
			$set[] = $wpdb->prepare( "`{$column}` = %s", $value ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Column names come from the FIELDS whitelist.
		}
		return self::write_active( $id, $customer_id, implode( ', ', $set ) );
	}

	/**
	 * Archive or restore an active/archived job site of this customer.
	 *
	 * @param int    $id          Job site id.
	 * @param int    $customer_id Customer id.
	 * @param string $status      active or archived.
	 */
	public static function set_status( int $id, int $customer_id, string $status ): bool {
		if ( ! in_array( $status, array( 'active', 'archived' ), true ) || $id < 1 || $customer_id < 1 || ! Lifecycle::ready() ) {
			return false;
		}
		global $wpdb;
		$table            = Lifecycle::sites_table();
		$wpdb->last_error = '';
		// Archived job sites can be restored, so the status guard of update() does not apply here.
		$wpdb->query( $wpdb->prepare( "UPDATE `{$table}` SET status = %s, updated_gmt = %s WHERE id = %d AND customer_id = %d", $status, current_time( 'mysql', true ), $id, $customer_id ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table name.
		if ( '' !== $wpdb->last_error ) { // @phpstan-ignore-line
			return false;
		}
		do_action( 'perfportal_site_saved', $id, $customer_id );
		return true;
	}

	/**
	 * Delete a job site that has no order link rows. True only when exactly one row went.
	 *
	 * @param int $id          Job site id.
	 * @param int $customer_id Customer id.
	 */
	public static function remove( int $id, int $customer_id ): bool {
		if ( $id < 1 || $customer_id < 1 || ! Lifecycle::ready() ) {
			return false;
		}
		global $wpdb;
		$sites   = Lifecycle::sites_table();
		$links   = Lifecycle::links_table();
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM `{$sites}` WHERE id = %d AND customer_id = %d AND NOT EXISTS (SELECT 1 FROM `{$links}` WHERE site_id = %d)", $id, $customer_id, $id ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table names.
		return 1 === $deleted;
	}

	/**
	 * Run the guarded UPDATE of an active job site.
	 *
	 * @param int    $id          Job site id.
	 * @param int    $customer_id Customer id.
	 * @param string $set         Prepared SET clause.
	 */
	private static function write_active( int $id, int $customer_id, string $set ): bool {
		global $wpdb;
		$table            = Lifecycle::sites_table();
		$wpdb->last_error = '';
		$wpdb->query( $wpdb->prepare( "UPDATE `{$table}` SET {$set} WHERE id = %d AND customer_id = %d AND status = 'active'", $id, $customer_id ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table name; $set was prepared.
		if ( '' !== $wpdb->last_error ) { // @phpstan-ignore-line
			return false;
		}
		do_action( 'perfportal_site_saved', $id, $customer_id );
		return true;
	}

	/**
	 * Keep only the known field keys.
	 *
	 * @param array<string,mixed> $fields Input.
	 * @return array<string,mixed>
	 */
	private static function only_fields( array $fields ): array {
		return array_intersect_key( $fields, array_flip( self::FIELDS ) );
	}

	/**
	 * Cast the id columns.
	 *
	 * @param array<string,mixed> $row A database row.
	 * @return array<string,mixed>
	 */
	private static function typed( array $row ): array {
		$row['id']          = (int) $row['id'];
		$row['customer_id'] = (int) $row['customer_id'];
		return $row;
	}
}

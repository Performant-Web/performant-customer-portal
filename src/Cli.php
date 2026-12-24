<?php
/**
 * WP-CLI: wp performant-portal sites list, status and repair (SPEC §8 F6).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal;

/**
 * A person at the shell counts as the owner, so there is no capability check. Each command is a thin wrapper over
 * a run_* method that returns what to print and the exit code, so PHPUnit can test it without WP-CLI.
 */
final class Cli {

	const SITE_FIELDS = array( 'id', 'name', 'reference', 'city', 'postcode', 'country', 'status', 'orders', 'open' );
	const STATUSES    = array( 'active', 'archived', 'all' );
	const FORMATS     = array( 'table', 'json', 'csv' );

	/**
	 * Register the command, in a WP-CLI process only.
	 */
	public static function register(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			// The parent is a class with no instance methods, so WP-CLI takes it as a namespace for the commands below.
			\WP_CLI::add_command( 'performant-portal', self::class );
			\WP_CLI::add_command( 'performant-portal sites', array( self::class, 'command_sites' ) );
			\WP_CLI::add_command( 'performant-portal status', array( self::class, 'command_status' ) );
			\WP_CLI::add_command( 'performant-portal repair', array( self::class, 'command_repair' ) );
		}
	}

	/**
	 * Job sites: wp performant-portal sites list.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : list.
	 *
	 * --customer=<id-or-email>
	 * : The customer's user id or email.
	 *
	 * [--status=<status>]
	 * : active (default), archived or all.
	 *
	 * [--format=<format>]
	 * : table (default), json or csv.
	 *
	 * @param array<int,string>    $args  Positional arguments.
	 * @param array<string,string> $assoc Named arguments.
	 */
	public static function command_sites( array $args, array $assoc ): void {
		if ( array( 'list' ) !== $args ) {
			\WP_CLI::error( __( 'Use: wp performant-portal sites list --customer=<id or email>', 'performant-customer-portal-for-woocommerce' ) );
		}
		self::finish( self::run_sites_list( $assoc ), (string) ( $assoc['format'] ?? 'table' ) );
	}

	/**
	 * Print the status header's line and the counts.
	 *
	 * @param array<int,string>    $args  Positional arguments.
	 * @param array<string,string> $assoc Named arguments.
	 */
	public static function command_status( array $args, array $assoc ): void {
		unset( $args );
		$format = (string) ( $assoc['format'] ?? 'table' );
		self::finish( self::run_status( $format ), $format );
	}

	/**
	 * Check every order link and put wrong ones right, here, to the end.
	 *
	 * @param array<int,string>    $args  Positional arguments.
	 * @param array<string,string> $assoc Named arguments.
	 */
	public static function command_repair( array $args, array $assoc ): void {
		unset( $args, $assoc );
		self::finish( self::run_repair(), 'table' );
	}

	/**
	 * The job sites of one customer.
	 *
	 * @param array<string,mixed> $assoc The named arguments.
	 * @return array{code:int,messages:array<int,string>,items:?array<int,array<string,string>>,fields:array<int,string>}
	 */
	public static function run_sites_list( array $assoc ): array {
		$error = self::ensure_tables();
		if ( null !== $error ) {
			return $error;
		}
		$customer = trim( (string) ( $assoc['customer'] ?? '' ) );
		$status   = (string) ( $assoc['status'] ?? 'active' );
		$format   = (string) ( $assoc['format'] ?? 'table' );
		if ( '' === $customer ) {
			return self::result( 2, array( __( 'Give --customer=<id or email>.', 'performant-customer-portal-for-woocommerce' ) ) );
		}
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			/* translators: 1: the value given, 2: the allowed values. */
			return self::result( 2, array( sprintf( __( "Unknown status '%1\$s'. Use one of: %2\$s.", 'performant-customer-portal-for-woocommerce' ), $status, implode( ', ', self::STATUSES ) ) ) );
		}
		$format_error = self::format_error( $format );
		if ( null !== $format_error ) {
			return $format_error;
		}
		$user = ctype_digit( $customer ) ? get_user_by( 'id', (int) $customer ) : get_user_by( 'email', $customer );
		if ( ! $user ) {
			return self::result( 2, array( __( 'No customer with that id or email.', 'performant-customer-portal-for-woocommerce' ) ) );
		}
		$statuses = 'all' === $status ? array( 'active', 'archived' ) : array( $status );
		$items    = array();
		foreach ( $statuses as $one ) {
			$items = array_merge( $items, self::customer_rows( (int) $user->ID, $one ) );
		}
		return self::result( 0, array(), $items, self::SITE_FIELDS );
	}

	/**
	 * The status header's line and the counts.
	 *
	 * @param string $format table, json or csv.
	 * @return array{code:int,messages:array<int,string>,items:?array<int,array<string,string>>,fields:array<int,string>}
	 */
	public static function run_status( string $format = 'table' ): array {
		$format_error = self::format_error( $format );
		if ( null !== $format_error ) {
			return $format_error;
		}
		$error = self::ensure_tables();
		if ( null !== $error ) {
			return $error;
		}
		$line   = Status::line();
		$counts = SiteRepository::store_counts();
		$row    = array(
			'sites'     => (string) $counts['sites'],
			'customers' => (string) $counts['customers'],
			'orders'    => (string) OrderLinks::count_listed(),
		);
		return self::result( 0, array( $line['colour'] . ': ' . $line['text'] ), array( $row ), array( 'sites', 'customers', 'orders' ) );
	}

	/**
	 * Run the repair to the end in this process.
	 *
	 * @return array{code:int,messages:array<int,string>,items:?array<int,array<string,string>>,fields:array<int,string>}
	 */
	public static function run_repair(): array {
		$error = self::ensure_tables();
		if ( null !== $error ) {
			return $error;
		}
		Jobs\RepairJob::register();
		$messages = array();
		if ( Jobs\RepairJob::status()['running'] ) {
			// A background run stops after its current batch; ours starts once it has.
			Jobs\RepairJob::cancel();
			$messages[] = __( 'A background repair was running. It was cancelled, and the repair runs here.', 'performant-customer-portal-for-woocommerce' );
		}
		$counts = Jobs\RepairJob::run_to_end();
		$result = (string) ( Jobs\RepairJob::last()['result'] ?? 'done' );
		if ( 'done' !== $result && 'cancelled' !== $result ) {
			/* translators: %s: the error. */
			$messages[] = sprintf( __( 'The repair stopped on an error: %s.', 'performant-customer-portal-for-woocommerce' ), $result );
			return self::result( 1, $messages );
		}
		/* translators: 1: rows checked, 2: rows fixed, 3: rows deleted. */
		$messages[] = sprintf( __( 'Checked %1$d rows, fixed %2$d, deleted %3$d.', 'performant-customer-portal-for-woocommerce' ), $counts['checked'], $counts['fixed'], $counts['deleted'] );
		return self::result( 0, $messages );
	}

	/**
	 * Every job site of a customer with one status, page by page, with its order counts.
	 *
	 * @param int    $customer_id Customer id.
	 * @param string $status      active or archived.
	 * @return array<int,array<string,string>>
	 */
	private static function customer_rows( int $customer_id, string $status ): array {
		$out   = array();
		$page  = 1;
		$count = 0;
		do {
			$sites  = SiteRepository::page_for_customer( $customer_id, $status, $page );
			$count  = count( $sites );
			$counts = OrderLinks::counts_for_sites( $customer_id, array_column( $sites, 'id' ) );
			foreach ( $sites as $site ) {
				$id    = (int) $site['id'];
				$out[] = array(
					'id'        => (string) $id,
					'name'      => (string) $site['name'],
					'reference' => (string) ( $site['reference'] ?? '' ),
					'city'      => (string) $site['city'],
					'postcode'  => (string) ( $site['postcode'] ?? '' ),
					'country'   => (string) $site['country'],
					'status'    => (string) $site['status'],
					'orders'    => (string) ( $counts[ $id ]['orders'] ?? 0 ),
					'open'      => (string) ( $counts[ $id ]['open'] ?? 0 ),
				);
			}
			++$page;
		} while ( $count >= SiteRepository::PER_PAGE );
		return $out;
	}

	/**
	 * Create the tables when they are missing (SPEC §11), retrying even after an earlier failure.
	 *
	 * @return array{code:int,messages:array<int,string>,items:?array<int,array<string,string>>,fields:array<int,string>}|null The red result, or null when ready.
	 */
	private static function ensure_tables(): ?array {
		if ( Lifecycle::ready() ) {
			return null;
		}
		$error = Lifecycle::install();
		Lifecycle::set_state( 'flush_rewrite', true );
		if ( '' === $error ) {
			return null;
		}
		/* translators: %s: the database error. */
		return self::result( 1, array( sprintf( __( "The plugin's tables could not be created: %s", 'performant-customer-portal-for-woocommerce' ), $error ) ) );
	}

	/**
	 * The red result for a --format outside table, json or csv, or null when it is allowed.
	 *
	 * @param string $format The format given.
	 * @return array{code:int,messages:array<int,string>,items:?array<int,array<string,string>>,fields:array<int,string>}|null
	 */
	private static function format_error( string $format ): ?array {
		if ( in_array( $format, self::FORMATS, true ) ) {
			return null;
		}
		/* translators: 1: the value given, 2: the allowed values. */
		return self::result( 2, array( sprintf( __( "Unknown format '%1\$s'. Use one of: %2\$s.", 'performant-customer-portal-for-woocommerce' ), $format, implode( ', ', self::FORMATS ) ) ) );
	}

	/**
	 * Build a result.
	 *
	 * @param int                                  $code Exit code.
	 * @param array<int,string>                    $messages Lines to print.
	 * @param array<int,array<string,string>>|null $items Rows to print.
	 * @param array<int,string>                    $fields Their columns.
	 * @return array{code:int,messages:array<int,string>,items:?array<int,array<string,string>>,fields:array<int,string>}
	 */
	private static function result( int $code, array $messages, ?array $items = null, array $fields = array() ): array {
		return array(
			'code'     => $code,
			'messages' => $messages,
			'items'    => $items,
			'fields'   => $fields,
		);
	}

	/**
	 * Print a result and exit with its code.
	 *
	 * @param array{code:int,messages:array<int,string>,items:?array<int,array<string,string>>,fields:array<int,string>} $result The result.
	 * @param string                                                                                                     $format table, json or csv.
	 */
	private static function finish( array $result, string $format ): void {
		foreach ( $result['messages'] as $message ) {
			if ( $result['code'] > 0 ) {
				\WP_CLI::error( $message, false );
			} else {
				\WP_CLI::log( $message );
			}
		}
		if ( null !== $result['items'] && 0 === $result['code'] ) {
			\WP_CLI\Utils\format_items( $format, $result['items'], $result['fields'] );
		}
		\WP_CLI::halt( $result['code'] );
	}
}

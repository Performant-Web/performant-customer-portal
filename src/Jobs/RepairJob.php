<?php
/**
 * The link repair (SPEC F6): puts order links right after drift, in batches.
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Jobs;

use Performant\CustomerPortal\Core\Events;
use Performant\CustomerPortal\Core\Jobs;
use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\OrderLinks;
use Performant\CustomerPortal\SiteRepository;

/**
 * Walks the links table by order id and deletes or corrects rows that no longer match their order.
 */
final class RepairJob {

	const NAME       = 'repair';
	const BATCH_ROWS = 200;
	const BATCH_SECS = 20;

	/**
	 * Define the job and hook its batch runner.
	 */
	public static function register(): void {
		Jobs::register_hooks();
		Jobs::define( self::NAME, array( self::class, 'batch' ), array( self::class, 'end' ) );
	}

	/**
	 * Start a repair.
	 *
	 * @return bool False when a run is already going.
	 */
	public static function start(): bool {
		global $wpdb;
		$total = 0;
		if ( Lifecycle::ready() ) {
			$links = Lifecycle::links_table();
			$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$links}`" ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table name.
		}
		return Jobs::start( self::NAME, $total, self::fresh_data() );
	}

	/**
	 * Stop after the current batch, keeping what was done.
	 */
	public static function cancel(): void {
		Jobs::cancel( self::NAME );
	}

	/**
	 * Progress of the run.
	 *
	 * @return array{running:bool,done:int,total:int}
	 */
	public static function status(): array {
		return Jobs::status( self::NAME );
	}

	/**
	 * The last stored result, or an empty array.
	 *
	 * @return array<string,mixed>
	 */
	public static function last(): array {
		$last = Lifecycle::state()['repair'] ?? array();
		return is_array( $last ) ? $last : array();
	}

	/**
	 * Run a whole repair here and now (WP-CLI).
	 *
	 * @return array{checked:int,fixed:int,deleted:int}
	 */
	public static function run_to_end(): array {
		if ( self::start() ) {
			do {
				Jobs::run( self::NAME, false );
			} while ( self::status()['running'] );
		}
		$last = self::last();
		return array(
			'checked' => (int) ( $last['checked'] ?? 0 ),
			'fixed'   => (int) ( $last['fixed'] ?? 0 ),
			'deleted' => (int) ( $last['deleted'] ?? 0 ),
		);
	}

	/**
	 * One batch: up to 200 rows or 20 seconds.
	 *
	 * @param array<string,int> $data Cursor and counts so far.
	 * @return array{data:array<string,int>,processed:int,finished:bool}
	 * @throws \RuntimeException When the tables are missing or the database fails.
	 */
	public static function batch( array $data ): array {
		if ( ! Lifecycle::ready() ) {
			throw new \RuntimeException( "The plugin's tables are missing." );
		}
		global $wpdb;
		$links            = Lifecycle::links_table();
		$wpdb->last_error = '';
		$rows             = $wpdb->get_results( $wpdb->prepare( "SELECT order_id, site_id, customer_id, status, created_gmt FROM `{$links}` WHERE order_id > %d ORDER BY order_id ASC LIMIT %d", $data['cursor'], self::BATCH_ROWS ), ARRAY_A ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table name.
		if ( ! empty( $wpdb->last_error ) ) {
			throw new \RuntimeException( $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput -- Stored and logged, escaped where shown.
		}
		$rows   = (array) $rows;
		$owners = SiteRepository::owners( array_column( $rows, 'site_id' ) );
		$start  = time();
		$limit  = (int) apply_filters( 'perfportal_repair_batch_secs', self::BATCH_SECS );
		$count  = 0;
		foreach ( $rows as $row ) {
			if ( $count > 0 && time() - $start >= $limit ) {
				break;
			}
			$outcome = self::check_row( $row, $owners );
			++$count;
			++$data['checked'];
			if ( 'deleted' === $outcome ) {
				++$data['deleted'];
			} elseif ( 'fixed' === $outcome ) {
				++$data['fixed'];
			}
			$data['cursor'] = (int) $row['order_id'];
		}
		// Finished only when the fetch came back short and every fetched row was checked; a time cut leaves rows for the next batch.
		return array(
			'data'      => $data,
			'processed' => $count,
			'finished'  => count( $rows ) < self::BATCH_ROWS && count( $rows ) === $count,
		);
	}

	/**
	 * Store the result and log it.
	 *
	 * @param array<string,int> $data   Cursor and counts.
	 * @param string            $result done, cancelled or the error text.
	 */
	public static function end( array $data, string $result ): void {
		$counts = array(
			'checked' => (int) $data['checked'],
			'fixed'   => (int) $data['fixed'],
			'deleted' => (int) $data['deleted'],
		);
		$stored = $counts + array(
			'ended'  => gmdate( 'Y-m-d H:i:s' ),
			'result' => $result,
		);
		Lifecycle::set_state( 'repair', $stored );
		if ( 'done' === $result || 'cancelled' === $result ) {
			Events::record( 'links_repaired', $counts );
			return;
		}
		Events::failure( 'links_repair_failed', array( 'error' => $result ) );
	}

	/**
	 * Check one link against its order and job site.
	 *
	 * @param array<string,mixed> $row    The link row.
	 * @param array<int,int>      $owners Job site id => customer id, for the batch.
	 * @return string deleted, fixed or ok.
	 */
	private static function check_row( array $row, array $owners ): string {
		$order_id = (int) $row['order_id'];
		$customer = (int) $row['customer_id'];
		$order    = wc_get_order( $order_id );
		$owner    = $owners[ (int) $row['site_id'] ] ?? null;
		if ( ! $order instanceof \WC_Order || (int) $order->get_customer_id() !== $customer || $owner !== $customer ) {
			OrderLinks::unlink( $order_id );
			return 'deleted';
		}
		$status  = $order->get_status();
		$created = OrderLinks::created_gmt( $order );
		if ( $status === $row['status'] && $created === $row['created_gmt'] ) {
			return 'ok';
		}
		OrderLinks::set_status( $order_id, $status, $created );
		return 'fixed';
	}

	/**
	 * Starting cursor and counts.
	 *
	 * @return array<string,int>
	 */
	private static function fresh_data(): array {
		return array(
			'cursor'  => 0,
			'checked' => 0,
			'fixed'   => 0,
			'deleted' => 0,
		);
	}
}

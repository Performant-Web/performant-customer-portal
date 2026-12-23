<?php
/**
 * CORE C6: a small event log kept in one option (SPEC §9).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Core;

/**
 * Records what background work did and what failed. Scalar context only, no customer details.
 */
final class Events {

	const OPTION    = 'perfportal_events';
	const MAX_ROWS  = 1000;
	const MAX_AGE   = 30 * DAY_IN_SECONDS;
	const MAX_VALUE = 200;

	/**
	 * Record an event.
	 *
	 * @param string              $type    Event type.
	 * @param array<string,mixed> $context Scalar values only; anything else is dropped.
	 */
	public static function record( string $type, array $context = array() ): void {
		self::write( $type, true, $context );
	}

	/**
	 * Record a failure.
	 *
	 * @param string              $code    Failure code.
	 * @param array<string,mixed> $context Scalar values only.
	 */
	public static function failure( string $code, array $context = array() ): void {
		self::write( $code, false, $context );
	}

	/**
	 * The newest events, newest first.
	 *
	 * @param int $n How many.
	 * @return array<int,array<string,mixed>>
	 */
	public static function recent( int $n = 20 ): array {
		$rows = array_reverse( self::all() );
		return array_slice( $rows, 0, max( 0, $n ) );
	}

	/**
	 * Forget every event.
	 */
	public static function clear(): void {
		delete_option( self::OPTION );
	}

	/**
	 * Append, then trim by age and by count.
	 *
	 * @param string              $type    Type or code.
	 * @param bool                $ok      False for a failure.
	 * @param array<string,mixed> $context Context.
	 */
	private static function write( string $type, bool $ok, array $context ): void {
		$clean = array();
		foreach ( $context as $key => $value ) {
			if ( is_scalar( $value ) || null === $value ) {
				$clean[ (string) $key ] = is_string( $value ) ? substr( $value, 0, self::MAX_VALUE ) : $value;
			}
		}
		$rows   = self::all();
		$rows[] = array(
			'time'    => time(),
			'type'    => $type,
			'ok'      => $ok,
			'context' => $clean,
		);
		$oldest = time() - self::MAX_AGE;
		$rows   = array_values(
			array_filter(
				$rows,
				static function ( $row ) use ( $oldest ) {
					return $row['time'] >= $oldest;
				}
			)
		);
		if ( count( $rows ) > self::MAX_ROWS ) {
			usort(
				$rows,
				static function ( $a, $b ) {
					return $a['time'] <=> $b['time'];
				}
			);
			$rows = array_slice( $rows, -self::MAX_ROWS );
		}
		update_option( self::OPTION, $rows, false );
	}

	/**
	 * The stored rows, oldest first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function all(): array {
		$rows = get_option( self::OPTION, array() );
		return is_array( $rows ) ? array_values( $rows ) : array();
	}
}

<?php
/**
 * The job site CSV file: writing and reading (SPEC §8 F9).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal;

/**
 * UTF-8, comma-separated, one header row. Writes no id, customer id or order data.
 * A cell a spreadsheet would run as a formula gets one leading apostrophe on write; read takes it off again.
 */
final class SiteCsv {

	/**
	 * The columns, in file order.
	 */
	const COLUMNS = array( 'name', 'reference', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'status' );

	/**
	 * First characters a spreadsheet treats as the start of a formula (or hides as whitespace).
	 */
	const GUARDED = array( '=', '+', '-', '@', "\t", "\r" );

	/**
	 * The file's contents for these job sites: the header row, then one row each.
	 *
	 * @param array<int,array<string,mixed>> $sites Job sites, as SiteRepository returns them.
	 */
	public static function write( array $sites ): string {
		$stream = fopen( 'php://memory', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- An in-memory stream, not a file.
		if ( false === $stream ) {
			return '';
		}
		// An empty escape character: PHP's own escape rules are not CSV's, and the default is deprecated in PHP 8.4.
		fputcsv( $stream, self::COLUMNS, ',', '"', '' );
		foreach ( $sites as $site ) {
			$row = array();
			foreach ( self::COLUMNS as $column ) {
				$row[] = self::guard( isset( $site[ $column ] ) && is_scalar( $site[ $column ] ) ? (string) $site[ $column ] : '' );
			}
			fputcsv( $stream, $row, ',', '"', '' );
		}
		rewind( $stream );
		$contents = (string) stream_get_contents( $stream );
		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- An in-memory stream.
		return $contents;
	}

	/**
	 * Read a file's contents.
	 *
	 * @param string $contents The file.
	 * @return array{header: array<int,string>, rows: array<int,array<string,string>>} The header names, and each
	 *         row keyed by them. Unknown columns are returned untouched; blank lines are skipped.
	 */
	public static function read( string $contents ): array {
		$result = array(
			'header' => array(),
			'rows'   => array(),
		);
		if ( str_starts_with( $contents, "\xEF\xBB\xBF" ) ) {
			$contents = substr( $contents, 3 );
		}
		$stream = fopen( 'php://memory', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- An in-memory stream, not a file.
		if ( false === $stream ) {
			return $result;
		}
		fwrite( $stream, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- An in-memory stream.
		rewind( $stream );
		$cells = fgetcsv( $stream, 0, ',', '"', '' );
		for ( ; false !== $cells; $cells = fgetcsv( $stream, 0, ',', '"', '' ) ) {
			if ( array( null ) === $cells ) {
				continue;
			}
			if ( ! $result['header'] ) {
				$result['header'] = array_map( static fn( $name ) => strtolower( trim( (string) $name ) ), $cells );
				continue;
			}
			$row = array();
			foreach ( $result['header'] as $i => $name ) {
				$row[ $name ] = self::unguard( (string) ( $cells[ $i ] ?? '' ) );
			}
			$result['rows'][] = $row;
		}
		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- An in-memory stream.
		return $result;
	}

	/**
	 * Put one apostrophe before a cell that starts with a formula character.
	 *
	 * @param string $cell The cell.
	 */
	private static function guard( string $cell ): string {
		return '' !== $cell && in_array( $cell[0], self::GUARDED, true ) ? "'" . $cell : $cell;
	}

	/**
	 * Take off the apostrophe guard() added: only before a guarded character.
	 *
	 * @param string $cell The cell.
	 */
	private static function unguard( string $cell ): string {
		return strlen( $cell ) > 1 && "'" === $cell[0] && in_array( $cell[1], self::GUARDED, true ) ? substr( $cell, 1 ) : $cell;
	}
}

<?php
/**
 * Test-only portal lab (SPEC §12, factory#292): a deliberately naive page cache. tests/ never ships.
 *
 * A spec copies this file into wp-content/mu-plugins/perfportal-lab.php (tests/e2e/utils/portal-lab.ts) and removes it after.
 *
 * - A front-end GET whose URL (scheme, host, path, query; cookies ignored) has a stored copy is answered from it,
 *   with `X-Portal-Lab-Cache: hit`.
 * - Any other response is stored, unless it is not a 200, DONOTCACHEPAGE is defined or its Cache-Control has no-store
 *   or private. wp-admin, wp-login.php and the REST API are left out, so the specs can still log in and seed.
 * - Every response carries `X-Portal-Lab-Ours: 1` when our Http\NoCache sent its headers, `0` when not.
 * - WooCommerce's own no-cache handling (WC_Cache_Helper::prevent_caching, on wp_headers) is unhooked, so a portal
 *   page that lacks our headers is stored, and the cache spec fails.
 *
 * @package Performant\CustomerPortal
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.Security, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

/**
 * Where the stored copies live.
 */
function perfportal_lab_dir(): string {
	return WP_CONTENT_DIR . '/uploads/perfportal-lab-cache';
}

/**
 * Whether this request is a front-end GET the lab may cache.
 */
function perfportal_lab_cacheable_request(): bool {
	$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';
	if ( 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || '' === $uri ) {
		return false;
	}
	return ! preg_match( '#/wp-(admin|login\.php|cron\.php)|/wp-json|[?&]rest_route=#', $uri );
}

/**
 * The storage file for this URL.
 */
function perfportal_lab_file(): string {
	$scheme = ( ! empty( $_SERVER['HTTPS'] ) && 'off' !== $_SERVER['HTTPS'] ) ? 'https' : 'http';
	$url    = $scheme . '://' . ( $_SERVER['HTTP_HOST'] ?? '' ) . ( $_SERVER['REQUEST_URI'] ?? '' );
	return perfportal_lab_dir() . '/' . md5( $url );
}

/**
 * Output buffer callback: mark the response, then store it unless it must not be kept.
 *
 * @param string $body The page.
 */
function perfportal_lab_finish( string $body ): string {
	$ours = class_exists( '\Performant\CustomerPortal\Http\NoCache' ) && \Performant\CustomerPortal\Http\NoCache::sent();
	header( 'X-Portal-Lab-Ours: ' . ( $ours ? '1' : '0' ) );
	$cache_control = '';
	foreach ( headers_list() as $line ) {
		if ( 0 === stripos( $line, 'Cache-Control:' ) ) {
			$cache_control .= $line;
		}
	}
	$status = (int) http_response_code();
	$keep   = 200 === $status && ! defined( 'DONOTCACHEPAGE' ) && ! preg_match( '/no-store|private/i', $cache_control );
	$stored = false;
	if ( $keep && '' !== $body ) {
		wp_mkdir_p( perfportal_lab_dir() );
		$stored = false !== file_put_contents( perfportal_lab_file(), $body );
	}
	// Why the response was or was not kept, for a failing spec's message.
	header( 'X-Portal-Lab-Stored: ' . ( $stored ? 'yes' : 'no' ) . " status=$status donotcache=" . ( defined( 'DONOTCACHEPAGE' ) ? '1' : '0' ) . ' cc=' . trim( $cache_control ) );
	return $body;
}

add_action(
	'muplugins_loaded',
	static function () {
		if ( ! perfportal_lab_cacheable_request() ) {
			return;
		}
		$file = perfportal_lab_file();
		if ( is_file( $file ) ) {
			header( 'Content-Type: text/html; charset=UTF-8' );
			header( 'X-Portal-Lab-Cache: hit' );
			readfile( $file );
			exit;
		}
		ob_start( 'perfportal_lab_finish' );
	},
	0
);

$perfportal_lab_unhook = static function () {
	remove_filter( 'wp_headers', array( 'WC_Cache_Helper', 'prevent_caching' ), 5 );
};
add_action( 'init', $perfportal_lab_unhook, 999 );
add_action( 'wp', $perfportal_lab_unhook, 0 );

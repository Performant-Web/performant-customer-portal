<?php
/**
 * Test-only: the leftover scan of QUALITY §3.1 for tests/e2e/org/lifecycle.spec.ts. Run with
 * `wp eval-file <this file>`, with the plugin inactive or uninstalled: it uses no plugin code.
 *
 * Prints a JSON list of what still carries our prefix, each as `<where>:<name>`: options and network
 * options, user and post meta keys, cron hooks on any site, Action Scheduler groups, tables, and an
 * uploads folder.
 *
 * @package Performant\CustomerPortal
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.NamingConventions.PrefixAllGlobals -- a test-only scan.

global $wpdb;
$perfportal_like  = '%' . $wpdb->esc_like( 'perfportal' ) . '%';
$perfportal_found = array();
$perfportal_scan  = static function ( string $where, string $sql ) use ( $wpdb, &$perfportal_found ) {
	foreach ( (array) $wpdb->get_col( $sql ) as $name ) {
		$perfportal_found[] = $where . ':' . $name;
	}
};

$perfportal_sites = is_multisite() ? get_sites(
	array(
		'fields' => 'ids',
		'number' => 0,
	)
) : array( get_current_blog_id() );
foreach ( $perfportal_sites as $perfportal_site ) {
	if ( is_multisite() ) {
		switch_to_blog( (int) $perfportal_site );
	}
	$perfportal_scan( 'option', $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $perfportal_like ) );
	$perfportal_scan( 'postmeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $perfportal_like ) );
	wp_cache_delete( 'cron', 'options' );
	foreach ( (array) _get_cron_array() as $perfportal_hooks ) {
		foreach ( array_keys( (array) $perfportal_hooks ) as $perfportal_hook ) {
			if ( false !== strpos( (string) $perfportal_hook, 'perfportal' ) ) {
				$perfportal_found[] = 'cron:' . $perfportal_hook;
			}
		}
	}
	// Tables named with this site's prefix: the database also holds other installs' (Plugin Check's `wp_pc_`).
	$perfportal_scan( 'table', $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'perfportal' ) . '%' ) );
	$perfportal_groups = $wpdb->prefix . 'actionscheduler_groups';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $perfportal_groups ) ) ) ) {
		$perfportal_scan( 'actionscheduler_group', $wpdb->prepare( "SELECT slug FROM {$perfportal_groups} WHERE slug LIKE %s", $perfportal_like ) );
	}
	if ( is_multisite() ) {
		restore_current_blog();
	}
}
if ( is_multisite() ) {
	$perfportal_scan( 'sitemeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $perfportal_like ) );
}
$perfportal_scan( 'usermeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $perfportal_like ) );
foreach ( (array) glob( wp_upload_dir( null, false )['basedir'] . '/*perfportal*' ) as $perfportal_path ) {
	$perfportal_found[] = 'uploads:' . basename( (string) $perfportal_path );
}

$perfportal_found = array_values( array_unique( $perfportal_found ) );
sort( $perfportal_found );
echo wp_json_encode( $perfportal_found );

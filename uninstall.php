<?php
/**
 * Uninstall: each site's tables and options, unless its "Keep data" is on (SPEC §9, §14).
 *
 * @package Performant\CustomerPortal
 */

// This file must parse on old PHP, as the bootstrap does: no PHP 8 syntax here.

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/src/Requirements.php';

// The plugin never ran on this server, so it stored nothing.
if ( ! Performant\CustomerPortal\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\CustomerPortal\Autoloader::register( __DIR__ . '/src' );

Performant\CustomerPortal\Lifecycle::uninstall();

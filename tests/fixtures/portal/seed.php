<?php
/**
 * For `wp eval-file`: `seed` (the default) makes the portal fixture and prints its ids as JSON; `clear` removes it.
 *
 * @package Performant\CustomerPortal
 */

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON for a test script.

use Performant\CustomerPortal\Tests\PortalFixture;

require_once __DIR__ . '/PortalFixture.php';

if ( in_array( 'clear', $args ?? array(), true ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
	PortalFixture::destroy();
	echo wp_json_encode( new stdClass() );
	return;
}
echo wp_json_encode( PortalFixture::create() );

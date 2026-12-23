<?php
/**
 * No-cache headers and DONOTCACHEPAGE on the pages that show a customer's job sites (SPEC §6 Must never 2).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Http;

use Performant\CustomerPortal\Account\Endpoint;
use Performant\CustomerPortal\Settings;

/**
 * Decides on template_redirect, before any output, whether this response is a portal page, and sends the headers if so.
 */
final class NoCache {

	/**
	 * Whether send() has run in this request.
	 *
	 * @var bool
	 */
	private static bool $sent = false;

	/**
	 * Hook in before Account\Endpoint::resolve() (priority 5), so the headers go out with every status.
	 */
	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'maybe_send' ), 1 );
	}

	/**
	 * Send the headers when this request is a portal page.
	 */
	public static function maybe_send(): void {
		if ( self::applies() ) {
			self::send();
		}
	}

	/**
	 * Whether this request is a page that shows a logged-in customer's job sites.
	 *
	 * Reads no database rows: the settings are autoloaded and the rest is the request itself. It does not look at
	 * whether the customer has job sites, since the page's content is not known yet (SPEC §6 Must never 2).
	 */
	public static function applies(): bool {
		if ( ! is_user_logged_in() || ! Settings::enabled_for_user( get_current_user_id() ) ) {
			return false;
		}
		if ( ! function_exists( 'is_wc_endpoint_url' ) ) {
			return false;
		}
		if ( is_wc_endpoint_url( Endpoint::KEY ) || is_wc_endpoint_url( 'orders' ) || is_wc_endpoint_url( 'view-order' ) ) {
			return true;
		}
		return function_exists( 'is_checkout' ) && is_checkout() && Settings::checkout();
	}

	/**
	 * Send WordPress's no-cache headers and define DONOTCACHEPAGE, once per request.
	 */
	public static function send(): void {
		if ( self::$sent ) {
			return;
		}
		self::$sent = true;
		nocache_headers();
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- The name page caches read.
		}
	}

	/**
	 * Whether send() has run in this request. The portal lab reads it for its response header.
	 */
	public static function sent(): bool {
		return self::$sent;
	}
}

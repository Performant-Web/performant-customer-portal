<?php
/**
 * The Job sites endpoint in My Account: query var, menu item, routes and 404s (SPEC §8 F1, F6).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Account;

use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\Settings;
use Performant\CustomerPortal\SiteRepository;

/**
 * Registers the endpoint and resolves each request into a view before any output.
 */
final class Endpoint {

	const KEY = 'perfportal-job-sites';

	/**
	 * The resolved route of this request, once resolve() has run.
	 *
	 * @var array<string,mixed>|null
	 */
	private static ?array $route = null;

	/**
	 * The slug add_query_var() registered for us. WooCommerce then makes it a public query var, and a later
	 * check must not take that for another page's.
	 *
	 * @var string|null
	 */
	private static ?string $registered_slug = null;

	/**
	 * Hook everything up.
	 */
	public static function register(): void {
		add_filter( 'woocommerce_get_query_vars', array( self::class, 'add_query_var' ), 20 );
		add_filter( 'woocommerce_account_menu_items', array( self::class, 'add_menu_item' ) );
		add_filter( 'woocommerce_endpoint_' . self::KEY . '_title', array( Settings::class, 'label' ) );
		add_action( 'template_redirect', array( self::class, 'resolve' ), 5 );
		add_action( 'woocommerce_account_' . self::KEY . '_endpoint', array( self::class, 'content' ) );
		add_action( 'load-plugins.php', array( self::class, 'maybe_flush' ) );
	}

	/**
	 * Map our key to the slug, unless the slug belongs to something else.
	 *
	 * @param array<string,string> $vars WooCommerce's query vars.
	 * @return array<string,string>
	 */
	public static function add_query_var( $vars ) {
		$vars = (array) $vars;
		if ( ! self::slug_in_use( Settings::slug(), $vars ) ) {
			$vars[ self::KEY ]     = Settings::slug();
			self::$registered_slug = Settings::slug();
		}
		return $vars;
	}

	/**
	 * Whether the slug equals another endpoint key or value, or a public WordPress query var.
	 *
	 * @param string                    $slug Slug to test.
	 * @param array<string,string>|null $vars WooCommerce's query vars; null reads them from WooCommerce.
	 */
	public static function slug_in_use( string $slug, ?array $vars = null ): bool {
		if ( null === $vars ) {
			$vars = function_exists( 'WC' ) && WC()->query ? WC()->query->get_query_vars() : array();
		}
		$ours = isset( $vars[ self::KEY ] ) || self::$registered_slug === $slug;
		unset( $vars[ self::KEY ] );
		if ( isset( $vars[ $slug ] ) || in_array( $slug, $vars, true ) ) {
			return true;
		}
		// WooCommerce makes every endpoint slug a public query var, ours included: once we are registered, it's ours.
		if ( $ours ) {
			return false;
		}
		global $wp;
		return $wp instanceof \WP && in_array( $slug, $wp->public_query_vars, true );
	}

	/**
	 * Whether the configured slug is refused because another page uses it.
	 */
	public static function collides(): bool {
		return self::slug_in_use( Settings::slug() );
	}

	/**
	 * Add the menu item right after Orders (SPEC §8 F1).
	 *
	 * @param array<string,string> $items My Account menu items.
	 * @return array<string,string>
	 */
	public static function add_menu_item( $items ) {
		$items = (array) $items;
		if ( ! Settings::enabled_for_user( get_current_user_id() ) || self::collides() ) {
			return $items;
		}
		$after = array_key_exists( 'orders', $items ) ? 'orders' : null;
		$out   = array();
		$added = false;
		foreach ( $items as $key => $label ) {
			if ( ! $added && null === $after && 'customer-logout' === $key ) {
				$out[ self::KEY ] = Settings::label();
				$added            = true;
			}
			$out[ $key ] = $label;
			if ( 'orders' === $key && null !== $after ) {
				$out[ self::KEY ] = Settings::label();
				$added            = true;
			}
		}
		if ( ! $added ) {
			$out[ self::KEY ] = Settings::label();
		}
		return $out;
	}

	/**
	 * Address of the endpoint, with a path below it and query args.
	 *
	 * @param string               $path Path such as new/, 7/ or 7/edit/.
	 * @param array<string,scalar> $args Query args.
	 */
	public static function url( string $path = '', array $args = array() ): string {
		$url = wc_get_account_endpoint_url( self::KEY ) . $path;
		return $args ? add_query_arg( $args, $url ) : $url;
	}

	/**
	 * Resolve the request into a view and set the HTTP status, before any output.
	 */
	public static function resolve(): void {
		if ( ! function_exists( 'is_wc_endpoint_url' ) || ! is_wc_endpoint_url( self::KEY ) ) {
			return;
		}
		global $wp, $wp_query;
		$value = isset( $wp->query_vars[ self::KEY ] ) ? (string) $wp->query_vars[ self::KEY ] : '';
		// phpcs:ignore WordPress.Security.NonceVerification -- Read-only view selection.
		self::$route = self::route( $value, wp_unslash( $_GET ) );
		if ( 404 === self::$route['status'] ) {
			if ( 'refused' === self::$route['view'] ) {
				$wp_query->set_404();
			}
			status_header( 404 );
		}
	}

	/**
	 * Decide the view for an endpoint value and the query string. No output, no status.
	 *
	 * @param string              $value Endpoint value, e.g. '', new, 7, 7/edit.
	 * @param array<string,mixed> $get   The query string.
	 * @return array<string,mixed> view, status, and page or site where they apply.
	 */
	public static function route( string $value, array $get = array() ): array {
		$user_id = get_current_user_id();
		if ( $user_id < 1 ) {
			return array(
				'view'   => 'logged-out',
				'status' => 200,
			);
		}
		if ( ! Settings::enabled_for_user( $user_id ) ) {
			return array(
				'view'   => 'refused',
				'status' => 404,
			);
		}
		if ( ! Lifecycle::ready() ) {
			return array(
				'view'   => 'unavailable',
				'status' => 200,
			);
		}
		$value = trim( $value, '/' );
		if ( '' === $value ) {
			$archived = isset( $get['view'] ) && 'archived' === $get['view'];
			return array(
				'view'   => $archived ? 'archived' : 'list',
				'page'   => max( 1, (int) ( $get['sites-page'] ?? 1 ) ),
				'status' => 200,
			);
		}
		if ( 'new' === $value ) {
			return array(
				'view'   => 'new',
				'status' => 200,
			);
		}
		if ( 'import' === $value ) {
			return array(
				'view'   => 'import',
				'status' => 200,
			);
		}
		if ( preg_match( '#^([1-9][0-9]*)(/edit)?$#', $value, $m ) ) {
			$site = SiteRepository::find_for_customer( (int) $m[1], $user_id );
			if ( null === $site ) {
				return array(
					'view'   => 'site-not-found',
					'status' => 404,
				);
			}
			return array(
				'view'        => empty( $m[2] ) ? 'site' : 'edit',
				'site'        => $site,
				'orders_page' => max( 1, (int) ( $get['orders-page'] ?? 1 ) ),
				'status'      => 200,
			);
		}
		return array(
			'view'   => 'not-found',
			'status' => 404,
		);
	}

	/**
	 * Use a route without resolving a request (tests, and SiteForms when it re-shows a form).
	 *
	 * @param array<string,mixed>|null $route The route.
	 */
	public static function set_route( ?array $route ): void {
		self::$route = $route;
	}

	/**
	 * The route of this request, for the page that draws it.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function current_route(): ?array {
		return self::$route;
	}

	/**
	 * Print the texts this class owns and hand the other views to SitesPage and SiteOrdersPage.
	 */
	public static function content(): void {
		$route = self::$route ?? array();
		$view  = $route['view'] ?? '';
		if ( in_array( $view, array( 'list', 'archived' ), true ) ) {
			SitesPage::render_list( $route );
			return;
		}
		if ( 'import' === $view ) {
			SitesPage::render_import();
			return;
		}
		if ( 'new' === $view || ( 'edit' === $view && 'active' === ( $route['site']['status'] ?? '' ) ) ) {
			SitesPage::render_form( $route );
			return;
		}
		if ( 'site' === $view || 'edit' === $view ) {
			$notice = 'edit' === $view ? __( 'Restore it to edit it.', 'performant-customer-portal-for-woocommerce' ) : '';
			SiteOrdersPage::render( $route, $notice );
			return;
		}
		$back = '<a href="' . esc_url( self::url() ) . '" class="button wc-forward">' . esc_html__( 'Back to job sites', 'performant-customer-portal-for-woocommerce' ) . '</a> ';
		if ( 'not-found' === $view ) {
			wc_print_notice( $back . esc_html__( 'Page not found.', 'performant-customer-portal-for-woocommerce' ), 'error' );
		} elseif ( 'site-not-found' === $view ) {
			wc_print_notice( $back . esc_html__( 'Job site not found.', 'performant-customer-portal-for-woocommerce' ), 'error' );
		} elseif ( 'unavailable' === $view ) {
			wc_print_notice( esc_html__( "Job sites aren't available right now. Please try again later.", 'performant-customer-portal-for-woocommerce' ), 'error' );
		}
	}

	/**
	 * Flush the rewrite rules once when the lifecycle asked for it (SPEC §14).
	 */
	public static function maybe_flush(): void {
		if ( ! empty( Lifecycle::state()['flush_rewrite'] ) ) {
			flush_rewrite_rules( false );
			Lifecycle::set_state( 'flush_rewrite', null );
		}
	}
}

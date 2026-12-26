<?php
/**
 * The "Job site" filter on WooCommerce → Orders, for both order storages (SPEC §8 F10).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Admin;

use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\SiteRepository;

/**
 * Draws the box and the chip, and joins the links table onto the list's own query (§15 question 6).
 */
final class OrdersFilter {

	const PARAM  = 'perfportal_site';
	const MARKER = 'perfportal_site_filter';
	const MAX    = 20;

	/**
	 * The resolved filter for this request; null until first asked.
	 *
	 * @var array{text:string,sites:array<int,array{id:int,customer_id:int,name:string,reference:string}>,state:string}|null
	 */
	private static ?array $resolved = null;

	/**
	 * Hook the box, the marker on the list's query and the join, on both storages.
	 */
	public static function register(): void {
		add_action( 'woocommerce_order_list_table_restrict_manage_orders', array( self::class, 'render_hpos_box' ), 10, 2 );
		add_action( 'restrict_manage_posts', array( self::class, 'render_posts_box' ), 10, 2 );
		add_filter( 'woocommerce_shop_order_list_table_prepare_items_query_args', array( self::class, 'mark_hpos_args' ) );
		add_filter( 'request', array( self::class, 'mark_posts_request' ), 20 );
		add_filter( 'woocommerce_orders_table_query_clauses', array( self::class, 'hpos_clauses' ), 10, 3 );
		add_filter( 'posts_clauses', array( self::class, 'posts_clauses' ), 10, 2 );
	}

	/**
	 * Forget the resolved filter (tests, and a second list in one request).
	 */
	public static function reset(): void {
		self::$resolved = null;
	}

	/**
	 * The filter for this request, or null when it does not apply: no parameter, the tables missing, or a user
	 * without edit_shop_orders. Runs our one query the first time it applies.
	 *
	 * @return array{text:string,sites:array<int,array{id:int,customer_id:int,name:string,reference:string}>,state:string}|null
	 */
	public static function current(): ?array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A read-only list filter, like WooCommerce's own.
		$text = isset( $_GET[ self::PARAM ] ) ? trim( sanitize_text_field( wp_unslash( (string) $_GET[ self::PARAM ] ) ) ) : '';
		if ( '' === $text || ! is_admin() || ! Lifecycle::ready() || ! current_user_can( 'edit_shop_orders' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
			return null;
		}
		if ( null === self::$resolved || self::$resolved['text'] !== $text ) {
			$sites          = SiteRepository::match_for_staff( $text, self::MAX + 1 );
			$state          = ! $sites ? 'none' : ( count( $sites ) > self::MAX ? 'many' : 'ok' );
			self::$resolved = array(
				'text'  => $text,
				'sites' => 'ok' === $state ? $sites : array(),
				'state' => $state,
			);
		}
		return self::$resolved;
	}

	/**
	 * HPOS: the box, above the list.
	 *
	 * @param string $order_type The order type.
	 * @param string $which      'top' or 'bottom'.
	 */
	public static function render_hpos_box( $order_type, $which ): void {
		if ( 'shop_order' === $order_type && 'top' === $which ) {
			self::render_box();
		}
	}

	/**
	 * Posts storage: the box, above the list.
	 *
	 * @param string $post_type The post type.
	 * @param string $which     'top' or 'bottom'.
	 */
	public static function render_posts_box( $post_type, $which = 'top' ): void {
		if ( 'shop_order' === $post_type && 'top' === $which ) {
			self::render_box();
		}
	}

	/**
	 * The text box, then the chip and the empty-state text when a filter applies.
	 */
	public static function render_box(): void {
		if ( ! Lifecycle::ready() || ! current_user_can( 'edit_shop_orders' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
			return;
		}
		$filter = self::current();
		printf(
			'<label class="screen-reader-text" for="perfportal-site-filter">%1$s</label><input type="search" id="perfportal-site-filter" name="%2$s" value="%3$s" placeholder="%1$s" />',
			esc_html__( 'Job site', 'performant-customer-portal-for-woocommerce' ),
			esc_attr( self::PARAM ),
			esc_attr( $filter ? $filter['text'] : '' )
		);
		if ( $filter ) {
			self::render_chip( $filter );
		}
	}

	/**
	 * "Job site: <label> ✕", and the text for no match or too many.
	 *
	 * @param array{text:string,sites:array<int,array{id:int,customer_id:int,name:string,reference:string}>,state:string} $filter The filter.
	 */
	private static function render_chip( array $filter ): void {
		$label = $filter['text'];
		if ( 'ok' === $filter['state'] && preg_match( '/^#\d+$/', $label ) ) {
			$site  = $filter['sites'][0];
			$label = (string) apply_filters( 'perfportal_site_label', $site['name'], $site, 'orders' );
		}
		$clear = remove_query_arg( array( self::PARAM, 'paged' ) );
		/* translators: %s: the job site filter's label */
		printf( '<span class="perfportal-chip">' . esc_html__( 'Job site: %s', 'performant-customer-portal-for-woocommerce' ) . ' <a href="%s" aria-label="%s">✕</a></span>', esc_html( $label ), esc_url( $clear ), esc_attr__( 'Clear the job site filter', 'performant-customer-portal-for-woocommerce' ) );
		if ( 'none' === $filter['state'] ) {
			/* translators: %s: the typed text */
			printf( '<p>' . esc_html__( 'No job site matches “%s”.', 'performant-customer-portal-for-woocommerce' ) . '</p>', esc_html( $filter['text'] ) );
		} elseif ( 'many' === $filter['state'] ) {
			/* translators: %s: the typed text */
			printf( '<p>' . esc_html__( 'More than 20 job sites match “%s”. Type more of the name.', 'performant-customer-portal-for-woocommerce' ) . '</p>', esc_html( $filter['text'] ) );
		}
	}

	/**
	 * HPOS: mark the list's own query, so the join touches nothing else on the screen.
	 *
	 * @param array<string,mixed> $args The list's order query args.
	 * @return array<string,mixed>
	 */
	public static function mark_hpos_args( $args ): array {
		$args = (array) $args;
		if ( null !== self::current() ) {
			$args[ self::MARKER ] = true;
		}
		return $args;
	}

	/**
	 * Posts storage: mark the list's main query (edit.php?post_type=shop_order).
	 *
	 * @param array<string,mixed> $vars The request's query vars.
	 * @return array<string,mixed>
	 */
	public static function mark_posts_request( $vars ): array {
		global $pagenow;
		$vars = (array) $vars;
		if ( 'edit.php' === $pagenow && 'shop_order' === ( $vars['post_type'] ?? '' ) && null !== self::current() ) {
			$vars[ self::MARKER ] = true;
		}
		return $vars;
	}

	/**
	 * HPOS: the join on the list's query.
	 *
	 * @param array<string,string> $clauses The query's clauses.
	 * @param object               $query   The OrdersTableQuery.
	 * @param array<string,mixed>  $args    The query args.
	 * @return array<string,string>
	 */
	public static function hpos_clauses( $clauses, $query, $args ): array {
		$clauses = (array) $clauses;
		$filter  = empty( $args[ self::MARKER ] ) ? null : self::current();
		if ( null === $filter ) {
			return $clauses;
		}
		$orders = method_exists( $query, 'get_table_name' ) ? $query->get_table_name( 'orders' ) : '';
		if ( '' === trim( (string) ( $clauses['where'] ?? '' ) ) ) {
			$clauses['where'] = '1 = 1'; // HPOS's WHERE has no leading AND.
		}
		return self::join( $clauses, "`{$orders}`.id", "`{$orders}`.customer_id", '', $filter );
	}

	/**
	 * Posts storage: the join on the list's main query.
	 *
	 * @param array<string,string> $clauses The query's clauses.
	 * @param mixed                $query   The query (a WP_Query).
	 * @return array<string,string>
	 */
	public static function posts_clauses( $clauses, $query ): array {
		$clauses = (array) $clauses;
		$filter  = $query instanceof \WP_Query && $query->get( self::MARKER ) ? self::current() : null;
		if ( null === $filter ) {
			return $clauses;
		}
		global $wpdb;
		$customer = 'CAST(perfportal_cu.meta_value AS UNSIGNED)';
		$extra    = " INNER JOIN `{$wpdb->postmeta}` AS perfportal_cu ON perfportal_cu.post_id = `{$wpdb->posts}`.ID AND perfportal_cu.meta_key = '_customer_user'";
		return self::join( $clauses, "`{$wpdb->posts}`.ID", $customer, $extra, $filter );
	}

	/**
	 * Join the links table: the link's (job site, customer) pair is a matched job site's, and the link's customer
	 * is the order's (the three-way check, SPEC §9). No match, or too many: nothing.
	 *
	 * @param array<string,string>                                                                                        $clauses  The clauses.
	 * @param string                                                                                                      $order_id The order id column.
	 * @param string                                                                                                      $customer The order's customer column.
	 * @param string                                                                                                      $extra    A join the customer column needs.
	 * @param array{text:string,sites:array<int,array{id:int,customer_id:int,name:string,reference:string}>,state:string} $filter   The filter.
	 * @return array<string,string>
	 */
	private static function join( array $clauses, string $order_id, string $customer, string $extra, array $filter ): array {
		if ( 'ok' !== $filter['state'] ) {
			$clauses['where'] = self::and_where( $clauses, '1 = 0' );
			return $clauses;
		}
		$pairs = array();
		foreach ( $filter['sites'] as $site ) {
			$pairs[] = sprintf( '(%d,%d)', $site['id'], $site['customer_id'] );
		}
		$links            = Lifecycle::links_table();
		$clauses['join']  = ( $clauses['join'] ?? '' ) . $extra . " INNER JOIN `{$links}` AS perfportal_l ON perfportal_l.order_id = {$order_id} AND (perfportal_l.site_id, perfportal_l.customer_id) IN (" . implode( ',', $pairs ) . ')';
		$clauses['where'] = self::and_where( $clauses, "perfportal_l.customer_id = {$customer}" );
		return $clauses;
	}

	/**
	 * The WHERE clause with one more condition (HPOS's clause has no leading AND; the posts one does).
	 *
	 * @param array<string,string> $clauses   The clauses.
	 * @param string               $condition The condition.
	 */
	private static function and_where( array $clauses, string $condition ): string {
		$where = trim( (string) ( $clauses['where'] ?? '' ) );
		return '' === $where ? ' AND ' . $condition : $where . ' AND ' . $condition;
	}
}

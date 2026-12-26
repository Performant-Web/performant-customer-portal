<?php
/**
 * The "Job site" box on the order screen, for both order storages (SPEC §8 F4).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Admin;

use Performant\CustomerPortal\OrderLinks;
use Performant\CustomerPortal\SiteRepository;

/**
 * Shows the order customer's job sites and rewrites the link when staff choose another one.
 */
final class OrderScreen {

	const NONCE  = 'perfportal_order_site';
	const COLUMN = 'perfportal_job_site';

	/**
	 * WooCommerce's own order save is at 10 to 50 (its tracking at 51); ours runs after it, so the customer is the saved one.
	 */
	const SAVE_PRIORITY = 60;

	/**
	 * Hook the box and the save.
	 */
	public static function register(): void {
		add_action( 'add_meta_boxes', array( self::class, 'add_box' ) );
		add_action( 'woocommerce_process_shop_order_meta', array( self::class, 'save' ), self::SAVE_PRIORITY, 1 );
		// Both storages' hooks: WooCommerce runs only the pair for the screen it is drawing.
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( self::class, 'add_column' ) );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( self::class, 'render_cell' ), 10, 2 );
		add_filter( 'manage_edit-shop_order_columns', array( self::class, 'add_column' ) );
		add_action( 'manage_shop_order_posts_custom_column', array( self::class, 'render_cell' ), 10, 2 );
	}

	/**
	 * Put the Job site column right after WooCommerce's "Ship to" column, or last when that column is absent.
	 *
	 * @param array<string,string> $columns The list's columns, by id.
	 * @return array<string,string>
	 */
	public static function add_column( $columns ): array {
		$columns = (array) $columns;
		$job     = array( self::COLUMN => __( 'Job site', 'performant-customer-portal-for-woocommerce' ) );
		$at      = array_search( 'shipping_address', array_keys( $columns ), true );
		if ( false === $at ) {
			return $columns + $job;
		}
		return array_slice( $columns, 0, $at + 1, true ) + $job + array_slice( $columns, $at + 1, null, true );
	}

	/**
	 * Print one order's job site name, or a dash.
	 *
	 * @param string                    $column The column id.
	 * @param \WC_Order|int|string|null $item   The order (HPOS) or its post id (posts storage).
	 */
	public static function render_cell( $column, $item ): void {
		if ( self::COLUMN !== $column ) {
			return;
		}
		$order = $item instanceof \WC_Order ? $item : wc_get_order( (int) $item );
		$site  = $order instanceof \WC_Order ? perfportal_get_order_site( $order->get_id() ) : null;
		if ( null === $site ) {
			echo '—';
			return;
		}
		echo esc_html( (string) apply_filters( 'perfportal_site_label', (string) $site['name'], $site, 'orders' ) );
	}

	/**
	 * The screen id WooCommerce uses for orders (HPOS recipe book).
	 */
	public static function screen_id(): string {
		// @phpstan-ignore class.notFound
		$hpos = wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class )->custom_orders_table_usage_is_enabled();
		return $hpos ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
	}

	/**
	 * Add the side box.
	 */
	public static function add_box(): void {
		if ( ! function_exists( 'wc_get_container' ) ) {
			return;
		}
		add_meta_box( 'perfportal-job-site', __( 'Job site', 'performant-customer-portal-for-woocommerce' ), array( self::class, 'render' ), self::screen_id(), 'side' );
	}

	/**
	 * Draw the box.
	 *
	 * @param \WP_Post|\WC_Order $screen_object The post or the order the screen is editing.
	 */
	public static function render( $screen_object ): void {
		$order = wc_get_order( $screen_object instanceof \WP_Post ? $screen_object->ID : $screen_object );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$customer = (int) $order->get_customer_id();
		if ( $customer < 1 ) {
			$text = 'auto-draft' === $order->get_status()
				? __( 'Save the order with its customer first, then choose a job site.', 'performant-customer-portal-for-woocommerce' )
				: __( "Guest orders can't have a job site.", 'performant-customer-portal-for-woocommerce' );
			echo '<p>' . esc_html( $text ) . '</p>';
			return;
		}
		$linked   = perfportal_get_order_site( $order->get_id() );
		$selected = $linked ? (int) $linked['id'] : 0;
		wp_nonce_field( self::NONCE, self::NONCE, false );
		echo '<input type="hidden" name="perfportal_site_was" value="' . esc_attr( (string) $selected ) . '" />';
		echo '<select name="perfportal_site_id" style="width:100%">';
		echo '<option value="0">' . esc_html__( 'No job site', 'performant-customer-portal-for-woocommerce' ) . '</option>';
		foreach ( SiteRepository::all_for_customer( $customer ) as $site ) {
			$label = (string) apply_filters( 'perfportal_site_label', (string) $site['name'], $site, 'admin' );
			if ( 'archived' === $site['status'] ) {
				$label .= __( ' (archived)', 'performant-customer-portal-for-woocommerce' );
			}
			printf( '<option value="%d"%s>%s</option>', (int) $site['id'], selected( $selected, (int) $site['id'], false ), esc_html( $label ) );
		}
		echo '</select>';
		if ( $selected > 0 ) {
			$list = 'shop_order' === self::screen_id() ? admin_url( 'edit.php?post_type=shop_order' ) : admin_url( 'admin.php?page=wc-orders' );
			printf( '<p><a href="%s">%s</a></p>', esc_url( add_query_arg( OrdersFilter::PARAM, rawurlencode( '#' . $selected ), $list ) ), esc_html__( "Show this job site's orders", 'performant-customer-portal-for-woocommerce' ) );
		}
		printf( '<p><a href="%s">%s</a></p>', esc_url( CustomerSites::url( $customer ) ), esc_html__( "Edit this customer's job sites", 'performant-customer-portal-for-woocommerce' ) );
	}

	/**
	 * Save the choice, when it differs from what the screen was drawn with.
	 *
	 * @param int $order_id Order id.
	 */
	public static function save( $order_id ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified on the next line.
		if ( ! isset( $_POST[ self::NONCE ], $_POST['perfportal_site_id'], $_POST['perfportal_site_was'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST[ self::NONCE ] ) ), self::NONCE ) || ! current_user_can( 'edit_shop_orders' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
			return;
		}
		$chosen = absint( wp_unslash( $_POST['perfportal_site_id'] ) );
		$was    = absint( wp_unslash( $_POST['perfportal_site_was'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( $chosen === $was ) {
			return;
		}
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		self::apply( $order, $chosen, $was );
	}

	/**
	 * Write the change and its note.
	 *
	 * @param \WC_Order $order  The order, reloaded.
	 * @param int       $chosen Chosen job site id, 0 for none.
	 * @param int       $was    The job site id linked when the screen was drawn.
	 */
	private static function apply( \WC_Order $order, int $chosen, int $was ): void {
		if ( 0 === $chosen ) {
			OrderLinks::unlink( $order->get_id() );
			// @phpstan-ignore method.notFound
			$order->add_order_note( __( 'Job site removed.', 'performant-customer-portal-for-woocommerce' ), 0, true );
			return;
		}
		$customer = (int) $order->get_customer_id();
		if ( $customer < 1 || ! SiteRepository::find_for_customer( $chosen, $customer ) ) {
			// @phpstan-ignore class.notFound
			\WC_Admin_Meta_Boxes::add_error( __( "That job site belongs to another customer, so the order's job site wasn't changed.", 'performant-customer-portal-for-woocommerce' ) );
			return;
		}
		OrderLinks::link( $order, $chosen, $customer );
		/* translators: %d: job site id */
		$set = __( 'Job site set to #%d.', 'performant-customer-portal-for-woocommerce' );
		/* translators: 1: old job site id, 2: new job site id */
		$changed = __( 'Job site changed from #%1$d to #%2$d.', 'performant-customer-portal-for-woocommerce' );
		// @phpstan-ignore method.notFound
		$order->add_order_note( $was > 0 ? sprintf( $changed, $was, $chosen ) : sprintf( $set, $chosen ), 0, true );
	}
}

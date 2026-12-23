<?php
/**
 * WooCommerce → Customer Portal: the status header and the settings form (SPEC §8 F6).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Admin;

use Performant\CustomerPortal\Account\Endpoint;
use Performant\CustomerPortal\Jobs\RepairJob;
use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\Settings;
use Performant\CustomerPortal\Status;

/**
 * One server-rendered screen; the form posts to admin-post.php. No script or style of ours.
 */
final class Screen {

	const PAGE   = 'performant-customer-portal';
	const ACTION = 'perfportal_settings';
	const CAP    = 'manage_woocommerce';
	const REPAIR = 'perfportal_repair';
	const CANCEL = 'perfportal_repair_cancel';

	/**
	 * Hook the menu and the save handler.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_menu' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
		add_action( 'admin_post_' . self::REPAIR, array( self::class, 'handle_repair' ) );
		add_action( 'admin_post_' . self::CANCEL, array( self::class, 'handle_cancel' ) );
	}

	/**
	 * The one submenu under WooCommerce.
	 */
	public static function add_menu(): void {
		$hook = add_submenu_page(
			'woocommerce',
			__( 'Customer Portal', 'performant-customer-portal-for-woocommerce' ),
			__( 'Customer Portal', 'performant-customer-portal-for-woocommerce' ),
			self::CAP,
			self::PAGE,
			array( self::class, 'render' )
		);
		if ( $hook ) {
			add_action( 'load-' . $hook, array( self::class, 'on_load' ) );
		}
	}

	/**
	 * Retry the tables on each visit while they are missing, and run a scheduled rewrite flush.
	 */
	public static function on_load(): void {
		if ( ! Lifecycle::ready() ) {
			Lifecycle::install();
		}
		Endpoint::maybe_flush();
	}

	/**
	 * The address of the screen.
	 *
	 * @param array<string,string> $args Extra query args.
	 */
	public static function url( array $args = array() ): string {
		return add_query_arg( $args, admin_url( 'admin.php?page=' . self::PAGE ) );
	}

	/**
	 * Save the form, then redirect back with a fixed notice code.
	 */
	public static function handle(): void {
		if ( ! current_user_can( self::CAP ) || ! wp_verify_nonce( isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '', self::ACTION ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'performant-customer-portal-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		$post = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification -- Verified above.
		wp_safe_redirect( self::url( array( 'perfportal_notice' => self::save( $post ) ) ) );
		exit;
	}

	/**
	 * Check and store the posted settings.
	 *
	 * @param array<string,mixed> $post Unslashed POST data.
	 * @return string The notice code: saved, bad_slug or slug_used.
	 */
	public static function save( array $post ): string {
		$clean = Settings::sanitize(
			array(
				'label'    => $post['label'] ?? '',
				'slug'     => $post['slug'] ?? '',
				'checkout' => ! empty( $post['checkout'] ),
				'emails'   => ! empty( $post['emails'] ),
			)
		);
		if ( is_wp_error( $clean ) ) {
			return 'bad_slug';
		}
		if ( Settings::slug() !== $clean['slug'] && Endpoint::slug_in_use( $clean['slug'] ) ) {
			set_transient( 'perfportal_refused_slug_' . get_current_user_id(), $clean['slug'], MINUTE_IN_SECONDS );
			return 'slug_used';
		}
		Settings::save( $clean, ! empty( $post['keep_data'] ) );
		return 'saved';
	}

	/**
	 * Start a repair, unless one is going; then back to the screen.
	 */
	public static function handle_repair(): void {
		self::guard( self::REPAIR );
		$started = RepairJob::start();
		self::back( $started ? array() : array( 'perfportal_notice' => 'repair_running' ) );
	}

	/**
	 * Cancel the repair; then back to the screen.
	 */
	public static function handle_cancel(): void {
		self::guard( self::CANCEL );
		RepairJob::cancel();
		self::back();
	}

	/**
	 * Refuse with 403 without the capability or the nonce.
	 *
	 * @param string $action The action and its nonce action.
	 */
	private static function guard( string $action ): void {
		if ( ! current_user_can( self::CAP ) || ! wp_verify_nonce( isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '', $action ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'performant-customer-portal-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Redirect to the screen (post/redirect/get).
	 *
	 * @param array<string,string> $args Query args.
	 */
	private static function back( array $args = array() ): void {
		wp_safe_redirect( self::url( $args ) );
		exit;
	}

	/**
	 * Print the screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'performant-customer-portal-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		$running = RepairJob::status()['running'];
		echo '<div class="wrap"><h1>' . esc_html__( 'Customer Portal', 'performant-customer-portal-for-woocommerce' ) . '</h1>';
		ScreenView::flash( self::refused_slug() );
		$line = Status::line();
		ScreenView::status( $line );
		ScreenView::form( Settings::get(), Settings::keep_data(), ! $running, $line );
		echo '</div>';
	}

	/**
	 * The slug that was refused, kept in a short-lived transient for this user (never read from the request).
	 */
	private static function refused_slug(): string {
		return (string) get_transient( 'perfportal_refused_slug_' . get_current_user_id() );
	}
}

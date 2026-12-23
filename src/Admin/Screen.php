<?php
/**
 * WooCommerce → Customer Portal: the status header and the settings form (SPEC §8 F6).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Admin;

use Performant\CustomerPortal\Account\Endpoint;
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

	/**
	 * Hook the menu and the save handler.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_menu' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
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
	 * Print the screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'performant-customer-portal-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Customer Portal', 'performant-customer-portal-for-woocommerce' ) . '</h1>';
		self::print_flash();
		self::print_status( Status::line() );
		self::print_form( Settings::get(), Settings::keep_data() );
		echo '</div>';
	}

	/**
	 * The result of the last save, from a fixed code.
	 */
	private static function print_flash(): void {
		$code = isset( $_GET['perfportal_notice'] ) ? sanitize_key( wp_unslash( $_GET['perfportal_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- A fixed code, never shown as typed.
		if ( 'saved' === $code ) {
			$text = __( 'Settings saved.', 'performant-customer-portal-for-woocommerce' );
			$kind = 'success';
		} elseif ( 'bad_slug' === $code ) {
			$text = __( 'Use lower-case letters, digits and hyphens for the address, up to 40 characters.', 'performant-customer-portal-for-woocommerce' );
			$kind = 'error';
		} elseif ( 'slug_used' === $code ) {
			$text = Status::slug_used_text( self::refused_slug() );
			$kind = 'error';
		} else {
			return;
		}
		printf( '<div class="notice notice-%s inline"><p>%s</p></div>', esc_attr( $kind ), esc_html( $text ) );
	}

	/**
	 * The slug that was refused, kept in a short-lived transient for this user (never read from the request).
	 */
	private static function refused_slug(): string {
		return (string) get_transient( 'perfportal_refused_slug_' . get_current_user_id() );
	}

	/**
	 * The status header.
	 *
	 * @param array{colour:string,text:string,link?:array{url:string,label:string}} $line The line.
	 */
	private static function print_status( array $line ): void {
		$kinds = array(
			'red'   => 'error',
			'amber' => 'warning',
			'green' => 'success',
			'grey'  => 'info',
		);
		echo '<div class="notice notice-' . esc_attr( $kinds[ $line['colour'] ] ?? 'info' ) . ' inline"><p>' . esc_html( $line['text'] );
		if ( isset( $line['link'] ) ) {
			echo ' <a href="' . esc_url( $line['link']['url'] ) . '">' . esc_html( $line['link']['label'] ) . '</a>';
		}
		echo '</p></div>';
	}

	/**
	 * The settings form and its foot.
	 *
	 * @param array{label:string,slug:string,checkout:bool,emails:bool} $s    Settings.
	 * @param bool                                                      $keep Keep data.
	 */
	private static function print_form( array $s, bool $keep ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		wp_nonce_field( self::ACTION );
		echo '<table class="form-table" role="presentation"><tbody>';
		self::text_row( 'label', __( 'Menu label in My account', 'performant-customer-portal-for-woocommerce' ), $s['label'], '' );
		self::text_row( 'slug', __( 'Address in My account', 'performant-customer-portal-for-woocommerce' ), $s['slug'], __( 'Lower-case letters, digits and hyphens.', 'performant-customer-portal-for-woocommerce' ) );
		self::check_row( 'checkout', __( 'Offer job sites at checkout', 'performant-customer-portal-for-woocommerce' ), $s['checkout'], '' );
		self::check_row( 'emails', __( 'Show the job site in order emails', 'performant-customer-portal-for-woocommerce' ), $s['emails'], '' );
		echo '</tbody></table><hr><table class="form-table" role="presentation"><tbody>';
		self::check_row( 'keep_data', __( 'Keep data when the plugin is deleted', 'performant-customer-portal-for-woocommerce' ), $keep, __( 'Job sites and their order links stay in the database after the plugin is deleted.', 'performant-customer-portal-for-woocommerce' ) );
		echo '</tbody></table>';
		submit_button( __( 'Save changes', 'performant-customer-portal-for-woocommerce' ) );
		echo '</form>';
	}

	/**
	 * A text field row.
	 *
	 * @param string $name  Field name.
	 * @param string $label Label.
	 * @param string $value Value.
	 * @param string $help  Help text.
	 */
	private static function text_row( string $name, string $label, string $value, string $help ): void {
		echo '<tr><th scope="row"><label for="perfportal-' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label></th><td>';
		echo '<input type="text" class="regular-text" maxlength="40" id="perfportal-' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		if ( '' !== $help ) {
			echo '<p class="description">' . esc_html( $help ) . '</p>';
		}
		echo '</td></tr>';
	}

	/**
	 * A checkbox row.
	 *
	 * @param string $name    Field name.
	 * @param string $label   Label.
	 * @param bool   $checked Whether ticked.
	 * @param string $help    Help text.
	 */
	private static function check_row( string $name, string $label, bool $checked, string $help ): void {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><label><input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . checked( $checked, true, false ) . '> ' . esc_html( $label ) . '</label>';
		if ( '' !== $help ) {
			echo '<p class="description">' . esc_html( $help ) . '</p>';
		}
		echo '</td></tr>';
	}
}

<?php
/**
 * Prints the admin screen's parts (SPEC §8 F6).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Admin;

use Performant\CustomerPortal\Status;

/**
 * Output only: the notices, the status header, the forms. Screen decides what to show.
 */
final class ScreenView {

	/**
	 * The result of the last action, from a fixed code.
	 *
	 * @param string $refused The slug that was refused, for the used-slug notice.
	 */
	public static function flash( string $refused ): void {
		$code = isset( $_GET['perfportal_notice'] ) ? sanitize_key( wp_unslash( $_GET['perfportal_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- A fixed code, never shown as typed.
		if ( 'saved' === $code ) {
			$text = __( 'Settings saved.', 'performant-customer-portal-for-woocommerce' );
			$kind = 'success';
		} elseif ( 'bad_slug' === $code ) {
			$text = __( 'Use lower-case letters, digits and hyphens for the address, up to 40 characters.', 'performant-customer-portal-for-woocommerce' );
			$kind = 'error';
		} elseif ( 'slug_used' === $code ) {
			$text = Status::slug_used_text( $refused );
			$kind = 'error';
		} elseif ( 'repair_running' === $code ) {
			$text = __( 'A repair is already running.', 'performant-customer-portal-for-woocommerce' );
			$kind = 'warning';
		} else {
			return;
		}
		printf( '<div class="notice notice-%s inline"><p>%s</p></div>', esc_attr( $kind ), esc_html( $text ) );
	}

	/**
	 * The status header, with the button its line carries.
	 *
	 * @param array{colour:string,text:string,link?:array{url:string,label:string},button?:string} $line The line.
	 */
	public static function status( array $line ): void {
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
		echo '</p>';
		if ( isset( $line['button'] ) ) {
			self::button( $line['button'] );
		}
		echo '</div>';
	}

	/**
	 * The "Order links" section under the settings form.
	 */
	private static function repair_section(): void {
		echo '<h2>' . esc_html__( 'Order links', 'performant-customer-portal-for-woocommerce' ) . '</h2>';
		self::button( Screen::REPAIR );
		echo '<p class="description">' . esc_html__( "Checks every order's job site link against its order and puts it right. Runs in the background, 200 links at a time.", 'performant-customer-portal-for-woocommerce' ) . '</p>';
	}

	/**
	 * A one-button form posting an admin-post action.
	 *
	 * @param string $action Screen::REPAIR or Screen::CANCEL.
	 */
	private static function button( string $action ): void {
		$label = Screen::CANCEL === $action ? __( 'Cancel', 'performant-customer-portal-for-woocommerce' ) : __( 'Repair order links', 'performant-customer-portal-for-woocommerce' );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		wp_nonce_field( $action );
		submit_button( $label, 'secondary', 'submit', false );
		echo '</form>';
	}

	/**
	 * The settings form and its foot.
	 *
	 * @param array{label:string,slug:string,checkout:bool,emails:bool} $s    Settings.
	 * @param bool                                                      $keep Keep data.
	 * @param bool                                                      $show_repair Whether to offer the repair button.
	 * @param array{colour:string,text:string}|null                     $line        The status line, for the diagnostics.
	 */
	public static function form( array $s, bool $keep, bool $show_repair = true, ?array $line = null ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( Screen::ACTION ) . '">';
		wp_nonce_field( Screen::ACTION );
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
		if ( $show_repair ) {
			self::repair_section();
		}
		self::diagnostics_section( $line );
	}

	/**
	 * The Copy diagnostics block: a read-only textarea (select-all works without JavaScript) and a button shown only with it.
	 *
	 * @param array{colour:string,text:string}|null $line The status line.
	 */
	private static function diagnostics_section( ?array $line ): void {
		echo '<h2 id="perfportal-diagnostics-title">' . esc_html__( 'Diagnostics', 'performant-customer-portal-for-woocommerce' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Paste this into a support request. It holds settings, versions and counts, and no customer data.', 'performant-customer-portal-for-woocommerce' ) . '</p>';
		echo '<textarea id="perfportal-diagnostics" class="large-text code" rows="12" readonly aria-labelledby="perfportal-diagnostics-title">' . esc_textarea( Status::diagnostics_text( $line ) ) . '</textarea>';
		echo '<p><button type="button" class="button" id="perfportal-copy" hidden>' . esc_html__( 'Copy diagnostics', 'performant-customer-portal-for-woocommerce' ) . '</button> <span id="perfportal-copied" aria-live="polite"></span></p>';
		$done = esc_js( __( 'Copied.', 'performant-customer-portal-for-woocommerce' ) );
		echo '<script>( function () { var b = document.getElementById( "perfportal-copy" ), t = document.getElementById( "perfportal-diagnostics" ); if ( ! b || ! navigator.clipboard ) { return; } b.hidden = false; b.addEventListener( "click", function () { navigator.clipboard.writeText( t.value ).then( function () { document.getElementById( "perfportal-copied" ).textContent = "' . $done . '"; } ); } ); }() );</script>'; // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped above.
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
		// The label is read once, inside the checkbox's own <label>; the header cell stays empty (issue #29).
		echo '<tr><th scope="row"></th><td><label><input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . checked( $checked, true, false ) . '> ' . esc_html( $label ) . '</label>';
		if ( '' !== $help ) {
			echo '<p class="description">' . esc_html( $help ) . '</p>';
		}
		echo '</td></tr>';
	}
}

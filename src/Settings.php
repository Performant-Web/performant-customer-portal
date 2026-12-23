<?php
/**
 * The four settings, "Keep data" and the per-user switch (SPEC §8 F6, §9).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal;

use WP_Error;
use WP_User;

/**
 * Reads, defaults and sanitises the settings. The form that saves them lives on the admin screen.
 */
final class Settings {

	const MAX_LENGTH = 40;
	const SLUG_RE    = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

	/**
	 * Per-request answers of enabled_for_user(), keyed by user id.
	 *
	 * @var array<int,bool>
	 */
	private static array $user_cache = array();

	/**
	 * The default label, translated: a store in another language gets its own default (design-guidance 13).
	 */
	public static function default_label(): string {
		return __( 'Job sites', 'performant-customer-portal-for-woocommerce' );
	}

	/**
	 * All four settings, defaults filled in. One get_option() of an autoloaded value, no query (SPEC §11).
	 *
	 * @return array{label:string,slug:string,checkout:bool,emails:bool}
	 */
	public static function get(): array {
		$stored = get_option( Lifecycle::OPT_SETTINGS, array() );
		$stored = is_array( $stored ) ? $stored : array();

		return array(
			'label'    => isset( $stored['label'] ) ? (string) $stored['label'] : self::default_label(),
			'slug'     => isset( $stored['slug'] ) ? (string) $stored['slug'] : Lifecycle::DEFAULT_SLUG,
			'checkout' => isset( $stored['checkout'] ) ? (bool) $stored['checkout'] : true,
			'emails'   => isset( $stored['emails'] ) ? (bool) $stored['emails'] : false,
		);
	}

	/**
	 * The label shown in My account.
	 */
	public static function label(): string {
		return self::get()['label'];
	}

	/**
	 * The endpoint slug, the address in My account.
	 */
	public static function slug(): string {
		return self::get()['slug'];
	}

	/**
	 * Whether the checkout offers job sites.
	 */
	public static function checkout(): bool {
		return self::get()['checkout'];
	}

	/**
	 * Whether order emails show the job site.
	 */
	public static function emails(): bool {
		return self::get()['emails'];
	}

	/**
	 * "Keep data when the plugin is deleted". Autoload off: only the screen and uninstall read it.
	 */
	public static function keep_data(): bool {
		return (bool) get_option( Lifecycle::OPT_KEEP, false );
	}

	/**
	 * Whether the plugin treats this user as a customer with job sites (SPEC §9 perfportal_enabled_for_user).
	 *
	 * @param int $user_id The user id; 0 and unknown users are never enabled.
	 */
	public static function enabled_for_user( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		if ( ! array_key_exists( $user_id, self::$user_cache ) ) {
			self::$user_cache[ $user_id ] = self::decide_for_user( $user_id );
		}
		return self::$user_cache[ $user_id ];
	}

	/**
	 * Forget the per-request answers of enabled_for_user(). Used by tests and after settings change.
	 */
	public static function forget_cache(): void {
		self::$user_cache = array();
	}

	/**
	 * Ask the filter, once per user and request.
	 *
	 * @param int $user_id The user id, already known to be above zero.
	 */
	private static function decide_for_user( int $user_id ): bool {
		$user = get_userdata( $user_id );
		if ( ! $user instanceof WP_User ) {
			return false;
		}
		return (bool) apply_filters( 'perfportal_enabled_for_user', true, $user );
	}

	/**
	 * Check and clean the posted fields. Returns all four settings, or the error for the first refused one.
	 *
	 * @param array<string,mixed> $input The posted fields: label, slug, checkout and emails (checkboxes by presence).
	 * @return array{label:string,slug:string,checkout:bool,emails:bool}|WP_Error
	 */
	public static function sanitize( array $input ) {
		$label = self::clean_label( (string) ( $input['label'] ?? '' ) );
		$slug  = self::clean_slug( (string) ( $input['slug'] ?? '' ) );
		if ( null === $slug ) {
			return new WP_Error(
				'perfportal_bad_slug',
				__( 'Use lower-case letters, digits and hyphens for the address, up to 40 characters.', 'performant-customer-portal-for-woocommerce' )
			);
		}

		return array(
			'label'    => $label,
			'slug'     => $slug,
			'checkout' => ! empty( $input['checkout'] ),
			'emails'   => ! empty( $input['emails'] ),
		);
	}

	/**
	 * Trim, strip markup, cut to 40 characters; an empty label means the default.
	 *
	 * @param string $label The posted label.
	 */
	private static function clean_label( string $label ): string {
		$label = trim( sanitize_text_field( $label ) );
		if ( '' === $label ) {
			return self::default_label();
		}
		return mb_strlen( $label ) > self::MAX_LENGTH ? mb_substr( $label, 0, self::MAX_LENGTH ) : $label;
	}

	/**
	 * Lower-case the slug and check it; null when it is not usable.
	 *
	 * @param string $slug The posted slug.
	 * @return string|null The slug, or null when it is not a valid one.
	 */
	private static function clean_slug( string $slug ): ?string {
		$slug = strtolower( trim( $slug ) );
		if ( '' === $slug || strlen( $slug ) > self::MAX_LENGTH || 1 !== preg_match( self::SLUG_RE, $slug ) ) {
			return null;
		}
		return $slug;
	}

	/**
	 * Store the cleaned settings. Only values that differ from their defaults are kept, so the option stays small.
	 * A slug change schedules one rewrite-rules flush on the next admin request.
	 *
	 * @param array{label:string,slug:string,checkout:bool,emails:bool} $clean  Output of sanitize().
	 * @param bool                                                      $keep_data The "Keep data" checkbox.
	 */
	public static function save( array $clean, bool $keep_data ): void {
		if ( self::slug() !== $clean['slug'] ) {
			Lifecycle::set_state( 'flush_rewrite', true );
		}

		$changed = array();
		if ( self::default_label() !== $clean['label'] ) {
			$changed['label'] = $clean['label'];
		}
		if ( Lifecycle::DEFAULT_SLUG !== $clean['slug'] ) {
			$changed['slug'] = $clean['slug'];
		}
		if ( ! $clean['checkout'] ) {
			$changed['checkout'] = false;
		}
		if ( $clean['emails'] ) {
			$changed['emails'] = true;
		}

		update_option( Lifecycle::OPT_SETTINGS, $changed, true );
		update_option( Lifecycle::OPT_KEEP, $keep_data ? 1 : 0, false );
		self::forget_cache();
	}
}

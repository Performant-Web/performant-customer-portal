<?php
/**
 * The job sites list and the add and edit forms in My Account (SPEC §8 F1).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Account;

use Performant\CustomerPortal\OrderLinks;
use Performant\CustomerPortal\SiteRepository;
use Performant\CustomerPortal\SiteValidator;

/**
 * Gathers the current customer's data and hands it to the overridable templates. Templates never query.
 */
final class SitesPage {

	const NONCE = 'perfportal_site';

	/**
	 * A refused save's values, errors and form error, set by SiteForms for this request.
	 *
	 * @var array{values: array<string,string>, errors: array<string,string>, form_error: string}|null
	 */
	private static ?array $pending = null;

	/**
	 * Keep what the customer entered so the form is drawn again with it.
	 *
	 * @param array<string,string> $values     Entered values.
	 * @param array<string,string> $errors     Field errors.
	 * @param string               $form_error Error for the whole form.
	 */
	public static function set_pending_form( array $values, array $errors, string $form_error ): void {
		self::$pending = array(
			'values'     => $values,
			'errors'     => $errors,
			'form_error' => $form_error,
		);
	}

	/**
	 * Draw the active or archived list (3 queries of ours or fewer, SPEC §10).
	 *
	 * @param array<string,mixed> $route The route from Endpoint.
	 */
	public static function render_list( array $route ): void {
		$user_id  = get_current_user_id();
		$view     = 'archived' === ( $route['view'] ?? '' ) ? 'archived' : 'active';
		$page     = max( 1, (int) ( $route['page'] ?? 1 ) );
		$sites    = SiteRepository::page_for_customer( $user_id, $view, $page );
		$counts   = SiteRepository::counts_for_customer( $user_id );
		$per_site = OrderLinks::counts_for_sites( $user_id, array_column( $sites, 'id' ) );
		$cap      = SiteValidator::customer_cap();
		self::template(
			'job-sites.php',
			array(
				'sites'          => $sites,
				'counts'         => $per_site,
				'page'           => $page,
				'pages'          => max( 1, (int) ceil( $counts[ $view ] / SiteRepository::PER_PAGE ) ),
				'view'           => $view,
				'archived_count' => $counts['archived'],
				'at_cap'         => $counts['total'] >= $cap,
				'cap'            => $cap,
				'nonce'          => wp_create_nonce( self::NONCE ),
			)
		);
	}

	/**
	 * Draw the add or edit form, empty, filled from the job site, or refilled after errors.
	 *
	 * @param array<string,mixed>       $route      The route from Endpoint (view new or edit, with the site for edit).
	 * @param array<string,string>|null $values     Entered values by column, after a refused save.
	 * @param array<string,string>      $errors     Field errors by column.
	 * @param string                    $form_error An error for the whole form (the store cap).
	 */
	public static function render_form( array $route, ?array $values = null, array $errors = array(), string $form_error = '' ): void {
		$site    = isset( $route['site'] ) && is_array( $route['site'] ) ? $route['site'] : null;
		$site_id = $site ? (int) $site['id'] : 0;
		if ( null === $values && null !== self::$pending ) {
			$values     = self::$pending['values'];
			$errors     = self::$pending['errors'];
			$form_error = self::$pending['form_error'];
		}
		if ( null === $values ) {
			$values = $site ? array_map( 'strval', array_intersect_key( $site, array_flip( SiteRepository::FIELDS ) ) ) : array();
		}
		if ( empty( $values['country'] ) ) {
			$values['country'] = self::default_country();
		}
		foreach ( array( 'wc-country-select', 'wc-address-i18n' ) as $handle ) {
			if ( ! wp_script_is( $handle, 'enqueued' ) ) {
				wp_enqueue_script( $handle );
			}
		}
		self::template(
			'job-site-form.php',
			array(
				'fields'     => SiteValidator::fields( $values['country'] ),
				'values'     => $values,
				'errors'     => $errors,
				'site_id'    => $site_id,
				'form_error' => $form_error,
				'cancel_url' => $site_id ? Endpoint::url( $site_id . '/' ) : Endpoint::url(),
				'nonce'      => wp_create_nonce( self::NONCE ),
			)
		);
	}

	/**
	 * The store's base country when it is shipped to, else the first shipping country.
	 */
	public static function default_country(): string {
		$countries = WC()->countries->get_shipping_countries();
		$base      = WC()->countries->get_base_country();
		if ( isset( $countries[ $base ] ) || ! $countries ) {
			return $base;
		}
		return (string) array_key_first( $countries );
	}

	/**
	 * Load one of our templates, overridable in <theme>/performant-customer-portal/myaccount/.
	 *
	 * @param string              $file Template file name.
	 * @param array<string,mixed> $args Data for the template.
	 */
	public static function template( string $file, array $args ): void {
		wc_get_template( 'myaccount/' . $file, $args, 'performant-customer-portal/', PERFPORTAL_DIR . '/templates/' );
	}
}

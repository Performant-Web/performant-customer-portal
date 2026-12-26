<?php
/**
 * The hidden admin page where shop staff see and edit one customer's job sites (SPEC §8 F11).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Admin;

use Performant\CustomerPortal\Account\SitesPage;
use Performant\CustomerPortal\Http\NoCache;
use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\OrderLinks;
use Performant\CustomerPortal\Settings;
use Performant\CustomerPortal\SiteRepository;
use Performant\CustomerPortal\SiteValidator;

/**
 * Resolves the customer from the request, then hands scoped data to the templates; CustomerSiteForms does the writes.
 */
final class CustomerSites {

	const PAGE  = 'perfportal-customer-sites';
	const CAP   = 'edit_shop_orders';
	const NONCE = 'perfportal_customer_site';

	/**
	 * Hook the page. It is registered under WooCommerce, then taken out of the menu.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_page' ) );
		add_action( 'admin_head', array( self::class, 'hide_menu_item' ) );
	}

	/**
	 * Add the page, so WordPress checks the capability before any of our code runs.
	 */
	public static function add_page(): void {
		$hook = add_submenu_page(
			'woocommerce',
			__( 'Job sites', 'performant-customer-portal-for-woocommerce' ),
			__( 'Job sites', 'performant-customer-portal-for-woocommerce' ),
			self::CAP,
			self::PAGE,
			array( self::class, 'render' )
		);
		if ( $hook ) {
			add_action( 'load-' . $hook, array( NoCache::class, 'send' ) );
			add_action( 'load-' . $hook, array( CustomerSiteForms::class, 'maybe_handle' ) );
		}
	}

	/**
	 * Remove the menu item but keep the page's parent, so WooCommerce stays highlighted and titles the page.
	 */
	public static function hide_menu_item(): void {
		remove_submenu_page( 'woocommerce', self::PAGE );
	}

	/**
	 * The nonce action for one action on one customer's job sites, so a nonce made for another customer or action fails.
	 *
	 * @param int    $customer Customer user id.
	 * @param string $action   save, archive, restore or remove.
	 */
	public static function nonce_action( int $customer, string $action ): string {
		return self::NONCE . '|' . $customer . '|' . $action;
	}

	/**
	 * The address of the page for a customer.
	 *
	 * @param int                  $customer Customer user id.
	 * @param array<string,string> $args     Extra query args.
	 */
	public static function url( int $customer, array $args = array() ): string {
		$args = array_merge(
			array(
				'page'     => self::PAGE,
				'customer' => (string) $customer,
			),
			$args
		);
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Print the page.
	 *
	 * @param mixed $request Query args as an array; anything else (WordPress passes an empty string to menu page callbacks) means the request's own.
	 */
	public static function render( $request = null ): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'performant-customer-portal-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		$request  = is_array( $request ) ? $request : wp_unslash( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification -- Read-only page.
		$customer = absint( $request['customer'] ?? 0 );
		$user     = $customer > 0 ? get_userdata( $customer ) : false;
		echo '<div class="wrap">';
		if ( ! Lifecycle::ready() ) {
			self::message( __( "Job sites aren't available right now. Please try again later.", 'performant-customer-portal-for-woocommerce' ) );
		} elseif ( ! $user ) {
			self::message( __( 'Customer not found.', 'performant-customer-portal-for-woocommerce' ) );
		} elseif ( ! Settings::enabled_for_user( $customer ) ) {
			self::message( __( "Job sites aren't available for this customer.", 'performant-customer-portal-for-woocommerce' ) );
		} else {
			self::route( $customer, (string) $user->display_name, $request );
		}
		echo '</div>';
	}

	/**
	 * Pick the view from the query args.
	 *
	 * @param int                 $customer Customer user id.
	 * @param string              $name     Customer display name.
	 * @param array<string,mixed> $request  Query args.
	 */
	private static function route( int $customer, string $name, array $request ): void {
		$view    = (string) ( $request['view'] ?? '' );
		$pending = CustomerSiteForms::pending();
		/* translators: %s: the customer's name. */
		echo '<h1>' . esc_html( sprintf( __( 'Job sites for %s', 'performant-customer-portal-for-woocommerce' ), $name ) ) . '</h1>';
		self::print_notice( $customer, $request );
		if ( null !== $pending ) {
			// A refused save: the same form, with what was entered and each error beside its field.
			$site = $pending['site'] > 0 ? SiteRepository::find_for_customer( (int) $pending['site'], $customer ) : null;
			self::render_form( $customer, $site, $pending['values'], $pending['errors'], $pending['form_error'] );
		} elseif ( 'new' === $view ) {
			self::render_form( $customer, null );
		} elseif ( 'edit' === $view ) {
			$site = SiteRepository::find_for_customer( absint( $request['site'] ?? 0 ), $customer );
			if ( ! $site ) {
				self::message( __( 'Job site not found.', 'performant-customer-portal-for-woocommerce' ), false );
				self::render_list( $customer, $name, 'active', 1 );
			} elseif ( 'active' !== $site['status'] ) {
				self::message( __( 'Restore it to edit it.', 'performant-customer-portal-for-woocommerce' ), false );
				self::render_list( $customer, $name, 'archived', 1 );
			} else {
				self::render_form( $customer, $site );
			}
		} else {
			self::render_list( $customer, $name, 'archived' === $view ? 'archived' : 'active', max( 1, absint( $request['paged'] ?? 1 ) ) );
		}
	}

	/**
	 * Print the notice a redirect named by code; an unknown code prints nothing.
	 *
	 * @param int                 $customer Customer user id.
	 * @param array<string,mixed> $request  Query args.
	 */
	private static function print_notice( int $customer, array $request ): void {
		$notice = CustomerSiteForms::notice( (string) ( $request['perfportal_notice'] ?? '' ), $customer, absint( $request['site'] ?? 0 ) );
		if ( $notice ) {
			echo '<div class="notice notice-' . esc_attr( $notice['type'] ) . ' is-dismissible"><p>' . esc_html( $notice['text'] ) . '</p></div>';
		}
	}

	/**
	 * Draw the active or archived list (3 queries of ours or fewer, SPEC §10).
	 *
	 * @param int    $customer Customer user id.
	 * @param string $name     Customer display name.
	 * @param string $view     active or archived.
	 * @param int    $page     Page number.
	 */
	public static function render_list( int $customer, string $name, string $view, int $page ): void {
		$sites    = SiteRepository::page_for_customer( $customer, $view, $page );
		$counts   = SiteRepository::counts_for_customer( $customer );
		$per_site = OrderLinks::counts_for_sites( $customer, array_column( $sites, 'id' ) );
		$cap      = SiteValidator::customer_cap();
		self::template(
			'customer-sites.php',
			array(
				'customer'       => $customer,
				'name'           => $name,
				'sites'          => $sites,
				'counts'         => $per_site,
				'page'           => $page,
				'pages'          => max( 1, (int) ceil( $counts[ $view ] / SiteRepository::PER_PAGE ) ),
				'view'           => $view,
				'total'          => $counts['total'],
				'archived_count' => $counts['archived'],
				'at_cap'         => $counts['total'] >= $cap,
				'cap'            => $cap,
				'nonces'         => self::nonces( $customer ),
				'action_url'     => self::url( $customer ),
			)
		);
	}

	/**
	 * One nonce per action, each keyed to the customer.
	 *
	 * @param int $customer Customer user id.
	 * @return array<string,string>
	 */
	private static function nonces( int $customer ): array {
		$nonces = array();
		foreach ( array( 'save', 'archive', 'restore', 'remove' ) as $action ) {
			$nonces[ $action ] = wp_create_nonce( self::nonce_action( $customer, $action ) );
		}
		return $nonces;
	}

	/**
	 * Draw the add or edit form. The values, errors and form error show a refused save.
	 *
	 * @param int                       $customer   Customer user id.
	 * @param array<string,mixed>|null  $site       The job site being edited, null for a new one.
	 * @param array<string,string>|null $values     Entered values by column.
	 * @param array<string,string>      $errors     Field errors by column.
	 * @param string                    $form_error An error for the whole form.
	 */
	public static function render_form( int $customer, ?array $site, ?array $values = null, array $errors = array(), string $form_error = '' ): void {
		if ( null === $values ) {
			$values = $site ? array_map( 'strval', array_intersect_key( $site, array_flip( SiteRepository::FIELDS ) ) ) : array();
			// A country the store no longer ships to is asked for again, not preselected (SPEC §12).
			if ( $site && ! SitesPage::ships_to( (string) ( $values['country'] ?? '' ) ) ) {
				$values['country'] = '';
			}
		}
		if ( empty( $values['country'] ) && ! $site ) {
			$values['country'] = SitesPage::default_country();
		}
		foreach ( array( 'wc-country-select', 'wc-address-i18n' ) as $handle ) {
			wp_enqueue_script( $handle );
		}
		self::template(
			'customer-site-form.php',
			array(
				'fields'     => SitesPage::fields_for( (string) ( $values['country'] ?? '' ) ),
				'values'     => $values,
				'errors'     => $errors,
				'customer'   => $customer,
				'site_id'    => $site ? (int) $site['id'] : 0,
				'form_error' => $form_error,
				'cancel_url' => self::url( $customer ),
				'nonce'      => wp_create_nonce( self::nonce_action( $customer, 'save' ) ),
				'action_url' => self::url( $customer ),
			)
		);
	}

	/**
	 * Print a notice.
	 *
	 * @param string $text  The text.
	 * @param bool   $error Whether it is an error that replaces the page.
	 */
	private static function message( string $text, bool $error = true ): void {
		if ( $error ) {
			echo '<h1>' . esc_html__( 'Job sites', 'performant-customer-portal-for-woocommerce' ) . '</h1>';
		}
		echo '<div class="notice notice-error inline"><p>' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * Load one of our admin templates, overridable in <theme>/performant-customer-portal/admin/.
	 *
	 * @param string              $file Template file name.
	 * @param array<string,mixed> $args Data for the template.
	 */
	private static function template( string $file, array $args ): void {
		wc_get_template( 'admin/' . $file, $args, 'performant-customer-portal/', PERFPORTAL_DIR . '/templates/' );
	}
}

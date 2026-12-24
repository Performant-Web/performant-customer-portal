<?php
/**
 * The status line of the admin screen (SPEC §8 F6): the first problem or fact that matches.
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal;

/**
 * One line, with its colour and, where it helps, a link. Used by the screen now; WP-CLI and Site Health later.
 */
final class Status {

	/**
	 * The first matching line, in SPEC F6's order.
	 *
	 * @return array{colour:string,text:string,link?:array{url:string,label:string},button?:string}
	 */
	public static function line(): array {
		if ( ! Lifecycle::ready() ) {
			$error = (string) ( Lifecycle::state()['table_error'] ?? '' );
			return self::make(
				'red',
				/* translators: %s: the database error. */
				sprintf( __( "The plugin's tables could not be created: %s", 'performant-customer-portal-for-woocommerce' ), $error )
			);
		}
		if ( 'publish' !== get_post_status( (int) wc_get_page_id( 'myaccount' ) ) ) {
			return self::make(
				'red',
				__( "Customers can't see their job sites: WooCommerce has no My account page.", 'performant-customer-portal-for-woocommerce' ),
				admin_url( 'admin.php?page=wc-settings&tab=advanced' ),
				__( 'Choose one in WooCommerce → Settings → Advanced.', 'performant-customer-portal-for-woocommerce' )
			);
		}
		if ( Account\Endpoint::collides() ) {
			return self::make( 'red', self::slug_used_text( Settings::slug() ) );
		}
		$repair = self::repair_line();
		if ( null !== $repair ) {
			return $repair;
		}
		$cap = SiteValidator::store_cap();
		if ( SiteRepository::store_count() >= $cap ) {
			return self::make(
				'amber',
				/* translators: %s: the limit, a number. */
				sprintf( __( "Customers can't add job sites: the store has reached %s.", 'performant-customer-portal-for-woocommerce' ), number_format_i18n( $cap ) ) . ' ' .
				__( 'Raise the limit with the perfportal_max_sites filter.', 'performant-customer-portal-for-woocommerce' )
			);
		}
		return self::counts_line();
	}

	/**
	 * Amber lines 4 and 5: a repair going, or the last one not finished.
	 *
	 * @return array{colour:string,text:string,button?:string}|null
	 */
	private static function repair_line(): ?array {
		$status = Jobs\RepairJob::status();
		if ( $status['running'] ) {
			$line = self::make(
				'amber',
				/* translators: 1: links checked so far, 2: links in all. */
				sprintf( __( 'Checking order links: %1$s of %2$s.', 'performant-customer-portal-for-woocommerce' ), number_format_i18n( $status['done'] ), number_format_i18n( $status['total'] ) )
			);
			$line['button'] = 'perfportal_repair_cancel';
			return $line;
		}
		$result = (string) ( Jobs\RepairJob::last()['result'] ?? 'done' );
		if ( 'done' === $result ) {
			return null;
		}
		$line = self::make(
			'amber',
			/* translators: %s: the error, or Cancelled. */
			sprintf( __( 'Order links were not fully checked: %s.', 'performant-customer-portal-for-woocommerce' ), 'cancelled' === $result ? __( 'Cancelled', 'performant-customer-portal-for-woocommerce' ) : $result )
		);
		$line['button'] = 'perfportal_repair';
		return $line;
	}

	/**
	 * The red line 3 text, also the refusal when saving a used slug.
	 *
	 * @param string $slug The slug.
	 */
	public static function slug_used_text( string $slug ): string {
		/* translators: %s: the address (slug). */
		return sprintf( __( 'The address “%s” is already used by another My account page. Choose another address below.', 'performant-customer-portal-for-woocommerce' ), $slug );
	}

	/**
	 * Green with the counts, or grey when there are none.
	 *
	 * @return array{colour:string,text:string,link?:array{url:string,label:string},button?:string}
	 */
	private static function counts_line(): array {
		$counts = SiteRepository::store_counts();
		if ( $counts['sites'] < 1 ) {
			return self::make(
				'grey',
				__( 'No job sites yet. Customers add them in My account → Job sites and choose one at checkout.', 'performant-customer-portal-for-woocommerce' ),
				wc_get_page_permalink( 'myaccount' ),
				__( 'Open My account', 'performant-customer-portal-for-woocommerce' )
			);
		}
		$orders = OrderLinks::count_listed();
		/* translators: 1: job sites, 2: customers, 3: orders; each a full phrase. */
		$text = __( '%1$s saved by %2$s. %3$s filed under a job site.', 'performant-customer-portal-for-woocommerce' );
		return self::make(
			'green',
			sprintf(
				$text,
				/* translators: %s: number of job sites. */
				sprintf( _n( '%s job site', '%s job sites', $counts['sites'], 'performant-customer-portal-for-woocommerce' ), number_format_i18n( $counts['sites'] ) ),
				/* translators: %s: number of customers. */
				sprintf( _n( '%s customer', '%s customers', $counts['customers'], 'performant-customer-portal-for-woocommerce' ), number_format_i18n( $counts['customers'] ) ),
				/* translators: %s: number of orders. */
				sprintf( _n( '%s order is', '%s orders are', $orders, 'performant-customer-portal-for-woocommerce' ), number_format_i18n( $orders ) )
			)
		);
	}

	/**
	 * Build a line.
	 *
	 * @param string $colour red, amber, green or grey.
	 * @param string $text   The text.
	 * @param string $url    Optional link address.
	 * @param string $label  Optional link text.
	 * @return array{colour:string,text:string,link?:array{url:string,label:string},button?:string}
	 */
	private static function make( string $colour, string $text, string $url = '', string $label = '' ): array {
		$line = array(
			'colour' => $colour,
			'text'   => $text,
		);
		if ( '' !== $url ) {
			$line['link'] = array(
				'url'   => $url,
				'label' => $label,
			);
		}
		return $line;
	}

	/**
	 * Hook the Site Health section.
	 */
	public static function register(): void {
		add_filter( 'debug_information', array( self::class, 'site_health' ) );
	}

	/**
	 * Add our section to Site Health → Info: the same fields as Copy diagnostics.
	 *
	 * @param mixed $info The sections.
	 * @return mixed
	 */
	public static function site_health( $info ) {
		// Diagnostics read WooCommerce pages and settings; without it there is nothing safe to report (SPEC §11).
		if ( ! is_array( $info ) || ! function_exists( 'WC' ) ) {
			return $info;
		}
		$fields = array();
		foreach ( self::diagnostics() as $label => $value ) {
			$fields[ sanitize_key( $label ) ] = array(
				'label'   => $label,
				'value'   => $value,
				'private' => false,
			);
		}
		$info['performant-customer-portal'] = array(
			'label'  => __( 'Performant Customer Portal', 'performant-customer-portal-for-woocommerce' ),
			'fields' => $fields,
		);
		return $info;
	}

	/**
	 * Label → value for support: settings, versions and counts. Never a customer's name, address, email or id (SPEC F6).
	 *
	 * @param array{colour:string,text:string}|null $line The status line, when the caller has it already (saves queries).
	 * @return array<string,string>
	 */
	public static function diagnostics( ?array $line = null ): array {
		global $wpdb;
		$line   = $line ?? self::line();
		$counts = SiteRepository::store_counts();
		$state  = Lifecycle::state();
		$onoff  = static fn( bool $on ): string => $on ? 'On' : 'Off';
		$hpos   = class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$home   = wp_parse_url( home_url() );
		$d      = array(
			'Plugin version'                    => defined( 'PERFPORTAL_VERSION' ) ? (string) PERFPORTAL_VERSION : '',
			'WooCommerce version'               => defined( 'WC_VERSION' ) ? (string) WC_VERSION : 'Not active',
			'WordPress version'                 => get_bloginfo( 'version' ),
			'PHP version'                       => PHP_VERSION,
			'Database version'                  => (string) $wpdb->db_version(),
			'Web server'                        => isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : 'Unknown',
			'HPOS'                              => $onoff( $hpos ),
			'HPOS compatibility sync'           => $onoff( 'yes' === get_option( 'woocommerce_custom_orders_table_data_sync_enabled' ) ),
			'Checkout page'                     => self::checkout_kind(),
			'My account page'                   => 'publish' === get_post_status( (int) wc_get_page_id( 'myaccount' ) ) ? 'Set' : 'Not set',
			'Endpoint slug'                     => Settings::slug(),
			'Menu label'                        => Settings::label(),
			'Offer job sites at checkout'       => $onoff( Settings::checkout() ),
			'Show the job site in order emails' => $onoff( Settings::emails() ),
			'Keep data'                         => $onoff( Settings::keep_data() ),
			'Table version'                     => Lifecycle::ready() ? (string) get_option( Lifecycle::OPT_VERSION ) : 'Not installed',
			'Job sites active'                  => (string) $counts['active'],
			'Job sites archived'                => (string) $counts['archived'],
			'Customers with job sites'          => (string) $counts['customers'],
			'Linked orders'                     => (string) OrderLinks::count_listed(),
			'Last table error'                  => '' !== (string) ( $state['table_error'] ?? '' ) ? (string) $state['table_error'] : 'None',
			'Status'                            => $line['colour'] . ': ' . $line['text'],
			'Home URL'                          => ( $home['scheme'] ?? '' ) . '://' . ( $home['host'] ?? '' ),
			'Theme'                             => wp_get_theme()->get( 'Name' ) . ' ' . wp_get_theme()->get( 'Version' ),
			'Active plugins'                    => self::plugin_list(),
		);
		return $d;
	}

	/**
	 * One "Label: value" per line, for the Copy diagnostics block.
	 *
	 * @param array{colour:string,text:string}|null $line The status line, when the caller has it already.
	 */
	public static function diagnostics_text( ?array $line = null ): string {
		$lines = array();
		foreach ( self::diagnostics( $line ) as $label => $value ) {
			$lines[] = $label . ': ' . $value;
		}
		return implode( "\n", $lines );
	}

	/**
	 * Checkout block, shortcode, or none.
	 */
	private static function checkout_kind(): string {
		$id   = (int) wc_get_page_id( 'checkout' );
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post ) {
			return 'No checkout page';
		}
		if ( has_block( 'woocommerce/checkout', $post ) ) {
			return 'Checkout block';
		}
		return has_shortcode( $post->post_content, 'woocommerce_checkout' ) ? 'Shortcode' : 'No checkout page';
	}

	/**
	 * Active plugins, names and versions only.
	 */
	private static function plugin_list(): string {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all    = get_plugins();
		$active = array_merge( (array) get_option( 'active_plugins', array() ), is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) : array() );
		$names  = array();
		foreach ( $active as $file ) {
			if ( isset( $all[ $file ] ) ) {
				$names[] = $all[ $file ]['Name'] . ' ' . $all[ $file ]['Version'];
			}
		}
		return implode( ', ', $names );
	}
}

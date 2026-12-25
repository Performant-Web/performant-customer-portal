<?php
/**
 * Personal data exporter, eraser and suggested privacy-policy text (SPEC F7).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal;

/**
 * Hooks into WordPress's privacy tools. Orders are WooCommerce's; we handle job sites and link rows.
 */
final class Privacy {

	const KEY      = 'performant-customer-portal';
	const PER_PAGE = 100;

	/**
	 * Register the exporter and eraser, and the policy text on admin_init.
	 */
	public static function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'add_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'add_eraser' ) );
		add_action( 'admin_init', array( self::class, 'add_policy_text' ) );
		add_action( 'deleted_user', array( self::class, 'on_deleted_user' ) );
		add_action( 'wpmu_delete_user', array( self::class, 'on_network_delete_user' ) );
	}

	/**
	 * A user was deleted. On a network the user may only have left this site, so their rows stay
	 * until the user is gone from the network.
	 *
	 * @param int $id User id.
	 */
	public static function on_deleted_user( $id ): void {
		if ( is_multisite() && false !== get_userdata( (int) $id ) ) {
			return;
		}
		self::delete_rows( (int) $id );
	}

	/**
	 * A user is being deleted from the whole network: remove their rows on every site.
	 *
	 * @param int $id User id.
	 */
	public static function on_network_delete_user( $id ): void {
		$id = (int) $id;
		Lifecycle::each_site(
			static function () use ( $id ): void {
				self::delete_rows( $id );
			}
		);
	}

	/**
	 * Delete one user's link rows, then their job sites, on the current site. A site without our
	 * tables is skipped; a failed query is left alone so the user's deletion goes on.
	 *
	 * @param int $id User id.
	 */
	private static function delete_rows( int $id ): void {
		global $wpdb;
		if ( ! Lifecycle::ready() ) {
			return;
		}
		$suppressed = $wpdb->suppress_errors( true );
		$wpdb->delete( Lifecycle::links_table(), array( 'customer_id' => $id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( Lifecycle::sites_table(), array( 'customer_id' => $id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->suppress_errors( $suppressed );
	}

	/**
	 * Add our exporter.
	 *
	 * @param mixed $exporters Registered exporters.
	 * @return array<string,mixed>
	 */
	public static function add_exporter( $exporters ): array {
		$exporters              = is_array( $exporters ) ? $exporters : array();
		$exporters[ self::KEY ] = array(
			'exporter_friendly_name' => __( 'Job sites', 'performant-customer-portal-for-woocommerce' ),
			'callback'               => array( self::class, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Add our eraser.
	 *
	 * @param mixed $erasers Registered erasers.
	 * @return array<string,mixed>
	 */
	public static function add_eraser( $erasers ): array {
		$erasers              = is_array( $erasers ) ? $erasers : array();
		$erasers[ self::KEY ] = array(
			'eraser_friendly_name' => __( 'Job sites', 'performant-customer-portal-for-woocommerce' ),
			'callback'             => array( self::class, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Export one page: the user's job sites first, then their link rows.
	 *
	 * @param string $email Request email.
	 * @param int    $page  Page, from 1.
	 * @return array{data:array<int,array<string,mixed>>,done:bool}
	 */
	public static function export( $email, $page = 1 ): array {
		global $wpdb;
		$user = Lifecycle::ready() ? get_user_by( 'email', (string) $email ) : false;
		if ( ! $user ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		$page  = max( 1, (int) $page );
		$id    = (int) $user->ID;
		$sites = esc_sql( Lifecycle::sites_table() );
		$links = esc_sql( Lifecycle::links_table() );

		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$sites} WHERE customer_id = %d", $id ) ); // phpcs:ignore WordPress.DB
		$pages = (int) ceil( $count / self::PER_PAGE );

		if ( $page <= $pages ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$sites} WHERE customer_id = %d ORDER BY id LIMIT %d OFFSET %d", $id, self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE ), ARRAY_A ); // phpcs:ignore WordPress.DB
			return array(
				'data' => array_map( array( self::class, 'site_item' ), (array) $rows ),
				'done' => false,
			);
		}

		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT l.order_id, l.site_id, s.name FROM {$links} l LEFT JOIN {$sites} s ON s.id = l.site_id WHERE l.customer_id = %d ORDER BY l.order_id LIMIT %d OFFSET %d", $id, self::PER_PAGE, ( $page - $pages - 1 ) * self::PER_PAGE ), ARRAY_A ); // phpcs:ignore WordPress.DB
		$rows = (array) $rows;
		return array(
			'data' => array_map( array( self::class, 'link_item' ), $rows ),
			'done' => count( $rows ) < self::PER_PAGE,
		);
	}

	/**
	 * Erase one page: link rows first, then job sites.
	 *
	 * @param string $email Request email.
	 * @param int    $page  Page (unused: each page deletes the next rows).
	 * @return array{items_removed:bool,items_retained:bool,messages:array<int,string>,done:bool}
	 */
	public static function erase( $email, $page = 1 ): array {
		global $wpdb;
		unset( $page );
		$result = array(
			'items_removed'  => false,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
		$user   = Lifecycle::ready() ? get_user_by( 'email', (string) $email ) : false;
		if ( ! $user ) {
			return $result;
		}
		$id      = (int) $user->ID;
		$links   = esc_sql( Lifecycle::links_table() );
		$sites   = esc_sql( Lifecycle::sites_table() );
		$deleted = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$links} WHERE customer_id = %d LIMIT %d", $id, self::PER_PAGE ) ); // phpcs:ignore WordPress.DB
		if ( self::PER_PAGE <= $deleted ) {
			$result['items_removed'] = true;
			$result['done']          = false;
			return $result;
		}
		$removed                 = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$sites} WHERE customer_id = %d LIMIT %d", $id, self::PER_PAGE ) ); // phpcs:ignore WordPress.DB
		$result['items_removed'] = 0 < $deleted + $removed;
		$result['done']          = $removed < self::PER_PAGE;
		return $result;
	}

	/**
	 * Suggested privacy-policy text.
	 */
	public static function add_policy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = __( 'If you have an account, you can save job sites in My Account: a name, a reference and a delivery address. You can choose one for an order. We keep them until you remove them or your account is deleted. Customers can export their job sites as a file and import such a file. They are shown only to you and to our staff on your orders.', 'performant-customer-portal-for-woocommerce' );
		wp_add_privacy_policy_content( 'Performant Customer Portal for WooCommerce', wp_kses_post( wpautop( $text ) ) );
	}

	/**
	 * One job site as an export item.
	 *
	 * @param array<string,mixed> $row Table row.
	 * @return array<string,mixed>
	 */
	private static function site_item( array $row ): array {
		$fields = array(
			__( 'Name', 'performant-customer-portal-for-woocommerce' )           => $row['name'],
			__( 'Reference', 'performant-customer-portal-for-woocommerce' )      => $row['reference'],
			__( 'Company', 'performant-customer-portal-for-woocommerce' )        => $row['company'],
			__( 'Address line 1', 'performant-customer-portal-for-woocommerce' ) => $row['address_1'],
			__( 'Address line 2', 'performant-customer-portal-for-woocommerce' ) => $row['address_2'],
			__( 'City', 'performant-customer-portal-for-woocommerce' )           => $row['city'],
			__( 'State', 'performant-customer-portal-for-woocommerce' )          => $row['state'],
			__( 'Postcode', 'performant-customer-portal-for-woocommerce' )       => $row['postcode'],
			__( 'Country', 'performant-customer-portal-for-woocommerce' )        => $row['country'],
			__( 'Status', 'performant-customer-portal-for-woocommerce' )         => 'archived' === $row['status'] ? __( 'Archived', 'performant-customer-portal-for-woocommerce' ) : __( 'Active', 'performant-customer-portal-for-woocommerce' ),
			__( 'Created', 'performant-customer-portal-for-woocommerce' )        => get_date_from_gmt( (string) $row['created_gmt'], 'Y-m-d H:i:s' ),
		);
		return array(
			'group_id'    => 'perfportal-job-sites',
			'group_label' => __( 'Job sites', 'performant-customer-portal-for-woocommerce' ),
			'item_id'     => 'perfportal-site-' . (int) $row['id'],
			'data'        => self::pairs( $fields ),
		);
	}

	/**
	 * One link row as an export item.
	 *
	 * @param array<string,mixed> $row Joined row.
	 * @return array<string,mixed>
	 */
	private static function link_item( array $row ): array {
		$name = null === $row['name'] ? '#' . (int) $row['site_id'] : (string) $row['name'];
		return array(
			'group_id'    => 'perfportal-order-job-sites',
			'group_label' => __( 'Job sites on orders', 'performant-customer-portal-for-woocommerce' ),
			'item_id'     => 'perfportal-order-' . (int) $row['order_id'],
			'data'        => self::pairs(
				array(
					__( 'Order', 'performant-customer-portal-for-woocommerce' )    => (string) (int) $row['order_id'],
					__( 'Job site', 'performant-customer-portal-for-woocommerce' ) => $name,
				)
			),
		);
	}

	/**
	 * Name/value pairs in the exporter's shape.
	 *
	 * @param array<string,mixed> $fields Name => value.
	 * @return array<int,array<string,string>>
	 */
	private static function pairs( array $fields ): array {
		$out = array();
		foreach ( $fields as $name => $value ) {
			$out[] = array(
				'name'  => (string) $name,
				'value' => (string) $value,
			);
		}
		return $out;
	}
}

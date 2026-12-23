<?php
/**
 * Tables, schema version, activation, deactivation and uninstall (SPEC §9, §11, §14).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal;

/**
 * Creates, verifies and removes the two tables of a site and the options that go with them.
 */
final class Lifecycle {

	const DB_VERSION   = 1;
	const OPT_VERSION  = 'perfportal_db_version';
	const OPT_STATE    = 'perfportal_state';
	const OPT_KEEP     = 'perfportal_keep_data';
	const OPT_SETTINGS = 'perfportal_settings';
	const DEFAULT_SLUG = 'job-sites';
	const SITE_PAGE    = 100;

	/**
	 * Hook the multisite and admin requests. Activation and deactivation hooks live in the bootstrap file.
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'maybe_install' ) );
		add_action( 'wp_initialize_site', array( self::class, 'on_new_site' ), 20 );
		add_action( 'wp_uninitialize_site', array( self::class, 'on_deleted_site' ) );
	}

	/**
	 * The job sites table of the current site.
	 */
	public static function sites_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'perfportal_sites';
	}

	/**
	 * The order links table of the current site.
	 */
	public static function links_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'perfportal_order_sites';
	}

	/**
	 * Whether the tables are in place. Reads the autoloaded option only: no query (SPEC §11).
	 */
	public static function ready(): bool {
		return (int) get_option( self::OPT_VERSION, 0 ) >= self::DB_VERSION;
	}

	/**
	 * Create or migrate both tables, verify them, then record the version.
	 *
	 * @return string An empty string on success, otherwise the error (also kept in the state).
	 */
	public static function install(): string {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$suppressed = $wpdb->suppress_errors( true );
		$wpdb->flush();
		dbDelta( self::schema() );
		$error = '';
		foreach ( array( self::sites_table(), self::links_table() ) as $table ) {
			if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$error = $wpdb->last_error;
				$error = '' !== $error ? $error : sprintf( 'The table %s was not created.', $table );
				break;
			}
		}
		$wpdb->suppress_errors( $suppressed );

		if ( '' !== $error ) {
			self::set_state( 'table_error', $error );
			return $error;
		}
		// Stored (autoloaded) so the front end reads the settings from the preloaded options, not a query for a missing row.
		add_option( self::OPT_SETTINGS, array(), '', true );
		update_option( self::OPT_VERSION, self::DB_VERSION, true );
		self::set_state( 'table_error', null );
		return '';
	}

	/**
	 * The CREATE TABLE statements, in the shape dbDelta() reads (SPEC §9).
	 */
	private static function schema(): string {
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		$sites   = self::sites_table();
		$links   = self::links_table();

		return "CREATE TABLE {$sites} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  customer_id BIGINT UNSIGNED NOT NULL,
  status VARCHAR(10) NOT NULL DEFAULT 'active',
  name VARCHAR(100) NOT NULL,
  reference VARCHAR(50) NOT NULL DEFAULT '',
  company VARCHAR(100) NOT NULL DEFAULT '',
  address_1 VARCHAR(200) NOT NULL,
  address_2 VARCHAR(200) NOT NULL DEFAULT '',
  city VARCHAR(100) NOT NULL,
  state VARCHAR(100) NOT NULL DEFAULT '',
  postcode VARCHAR(20) NOT NULL DEFAULT '',
  country CHAR(2) NOT NULL,
  created_gmt DATETIME NOT NULL,
  updated_gmt DATETIME NOT NULL,
  PRIMARY KEY  (id),
  KEY customer_status_name (customer_id,status,name)
) {$charset};
CREATE TABLE {$links} (
  order_id BIGINT UNSIGNED NOT NULL,
  site_id BIGINT UNSIGNED NOT NULL,
  customer_id BIGINT UNSIGNED NOT NULL,
  status VARCHAR(20) NOT NULL,
  created_gmt DATETIME NOT NULL,
  PRIMARY KEY  (order_id),
  KEY customer_site_created (customer_id,site_id,created_gmt),
  KEY site_id (site_id)
) {$charset};";
	}

	/**
	 * The plugin state: one array, autoload off (SPEC §9).
	 *
	 * @return array<string,mixed>
	 */
	public static function state(): array {
		$state = get_option( self::OPT_STATE, array() );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Set one state key; null removes it.
	 *
	 * @param string $key   State key.
	 * @param mixed  $value New value.
	 */
	public static function set_state( string $key, $value ): void {
		$state = self::state();
		if ( null === $value ) {
			unset( $state[ $key ] );
		} else {
			$state[ $key ] = $value;
		}
		update_option( self::OPT_STATE, $state, false );
	}

	/**
	 * Activation: tables, and ask for one rewrite flush. Nothing is shown or requested (SPEC §14).
	 */
	public static function activate(): void {
		$error = self::install();
		self::set_state( 'flush_rewrite', true );
		if ( '' === $error && self::has_links() ) {
			Jobs\RepairJob::register();
			Jobs\RepairJob::start();
		}
	}

	/**
	 * Whether the links table has at least one row.
	 */
	private static function has_links(): bool {
		global $wpdb;
		$links = self::links_table();
		return null !== $wpdb->get_var( "SELECT 1 FROM `{$links}` LIMIT 1" ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table name.
	}

	/**
	 * Admin requests: a site that existed before network activation gets its tables here (SPEC §11).
	 * After a failure only our screen retries, so a broken database costs one option read per request.
	 */
	public static function maybe_install(): void {
		if ( self::ready() || ! empty( self::state()['table_error'] ) ) {
			return;
		}
		self::install();
		self::set_state( 'flush_rewrite', true );
	}

	/**
	 * Deactivation: forget our endpoint and flush once. Tables and options stay (SPEC §14).
	 */
	public static function deactivate(): void {
		Jobs\RepairJob::register();
		Jobs\RepairJob::cancel();
		$settings = get_option( self::OPT_SETTINGS, array() );
		$slug     = is_array( $settings ) && ! empty( $settings['slug'] ) ? (string) $settings['slug'] : self::DEFAULT_SLUG;

		global $wp_rewrite;
		if ( isset( $wp_rewrite ) && is_array( $wp_rewrite->endpoints ) ) {
			foreach ( $wp_rewrite->endpoints as $index => $endpoint ) {
				if ( isset( $endpoint[1] ) && $slug === $endpoint[1] ) {
					unset( $wp_rewrite->endpoints[ $index ] );
				}
			}
		}
		flush_rewrite_rules( false );
	}

	/**
	 * A site was added to the network.
	 *
	 * @param \WP_Site $site The new site.
	 */
	public static function on_new_site( $site ): void {
		switch_to_blog( (int) $site->blog_id );
		self::install();
		self::set_state( 'flush_rewrite', true );
		restore_current_blog();
	}

	/**
	 * A site is being deleted from the network: drop its tables.
	 *
	 * @param \WP_Site $site The site.
	 */
	public static function on_deleted_site( $site ): void {
		switch_to_blog( (int) $site->blog_id );
		self::drop_tables();
		restore_current_blog();
	}

	/**
	 * Uninstall one site (the current one): everything, unless Keep data is on (SPEC §9, §14).
	 */
	public static function uninstall_site(): void {
		Core\Jobs::remove_all();
		if ( get_option( self::OPT_KEEP ) ) {
			delete_option( self::OPT_STATE );
			return;
		}
		self::drop_tables();
		foreach ( array( self::OPT_VERSION, self::OPT_SETTINGS, self::OPT_STATE, self::OPT_KEEP, Core\Events::OPTION ) as $option ) {
			delete_option( $option );
		}
	}

	/**
	 * Uninstall the plugin: this site, or every site of a network.
	 */
	public static function uninstall(): void {
		if ( ! is_multisite() ) {
			self::uninstall_site();
			return;
		}
		self::each_site( array( self::class, 'uninstall_site' ) );
	}

	/**
	 * Run a callback on every site of the network, switched to each one, a page of sites at a time.
	 *
	 * @param callable $callback Called with no arguments, on the site it is switched to.
	 */
	public static function each_site( callable $callback ): void {
		$offset = 0;
		$count  = 0;
		do {
			$ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => self::SITE_PAGE,
					'offset' => $offset,
				)
			);
			foreach ( $ids as $id ) {
				switch_to_blog( (int) $id );
				$callback();
				restore_current_blog();
			}
			$count   = count( $ids );
			$offset += self::SITE_PAGE;
		} while ( self::SITE_PAGE === $count );
	}

	/**
	 * Drop both tables of the current site.
	 */
	private static function drop_tables(): void {
		global $wpdb;
		foreach ( array( self::sites_table(), self::links_table() ) as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Our own table name.
		}
	}
}

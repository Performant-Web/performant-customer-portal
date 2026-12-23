<?php
/**
 * Lifecycle on a network (SPEC §11).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests;

use Performant\CustomerPortal\Lifecycle;
use WP_UnitTestCase;

/**
 * Each site has its own tables.
 *
 * @group ms-required
 */
class LifecycleMultisiteTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
	}

	private function has_tables( $blog_id ) {
		global $wpdb;
		switch_to_blog( $blog_id );
		$sites = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( Lifecycle::sites_table() ) ) ); // phpcs:ignore WordPress.DB
		$links = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( Lifecycle::links_table() ) ) ); // phpcs:ignore WordPress.DB
		restore_current_blog();
		return (bool) ( $sites && $links );
	}

	public function test_new_site_gets_tables_and_deleting_it_drops_them() {
		$id = self::factory()->blog->create();
		$this->assertTrue( $this->has_tables( $id ) );

		wp_delete_site( $id );
		global $wpdb;
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->get_blog_prefix( $id ) . 'perfportal_sites' ) ) ) ); // phpcs:ignore WordPress.DB
	}

	public function test_activation_creates_tables_for_the_current_site_only() {
		$other = self::factory()->blog->create();
		switch_to_blog( $other );
		Lifecycle::uninstall_site();
		restore_current_blog();

		Lifecycle::activate();

		$this->assertFalse( $this->has_tables( $other ) );
		$this->assertTrue( $this->has_tables( get_current_blog_id() ) );
		Lifecycle::uninstall_site();
	}

	public function test_uninstall_follows_each_sites_keep_data() {
		$keep = self::factory()->blog->create();
		$drop = self::factory()->blog->create();
		switch_to_blog( $keep );
		update_option( Lifecycle::OPT_KEEP, 1 );
		restore_current_blog();

		Lifecycle::uninstall();

		$this->assertTrue( $this->has_tables( $keep ) );
		$this->assertFalse( $this->has_tables( $drop ) );
		switch_to_blog( $keep );
		delete_option( Lifecycle::OPT_KEEP );
		Lifecycle::uninstall_site();
		restore_current_blog();
	}
}

<?php
/**
 * Privacy exporter, eraser and policy text (SPEC F7).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests;

use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\Privacy;
use WP_UnitTestCase;

/**
 * Export, erase and register.
 */
class PrivacyTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop();
		Lifecycle::install();
	}

	public function tear_down() {
		foreach ( array( 'alice', 'bob' ) as $who ) {
			$user = get_user_by( 'email', $who . '@example.com' );
			if ( $user ) {
				is_multisite() ? wpmu_delete_user( $user->ID ) : wp_delete_user( $user->ID );
			}
		}
		$this->drop();
		delete_option( Lifecycle::OPT_VERSION );
		delete_option( Lifecycle::OPT_STATE );
		parent::tear_down();
	}

	private function drop(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::sites_table() . '`, `' . Lifecycle::links_table() . '`' ); // phpcs:ignore WordPress.DB
	}

	private function site( int $user, string $name = 'Site' ): int {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB
			Lifecycle::sites_table(),
			array(
				'customer_id' => $user,
				'status'      => 'active',
				'name'        => $name,
				'address_1'   => '1 Main St',
				'city'        => 'Toronto',
				'country'     => 'CA',
				'created_gmt' => '2026-01-02 03:04:05',
				'updated_gmt' => '2026-01-02 03:04:05',
			)
		);
		return (int) $wpdb->insert_id;
	}

	private function link( int $order, int $site, int $user ): void {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB
			Lifecycle::links_table(),
			array(
				'order_id'    => $order,
				'site_id'     => $site,
				'customer_id' => $user,
				'status'      => 'processing',
				'created_gmt' => '2026-01-02 03:04:05',
			)
		);
	}

	private function rows( string $table, int $user ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE customer_id = %d", $user ) ); // phpcs:ignore WordPress.DB
	}

	public function test_export_has_sites_and_links_of_one_user(): void {
		$alice = self::factory()->user->create( array( 'user_email' => 'alice@example.com' ) );
		$bob   = self::factory()->user->create( array( 'user_email' => 'bob@example.com' ) );
		$ids   = array( $this->site( $alice, 'A1' ), $this->site( $alice, 'A2' ), $this->site( $alice, 'A3' ) );
		$this->site( $bob, 'Bob' );
		$this->link( 11, $ids[0], $alice );
		$this->link( 12, $ids[1], $alice );

		$first = Privacy::export( 'alice@example.com', 1 );
		$this->assertCount( 3, $first['data'] );
		$this->assertCount( 11, $first['data'][0]['data'] );
		$this->assertSame( 'perfportal-job-sites', $first['data'][0]['group_id'] );
		$this->assertFalse( $first['done'] );
		$second = Privacy::export( 'alice@example.com', 2 );
		$this->assertCount( 2, $second['data'] );
		$this->assertSame( 'perfportal-order-job-sites', $second['data'][0]['group_id'] );
		$this->assertSame( 'A1', $second['data'][0]['data'][1]['value'] );
		$this->assertTrue( $second['done'] );
		$this->assertStringNotContainsString( 'Bob', wp_json_encode( array( $first, $second ) ) );
	}

	public function test_export_pages_250_links(): void {
		$alice = self::factory()->user->create( array( 'user_email' => 'alice@example.com' ) );
		$ids   = array( $this->site( $alice, 'A1' ), $this->site( $alice, 'A2' ), $this->site( $alice, 'A3' ) );
		for ( $i = 1; $i <= 250; $i++ ) {
			$this->link( $i, $ids[0], $alice );
		}
		$sizes = array();
		$done  = array();
		for ( $p = 1; $p <= 4; $p++ ) {
			$r       = Privacy::export( 'alice@example.com', $p );
			$sizes[] = count( $r['data'] );
			$done[]  = $r['done'];
		}
		$this->assertSame( array( 3, 100, 100, 50 ), $sizes );
		$this->assertSame( array( false, false, false, true ), $done );
	}

	public function test_erase_removes_only_the_users_rows(): void {
		$alice = self::factory()->user->create( array( 'user_email' => 'alice@example.com' ) );
		$bob   = self::factory()->user->create( array( 'user_email' => 'bob@example.com' ) );
		$a     = $this->site( $alice );
		$b     = $this->site( $bob );
		$this->link( 1, $a, $alice );
		$this->link( 2, $b, $bob );

		$r = Privacy::erase( 'alice@example.com', 1 );
		$this->assertTrue( $r['items_removed'] );
		$this->assertFalse( $r['items_retained'] );
		$this->assertSame( array(), $r['messages'] );
		$this->assertTrue( $r['done'] );
		$this->assertSame( 0, $this->rows( Lifecycle::sites_table(), $alice ) );
		$this->assertSame( 0, $this->rows( Lifecycle::links_table(), $alice ) );
		$this->assertSame( 1, $this->rows( Lifecycle::sites_table(), $bob ) );
		$this->assertSame( 1, $this->rows( Lifecycle::links_table(), $bob ) );
	}

	public function test_unknown_email_and_missing_tables_do_nothing(): void {
		$this->assertSame(
			array(
				'data' => array(),
				'done' => true,
			),
			Privacy::export( 'nobody@example.com', 1 )
		);
		$this->assertTrue( Privacy::erase( 'nobody@example.com', 1 )['done'] );

		self::factory()->user->create( array( 'user_email' => 'alice@example.com' ) );
		delete_option( Lifecycle::OPT_VERSION );
		global $wpdb;
		$before = $wpdb->num_queries;
		$this->assertTrue( Privacy::export( 'alice@example.com', 1 )['done'] );
		$this->assertTrue( Privacy::erase( 'alice@example.com', 1 )['done'] );
		$this->assertSame( $before, $wpdb->num_queries );
	}

	public function test_single_site_deleting_a_user_removes_their_rows(): void {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single site only.' );
		}
		$alice = self::factory()->user->create( array( 'user_email' => 'alice@example.com' ) );
		$bob   = self::factory()->user->create( array( 'user_email' => 'bob@example.com' ) );
		$this->link( 1, $this->site( $alice ), $alice );
		$this->link( 2, $this->site( $bob ), $bob );

		wp_delete_user( $alice );

		$this->assertSame( 0, $this->rows( Lifecycle::sites_table(), $alice ) );
		$this->assertSame( 0, $this->rows( Lifecycle::links_table(), $alice ) );
		$this->assertSame( 1, $this->rows( Lifecycle::sites_table(), $bob ) );
		$this->assertSame( 1, $this->rows( Lifecycle::links_table(), $bob ) );
	}

	public function test_multisite_a_user_removed_from_one_site_keeps_their_rows(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$alice = self::factory()->user->create( array( 'user_email' => 'alice@example.com' ) );
		$here  = get_current_blog_id();
		$other = self::factory()->blog->create();
		add_user_to_blog( $here, $alice, 'subscriber' );
		add_user_to_blog( $other, $alice, 'subscriber' );
		$this->link( 1, $this->site( $alice, 'A' ), $alice );

		remove_user_from_blog( $alice, $here );
		Privacy::on_deleted_user( $alice ); // The user still exists on the network, so nothing is deleted.

		$this->assertSame( 1, $this->rows( Lifecycle::sites_table(), $alice ) );
		$this->assertSame( 1, $this->rows( Lifecycle::links_table(), $alice ) );
	}

	public function test_multisite_deleting_a_user_from_the_network_removes_their_rows_on_every_site(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		global $wpdb;
		$alice = self::factory()->user->create( array( 'user_email' => 'alice@example.com' ) );
		$bob   = self::factory()->user->create( array( 'user_email' => 'bob@example.com' ) );
		$here  = get_current_blog_id();
		$other = self::factory()->blog->create();
		$this->link( 1, $this->site( $alice, 'A' ), $alice );
		$this->link( 9, $this->site( $bob, 'Bob' ), $bob );
		switch_to_blog( $other );
		$site_b = $this->site( $alice, 'B' );
		$this->link( 2, $site_b, $alice );
		$this->site( $bob, 'Bob B' );
		restore_current_blog();
		// A network site without our tables is skipped without error.
		$bare = self::factory()->blog->create();
		switch_to_blog( $bare );
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::sites_table() . '`, `' . Lifecycle::links_table() . '`' ); // phpcs:ignore WordPress.DB
		delete_option( Lifecycle::OPT_VERSION );
		restore_current_blog();

		wpmu_delete_user( $alice );

		switch_to_blog( $here );
		$this->assertSame( 0, $this->rows( Lifecycle::sites_table(), $alice ) );
		$this->assertSame( 1, $this->rows( Lifecycle::sites_table(), $bob ) );
		restore_current_blog();
		switch_to_blog( $other );
		$this->assertSame( 0, $this->rows( Lifecycle::sites_table(), $alice ) );
		$this->assertSame( 0, $this->rows( Lifecycle::links_table(), $alice ) );
		$this->assertSame( 1, $this->rows( Lifecycle::sites_table(), $bob ) );
		restore_current_blog();
	}

	public function test_registered_under_the_key_and_policy_on_admin_init(): void {
		$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		$erasers   = apply_filters( 'wp_privacy_personal_data_erasers', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		$this->assertArrayHasKey( Privacy::KEY, $exporters );
		$this->assertArrayHasKey( Privacy::KEY, $erasers );
		$this->assertNotFalse( has_action( 'admin_init', array( Privacy::class, 'add_policy_text' ) ) );
	}

	public function test_policy_text_is_suggested_to_the_site_owner(): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';
		// The registration only runs in an admin request, after admin_init. Fire only our callback: the core
		// admin_init callbacks try to reach WordPress.org, which a test must not do.
		$saved                              = $GLOBALS['wp_filter']['admin_init'] ?? new \WP_Hook();
		$GLOBALS['wp_filter']['admin_init'] = new \WP_Hook(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		set_current_screen( 'dashboard' );
		try {
			add_action( 'admin_init', array( Privacy::class, 'add_policy_text' ) );
			do_action( 'admin_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		} finally {
			$GLOBALS['wp_filter']['admin_init'] = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
		// get_suggested_policy_text() lists only changes against a saved policy page, so read the registry itself.
		$registry = perfportal_accessible( new \ReflectionProperty( \WP_Privacy_Policy_Content::class, 'policy_content' ) )->getValue();
		$ours     = array_values(
			array_filter(
				(array) $registry,
				static fn( $entry ) => 'Performant Customer Portal for WooCommerce' === $entry['plugin_name']
			)
		);
		$this->assertCount( 1, $ours );
		$this->assertStringContainsString( 'save job sites in My Account', $ours[0]['policy_text'] );
		$this->assertStringContainsString( 'Customers can export their job sites as a file and import such a file.', $ours[0]['policy_text'] );
	}
}

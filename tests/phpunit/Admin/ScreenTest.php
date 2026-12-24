<?php
/**
 * Admin\Screen: access, settings saving, query budget (SPEC §8 F6, §10).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests\Admin;

use Performant\CustomerPortal\Admin\Screen;
use Performant\CustomerPortal\Jobs\RepairJob;
use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\Settings;
use Performant\CustomerPortal\Tests\Account\PortalPageTestCase;
use Performant\CustomerPortal\Tests\PortalFixture;
use WPDieException;

require_once dirname( __DIR__ ) . '/Account/PortalPageTestCase.php';
require_once dirname( __DIR__, 2 ) . '/fixtures/portal/PortalFixture.php';

/**
 * Drives render() and save() against real tables.
 */
class ScreenTest extends PortalPageTestCase {

	public function set_up() {
		parent::set_up();
		$args = array(
			'post_type'   => 'page',
			'post_status' => 'publish',
		);
		$page = self::factory()->post->create( $args );
		update_option( 'woocommerce_myaccount_page_id', $page );
	}

	public function tear_down() {
		delete_option( 'perfportal_settings' );
		delete_option( Lifecycle::OPT_KEEP );
		parent::tear_down();
	}

	/**
	 * A role without the capability.
	 *
	 * @dataProvider roles
	 * @param string $role Role.
	 */
	public function test_screen_refused( string $role ) {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		$this->expectException( WPDieException::class );
		Screen::render();
	}

	/**
	 * A role without the capability.
	 *
	 * @dataProvider roles
	 * @param string $role Role.
	 */
	public function test_post_refused_and_nothing_changes( string $role ) {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		$_POST = array(
			'_wpnonce' => wp_create_nonce( Screen::ACTION ),
			'label'    => 'Hacked',
			'slug'     => 'hacked',
		);
		try {
			Screen::handle();
			$this->fail( 'Expected a 403.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 403, (int) $e->getCode() );
		}
		$this->assertSame( 'job-sites', Settings::slug() );
	}

	public function roles(): array {
		return array(
			'subscriber' => array( 'subscriber' ),
			'customer'   => array( 'customer' ),
		);
	}

	public function test_shop_manager_sees_screen_within_query_budget() {
		$manager = self::factory()->user->create( array( 'role' => 'shop_manager' ) );
		get_userdata( $manager )->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $manager );
		global $wpdb;
		$links = Lifecycle::links_table();
		$sites = Lifecycle::sites_table();
		$mine  = 0;
		$count = static function ( $query ) use ( &$mine, $links, $sites ) {
			if ( false !== strpos( $query, $links ) || false !== strpos( $query, $sites ) ) {
				++$mine;
			}
			return $query;
		};
		add_filter( 'query', $count );
		ob_start();
		Screen::render();
		$html = ob_get_clean();
		remove_filter( 'query', $count );
		$this->assertStringContainsString( 'No job sites yet.', $html );
		$this->assertStringContainsString( 'Keep data when the plugin is deleted', $html );
		$this->assertStringContainsString( '<textarea id="perfportal-diagnostics"', $html );
		// Labelled by its heading (a11y.spec: axe-core's "label" rule).
		$this->assertStringContainsString( '<h2 id="perfportal-diagnostics-title">', $html );
		$this->assertMatchesRegularExpression( '/<textarea id="perfportal-diagnostics"[^>]* aria-labelledby="perfportal-diagnostics-title"/', $html );
		$this->assertStringContainsString( 'Job sites active: 0', $html );
		$this->assertLessThanOrEqual( 6, $mine );
	}

	public function test_screen_with_the_portal_fixture_stays_within_query_budget() {
		PortalFixture::create();
		$manager = self::factory()->user->create( array( 'role' => 'shop_manager' ) );
		get_userdata( $manager )->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $manager );
		$mine  = 0;
		$count = static function ( $query ) use ( &$mine ) {
			if ( false !== strpos( $query, Lifecycle::links_table() ) || false !== strpos( $query, Lifecycle::sites_table() ) ) {
				++$mine;
			}
			return $query;
		};
		add_filter( 'query', $count );
		ob_start();
		Screen::render();
		$html = ob_get_clean();
		remove_filter( 'query', $count );
		PortalFixture::destroy();
		$this->assertStringContainsString( 'Job sites active: 5', $html );
		$this->assertGreaterThan( 0, $mine );
		$this->assertLessThanOrEqual( 6, $mine );
	}

	public function test_used_slug_refused() {
		$post = array(
			'slug'  => 'orders',
			'label' => 'Job sites',
		);
		$this->assertSame( 'slug_used', Screen::save( $post ) );
		$this->assertSame( 'job-sites', Settings::slug() );
	}

	public function test_bad_slug_refused() {
		$this->assertSame( 'bad_slug', Screen::save( array( 'slug' => 'Not OK!' ) ) );
	}

	public function test_saves_slug_and_keep_data() {
		$post = array(
			'slug'      => 'projects',
			'label'     => 'Projects',
			'keep_data' => '1',
		);
		$this->assertSame( 'saved', Screen::save( $post ) );
		$this->assertSame( 'projects', Settings::slug() );
		$this->assertTrue( Settings::keep_data() );
		$this->assertTrue( (bool) Lifecycle::state()['flush_rewrite'] );
	}

	public function test_running_repair_shows_cancel_not_the_section_within_budget() {
		$manager = self::factory()->user->create( array( 'role' => 'shop_manager' ) );
		get_userdata( $manager )->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $manager );
		RepairJob::start();
		global $wpdb;
		$mine  = 0;
		$count = static function ( $query ) use ( &$mine ) {
			if ( false !== strpos( $query, Lifecycle::links_table() ) || false !== strpos( $query, Lifecycle::sites_table() ) ) {
				++$mine;
			}
			return $query;
		};
		add_filter( 'query', $count );
		ob_start();
		Screen::render();
		$html = ob_get_clean();
		remove_filter( 'query', $count );
		RepairJob::cancel();
		$this->assertStringContainsString( 'Checking order links: 0 of 0.', $html );
		$this->assertStringContainsString( 'value="perfportal_repair_cancel"', $html );
		$this->assertStringNotContainsString( 'Order links</h2>', $html );
		$this->assertStringNotContainsString( 'value="Repair order links"', $html );
		$this->assertLessThanOrEqual( 6, $mine );
	}

	/**
	 * Each checkbox label is printed once, so a screen reader does not read it twice (issue #29).
	 */
	public function test_checkbox_labels_appear_once() {
		$manager = self::factory()->user->create( array( 'role' => 'shop_manager' ) );
		get_userdata( $manager )->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $manager );
		ob_start();
		Screen::render();
		$html = ob_get_clean();
		// The Copy diagnostics textarea repeats the labels as plain text; only the form's markup matters here.
		preg_match( '#<form.*</form>#s', $html, $form );

		$labels = array(
			'Offer job sites at checkout',
			'Show the job site in order emails',
			'Keep data when the plugin is deleted',
		);
		foreach ( $labels as $label ) {
			$this->assertSame( 1, substr_count( $form[0], $label ), $label );
		}
	}

	public function test_idle_screen_offers_the_section() {
		$manager = self::factory()->user->create( array( 'role' => 'shop_manager' ) );
		get_userdata( $manager )->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $manager );
		ob_start();
		Screen::render();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'Order links</h2>', $html );
		$this->assertStringContainsString( '200 links at a time', $html );
	}
}

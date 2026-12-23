<?php
/**
 * The access matrix for F1 (SPEC §12): every server route, as a logged-out visitor, bob, sam and alice.
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests;

use Performant\CustomerPortal\Account\Endpoint;
use Performant\CustomerPortal\Account\SiteForms;
use Performant\CustomerPortal\Admin\Screen;
use Performant\CustomerPortal\Jobs\RepairJob;
use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\Settings;
use Performant\CustomerPortal\SiteRepository;
use Performant\CustomerPortal\Tests\Account\PortalPageTestCase;
use WPDieException;

require_once __DIR__ . '/Account/PortalPageTestCase.php';
require_once dirname( __DIR__ ) . '/fixtures/portal/PortalFixture.php';

/**
 * One test per matrix row, each run for every column.
 */
class AccessMatrixTest extends PortalPageTestCase {

	/**
	 * Ids by name, from the fixture.
	 *
	 * @var array<string,mixed>
	 */
	private $ids;

	public function set_up() {
		parent::set_up();
		$this->ids   = PortalFixture::create();
		$this->alice = $this->ids['users']['alice'];
		// The test suite's roles lack WooCommerce's capabilities, as ScreenTest finds too.
		get_userdata( $this->ids['users']['sam'] )->add_cap( 'manage_woocommerce' );
	}

	public function tear_down() {
		PortalFixture::destroy();
		delete_option( 'perfportal_settings' );
		parent::tear_down();
	}

	/**
	 * The columns: a user key, or 'visitor' for no one.
	 *
	 * @return array<string,array<int,string>>
	 */
	public static function columns(): array {
		return array(
			'logged-out' => array( 'visitor' ),
			'bob'        => array( 'bob' ),
			'sam'        => array( 'sam' ),
			'alice'      => array( 'alice' ),
		);
	}

	private function act_as( string $who ): void {
		wp_set_current_user( 'visitor' === $who ? 0 : $this->ids['users'][ $who ] );
	}

	/**
	 * Every job site and link row, to compare before and after.
	 *
	 * @return array<string,mixed>
	 */
	private function snapshot(): array {
		global $wpdb;
		return array(
			$wpdb->get_results( 'SELECT * FROM `' . Lifecycle::sites_table() . '` ORDER BY id', ARRAY_A ), // phpcs:ignore WordPress.DB
			$wpdb->get_results( 'SELECT * FROM `' . Lifecycle::links_table() . '` ORDER BY order_id', ARRAY_A ), // phpcs:ignore WordPress.DB
		);
	}

	private function page_html( array $route ): string {
		Endpoint::set_route( $route );
		return $this->capture( array( Endpoint::class, 'content' ) );
	}

	/**
	 * One column.
	 *
	 * @dataProvider columns
	 * @param string $who Column.
	 */
	public function test_list( string $who ) {
		$this->act_as( $who );
		$route = Endpoint::route( '' );
		if ( 'visitor' === $who ) {
			$this->assertSame( 'logged-out', $route['view'] );
			$html = $this->page_html( $route );
			$this->assertSame( '', $html );
			return;
		}
		$html  = $this->page_html( $route );
		$names = array(
			'alice' => 'Smith residence',
			'bob'   => 'Bob depot',
			'sam'   => 'Sam shed',
		);
		$this->assertStringContainsString( $names[ $who ], $html );
		foreach ( array_diff_key( $names, array( $who => 1 ) ) as $other ) {
			$this->assertStringNotContainsString( $other, $html );
		}
		$this->assertSame( 'alice' === $who, str_contains( $html, 'Lake house' ) );
	}

	/**
	 * One column.
	 *
	 * @dataProvider columns
	 * @param string $who Column.
	 */
	public function test_site_page_and_edit_form( string $who ) {
		$id = $this->ids['sites']['smith'];
		$this->act_as( $who );
		foreach ( array( $id . '/', $id . '/edit/' ) as $value ) {
			$route = Endpoint::route( $value );
			if ( 'visitor' === $who ) {
				$this->assertSame( 'logged-out', $route['view'] );
				$this->assertStringNotContainsString( 'Smith residence', $this->page_html( $route ) );
				continue;
			}
			if ( 'alice' === $who ) {
				$this->assertSame( 200, $route['status'], $value );
				$this->assertStringContainsString( 'Smith residence', $this->page_html( $route ), $value );
				continue;
			}
			$missing = Endpoint::route( '999999' . ( str_ends_with( $value, 'edit/' ) ? '/edit/' : '/' ) );
			$this->assertSame( 'site-not-found', $route['view'], $value );
			$this->assertSame( 404, $route['status'], $value );
			$this->assertSame( $missing, $route, $value );
			$html = $this->page_html( $route );
			$this->assertSame( $this->page_html( $missing ), $html, $value );
			$this->assertStringNotContainsString( 'Smith residence', $html );
			$this->assertStringNotContainsString( 'Oak St', $html );
		}
	}

	/**
	 * Post one action the way SiteForms receives it.
	 *
	 * @param string $who    Column.
	 * @param string $action save, archive, restore or remove.
	 * @return array<string,mixed>|null The handle() result; null when the handler does nothing (logged out).
	 */
	private function post( string $who, string $action ): ?array {
		$post = array(
			'perfportal_action'    => $action,
			'perfportal_site_id'   => (string) $this->ids['sites']['smith'],
			'perfportal_name'      => 'Changed by ' . $who,
			'perfportal_reference' => 'X-1',
			'shipping_country'     => 'CA',
			'shipping_address_1'   => '1 Changed St',
			'shipping_city'        => 'Toronto',
			'shipping_state'       => 'ON',
			'shipping_postcode'    => 'M4C 1A1',
		);
		$this->act_as( $who );
		if ( 'visitor' === $who ) {
			$_POST                     = $post;
			$_SERVER['REQUEST_METHOD'] = 'POST';
			SiteForms::maybe_handle();
			unset( $_POST );
			$_SERVER['REQUEST_METHOD'] = 'GET';
			return null;
		}
		return SiteForms::handle( get_current_user_id(), $post );
	}

	/**
	 * One column.
	 *
	 * @dataProvider columns
	 * @param string $who Column.
	 */
	public function test_post_actions( string $who ) {
		foreach ( array( 'save', 'archive', 'restore', 'remove' ) as $action ) {
			$before = $this->snapshot();
			$result = $this->post( $who, $action );
			if ( 'alice' === $who ) {
				// Allowed as F1 says: save and archive change her row; remove is refused only because the job site has orders.
				$this->assertNotSame( 'Job site not found.', $result['notice'], $action );
				continue;
			}
			$this->assertSame( $before, $this->snapshot(), "$who $action changed something" );
			if ( null !== $result ) {
				$this->assertSame( 'Job site not found.', $result['notice'], "$who $action" );
			}
		}
		if ( 'alice' === $who ) {
			$site = SiteRepository::find_for_customer( $this->ids['sites']['smith'], $this->alice );
			$this->assertSame( 'Changed by alice', $site['name'] );
			$this->assertNotNull( $site );
		}
	}

	/**
	 * One column.
	 *
	 * @dataProvider columns
	 * @param string $who Column.
	 */
	public function test_our_screen( string $who ) {
		$this->act_as( $who );
		$before = get_option( 'perfportal_settings' );
		if ( 'sam' === $who ) {
			$this->assertStringContainsString( 'Customer Portal', $this->capture( array( Screen::class, 'render' ) ) );
			return;
		}
		try {
			Screen::render();
			$this->fail( 'The screen was shown to ' . $who );
		} catch ( WPDieException $e ) {
			$this->assertSame( 403, $e->getCode() ? (int) $e->getCode() : 403 );
		}
		// The save route, with a valid nonce for that user: still refused.
		$_POST = array(
			'_wpnonce' => wp_create_nonce( Screen::ACTION ),
			'label'    => 'Hacked',
			'slug'     => 'hacked',
		);
		try {
			Screen::handle();
			$this->fail( 'The settings were saved for ' . $who );
		} catch ( WPDieException $e ) {
			$this->assertStringContainsString( 'not allowed', $e->getMessage() );
		}
		unset( $_POST );
		Settings::forget_cache();
		$this->assertSame( $before, get_option( 'perfportal_settings' ) );
		$this->assertNotSame( 'hacked', Settings::slug() );
	}

	/**
	 * Run an action, catching its redirect.
	 *
	 * @param callable $handler The handler.
	 * @return string The redirect address, or the die message.
	 */
	private function run_action( callable $handler ): string {
		$catch = static function ( $location ) {
			throw new \RuntimeException( 'redirect:' . $location ); // phpcs:ignore WordPress.Security.EscapeOutput
		};
		add_filter( 'wp_redirect', $catch );
		try {
			$handler();
			return '';
		} catch ( WPDieException $e ) {
			return 'die:' . $e->getCode();
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		} finally {
			remove_filter( 'wp_redirect', $catch );
		}
	}

	/**
	 * Both repair actions with a wrong nonce: 403, nothing starts or stops. Sam with the nonce is let through.
	 *
	 * @dataProvider columns
	 * @param string $who Column.
	 */
	public function test_repair_actions( string $who ) {
		$this->act_as( $who );
		$handlers = array(
			Screen::REPAIR => array( Screen::class, 'handle_repair' ),
			Screen::CANCEL => array( Screen::class, 'handle_cancel' ),
		);
		foreach ( $handlers as $action => $handler ) {
			$_POST = array( '_wpnonce' => 'wrong' );
			$this->assertSame( 'die:403', $this->run_action( $handler ), $who . ' ' . $action );
			$this->assertFalse( RepairJob::status()['running'] );
		}
		if ( 'sam' !== $who ) {
			$_POST = array( '_wpnonce' => wp_create_nonce( Screen::REPAIR ) );
			$this->assertSame( 'die:403', $this->run_action( $handlers[ Screen::REPAIR ] ) );
			$this->assertFalse( RepairJob::status()['running'] );
			unset( $_POST );
			return;
		}
		$_POST = array( '_wpnonce' => wp_create_nonce( Screen::REPAIR ) );
		$this->assertStringStartsWith( 'redirect:', $this->run_action( $handlers[ Screen::REPAIR ] ) );
		$this->assertTrue( RepairJob::status()['running'] );
		$again = $this->run_action( $handlers[ Screen::REPAIR ] );
		$this->assertStringContainsString( 'perfportal_notice=repair_running', $again );
		$_GET['perfportal_notice'] = 'repair_running';
		$this->assertStringContainsString( 'A repair is already running.', $this->capture( array( Screen::class, 'render' ) ) );
		unset( $_GET['perfportal_notice'] );
		$_POST = array( '_wpnonce' => wp_create_nonce( Screen::CANCEL ) );
		$this->assertStringStartsWith( 'redirect:', $this->run_action( $handlers[ Screen::CANCEL ] ) );
		$this->assertFalse( RepairJob::status()['running'] );
		unset( $_POST );
	}
}

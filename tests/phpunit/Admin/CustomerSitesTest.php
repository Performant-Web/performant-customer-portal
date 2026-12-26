<?php
/**
 * Admin\CustomerSites: the staff job-sites screen's reads (SPEC §8 F11).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests\Admin;

use Performant\CustomerPortal\Admin\CustomerSites;
use Performant\CustomerPortal\Http\NoCache;
use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\Settings;
use Performant\CustomerPortal\SiteRepository;
use Performant\CustomerPortal\Tests\Account\PortalPageTestCase;

require_once dirname( __DIR__ ) . '/Account/PortalPageTestCase.php';

/**
 * Renders the page against real tables, as shop staff.
 */
class CustomerSitesTest extends PortalPageTestCase {

	/**
	 * Another customer.
	 *
	 * @var int
	 */
	private $bob;

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WC_Order' ) ) {
			$this->markTestSkipped( 'WooCommerce is not loaded.' );
		}
		$this->bob = self::factory()->user->create();
		$sam       = self::factory()->user->create_and_get( array( 'role' => 'shop_manager' ) );
		$sam->add_cap( 'edit_shop_orders' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
		wp_set_current_user( $sam->ID );
	}

	public function tear_down() {
		Settings::forget_cache();
		parent::tear_down();
	}

	private function page( array $request ): string {
		return $this->capture(
			function () use ( $request ) {
				CustomerSites::render( array_map( 'strval', $request ) );
			}
		);
	}

	private function bobs_site(): int {
		return SiteRepository::insert(
			$this->bob,
			array(
				'name'      => 'Bob secret yard',
				'address_1' => '9 Hidden Lane',
				'city'      => 'Leeds',
				'country'   => 'GB',
			)
		);
	}

	public function test_list_is_alices_only_and_paged() {
		$this->many( 21 );
		$this->bobs_site();
		$name = get_userdata( $this->alice )->display_name;
		$html = $this->page( array( 'customer' => $this->alice ) );
		$this->assertStringContainsString( 'Job sites for ' . esc_html( $name ), $html );
		$this->assertSame( 20, substr_count( $html, '<tr>' ) - 1 );
		$this->assertStringNotContainsString( 'Bob secret yard', $html );
		$this->assertStringContainsString( 'paged=2', $html );
	}

	public function test_archived_view() {
		$id = $this->smith( array( 'name' => 'Old yard' ) );
		$this->smith( array( 'name' => 'Live yard' ) );
		SiteRepository::set_status( $id, $this->alice, 'archived' );
		$html = $this->page(
			array(
				'customer' => $this->alice,
				'view'     => 'archived',
			)
		);
		$this->assertStringContainsString( 'Old yard', $html );
		$this->assertStringNotContainsString( 'Live yard', $html );
	}

	public function test_edit_of_another_customers_site_is_not_found() {
		$bobs = $this->bobs_site();
		$html = $this->page(
			array(
				'customer' => $this->alice,
				'view'     => 'edit',
				'site'     => $bobs,
			)
		);
		$this->assertStringContainsString( 'Job site not found.', $html );
		$this->assertStringNotContainsString( 'Bob secret yard', $html );
		$this->assertStringNotContainsString( '9 Hidden Lane', $html );
	}

	public function test_edit_form_is_filled() {
		$id   = $this->smith();
		$html = $this->page(
			array(
				'customer' => $this->alice,
				'view'     => 'edit',
				'site'     => $id,
			)
		);
		$this->assertStringContainsString( 'value="Smith residence"', $html );
		$this->assertStringContainsString( 'name="perfportal_reference"', $html );
	}

	public function test_new_form_draws_the_fields() {
		$html = $this->page(
			array(
				'customer' => $this->alice,
				'view'     => 'new',
			)
		);
		foreach ( array( 'perfportal_name', 'perfportal_reference', 'shipping_address_1', 'shipping_city', 'shipping_postcode' ) as $field ) {
			$this->assertStringContainsString( $field, $html );
		}
	}

	public function test_refused_customers_show_text_and_no_data() {
		$this->smith( array( 'name' => 'Alice private yard' ) );
		$this->bobs_site();
		$guest = $this->page( array( 'customer' => 0 ) );
		$this->assertStringContainsString( 'Customer not found.', $guest );
		$unknown = $this->page( array( 'customer' => 999999 ) );
		$this->assertStringContainsString( 'Customer not found.', $unknown );
		$alice  = $this->alice;
		$refuse = function ( $enabled, $user ) use ( $alice ) {
			return (int) $user->ID === $alice ? false : $enabled;
		};
		add_filter( 'perfportal_enabled_for_user', $refuse, 10, 2 );
		Settings::forget_cache();
		$off = $this->page( array( 'customer' => $this->alice ) );
		remove_filter( 'perfportal_enabled_for_user', $refuse, 10 );
		$this->assertStringContainsString( "Job sites aren't available for this customer.", html_entity_decode( $off, ENT_QUOTES ) );
		foreach ( array( $guest, $unknown, $off ) as $html ) {
			$this->assertStringNotContainsString( 'Alice private yard', $html );
			$this->assertStringNotContainsString( 'Bob secret yard', $html );
		}
	}

	public function test_empty_and_cap_states() {
		$name = get_userdata( $this->alice )->display_name;
		$html = $this->page( array( 'customer' => $this->alice ) );
		$this->assertStringContainsString( esc_html( $name ) . ' hasn&#039;t added any job sites yet.', $html );
		$this->assertStringContainsString( 'Add a job site', $html );
		$this->smith();
		$this->smith( array( 'name' => 'Second' ) );
		$cap  = fn() => 2;
		add_filter( 'perfportal_max_sites_per_customer', $cap );
		$full = $this->page( array( 'customer' => $this->alice ) );
		remove_filter( 'perfportal_max_sites_per_customer', $cap );
		$this->assertStringContainsString( 'This customer has 2 job sites.', $full );
		$this->assertStringNotContainsString( 'Add a job site', $full );
	}

	public function test_no_cache_and_query_budget() {
		$this->many( 21 );
		$ours  = 0;
		$count = function ( $sql ) use ( &$ours ) {
			if ( false !== strpos( $sql, Lifecycle::sites_table() ) || false !== strpos( $sql, Lifecycle::links_table() ) ) {
				++$ours;
			}
			return $sql;
		};
		add_filter( 'query', $count );
		$this->page( array( 'customer' => $this->alice ) );
		remove_filter( 'query', $count );
		$this->assertLessThanOrEqual( 3, $ours );

		CustomerSites::add_page();
		$hook = get_plugin_page_hookname( CustomerSites::PAGE, 'woocommerce' );
		$this->assertNotFalse( has_action( 'load-' . $hook, array( NoCache::class, 'send' ) ) );
		do_action( 'load-' . $hook ); // phpcs:ignore WordPress.NamingConventions -- WordPress's own hook.
		$this->assertTrue( NoCache::sent() );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
	}

	public function test_tables_not_ready_show_text_and_no_data() {
		$this->smith( array( 'name' => 'Alice private yard' ) );
		delete_option( Lifecycle::OPT_VERSION ); // The version option is what ready() reads; tear_down removes it again.
		$html = html_entity_decode( $this->page( array( 'customer' => $this->alice ) ), ENT_QUOTES );
		$this->assertStringContainsString( "Job sites aren't available right now. Please try again later.", $html );
		$this->assertStringNotContainsString( 'Alice private yard', $html );
		$this->assertStringNotContainsString( 'Job sites for ', $html );
	}

	public function test_edit_of_an_archived_site_shows_restore_notice_and_no_form() {
		$id = $this->smith( array( 'name' => 'Old yard' ) );
		SiteRepository::set_status( $id, $this->alice, 'archived' );
		$html = html_entity_decode(
			$this->page(
				array(
					'customer' => $this->alice,
					'view'     => 'edit',
					'site'     => $id,
				)
			),
			ENT_QUOTES
		);
		$this->assertStringContainsString( 'Restore it to edit it.', $html );
		$this->assertStringContainsString( 'Old yard', $html );
		$this->assertStringNotContainsString( 'name="perfportal_name"', $html );
		$this->assertStringNotContainsString( 'name="perfportal_reference"', $html );
	}

	public function test_menu_item_is_removed() {
		global $submenu;
		$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- A clean menu for the test.
		CustomerSites::add_page();
		$this->assertContains( CustomerSites::PAGE, array_column( $submenu['woocommerce'], 2 ) );
		CustomerSites::hide_menu_item();
		$this->assertNotContains( CustomerSites::PAGE, array_column( $submenu['woocommerce'], 2 ) );
	}
}

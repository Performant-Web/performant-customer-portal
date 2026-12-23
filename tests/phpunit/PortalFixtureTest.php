<?php
/**
 * The portal lab's product fixture (SPEC §12).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests;

use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\SiteRepository;
use Performant\CustomerPortal\Tests\Account\PortalPageTestCase;

require_once __DIR__ . '/Account/PortalPageTestCase.php';
require_once dirname( __DIR__ ) . '/fixtures/portal/PortalFixture.php';

/**
 * The fixture's create() and destroy().
 */
class PortalFixtureTest extends PortalPageTestCase {

	public function tear_down() {
		PortalFixture::destroy();
		parent::tear_down();
	}

	private function links( int $customer ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM `' . Lifecycle::links_table() . '` WHERE customer_id = %d', $customer ) ); // phpcs:ignore WordPress.DB
	}

	public function test_create_makes_users_sites_products_and_links() {
		$ids = PortalFixture::create();
		$u   = $ids['users'];
		$this->assertContains( 'customer', get_userdata( $u['alice'] )->roles );
		$this->assertContains( 'customer', get_userdata( $u['bob'] )->roles );
		$this->assertContains( 'shop_manager', get_userdata( $u['sam'] )->roles );
		$this->assertContains( 'administrator', get_userdata( $u['admin'] )->roles );

		$this->assertSame( array( 'Lake house', 'Smith residence' ), array_column( SiteRepository::page_for_customer( $u['alice'], 'active', 1 ), 'name' ) );
		$this->assertSame( array( 'Old job' ), array_column( SiteRepository::page_for_customer( $u['alice'], 'archived', 1 ), 'name' ) );
		$this->assertSame( array( 'Bob depot', 'Bob yard' ), array_column( SiteRepository::page_for_customer( $u['bob'], 'active', 1 ), 'name' ) );
		$this->assertSame( array( 'Sam shed' ), array_column( SiteRepository::page_for_customer( $u['sam'], 'active', 1 ), 'name' ) );

		$this->assertSame( 'simple', wc_get_product( $ids['products']['simple'] )->get_type() );
		$this->assertSame( 'variable', wc_get_product( $ids['products']['variable'] )->get_type() );
		$this->assertSame( 'yes', get_option( 'woocommerce_calc_taxes' ) );

		$this->assertCount( 7, $ids['orders']['alice'] );
		$this->assertSame( 5, $this->links( $u['alice'] ) );
		$this->assertSame( 2, $this->links( $u['bob'] ) );
		$trashed = wc_get_order( $ids['orders']['alice'][6] );
		$this->assertSame( 'trash', $trashed->get_status() );
	}

	public function test_destroy_removes_them_all() {
		$ids = PortalFixture::create();
		PortalFixture::destroy();
		$this->assertFalse( get_user_by( 'login', 'alice' ) );
		$this->assertFalse( get_user_by( 'login', 'portaladmin' ) );
		$this->assertSame( 0, SiteRepository::store_count() );
		$this->assertSame( 0, $this->links( $ids['users']['alice'] ) );
		$this->assertFalse( wc_get_product( $ids['products']['simple'] ) );
		$this->assertFalse( wc_get_order( $ids['orders']['bob'][0] ) );
		$this->assertFalse( get_option( PortalFixture::OPTION ) );
	}
}

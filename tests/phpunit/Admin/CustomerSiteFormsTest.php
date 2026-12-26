<?php
/**
 * Admin\CustomerSiteForms: the staff POST actions (SPEC §8 F11, §13).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests\Admin;

use Performant\CustomerPortal\Admin\CustomerSiteForms;
use Performant\CustomerPortal\Admin\CustomerSites;
use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\Settings;
use Performant\CustomerPortal\SiteRepository;
use Performant\CustomerPortal\Tests\Account\PortalPageTestCase;

require_once dirname( __DIR__ ) . '/Account/PortalPageTestCase.php';

/**
 * Drives handle() as shop staff against real tables.
 */
class CustomerSiteFormsTest extends PortalPageTestCase {

	/**
	 * Another customer.
	 *
	 * @var int
	 */
	private $bob;

	/**
	 * Mail and HTTP requests seen during a test.
	 *
	 * @var int
	 */
	private $outside = 0;

	public function set_up() {
		parent::set_up();
		$this->bob = self::factory()->user->create();
		$sam       = self::factory()->user->create_and_get( array( 'role' => 'shop_manager' ) );
		$sam->add_cap( 'edit_shop_orders' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
		wp_set_current_user( $sam->ID );
		$count = function ( $pre ) {
			++$this->outside;
			return true === $pre || false === $pre ? true : $pre;
		};
		add_filter( 'pre_wp_mail', $count );
		add_filter( 'pre_http_request', $count );
	}

	public function tear_down() {
		Settings::forget_cache();
		parent::tear_down();
	}

	private function form( array $extra = array() ): array {
		return array_merge(
			array(
				'perfportal_name'    => 'Pier 3',
				'shipping_country'   => 'CA',
				'shipping_address_1' => '1 Dock Rd',
				'shipping_city'      => 'Toronto',
				'shipping_state'     => 'ON',
				'shipping_postcode'  => 'M4C 1A1',
			),
			$extra
		);
	}

	private function act( int $customer, string $action, int $id = 0, array $extra = array(), ?string $nonce_action = null ): array {
		return CustomerSiteForms::handle(
			$customer,
			array_merge(
				$extra,
				array(
					'perfportal_action'  => $action,
					'perfportal_site_id' => (string) $id,
					'perfportal_nonce'   => wp_create_nonce( CustomerSites::nonce_action( $customer, $nonce_action ?? $action ) ),
				)
			)
		);
	}

	private function row( int $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM `' . Lifecycle::sites_table() . '` WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
	}

	private function code( array $result ): string {
		wp_parse_str( (string) wp_parse_url( $result['redirect'], PHP_URL_QUERY ), $args );
		return (string) ( $args['perfportal_notice'] ?? '' );
	}

	public function test_new_site_is_alices_and_leaves_orders_alone() {
		$this->link( 104, $this->smith(), 'open', '2026-01-01 00:00:00' );
		$before = $this->row_dump();
		$result = $this->act( $this->alice, 'save', 0, $this->form() );
		$this->assertSame( 'saved', $this->code( $result ) );
		$this->assertSame( 'Job site saved.', $result['notice'] );
		$mine = array_column( SiteRepository::active_for_customer( $this->alice ), 'name' );
		$this->assertContains( 'Pier 3', $mine );
		$id = (int) array_search( 'Pier 3', array_column( SiteRepository::active_for_customer( $this->alice ), 'name', 'id' ), true );
		$this->assertSame( $this->alice, (int) SiteRepository::find_for_customer( $id, $this->alice )['customer_id'] );
		$this->assertSame( array(), SiteRepository::active_for_customer( $this->bob ) );
		$this->assertSame( $before['links'], $this->row_dump()['links'] );
		$this->assertSame( 0, $this->outside );
	}

	private function row_dump(): array {
		global $wpdb;
		return array( 'links' => $wpdb->get_results( 'SELECT * FROM `' . Lifecycle::links_table() . '` ORDER BY order_id', ARRAY_A ) ); // phpcs:ignore WordPress.DB
	}

	public function test_archive_hides_it_and_keeps_links() {
		$id = $this->smith();
		$this->link( 104, $id, 'open', '2026-01-01 00:00:00' );
		$before = $this->row_dump();
		$result = $this->act( $this->alice, 'archive', $id );
		$this->assertSame( 'archived', $this->code( $result ) );
		$this->assertSame( 'archived', $this->row( $id )['status'] );
		$this->assertSame( array(), SiteRepository::active_for_customer( $this->alice ) );
		$this->assertSame( $before, $this->row_dump() );
		$this->assertSame( 'restored', $this->code( $this->act( $this->alice, 'restore', $id ) ) );
		$this->assertSame( 'active', $this->row( $id )['status'] );
	}

	public function test_restore_is_refused_when_the_name_is_taken() {
		$id = $this->smith( array( 'status' => 'archived' ) );
		SiteRepository::set_status( $id, $this->alice, 'archived' );
		$this->smith();
		$result = $this->act( $this->alice, 'restore', $id );
		$this->assertSame( 'restore_name', $this->code( $result ) );
		$this->assertSame( 'archived', $this->row( $id )['status'] );
	}

	public function test_remove_with_a_linked_order_keeps_the_row() {
		$id = $this->smith();
		$this->link( 104, $id, 'open', '2026-01-01 00:00:00' );
		$result = $this->act( $this->alice, 'remove', $id );
		$this->assertSame( 'has_orders', $this->code( $result ) );
		$this->assertStringContainsString( "can't be removed", $result['notice'] );
		$this->assertNotNull( $this->row( $id ) );
		$free = SiteRepository::insert(
			$this->alice,
			array(
				'name'      => 'Free',
				'address_1' => '1 St',
				'city'      => 'Leeds',
				'country'   => 'GB',
			)
		);
		$this->assertSame( 'removed', $this->code( $this->act( $this->alice, 'remove', $free ) ) );
		$this->assertNull( $this->row( $free ) );
	}

	public function test_another_customers_site_is_not_found_and_unchanged() {
		$id     = $this->smith();
		$before = $this->row( $id );
		foreach ( array( 'save', 'archive', 'remove' ) as $action ) {
			$result = $this->act( $this->bob, $action, $id, $this->form() );
			$this->assertSame( 'Job site not found.', $result['notice'], $action );
			$this->assertSame( 'not_found', $this->code( $result ) );
		}
		$this->assertSame( $before, $this->row( $id ) );
	}

	public function test_bad_nonce_changes_nothing() {
		$id     = $this->smith();
		$before = $this->row( $id );
		$other  = wp_create_nonce( CustomerSites::nonce_action( $this->bob, 'archive' ) );
		$cases  = array(
			'junk'     => array( 'perfportal_nonce' => 'x' ),
			'bob'      => array( 'perfportal_nonce' => $other ),
			'a_action' => array( 'perfportal_nonce' => wp_create_nonce( CustomerSites::nonce_action( $this->alice, 'restore' ) ) ),
			'none'     => array(),
		);
		foreach ( $cases as $name => $extra ) {
			$post   = array_merge(
				array(
					'perfportal_action'  => 'archive',
					'perfportal_site_id' => (string) $id,
				),
				$extra
			);
			$result = CustomerSiteForms::handle( $this->alice, $post );
			$this->assertSame( 'expired', $this->code( $result ), $name );
			$this->assertSame( 'This page has expired. Please try again.', $result['notice'] );
		}
		$this->assertSame( $before, $this->row( $id ) );
		$this->assertSame( 'This page has expired. Please try again.', CustomerSiteForms::notice( 'expired', $this->alice, 0 )['text'] );
	}

	public function test_unusable_customers_change_nothing() {
		foreach ( array( 0, 999999 ) as $customer ) {
			$result = $this->act( $customer, 'save', 0, $this->form() );
			$this->assertSame( 'Customer not found.', $result['notice'] );
		}
		$this->assertSame( 0, SiteRepository::store_count() );
	}

	public function test_field_errors_reshow_the_form_with_values() {
		$result = $this->act( $this->alice, 'save', 0, $this->form( array( 'perfportal_name' => '' ) ) );
		$this->assertSame( '', $result['redirect'] );
		$this->assertNotEmpty( $result['errors'] );
		$this->assertSame( '1 Dock Rd', $result['values']['address_1'] );
		$this->assertSame( 0, SiteRepository::store_count() );
	}

	public function test_customer_cap_text_and_nothing_inserted() {
		add_filter( 'perfportal_max_sites_per_customer', fn() => 2 );
		$this->smith();
		$this->smith( array( 'name' => 'Two' ) );
		$result = $this->act( $this->alice, 'save', 0, $this->form() );
		$this->assertSame( 'cap', $this->code( $result ) );
		$this->assertSame( "This customer has 2 job sites. Only job sites with no orders in the store's records can be removed.", $result['notice'] );
		$this->assertSame( 2, SiteRepository::store_count() );
	}

	public function test_notice_codes_are_fixed_texts() {
		$this->assertNull( CustomerSiteForms::notice( '<b>x</b>', $this->alice, 0 ) );
		$this->assertSame( 'success', CustomerSiteForms::notice( 'saved', $this->alice, 0 )['type'] );
	}

	public function test_no_mail_and_no_http_during_any_action() {
		$id = $this->smith();
		$this->act( $this->alice, 'archive', $id );
		$this->act( $this->alice, 'restore', $id );
		$this->act( $this->alice, 'save', $id, $this->form( array( 'perfportal_name' => 'Renamed' ) ) );
		$this->act( $this->alice, 'remove', $id );
		$this->assertSame( 0, $this->outside );
	}
}

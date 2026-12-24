<?php
/**
 * SiteForms: save, archive, restore, remove (SPEC §8 F1, §13).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests\Account;

use Performant\CustomerPortal\Account\Endpoint;
use Performant\CustomerPortal\Account\SiteForms;
use Performant\CustomerPortal\Account\SitesPage;
use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\SiteRepository;

require_once __DIR__ . '/PortalPageTestCase.php';

/**
 * Drives handle() against real tables.
 */
class SiteFormsTest extends PortalPageTestCase {

	/**
	 * Another customer.
	 *
	 * @var int
	 */
	private $bob;

	public function set_up() {
		parent::set_up();
		$this->bob = self::factory()->user->create();
	}

	private function form( array $extra = array() ): array {
		return array_merge(
			array(
				'perfportal_action'    => 'save',
				'perfportal_site_id'   => '0',
				'perfportal_name'      => 'Smith residence',
				'perfportal_reference' => 'J-104',
				'shipping_country'     => 'CA',
				'shipping_address_1'   => '12 Oak St',
				'shipping_city'        => 'Toronto',
				'shipping_state'       => 'ON',
				'shipping_postcode'    => 'M4C 1A1',
			),
			$extra
		);
	}

	private function act( int $who, string $action, int $id, array $extra = array() ): array {
		return SiteForms::handle(
			$who,
			array_merge(
				$extra,
				array(
					'perfportal_action'  => $action,
					'perfportal_site_id' => (string) $id,
				)
			)
		);
	}

	private function row( int $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM `' . Lifecycle::sites_table() . '` WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
	}

	private function total(): int {
		return SiteRepository::store_count();
	}

	public function test_valid_new_save_adds_one_active_row() {
		$result = SiteForms::handle( $this->alice, $this->form() );
		$this->assertSame( 'Job site saved.', $result['notice'] );
		$this->assertSame( 'success', $result['type'] );
		$this->assertSame( 1, $this->total() );
		$site = SiteRepository::page_for_customer( $this->alice, 'active', 1 )[0];
		$this->assertSame( Endpoint::url( $site['id'] . '/' ), $result['redirect'] );
	}

	public function test_duplicate_name_is_a_field_error() {
		$this->smith( array( 'name' => 'Smith Residence' ) );
		$result = SiteForms::handle( $this->alice, $this->form( array( 'perfportal_name' => 'smith residence' ) ) );
		$this->assertSame( '', $result['redirect'] );
		$this->assertSame( 'You already have a job site called “smith residence”.', $result['errors']['name'] );
		$this->assertSame( 1, $this->total() );
	}

	public function test_another_customer_gets_not_found_and_nothing_changes() {
		$id     = $this->smith();
		$before = $this->row( $id );
		foreach ( array( 'archive', 'restore', 'remove', 'save' ) as $action ) {
			$result = $this->act( $this->bob, $action, $id, $this->form() );
			$this->assertSame( 'Job site not found.', $result['notice'], $action );
			$this->assertSame( $before, $this->row( $id ), $action );
		}
		$this->assertSame( 'Job site not found.', $this->act( $this->alice, 'archive', 999 )['notice'] );
	}

	public function test_saving_twice_changes_only_updated_gmt() {
		$id    = $this->smith();
		$first = $this->act( $this->alice, 'save', $id, $this->form() );
		$row_1 = $this->row( $id );
		$again = $this->act( $this->alice, 'save', $id, $this->form() );
		$row_2 = $this->row( $id );
		$this->assertSame( 'Job site saved.', $first['notice'] );
		$this->assertSame( 'Job site saved.', $again['notice'] );
		unset( $row_1['updated_gmt'], $row_2['updated_gmt'] );
		$this->assertSame( $row_1, $row_2 );
	}

	public function test_saving_an_archived_job_site_is_refused() {
		$id = $this->smith();
		SiteRepository::set_status( $id, $this->alice, 'archived' );
		$result = $this->act( $this->alice, 'save', $id, $this->form( array( 'perfportal_name' => 'Other' ) ) );
		$this->assertSame( 'Restore it to edit it.', $result['notice'] );
		$this->assertSame( 'Smith residence', $this->row( $id )['name'] );
	}

	public function test_archive_and_archive_again() {
		$id = $this->smith();
		$a  = $this->act( $this->alice, 'archive', $id );
		$b  = $this->act( $this->alice, 'archive', $id );
		$this->assertSame( "Job site archived. It won't be offered at checkout.", $a['notice'] );
		$this->assertSame( $a['notice'], $b['notice'] );
		$this->assertSame( 'archived', $this->row( $id )['status'] );
	}

	public function test_return_target_is_one_of_two_fixed_places() {
		$id   = $this->smith();
		$site = $this->act( $this->alice, 'archive', $id, array( 'perfportal_return' => 'site' ) );
		$this->assertSame( Endpoint::url( $id . '/' ), $site['redirect'] );
		$evil = $this->act( $this->alice, 'restore', $id, array( 'perfportal_return' => 'https://evil.example/' ) );
		$this->assertSame( Endpoint::url( '', array( 'view' => 'archived' ) ), $evil['redirect'] );
	}

	public function test_restore_and_name_clash() {
		$id = $this->smith();
		$this->act( $this->alice, 'archive', $id );
		$this->assertSame( 'Job site restored.', $this->act( $this->alice, 'restore', $id )['notice'] );
		$this->assertSame( 'active', $this->row( $id )['status'] );

		$this->act( $this->alice, 'archive', $id );
		$this->smith();
		$result = $this->act( $this->alice, 'restore', $id );
		$this->assertSame( 'error', $result['type'] );
		$this->assertSame( 'You already have an active job site called “Smith residence”. Rename one first.', $result['notice'] );
		$this->assertSame( 'archived', $this->row( $id )['status'] );
	}

	public function test_remove_refused_with_links_and_allowed_without() {
		$id = $this->smith();
		$this->link( 1, $id, 'processing', '2026-03-01 10:00:00' );
		$result = $this->act( $this->alice, 'remove', $id );
		$this->assertStringContainsString( "can't be removed", $result['notice'] );
		$this->assertNotNull( $this->row( $id ) );

		$other = $this->smith( array( 'name' => 'Other' ) );
		$this->link( 2, $other, 'trash', '2026-03-01 10:00:00' );
		$this->assertStringContainsString( "can't be removed", $this->act( $this->alice, 'remove', $other )['notice'] );
		$this->assertNotNull( $this->row( $other ) );

		$free   = $this->smith( array( 'name' => 'Free' ) );
		$result = $this->act( $this->alice, 'remove', $free );
		$this->assertSame( 'Job site removed.', $result['notice'] );
		$this->assertNull( $this->row( $free ) );
	}

	public function test_reposting_an_unshipped_job_site_unchanged_asks_for_a_country_and_changes_nothing() {
		update_option( 'woocommerce_allowed_countries', 'specific' );
		update_option( 'woocommerce_specific_allowed_countries', array( 'CA' ) );
		$id     = SiteRepository::insert(
			$this->alice,
			array(
				'name'      => 'Miami yard',
				'address_1' => '1 Ocean Dr',
				'city'      => 'Miami',
				'state'     => 'FL',
				'postcode'  => '33101',
				'country'   => 'US',
			)
		);
		$site   = SiteRepository::find_for_customer( $id, $this->alice );
		$before = $this->row( $id );
		// What the edit form posts when the prompt option is left selected: every field as it was, country empty.
		$result = $this->act(
			$this->alice,
			'save',
			$id,
			array(
				'perfportal_name'    => $site['name'],
				'shipping_country'   => '',
				'shipping_address_1' => $site['address_1'],
				'shipping_city'      => $site['city'],
				'shipping_state'     => $site['state'],
				'shipping_postcode'  => $site['postcode'],
			)
		);
		$this->assertSame( '', $result['redirect'] );
		$this->assertSame( 'Choose a country the store delivers to.', $result['errors']['country'] );
		$this->assertSame( $before, $this->row( $id ) );

		$html = $this->capture(
			function () use ( $site, $result ) {
				SitesPage::render_form(
					array(
						'view' => 'edit',
						'site' => $site,
					),
					$result['values'],
					$result['errors']
				);
			}
		);
		$this->assertStringContainsString( 'Choose a country the store delivers to.', $html );
	}

	public function test_customer_cap_stops_a_forged_save() {
		$this->many( 200 );
		$result = SiteForms::handle( $this->alice, $this->form() );
		$this->assertSame( 'error', $result['type'] );
		$this->assertStringContainsString( "You've reached 200 job sites.", $result['notice'] );
		$this->assertSame( 200, $this->total() );
	}

	public function test_store_cap_shows_the_form_error() {
		$this->smith();
		$filter = static function () {
			return 1;
		};
		add_filter( 'perfportal_max_sites', $filter );
		$result = SiteForms::handle( $this->alice, $this->form( array( 'perfportal_name' => 'Another' ) ) );
		remove_filter( 'perfportal_max_sites', $filter );
		$this->assertSame( '', $result['redirect'] );
		$this->assertSame( "Job sites can't be added right now. Please contact the store.", $result['form_error'] );
		$this->assertSame( 1, $this->total() );
	}

	public function test_bad_nonce_changes_nothing() {
		$id     = $this->smith();
		$before = $this->row( $id );
		$post   = array(
			'perfportal_action'  => 'archive',
			'perfportal_site_id' => (string) $id,
			'perfportal_nonce'   => 'bad',
		);
		$result = SiteForms::process( $this->alice, $post );
		$this->assertSame( 'This page has expired. Please try again.', $result['notice'] );
		$this->assertSame( Endpoint::url(), $result['redirect'] );
		$this->assertSame( $before, $this->row( $id ) );

		$post['perfportal_nonce'] = wp_create_nonce( SitesPage::NONCE );
		$this->assertSame( "Job site archived. It won't be offered at checkout.", SiteForms::process( $this->alice, $post )['notice'] );
	}

	public function test_logged_out_post_changes_nothing() {
		$id = $this->smith();
		wp_set_current_user( 0 );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = array(
			'perfportal_action'  => 'archive',
			'perfportal_site_id' => (string) $id,
		);
		SiteForms::maybe_handle();
		$this->assertSame( 'active', $this->row( $id )['status'] );
		$_POST = array();
		unset( $_SERVER['REQUEST_METHOD'] );
	}
}

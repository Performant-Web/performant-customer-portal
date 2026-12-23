<?php
/**
 * SiteOrdersPage: the job site page's details and actions (SPEC §8 F1, F2).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests\Account;

use Performant\CustomerPortal\Account\Endpoint;
use Performant\CustomerPortal\SiteRepository;

require_once __DIR__ . '/PortalPageTestCase.php';

/**
 * Renders the job site page through Endpoint's dispatch.
 */
class SiteOrdersPageTest extends PortalPageTestCase {

	private function page_html( $id, $view = 'site' ) {
		Endpoint::set_route(
			array(
				'view' => $view,
				'site' => SiteRepository::find_for_customer( $id, $this->alice ),
			)
		);
		return $this->capture( array( Endpoint::class, 'content' ) );
	}

	public function test_active_job_site() {
		$html = $this->page_html( $this->smith() );
		$this->assertStringContainsString( '<h2>Smith residence</h2>', $html );
		$this->assertStringContainsString( 'Your reference: J-104', $html );
		$this->assertStringContainsString( '12 Main St', $html );
		$this->assertStringContainsString( 'TORONTO', strtoupper( $html ) );
		$this->assertStringContainsString( 'M4C 1A1', $html );
		$this->assertStringContainsString( '>Active<', $html );
		$this->assertStringContainsString( '>Edit<', $html );
		$this->assertStringContainsString( 'value="archive"', $html );
		$this->assertStringContainsString( 'value="remove"', $html );
		$this->assertStringNotContainsString( 'can&#039;t be removed', $html );
	}

	public function test_any_link_row_hides_remove() {
		foreach ( array( 'completed', 'trash' ) as $i => $status ) {
			$id = $this->smith( array( 'name' => 'Site ' . $status ) );
			$this->link( 10 + $i, $id, $status, '2026-01-01 00:00:00' );
			$html = $this->page_html( $id );
			$this->assertStringNotContainsString( 'value="remove"', $html, $status );
			$this->assertStringContainsString( 'This job site has orders in the store&#039;s records, so it can&#039;t be removed. Archive it instead.', $html, $status );
		}
	}

	public function test_archived_job_site() {
		$id = $this->smith();
		SiteRepository::set_status( $id, $this->alice, 'archived' );
		$html = $this->page_html( $id );
		$this->assertStringContainsString( '>Archived<', $html );
		$this->assertStringContainsString( 'value="restore"', $html );
		$this->assertStringNotContainsString( '>Edit<', $html );
		$this->assertStringNotContainsString( 'Restore it to edit it.', $html );

		$edit = $this->page_html( $id, 'edit' );
		$this->assertStringContainsString( 'Restore it to edit it.', $edit );
		$this->assertStringNotContainsString( 'name="perfportal_action" value="save"', $edit );
	}

	public function test_edit_route_of_active_job_site_draws_the_form() {
		$html = $this->page_html( $this->smith(), 'edit' );
		$this->assertStringContainsString( 'name="perfportal_action" value="save"', $html );
	}
}

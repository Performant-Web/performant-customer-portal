<?php
/**
 * SiteExport: the CSV download (SPEC §8 F9).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests\Account;

use Performant\CustomerPortal\Account\SiteExport;
use Performant\CustomerPortal\Account\SitesPage;
use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\SiteCsv;
use Performant\CustomerPortal\SiteRepository;

require_once __DIR__ . '/PortalPageTestCase.php';

/**
 * Drives handle() against real tables.
 */
class SiteExportTest extends PortalPageTestCase {

	private function post( bool $good_nonce = true ): array {
		return array(
			'perfportal_action' => 'export',
			'perfportal_nonce'  => $good_nonce ? wp_create_nonce( SitesPage::NONCE ) : 'nope',
		);
	}

	public function test_three_job_sites_one_archived_in_repository_order() {
		$this->smith( array( 'name' => 'Beta' ) );
		$alpha = array(
			'name'    => 'Alpha',
			'company' => 'Acme',
		);
		$this->smith( $alpha );
		$gone = $this->smith( array( 'name' => 'Aardvark' ) );
		SiteRepository::set_status( $gone, $this->alice, 'archived' );

		$result = SiteExport::handle( $this->alice, $this->post() );
		$read   = SiteCsv::read( (string) $result['csv'] );
		$this->assertSame( array( 'Alpha', 'Beta', 'Aardvark' ), array_column( $read['rows'], 'name' ) );
		$this->assertSame( array( 'active', 'active', 'archived' ), array_column( $read['rows'], 'status' ) );
		$this->assertSame( 'Acme', $read['rows'][0]['company'] );
		$this->assertSame( 'M4C 1A1', $read['rows'][1]['postcode'] );
		$this->assertSame( SiteCsv::COLUMNS, $read['header'] );
		$this->assertStringNotContainsString( 'customer_id', (string) $result['csv'] );
	}

	public function test_a_formula_name_is_guarded() {
		$this->smith( array( 'name' => '=1+1' ) );
		$this->assertStringContainsString( "'=1+1", (string) SiteExport::handle( $this->alice, $this->post() )['csv'] );
	}

	public function test_no_job_sites_gives_the_header_row_only() {
		$this->assertSame( SiteCsv::write( array() ), SiteExport::handle( $this->alice, $this->post() )['csv'] );
	}

	public function test_another_customers_job_site_is_not_exported() {
		$this->smith();
		$other = self::factory()->user->create();
		SiteRepository::insert( $other, array( 'name' => 'Other customer site' ) );

		$csv = (string) SiteExport::handle( $this->alice, $this->post() )['csv'];
		$this->assertStringNotContainsString( 'Other customer site', $csv );
		$this->assertCount( 1, SiteCsv::read( $csv )['rows'] );
	}

	public function test_a_bad_nonce_gives_the_notice_and_no_file() {
		$this->smith();
		$result = SiteExport::handle( $this->alice, $this->post( false ) );
		$this->assertNull( $result['csv'] );
		$this->assertSame( 'This page has expired. Please try again.', $result['notice'] );
	}

	public function test_missing_tables_give_no_file() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::sites_table() . '`' ); // phpcs:ignore WordPress.DB
		delete_option( Lifecycle::OPT_VERSION );
		$result = SiteExport::handle( $this->alice, $this->post() );
		$this->assertNull( $result['csv'] );
		$this->assertSame( "Job sites aren't available right now. Please try again later.", $result['notice'] );
	}

	public function test_the_headers() {
		$this->assertSame(
			array( 'Content-Type: text/csv; charset=utf-8', 'Content-Disposition: attachment; filename="job-sites.csv"' ),
			SiteExport::headers()
		);
	}

	public function test_200_job_sites_cost_two_queries_of_ours_or_fewer() {
		$this->many( 200 );
		$queries = 0;
		$count   = function ( $sql ) use ( &$queries ) {
			if ( false !== strpos( $sql, Lifecycle::sites_table() ) || false !== strpos( $sql, Lifecycle::links_table() ) ) {
				++$queries;
			}
			return $sql;
		};
		add_filter( 'query', $count );
		$result = SiteExport::handle( $this->alice, $this->post() );
		remove_filter( 'query', $count );
		$this->assertCount( 200, SiteCsv::read( (string) $result['csv'] )['rows'] );
		$this->assertLessThanOrEqual( 2, $queries );
	}
}

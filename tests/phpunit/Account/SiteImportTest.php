<?php
/**
 * SiteImport: the whole-file check and the one insert (SPEC §8 F9).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests\Account;

use Performant\CustomerPortal\Account\SiteImport;
use Performant\CustomerPortal\Account\SitesPage;
use Performant\CustomerPortal\SiteCsv;
use Performant\CustomerPortal\SiteRepository;

require_once __DIR__ . '/PortalPageTestCase.php';

/**
 * Drives handle() with a temp file standing in for the upload.
 */
class SiteImportTest extends PortalPageTestCase {

	const HEAD = "name,address_1,city,postcode,country\n";

	private function run_import( string $csv, bool $good_nonce = true, string $name = 'sites.csv', ?int $customer = null ): array {
		$tmp = wp_tempnam( 'perfportal' );
		file_put_contents( $tmp, $csv ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$post   = array(
			'perfportal_action' => 'import',
			'perfportal_nonce'  => $good_nonce ? wp_create_nonce( SitesPage::NONCE ) : 'nope',
		);
		$file   = array(
			'error'    => UPLOAD_ERR_OK,
			'name'     => $name,
			'tmp_name' => $tmp,
		);
		$result = SiteImport::handle( $customer ?? $this->alice, $post, $file, false );
		unlink( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return $result;
	}

	private function rows( int $n, int $from = 1 ): string {
		$out = '';
		for ( $i = $from; $i < $from + $n; $i++ ) {
			$out .= "Site {$i},1 Road,Leeds,LS1 1AA,GB\n";
		}
		return $out;
	}

	private function total(): int {
		return SiteRepository::counts_for_customer( $this->alice )['total'];
	}

	public function test_an_export_comes_back_in_as_new_active_job_sites_for_the_importer() {
		$this->smith( array( 'name' => 'Alpha' ) );
		$gone = $this->smith( array( 'name' => 'Beta' ) );
		SiteRepository::set_status( $gone, $this->alice, 'archived' );
		$csv = SiteCsv::write( SiteRepository::all_for_customer( $this->alice ) );
		$bob = self::factory()->user->create();

		$result = $this->run_import( $csv, true, 'sites.csv', $bob );
		$this->assertSame( 2, $result['imported'] );
		$mine = SiteRepository::all_for_customer( $bob );
		$this->assertSame( array( 'active', 'active' ), array_column( $mine, 'status' ) );
		$this->assertEqualsCanonicalizing( array( 'Alpha', 'Beta' ), array_column( $mine, 'name' ) );
		$this->assertSame( 2, $this->total() );
		$this->assertSame( 'archived', SiteRepository::find_for_customer( $gone, $this->alice )['status'] );
	}

	public function test_one_bad_row_adds_nothing_and_names_the_row() {
		$csv    = self::HEAD . $this->rows( 3 ) . "Site 4,1 Road,Leeds,LS1 1AA,ZZ\n" . $this->rows( 1, 5 );
		$result = $this->run_import( $csv );
		$this->assertSame( 0, $result['imported'] );
		$this->assertSame( array( 'Row 4: Choose a country the store delivers to.' ), $result['errors'] );
		$this->assertSame( 0, $this->total() );
	}

	public function test_too_many_rows_adds_nothing() {
		$result = $this->run_import( self::HEAD . $this->rows( 201 ) );
		$this->assertSame( array( 'A file can have at most 200 rows.' ), $result['errors'] );
		$this->assertSame( 0, $this->total() );
	}

	public function test_rows_over_the_customer_cap_add_nothing() {
		$this->many( 100 );
		$result = $this->run_import( self::HEAD . $this->rows( 150, 500 ) );
		$this->assertSame( array( 'You can add 100 more job sites; this file has 150.' ), $result['errors'] );
		$this->assertSame( 100, $this->total() );
	}

	public function test_a_file_over_100_kb_is_refused() {
		$csv    = self::HEAD . $this->rows( 1 ) . str_repeat( ' ', 101 * 1024 );
		$result = $this->run_import( $csv );
		$this->assertStringStartsWith( "This file can't be imported.", $result['errors'][0] );
		$this->assertSame( 0, $this->total() );
	}

	public function test_not_csv_not_utf8_or_missing_columns_are_refused() {
		$this->assertStringStartsWith( "This file can't be imported.", $this->run_import( self::HEAD . $this->rows( 1 ), true, 'sites.txt' )['errors'][0] );
		$this->assertStringStartsWith( "This file can't be imported.", $this->run_import( self::HEAD . "Caf\xE9,1 Road,Leeds,LS1 1AA,GB\n" )['errors'][0] );
		$this->assertStringStartsWith( "This file can't be imported.", $this->run_import( "name,city,postcode,country\nA,Leeds,GB\n" )['errors'][0] );
		$this->assertSame( 0, $this->total() );
	}

	public function test_a_name_used_twice_or_already_active_is_refused() {
		$twice = $this->run_import( self::HEAD . "Dup,1 Road,Leeds,LS1 1AA,GB\ndup,2 Road,Leeds,LS1 1AA,GB\n" );
		$this->assertSame( array( 'Row 2: You already have a job site called “dup”.' ), $twice['errors'] );
		$this->smith( array( 'name' => 'Taken' ) );
		$taken = $this->run_import( self::HEAD . "TAKEN,1 Road,Leeds,LS1 1AA,GB\n" );
		$this->assertSame( array( 'Row 1: You already have a job site called “TAKEN”.' ), $taken['errors'] );
		$this->assertSame( 1, $this->total() );
	}

	public function test_id_and_customer_id_columns_are_ignored() {
		$other  = $this->smith( array( 'name' => 'Mine' ) );
		$csv    = "id,customer_id,status,name,address_1,city,postcode,country\n{$other},{$this->alice},archived,Fresh,1 Road,Leeds,LS1 1AA,GB\n";
		$bob    = self::factory()->user->create();
		$result = $this->run_import( $csv, true, 'sites.csv', $bob );
		$this->assertSame( 1, $result['imported'] );
		$this->assertSame( array( 'Mine' ), array_column( SiteRepository::all_for_customer( $this->alice ), 'name' ) );
		$this->assertSame( 'active', SiteRepository::all_for_customer( $bob )[0]['status'] );
	}

	public function test_twenty_five_bad_rows_show_twenty_lines_and_the_rest_counted() {
		$csv    = self::HEAD . preg_replace( '/^Site (\d+),(.*),GB$/m', 'Site $1,$2,ZZ', $this->rows( 25 ) );
		$errors = $this->run_import( $csv )['errors'];
		$this->assertCount( 21, $errors );
		$this->assertSame( 'Row 20: Choose a country the store delivers to.', $errors[19] );
		$this->assertSame( 'and 5 more', $errors[20] );
	}

	public function test_a_bad_nonce_or_no_file_changes_nothing() {
		$this->assertSame( array( 'This page has expired. Please try again.' ), $this->run_import( self::HEAD . $this->rows( 1 ), false )['errors'] );
		$post = array( 'perfportal_nonce' => wp_create_nonce( SitesPage::NONCE ) );
		$this->assertSame( array( 'Choose a CSV file to import.' ), SiteImport::handle( $this->alice, $post, array() )['errors'] );
		$this->assertSame( 0, $this->total() );
	}

	public function test_the_file_is_stored_nowhere_and_saved_runs_once_per_new_site() {
		$ran = array();
		add_action(
			'perfportal_site_saved',
			static function ( $id ) use ( &$ran ) {
				$ran[] = $id;
			}
		);
		$before = glob( wp_upload_dir()['basedir'] . '/*' );
		$result = $this->run_import( self::HEAD . $this->rows( 3 ) );
		$this->assertSame( 3, $result['imported'] );
		$this->assertSame( array_column( SiteRepository::all_for_customer( $this->alice ), 'id' ), array_map( 'intval', $ran ) );
		$this->assertSame( $before, glob( wp_upload_dir()['basedir'] . '/*' ) );
		$this->assertFalse( get_option( 'perfportal_events' ) );
	}

	public function test_two_hundred_rows_use_three_queries_of_ours() {
		global $wpdb;
		$table = \Performant\CustomerPortal\Lifecycle::sites_table();
		$seen  = array();
		$spy   = static function ( $query ) use ( &$seen, $table ) {
			if ( false !== strpos( $query, $table ) ) {
				$seen[] = $query;
			}
			return $query;
		};
		$csv   = self::HEAD . $this->rows( 200 );
		add_filter( 'query', $spy );
		$result = $this->run_import( $csv );
		remove_filter( 'query', $spy );
		$this->assertSame( 200, $result['imported'] );
		$this->assertLessThanOrEqual( 3, count( $seen ), implode( "\n", $seen ) );
		$this->assertSame( '200', $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" ) ); // phpcs:ignore WordPress.DB
	}
}

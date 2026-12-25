<?php
/**
 * SiteCsv: the file format and the spreadsheet-safe guard (SPEC §8 F9).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests;

use Performant\CustomerPortal\SiteCsv;
use WP_UnitTestCase;

/**
 * Pure format tests; no tables.
 */
class SiteCsvTest extends WP_UnitTestCase {

	private function site( array $extra = array() ): array {
		return array_merge( array_fill_keys( SiteCsv::COLUMNS, '' ), array( 'status' => 'active' ), $extra );
	}

	public function test_header_and_column_order() {
		$this->assertSame( "name,reference,company,address_1,address_2,city,state,postcode,country,status\n", SiteCsv::write( array() ) );
	}

	public function test_no_id_or_customer_id_is_written() {
		$extra = array(
			'name'        => 'A',
			'id'          => 77,
			'customer_id' => 5,
		);
		$csv   = SiteCsv::write( array( $this->site( $extra ) ) );
		$this->assertStringNotContainsString( '77', $csv );
		$this->assertStringNotContainsString( 'customer_id', $csv );
	}

	public function test_awkward_text_survives_write_then_read() {
		$name = "Smith, \"the\" house\nsecond line \u{1F3E0}";
		$read = SiteCsv::read( SiteCsv::write( array( $this->site( array( 'name' => $name ) ) ) ) );
		$this->assertSame( $name, $read['rows'][0]['name'] );
		$this->assertSame( 'active', $read['rows'][0]['status'] );
		$this->assertSame( SiteCsv::COLUMNS, $read['header'] );
	}

	/**
	 * A formula character gets one apostrophe on write, and loses it on read.
	 *
	 * @dataProvider guarded
	 * @param string $first The first character.
	 */
	public function test_a_formula_character_gets_one_apostrophe_and_loses_it_on_read( string $first ) {
		$name = $first . '1+1';
		$csv  = SiteCsv::write( array( $this->site( array( 'name' => $name ) ) ) );
		$this->assertStringContainsString( "'" . $name, $csv );
		$this->assertSame( $name, SiteCsv::read( $csv )['rows'][0]['name'] );
	}

	public static function guarded(): array {
		return array(
			'equals' => array( '=' ),
			'plus'   => array( '+' ),
			'minus'  => array( '-' ),
			'at'     => array( '@' ),
			'tab'    => array( "\t" ),
			'cr'     => array( "\r" ),
		);
	}

	public function test_an_apostrophe_before_an_ordinary_character_is_kept() {
		$csv = SiteCsv::write( array( $this->site( array( 'name' => "'Tis the house" ) ) ) );
		$this->assertStringContainsString( "'Tis", $csv );
		$this->assertSame( "'Tis the house", SiteCsv::read( $csv )['rows'][0]['name'] );
	}

	public function test_a_leading_byte_order_mark_is_dropped_and_unknown_columns_kept() {
		$read = SiteCsv::read( "\xEF\xBB\xBFname,extra\nOak,x\n\n" );
		$this->assertSame( array( 'name', 'extra' ), $read['header'] );
		$expected = array(
			array(
				'name'  => 'Oak',
				'extra' => 'x',
			),
		);
		$this->assertSame( $expected, $read['rows'] );
	}
}

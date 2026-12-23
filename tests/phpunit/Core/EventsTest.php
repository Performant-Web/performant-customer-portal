<?php
/**
 * CORE C6: the event log.
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests\Core;

use Performant\CustomerPortal\Core\Events;
use WP_UnitTestCase;

/**
 * Retention, cap and scalar context.
 */
class EventsTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Events::clear();
	}

	private function row( int $time, string $type ): array {
		return array(
			'time'    => $time,
			'type'    => $type,
			'ok'      => true,
			'context' => array(),
		);
	}

	public function test_record_failure_and_recent_newest_first_with_scalar_context() {
		Events::record(
			'a',
			array(
				'n'   => 1,
				'bad' => array( 1 ),
				'obj' => new \stdClass(),
			)
		);
		Events::failure( 'b', array( 'error' => 'x' ) );
		$rows = Events::recent( 5 );
		$this->assertSame( 'b', $rows[0]['type'] );
		$this->assertFalse( $rows[0]['ok'] );
		$this->assertSame( array( 'n' => 1 ), $rows[1]['context'] );
		$this->assertCount( 1, Events::recent( 1 ) );
		$this->assertFalse( get_option( 'perfportal_events' ) === false );
	}

	public function test_old_entries_are_dropped_on_write() {
		update_option(
			Events::OPTION,
			array(
				$this->row( time() - 31 * DAY_IN_SECONDS, 'old' ),
			),
			false
		);
		Events::record( 'new' );
		$this->assertSame( array( 'new' ), array_column( Events::recent( 10 ), 'type' ) );
	}

	public function test_the_oldest_beyond_the_cap_are_dropped() {
		$rows = array();
		for ( $i = 0; $i < Events::MAX_ROWS; $i++ ) {
			$rows[] = $this->row( time() - 1000 + $i, 't' . $i );
		}
		update_option( Events::OPTION, $rows, false );
		Events::record( 'last' );
		$all = Events::recent( 5000 );
		$this->assertCount( Events::MAX_ROWS, $all );
		$this->assertSame( 'last', $all[0]['type'] );
		$this->assertNotContains( 't0', array_column( $all, 'type' ) );
	}
}

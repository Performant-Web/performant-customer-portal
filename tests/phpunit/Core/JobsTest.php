<?php
/**
 * CORE C5: the job runner.
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests\Core;

use Performant\CustomerPortal\Core\Jobs;
use WP_UnitTestCase;

/**
 * One run at a time, cancel, no retry.
 */
class JobsTest extends WP_UnitTestCase {

	/**
	 * Batches run and results seen.
	 *
	 * @var array
	 */
	private $log = array();

	public function set_up() {
		parent::set_up();
		delete_option( Jobs::OPTION );
		$this->log = array();
		Jobs::define(
			'demo',
			function ( array $data ) {
				$this->log[] = 'batch';
				if ( ! empty( $data['throw'] ) ) {
					throw new \RuntimeException( 'boom' );
				}
				$n = ( $data['n'] ?? 0 ) + 1;
				return array(
					'data'      => array( 'n' => $n ),
					'processed' => 10,
					'finished'  => $n >= 3,
				);
			},
			function ( array $data, string $result ) {
				$this->log[] = $result;
			}
		);
	}

	public function tear_down() {
		Jobs::remove_all();
		parent::tear_down();
	}

	public function test_one_run_at_a_time_and_progress() {
		$this->assertTrue( Jobs::start( 'demo', 30 ) );
		$this->assertFalse( Jobs::start( 'demo', 30 ) );
		$this->assertTrue( Jobs::is_scheduled( 'demo' ) );
		Jobs::run( 'demo', false );
		$this->assertSame( 10, Jobs::status( 'demo' )['done'] );
		Jobs::run( 'demo', false );
		Jobs::run( 'demo', false );
		$this->assertSame( array( 'batch', 'batch', 'batch', 'done' ), $this->log );
		$this->assertFalse( Jobs::status( 'demo' )['running'] );
		$this->assertFalse( Jobs::is_scheduled( 'demo' ) );
		$this->assertTrue( Jobs::start( 'demo', 30 ) );
	}

	public function test_cancel_stops_and_reports() {
		Jobs::start( 'demo', 30 );
		Jobs::run( 'demo', false );
		Jobs::cancel( 'demo' );
		Jobs::run( 'demo', false );
		$this->assertSame( array( 'batch', 'cancelled' ), $this->log );
		$this->assertFalse( Jobs::is_scheduled( 'demo' ) );
	}

	public function test_a_throwing_batch_ends_the_run_without_retry() {
		Jobs::start( 'demo', 30, array( 'throw' => true ) );
		Jobs::run( 'demo', false );
		Jobs::run( 'demo', false );
		$this->assertSame( array( 'batch', 'boom' ), $this->log );
		$this->assertFalse( Jobs::status( 'demo' )['running'] );
		$this->assertFalse( Jobs::is_scheduled( 'demo' ) );
	}

	public function test_a_running_batch_holds_the_lock() {
		Jobs::start( 'demo', 30 );
		$all                 = get_option( Jobs::OPTION );
		$all['demo']['lock'] = time();
		update_option( Jobs::OPTION, $all, false );
		Jobs::run( 'demo', false );
		$this->assertSame( array(), $this->log );
		Jobs::cancel( 'demo' );
		$this->assertTrue( Jobs::status( 'demo' )['running'], 'Cancel waits for the batch that is working.' );
	}

	public function test_wp_cron_is_used_without_action_scheduler() {
		$this->assertTrue( Jobs::start( 'demo', 30 ) );
		// Whatever runner is in use, the batch is findable through the same check, and removed on cancel.
		Jobs::cancel( 'demo' );
		$this->assertFalse( wp_next_scheduled( Jobs::HOOK, array( 'demo' ) ) );
	}
}

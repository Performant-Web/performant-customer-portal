<?php
/**
 * CORE C5: batched background jobs, one run per job, one batch at a time (SPEC §9).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Core;

/**
 * Runs a job a batch at a time on Action Scheduler when it is loaded, otherwise on single WP-Cron events.
 * State lives in the option perfportal_jobs (autoload off). A batch that throws ends the run: no retry.
 */
final class Jobs {

	const OPTION   = 'perfportal_jobs';
	const HOOK     = 'perfportal_job_batch';
	const GROUP    = 'performant-customer-portal';
	const LOCK_TTL = 300;

	/**
	 * Registered jobs: name => batch and end callbacks.
	 *
	 * @var array<string,array{batch:callable,end:callable}>
	 */
	private static array $handlers = array();

	/**
	 * Hook the batch runner.
	 */
	public static function register_hooks(): void {
		add_action( self::HOOK, array( self::class, 'run' ) );
	}

	/**
	 * Register a job.
	 *
	 * @param string   $name  Job name.
	 * @param callable $batch Called with the job's data array; returns array{data:array,processed:int,finished:bool}, or throws to end the run.
	 * @param callable $end   Called with (data array, result string) once: result is done, cancelled or the error text.
	 */
	public static function define( string $name, callable $batch, callable $end ): void {
		self::$handlers[ $name ] = array(
			'batch' => $batch,
			'end'   => $end,
		);
	}

	/**
	 * Start a run.
	 *
	 * @param string              $name  Job name.
	 * @param int                 $total Rows or units the run will go through.
	 * @param array<string,mixed> $data  The job's own starting data.
	 * @return bool False when a run is already going.
	 */
	public static function start( string $name, int $total, array $data = array() ): bool {
		$all = self::all();
		if ( isset( $all[ $name ] ) ) {
			return false;
		}
		$all[ $name ] = array(
			'done'   => 0,
			'total'  => $total,
			'data'   => $data,
			'lock'   => 0,
			'cancel' => false,
		);
		self::save( $all );
		self::schedule( $name );
		return true;
	}

	/**
	 * Whether a batch is scheduled for the job.
	 *
	 * @param string $name Job name.
	 */
	public static function is_scheduled( string $name ): bool {
		if ( function_exists( 'as_next_scheduled_action' ) && self::action_scheduler_ready() ) {
			return false !== as_next_scheduled_action( self::HOOK, array( $name ), self::GROUP );
		}
		return false !== wp_next_scheduled( self::HOOK, array( $name ) );
	}

	/**
	 * Progress of a run.
	 *
	 * @param string $name Job name.
	 * @return array{running:bool,done:int,total:int}
	 */
	public static function status( string $name ): array {
		$job = self::all()[ $name ] ?? null;
		return array(
			'running' => null !== $job,
			'done'    => (int) ( $job['done'] ?? 0 ),
			'total'   => (int) ( $job['total'] ?? 0 ),
		);
	}

	/**
	 * Cancel a run: at once when no batch is working, otherwise after the batch that is.
	 *
	 * @param string $name Job name.
	 */
	public static function cancel( string $name ): void {
		$all = self::all();
		if ( ! isset( $all[ $name ] ) ) {
			return;
		}
		if ( self::locked( $all[ $name ] ) ) {
			$all[ $name ]['cancel'] = true;
			self::save( $all );
			return;
		}
		self::finish( $name, 'cancelled' );
	}

	/**
	 * Run one batch (the scheduled hook calls this).
	 *
	 * @param string $name     Job name.
	 * @param bool   $schedule Whether to schedule the next batch (false when the caller loops).
	 */
	public static function run( string $name, bool $schedule = true ): void {
		$all = self::all();
		if ( ! isset( $all[ $name ], self::$handlers[ $name ] ) || self::locked( $all[ $name ] ) ) {
			return;
		}
		if ( ! empty( $all[ $name ]['cancel'] ) ) {
			self::finish( $name, 'cancelled' );
			return;
		}
		$all[ $name ]['lock'] = time();
		self::save( $all );

		try {
			$out = call_user_func( self::$handlers[ $name ]['batch'], $all[ $name ]['data'] );
		} catch ( \Throwable $e ) {
			self::finish( $name, $e->getMessage(), $all[ $name ]['data'] );
			return;
		}

		$all = self::all();
		if ( ! isset( $all[ $name ] ) ) {
			return;
		}
		$all[ $name ]['data']  = $out['data'];
		$all[ $name ]['done'] += (int) $out['processed'];
		$all[ $name ]['lock']  = 0;
		self::save( $all );

		if ( ! empty( $out['finished'] ) ) {
			self::finish( $name, 'done' );
		} elseif ( ! empty( $all[ $name ]['cancel'] ) ) {
			self::finish( $name, 'cancelled' );
		} elseif ( $schedule ) {
			self::schedule( $name );
		}
	}

	/**
	 * Remove every trace of the jobs: state and scheduled batches (uninstall).
	 */
	public static function remove_all(): void {
		foreach ( array_keys( self::all() ) as $name ) {
			self::unschedule( $name );
		}
		self::unschedule_hook();
		delete_option( self::OPTION );
	}

	/**
	 * End a run and tell its job.
	 *
	 * @param string                   $name   Job name.
	 * @param string                   $result done, cancelled or an error text.
	 * @param array<string,mixed>|null $data   The data to hand over; the stored data when null.
	 */
	private static function finish( string $name, string $result, ?array $data = null ): void {
		$all = self::all();
		$job = $all[ $name ] ?? null;
		unset( $all[ $name ] );
		self::save( $all );
		self::unschedule( $name );
		if ( null !== $job && isset( self::$handlers[ $name ] ) ) {
			call_user_func( self::$handlers[ $name ]['end'], $data ?? $job['data'], $result );
		}
	}

	/**
	 * Whether a batch holds the lock.
	 *
	 * @param array<string,mixed> $job Job state.
	 */
	private static function locked( array $job ): bool {
		return ! empty( $job['lock'] ) && time() - (int) $job['lock'] < self::LOCK_TTL;
	}

	/**
	 * Schedule the next batch.
	 *
	 * @param string $name Job name.
	 */
	private static function schedule( string $name ): void {
		if ( self::is_scheduled( $name ) ) {
			return;
		}
		if ( function_exists( 'as_schedule_single_action' ) && self::action_scheduler_ready() ) {
			as_schedule_single_action( time(), self::HOOK, array( $name ), self::GROUP );
			return;
		}
		wp_schedule_single_event( time(), self::HOOK, array( $name ) );
	}

	/**
	 * Drop the scheduled batch of a job.
	 *
	 * @param string $name Job name.
	 */
	private static function unschedule( string $name ): void {
		if ( function_exists( 'as_unschedule_all_actions' ) && self::action_scheduler_ready() ) {
			as_unschedule_all_actions( self::HOOK, array( $name ), self::GROUP );
		}
		wp_clear_scheduled_hook( self::HOOK, array( $name ) );
	}

	/**
	 * Drop every scheduled batch whatever its arguments (uninstall).
	 */
	private static function unschedule_hook(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) && self::action_scheduler_ready() ) {
			as_unschedule_all_actions( self::HOOK );
		}
		wp_unschedule_hook( self::HOOK );
	}

	/**
	 * Action Scheduler's functions exist before its data store is usable; wait for it.
	 */
	private static function action_scheduler_ready(): bool {
		return class_exists( 'ActionScheduler' ) && \ActionScheduler::is_initialized();
	}

	/**
	 * The stored state of every running job.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function all(): array {
		$all = get_option( self::OPTION, array() );
		return is_array( $all ) ? $all : array();
	}

	/**
	 * Store the state.
	 *
	 * @param array<string,array<string,mixed>> $all State.
	 */
	private static function save( array $all ): void {
		update_option( self::OPTION, $all, false );
	}
}

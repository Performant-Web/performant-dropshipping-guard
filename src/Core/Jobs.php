<?php
/**
 * The batched, resumable job runner (CORE C5, SPEC §9).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Core;

use Throwable;

/**
 * Knows nothing about products. A job is a name and a batch callable; each batch is one scheduled hook,
 * on Action Scheduler when it is loaded and on a single WP-Cron event otherwise (JobScheduler). One run per
 * job, one batch at a time (JobLock), and a failing batch ends the run instead of retrying it (STANDARDS N8).
 *
 * @phpstan-type Run array{running: bool, state: array<mixed>, progress: array{done: int, total: int}, started: int, cancel: bool, error: string}
 */
final class Jobs {

	private const OPTION = 'perfguard_jobs';

	/**
	 * Registered jobs, by name.
	 *
	 * @var array<string, array{batch: callable, time_limit: int, on_done: ?callable}>
	 */
	private static array $jobs = array();

	/**
	 * Register a job and the hook that runs its batches.
	 *
	 * @param string       $name Job name, for example check.
	 * @param array<mixed> $args batch (callable), time_limit (seconds, default 20), on_done (callable, optional).
	 */
	public static function register( string $name, array $args ): void {
		self::$jobs[ $name ] = array(
			'batch'      => $args['batch'],
			'time_limit' => max( 1, (int) ( $args['time_limit'] ?? 20 ) ),
			'on_done'    => $args['on_done'] ?? null,
		);

		$hook = JobScheduler::hook( $name );
		if ( ! has_action( $hook ) ) {
			add_action( $hook, static fn () => self::run_next( $name ) );
		}
	}

	/**
	 * Force a runner ('action-scheduler' or 'wp-cron'), or null to detect one. For tests.
	 *
	 * @param ?string $runner The runner.
	 */
	public static function use_runner( ?string $runner ): void {
		JobScheduler::use_runner( $runner );
	}

	/**
	 * Start a run and schedule its first batch.
	 *
	 * @param string       $name  Job name.
	 * @param array<mixed> $state The job's starting state.
	 * @return bool False when a run of this job exists or the job is not registered.
	 */
	public static function start( string $name, array $state = array() ): bool {
		if ( ! isset( self::$jobs[ $name ] ) || self::running( $name ) ) {
			return false;
		}
		self::save(
			$name,
			array(
				'running'  => true,
				'state'    => $state,
				'progress' => array(
					'done'  => 0,
					'total' => 0,
				),
				'started'  => time(),
				'cancel'   => false,
				'error'    => '',
			)
		);
		JobScheduler::schedule( $name );

		return true;
	}

	/**
	 * Run one batch now. Does nothing without a run, or while another batch holds the lock.
	 *
	 * @param string $name Job name.
	 */
	public static function run_next( string $name ): void {
		$run = self::run( $name );
		if ( ! isset( self::$jobs[ $name ] ) || null === $run || ! $run['running'] || ! JobLock::take( $name ) ) {
			return;
		}

		$deadline = microtime( true ) + self::$jobs[ $name ]['time_limit'];
		$result   = self::call_batch( $name, $run, $deadline );

		$latest = self::run( $name ) ?? $run;
		if ( null === $result ) {
			$latest['error'] = 'job_error';
			self::finish( $name, $latest, false );
			return;
		}

		$latest['state']    = is_array( $result['state'] ?? null ) ? $result['state'] : $run['state'];
		$latest['progress'] = array(
			'done'  => (int) ( $result['progress']['done'] ?? 0 ),
			'total' => (int) ( $result['progress']['total'] ?? 0 ),
		);
		if ( $latest['cancel'] ) {
			self::finish( $name, $latest, true );
		} elseif ( ! empty( $result['done'] ) ) {
			self::finish( $name, $latest, false );
		} else {
			self::save( $name, $latest );
			JobLock::release( $name );
			JobScheduler::schedule( $name );
		}
	}

	/**
	 * Cancel the run. A batch already running finishes and then sees the flag.
	 *
	 * @param string $name Job name.
	 */
	public static function cancel( string $name ): void {
		$run = self::run( $name );
		if ( null === $run || ! $run['running'] ) {
			return;
		}
		if ( JobLock::held( $name ) ) {
			$run['cancel'] = true;
			self::save( $name, $run );
			JobScheduler::unschedule( $name );
			return;
		}
		self::finish( $name, $run, true, false );
	}

	/**
	 * Whether a run of this job exists.
	 *
	 * @param string $name Job name.
	 * @return bool
	 */
	public static function running( string $name ): bool {
		$run = self::run( $name );

		return null !== $run && $run['running'];
	}

	/**
	 * The run's progress, for the admin screen and diagnostics.
	 *
	 * @param string $name Job name.
	 * @return array{running: bool, progress: array{done: int, total: int}, started: ?int, error: string}
	 */
	public static function status( string $name ): array {
		$run = self::run( $name );

		return array(
			'running'  => null !== $run && $run['running'],
			'progress' => $run['progress'] ?? array(
				'done'  => 0,
				'total' => 0,
			),
			'started'  => $run['started'] ?? null,
			'error'    => $run['error'] ?? '',
		);
	}

	/**
	 * A run's state, for the job's own progress line.
	 *
	 * @param string $name Job name.
	 * @return array<mixed>
	 */
	public static function state( string $name ): array {
		return self::run( $name )['state'] ?? array();
	}

	/**
	 * Remove every scheduled batch, for deactivation.
	 */
	public static function unschedule_all(): void {
		$names = array_unique( array_merge( array_keys( self::$jobs ), array_keys( self::all() ) ) );
		foreach ( $names as $name ) {
			JobScheduler::unschedule( (string) $name );
		}
	}

	/**
	 * Call one batch. A throwable is logged by its class only (never its message) and ends the run.
	 *
	 * @param string $name     Job name.
	 * @param array  $run      The run record before the batch.
	 * @phpstan-param Run $run
	 * @param float  $deadline The time (microtime) by which the batch should return.
	 * @return mixed The batch's return value, or null when it threw.
	 */
	private static function call_batch( string $name, array $run, float $deadline ): mixed {
		try {
			return call_user_func( self::$jobs[ $name ]['batch'], $run['state'], $deadline );
		} catch ( Throwable $e ) {
			Events::failure(
				'job_error',
				array(
					'job'   => $name,
					'class' => strtolower( ( new \ReflectionClass( $e ) )->getShortName() ),
				)
			);
			return null;
		}
	}

	/**
	 * End the run: unschedule, release the lock, then tell on_done (so it may start the next run).
	 *
	 * @param string $name      Job name.
	 * @param array  $run       The run record.
	 * @phpstan-param Run $run
	 * @param bool   $cancelled Whether it was cancelled.
	 * @param bool   $unlock    Whether to release the lock (false when this call does not hold it).
	 */
	private static function finish( string $name, array $run, bool $cancelled, bool $unlock = true ): void {
		$run['running'] = false;
		$run['cancel']  = false;
		self::save( $name, $run );
		JobScheduler::unschedule( $name );
		if ( $unlock ) {
			JobLock::release( $name );
		}
		$on_done = self::$jobs[ $name ]['on_done'] ?? null;
		if ( null !== $on_done ) {
			call_user_func( $on_done, $run['state'], $cancelled );
		}
	}

	/**
	 * One job's run record.
	 *
	 * @param string $name Job name.
	 * @return ?array
	 * @phpstan-return ?Run
	 */
	private static function run( string $name ): ?array {
		$all = self::all();

		return $all[ $name ] ?? null;
	}

	/**
	 * Every run record, by job name.
	 *
	 * @return array<string, array<mixed>>
	 * @phpstan-return array<string, Run>
	 */
	private static function all(): array {
		$value = get_option( self::OPTION, array() );

		return is_array( $value ) ? $value : array();
	}

	/**
	 * Store one run record. The option is never autoloaded.
	 *
	 * @param string $name Job name.
	 * @param array  $run  The run record.
	 * @phpstan-param Run $run
	 */
	private static function save( string $name, array $run ): void {
		$all          = self::all();
		$all[ $name ] = $run;
		update_option( self::OPTION, $all, false );
	}
}

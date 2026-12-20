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
 * on Action Scheduler when it is loaded and on a single WP-Cron event otherwise. One run per job, one batch
 * at a time (a lock option), and a failing batch ends the run instead of retrying it (STANDARDS N8).
 *
 * @phpstan-type Run array{running: bool, state: array<mixed>, progress: array{done: int, total: int}, started: int, cancel: bool, error: string}
 */
final class Jobs {

	private const OPTION     = 'perfguard_jobs';
	private const LOCK       = 'perfguard_joblock_';
	private const HOOK       = 'perfguard_job_';
	private const GROUP      = 'perfguard';
	private const STALE_LOCK = 300;

	/**
	 * Registered jobs, by name.
	 *
	 * @var array<string, array{batch: callable, time_limit: int, on_done: ?callable}>
	 */
	private static array $jobs = array();

	/**
	 * A forced runner, or null to detect one.
	 *
	 * @var ?string
	 */
	private static ?string $runner = null;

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
		if ( ! has_action( self::HOOK . $name ) ) {
			add_action( self::HOOK . $name, static fn () => self::run_next( $name ) );
		}
	}

	/**
	 * Force a runner ('action-scheduler' or 'wp-cron'), or null to detect one. For tests.
	 *
	 * @param ?string $runner The runner.
	 */
	public static function use_runner( ?string $runner ): void {
		self::$runner = $runner;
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
		self::schedule( $name );

		return true;
	}

	/**
	 * Run one batch now. Does nothing without a run, or while another batch holds the lock.
	 *
	 * @param string $name Job name.
	 */
	public static function run_next( string $name ): void {
		$run = self::run( $name );
		if ( ! isset( self::$jobs[ $name ] ) || null === $run || ! $run['running'] || ! self::lock( $name ) ) {
			return;
		}

		$job      = self::$jobs[ $name ];
		$deadline = microtime( true ) + $job['time_limit'];
		$result   = null;
		try {
			$result = call_user_func( $job['batch'], $run['state'], $deadline );
		} catch ( Throwable $e ) {
			Events::failure(
				'job_error',
				array(
					'job'   => $name,
					'class' => strtolower( ( new \ReflectionClass( $e ) )->getShortName() ),
				)
			);
		}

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
			self::unlock( $name );
			self::schedule( $name );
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
		if ( self::lock_held( $name ) ) {
			$run['cancel'] = true;
			self::save( $name, $run );
			self::unschedule( $name );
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
	 * Remove every scheduled batch, for deactivation.
	 */
	public static function unschedule_all(): void {
		$names = array_unique( array_merge( array_keys( self::$jobs ), array_keys( self::all() ) ) );
		foreach ( $names as $name ) {
			self::unschedule( (string) $name );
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
		self::unschedule( $name );
		if ( $unlock ) {
			self::unlock( $name );
		}
		$on_done = self::$jobs[ $name ]['on_done'] ?? null;
		if ( null !== $on_done ) {
			call_user_func( $on_done, $run['state'], $cancelled );
		}
	}

	/**
	 * Schedule the next batch to run now.
	 *
	 * @param string $name Job name.
	 */
	private static function schedule( string $name ): void {
		$hook = self::HOOK . $name;
		if ( 'action-scheduler' === self::runner() ) {
			if ( ! self::as( 'as_has_scheduled_action', $hook, array(), self::GROUP ) ) {
				self::as( 'as_enqueue_async_action', $hook, array(), self::GROUP );
			}
		} elseif ( ! wp_next_scheduled( $hook ) ) {
			wp_schedule_single_event( time(), $hook );
		}
	}

	/**
	 * Remove this job's scheduled batches from both runners.
	 *
	 * @param string $name Job name.
	 */
	private static function unschedule( string $name ): void {
		$hook = self::HOOK . $name;
		wp_clear_scheduled_hook( $hook );
		if ( function_exists( 'as_unschedule_all_actions' ) && did_action( 'action_scheduler_init' ) ) {
			self::as( 'as_unschedule_all_actions', $hook, array(), self::GROUP );
		}
	}

	/**
	 * Call an Action Scheduler function by name; it is optional, so static analysis can't see it.
	 *
	 * @param string $function_name The function.
	 * @param mixed  ...$args       Its arguments.
	 * @return mixed
	 */
	private static function as( string $function_name, mixed ...$args ): mixed {
		return ( $function_name )( ...$args ); // @phpstan-ignore callable.nonCallable
	}

	/**
	 * The runner in use.
	 *
	 * @return string 'action-scheduler' or 'wp-cron'.
	 */
	private static function runner(): string {
		if ( null !== self::$runner ) {
			return self::$runner;
		}

		return function_exists( 'as_enqueue_async_action' ) && did_action( 'action_scheduler_init' ) ? 'action-scheduler' : 'wp-cron';
	}

	/**
	 * Take the per-job lock; an atomic insert. A lock older than five minutes is stale and replaced.
	 *
	 * @param string $name Job name.
	 * @return bool
	 */
	private static function lock( string $name ): bool {
		if ( add_option( self::LOCK . $name, time(), '', false ) ) {
			return true;
		}
		if ( self::lock_held( $name ) ) {
			return false;
		}
		delete_option( self::LOCK . $name );

		return add_option( self::LOCK . $name, time(), '', false );
	}

	/**
	 * Whether a fresh lock exists.
	 *
	 * @param string $name Job name.
	 * @return bool
	 */
	private static function lock_held( string $name ): bool {
		$taken = get_option( self::LOCK . $name );

		return false !== $taken && time() - (int) $taken <= self::STALE_LOCK;
	}

	/**
	 * Release the lock.
	 *
	 * @param string $name Job name.
	 */
	private static function unlock( string $name ): void {
		delete_option( self::LOCK . $name );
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

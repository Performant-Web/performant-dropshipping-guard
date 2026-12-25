<?php
/**
 * Schedules a job's next batch on Action Scheduler when it is loaded, or on WP-Cron otherwise (CORE C5).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Core;

/**
 * Each job has one hook, perfguard_job_<name>. Scheduling a batch means queueing that hook; the runner
 * only changes where the queued event lives.
 */
final class JobScheduler {

	public const GROUP = 'perfguard';

	private const HOOK_PREFIX = 'perfguard_job_';

	/**
	 * A forced runner, or null to detect one.
	 *
	 * @var ?string
	 */
	private static ?string $runner = null;

	/**
	 * The hook that runs a job's batches.
	 *
	 * @param string $name Job name.
	 * @return string
	 */
	public static function hook( string $name ): string {
		return self::HOOK_PREFIX . $name;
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
	 * Schedule the next batch to run now.
	 *
	 * @param string $name Job name.
	 */
	public static function schedule( string $name ): void {
		$hook = self::hook( $name );
		if ( 'action-scheduler' === self::runner() ) {
			// Pending only: as_has_scheduled_action() also counts the in-progress action this batch runs in, and a
			// run started from on_done would then wait for a batch nobody queued.
			$pending = self::as(
				'as_get_scheduled_actions',
				array(
					'hook'     => $hook,
					'group'    => self::GROUP,
					'status'   => 'pending',
					'per_page' => 1,
				),
				'ids'
			);
			if ( array() === $pending ) {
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
	public static function unschedule( string $name ): void {
		$hook = self::hook( $name );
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
	public static function runner(): string {
		if ( null !== self::$runner ) {
			return self::$runner;
		}

		return function_exists( 'as_enqueue_async_action' ) && did_action( 'action_scheduler_init' ) ? 'action-scheduler' : 'wp-cron';
	}
}

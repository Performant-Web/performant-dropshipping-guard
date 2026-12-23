<?php
/**
 * The daily full check: its WP-Cron event, scheduled on activation (SPEC §8 F1, §14).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Jobs;

use Performant\DropshippingGuard\Settings;

/**
 * Schedules `perfguard_daily_check` once a day and starts a full check when "Check all products every day" is on.
 * The schedule is kept whatever the setting is: the handler reads the setting, so changing it needs no rescheduling.
 */
final class DailyCheck {

	public const HOOK = 'perfguard_daily_check';

	/**
	 * Hook the handler. Safe to call more than once.
	 */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'run' ) );
	}

	/**
	 * Schedule the daily event unless one exists, so repeated activations leave a single event.
	 */
	public static function schedule(): void {
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::HOOK );
		}
	}

	/**
	 * Remove the daily event (deactivation; uninstall clears it too).
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * The event's handler. A run going restarts after its batch (CheckJob::request_full). Cost of Goods Sold
	 * off returns a WP_Error, which is ignored: nothing starts and nothing is logged.
	 */
	public static function run(): void {
		if ( ! Settings::daily() ) {
			return;
		}
		CheckJob::request_full();
	}
}

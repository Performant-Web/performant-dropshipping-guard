<?php
/**
 * Plugin entry point.
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard;

/**
 * Wires the components together on plugins_loaded. Components are added as they're built (SPEC §9, ROADMAP).
 */
final class Plugin {

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Hook everything up, once.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		// Without a supported WooCommerce the plugin registers nothing but its notice.
		if ( ! Lifecycle::boot() ) {
			return;
		}

		Jobs\CheckJob::register();

		Jobs\DailyCheck::register();

		Listeners::register();

		Rest::register();

		RestMeta::register();

		Admin\Screen::register();

		Admin\OrderBox::register();

		Admin\ListColumns::register();

		Admin\AnalyticsReport::register();

		Status::register();

		Cli::register();

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfguard_loaded' );
	}
}

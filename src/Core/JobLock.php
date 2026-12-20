<?php
/**
 * The per-job lock: one batch of a job runs at a time (CORE C5).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Core;

/**
 * An option per job, inserted atomically so two requests cannot both take it. A lock older than five
 * minutes belongs to a batch that died, so it is replaced.
 */
final class JobLock {

	private const PREFIX     = 'perfguard_joblock_';
	private const STALE_LOCK = 300;

	/**
	 * Take the lock. Fails while a fresh lock exists.
	 *
	 * @param string $name Job name.
	 * @return bool
	 */
	public static function take( string $name ): bool {
		if ( add_option( self::PREFIX . $name, time(), '', false ) ) {
			return true;
		}
		if ( self::held( $name ) ) {
			return false;
		}
		delete_option( self::PREFIX . $name );

		return add_option( self::PREFIX . $name, time(), '', false );
	}

	/**
	 * Whether a fresh lock exists.
	 *
	 * @param string $name Job name.
	 * @return bool
	 */
	public static function held( string $name ): bool {
		$taken = get_option( self::PREFIX . $name );

		return false !== $taken && time() - (int) $taken <= self::STALE_LOCK;
	}

	/**
	 * Release the lock.
	 *
	 * @param string $name Job name.
	 */
	public static function release( string $name ): void {
		delete_option( self::PREFIX . $name );
	}
}

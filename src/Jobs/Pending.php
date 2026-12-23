<?php
/**
 * The pending set: IDs waiting for a re-check (SPEC §8 F2).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Jobs;

use Performant\DropshippingGuard\Cogs;

/**
 * Option `perfguard_pending`, at most 5,000 IDs, autoload off.
 */
final class Pending {

	public const OPTION = 'perfguard_pending';
	public const MAX    = 5000;

	/**
	 * Add IDs. Beyond the cap the set is cleared and a full check requested instead.
	 *
	 * @param int[] $ids Product or variation IDs.
	 */
	public static function add( array $ids ): void {
		$ids = array_values( array_unique( array_merge( self::ids(), array_map( 'intval', $ids ) ) ) );
		if ( count( $ids ) > self::MAX ) {
			delete_option( self::OPTION );
			CheckJob::request_full();
			return;
		}
		if ( array() === $ids ) {
			return;
		}
		update_option( self::OPTION, $ids, false );
		if ( Cogs::enabled() ) {
			CheckJob::start_pending();
		}
	}

	/**
	 * How many IDs wait.
	 */
	public static function count(): int {
		return count( self::ids() );
	}

	/**
	 * Take the whole set, ascending, and delete the option first.
	 *
	 * @return int[]
	 */
	public static function take(): array {
		$ids = self::ids();
		delete_option( self::OPTION );
		sort( $ids );
		return $ids;
	}

	/**
	 * The stored IDs.
	 *
	 * @return int[]
	 */
	private static function ids(): array {
		$value = get_option( self::OPTION, array() );
		return is_array( $value ) ? array_map( 'intval', $value ) : array();
	}
}

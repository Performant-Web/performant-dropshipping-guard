<?php
/**
 * The event log (CORE C6, SPEC §9): our own record of what the plugin did and what failed.
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Core;

/**
 * Kept in one autoload-off option, capped at 30 days and 1,000 entries. Contexts hold ids and our own codes
 * only (AGENTS.md "Never store anything about a customer"): anything else is replaced, so a name or an
 * exception message can't reach the log whichever caller writes it.
 *
 * An entry is time (Unix, UTC), type, code (or ''), and a context of ids, counts and our codes.
 *
 * @phpstan-type Entry array{time: int, type: string, code: string, context: array<string, int|float|bool|string>}
 */
final class Events {

	private const OPTION      = 'perfguard_events';
	private const MAX_ENTRIES = 1000;
	private const KEY_PATTERN = '/^[a-z_]{1,40}$/';
	private const VALUE_RE    = '/^[a-z0-9_.:-]{1,100}$/';

	/**
	 * The clock, as a callable returning Unix time. Tests replace it to fix the time.
	 *
	 * @var callable
	 */
	public static $now = 'time';

	/**
	 * Record an event.
	 *
	 * @param string       $type    Our event name, for example check_done or order_flagged.
	 * @param array<mixed> $context Ids and counts only; anything else is dropped.
	 */
	public static function record( string $type, array $context = array() ): void {
		self::write( $type, '', $context );
	}

	/**
	 * Record a failure, with our own code for what went wrong.
	 *
	 * @param string       $code    For example product_unreadable or job_error.
	 * @param array<mixed> $context Ids and counts only.
	 */
	public static function failure( string $code, array $context = array() ): void {
		self::write( 'failure', $code, $context );
	}

	/**
	 * The newest entries first.
	 *
	 * @param int $limit How many to return at most.
	 * @return list<Entry>
	 */
	public static function recent( int $limit = 20 ): array {
		$entries = array_reverse( self::stored() );
		// A stable sort keeps insertion order for entries written at the same second.
		usort( $entries, static fn ( array $a, array $b ): int => $b['time'] <=> $a['time'] );

		return array_slice( $entries, 0, max( 0, $limit ) );
	}

	/**
	 * The newest entries as plain text lines, for Copy diagnostics (SPEC F5).
	 *
	 * @param int $limit How many to return at most.
	 * @return string[]
	 */
	public static function lines( int $limit = 20 ): array {
		return array_map( array( self::class, 'format_line' ), self::recent( $limit ) );
	}

	/**
	 * Remove every entry.
	 */
	public static function clear(): void {
		delete_option( self::OPTION );
	}

	/**
	 * Append an entry, prune, and save. A failed save is ignored: the log must never break the request writing it.
	 *
	 * @param string       $type    Event type.
	 * @param string       $code    Our code, or an empty string.
	 * @param array<mixed> $context Raw context, filtered here.
	 */
	private static function write( string $type, string $code, array $context ): void {
		$now     = (int) call_user_func( self::$now );
		$entries = self::stored();

		$entries[] = array(
			'time'    => $now,
			'type'    => self::safe_value( $type ),
			'code'    => '' === $code ? '' : self::safe_value( $code ),
			'context' => self::safe_context( $context ),
		);

		update_option( self::OPTION, self::prune( $entries, $now ), false );
	}

	/**
	 * Drop entries older than 30 days, then the oldest ones beyond the cap.
	 *
	 * @param array $entries Entries, oldest first.
	 * @phpstan-param list<Entry> $entries
	 * @param int   $now The current time.
	 * @return list<Entry>
	 */
	private static function prune( array $entries, int $now ): array {
		$cutoff  = $now - 30 * DAY_IN_SECONDS;
		$entries = array_values(
			array_filter( $entries, static fn ( array $entry ): bool => $entry['time'] >= $cutoff )
		);

		return array_slice( $entries, max( 0, count( $entries ) - self::MAX_ENTRIES ) );
	}

	/**
	 * Keep only keys that look like ours and values that are safe to store.
	 *
	 * @param array<mixed> $context Raw context.
	 * @return array<string, int|float|bool|string>
	 */
	private static function safe_context( array $context ): array {
		$safe = array();
		foreach ( $context as $key => $value ) {
			if ( is_string( $key ) && preg_match( self::KEY_PATTERN, $key ) ) {
				$safe[ $key ] = self::safe_scalar( $value );
			}
		}

		return $safe;
	}

	/**
	 * A context value: numbers and booleans as they are, strings only when they look like an id or a code.
	 *
	 * @param mixed $value The raw value.
	 * @return int|float|bool|string
	 */
	private static function safe_scalar( mixed $value ): int|float|bool|string {
		if ( is_int( $value ) || is_float( $value ) || is_bool( $value ) ) {
			return $value;
		}

		return self::safe_value( $value );
	}

	/**
	 * A string that matches our id/code pattern, or "dropped".
	 *
	 * @param mixed $value The raw value.
	 * @return string
	 */
	private static function safe_value( mixed $value ): string {
		return is_string( $value ) && preg_match( self::VALUE_RE, $value ) ? $value : 'dropped';
	}

	/**
	 * One plain-text line: "<Y-m-d H:i:s> UTC <type> <code> key=value ...".
	 *
	 * @param array $entry A stored entry.
	 * @phpstan-param Entry $entry
	 * @return string
	 */
	private static function format_line( array $entry ): string {
		$parts = array( gmdate( 'Y-m-d H:i:s', $entry['time'] ) . ' UTC', $entry['type'] );
		if ( '' !== $entry['code'] ) {
			$parts[] = $entry['code'];
		}
		foreach ( $entry['context'] as $key => $value ) {
			$parts[] = $key . '=' . self::as_text( $value );
		}

		return implode( ' ', $parts );
	}

	/**
	 * A context value as text for a log line.
	 *
	 * @param int|float|bool|string $value The value.
	 * @return string
	 */
	private static function as_text( int|float|bool|string $value ): string {
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}

		return (string) $value;
	}

	/**
	 * The stored entries, oldest first.
	 *
	 * @return list<Entry>
	 */
	private static function stored(): array {
		$value = get_option( self::OPTION, array() );

		return is_array( $value ) ? array_values( $value ) : array();
	}
}

<?php
/**
 * The full check and the pending run, on CORE C5 (SPEC §8 F2).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Jobs;

use Performant\DropshippingGuard\Cogs;
use Performant\DropshippingGuard\Core\Events;
use Performant\DropshippingGuard\Core\Jobs;
use Performant\DropshippingGuard\ProductChecker;
use Throwable;
use WP_Error;

/**
 * One job, `check`, one run at a time: a full walk by ID, or a run over the pending set.
 */
final class CheckJob {

	public const JOB    = 'check';
	public const STATE  = 'perfguard_state';
	private const BATCH = 200;

	/**
	 * Register the job. Safe to call more than once.
	 */
	public static function register(): void {
		Jobs::register(
			self::JOB,
			array(
				'batch'      => array( self::class, 'batch' ),
				'time_limit' => 20,
				'on_done'    => array( self::class, 'on_done' ),
			)
		);
	}

	/**
	 * Ask for a full check. While a run goes, it is restarted (or started after the pending run) once the batch ends.
	 *
	 * @return true|WP_Error
	 */
	public static function request_full() {
		if ( ! Cogs::enabled() ) {
			return new WP_Error( 'perfguard_cogs_off', __( 'Turn on Cost of Goods Sold in WooCommerce to check your products.', 'performant-dropshipping-guard' ), array( 'status' => 409 ) );
		}
		if ( Jobs::running( self::JOB ) ) {
			self::write_state( array( 'restart' => true ) + self::state() );
			return true;
		}
		self::start_full();
		return true;
	}

	/**
	 * Start a pending run when none runs (a running one starts it when it ends).
	 */
	public static function start_pending(): void {
		if ( ! Jobs::running( self::JOB ) ) {
			Jobs::start( self::JOB, array( 'kind' => 'pending' ) );
		}
	}

	/**
	 * Stop the run within one batch; results written so far stay.
	 */
	public static function cancel(): void {
		Jobs::cancel( self::JOB );
	}

	/**
	 * The running check's progress, or null.
	 *
	 * @return array{kind: string, done: int, total: int}|null
	 */
	public static function progress(): ?array {
		$status = Jobs::status( self::JOB );
		if ( ! $status['running'] ) {
			return null;
		}
		$run = Jobs::state( self::JOB );
		return array(
			'kind'  => (string) ( $run['kind'] ?? 'full' ),
			'done'  => $status['progress']['done'],
			'total' => $status['progress']['total'],
		);
	}

	/**
	 * One batch (Core\Jobs calls this).
	 *
	 * @param array<mixed> $state The run's state.
	 * @param float        $deadline microtime to stop at.
	 * @return array<string, mixed>
	 */
	public static function batch( array $state, float $deadline ): array {
		if ( ! Cogs::enabled() ) {
			Jobs::cancel( self::JOB );
			return array(
				'state' => $state,
				'done'  => false,
			);
		}
		if ( 'pending' === ( $state['kind'] ?? '' ) ) {
			return self::pending_batch( $state, $deadline );
		}
		$saved = self::state();
		if ( ! empty( $saved['restart'] ) ) {
			self::write_state( array( 'restart' => false ) + $saved );
			$state = self::full_state();
		}
		return self::full_batch( $state, $deadline );
	}

	/**
	 * End of a run: the summary entry, the stored state of a finished full check, then the next run.
	 *
	 * @param array<mixed> $state     Final state.
	 * @param bool         $cancelled Whether it was cancelled.
	 */
	public static function on_done( array $state, bool $cancelled ): void {
		$kind  = 'pending' === ( $state['kind'] ?? '' ) ? 'pending' : 'full';
		$saved = self::state();
		if ( 'full' === $kind && ! $cancelled ) {
			$error = Jobs::status( self::JOB )['error'];
			self::write_state(
				array(
					'last_full' => '' === $error ? time() : ( $saved['last_full'] ?? 0 ),
					'checked'   => (int) ( $state['checked'] ?? 0 ),
					'skipped'   => (int) ( $state['skipped'] ?? 0 ),
					'error'     => $error,
					'restart'   => false,
				)
			);
		}
		Events::record(
			'check_done',
			array(
				'kind'      => $kind,
				'checked'   => (int) ( $state['checked'] ?? 0 ),
				'skipped'   => (int) ( $state['skipped'] ?? 0 ),
				'cancelled' => $cancelled ? 1 : 0,
			)
		);
		if ( $cancelled ) {
			// A cancel ends every request for this run, restart included, or the next pending run would start a full check.
			if ( ! empty( $saved['restart'] ) ) {
				self::write_state( array( 'restart' => false ) + $saved );
			}
			return;
		}
		if ( ! empty( $saved['restart'] ) ) {
			self::start_full();
		} elseif ( Pending::count() > 0 ) {
			self::start_pending();
		}
	}

	/**
	 * Start a full run and clear the restart flag.
	 */
	private static function start_full(): void {
		$saved = self::state();
		if ( ! empty( $saved['restart'] ) ) {
			self::write_state( array( 'restart' => false ) + $saved );
		}
		Jobs::start( self::JOB, self::full_state() );
	}

	/**
	 * A fresh full-run state.
	 *
	 * @return array<string, mixed>
	 */
	private static function full_state(): array {
		global $wpdb;
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN ('product','product_variation') AND post_status = 'publish'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array(
			'kind'    => 'full',
			'after'   => 0,
			'total'   => $total,
			'done'    => 0,
			'checked' => 0,
			'skipped' => 0,
		);
	}

	/**
	 * One batch of the full walk.
	 *
	 * @param array<mixed> $state    Run state.
	 * @param float        $deadline microtime to stop at.
	 * @return array<string, mixed>
	 */
	private static function full_batch( array $state, float $deadline ): array {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ('product','product_variation') AND post_status = 'publish' AND ID > %d ORDER BY ID ASC LIMIT %d", (int) $state['after'], self::BATCH ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = array_map( 'intval', $ids );

		$handled = 0;
		foreach ( $ids as $id ) {
			if ( $handled > 0 && microtime( true ) >= $deadline ) {
				break;
			}
			self::check_one( $id, $state );
			$state['after'] = $id;
			++$handled;
		}
		return self::result( $state, count( $ids ) === $handled && self::BATCH > count( $ids ) );
	}

	/**
	 * One batch over the pending IDs; the first one takes the set.
	 *
	 * @param array<mixed> $state    Run state.
	 * @param float        $deadline microtime to stop at.
	 * @return array<string, mixed>
	 */
	private static function pending_batch( array $state, float $deadline ): array {
		if ( ! isset( $state['ids'] ) ) {
			$state['ids']     = Pending::take();
			$state['total']   = count( $state['ids'] );
			$state['done']    = 0;
			$state['checked'] = 0;
			$state['skipped'] = 0;
		}
		$handled = 0;
		while ( $handled < self::BATCH && array() !== $state['ids'] && ( 0 === $handled || microtime( true ) < $deadline ) ) {
			self::check_one( (int) array_shift( $state['ids'] ), $state );
			++$handled;
		}
		return self::result( $state, array() === $state['ids'] );
	}

	/**
	 * Check one item; an item that throws is skipped, counted and logged.
	 *
	 * @param int          $id    Item ID.
	 * @param array<mixed> $state Run state, updated.
	 */
	private static function check_one( int $id, array &$state ): void {
		$state['done'] = (int) ( $state['done'] ?? 0 ) + 1;
		try {
			if ( null !== ProductChecker::check( $id ) ) {
				$state['checked'] = (int) ( $state['checked'] ?? 0 ) + 1;
			}
		} catch ( Throwable $e ) {
			$state['skipped'] = (int) ( $state['skipped'] ?? 0 ) + 1;
			Events::failure( 'product_unreadable', array( 'id' => $id ) );
		}
	}

	/**
	 * The batch return value.
	 *
	 * @param array<mixed> $state State after the batch.
	 * @param bool         $done  Whether the run is complete.
	 * @return array<string, mixed>
	 */
	private static function result( array $state, bool $done ): array {
		return array(
			'state'    => $state,
			'done'     => $done,
			'progress' => array(
				'done'  => (int) $state['done'],
				'total' => (int) ( $state['total'] ?? 0 ),
			),
		);
	}

	/**
	 * The stored run state.
	 *
	 * @return array<string, mixed>
	 */
	private static function state(): array {
		$value = get_option( self::STATE, array() );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Store the run state (autoload off).
	 *
	 * @param array<string, mixed> $state The state.
	 */
	private static function write_state( array $state ): void {
		update_option( self::STATE, $state, false );
	}
}

<?php
/**
 * Covers the job runner (CORE C5, SPEC §9): batches, lock, cancel, errors and both schedulers.
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests\Core;

use Performant\DropshippingGuard\Core\Events;
use Performant\DropshippingGuard\Core\Jobs;
use RuntimeException;
use WP_UnitTestCase;

/**
 * A test job counts through 450 items, 200 a batch.
 */
class JobsTest extends WP_UnitTestCase {

	/**
	 * The on_done calls: each is the cancelled flag.
	 *
	 * @var bool[]
	 */
	private array $done_calls = array();

	/**
	 * Whether the batch should throw.
	 *
	 * @var bool
	 */
	private bool $throw = false;

	/**
	 * Whether the batch should cancel its own run, while it holds the lock.
	 *
	 * @var bool
	 */
	private bool $cancel_in_batch = false;

	public function set_up() {
		parent::set_up();
		$this->clean();
		Jobs::use_runner( 'wp-cron' );
		Events::clear();
		Jobs::register(
			'test',
			array(
				'batch'   => function ( array $state ): array {
					if ( $this->throw ) {
						throw new RuntimeException( 'secret@example.com' );
					}
					if ( $this->cancel_in_batch ) {
						Jobs::cancel( 'test' );
					}
					$done = min( 450, $state['done'] + 200 );
					return array(
						'state'    => array( 'done' => $done ),
						'done'     => 450 === $done,
						'progress' => array(
							'done'  => $done,
							'total' => 450,
						),
					);
				},
				'on_done' => function ( array $state, bool $cancelled ): void {
					$this->done_calls[] = $cancelled;
				},
			)
		);
	}

	public function tear_down() {
		$this->clean();
		Jobs::use_runner( null );
		parent::tear_down();
	}

	private function clean(): void {
		delete_option( 'perfguard_jobs' );
		delete_option( 'perfguard_joblock_test' );
		wp_clear_scheduled_hook( 'perfguard_job_test' );
		$this->done_calls      = array();
		$this->throw           = false;
		$this->cancel_in_batch = false;
	}

	public function test_three_batches_finish_the_run() {
		$this->assertTrue( Jobs::start( 'test', array( 'done' => 0 ) ) );
		$seen = array();
		for ( $i = 0; $i < 3; $i++ ) {
			Jobs::run_next( 'test' );
			$seen[] = Jobs::status( 'test' )['progress']['done'];
		}

		$this->assertSame( array( 200, 400, 450 ), $seen );
		$this->assertSame( 450, Jobs::status( 'test' )['progress']['total'] );
		$this->assertSame( array( false ), $this->done_calls );
		$this->assertFalse( Jobs::running( 'test' ) );
		$this->assertFalse( wp_next_scheduled( 'perfguard_job_test' ) );
	}

	public function test_second_start_is_refused() {
		$this->assertTrue( Jobs::start( 'test', array( 'done' => 0 ) ) );
		$this->assertFalse( Jobs::start( 'test', array( 'done' => 0 ) ) );
	}

	public function test_cancel_after_a_batch_stops_the_run() {
		Jobs::start( 'test', array( 'done' => 0 ) );
		Jobs::run_next( 'test' );
		Jobs::cancel( 'test' );

		$this->assertFalse( wp_next_scheduled( 'perfguard_job_test' ) );
		$this->assertSame( array( true ), $this->done_calls );
		Jobs::run_next( 'test' );
		$this->assertSame( 200, Jobs::status( 'test' )['progress']['done'] );
		$this->assertCount( 1, $this->done_calls );
	}

	public function test_cancel_during_a_batch_ends_the_run_after_it() {
		Jobs::start( 'test', array( 'done' => 0 ) );
		$this->cancel_in_batch = true;
		Jobs::run_next( 'test' );

		$this->assertFalse( Jobs::running( 'test' ) );
		$this->assertSame( array( true ), $this->done_calls );
		$this->assertFalse( wp_next_scheduled( 'perfguard_job_test' ) );
	}

	public function test_a_throwing_batch_ends_the_run_with_one_event() {
		Jobs::start( 'test', array( 'done' => 0 ) );
		$this->throw = true;
		Jobs::run_next( 'test' );

		$this->assertFalse( Jobs::running( 'test' ) );
		$this->assertSame( 'job_error', Jobs::status( 'test' )['error'] );
		$this->assertSame( array( false ), $this->done_calls );
		$this->assertFalse( get_option( 'perfguard_joblock_test' ) );
		$this->assertFalse( wp_next_scheduled( 'perfguard_job_test' ) );

		$lines = Events::lines( 10 );
		$this->assertCount( 1, $lines );
		$this->assertStringEndsWith( 'failure job_error job=test class=runtimeexception', $lines[0] );
	}

	public function test_a_fresh_lock_blocks_and_a_stale_lock_does_not() {
		Jobs::start( 'test', array( 'done' => 0 ) );
		update_option( 'perfguard_joblock_test', time(), false );
		Jobs::run_next( 'test' );
		$this->assertSame( 0, Jobs::status( 'test' )['progress']['done'] );

		update_option( 'perfguard_joblock_test', time() - 6 * MINUTE_IN_SECONDS, false );
		Jobs::run_next( 'test' );
		$this->assertSame( 200, Jobs::status( 'test' )['progress']['done'] );
	}

	public function test_wp_cron_schedules_the_next_batch() {
		Jobs::start( 'test', array( 'done' => 0 ) );
		wp_clear_scheduled_hook( 'perfguard_job_test' );
		Jobs::run_next( 'test' );

		$this->assertNotFalse( wp_next_scheduled( 'perfguard_job_test' ) );
	}

	public function test_action_scheduler_schedules_the_next_batch() {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			$this->markTestSkipped( 'Action Scheduler is not loaded.' );
		}
		Jobs::use_runner( 'action-scheduler' );
		Jobs::start( 'test', array( 'done' => 0 ) );
		Jobs::run_next( 'test' );

		$pending = as_get_scheduled_actions(
			array(
				'hook'   => 'perfguard_job_test',
				'group'  => 'perfguard',
				'status' => \ActionScheduler_Store::STATUS_PENDING,
			),
			'ids'
		);
		$this->assertCount( 1, $pending );
		Jobs::cancel( 'test' );
	}

	/**
	 * A run started from on_done lives inside the batch's own, still in-progress, action: it needs a new one.
	 */
	public function test_action_scheduler_queues_a_batch_while_the_current_action_is_in_progress() {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			$this->markTestSkipped( 'Action Scheduler is not loaded.' );
		}
		Jobs::use_runner( 'action-scheduler' );
		Jobs::start( 'test', array( 'done' => 0 ) );
		$ids = as_get_scheduled_actions(
			array(
				'hook'   => 'perfguard_job_test',
				'status' => \ActionScheduler_Store::STATUS_PENDING,
			),
			'ids'
		);
		\ActionScheduler::store()->log_execution( (string) $ids[0] );

		\Performant\DropshippingGuard\Core\JobScheduler::schedule( 'test' );

		$pending = as_get_scheduled_actions(
			array(
				'hook'   => 'perfguard_job_test',
				'status' => \ActionScheduler_Store::STATUS_PENDING,
			),
			'ids'
		);
		$this->assertCount( 1, $pending );
		Jobs::cancel( 'test' );
	}

	/**
	 * WordPress 6.6 changed the stored autoload value from 'no' to 'off', so both count as not autoloaded.
	 */
	public function test_the_option_is_not_autoloaded() {
		Jobs::start( 'test', array( 'done' => 0 ) );
		$autoload = $GLOBALS['wpdb']->get_var( "SELECT autoload FROM {$GLOBALS['wpdb']->options} WHERE option_name = 'perfguard_jobs'" );

		$this->assertContains( $autoload, array( 'no', 'off' ) );
	}
}

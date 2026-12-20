<?php
/**
 * Covers the event log (CORE C6, SPEC §9): retention, the entry cap, context filtering and the plain-text lines.
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests\Core;

use Performant\DropshippingGuard\Core\Events;
use WP_UnitTestCase;

/**
 * Each test fixes the clock through Events::$now so the 30-day and 1,000-entry rules are exact.
 */
class EventsTest extends WP_UnitTestCase {

	/**
	 * The fixed "now" used by the clock.
	 *
	 * @var int
	 */
	private int $clock = 0;

	public function set_up() {
		parent::set_up();
		delete_option( 'perfguard_events' );
		$this->clock = gmmktime( 10, 0, 0, 12, 20, 2026 );
		Events::$now = fn () => $this->clock;
	}

	public function tear_down() {
		Events::$now = 'time';
		delete_option( 'perfguard_events' );
		parent::tear_down();
	}

	public function test_record_then_failure_gives_two_entries_newest_first() {
		Events::record( 'check_done' );
		Events::failure( 'product_unreadable', array( 'id' => 42 ) );

		$this->assertCount( 2, Events::recent( 10 ) );
		$newest = Events::recent( 1 );
		$this->assertCount( 1, $newest );
		$this->assertSame( 'failure', $newest[0]['type'] );
		$this->assertSame( 'product_unreadable', $newest[0]['code'] );
	}

	public function test_lines_are_plain_text_with_key_value_context() {
		Events::failure( 'product_unreadable', array( 'id' => 42 ) );

		$this->assertSame(
			array( '2026-12-20 10:00:00 UTC failure product_unreadable id=42' ),
			Events::lines( 20 )
		);
	}

	public function test_lines_omit_an_empty_code() {
		Events::record( 'check_done' );

		$this->assertSame( array( '2026-12-20 10:00:00 UTC check_done' ), Events::lines( 20 ) );
	}

	public function test_entries_older_than_thirty_days_are_pruned_on_the_next_write() {
		$now = $this->clock;

		$this->clock = $now - 31 * DAY_IN_SECONDS;
		Events::record( 'gone' );

		$this->clock = $now - 29 * DAY_IN_SECONDS;
		Events::record( 'kept' );

		$this->clock = $now;
		Events::record( 'new' );

		$types = array_column( Events::recent( 10 ), 'type' );
		$this->assertSame( array( 'new', 'kept' ), $types );
	}

	public function test_the_log_keeps_at_most_1000_entries_and_drops_the_oldest() {
		for ( $i = 0; $i < 1005; $i++ ) {
			Events::record( 'tick', array( 'n' => $i ) );
		}

		$entries = Events::recent( 2000 );
		$this->assertCount( 1000, $entries );
		$this->assertSame( 1004, $entries[0]['context']['n'] );
		$this->assertSame( 5, $entries[999]['context']['n'] );
	}

	public function test_context_keeps_ids_and_drops_names_and_odd_keys() {
		Events::record(
			'order_flagged',
			array(
				'name'  => 'Jane Doe',
				'id'    => 7,
				'Email' => 'x@y.z',
			)
		);

		$this->assertSame(
			array(
				'name' => 'dropped',
				'id'   => 7,
			),
			Events::recent( 1 )[0]['context']
		);
	}

	public function test_the_option_is_not_autoloaded() {
		Events::record( 'check_done' );

		$this->assertArrayNotHasKey( 'perfguard_events', wp_load_alloptions() );
	}

	public function test_clear_removes_every_entry() {
		Events::record( 'check_done' );
		Events::clear();

		$this->assertSame( array(), Events::recent( 20 ) );
		$this->assertSame( array(), Events::lines( 20 ) );
	}
}

<?php
/**
 * Covers the per-job lock that keeps one batch running at a time (CORE C5).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests\Core;

use Performant\DropshippingGuard\Core\JobLock;
use WP_UnitTestCase;

/**
 * Take, stale-replace, release, and the option's autoload flag.
 */
class JobLockTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		delete_option( 'perfguard_joblock_lockspec' );
	}

	public function tear_down() {
		delete_option( 'perfguard_joblock_lockspec' );
		parent::tear_down();
	}

	public function test_take_succeeds_once_and_then_fails_while_fresh() {
		$this->assertTrue( JobLock::take( 'lockspec' ) );
		$this->assertFalse( JobLock::take( 'lockspec' ) );
		$this->assertTrue( JobLock::held( 'lockspec' ) );
	}

	public function test_a_stale_lock_is_replaced() {
		update_option( 'perfguard_joblock_lockspec', time() - 301, false );

		$this->assertTrue( JobLock::take( 'lockspec' ) );
	}

	public function test_release_deletes_the_lock() {
		JobLock::take( 'lockspec' );
		JobLock::release( 'lockspec' );

		$this->assertFalse( JobLock::held( 'lockspec' ) );
		$this->assertFalse( get_option( 'perfguard_joblock_lockspec' ) );
		$this->assertTrue( JobLock::take( 'lockspec' ) );
	}

	public function test_the_lock_option_is_not_autoloaded() {
		JobLock::take( 'lockspec' );
		$autoload = $GLOBALS['wpdb']->get_var( "SELECT autoload FROM {$GLOBALS['wpdb']->options} WHERE option_name = 'perfguard_joblock_lockspec'" );

		$this->assertContains( $autoload, array( 'no', 'off' ) );
	}
}

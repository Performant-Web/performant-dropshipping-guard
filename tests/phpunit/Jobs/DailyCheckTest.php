<?php
/**
 * DailyCheck: SPEC §8 F1 the daily full check, scheduled on activation.
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests\Jobs;

use Automattic\WooCommerce\Internal\Features\FeaturesController;
use Performant\DropshippingGuard\Core\Events;
use Performant\DropshippingGuard\Core\Jobs;
use Performant\DropshippingGuard\Jobs\CheckJob;
use Performant\DropshippingGuard\Jobs\DailyCheck;
use Performant\DropshippingGuard\Lifecycle;
use Performant\DropshippingGuard\Settings;
use WP_UnitTestCase;

/**
 * Covers src/Jobs/DailyCheck.php.
 */
class DailyCheckTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'GuardLab' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		Lifecycle::stub_wc_version( '10.3.0' );
		$this->cogs( true );
		Jobs::use_runner( 'wp-cron' );
		CheckJob::register();
		DailyCheck::register();
		Events::clear();
		delete_option( 'perfguard_jobs' );
		delete_option( 'perfguard_state' );
		delete_option( 'perfguard_pending' );
		delete_option( 'perfguard_settings' );
		wp_clear_scheduled_hook( DailyCheck::HOOK );
	}

	public function tear_down() {
		Lifecycle::stub_wc_version( false );
		wp_clear_scheduled_hook( DailyCheck::HOOK );
		delete_option( 'perfguard_jobs' );
		delete_option( 'perfguard_settings' );
		$this->cogs( true );
		parent::tear_down();
	}

	/**
	 * Turn WooCommerce's Cost of Goods Sold feature on or off.
	 *
	 * @param bool $on Whether it is on.
	 */
	private function cogs( bool $on ): void {
		wc_get_container()->get( FeaturesController::class )->change_feature_enable( 'cost_of_goods_sold', $on );
	}

	/**
	 * How many events are scheduled for the daily hook.
	 */
	private function scheduled_count(): int {
		$count = 0;
		foreach ( _get_cron_array() as $hooks ) {
			$count += isset( $hooks[ DailyCheck::HOOK ] ) ? count( $hooks[ DailyCheck::HOOK ] ) : 0;
		}
		return $count;
	}

	public function test_activation_schedules_one_daily_event_even_when_activated_twice(): void {
		Lifecycle::activate();
		Lifecycle::activate();
		$this->assertNotFalse( wp_next_scheduled( DailyCheck::HOOK ) );
		$this->assertSame( 'daily', wp_get_schedule( DailyCheck::HOOK ) );
		$this->assertSame( 1, $this->scheduled_count() );
	}

	public function test_daily_action_starts_a_full_run_when_daily_is_on(): void {
		Settings::save( array( 'daily' => true ) );
		do_action( 'perfguard_daily_check' );
		$this->assertTrue( Jobs::running( CheckJob::JOB ) );
		$this->assertSame( 'full', CheckJob::progress()['kind'] );
	}

	public function test_daily_action_does_nothing_when_daily_is_off(): void {
		Settings::save( array( 'daily' => false ) );
		do_action( 'perfguard_daily_check' );
		$this->assertFalse( Jobs::running( CheckJob::JOB ) );
		$this->assertSame( array(), Events::recent() );
	}

	public function test_daily_action_with_cogs_off_starts_nothing_and_logs_nothing(): void {
		Settings::save( array( 'daily' => true ) );
		$this->cogs( false );
		do_action( 'perfguard_daily_check' );
		$this->assertFalse( Jobs::running( CheckJob::JOB ) );
		$this->assertSame( array(), Events::recent() );
	}

	public function test_daily_action_during_a_run_sets_restart_instead_of_a_second_run(): void {
		Settings::save( array( 'daily' => true ) );
		$this->assertTrue( CheckJob::request_full() );
		$this->assertTrue( Jobs::running( CheckJob::JOB ) );

		do_action( 'perfguard_daily_check' );

		$state = get_option( CheckJob::STATE, array() );
		$this->assertTrue( ! empty( $state['restart'] ) );
		$this->assertTrue( Jobs::running( CheckJob::JOB ) );
	}
}

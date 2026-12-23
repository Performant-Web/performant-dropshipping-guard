<?php
/**
 * Pending: SPEC §8 F2 the pending set.
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests\Jobs;

use Automattic\WooCommerce\Internal\Features\FeaturesController;
use Performant\DropshippingGuard\Core\Jobs;
use Performant\DropshippingGuard\Jobs\CheckJob;
use Performant\DropshippingGuard\Jobs\Pending;
use WC_Product_Simple;
use WP_UnitTestCase;

/**
 * Covers src/Jobs/Pending.php.
 */
class PendingTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'GuardLab' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		$this->cogs( true );
		Jobs::use_runner( 'wp-cron' );
		CheckJob::register();
		delete_option( 'perfguard_jobs' );
		delete_option( 'perfguard_state' );
		delete_option( 'perfguard_pending' );
	}

	public function tear_down() {
		delete_option( 'perfguard_jobs' );
		$this->cogs( true );
		parent::tear_down();
	}

	private function product(): int {
		$p = new WC_Product_Simple();
		$p->set_name( 'P' );
		$p->set_status( 'publish' );
		$p->set_regular_price( '20.00' );
		$p->set_cogs_value( 10.0 );
		return $p->save();
	}

	public function test_more_than_5000_ids_clear_the_set_and_start_a_full_check(): void {
		Pending::add( range( 1, 6000 ) );
		$this->assertFalse( get_option( 'perfguard_pending' ) );
		$this->assertTrue( Jobs::running( 'check' ) );
		$this->assertSame( 'full', CheckJob::progress()['kind'] );
	}

	public function test_ids_added_during_a_full_run_get_a_pending_run_after_it(): void {
		$ids = array();
		for ( $i = 0; $i < 6; $i++ ) {
			$ids[] = $this->product();
		}
		CheckJob::request_full();
		Pending::add( array_slice( $ids, 0, 5 ) );
		$this->assertSame( 5, Pending::count() );
		Jobs::run_next( 'check' );
		$last_full = get_option( 'perfguard_state' )['last_full'];

		$this->assertTrue( Jobs::running( 'check' ) );
		$this->assertSame( 'pending', CheckJob::progress()['kind'] );
		update_post_meta( $ids[0], '_perfguard_status', 'stale' );
		Jobs::run_next( 'check' );

		$this->assertFalse( Jobs::running( 'check' ) );
		$this->assertSame( 'ok', get_post_meta( $ids[0], '_perfguard_status', true ) );
		$this->assertSame( $last_full, get_option( 'perfguard_state' )['last_full'] );
		$this->assertFalse( get_option( 'perfguard_pending' ) );
	}

	/**
	 * Turn Cost of Goods Sold on or off.
	 *
	 * @param bool $on Whether it is on.
	 */
	private function cogs( bool $on ): void {
		wc_get_container()->get( FeaturesController::class )->change_feature_enable( 'cost_of_goods_sold', $on );
	}
}

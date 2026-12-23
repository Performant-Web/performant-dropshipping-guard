<?php
/**
 * CheckJob: SPEC §8 F2 The full check.
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests\Jobs;

use Automattic\WooCommerce\Internal\Features\FeaturesController;
use Performant\DropshippingGuard\Core\Events;
use Performant\DropshippingGuard\Core\Jobs;
use Performant\DropshippingGuard\Jobs\CheckJob;
use Performant\DropshippingGuard\Jobs\Pending;
use Performant\DropshippingGuard\Lifecycle;
use RuntimeException;
use WC_Product_Simple;
use WP_UnitTestCase;

/**
 * Covers src/Jobs/CheckJob.php.
 */
class CheckJobTest extends WP_UnitTestCase {

	/**
	 * IDs of the products made by make_products(), ascending.
	 *
	 * @var int[]
	 */
	private array $ids = array();

	public function set_up() {
		parent::set_up();
		$this->cogs( true );
		Jobs::use_runner( 'wp-cron' );
		CheckJob::register();
		Events::clear();
		delete_option( 'perfguard_jobs' );
		delete_option( 'perfguard_state' );
		delete_option( 'perfguard_pending' );
	}

	public function tear_down() {
		remove_all_filters( 'perfguard_product_cost' );
		delete_option( 'perfguard_jobs' );
		$this->cogs( true );
		parent::tear_down();
	}

	/**
	 * Make published simple products with a cost.
	 *
	 * @param int $count How many.
	 */
	private function make_products( int $count ): void {
		for ( $i = 0; $i < $count; $i++ ) {
			$p = new WC_Product_Simple();
			$p->set_name( 'P' . $i );
			$p->set_status( 'publish' );
			$p->set_regular_price( '20.00' );
			$p->set_cogs_value( 10.0 );
			$this->ids[] = $p->save();
		}
		sort( $this->ids );
	}

	private function status( int $id ): string {
		return (string) get_post_meta( $id, '_perfguard_status', true );
	}

	public function test_450_products_run_in_three_batches(): void {
		$this->make_products( 450 );
		$this->assertTrue( CheckJob::request_full() );

		$totals = array();
		while ( Jobs::running( 'check' ) ) {
			Jobs::run_next( 'check' );
			$totals[] = Jobs::status( 'check' )['progress']['done'];
		}

		$this->assertSame( array( 200, 400, 450 ), $totals );
		foreach ( $this->ids as $id ) {
			$this->assertNotSame( '', $this->status( $id ) );
		}
		$state = get_option( 'perfguard_state' );
		$this->assertSame( 450, $state['checked'] );
		$this->assertSame( 0, $state['skipped'] );
		$this->assertGreaterThan( 0, $state['last_full'] );
		$events = array_filter(
			Events::recent( 50 ),
			static fn ( $e ) => 'check_done' === $e['type']
		);
		$this->assertCount( 1, $events );
	}

	public function test_cancel_after_the_first_batch_keeps_its_results(): void {
		$this->make_products( 450 );
		CheckJob::request_full();
		Jobs::run_next( 'check' );
		$this->assertSame( 200, CheckJob::progress()['done'] );
		CheckJob::cancel();
		Jobs::run_next( 'check' );

		$this->assertNull( CheckJob::progress() );
		foreach ( $this->ids as $i => $id ) {
			if ( $i < 200 ) {
				$this->assertNotSame( '', $this->status( $id ) );
			} else {
				$this->assertSame( '', $this->status( $id ) );
			}
		}
		$this->assertArrayNotHasKey( 'last_full', (array) get_option( 'perfguard_state', array() ) );
	}

	public function test_a_request_during_a_run_restarts_it_from_the_start(): void {
		$this->make_products( 450 );
		CheckJob::request_full();
		Jobs::run_next( 'check' );
		CheckJob::request_full();
		Jobs::run_next( 'check' );
		$this->assertSame( 200, CheckJob::progress()['done'] );
		while ( Jobs::running( 'check' ) ) {
			Jobs::run_next( 'check' );
		}
		$this->assertSame( 450, get_option( 'perfguard_state' )['checked'] );
	}

	public function test_cancel_clears_a_requested_restart(): void {
		$this->make_products( 450 );
		CheckJob::request_full();
		Jobs::run_next( 'check' );
		CheckJob::request_full();
		CheckJob::cancel();
		Jobs::run_next( 'check' );

		$this->assertFalse( get_option( 'perfguard_state' )['restart'] );
		Pending::add( array( $this->ids[0] ) );
		CheckJob::start_pending();
		while ( Jobs::running( 'check' ) ) {
			Jobs::run_next( 'check' );
		}
		$this->assertFalse( Jobs::running( 'check' ) );
		$this->assertFalse( get_option( 'perfguard_state' )['restart'] );
	}

	public function test_an_item_that_throws_is_skipped_and_logged(): void {
		$this->make_products( 3 );
		$bad = $this->ids[1];
		add_filter(
			'perfguard_product_cost',
			static function ( $cost, $product ) use ( $bad ) {
				if ( $product->get_id() === $bad ) {
					throw new RuntimeException( 'boom' );
				}
				return $cost;
			},
			10,
			2
		);
		CheckJob::request_full();
		while ( Jobs::running( 'check' ) ) {
			Jobs::run_next( 'check' );
		}
		$state = get_option( 'perfguard_state' );
		$this->assertSame( 2, $state['checked'] );
		$this->assertSame( 1, $state['skipped'] );
		$matches = array_filter(
			Events::lines( 20 ),
			static fn ( $line ) => str_ends_with( $line, 'failure product_unreadable id=' . $bad )
		);
		$this->assertCount( 1, $matches );
	}

	public function test_cogs_off_returns_a_409_and_schedules_nothing(): void {
		$this->make_products( 2 );
		$this->cogs( false );
		$result = CheckJob::request_full();
		$this->assertWPError( $result );
		$this->assertSame( 'perfguard_cogs_off', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertFalse( Jobs::running( 'check' ) );
		Lifecycle::stub_wc_version( '10.3.0' );
		Lifecycle::activate();
		Lifecycle::stub_wc_version( false );
		$this->assertFalse( Jobs::running( 'check' ) );
		$this->assertFalse( wp_next_scheduled( 'perfguard_job_check' ) );
	}

	public function test_deactivate_stops_the_run_and_keeps_results(): void {
		$this->make_products( 450 );
		CheckJob::request_full();
		Jobs::run_next( 'check' );
		Lifecycle::deactivate();
		$this->assertFalse( Jobs::running( 'check' ) );
		$this->assertFalse( wp_next_scheduled( 'perfguard_job_check' ) );
		$this->assertNotSame( '', $this->status( $this->ids[0] ) );
	}

	public function test_a_batch_makes_no_http_request(): void {
		$this->make_products( 200 );
		$requests = 0;
		add_filter(
			'pre_http_request',
			static function ( $pre ) use ( &$requests ) {
				++$requests;
				return $pre;
			}
		);
		CheckJob::request_full();
		Jobs::run_next( 'check' );
		$this->assertSame( 0, $requests );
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

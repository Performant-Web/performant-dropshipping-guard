<?php
/**
 * Listeners: SPEC §8 F1 When it runs.
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests;

use Automattic\WooCommerce\Internal\Features\FeaturesController;
use Performant\DropshippingGuard\Core\Events;
use Performant\DropshippingGuard\Core\Jobs;
use Performant\DropshippingGuard\Jobs\CheckJob;
use Performant\DropshippingGuard\Listeners;
use WC_Product_Simple;
use WC_Product_Variable;
use WC_Product_Variation;
use WP_UnitTestCase;

/**
 * Covers src/Listeners.php.
 */
class ListenersTest extends WP_UnitTestCase {

	/**
	 * Lab product IDs by name.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'GuardLab' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		update_option( 'perfguard_version', '1' );
		Jobs::use_runner( 'wp-cron' );
		CheckJob::register();
		\GuardLab::store();
		$this->ids = \GuardLab::products();
		$this->reset();
	}

	public function tear_down() {
		Listeners::flush();
		delete_option( 'perfguard_pending' );
		delete_option( 'perfguard_jobs' );
		\GuardLab::teardown();
		parent::tear_down();
	}

	/**
	 * Forget what building the lab collected and stored.
	 */
	private function reset(): void {
		Listeners::flush();
		foreach ( array( '_perfguard_status', '_perfguard_price_ex', '_perfguard_cost', '_perfguard_margin_pct', '_perfguard_sort' ) as $key ) {
			delete_post_meta_by_key( $key );
		}
		delete_option( 'perfguard_pending' );
		delete_option( 'perfguard_jobs' );
		delete_option( 'perfguard_state' );
		Events::clear();
		wp_cache_flush();
	}

	private function cogs( bool $on ): void {
		wc_get_container()->get( FeaturesController::class )->change_feature_enable( 'cost_of_goods_sold', $on );
	}

	private function status( int $id ): string {
		return (string) get_post_meta( $id, '_perfguard_status', true );
	}

	private function save_variation( int $id, string $price = '20.00' ): void {
		$v = wc_get_product( $id );
		$v->set_regular_price( $price );
		$v->save();
	}

	public function test_five_variations_saved_check_one_and_queue_four(): void {
		$parent = new WC_Product_Variable();
		$parent->set_name( 'Five' );
		$parent->set_sku( \GuardLab::SKU_PREFIX . 'FIVE' );
		$parent->set_cogs_value( 10.0 );
		$pid = $parent->save();
		$all = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$v = new WC_Product_Variation();
			$v->set_parent_id( $pid );
			$v->set_sku( \GuardLab::SKU_PREFIX . 'FIVE' . $i );
			$v->set_regular_price( '20.00' );
			$v->set_status( 'publish' );
			$all[] = $v->save();
		}
		$this->reset();

		foreach ( $all as $id ) {
			$this->save_variation( $id, '21.00' );
		}
		Listeners::flush();

		$checked = array_values( array_filter( $all, fn( $id ) => '' !== $this->status( $id ) ) );
		$this->assertCount( 1, $checked );
		$this->assertSame( $all[0], $checked[0] );
		$pending = (array) get_option( 'perfguard_pending', array() );
		$expect  = array_slice( $all, 1 );
		sort( $pending );
		$this->assertSame( $expect, $pending );
	}

	public function test_inherited_cost_follows_the_parent(): void {
		$vid = $this->ids['Inherits'];
		$pid = wp_get_post_parent_id( $vid );
		$this->save_variation( $vid );
		Listeners::flush();
		$this->assertSame( 'ok', $this->status( $vid ) );

		$parent = wc_get_product( $pid );
		$parent->set_cogs_value( 25.0 );
		$parent->save();
		Listeners::flush();
		Jobs::run_next( 'check' );
		$this->assertSame( 'below_cost', $this->status( $vid ) );
	}

	public function test_cost_of_goods_sold_off_writes_nothing(): void {
		$this->cogs( false );
		$p = new WC_Product_Simple();
		$p->set_name( 'Off' );
		$p->set_regular_price( '20.00' );
		$p->set_status( 'publish' );
		$id = $p->save();
		Listeners::flush();
		$this->assertSame( '', $this->status( $id ) );
		$this->assertFalse( Jobs::running( 'check' ) );
	}

	public function test_trashing_a_published_product_makes_it_not_for_sale(): void {
		$id = $this->ids['Below cost tee'];
		\Performant\DropshippingGuard\ProductChecker::check( $id );
		$this->assertNotSame( 'not_for_sale', $this->status( $id ) );
		wp_trash_post( $id );
		Listeners::flush();
		$this->assertSame( 'not_for_sale', $this->status( $id ) );
	}

	public function test_a_price_change_is_checked_once_with_the_new_price(): void {
		$id = $this->ids['Good hoodie'];
		$p  = wc_get_product( $id );
		$p->set_regular_price( '55.00' );
		$p->save();
		Listeners::flush();
		$this->assertSame( '55.00', get_post_meta( $id, '_perfguard_price_ex', true ) );
		$this->assertFalse( get_option( 'perfguard_pending' ) );
	}

	public function test_without_the_version_option_a_save_writes_nothing(): void {
		delete_option( 'perfguard_version' );
		$id = $this->ids['Good hoodie'];
		$p  = wc_get_product( $id );
		$p->set_regular_price( '55.00' );
		$p->save();
		Listeners::flush();
		$this->assertSame( '', $this->status( $id ) );
	}

	public function test_a_throwing_check_leaves_the_save_untouched_and_logs_it(): void {
		$id = $this->ids['Good hoodie'];
		add_filter(
			'perfguard_product_cost',
			static function () {
				throw new \RuntimeException( 'boom' );
			}
		);
		$p = wc_get_product( $id );
		$p->set_regular_price( '55.00' );
		$p->save();
		$before = \GuardLab::snapshot();
		Listeners::flush();
		$this->assertEquals( $before, \GuardLab::snapshot() );
		$this->assertSame( '', $this->status( $id ) );
		$lines = Events::lines( 5 );
		$this->assertCount( 1, $lines );
		$this->assertStringContainsString( 'product_check_error', $lines[0] );
		$this->assertStringContainsString( ' id=' . $id . ' class=runtimeexception', $lines[0] );
	}

	/**
	 * A variable product with N published variations, and the parent's ID and the variation IDs.
	 *
	 * @param int    $count Number of variations.
	 * @param string $sku   SKU stem, unique per test.
	 * @return array{int, list<int>}
	 */
	private function variable_with( int $count, string $sku ): array {
		$parent = new WC_Product_Variable();
		$parent->set_name( $sku );
		$parent->set_sku( \GuardLab::SKU_PREFIX . $sku );
		$parent->set_cogs_value( 10.0 );
		$pid = $parent->save();
		$all = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$v = new WC_Product_Variation();
			$v->set_parent_id( $pid );
			$v->set_sku( \GuardLab::SKU_PREFIX . $sku . $i );
			$v->set_regular_price( '20.00' );
			$v->set_status( 'publish' );
			$all[] = $v->save();
		}
		return array( $pid, $all );
	}

	public function test_a_variable_parent_save_checks_one_variation_and_queues_the_rest(): void {
		list( $pid, $all ) = $this->variable_with( 3, 'PSAVE' );
		$this->reset();

		$parent = wc_get_product( $pid );
		$parent->set_name( 'Parent save, renamed' );
		$parent->save();
		Listeners::flush();

		$this->assertSame( '', $this->status( $pid ) );
		$checked = array_values( array_filter( $all, fn( $id ) => '' !== $this->status( $id ) ) );
		$this->assertCount( 1, $checked );
		$pending = (array) get_option( 'perfguard_pending', array() );
		$expect  = array_values( array_diff( $all, $checked ) );
		sort( $pending );
		sort( $expect );
		$this->assertSame( $expect, $pending );
	}

	public function test_a_variable_parent_leaving_publish_queues_its_variations_not_itself(): void {
		list( $pid, $all ) = $this->variable_with( 3, 'PDRAFT' );
		$this->reset();

		wp_update_post(
			array(
				'ID'          => $pid,
				'post_status' => 'draft',
			)
		);
		Listeners::flush();

		$this->assertSame( '', $this->status( $pid ) );
		$checked = array_values( array_filter( $all, fn( $id ) => '' !== $this->status( $id ) ) );
		$this->assertCount( 1, $checked );
		$pending = (array) get_option( 'perfguard_pending', array() );
		$seen    = array_merge( $checked, $pending );
		sort( $seen );
		$this->assertSame( $all, $seen );
	}

	public function test_one_simple_save_stays_within_the_query_budget(): void {
		$id = $this->ids['Good hoodie'];
		$p  = wc_get_product( $id );
		$p->set_regular_price( '56.00' );
		$http = 0;
		add_filter(
			'pre_http_request',
			static function ( $r ) use ( &$http ) {
				++$http;
				return $r;
			}
		);
		// The save itself is WooCommerce's work. Only the flush runs ours, so only its queries are counted.
		// Per-caller attribution (SPEC §10) is not visible here: the query filter and $wpdb->queries both stay silent.
		$p->save();
		$before = get_num_queries();
		Listeners::flush();
		$ours = get_num_queries() - $before;
		// Zero queries would pass the budget below, so the count must be proven to see the check.
		$this->assertGreaterThan( 0, $ours );
		$this->assertLessThanOrEqual( 12, $ours );
		$this->assertSame( 0, $http );
	}
}

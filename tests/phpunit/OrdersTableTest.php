<?php
/**
 * OrdersTable: SPEC §8 F4 The Orders tab, §15 question 3.
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests;

use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;
use Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer;
use Performant\DropshippingGuard\Admin\OrdersTable;
use Performant\DropshippingGuard\OrderChecker;
use WP_UnitTestCase;

/**
 * Covers src/Admin/OrdersTable.php.
 */
class OrdersTableTest extends WP_UnitTestCase {

	private const VIEWS = array( 'waiting', 'below_cost', 'under_min', 'reviewed', 'no_cost', 'other_currency' );

	/**
	 * Lab order IDs by name.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	public function set_up() {
		parent::set_up();
		\GuardLab::store();
		\WC_Install::create_roles();
		wp_roles()->for_site();
		wc_get_container()->get( \Automattic\WooCommerce\Internal\Features\FeaturesController::class )->change_feature_enable( 'cost_of_goods_sold', true );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
	}

	public function tear_down() {
		unset( $_GET['view'] );
		\GuardOrders::teardown();
		\GuardLab::teardown();
		parent::tear_down();
	}

	/**
	 * Create the lab orders, with distinct dates; with $check they go processing and are checked.
	 *
	 * @param bool $check Whether to check them.
	 */
	private function seed( bool $check = true ): void {
		// The v0.1 worked examples only; the v0.2 orders are for OrderCheckerTest.
		$this->ids = array_slice( \GuardOrders::orders(), 0, 6, true );
		$day       = 10;
		foreach ( $this->ids as $id ) {
			$order = wc_get_order( $id );
			if ( $check ) {
				$order->set_status( 'processing' );
			}
			$order->set_date_created( gmdate( 'Y-m-d H:i:s', strtotime( '2026-11-' . $day . ' 12:00:00' ) ) );
			$order->save();
			++$day;
			if ( $check ) {
				OrderChecker::check( $id );
			}
		}
	}

	/**
	 * The order IDs listed by a view, in order.
	 *
	 * @param string $view View key.
	 * @return int[]
	 */
	private function listed( string $view ): array {
		$_GET['view'] = $view;
		$table        = new OrdersTable();
		$table->prepare_items();
		return array_map( static fn( $o ) => $o->get_id(), $table->items );
	}

	private function render( string $view = '' ): string {
		if ( '' !== $view ) {
			$_GET['view'] = $view;
		}
		ob_start();
		OrdersTable::render_tab();
		return (string) ob_get_clean();
	}

	public function test_waiting_lists_flagged_newest_first_and_review_moves_it(): void {
		$this->seed();
		$a = $this->ids['A below cost'];
		$b = $this->ids['B under min'];
		$e = $this->ids['E free line'];
		$this->assertSame( array( $e, $b, $a ), $this->listed( 'waiting' ) );
		$this->assertSame( array(), $this->listed( 'reviewed' ) );

		$order = wc_get_order( $a );
		$order->update_meta_data( '_perfguard_reviewed', (string) time() );
		$order->save_meta_data();
		$this->assertSame( array( $e, $b ), $this->listed( 'waiting' ) );
		$this->assertSame( array( $a ), $this->listed( 'reviewed' ) );

		$order = wc_get_order( $a );
		$order->delete_meta_data( '_perfguard_reviewed' );
		$order->save_meta_data();
		$this->assertSame( array( $e, $b, $a ), $this->listed( 'waiting' ) );
	}

	public function test_each_status_view_lists_its_orders_and_unknown_view_is_waiting(): void {
		$this->seed();
		$this->assertSame( array( $this->ids['E free line'], $this->ids['A below cost'] ), $this->listed( 'below_cost' ) );
		$this->assertSame( array( $this->ids['B under min'] ), $this->listed( 'under_min' ) );
		$this->assertSame( array( $this->ids['F other currency'] ), $this->listed( 'other_currency' ) );
		foreach ( array( 'no_cost', 'other_currency' ) as $view ) {
			foreach ( $this->listed( $view ) as $id ) {
				$this->assertSame( $view, wc_get_order( $id )->get_meta( '_perfguard_status', true ) );
			}
		}
		$this->assertSame( $this->listed( 'waiting' ), $this->listed( 'nonsense' ) );
	}

	public function test_empty_states(): void {
		$this->seed( false );
		$this->assertSame( array(), $this->listed( 'waiting' ) );
		$this->assertStringContainsString( 'No order has been checked yet. Orders are checked when they become Processing, On hold or Completed', $this->render( 'waiting' ) );

		OrderChecker::check( $this->ids['C ok'] );
		$html = $this->render( 'waiting' );
		$this->assertStringContainsString( 'Nothing here.', $html );
		$this->assertStringNotContainsString( 'No order has been checked yet', $html );
	}

	public function test_render_budget_row_and_no_customer_data(): void {
		global $wpdb;
		$this->seed();
		$order = wc_get_order( $this->ids['A below cost'] );
		$order->set_billing_first_name( 'Zelda' );
		$order->set_billing_email( 'zelda@example.com' );
		$order->save();

		$wpdb->save_queries = true;
		$wpdb->queries      = array();
		$html               = $this->render( 'waiting' );
		$queries            = (array) $wpdb->queries;
		$wpdb->save_queries = false;

		$ours = array_filter( $queries, static fn( $q ) => false !== strpos( (string) $q[2], 'Performant\\DropshippingGuard' ) );
		$this->assertLessThanOrEqual( 25, count( $ours ) );
		foreach ( array( '55.00', '54.00', '1.00', '1.82%', 'Sold below cost', 'Waiting for review', '(3)' ) as $needle ) {
			$this->assertStringContainsString( $needle, $html, $needle );
		}
		$this->assertStringNotContainsString( 'Zelda', $html );
		$this->assertStringNotContainsString( 'zelda@example.com', $html );
		$this->assertSame( 1, substr_count( $html, 'class="count"' ), 'Only the current view shows a count.' );
	}

	public function test_same_results_with_every_storage(): void {
		if ( ! class_exists( CustomOrdersTableController::class ) ) {
			$this->markTestSkipped( 'HPOS is not available.' );
		}
		$by_storage          = array();
		$by_storage['posts'] = $this->run_storage( false, false );
		$by_storage['hpos']  = $this->run_storage( true, false );
		$by_storage['sync']  = $this->run_storage( true, true );
		$this->assertSame( $by_storage['posts'], $by_storage['hpos'] );
		$this->assertSame( $by_storage['posts'], $by_storage['sync'] );
		$this->assertNotEmpty( $by_storage['posts']['waiting'] );
	}

	/**
	 * Every view's result, as positions in the creation order, so storages with different IDs compare.
	 *
	 * @param bool $hpos Whether HPOS is the storage.
	 * @param bool $sync Whether compatibility sync is on.
	 * @return array<string,int[]>
	 */
	private function run_storage( bool $hpos, bool $sync ): array {
		\GuardOrders::teardown();
		if ( $hpos ) {
			update_option( 'woocommerce_custom_orders_table_data_sync_enabled', $sync ? 'yes' : 'no' );
			wc_get_container()->get( DataSynchronizer::class )->create_database_tables();
			update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );
		}
		try {
			$this->seed();
			$order = wc_get_order( $this->ids['A below cost'] );
			$order->update_meta_data( '_perfguard_reviewed', (string) time() );
			$order->save_meta_data();
			$position = array_flip( array_values( $this->ids ) );
			$out      = array();
			foreach ( self::VIEWS as $view ) {
				$out[ $view ] = array_map( static fn( $id ) => $position[ $id ], $this->listed( $view ) );
			}
			return $out;
		} finally {
			\GuardOrders::teardown();
			update_option( 'woocommerce_custom_orders_table_enabled', 'no' );
			update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		}
	}
}

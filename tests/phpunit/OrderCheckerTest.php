<?php
/**
 * OrderChecker: SPEC §8 F3 Stored and §15 question 2.
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests;

use Automattic\WooCommerce\Internal\Features\FeaturesController;
use Performant\DropshippingGuard\OrderChecker;
use Performant\DropshippingGuard\Settings;
use WP_UnitTestCase;

/**
 * Covers src/OrderChecker.php.
 */
class OrderCheckerTest extends WP_UnitTestCase {

	/**
	 * Lab order IDs by name.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	public function set_up() {
		parent::set_up();
		\GuardLab::store();
		$this->ids = \GuardOrders::orders();
	}

	public function tear_down() {
		\GuardOrders::teardown();
		\GuardLab::teardown();
		remove_all_filters( 'perfguard_order_line_cost' );
		remove_all_actions( 'perfguard_order_flagged' );
		parent::tear_down();
	}

	private function meta( int $id, string $key ) {
		return wc_get_order( $id )->get_meta( $key, true, 'edit' );
	}

	/**
	 * Set the cost of the first line of an order.
	 *
	 * @param int   $id   Order ID.
	 * @param float $cost New cost.
	 */
	private function set_cost( int $id, float $cost ): void {
		$order = wc_get_order( $id );
		$items = array_values( $order->get_items() );
		$items[0]->set_cogs_value( $cost );
		$items[0]->save();
	}

	public function test_worked_examples(): void {
		$expected = array(
			'A below cost'   => array( 'below_cost', '55.00', '54.00', '1.00', '1.82' ),
			'B under min'    => array( 'under_min', '50.00', '45.00', '5.00', '10.00' ),
			'C ok'           => array( 'ok', '50.00', '30.00', '20.00', '40.00' ),
			'D line no cost' => array( 'ok', '50.00', '30.00', '20.00', '40.00' ),
			'E free line'    => array( 'below_cost', '0.00', '18.00', '-18.00', '' ),
		);
		foreach ( $expected as $name => $e ) {
			$result = OrderChecker::check( $this->ids[ $name ] );
			$id     = $this->ids[ $name ];
			$this->assertSame( $e[0], $result['status'], $name );
			$this->assertSame( $e[0], $this->meta( $id, '_perfguard_status' ), $name );
			$this->assertSame( $e[1], $this->meta( $id, '_perfguard_revenue' ), $name );
			$this->assertSame( $e[2], $this->meta( $id, '_perfguard_cost' ), $name );
			$this->assertSame( $e[3], $this->meta( $id, '_perfguard_margin' ), $name );
			$this->assertSame( $e[4], $this->meta( $id, '_perfguard_margin_pct' ), $name );
			$this->assertMatchesRegularExpression( '/^\d+$/', $this->meta( $id, '_perfguard_checked' ) );
		}
	}

	public function test_other_currency_stores_status_and_time_only(): void {
		$id = $this->ids['F other currency'];
		OrderChecker::check( $id );
		$order = wc_get_order( $id );
		$this->assertSame( 'other_currency', $order->get_meta( '_perfguard_status' ) );
		$this->assertTrue( $order->meta_exists( '_perfguard_checked' ) );
		foreach ( array( 'revenue', 'cost', 'margin', 'margin_pct' ) as $k ) {
			$this->assertFalse( $order->meta_exists( '_perfguard_' . $k ) );
		}
	}

	public function test_flagging_fires_once_and_reviewed_follows_flag(): void {
		$id    = $this->ids['C ok'];
		$fired = array();
		add_action(
			'perfguard_order_flagged',
			static function ( $order_id, $status ) use ( &$fired ) {
				$fired[] = array( $order_id, $status );
			},
			10,
			2
		);
		OrderChecker::check( $id );
		$this->assertSame( array(), $fired );

		$this->set_cost( $id, 60.0 );
		$result = OrderChecker::check( $id );
		$this->assertTrue( $result['flagged_now'] );
		$this->assertSame( array( array( $id, 'below_cost' ) ), $fired );
		$log = array_filter( (array) get_option( 'perfguard_events', array() ), static fn( $e ) => 'order_flagged' === $e['type'] );
		$this->assertCount( 1, $log );

		$this->assertFalse( OrderChecker::check( $id )['flagged_now'] );
		$this->set_cost( $id, 45.0 ); // under_min.
		OrderChecker::check( $id );
		$this->assertCount( 1, $fired );

		$order = wc_get_order( $id );
		$order->update_meta_data( '_perfguard_reviewed', '1' );
		$order->save_meta_data();
		$this->set_cost( $id, 49.0 ); // under_min still: kept.
		OrderChecker::check( $id );
		$this->assertSame( '1', $this->meta( $id, '_perfguard_reviewed' ) );
		$this->set_cost( $id, 30.0 );
		OrderChecker::check( $id );
		$this->assertSame( 'ok', $this->meta( $id, '_perfguard_status' ) );
		$this->assertFalse( wc_get_order( $id )->meta_exists( '_perfguard_reviewed' ) );
	}

	public function test_no_cost_removes_old_results(): void {
		$id = $this->ids['C ok'];
		OrderChecker::check( $id );
		$this->set_cost( $id, 0.0 );
		OrderChecker::check( $id );
		$order = wc_get_order( $id );
		$this->assertSame( 'no_cost', $order->get_meta( '_perfguard_status' ) );
		foreach ( array( 'revenue', 'cost', 'margin', 'margin_pct' ) as $k ) {
			$this->assertFalse( $order->meta_exists( '_perfguard_' . $k ) );
		}
	}

	/**
	 * SPEC §12 edge case: an order with only a fee line, moved to Processing with the v0.2 switches at their defaults.
	 */
	public function test_fee_only_order_is_no_cost_when_processing(): void {
		// The status listeners run only once the plugin is installed (perfguard_version), as in a live site.
		update_option( 'perfguard_version', '1' );
		$order = wc_create_order( array( 'status' => 'pending' ) );
		$fee   = new \WC_Order_Item_Fee();
		$fee->set_name( 'Handling fee' );
		$fee->set_total( '10.00' );
		$order->add_item( $fee );
		$order->set_total( '10.00' );
		$order->update_meta_data( \GuardOrders::FLAG, '1' );
		$order->save();
		$order->update_status( 'processing' );
		$id = $order->get_id();

		$this->assertSame( 'no_cost', $this->meta( $id, '_perfguard_status' ) );
		foreach ( array( 'revenue', 'cost', 'margin', 'margin_pct' ) as $k ) {
			$this->assertFalse( wc_get_order( $id )->meta_exists( '_perfguard_' . $k ), $k );
		}
		$allowed = array( 'status', 'checked', 'reviewed', '_perfguard_lab_order' );
		foreach ( wc_get_order( $id )->get_meta_data() as $m ) {
			if ( 0 === strpos( $m->key, '_perfguard_' ) ) {
				$this->assertContains( '_perfguard_lab_order' === $m->key ? $m->key : substr( $m->key, 11 ), $allowed );
			}
		}
	}

	public function test_refund_and_feature_off_are_not_checked(): void {
		$id     = $this->ids['C ok'];
		$refund = wc_create_refund(
			array(
				'order_id' => $id,
				'amount'   => '1.00',
			)
		);
		$this->assertNull( OrderChecker::check( $refund ) );
		$this->assertFalse( $refund->meta_exists( '_perfguard_status' ) );

		wc_get_container()->get( FeaturesController::class )->change_feature_enable( 'cost_of_goods_sold', false );
		$this->assertNull( OrderChecker::check( $id ) );
		$this->assertFalse( wc_get_order( $id )->meta_exists( '_perfguard_status' ) );
	}

	public function test_line_cost_filter_applies_and_a_throw_propagates(): void {
		$id = $this->ids['C ok'];
		add_filter( 'perfguard_order_line_cost', static fn( $c ) => $c * 2 );
		OrderChecker::check( $id );
		$this->assertSame( '60.00', $this->meta( $id, '_perfguard_cost' ) );

		remove_all_filters( 'perfguard_order_line_cost' );
		$other = $this->ids['B under min'];
		add_filter(
			'perfguard_order_line_cost',
			static function () {
				throw new \RuntimeException( 'boom' );
			}
		);
		try {
			OrderChecker::check( $other );
			$this->fail( 'Expected a throw.' );
		} catch ( \RuntimeException $e ) {
			$this->assertFalse( wc_get_order( $other )->meta_exists( '_perfguard_status' ) );
		}
	}

	public function test_checking_changes_nothing_else_and_stores_only_our_keys(): void {
		$before = \GuardLab::snapshot();
		foreach ( $this->ids as $id ) {
			OrderChecker::check( $id );
		}
		$this->assertEquals( $before, \GuardLab::snapshot() );
		$allowed = array( 'status', 'checked', 'revenue', 'cost', 'margin', 'margin_pct', 'reviewed' );
		foreach ( $this->ids as $id ) {
			foreach ( wc_get_order( $id )->get_meta_data() as $m ) {
				if ( 0 === strpos( $m->key, '_perfguard_' ) && '_perfguard_lab_order' !== $m->key ) {
					$this->assertContains( substr( $m->key, 11 ), $allowed );
					$this->assertMatchesRegularExpression( '/^-?[0-9.]*$|^[a-z_]+$/', (string) $m->value );
				}
			}
		}
	}

	public function test_posts_copy_carries_status_with_hpos_and_sync_on(): void {
		if ( ! class_exists( \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class ) ) {
			$this->markTestSkipped( 'HPOS is not available.' );
		}
		\GuardOrders::teardown();
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'yes' );
		wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class )->create_database_tables();
		update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );
		try {
			$id = \GuardOrders::orders()['C ok'];
			$this->assertSame( '', get_post_meta( $id, '_perfguard_status', true ) );
			OrderChecker::check( $id );
			$this->assertSame( 'ok', get_post_meta( $id, '_perfguard_status', true ) );
		} finally {
			\GuardOrders::teardown();
			update_option( 'woocommerce_custom_orders_table_enabled', 'no' );
			update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		}
	}

	private function rule( string $scope, string $id, string $fixed, string $percent, string $of = 'total' ): void {
		$rules   = Settings::extra_rules();
		$rules[] = compact( 'scope', 'id', 'fixed', 'percent', 'of' );
		$this->v2( 'extra_rules', $rules );
	}

	private function v2( string $key, $value ): void {
		$o         = (array) get_option( 'perfguard_settings', array() );
		$o[ $key ] = $value;
		update_option( 'perfguard_settings', $o );
	}

	public function test_gateway_rule_adds_to_cost(): void {
		$this->rule( 'gateway', 'bacs', '0.30', '2.9' );
		OrderChecker::check( $this->ids['G bacs'] );
		$id = $this->ids['G bacs'];
		$this->assertSame( '31.75', $this->meta( $id, '_perfguard_cost' ) );
		$this->assertSame( '18.25', $this->meta( $id, '_perfguard_margin' ) );
		$this->assertSame( '36.50', $this->meta( $id, '_perfguard_margin_pct' ) );
		OrderChecker::check( $this->ids['H cheque'] );
		$this->assertSame( '30.00', $this->meta( $this->ids['H cheque'], '_perfguard_cost' ) );
	}

	public function test_shipping_rule_hits_only_its_method(): void {
		$this->rule( 'shipping', 'flat_rate', '2.00', '0' );
		OrderChecker::check( $this->ids['I flat_rate'] );
		OrderChecker::check( $this->ids['J local_pickup'] );
		$this->assertSame( '32.00', $this->meta( $this->ids['I flat_rate'], '_perfguard_cost' ) );
		$this->assertSame( '30.00', $this->meta( $this->ids['J local_pickup'], '_perfguard_cost' ) );
	}

	public function test_every_order_rule_can_take_an_order_below_cost_or_to_no_cost(): void {
		$this->rule( 'all', '', '4.00', '0' );
		$id = $this->ids['C ok'];
		$this->set_cost( $id, 17.0 );
		$order = wc_get_order( $id );
		$item  = array_values( $order->get_items() )[0];
		$item->set_total( '20.00' );
		$item->save();
		$order->set_total( '20.00' );
		$order->save();
		OrderChecker::check( $id );
		$this->assertSame( 'below_cost', $this->meta( $id, '_perfguard_status' ) );
		$this->set_cost( $id, 0.0 );
		OrderChecker::check( $id );
		$this->assertSame( 'no_cost', $this->meta( $id, '_perfguard_status' ) );
		$this->assertFalse( wc_get_order( $id )->meta_exists( '_perfguard_cost' ) );
	}

	public function test_saving_rules_later_changes_nothing_stored(): void {
		$id = $this->ids['G bacs'];
		OrderChecker::check( $id );
		$this->rule( 'all', '', '4.00', '0' );
		$this->assertSame( '30.00', $this->meta( $id, '_perfguard_cost' ) );
		OrderChecker::check( $id );
		$this->assertSame( '34.00', $this->meta( $id, '_perfguard_cost' ) );
	}

	public function test_shipping_and_fee_switches(): void {
		$id = $this->ids['K shipping and fee'];
		$this->v2( 'ship_in', true );
		$this->v2( 'fees_in', false );
		OrderChecker::check( $id );
		$this->assertSame( '58.00', $this->meta( $id, '_perfguard_revenue' ) );
		$this->v2( 'fees_in', true );
		OrderChecker::check( $id );
		$this->assertSame( '53.00', $this->meta( $id, '_perfguard_revenue' ) );
		$this->v2( 'ship_in', false );
		$this->v2( 'fees_in', false );
		OrderChecker::check( $id );
		$this->assertSame( '50.00', $this->meta( $id, '_perfguard_revenue' ) );
	}

	public function test_rates(): void {
		$id = $this->ids['L EUR extras'];
		$this->v2( 'ship_in', true );
		OrderChecker::check( $id );
		$this->assertSame( 'other_currency', $this->meta( $id, '_perfguard_status' ) );
		$this->v2(
			'rates',
			array(
				'EUR' => array(
					'rate'  => '1.45',
					'saved' => 1,
				),
			)
		);
		OrderChecker::check( $id );
		$this->assertSame( '58.00', $this->meta( $id, '_perfguard_revenue' ) );
		$this->assertNotSame( 'other_currency', $this->meta( $id, '_perfguard_status' ) );
		$this->v2( 'rates', array() );
		add_filter( 'perfguard_currency_rate', static fn( $r, $c ) => 'EUR' === $c ? 1.45 : $r, 10, 2 );
		OrderChecker::check( $id );
		$this->assertSame( '58.00', $this->meta( $id, '_perfguard_revenue' ) );
		remove_all_filters( 'perfguard_currency_rate' );
		OrderChecker::check( $this->ids['M GBP'] );
		$this->assertSame( 'other_currency', $this->meta( $this->ids['M GBP'], '_perfguard_status' ) );
	}

	public function test_extra_cost_filter_and_leftovers(): void {
		$requests = 0;
		add_filter(
			'pre_http_request',
			static function ( $r ) use ( &$requests ) {
				++$requests;
				return $r;
			}
		);
		add_filter( 'perfguard_extra_cost', static fn( $x ) => $x + 1.0 );
		$id = $this->ids['G bacs'];
		OrderChecker::check( $id );
		remove_all_filters( 'perfguard_extra_cost' );
		$this->assertSame( '31.00', $this->meta( $id, '_perfguard_cost' ) );
		$keys = array();
		foreach ( wc_get_order( $id )->get_meta_data() as $m ) {
			if ( 0 === strpos( $m->key, '_perfguard_' ) && '_perfguard_lab_order' !== $m->key ) {
				$keys[] = $m->key;
			}
		}
		sort( $keys );
		$this->assertSame( array( '_perfguard_checked', '_perfguard_cost', '_perfguard_margin', '_perfguard_margin_pct', '_perfguard_revenue', '_perfguard_status' ), $keys );
		$this->assertSame( 0, $requests );
	}

	private function typed( int $id, string $amount ): void {
		$order = wc_get_order( $id );
		$order->update_meta_data( '_perfguard_extra_order', $amount );
		$order->save_meta_data();
	}

	public function test_typed_extra_cost_adds_to_x(): void {
		$id = $this->ids['C ok'];
		$this->typed( $id, '4.00' );
		OrderChecker::check( $id );
		$this->assertSame( '34.00', $this->meta( $id, '_perfguard_cost' ) );
		$this->assertSame( '16.00', $this->meta( $id, '_perfguard_margin' ) );
	}

	public function test_typed_extra_cost_adds_up_with_rules_before_the_filter(): void {
		$this->rule( 'all', '', '1.00', '0' );
		$id = $this->ids['C ok'];
		$this->typed( $id, '4.00' );
		OrderChecker::check( $id );
		$this->assertSame( '35.00', $this->meta( $id, '_perfguard_cost' ) );
	}

	public function test_filter_receives_the_typed_amount_in_the_sum(): void {
		$seen = null;
		add_filter(
			'perfguard_extra_cost',
			static function ( $x ) use ( &$seen ) {
				$seen = $x;
				return $x;
			}
		);
		$id = $this->ids['C ok'];
		$this->typed( $id, '4.00' );
		OrderChecker::check( $id );
		remove_all_filters( 'perfguard_extra_cost' );
		$this->assertSame( 4.0, $seen );
	}

	public function test_typed_extra_cost_on_a_no_cost_order_stores_no_cost(): void {
		$id = $this->ids['C ok'];
		$this->set_cost( $id, 0.0 );
		$this->typed( $id, '4.00' );
		OrderChecker::check( $id );
		$this->assertSame( 'no_cost', $this->meta( $id, '_perfguard_status' ) );
		$this->assertFalse( wc_get_order( $id )->meta_exists( '_perfguard_cost' ) );
	}

	public function test_typed_extra_cost_is_not_converted_at_a_rate(): void {
		$id = $this->ids['L EUR extras'];
		$this->v2(
			'rates',
			array(
				'EUR' => array(
					'rate'  => '1.45',
					'saved' => 1,
				),
			)
		);
		$before = OrderChecker::check( $id );
		$this->assertNotNull( $before['cost'] );
		$this->typed( $id, '4.00' );
		$after = OrderChecker::check( $id );
		$this->assertEqualsWithDelta( $before['cost'] + 4.0, $after['cost'], 0.001 );
	}

	public function test_check_again_keeps_the_typed_amount(): void {
		$id = $this->ids['C ok'];
		$this->typed( $id, '4.00' );
		OrderChecker::check( $id );
		OrderChecker::check( $id );
		$this->assertSame( '4.00', $this->meta( $id, '_perfguard_extra_order' ) );
		$this->assertSame( '34.00', $this->meta( $id, '_perfguard_cost' ) );
	}
}

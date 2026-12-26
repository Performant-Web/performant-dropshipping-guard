<?php
/**
 * Listeners, the order half: SPEC §8 F3 When it runs.
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests;

use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;
use Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer;
use Automattic\WooCommerce\Internal\Features\FeaturesController;
use Performant\DropshippingGuard\Core\Events;
use Performant\DropshippingGuard\Listeners;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Covers the order hooks in src/Listeners.php.
 */
class OrderListenersTest extends WP_UnitTestCase {

	/**
	 * Lab order IDs by name.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	/**
	 * A Unix time string, 2020-01-01 00:00:00 UTC, as OrderChecker stores it.
	 */
	private const FIXED_CHECKED = '1577836800';

	public function set_up() {
		parent::set_up();
		update_option( 'perfguard_version', '1' );
		\GuardLab::store();
		$this->ids = \GuardOrders::orders();
		Events::clear();
	}

	public function tear_down() {
		$this->cogs( true );
		remove_all_filters( 'perfguard_check_statuses' );
		remove_all_filters( 'perfguard_order_line_cost' );
		remove_all_actions( 'perfguard_order_flagged' );
		$this->hooks();
		\GuardOrders::teardown();
		\GuardLab::teardown();
		parent::tear_down();
	}

	private function cogs( bool $on ): void {
		wc_get_container()->get( FeaturesController::class )->change_feature_enable( 'cost_of_goods_sold', $on );
	}

	/**
	 * Register the order hooks again for the filter's current value, after removing ours.
	 */
	private function hooks(): void {
		foreach ( array( 'processing', 'on-hold', 'completed', 'cancelled' ) as $status ) {
			remove_action( 'woocommerce_order_status_' . $status, array( Listeners::class, 'order_status' ), 10 );
		}
		Listeners::register();
	}

	private function meta( int $id, string $key ) {
		return wc_get_order( $id )->get_meta( $key, true, 'edit' );
	}

	private function perfguard_meta( int $id ): array {
		$out = array();
		foreach ( wc_get_order( $id )->get_meta_data() as $m ) {
			if ( 0 === strpos( $m->key, '_perfguard_' ) && '_perfguard_lab_order' !== $m->key ) {
				$out[ $m->key ] = $m->value;
			}
		}
		ksort( $out );
		return $out;
	}

	private function move( int $id, string $status ): void {
		wc_get_order( $id )->update_status( $status );
	}

	public function test_processing_checks_the_worked_examples(): void {
		$expected = array(
			'A below cost'   => array( 'below_cost', '55.00', '54.00', '1.00', '1.82' ),
			'B under min'    => array( 'under_min', '50.00', '45.00', '5.00', '10.00' ),
			'C ok'           => array( 'ok', '50.00', '30.00', '20.00', '40.00' ),
			'D line no cost' => array( 'ok', '50.00', '30.00', '20.00', '40.00' ),
			'E free line'    => array( 'below_cost', '0.00', '18.00', '-18.00', '' ),
		);
		foreach ( $expected as $name => $e ) {
			$id = $this->ids[ $name ];
			$this->move( $id, 'processing' );
			$this->assertSame( $e[0], $this->meta( $id, '_perfguard_status' ), $name );
			$this->assertSame( $e[1], $this->meta( $id, '_perfguard_revenue' ), $name );
			$this->assertSame( $e[2], $this->meta( $id, '_perfguard_cost' ), $name );
			$this->assertSame( $e[3], $this->meta( $id, '_perfguard_margin' ), $name );
			$this->assertSame( $e[4], $this->meta( $id, '_perfguard_margin_pct' ), $name );
		}
	}

	public function test_on_hold_and_straight_to_completed_are_checked(): void {
		$this->move( $this->ids['C ok'], 'on-hold' );
		$this->assertSame( 'ok', $this->meta( $this->ids['C ok'], '_perfguard_status' ) );
		$this->move( $this->ids['B under min'], 'completed' );
		$this->assertSame( 'under_min', $this->meta( $this->ids['B under min'], '_perfguard_status' ) );
	}

	public function test_later_status_changes_do_not_check_again(): void {
		$flagged = 0;
		add_action(
			'perfguard_order_flagged',
			static function () use ( &$flagged ) {
				++$flagged;
			}
		);
		$id = $this->ids['A below cost'];
		$this->move( $id, 'processing' );
		// A fixed old time, so no real clock is needed: a second check would stamp time() and change this value.
		$order = wc_get_order( $id );
		$order->update_meta_data( '_perfguard_checked', self::FIXED_CHECKED );
		$order->save_meta_data();
		$before = $this->perfguard_meta( $id );
		$this->assertNotEmpty( $before );
		$this->assertSame( self::FIXED_CHECKED, $before['_perfguard_checked'] );
		$this->move( $id, 'completed' );
		$this->move( $id, 'processing' );
		$this->assertSame( $before, $this->perfguard_meta( $id ) );
		$this->assertSame( 1, $flagged );
	}

	public function test_rest_order_created_in_processing_is_checked(): void {
		$user = self::factory()->user->create( array( 'role' => 'shop_manager' ) );
		// The test install may not have WooCommerce's order capabilities on the role.
		foreach ( array( 'publish_shop_orders', 'edit_shop_orders', 'edit_others_shop_orders', 'read_shop_order', 'read_private_shop_orders' ) as $cap ) {
			get_userdata( $user )->add_cap( $cap );
		}
		wp_set_current_user( $user );
		$product = wc_get_product( (int) wc_get_product_id_by_sku( \GuardLab::SKU_PREFIX . 'BELOW-COST-TEE' ) );
		$this->assertNotFalse( $product );
		$request = new WP_REST_Request( 'POST', '/wc/v3/orders' );
		$request->set_body_params(
			array(
				'status'     => 'processing',
				'set_paid'   => false,
				'line_items' => array(
					array(
						'product_id' => $product->get_id(),
						'quantity'   => 1,
					),
				),
			)
		);
		$response = rest_do_request( $request );
		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$id = (int) $response->get_data()['id'];
		$this->assertNotSame( '', (string) $this->meta( $id, '_perfguard_status' ) );
		wc_get_order( $id )->delete( true );
	}

	public function test_filter_chooses_the_statuses(): void {
		add_filter( 'perfguard_check_statuses', static fn() => array( 'completed', 7 ) );
		$this->assertSame( array( 'completed' ), Listeners::check_statuses() );
		$this->hooks();
		$this->move( $this->ids['C ok'], 'processing' );
		$this->assertSame( '', (string) $this->meta( $this->ids['C ok'], '_perfguard_status' ) );
		$this->move( $this->ids['C ok'], 'completed' );
		$this->assertSame( 'ok', $this->meta( $this->ids['C ok'], '_perfguard_status' ) );
	}

	public function test_nothing_when_cogs_is_off_or_not_installed(): void {
		$this->cogs( false );
		$this->move( $this->ids['C ok'], 'processing' );
		$this->assertSame( array(), $this->perfguard_meta( $this->ids['C ok'] ) );
		$this->cogs( true );
		delete_option( 'perfguard_version' );
		$this->move( $this->ids['B under min'], 'processing' );
		$this->assertSame( array(), $this->perfguard_meta( $this->ids['B under min'] ) );
	}

	public function test_a_throwing_check_leaves_the_order_processing_and_unchecked(): void {
		add_filter(
			'perfguard_order_line_cost',
			static function () {
				throw new \RuntimeException( 'customer@example.com' );
			}
		);
		$id = $this->ids['C ok'];
		$this->move( $id, 'processing' );
		$this->assertSame( 'processing', wc_get_order( $id )->get_status() );
		$this->assertSame( '', (string) $this->meta( $id, '_perfguard_status' ) );
		$entries = array_values( array_filter( Events::recent( 50 ), static fn( $e ) => 'order_check_error' === $e['code'] ) );
		$this->assertCount( 1, $entries );
		$this->assertSame( 'failure', $entries[0]['type'] );
		$this->assertSame( $id, (int) $entries[0]['context']['order'] );
		$this->assertStringNotContainsString( 'customer@example.com', wp_json_encode( Events::recent( 50 ) ) );
	}

	public function test_a_refund_is_never_checked(): void {
		$id = $this->ids['C ok'];
		$this->move( $id, 'processing' );
		$refund = wc_create_refund(
			array(
				'order_id' => $id,
				'amount'   => '5.00',
			)
		);
		$this->assertNotWPError( $refund );
		$this->assertSame( array(), $this->perfguard_meta( $refund->get_id() ) );
		Listeners::order_status( $refund->get_id(), $refund );
		$this->assertSame( array(), $this->perfguard_meta( $refund->get_id() ) );
	}

	public function test_budget_with_posts_storage(): void {
		$this->assert_budget( 'posts' );
	}

	public function test_budget_with_hpos(): void {
		// WooCommerce 11 always ships this class; its absence is a failure, not a skip (SPEC §10).
		$this->assertTrue( class_exists( CustomOrdersTableController::class ), 'HPOS controller missing' );
		\GuardOrders::teardown();
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'yes' );
		wc_get_container()->get( DataSynchronizer::class )->create_database_tables();
		update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );
		try {
			$this->ids = \GuardOrders::orders();
			$this->assert_budget( 'HPOS' );
		} finally {
			\GuardOrders::teardown();
			update_option( 'woocommerce_custom_orders_table_enabled', 'no' );
			update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		}
	}

	/**
	 * The failure message carries the measured count, so any failure prints it (SPEC §10: 14 or fewer).
	 *
	 * @param string $storage Which order storage the budget ran under, for the message.
	 */
	private function assert_budget( string $storage ): void {
		global $wpdb;
		$rules = array();
		$rates = array();
		foreach ( array_slice( array_keys( get_woocommerce_currencies() ), 0, 20 ) as $i => $code ) {
			$rules[]        = array(
				'scope'   => 'gateway',
				'id'      => 'g' . $i,
				'fixed'   => '1.00',
				'percent' => '1',
				'of'      => 'total',
			);
			$rates[ $code ] = array(
				'rate'  => '1.25',
				'saved' => 1,
			);
		}
		update_option(
			\Performant\DropshippingGuard\Settings::OPTION,
			array(
				'extra_rules' => $rules,
				'rates'       => $rates,
			)
		);
		$order = wc_get_order( $this->ids['A below cost'] );
		$http  = 0;
		add_filter(
			'pre_http_request',
			static function ( $r ) use ( &$http ) {
				++$http;
				return $r;
			}
		);
		$wpdb->save_queries = true;
		$wpdb->queries      = array();
		$order->update_status( 'processing' );
		$queries            = (array) $wpdb->queries;
		$wpdb->save_queries = false;

		$ours = array();
		foreach ( $queries as $q ) {
			if ( false !== strpos( (string) $q[2], 'Performant\\DropshippingGuard' ) ) {
				$ours[] = $q;
			}
		}
		$this->assertSame( 'below_cost', $this->meta( $this->ids['A below cost'], '_perfguard_status' ) );
		$this->assertLessThanOrEqual(
			14,
			count( $ours ),
			sprintf( '%s: %d queries of ours, SPEC §10 allows 14', $storage, count( $ours ) )
		);
		$this->assertSame( 0, $http );
	}
}

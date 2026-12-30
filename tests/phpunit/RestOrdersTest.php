<?php
/**
 * Rest: the order check and review routes (SPEC §9, F4).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests;

use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Covers the order routes of src/Rest.php.
 */
class RestOrdersTest extends WP_UnitTestCase {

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
		$this->cogs( true );
		\WC_Install::create_roles();
		wp_roles()->for_site();
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
	}

	public function tear_down() {
		$this->cogs( true );
		\GuardOrders::teardown();
		\GuardLab::teardown();
		parent::tear_down();
	}

	private function cogs( bool $on ): void {
		wc_get_container()->get( \Automattic\WooCommerce\Internal\Features\FeaturesController::class )->change_feature_enable( 'cost_of_goods_sold', $on );
	}

	private function call( string $path, array $params = array() ) {
		$request = new WP_REST_Request( 'POST', '/performant-guard/v1' . $path );
		foreach ( $params as $k => $v ) {
			$request->set_param( $k, $v );
		}
		return rest_do_request( $request );
	}

	/**
	 * Put a lab order in a status without our meta from the status hooks.
	 *
	 * @param string $name   Lab order name.
	 * @param string $status Status slug.
	 */
	private function to_status( string $name, string $status ): int {
		$id    = $this->ids[ $name ];
		$order = wc_get_order( $id );
		$order->set_status( $status );
		$order->save();
		$order = wc_get_order( $id );
		foreach ( array( 'status', 'checked', 'revenue', 'cost', 'margin', 'margin_pct', 'reviewed' ) as $k ) {
			$order->delete_meta_data( '_perfguard_' . $k );
		}
		$order->save_meta_data();
		return $id;
	}

	private function meta( int $id, string $key ) {
		return wc_get_order( $id )->get_meta( $key, true, 'edit' );
	}

	private function routes(): array {
		$id = $this->ids['A below cost'];
		return array( "/orders/$id/check", "/orders/$id/review" );
	}

	public function test_permissions(): void {
		$params = array( 'reviewed' => true );
		wp_set_current_user( 0 );
		foreach ( $this->routes() as $r ) {
			$this->assertSame( 401, $this->call( $r, $params )->get_status(), $r );
		}
		foreach ( array( 'subscriber', 'edit_shop_orders' ) as $kind ) {
			if ( 'subscriber' === $kind ) {
				$user = self::factory()->user->create( array( 'role' => 'subscriber' ) );
			} else {
				$user = self::factory()->user->create( array( 'role' => 'subscriber' ) );
				get_user_by( 'id', $user )->add_cap( 'edit_shop_orders' );
			}
			wp_set_current_user( $user );
			foreach ( $this->routes() as $r ) {
				$this->assertSame( 403, $this->call( $r, $params )->get_status(), "$kind $r" );
			}
		}
	}

	public function test_check_not_found_cogs_off_and_not_checkable(): void {
		$this->assertSame( 404, $this->call( '/orders/999999999/check' )->get_status() );
		$refund = wc_create_refund(
			array(
				'order_id' => $this->ids['C ok'],
				'amount'   => 1,
			)
		);
		$res    = $this->call( '/orders/' . $refund->get_id() . '/check' );
		$this->assertSame( 404, $res->get_status() );
		$this->assertSame( 'perfguard_not_found', $res->get_data()['code'] );
		$this->assertSame( 404, $this->call( '/orders/' . $refund->get_id() . '/review', array( 'reviewed' => false ) )->get_status() );

		$id = $this->to_status( 'A below cost', 'processing' );
		$this->cogs( false );
		$res = $this->call( "/orders/$id/check" );
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'perfguard_cogs_off', $res->get_data()['code'] );
		$this->assertSame( '', $this->meta( $id, '_perfguard_status' ) );
		$this->cogs( true );

		$id  = $this->to_status( 'B under min', 'pending' );
		$res = $this->call( "/orders/$id/check" );
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'perfguard_not_checkable', $res->get_data()['code'] );
		$this->assertSame( '', $this->meta( $id, '_perfguard_status' ) );
	}

	public function test_check_row_a(): void {
		$id   = $this->to_status( 'A below cost', 'processing' );
		$res  = $this->call( "/orders/$id/check" );
		$data = $res->get_data();
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'below_cost', $data['status'] );
		$this->assertSame( '55.00', $data['revenue'] );
		$this->assertSame( '54.00', $data['cost'] );
		$this->assertSame( '1.82', $data['margin_pct'] );
		$this->assertIsInt( $data['checked'] );
		$this->assertNull( $data['reviewed'] );
	}

	public function test_extra_only_fix_in_the_answer(): void {
		$o                = (array) get_option( 'perfguard_settings', array() );
		$o['extra_rules'] = array(
			array(
				'scope'   => 'all',
				'id'      => '',
				'fixed'   => '6.00',
				'percent' => '0',
				'of'      => 'total',
			),
		);
		update_option( 'perfguard_settings', $o );
		$id   = $this->to_status( 'B under min', 'processing' );
		$data = $this->call( "/orders/$id/check" )->get_data();
		$this->assertSame( 'below_cost', $data['status'] );
		$this->assertSame( 'Extra costs take this order below cost.', $data['fix'] );
		$id = $this->to_status( 'A below cost', 'processing' );
		$this->assertStringContainsString( "supplier's price", $this->call( "/orders/$id/check" )->get_data()['fix'] );
	}

	public function test_review_flow(): void {
		$ok = $this->to_status( 'C ok', 'processing' );
		$this->call( "/orders/$ok/check" );
		$res = $this->call( "/orders/$ok/review", array( 'reviewed' => true ) );
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'perfguard_not_flagged', $res->get_data()['code'] );

		$id = $this->to_status( 'A below cost', 'processing' );
		$this->call( "/orders/$id/check" );
		$res = $this->call( "/orders/$id/review", array( 'reviewed' => true ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertTrue( $res->get_data()['changed'] );
		$this->assertMatchesRegularExpression( '/^\d+$/', $this->meta( $id, '_perfguard_reviewed' ) );

		$order = wc_get_order( $id );
		$order->update_meta_data( '_perfguard_reviewed', '1000' );
		$order->save_meta_data();
		$res = $this->call( "/orders/$id/review", array( 'reviewed' => true ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertFalse( $res->get_data()['changed'] );
		$this->assertSame( 1000, $res->get_data()['reviewed'] );
		$this->assertSame( '1000', $this->meta( $id, '_perfguard_reviewed' ) );

		$res = $this->call( "/orders/$id/review", array( 'reviewed' => false ) );
		$this->assertTrue( $res->get_data()['changed'] );
		$this->assertSame( '', $this->meta( $id, '_perfguard_reviewed' ) );

		// $wpdb->queries stayed empty even with save_queries on, so the log is taken from the 'query' filter, which runs for every query.
		wp_cache_flush();
		$log     = array();
		$capture = static function ( $sql ) use ( &$log ) {
			$log[] = array( $sql, implode( ' ', array_column( ( new \Exception() )->getTrace(), 'class' ) ) );
			return $sql;
		};
		add_filter( 'query', $capture );
		$res = $this->call( "/orders/$id/review", array( 'reviewed' => false ) );
		remove_filter( 'query', $capture );
		$this->assertSame( 200, $res->get_status() );
		$this->assertFalse( $res->get_data()['changed'] );
		$this->assertNotEmpty( $log, 'The route reads the order, so the log must not be empty.' );
		foreach ( $log as list( $sql, $caller ) ) {
			$is_write = 1 === preg_match( '/^\s*(INSERT|UPDATE|DELETE)\b/i', $sql );
			$is_ours  = false !== strpos( $caller, 'Performant\\DropshippingGuard' );
			$this->assertFalse( $is_write && $is_ours, 'No write query of ours on a no-change call: ' . $sql );
		}
	}

	public function test_extra_saves_and_leaves_the_result(): void {
		$id = $this->to_status( 'A below cost', 'processing' );
		$this->call( "/orders/$id/check" );
		$cost   = $this->meta( $id, '_perfguard_cost' );
		$margin = $this->meta( $id, '_perfguard_margin' );
		$res    = $this->call( "/orders/$id/extra", array( 'extra_order' => '4.00' ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( array( 'extra_order' => '4.00' ), $res->get_data() );
		$this->assertSame( '4.00', $this->meta( $id, '_perfguard_extra_order' ) );
		$this->assertSame( $cost, $this->meta( $id, '_perfguard_cost' ) );
		$this->assertSame( $margin, $this->meta( $id, '_perfguard_margin' ) );
	}

	public function test_extra_refuses_bad_values_and_orders(): void {
		$id = $this->to_status( 'A below cost', 'processing' );
		foreach ( array( '-1', '100000.01', '1.005', 'abc' ) as $bad ) {
			$res = $this->call( "/orders/$id/extra", array( 'extra_order' => $bad ) );
			$this->assertSame( 400, $res->get_status(), $bad );
			$this->assertSame( 'perfguard_invalid', $res->get_data()['code'] );
			$this->assertSame( 'extra_order', $res->get_data()['data']['field'] );
			$this->assertSame( '', $this->meta( $id, '_perfguard_extra_order' ) );
		}
		$product_ids = wc_get_products(
			array(
				'limit'  => 1,
				'return' => 'ids',
			)
		);
		$product_id  = (int) $product_ids[0];
		$pending     = $this->to_status( 'B under min', 'pending' );
		$res         = $this->call( "/orders/$pending/extra", array( 'extra_order' => '1' ) );
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'perfguard_not_checkable', $res->get_data()['code'] );
		$this->assertSame( 404, $this->call( '/orders/' . $product_id . '/extra', array( 'extra_order' => '1' ) )->get_status() );
		$refund = wc_create_refund(
			array(
				'order_id' => $this->ids['C ok'],
				'amount'   => 1,
			)
		);
		$this->assertSame( 404, $this->call( '/orders/' . $refund->get_id() . '/extra', array( 'extra_order' => '1' ) )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->call( "/orders/$id/extra", array( 'extra_order' => '1' ) )->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( "/orders/$id/extra", array( 'extra_order' => '1' ) )->get_status() );
	}

	public function test_extra_zero_deletes_and_same_value_writes_nothing(): void {
		$id = $this->to_status( 'A below cost', 'processing' );
		$this->call( "/orders/$id/extra", array( 'extra_order' => '2.5' ) );
		$this->assertSame( '2.50', $this->meta( $id, '_perfguard_extra_order' ) );

		wp_cache_flush();
		$log     = array();
		$capture = static function ( $sql ) use ( &$log ) {
			$log[] = array( $sql, implode( ' ', array_column( ( new \Exception() )->getTrace(), 'class' ) ) );
			return $sql;
		};
		add_filter( 'query', $capture );
		$res = $this->call( "/orders/$id/extra", array( 'extra_order' => '2.50' ) );
		remove_filter( 'query', $capture );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( '2.50', $res->get_data()['extra_order'] );
		$ours = 0;
		foreach ( $log as list( $sql, $caller ) ) {
			$is_ours = false !== strpos( $caller, 'Performant\\DropshippingGuard' );
			$ours   += $is_ours ? 1 : 0;
			$this->assertFalse( $is_ours && 1 === preg_match( '/^\s*(INSERT|UPDATE|DELETE)\b/i', $sql ), 'No write of ours: ' . $sql );
		}
		// Multisite adds blog-switch reads that the caller trace also attributes to us.
		if ( ! is_multisite() ) {
			$this->assertLessThanOrEqual( 6, $ours );
		}

		foreach ( array( '', '0', '0.00' ) as $zero ) {
			$this->call( "/orders/$id/extra", array( 'extra_order' => '2.50' ) );
			$res = $this->call( "/orders/$id/extra", array( 'extra_order' => $zero ) );
			$this->assertSame( 200, $res->get_status(), $zero );
			$this->assertSame( array( 'extra_order' => '' ), $res->get_data() );
			$this->assertSame( '', $this->meta( $id, '_perfguard_extra_order' ) );
			$keys = wp_list_pluck( wc_get_order( $id )->get_meta_data(), 'key' );
			$this->assertNotContains( '_perfguard_extra_order', $keys );
		}
	}

	public function test_nothing_but_our_meta_changes(): void {
		foreach ( array_keys( $this->ids ) as $name ) {
			$this->to_status( $name, 'processing' );
		}
		$before = \GuardLab::snapshot();
		foreach ( $this->ids as $id ) {
			$this->call( "/orders/$id/check" );
			$this->call( "/orders/$id/review", array( 'reviewed' => true ) );
			$this->call( "/orders/$id/review", array( 'reviewed' => false ) );
		}
		$this->assertEquals( $before, \GuardLab::snapshot() );

		$id = $this->ids['A below cost'];
		$this->call( "/orders/$id/check" );
		$this->call( "/orders/$id/review", array( 'reviewed' => true ) );
		$keys = array();
		foreach ( wc_get_order( $id )->get_meta_data() as $m ) {
			if ( 0 === strpos( $m->key, '_perfguard_' ) && \GuardOrders::FLAG !== $m->key ) {
				$keys[] = $m->key;
			}
		}
		sort( $keys );
		$this->assertSame( array( '_perfguard_checked', '_perfguard_cost', '_perfguard_margin', '_perfguard_margin_pct', '_perfguard_revenue', '_perfguard_reviewed', '_perfguard_status' ), $keys );
	}
}

<?php
/**
 * OrderBox: SPEC §8 F4 The box.
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests;

use Performant\DropshippingGuard\Admin\OrderBox;
use Performant\DropshippingGuard\Admin\Screen;
use Performant\DropshippingGuard\OrderChecker;
use WP_UnitTestCase;

/**
 * Covers src/Admin/OrderBox.php.
 */
class OrderBoxTest extends WP_UnitTestCase {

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
		\WC_Install::create_roles();
		wp_roles()->for_site();
		wc_get_container()->get( \Automattic\WooCommerce\Internal\Features\FeaturesController::class )->change_feature_enable( 'cost_of_goods_sold', true );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
	}

	public function tear_down() {
		\GuardOrders::teardown();
		\GuardLab::teardown();
		unset( $GLOBALS['wp_meta_boxes'], $GLOBALS['current_screen'] );
		parent::tear_down();
	}

	private function render( $order ): string {
		ob_start();
		OrderBox::render( $order );
		return (string) ob_get_clean();
	}

	private function status( int $id, string $status ): \WC_Order {
		$order = wc_get_order( $id );
		$order->set_status( $status );
		$order->save();
		return $order;
	}

	public function test_below_cost_order_shows_line_totals_and_buttons(): void {
		$id = $this->ids['A below cost'];
		$this->status( $id, 'processing' );
		OrderChecker::check( $id );
		$html = $this->render( wc_get_order( $id ) );
		foreach ( array( 'Sold below cost', 'Below cost</span>', '55.00', '54.00', '1.00', '1.82%', 'Checked', 'Check again', 'Mark as reviewed' ) as $needle ) {
			$this->assertStringContainsString( $needle, $html, $needle );
		}
		$order = wc_get_order( $id );
		$order->update_meta_data( '_perfguard_reviewed', (string) time() );
		$order->save_meta_data();
		$html = $this->render( wc_get_order( $id ) );
		$this->assertStringContainsString( 'Reviewed', $html );
		$this->assertStringContainsString( 'Undo', $html );
		$this->assertStringNotContainsString( 'Mark as reviewed', $html );
	}

	public function test_unchecked_orders(): void {
		$this->status( $this->ids['C ok'], 'processing' );
		$order = wc_get_order( $this->ids['C ok'] );
		foreach ( array( '_perfguard_status', '_perfguard_checked', '_perfguard_revenue', '_perfguard_cost', '_perfguard_margin', '_perfguard_margin_pct' ) as $key ) {
			$order->delete_meta_data( $key );
		}
		$order->save_meta_data();
		$html = $this->render( wc_get_order( $this->ids['C ok'] ) );
		$this->assertStringContainsString( 'Not checked yet.', $html );
		$this->assertStringContainsString( 'Check now', $html );
		$html = $this->render( wc_get_order( $this->ids['B under min'] ) );
		$this->assertStringContainsString( 'Not checked yet.', $html );
		$this->assertStringNotContainsString( '<button', $html );
	}

	public function test_changed_items_and_deleted_product(): void {
		$id = $this->ids['A below cost'];
		$this->status( $id, 'on-hold' );
		OrderChecker::check( $id );
		$this->assertStringNotContainsString( 'Items changed', $this->render( wc_get_order( $id ) ) );
		$order = wc_get_order( $id );
		$items = array_values( $order->get_items() );
		$name  = $items[1]->get_name();
		$items[0]->set_total( '30.00' );
		$items[0]->save();
		wp_delete_post( $items[1]->get_product_id(), true );
		$html = $this->render( wc_get_order( $id ) );
		$this->assertStringContainsString( 'Items or settings changed since the check. Press Check again.', $html );
		$this->assertStringContainsString( esc_html( $name ), $html );
	}

	public function test_registration_by_capability_and_storage(): void {
		global $wp_meta_boxes;
		$screen = OrderBox::screen_id();
		$hpos   = wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class )->custom_orders_table_usage_is_enabled();
		$this->assertSame( $hpos ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order', $screen );

		$editor = self::factory()->user->create( array( 'role' => 'shop_manager' ) );
		$user   = new \WP_User( $editor );
		$user->remove_cap( 'manage_woocommerce' );
		wp_set_current_user( $editor );
		$this->assertTrue( current_user_can( 'edit_shop_orders' ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown
		do_action( 'add_meta_boxes', $screen ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$this->assertArrayNotHasKey( OrderBox::ID, $wp_meta_boxes[ $screen ]['normal']['default'] ?? array() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		OrderBox::add();
		$this->assertArrayHasKey( OrderBox::ID, $wp_meta_boxes[ $screen ]['normal']['default'] );
	}

	/**
	 * Runs $fn with order storage forced to HPOS or posts, creating the lab orders in that storage.
	 *
	 * The run's own storage mode is restored afterwards, so neither case depends on the environment.
	 *
	 * @param bool     $hpos     True for HPOS, false for posts storage.
	 * @param callable $callback The checks to run in that storage.
	 */
	private function with_storage( bool $hpos, callable $callback ): void {
		$was_enabled = get_option( 'woocommerce_custom_orders_table_enabled', 'no' );
		\GuardOrders::teardown();
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'yes' );
		wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class )->create_database_tables();
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		update_option( 'woocommerce_custom_orders_table_enabled', $hpos ? 'yes' : 'no' );
		try {
			$this->ids = \GuardOrders::orders();
			$callback();
		} finally {
			\GuardOrders::teardown();
			update_option( 'woocommerce_custom_orders_table_enabled', $was_enabled );
			$this->ids = array();
		}
	}

	public function test_box_under_forced_hpos_storage(): void {
		$this->with_storage(
			true,
			function () {
				$this->assertSame( wc_get_page_screen_id( 'shop-order' ), OrderBox::screen_id() );
				$id = $this->ids['A below cost'];
				$this->status( $id, 'processing' );
				OrderChecker::check( $id );
				$html = $this->render( wc_get_order( $id ) );
				foreach ( array( 'Below cost</span>', '55.00', '54.00', '1.00', '1.82%' ) as $needle ) {
					$this->assertStringContainsString( $needle, $html, $needle );
				}
			}
		);
	}

	public function test_box_under_forced_posts_storage(): void {
		$this->with_storage(
			false,
			function () {
				$this->assertSame( 'shop_order', OrderBox::screen_id() );
				$id = $this->ids['A below cost'];
				$this->status( $id, 'processing' );
				OrderChecker::check( $id );
				$html = $this->render( get_post( $id ) );
				foreach ( array( 'Below cost</span>', '55.00', '54.00', '1.00', '1.82%' ) as $needle ) {
					$this->assertStringContainsString( $needle, $html, $needle );
				}
			}
		);
	}

	public function test_post_and_order_print_the_same(): void {
		$id = $this->ids['A below cost'];
		$this->status( $id, 'processing' );
		OrderChecker::check( $id );
		$this->assertSame( $this->render( wc_get_order( $id ) ), $this->render( get_post( $id ) ) );
	}

	public function test_query_budget_and_no_writes(): void {
		global $wpdb;
		$id = $this->ids['A below cost'];
		$this->status( $id, 'processing' );
		OrderChecker::check( $id );
		$order         = wc_get_order( $id );
		$wpdb->queries = array();
		$this->render( $order );
		$ours = 0;
		foreach ( $wpdb->queries as $q ) {
			$this->assertDoesNotMatchRegularExpression( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)/i', $q[0] );
			if ( false !== strpos( $q[2], 'Performant\\DropshippingGuard' ) ) {
				++$ours;
			}
		}
		$this->assertLessThanOrEqual( 6, $ours );
	}

	private function v2( string $key, $value ): void {
		$o         = (array) get_option( 'perfguard_settings', array() );
		$o[ $key ] = $value;
		update_option( 'perfguard_settings', $o );
	}

	private function rule( string $scope, string $id, string $fixed, string $percent ): array {
		return compact( 'scope', 'id', 'fixed', 'percent' ) + array( 'of' => 'total' );
	}

	private function rate( string $rate ): array {
		return array(
			'EUR' => array(
				'rate'  => $rate,
				'saved' => time(),
			),
		);
	}

	private function checked( string $name, string $status = 'processing' ): string {
		$id = $this->ids[ $name ];
		$this->status( $id, $status );
		OrderChecker::check( $id );
		return $this->render( wc_get_order( $id ) );
	}

	public function test_extra_cost_field_on_checkable_orders_only(): void {
		$id    = $this->ids['C ok'];
		$order = wc_get_order( $id );
		$order->update_meta_data( '_perfguard_extra_order', '4.00' );
		$order->save_meta_data();
		foreach ( array( 'processing', 'on-hold', 'completed' ) as $status ) {
			$html = $this->checked( 'C ok', $status );
			$this->assertStringContainsString( 'Extra cost for this order', $html, $status );
			$this->assertStringContainsString( 'Save extra cost', $html, $status );
			$this->assertStringContainsString( 'inputmode="decimal"', $html, $status );
			$this->assertMatchesRegularExpression( '/<input[^>]*value="4\.00"/', $html, $status );
			$this->assertStringContainsString( 'data-perfguard-order="extra" data-id="' . $id . '"', $html, $status );
			$this->assertLessThan( strpos( $html, 'Checked ' ), strpos( $html, 'Extra cost for this order' ), $status );
		}
		$order = wc_get_order( $id );
		$order->delete_meta_data( '_perfguard_status' );
		$order->save_meta_data();
		$html = $this->render( wc_get_order( $id ) );
		$this->assertStringContainsString( 'Not checked yet.', $html );
		$this->assertStringContainsString( 'Save extra cost', $html );
		foreach ( array( 'pending', 'cancelled' ) as $status ) {
			$html = $this->render( $this->status( $id, $status ) );
			$this->assertStringNotContainsString( 'Extra cost for this order', $html, $status );
		}
		$this->status( $id, 'processing' );
		$user = new \WP_User( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		$user->add_cap( 'manage_woocommerce', false );
		$this->assertFalse( user_can( $user, 'manage_woocommerce' ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown
		wp_set_current_user( $user->ID );
		$html = $this->render( wc_get_order( $id ) );
		$this->assertStringNotContainsString( 'Extra cost for this order', $html );
		$this->assertStringNotContainsString( 'Save extra cost', $html );
	}

	public function test_extra_cost_field_empty_when_none(): void {
		$html = $this->checked( 'C ok' );
		$this->assertMatchesRegularExpression( '/<input type="text" inputmode="decimal"[^>]*value=""/', $html );
	}

	public function test_extra_costs_row(): void {
		$this->v2( 'extra_rules', array( $this->rule( 'gateway', 'bacs', '0.30', '2.9' ) ) );
		$html = $this->checked( 'G bacs' );
		$this->assertStringContainsString( 'Extra costs', $html );
		$this->assertStringContainsString( '1.75', $html );
		$this->assertStringNotContainsString( 'Extra costs', $this->checked( 'H cheque' ) );
	}

	public function test_shipping_and_fees_counted_row(): void {
		$this->assertStringNotContainsString( 'Shipping and fees counted', $this->checked( 'K shipping and fee' ) );
		$this->v2( 'ship_in', true );
		$html = $this->checked( 'K shipping and fee' );
		$this->assertStringContainsString( 'Shipping and fees counted', $html );
		$this->assertStringContainsString( '8.00', $html );
		$this->v2( 'fees_in', true );
		$this->assertMatchesRegularExpression( '/Shipping and fees counted: <strong>.*3\.00/', $this->checked( 'K shipping and fee' ) );
	}

	public function test_converted_row_and_rate_change(): void {
		$this->v2( 'rates', $this->rate( '1.45' ) );
		$html = $this->checked( 'L EUR extras' );
		$this->assertStringContainsString( 'Converted from EUR at 1.45, your setting', $html );
		$this->assertStringNotContainsString( '&euro;', $html );
		$this->assertStringNotContainsString( 'settings changed', $html );
		$before = wc_get_order( $this->ids['L EUR extras'] )->get_meta( '_perfguard_revenue', true, 'edit' );
		$this->v2( 'rates', $this->rate( '1.50' ) );
		$html = $this->render( wc_get_order( $this->ids['L EUR extras'] ) );
		$this->assertStringContainsString( 'Items or settings changed since the check. Press Check again.', $html );
		$this->assertSame( $before, wc_get_order( $this->ids['L EUR extras'] )->get_meta( '_perfguard_revenue', true, 'edit' ) );
	}

	public function test_extra_only_fix_text(): void {
		$this->v2( 'extra_rules', array( $this->rule( 'all', '', '6.00', '0' ) ) );
		$html = $this->checked( 'B under min' );
		$this->assertStringContainsString( 'Extra costs take this order below cost.', $html );
		$this->assertStringContainsString( 'Sold below cost', $html );
	}

	public function test_query_budget_with_many_rules_and_rates(): void {
		global $wpdb;
		$rules = array();
		$rates = array();
		for ( $i = 0; $i < 20; $i++ ) {
			$rules[] = $this->rule( 'gateway', 'gw' . $i, '0.10', '1' );
		}
		foreach ( array_slice( array_keys( get_woocommerce_currencies() ), 0, 20 ) as $code ) {
			$rates[ $code ] = $this->rate( '1.10' )['EUR'];
		}
		$this->v2( 'extra_rules', $rules );
		$this->v2( 'rates', $rates );
		$id = $this->ids['G bacs'];
		$this->status( $id, 'processing' );
		OrderChecker::check( $id );
		$order         = wc_get_order( $id );
		$wpdb->queries = array();
		$this->render( $order );
		$ours = 0;
		foreach ( $wpdb->queries as $q ) {
			if ( false !== strpos( $q[2], 'Performant\\DropshippingGuard' ) ) {
				++$ours;
			}
		}
		$this->assertLessThanOrEqual( 6, $ours );
	}

	public function test_script_loads_on_the_order_screen_only(): void {
		wp_dequeue_script( 'perfguard-admin' );
		set_current_screen( OrderBox::screen_id() );
		Screen::enqueue( 'post.php' );
		$this->assertTrue( wp_script_is( 'perfguard-admin', 'enqueued' ) );
		wp_dequeue_script( 'perfguard-admin' );
		set_current_screen( 'edit-post' );
		Screen::enqueue( 'edit.php' );
		$this->assertFalse( wp_script_is( 'perfguard-admin', 'enqueued' ) );
		set_current_screen( 'dashboard' );
		Screen::enqueue( 'index.php' );
		$this->assertFalse( wp_script_is( 'perfguard-admin', 'enqueued' ) );
	}
}

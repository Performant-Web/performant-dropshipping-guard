<?php
/**
 * RestMeta: our meta keys stay out of WooCommerce's REST responses and webhook payloads (SPEC §13).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests;

use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;
use Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer;
use Automattic\WooCommerce\Internal\Features\FeaturesController;
use Performant\DropshippingGuard\OrderChecker;
use Performant\DropshippingGuard\ProductChecker;
use Performant\DropshippingGuard\RestMeta;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Covers src/RestMeta.php: the filter callback, its registration, and a product read through the REST API.
 */
class RestMetaTest extends WP_UnitTestCase {

	/**
	 * The three filters of SPEC §13.
	 *
	 * @var string[]
	 */
	private const FILTERS = array(
		'woocommerce_rest_prepare_product_object',
		'woocommerce_rest_prepare_product_variation_object',
		'woocommerce_rest_prepare_shop_order_object',
	);

	/**
	 * A response with our keys, another plugin's key, and both entry shapes WooCommerce uses.
	 */
	private function response_with_meta(): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'id'        => 7,
				'meta_data' => array(
					array(
						'id'    => 1,
						'key'   => '_perfguard_cost',
						'value' => '5.00',
					),
					array(
						'id'    => 2,
						'key'   => 'perfguard_test_other',
						'value' => 'kept',
					),
					(object) array(
						'key'   => '_perfguard_status',
						'value' => 'ok',
					),
					array(
						'id'    => 3,
						'key'   => '_perfguard_margin_pct',
						'value' => '40',
					),
				),
			)
		);
	}

	public function test_removes_our_keys_from_array_and_object_entries_and_keeps_a_list(): void {
		$response = RestMeta::strip( $this->response_with_meta() );

		$keys = array_map(
			static fn( $meta ) => is_object( $meta ) ? $meta->key : $meta['key'],
			$response->data['meta_data']
		);
		$this->assertSame( array( 'perfguard_test_other' ), $keys );
		$this->assertSame( array( 0 ), array_keys( $response->data['meta_data'] ) );
		$this->assertSame( 7, $response->data['id'], 'Everything else in the response is untouched.' );
	}

	public function test_leaves_a_response_without_meta_data_alone(): void {
		$response = new WP_REST_Response( array( 'id' => 9 ) );

		$this->assertSame( array( 'id' => 9 ), RestMeta::strip( $response )->data );
	}

	public function test_registers_on_the_three_filters(): void {
		RestMeta::register();

		foreach ( self::FILTERS as $filter ) {
			$this->assertNotFalse( has_filter( $filter, array( RestMeta::class, 'strip' ) ), $filter );
		}
	}

	public function test_the_filters_strip_our_keys_when_applied(): void {
		RestMeta::register();
		$request = new WP_REST_Request( 'GET', '/wc/v3/products/7' );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's filter.
		$response = apply_filters( 'woocommerce_rest_prepare_product_object', $this->response_with_meta(), null, $request );

		$this->assertCount( 1, $response->data['meta_data'] );
	}

	public function test_costs_no_queries(): void {
		global $wpdb;
		$response = $this->response_with_meta();
		$before   = $wpdb->num_queries;

		RestMeta::strip( $response );

		$this->assertSame( $before, $wpdb->num_queries );
	}

	public function test_a_product_read_through_the_rest_api_has_no_our_keys(): void {
		RestMeta::register();
		// The test database may hold roles from before WooCommerce's install (RestTest does the same).
		\WC_Install::create_roles();
		wp_roles()->for_site();
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );

		$product = new \WC_Product_Simple();
		$product->set_name( 'Guard hoodie' );
		$product->save();
		$product->update_meta_data( '_perfguard_cost', '5.00' );
		$product->update_meta_data( 'perfguard_test_other', 'kept' );
		$product->save_meta_data();

		$request = new WP_REST_Request( 'GET', '/wc/v3/products/' . $product->get_id() );
		$data    = rest_do_request( $request )->get_data();

		$this->assertArrayHasKey( 'meta_data', $data, 'The read was refused: check the user and roles.' );
		$keys = array_column( $data['meta_data'], 'key' );
		$this->assertContains( 'perfguard_test_other', $keys );
		$this->assertNotContains( '_perfguard_cost', $keys );
	}

	/**
	 * Builds the guard lab, checks a product, a variation and an order with the real checkers, and adds a meta key
	 * that is not ours. Returns the lab IDs by name. The keys the tests look for are the checkers' own (issue #81).
	 * HPOS tests pass false for $orders: posts orders made here would block the storage switch.
	 *
	 * @param bool $orders Whether to make the posts orders.
	 * @return array<int|string,int>
	 */
	private function lab_checked( bool $orders = true ): array {
		\GuardLab::store();
		$this->cogs( true );
		$ids = \GuardLab::products();
		if ( $orders ) {
			$ids = $ids + \GuardOrders::orders();
		}
		foreach ( array( 'Good hoodie', 'Own cost' ) as $name ) {
			ProductChecker::check( $ids[ $name ] );
		}
		RestMeta::register();
		// The test database may hold roles from before WooCommerce's install (RestTest does the same).
		\WC_Install::create_roles();
		wp_roles()->for_site();
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		return $ids;
	}

	/**
	 * Adds a meta key that is not ours to an object the checkers have already written to.
	 *
	 * @param \WC_Product|\WC_Order $item The object.
	 */
	private function add_other_meta( $item ): void {
		$item->update_meta_data( 'perfguard_test_other', 'kept' );
		$item->save_meta_data();
	}

	/**
	 * The meta keys of a list of meta_data entries (WC_Meta_Data objects or arrays).
	 *
	 * @param array $meta The entries.
	 * @return string[]
	 */
	private function meta_keys( array $meta ): array {
		return array_map( static fn( $m ) => is_object( $m ) ? $m->key : $m['key'], $meta );
	}

	/**
	 * Asserts that the payload has none of our keys and keeps the other one. Our keys must be there to start with,
	 * so the test cannot pass for the wrong reason.
	 *
	 * @param \WC_Product|\WC_Order $item  The object the payload is for.
	 * @param array                 $payload The REST data or webhook payload.
	 */
	private function assert_hides_ours( $item, array $payload ): void {
		$on_object = $this->meta_keys( $item->get_meta_data() );
		$this->assertNotEmpty( array_filter( $on_object, static fn( $k ) => 0 === strpos( $k, '_perfguard_' ) ) );

		$keys = $this->meta_keys( $payload['meta_data'] ?? array() );
		$this->assertSame( array(), array_filter( $keys, static fn( $k ) => 0 === strpos( $k, '_perfguard_' ) ) );
		$this->assertContains( 'perfguard_test_other', $keys );
	}

	/**
	 * A webhook of the given topic on the v3 API, the version the SPEC's webhook rule names (SPEC §13).
	 *
	 * @param string $topic The topic, e.g. order.updated.
	 */
	private function webhook( string $topic ): \WC_Webhook {
		$webhook = new \WC_Webhook();
		$webhook->set_topic( $topic );
		$webhook->set_api_version( 'wp_api_v3' );
		// build_payload() runs as the webhook's user, so the webhook needs a real one (0 is logged out).
		$webhook->set_user_id( get_current_user_id() );
		return $webhook;
	}

	public function test_an_order_webhook_payload_has_no_our_keys(): void {
		$ids = $this->lab_checked();
		OrderChecker::check( $ids['C ok'] );
		$order = wc_get_order( $ids['C ok'] );
		$this->add_other_meta( $order );
		$payload = $this->webhook( 'order.updated' )->build_payload( $ids['C ok'] );

		$this->assert_hides_ours( $order, $payload );
	}

	public function test_a_product_webhook_payload_has_no_our_keys(): void {
		$ids     = $this->lab_checked();
		$product = wc_get_product( $ids['Good hoodie'] );
		$this->add_other_meta( $product );
		$payload = $this->webhook( 'product.updated' )->build_payload( $ids['Good hoodie'] );

		$this->assert_hides_ours( $product, $payload );
	}

	public function test_a_variation_read_through_the_rest_api_has_no_our_keys(): void {
		$ids       = $this->lab_checked();
		$variation = wc_get_product( $ids['Own cost'] );
		$this->add_other_meta( $variation );
		$route = '/wc/v3/products/' . $ids['Guard variable tee'] . '/variations/' . $ids['Own cost'];
		$data  = rest_do_request( new WP_REST_Request( 'GET', $route ) )->get_data();

		$this->assert_hides_ours( $variation, $data );
	}

	public function test_an_order_read_through_the_rest_api_has_no_our_keys_with_posts(): void {
		$ids = $this->lab_checked();
		OrderChecker::check( $ids['C ok'] );
		$order = wc_get_order( $ids['C ok'] );
		$this->add_other_meta( $order );
		$data = rest_do_request( new WP_REST_Request( 'GET', '/wc/v3/orders/' . $ids['C ok'] ) )->get_data();

		$this->assert_hides_ours( $order, $data );
	}

	public function test_an_order_with_an_extra_cost_has_no_extra_order_key_through_the_rest_api(): void {
		$ids = $this->lab_checked();
		OrderChecker::check( $ids['C ok'] );
		$order = wc_get_order( $ids['C ok'] );
		$order->update_meta_data( '_perfguard_extra_order', '5.00' );
		$order->save_meta_data();
		$data = rest_do_request( new WP_REST_Request( 'GET', '/wc/v3/orders/' . $ids['C ok'] ) )->get_data();

		$this->assertArrayHasKey( 'meta_data', $data, 'The read was refused: check the user and roles.' );
		$this->assertNotContains( '_perfguard_extra_order', array_column( $data['meta_data'], 'key' ) );
	}

	public function test_an_order_read_through_the_rest_api_has_no_our_keys_with_hpos(): void {
		if ( ! class_exists( CustomOrdersTableController::class ) ) {
			$this->markTestSkipped( 'HPOS is not available.' );
		}
		$this->lab_checked( false );
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'yes' );
		wc_get_container()->get( DataSynchronizer::class )->create_database_tables();
		update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );
		try {
			$id = \GuardOrders::admin_order();
			OrderChecker::check( $id );
			$order = wc_get_order( $id );
			$this->add_other_meta( $order );
			$data = rest_do_request( new WP_REST_Request( 'GET', '/wc/v3/orders/' . $id ) )->get_data();

			$this->assert_hides_ours( $order, $data );
		} finally {
			update_option( 'woocommerce_custom_orders_table_enabled', 'no' );
			update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		}
	}

	public function tear_down() {
		if ( class_exists( 'GuardLab' ) ) {
			$this->cogs( true );
			\GuardOrders::teardown();
			\GuardLab::teardown();
		}
		parent::tear_down();
	}

	private function cogs( bool $on ): void {
		wc_get_container()->get( FeaturesController::class )->change_feature_enable( 'cost_of_goods_sold', $on );
	}
}

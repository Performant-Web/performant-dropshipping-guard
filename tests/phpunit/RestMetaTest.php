<?php
/**
 * RestMeta: our meta keys stay out of WooCommerce's REST responses and webhook payloads (SPEC §13).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests;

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
		if ( ! class_exists( 'WC_Product_Simple' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		RestMeta::register();
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$product = new \WC_Product_Simple();
		$product->set_name( 'Guard hoodie' );
		$product->save();
		$product->update_meta_data( '_perfguard_cost', '5.00' );
		$product->update_meta_data( 'perfguard_test_other', 'kept' );
		$product->save_meta_data();

		$request = new WP_REST_Request( 'GET', '/wc/v3/products/' . $product->get_id() );
		$data    = rest_do_request( $request )->get_data();

		$keys = array_column( $data['meta_data'], 'key' );
		$this->assertContains( 'perfguard_test_other', $keys );
		$this->assertNotContains( '_perfguard_cost', $keys );
	}
}

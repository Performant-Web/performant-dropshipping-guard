<?php
/**
 * Removes our meta keys from WooCommerce's REST responses and webhook payloads (SPEC §13).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard;

use WP_REST_Response;

/**
 * Webhook payloads are built through the same REST controllers, so filtering the responses covers both.
 * The filters are registered on every request, not only REST ones, because cron and Action Scheduler build
 * webhook payloads too. Nothing is loaded here: the filter only edits the data the controller already built.
 */
final class RestMeta {

	/**
	 * Every meta key of ours starts with this prefix (AGENTS.md, naming).
	 */
	private const PREFIX = '_perfguard_';

	/**
	 * The three filters of SPEC §13, named as WooCommerce applies them in its REST controllers.
	 *
	 * @var string[]
	 */
	private const FILTERS = array(
		'woocommerce_rest_prepare_product_object',
		'woocommerce_rest_prepare_product_variation_object',
		'woocommerce_rest_prepare_shop_order_object',
	);

	/**
	 * Hook the three filters.
	 */
	public static function register(): void {
		foreach ( self::FILTERS as $filter ) {
			add_filter( $filter, array( self::class, 'strip' ), 10, 3 );
		}
	}

	/**
	 * Drop our entries from the response's meta_data. Everything else in the response is left as it was.
	 *
	 * @param mixed $response The prepared response (WP_REST_Response; untyped because filters may pass anything).
	 * @param mixed $item     The product or order (unused).
	 * @param mixed $request  The REST request (unused).
	 * @return mixed The same response, with our entries removed when it has any.
	 */
	public static function strip( $response, $item = null, $request = null ) {
		unset( $item, $request );
		if ( ! $response instanceof WP_REST_Response || ! is_array( $response->data ) ) {
			return $response;
		}
		if ( ! isset( $response->data['meta_data'] ) || ! is_array( $response->data['meta_data'] ) ) {
			return $response;
		}

		// array_values keeps meta_data a JSON list after the removals.
		$response->data['meta_data'] = array_values(
			array_filter(
				$response->data['meta_data'],
				static fn( $meta ): bool => ! self::is_ours( $meta )
			)
		);

		return $response;
	}

	/**
	 * Whether one meta entry is ours. WooCommerce uses WC_Meta_Data objects or arrays with a key.
	 *
	 * @param mixed $meta One entry of meta_data.
	 */
	private static function is_ours( $meta ): bool {
		if ( is_object( $meta ) ) {
			$key = $meta->key ?? '';
		} elseif ( is_array( $meta ) ) {
			$key = $meta['key'] ?? '';
		} else {
			return false;
		}

		return is_string( $key ) && 0 === strpos( $key, self::PREFIX );
	}
}

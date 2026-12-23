<?php
/**
 * Every call to WooCommerce's Cost of goods API, and the feature check (SPEC §8 F1).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard;

use Automattic\WooCommerce\Internal\Features\FeaturesController;
use Throwable;
use WC_Order_Item_Product;
use WC_Product;

/**
 * The only class that asks WooCommerce about costs (Must never 7).
 */
final class Cogs {

	/**
	 * Whether the Cost of Goods Sold feature is on. False when WooCommerce is missing or throws.
	 */
	public static function enabled(): bool {
		try {
			if ( ! function_exists( 'wc_get_container' ) || ! class_exists( FeaturesController::class ) ) {
				return false;
			}
			return (bool) wc_get_container()->get( FeaturesController::class )->feature_is_enabled( 'cost_of_goods_sold' );
		} catch ( Throwable $e ) {
			return false;
		}
	}

	/**
	 * A product's cost, a variation's inheritance included, through the filter. Zero means no cost.
	 *
	 * @param WC_Product $item Product or variation.
	 */
	public static function product_cost( WC_Product $item ): float {
		$cost = (float) apply_filters( 'perfguard_product_cost', (float) $item->get_cogs_total_value(), $item );
		if ( $cost < 0 ) {
			return 0.0;
		}
		return Money::round( $cost, wc_get_price_decimals() );
	}

	/**
	 * The cost WooCommerce recorded on an order line, through the filter. Negative reads as 0.
	 *
	 * @param WC_Order_Item_Product $item Order line.
	 */
	public static function order_line_cost( WC_Order_Item_Product $item ): float {
		$cost = (float) apply_filters( 'perfguard_order_line_cost', (float) $item->get_cogs_value(), $item );
		return $cost < 0 ? 0.0 : $cost;
	}
}

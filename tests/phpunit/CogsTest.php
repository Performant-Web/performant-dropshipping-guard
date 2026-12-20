<?php
/**
 * Cogs: SPEC §8 F1 cost read.
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests;

use Performant\DropshippingGuard\Cogs;
use WC_Product_Simple;
use WC_Product_Variable;
use WC_Product_Variation;
use WP_UnitTestCase;

/**
 * Covers src/Cogs.php.
 */
class CogsTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		if ( ! function_exists( 'wc_get_container' ) || ! method_exists( 'WC_Product', 'get_cogs_total_value' ) ) {
			$this->markTestSkipped( 'WooCommerce with Cost of Goods Sold is not active.' );
		}
	}

	public function test_enabled_follows_the_feature(): void {
		$features = wc_get_container()->get( \Automattic\WooCommerce\Internal\Features\FeaturesController::class );
		$features->change_feature_enable( 'cost_of_goods_sold', true );
		$this->assertTrue( Cogs::enabled() );
		$features->change_feature_enable( 'cost_of_goods_sold', false );
		$this->assertFalse( Cogs::enabled() );
	}

	public function test_variation_inherits_the_parents_cost(): void {
		$features = wc_get_container()->get( \Automattic\WooCommerce\Internal\Features\FeaturesController::class );
		$features->change_feature_enable( 'cost_of_goods_sold', true );
		$parent = new WC_Product_Variable();
		$parent->set_name( 'Parent' );
		$parent->set_cogs_value( 18 );
		$parent->save();
		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_regular_price( '20' );
		$variation->save();
		$this->assertSame( 18.0, Cogs::product_cost( wc_get_product( $variation->get_id() ) ) );
	}

	public function test_filter_is_rounded_and_negative_is_zero(): void {
		wc_get_container()->get( \Automattic\WooCommerce\Internal\Features\FeaturesController::class )->change_feature_enable( 'cost_of_goods_sold', true );
		$product = new WC_Product_Simple();
		$cb      = static fn() => 7.555;
		add_filter( 'perfguard_product_cost', $cb );
		$this->assertSame( 7.56, Cogs::product_cost( $product ) );
		remove_filter( 'perfguard_product_cost', $cb );
		$neg = static fn() => -3;
		add_filter( 'perfguard_product_cost', $neg );
		$this->assertSame( 0.0, Cogs::product_cost( $product ) );
		remove_filter( 'perfguard_product_cost', $neg );
	}
}

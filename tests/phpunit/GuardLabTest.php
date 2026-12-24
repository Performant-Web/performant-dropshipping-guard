<?php
/**
 * The guard lab (SPEC §12) builds what the issue says and tears it down.
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests;

use Automattic\WooCommerce\Internal\Features\FeaturesController;
use WP_UnitTestCase;

/**
 * Covers tests/fixtures/guard/GuardLab.php.
 */
class GuardLabTest extends WP_UnitTestCase {

	public function test_store_sets_options_taxes_and_cogs() {
		\GuardLab::store();
		$this->assertFalse( wc_prices_include_tax() );
		$base = \WC_Tax::get_base_tax_rates( '' );
		$this->assertCount( 1, $base );
		$this->assertEquals( 13, reset( $base )['rate'] );
		$rates = array_values( \WC_Tax::get_base_tax_rates( 'guard-compound' ) );
		$this->assertCount( 2, $rates );
		$this->assertSame( 'no', $rates[0]['compound'] );
		$this->assertSame( 'yes', $rates[1]['compound'] );
		$this->assertTrue( wc_get_container()->get( FeaturesController::class )->feature_is_enabled( 'cost_of_goods_sold' ) );
		$this->assertSame( '20', get_option( 'perfguard_settings' )['min_margin'] );
	}

	public function test_products_have_the_costs_and_prices() {
		\GuardLab::store();
		$ids = \GuardLab::products();
		$this->assertEqualsCanonicalizing(
			array(
				'Free sample',
				'Below cost tee',
				'Thin margin mug',
				'Sale poster',
				'Good hoodie',
				'No cost cap',
				'Draft tee',
				'Trashed tee',
				'Guard variable tee',
				'Inherits',
				'Own cost',
				'Additive',
				'Guard bundle',
				'Guard link',
			),
			array_keys( $ids )
		);
		$this->assertEqualsWithDelta( 10.0, wc_get_product( $ids['Inherits'] )->get_cogs_total_value(), 0.001 );
		$this->assertEqualsWithDelta( 12.0, wc_get_product( $ids['Additive'] )->get_cogs_total_value(), 0.001 );
		$this->assertEqualsWithDelta( 12.0, wc_get_product( $ids['Own cost'] )->get_cogs_total_value(), 0.001 );
		$poster = wc_get_product( $ids['Sale poster'] );
		$this->assertEquals( 30, $poster->get_price( 'edit' ) );
		$this->assertEquals( 15, $poster->get_sale_price( 'edit' ) );
		$this->assertSame( 'draft', get_post_status( $ids['Draft tee'] ) );
		$this->assertSame( 'trash', get_post_status( $ids['Trashed tee'] ) );
	}

	public function test_snapshot_ignores_our_own_meta() {
		\GuardLab::store();
		$ids    = \GuardLab::products();
		$before = \GuardLab::snapshot();
		update_post_meta( $ids['Good hoodie'], '_perfguard_status', 'ok' );
		$this->assertEquals( $before, \GuardLab::snapshot() );
	}

	public function test_snapshot_sees_a_price_change() {
		\GuardLab::store();
		$ids    = \GuardLab::products();
		$before = \GuardLab::snapshot();
		$hoodie = wc_get_product( $ids['Good hoodie'] );
		$hoodie->set_regular_price( '26.00' );
		$hoodie->save();
		// SnapshotTest relies on this: a snapshot that is always empty would pass the stability test above.
		$this->assertNotEquals( $before, \GuardLab::snapshot() );
	}

	public function test_teardown_removes_the_lab_and_restores_options() {
		$names  = array( 'woocommerce_default_country', 'woocommerce_currency', 'woocommerce_calc_taxes', 'woocommerce_prices_include_tax', 'woocommerce_price_num_decimals', 'perfguard_settings' );
		$before = array();
		foreach ( $names as $name ) {
			$before[ $name ] = get_option( $name, 'missing' );
		}
		$features = wc_get_container()->get( FeaturesController::class );
		$features->change_feature_enable( 'cost_of_goods_sold', false );
		\GuardLab::store();
		\GuardLab::products();
		\GuardLab::teardown();

		global $wpdb;
		$left = $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE 'GUARD-%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 0, (int) $left );
		$this->assertSame( array(), \WC_Tax::get_base_tax_rates( 'guard-compound' ) );
		$this->assertNotContains( 'guard-compound', \WC_Tax::get_tax_class_slugs() );
		foreach ( $names as $name ) {
			$this->assertSame( $before[ $name ], get_option( $name, 'missing' ), $name );
		}
		$this->assertFalse( $features->feature_is_enabled( 'cost_of_goods_sold' ) );
	}

	public function test_seed_script_up_and_down() {
		$args = array( 'up' );
		include dirname( __DIR__ ) . '/fixtures/guard/seed.php';
		$this->assertSame( 'CA:ON', get_option( 'woocommerce_default_country' ) );
		$this->assertNotEmpty( wc_get_product_id_by_sku( 'GUARD-GOOD-HOODIE' ) );

		$args = array( 'down' );
		include dirname( __DIR__ ) . '/fixtures/guard/seed.php';
		$this->assertEmpty( wc_get_product_id_by_sku( 'GUARD-GOOD-HOODIE' ) );
	}
}

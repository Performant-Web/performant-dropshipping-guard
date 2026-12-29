<?php
/**
 * ProductChecker: SPEC §8 F1 Stored and §15 question 1.
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests;

use Automattic\WooCommerce\Internal\Features\FeaturesController;
use Performant\DropshippingGuard\ProductChecker;
use WC_Product_Simple;
use WP_UnitTestCase;

/**
 * Covers src/ProductChecker.php.
 */
class ProductCheckerTest extends WP_UnitTestCase {

	/**
	 * Lab product IDs by name.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	public function set_up() {
		parent::set_up();
		\GuardLab::store();
		$this->ids = \GuardLab::products();
	}

	public function tear_down() {
		\GuardLab::teardown();
		parent::tear_down();
	}

	private function meta( int $id, string $key ) {
		return get_post_meta( $id, $key, true );
	}

	public function test_lab_items_match_the_expected_column(): void {
		$expected = array(
			'Free sample'     => array( 'below_cost', '', '-999999.00' ),
			'Below cost tee'  => array( 'below_cost', '-10.00', '-10.00' ),
			'Thin margin mug' => array( 'under_min', '10.00', '10.00' ),
			'Sale poster'     => array( 'sale_below_cost', '40.00', '40.00' ),
			'Good hoodie'     => array( 'ok', '28.00', '28.00' ),
			'No cost cap'     => array( 'no_cost', '', null ),
			'Draft tee'       => array( 'not_for_sale', '', null ),
			'Trashed tee'     => array( 'not_for_sale', '', null ),
			'Inherits'        => array( 'ok', '50.00', '50.00' ),
			'Own cost'        => array( 'ok', '40.00', '40.00' ),
			'Additive'        => array( 'ok', '40.00', '40.00' ),
		);
		foreach ( $expected as $name => $e ) {
			$result = ProductChecker::check( $this->ids[ $name ] );
			$this->assertSame( $e[0], $result['status'], $name );
			$this->assertSame( $e[0], $this->meta( $this->ids[ $name ], '_perfguard_status' ), $name );
			$this->assertSame( $e[1], $this->meta( $this->ids[ $name ], '_perfguard_margin_pct' ), $name );
			if ( null === $e[2] ) {
				$this->assertFalse( metadata_exists( 'post', $this->ids[ $name ], '_perfguard_sort' ), $name );
			} else {
				$this->assertSame( $e[2], $this->meta( $this->ids[ $name ], '_perfguard_sort' ), $name );
			}
		}
	}

	public function test_other_types_return_null_and_get_no_meta(): void {
		foreach ( array( 'Guard variable tee', 'Guard bundle', 'Guard link' ) as $name ) {
			$this->assertNull( ProductChecker::check( $this->ids[ $name ] ), $name );
			$this->assertFalse( metadata_exists( 'post', $this->ids[ $name ], '_perfguard_status' ), $name );
		}
		$this->assertNull( ProductChecker::check( 999999999 ) );
	}

	/**
	 * One row of F1's worked-examples table.
	 *
	 * @dataProvider worked_examples
	 * @param string $incl   Prices entered with tax: yes or no.
	 * @param string $price  Regular price.
	 * @param string $sale   Sale price.
	 * @param string $cost   Cost.
	 * @param string $min    Minimum margin.
	 * @param string $ex     Expected price excl. tax.
	 * @param string $pct    Expected margin %.
	 * @param string $status Expected status.
	 */
	public function test_worked_examples( string $incl, string $price, string $sale, string $cost, string $min, string $ex, string $pct, string $status ): void {
		update_option( 'woocommerce_prices_include_tax', $incl );
		update_option(
			'perfguard_settings',
			array(
				'min_margin' => $min,
				'daily'      => true,
			)
		);
		$p = new WC_Product_Simple();
		$p->set_name( 'Example' );
		$p->set_status( 'publish' );
		$p->set_regular_price( $price );
		if ( '' !== $sale ) {
			$p->set_sale_price( $sale );
			// A fixed far-future start keeps the sale scheduled whatever the run date is.
			$p->set_date_on_sale_from( '2099-01-01 00:00:00' );
		}
		if ( '' !== $cost ) {
			$p->set_cogs_value( (float) $cost );
		}
		$id = $p->save();
		ProductChecker::check( $id );
		$this->assertSame( $status, $this->meta( $id, '_perfguard_status' ) );
		$this->assertSame( $ex, $this->meta( $id, '_perfguard_price_ex' ) );
		$this->assertSame( $pct, $this->meta( $id, '_perfguard_margin_pct' ) );
	}

	public function worked_examples(): array {
		return array(
			array( 'no', '20.00', '', '22.00', '0', '20.00', '-10.00', 'below_cost' ),
			array( 'yes', '25.00', '', '18.00', '20', '22.12', '18.63', 'under_min' ),
			array( 'yes', '25.43', '', '18.00', '20', '22.50', '20.00', 'ok' ),
			array( 'no', '25.00', '', '18.00', '30', '25.00', '28.00', 'under_min' ),
			array( 'no', '30.00', '15.00', '18.00', '0', '30.00', '40.00', 'sale_below_cost' ),
			array( 'no', '30.00', '', '', '20', '30.00', '', 'no_cost' ),
			array( 'no', '0.00', '', '5.00', '20', '0.00', '', 'below_cost' ),
			array( 'yes', '25.45', '', '18.01', '20', '22.52', '20.03', 'ok' ),
		);
	}

	public function test_second_check_writes_nothing_and_fires_nothing(): void {
		$id = $this->ids['Below cost tee'];
		ProductChecker::check( $id );
		$fired  = 0;
		$writes = array();
		$count  = static function () use ( &$fired ) {
			++$fired;
		};
		$log    = static function ( $sql ) use ( &$writes ) {
			if ( preg_match( '/^\s*(INSERT|UPDATE|DELETE)\b/i', $sql ) ) {
				$writes[] = $sql;
			}
			return $sql;
		};
		add_action( 'perfguard_product_checked', $count );
		add_filter( 'query', $log );
		$result = ProductChecker::check( $id );
		remove_filter( 'query', $log );
		remove_action( 'perfguard_product_checked', $count );
		$this->assertSame( array(), $writes );
		$this->assertSame( 0, $fired );
		$this->assertFalse( $result['changed'] );
	}

	public function test_writing_meta_leaves_date_modified_and_fires_no_update_hook(): void {
		$id    = $this->ids['Below cost tee'];
		$past  = '2020-01-01 00:00:00';
		$hooks = did_action( 'woocommerce_update_product' );
		// Pin both modified dates to a known past value, so a write that bumps them shows without waiting on the clock.
		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Writing the dates directly; any API save would bump them.
			$wpdb->posts,
			array(
				'post_modified'     => $past,
				'post_modified_gmt' => $past,
			),
			array( 'ID' => $id )
		);
		clean_post_cache( $id );
		ProductChecker::check( $id );
		clean_post_cache( $id );
		$this->assertSame( $past, get_post_field( 'post_modified', $id ) );
		$this->assertSame( $past, get_post_field( 'post_modified_gmt', $id ) );
		$this->assertSame( $hooks, did_action( 'woocommerce_update_product' ) );
	}

	public function test_type_change_deletes_the_keys(): void {
		$id = $this->ids['Good hoodie'];
		ProductChecker::check( $id );
		$this->assertSame( 'ok', $this->meta( $id, '_perfguard_status' ) );
		wp_set_object_terms( $id, 'grouped', 'product_type' );
		clean_post_cache( $id );
		wp_cache_flush();
		$this->assertNull( ProductChecker::check( $id ) );
		foreach ( array( 'status', 'price_ex', 'cost', 'margin_pct', 'sort' ) as $k ) {
			$this->assertFalse( metadata_exists( 'post', $id, '_perfguard_' . $k ), $k );
		}
	}

	public function test_action_fires_on_status_change_only(): void {
		$calls = array();
		$cb    = static function ( $id, $status ) use ( &$calls ) {
			$calls[] = array( $id, $status );
		};
		add_action( 'perfguard_product_checked', $cb, 10, 2 );
		$id = $this->ids['Below cost tee'];
		ProductChecker::check( $id );
		ProductChecker::check( $id );
		$this->assertSame( array( array( $id, 'below_cost' ) ), $calls );
		$p = wc_get_product( $id );
		$p->set_cogs_value( 10.0 );
		$p->save();
		ProductChecker::check( $id );
		$this->assertSame( array( $id, 'ok' ), $calls[1] );
		$this->assertCount( 2, $calls );
		remove_action( 'perfguard_product_checked', $cb, 10 );
	}

	/**
	 * A published simple product whose sale ended yesterday, saved the way WooCommerce leaves it before its scheduled-sales event runs.
	 */
	private function expired_sale_product(): int {
		$p = new WC_Product_Simple();
		$p->set_name( 'Expired sale' );
		$p->set_status( 'publish' );
		$p->set_regular_price( '30.00' );
		$p->set_sale_price( '15.00' );
		$p->set_date_on_sale_to( gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) );
		$p->set_cogs_value( 18.0 );
		return $p->save();
	}

	/**
	 * SPEC §12 edge case: an expired sale that WooCommerce has not yet cleared. The active price is back at the regular price, the sale price is still set, so it is flagged as a known limit.
	 */
	public function test_expired_sale_not_yet_cleared_is_sale_below_cost(): void {
		$id = $this->expired_sale_product();
		$this->assertSame( '30.00', wc_get_product( $id )->get_price( 'edit' ) );
		$this->assertSame( '15.00', wc_get_product( $id )->get_sale_price( 'edit' ) );
		$result = ProductChecker::check( $id );
		$this->assertSame( 'sale_below_cost', $result['status'] );
		$this->assertSame( 'sale_below_cost', $this->meta( $id, '_perfguard_status' ) );
		$this->assertSame( '30.00', $this->meta( $id, '_perfguard_price_ex' ) );
	}

	/**
	 * The same product after WooCommerce's scheduled-sales event has run. Whether the event clears the sale price depends on the WooCommerce version: when it does, the product is OK; when it does not, the known limit applies and the product stays flagged.
	 */
	public function test_expired_sale_after_scheduled_sales_event(): void {
		$id = $this->expired_sale_product();
		wc_scheduled_sales();
		$p = wc_get_product( $id );
		$this->assertSame( '30.00', $p->get_price( 'edit' ) );
		$result = ProductChecker::check( $id );
		if ( '' === $p->get_sale_price( 'edit' ) ) {
			$this->assertSame( 'ok', $result['status'] );
			$this->assertSame( '40.00', $this->meta( $id, '_perfguard_margin_pct' ) );
		} else {
			// This WooCommerce did not clear the sale price, so the known limit applies.
			$this->assertSame( '15.00', $p->get_sale_price( 'edit' ) );
			$this->assertSame( 'sale_below_cost', $result['status'] );
		}
	}

	public function test_cogs_off_checks_nothing(): void {
		wc_get_container()->get( FeaturesController::class )->change_feature_enable( 'cost_of_goods_sold', false );
		$id = $this->ids['Below cost tee'];
		$this->assertNull( ProductChecker::check( $id ) );
		$this->assertFalse( metadata_exists( 'post', $id, '_perfguard_status' ) );
	}
}

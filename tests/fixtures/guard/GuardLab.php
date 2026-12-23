<?php
/**
 * The guard lab (SPEC §12): the store, tax rates and products both test suites read.
 *
 * Test code only; the plugin never loads it.
 *
 * @package Performant\DropshippingGuard
 */

use Automattic\WooCommerce\Internal\Features\FeaturesController;

/**
 * Builds and removes the lab. Orders are in GuardOrders.
 */
class GuardLab { // phpcs:ignore Generic.Files.OneObjectStructurePerFile,WordPress.Files.FileName

	const SKU_PREFIX  = 'GUARD-';
	const STATE       = 'perfguard_lab_state';
	const COMPOUND    = 'guard-compound';
	const STORE_OPTS  = array(
		'woocommerce_default_country'   => 'CA:ON',
		'woocommerce_currency'          => 'CAD',
		'woocommerce_calc_taxes'        => 'yes',
		'woocommerce_prices_include_tax' => 'no',
		'woocommerce_price_num_decimals' => '2',
	);
	const MISSING     = '__perfguard_missing__';

	/**
	 * Store settings, tax rates, Cost of Goods Sold and the minimum margin.
	 */
	public static function store(): void {
		$state = get_option( self::STATE, array() );
		if ( ! is_array( $state ) ) {
			$state = array();
		}
		if ( empty( $state['options'] ) ) {
			$state['options'] = array();
			foreach ( array_merge( array_keys( self::STORE_OPTS ), array( 'perfguard_settings' ) ) as $name ) {
				$state['options'][ $name ] = get_option( $name, self::MISSING );
			}
		}
		$state['features'] = $state['features'] ?? wc_get_container()->get( FeaturesController::class )->feature_is_enabled( 'cost_of_goods_sold' );
		$state['rates']    = $state['rates'] ?? array();
		update_option( self::STATE, $state, false );

		foreach ( self::STORE_OPTS as $name => $value ) {
			update_option( $name, $value );
		}
		update_option(
			'perfguard_settings',
			array(
				'min_margin' => '20',
				'daily'      => true,
			)
		);
		wc_get_container()->get( FeaturesController::class )->change_feature_enable( 'cost_of_goods_sold', true );

		$state['rates'] = array_merge( $state['rates'], self::rates() );
		update_option( self::STATE, $state, false );
		WC_Cache_Helper::invalidate_cache_group( 'taxes' );
	}

	/**
	 * Inserts the lab's tax rates, returns their IDs.
	 *
	 * @return int[]
	 */
	private static function rates(): array {
		if ( ! in_array( self::COMPOUND, WC_Tax::get_tax_class_slugs(), true ) ) {
			WC_Tax::create_tax_class( 'Guard compound', self::COMPOUND );
		}
		$base = array(
			'tax_rate_country' => 'CA',
			'tax_rate_state'   => 'ON',
			'tax_rate_shipping' => 1,
		);
		$rows = array(
			array( '13.0000', 'HST', 1, 0, '' ),
			array( '5.0000', 'GST', 1, 0, 'reduced-rate' ),
			array( '0.0000', 'Zero', 1, 0, 'zero-rate' ),
			array( '5.0000', 'GST', 1, 0, self::COMPOUND ),
			array( '8.0000', 'PST', 2, 1, self::COMPOUND ),
		);
		$ids  = array();
		foreach ( $rows as $row ) {
			$ids[] = (int) WC_Tax::_insert_tax_rate(
				$base + array(
					'tax_rate'          => $row[0],
					'tax_rate_name'     => $row[1],
					'tax_rate_priority' => $row[2],
					'tax_rate_compound' => $row[3],
					'tax_rate_class'    => $row[4],
				)
			);
		}
		return $ids;
	}

	/**
	 * Creates the products.
	 *
	 * @return array<string,int> Name => ID.
	 */
	public static function products(): array {
		$ids = array();

		$simple = array(
			'Free sample'     => array( '0.00', '', '5.00' ),
			'Below cost tee'  => array( '20.00', '', '22.00' ),
			'Thin margin mug' => array( '50.00', '', '45.00' ),
			'Sale poster'     => array( '30.00', '15.00', '18.00' ),
			'Good hoodie'     => array( '25.00', '', '18.00' ),
			'No cost cap'     => array( '30.00', '', null ),
			'Draft tee'       => array( '20.00', '', '22.00', 'draft' ),
			'Trashed tee'     => array( '20.00', '', '22.00', 'trash' ),
		);
		foreach ( $simple as $name => $d ) {
			$p = new WC_Product_Simple();
			self::basics( $p, $name );
			$p->set_regular_price( $d[0] );
			if ( '' !== $d[1] ) {
				$p->set_sale_price( $d[1] );
				$p->set_date_on_sale_from( wp_date( 'Y-m-d 00:00:00', time() + DAY_IN_SECONDS ) );
			}
			if ( null !== $d[2] ) {
				$p->set_cogs_value( (float) $d[2] );
			}
			$p->set_status( $d[3] ?? 'publish' );
			$ids[ $name ] = $p->save();
		}

		$ids = array_merge( $ids, self::variable() );

		$group = new WC_Product_Grouped();
		self::basics( $group, 'Guard bundle' );
		$group->set_children( array( $ids['Good hoodie'] ) );
		$ids['Guard bundle'] = $group->save();

		$link = new WC_Product_External();
		self::basics( $link, 'Guard link' );
		$link->set_regular_price( '15.00' );
		$link->set_product_url( 'https://example.com/guard-link' );
		$ids['Guard link'] = $link->save();

		return $ids;
	}

	/**
	 * Name, SKU and status common to all lab products.
	 *
	 * @param WC_Product $product Product.
	 * @param string     $name    Name.
	 */
	private static function basics( WC_Product $product, string $name ): void {
		$product->set_name( $name );
		$product->set_sku( self::SKU_PREFIX . strtoupper( sanitize_title( $name ) ) );
		$product->set_status( 'publish' );
	}

	/**
	 * The variable product and its three variations.
	 *
	 * @return array<string,int>
	 */
	private static function variable(): array {
		$attr = new WC_Product_Attribute();
		$attr->set_name( 'Size' );
		$attr->set_options( array( 'S', 'M', 'L' ) );
		$attr->set_visible( true );
		$attr->set_variation( true );

		$parent = new WC_Product_Variable();
		self::basics( $parent, 'Guard variable tee' );
		$parent->set_attributes( array( $attr ) );
		$parent->set_cogs_value( 10.0 );
		$parent_id = $parent->save();

		$ids = array( 'Guard variable tee' => $parent_id );
		$set = array(
			'Inherits' => array( 'S', null, false ),
			'Own cost' => array( 'M', 12.0, false ),
			'Additive' => array( 'L', 2.0, true ),
		);
		foreach ( $set as $name => $d ) {
			$v = new WC_Product_Variation();
			$v->set_parent_id( $parent_id );
			$v->set_sku( self::SKU_PREFIX . strtoupper( sanitize_title( $name ) ) );
			$v->set_attributes( array( 'size' => $d[0] ) );
			$v->set_regular_price( '20.00' );
			$v->set_status( 'publish' );
			if ( null !== $d[1] ) {
				$v->set_cogs_value( $d[1] );
				$v->set_cogs_value_is_additive( $d[2] );
			}
			$ids[ $name ] = $v->save();
		}
		WC_Product_Variable::sync( $parent_id );
		return $ids;
	}

	/**
	 * Removes the lab and restores the options read before store().
	 */
	public static function teardown(): void {
		global $wpdb;
		$skus = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE %s", $wpdb->esc_like( self::SKU_PREFIX ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( array_map( 'intval', $skus ) as $id ) {
			$product = wc_get_product( $id );
			if ( $product ) {
				$product->delete( true );
			}
		}

		$state = get_option( self::STATE, array() );
		if ( ! is_array( $state ) ) {
			return;
		}
		foreach ( $state['rates'] ?? array() as $rate_id ) {
			WC_Tax::_delete_tax_rate( (int) $rate_id );
		}
		if ( in_array( self::COMPOUND, WC_Tax::get_tax_class_slugs(), true ) ) {
			WC_Tax::delete_tax_class_by( 'slug', self::COMPOUND );
		}
		foreach ( $state['options'] ?? array() as $name => $value ) {
			if ( self::MISSING === $value ) {
				delete_option( $name );
			} else {
				update_option( $name, $value );
			}
		}
		if ( isset( $state['features'] ) ) {
			wc_get_container()->get( FeaturesController::class )->change_feature_enable( 'cost_of_goods_sold', (bool) $state['features'] );
		}
		delete_option( self::STATE );
		WC_Cache_Helper::invalidate_cache_group( 'taxes' );
	}

	/**
	 * Every lab product's and order's data without our own meta and the modified date, by ID (SPEC §6.1).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function snapshot(): array {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE %s ORDER BY post_id", $wpdb->esc_like( self::SKU_PREFIX ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$out = array();
		foreach ( array_map( 'intval', $ids ) as $id ) {
			$product = wc_get_product( $id );
			if ( ! $product ) {
				continue;
			}
			$data = $product->get_data();
			unset( $data['date_modified'] );
			$data['meta_data'] = array_values(
				array_filter(
					$product->get_meta_data(),
					static fn( $m ) => 0 !== strpos( $m->key, '_perfguard_' )
				)
			);
			$out[ $id ] = $data;
		}
		foreach ( GuardOrders::ids() as $id ) {
			$order = wc_get_order( $id );
			if ( ! $order ) {
				continue;
			}
			$data = $order->get_data();
			unset( $data['date_modified'] );
			$data['meta_data'] = array_values(
				array_filter(
					$order->get_meta_data(),
					static fn( $m ) => 0 !== strpos( $m->key, '_perfguard_' )
				)
			);
			$out[ 'order-' . $id ] = $data;
		}
		return $out;
	}
}

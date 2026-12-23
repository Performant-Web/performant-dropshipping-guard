<?php
/**
 * The guard lab's orders (SPEC §12): one per row of F3's worked-examples table, and one in EUR.
 *
 * Test code only; the plugin never loads it.
 *
 * @package Performant\DropshippingGuard
 */

/**
 * Builds and removes the lab orders. Totals and costs are set directly so each row is exact.
 */
class GuardOrders { // phpcs:ignore Generic.Files.OneObjectStructurePerFile,WordPress.Files.FileName

	const FLAG = '_perfguard_lab_order';

	/**
	 * Creates the orders, pending, from lab products.
	 *
	 * @return array<string,int> Name => order ID.
	 */
	public static function orders(): array {
		$products = self::products();
		$rows     = array(
			// Name => lines of: product name, subtotal, total, cost.
			'A below cost'    => array( array( 'Good hoodie', 50.0, 40.0, 36.0 ), array( 'Below cost tee', 15.0, 15.0, 18.0 ) ),
			'B under min'     => array( array( 'Thin margin mug', 50.0, 50.0, 45.0 ) ),
			'C ok'            => array( array( 'Good hoodie', 50.0, 50.0, 30.0 ) ),
			'D line no cost'  => array( array( 'Good hoodie', 50.0, 50.0, 30.0 ), array( 'No cost cap', 20.0, 20.0, 0.0 ) ),
			'E free line'     => array( array( 'Good hoodie', 18.0, 0.0, 18.0 ) ),
		);
		$ids      = array();
		foreach ( $rows as $name => $lines ) {
			$ids[ $name ] = self::make( $products, $lines, 'CAD' );
		}
		$ids['F other currency'] = self::make( $products, array( array( 'Good hoodie', 50.0, 50.0, 30.0 ) ), 'EUR' );
		return $ids;
	}

	/**
	 * A lab order made the way an admin does: pending, WooCommerce's own cost fill, then processing.
	 */
	public static function admin_order(): int {
		$products = self::products();
		$order    = wc_create_order( array( 'status' => 'pending' ) );
		$order->add_product( $products['Good hoodie'], 1 );
		$order->calculate_totals();
		$order->update_meta_data( self::FLAG, '1' );
		$order->save();
		$order->update_status( 'processing' );
		return $order->get_id();
	}

	/**
	 * Lab products by name.
	 *
	 * @return array<string,WC_Product>
	 */
	private static function products(): array {
		$out = array();
		$ids = array();
		foreach ( array( 'Good hoodie', 'Below cost tee', 'Thin margin mug', 'No cost cap' ) as $name ) {
			$ids[ $name ] = (int) wc_get_product_id_by_sku( GuardLab::SKU_PREFIX . strtoupper( sanitize_title( $name ) ) );
		}
		if ( in_array( 0, $ids, true ) ) {
			$ids = GuardLab::products();
		}
		foreach ( $ids as $name => $id ) {
			$p = wc_get_product( $id );
			if ( $p ) {
				$out[ $name ] = $p;
			}
		}
		return $out;
	}

	/**
	 * One pending order.
	 *
	 * @param array<string,WC_Product> $products Lab products.
	 * @param array<int,array>         $lines    Product name, subtotal, total, cost.
	 * @param string                   $currency Order currency.
	 */
	private static function make( array $products, array $lines, string $currency ): int {
		$order = wc_create_order( array( 'status' => 'pending' ) );
		$order->set_currency( $currency );
		foreach ( $lines as $l ) {
			$item = new WC_Order_Item_Product();
			$item->set_product( $products[ $l[0] ] );
			$item->set_quantity( 1 );
			$item->set_subtotal( (string) $l[1] );
			$item->set_total( (string) $l[2] );
			$item->set_cogs_value( (float) $l[3] );
			$order->add_item( $item );
		}
		$order->set_total( (string) array_sum( array_column( $lines, 2 ) ) );
		$order->update_meta_data( self::FLAG, '1' );
		return $order->save();
	}

	/**
	 * Deletes the lab orders.
	 */
	public static function teardown(): void {
		foreach ( self::ids() as $id ) {
			$order = wc_get_order( $id );
			if ( $order ) {
				$order->delete( true );
			}
		}
	}

	/**
	 * IDs of the lab orders.
	 *
	 * @return int[]
	 */
	public static function ids(): array {
		return array_map( 'intval', wc_get_orders( array( 'limit' => -1, 'return' => 'ids', 'meta_key' => self::FLAG, 'meta_value' => '1', 'type' => 'shop_order' ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
	}
}

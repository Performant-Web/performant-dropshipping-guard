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
		return $ids + self::v2_orders( $products );
	}

	/**
	 * The v0.2 orders (F7 to F9): gateways, shipping, fees and currencies. Pending, so unchecked.
	 *
	 * @param array<string,WC_Product> $products Lab products.
	 * @return array<string,int> Name => order ID.
	 */
	private static function v2_orders( array $products ): array {
		$line = array( array( 'Good hoodie', 50.0, 50.0, 30.0 ) );
		return array(
			'G bacs'               => self::make( $products, $line, 'CAD', array( 'gateway' => 'bacs' ) ),
			'H cheque'             => self::make( $products, $line, 'CAD', array( 'gateway' => 'cheque' ) ),
			'I flat_rate'          => self::make( $products, $line, 'CAD', array( 'shipping' => array( 'flat_rate' => 0.0 ) ) ),
			'J local_pickup'       => self::make( $products, $line, 'CAD', array( 'shipping' => array( 'local_pickup' => 0.0 ) ) ),
			'K shipping and fee'   => self::make(
				$products,
				$line,
				'CAD',
				array(
					'shipping' => array( 'flat_rate' => 8.0 ),
					'fees'     => array( -5.0 ),
				)
			),
			'L EUR extras'         => self::make( $products, array( array( 'Good hoodie', 40.0, 40.0, 50.0 ) ), 'EUR', array( 'shipping' => array( 'flat_rate' => 0.0 ) ) ),
			'M GBP'                => self::make( $products, $line, 'GBP' ),
		);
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
	 * @param array                    $extras   Optional: gateway, shipping (method id => total), fees (totals).
	 */
	private static function make( array $products, array $lines, string $currency, array $extras = array() ): int {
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
		$total = array_sum( array_column( $lines, 2 ) );
		if ( isset( $extras['gateway'] ) ) {
			$order->set_payment_method( $extras['gateway'] );
		}
		foreach ( (array) ( $extras['shipping'] ?? array() ) as $method => $amount ) {
			$item = new WC_Order_Item_Shipping();
			$item->set_method_id( (string) $method );
			$item->set_total( (string) $amount );
			$order->add_item( $item );
			$total += $amount;
		}
		foreach ( (array) ( $extras['fees'] ?? array() ) as $amount ) {
			$item = new WC_Order_Item_Fee();
			$item->set_name( 'Payment fee' );
			$item->set_total( (string) $amount );
			$order->add_item( $item );
			$total += $amount;
		}
		$order->set_total( (string) $total );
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

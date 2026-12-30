<?php
/**
 * Check one order and write its meta (SPEC §8 F3 Stored).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard;

use Performant\DropshippingGuard\Core\Events;
use Performant\DropshippingGuard\Rules\ExtraCosts;
use Performant\DropshippingGuard\Rules\OrderRules;
use WC_Order;
use WC_Order_Item_Product;

/**
 * Gathers the facts, asks OrderRules, writes our meta through the order object. Callers
 * check the capability and catch what it throws.
 */
final class OrderChecker {

	// EXTRA_ORDER is the owner's input, not a result: "Check again" must leave it in place.
	private const STATUS      = '_perfguard_status';
	private const REVIEWED    = '_perfguard_reviewed';
	private const EXTRA_ORDER = '_perfguard_extra_order';
	private const RESULTS     = array( '_perfguard_revenue', '_perfguard_cost', '_perfguard_margin', '_perfguard_margin_pct' );

	/**
	 * Check one order.
	 *
	 * @param int|object $order Order or ID.
	 * @return array<string, mixed>|null The evaluate() result plus id and flagged_now; null when not checked.
	 */
	public static function check( $order ): ?array {
		if ( ! Cogs::enabled() ) {
			return null;
		}
		if ( ! is_object( $order ) ) {
			$order = wc_get_order( (int) $order );
		}
		// A refund is an object but not a WC_Order.
		if ( ! $order instanceof WC_Order || 'shop_order' !== $order->get_type() ) {
			return null;
		}

		// Everything is computed before the first write: a throw leaves no partial result.
		$result   = self::evaluate( $order );
		$values   = self::values( $result );
		$previous = $order->get_meta( self::STATUS, true, 'edit' );
		$previous = '' === $previous ? null : (string) $previous;

		foreach ( $values as $key => $value ) {
			$order->update_meta_data( $key, $value );
		}
		foreach ( self::RESULTS as $key ) {
			if ( ! array_key_exists( $key, $values ) ) {
				$order->delete_meta_data( $key );
			}
		}
		if ( ! OrderRules::is_flagged( $result['status'] ) ) {
			$order->delete_meta_data( self::REVIEWED );
		}
		$order->save_meta_data();

		$flagged_now = OrderRules::is_flagged( $result['status'] ) && ! OrderRules::is_flagged( $previous );
		if ( $flagged_now ) {
			do_action( 'perfguard_order_flagged', $order->get_id(), $result['status'] );
			Events::record(
				'order_flagged',
				array(
					'order'  => $order->get_id(),
					'status' => $result['status'],
				)
			);
		}
		return $result + array(
			'id'          => $order->get_id(),
			'flagged_now' => $flagged_now,
		);
	}

	/**
	 * The result for the order's current items. Reads only; writes nothing.
	 *
	 * @param WC_Order $order Order.
	 * @return array<string, mixed> OrderRules::evaluate()'s output, with lines.
	 */
	public static function evaluate( WC_Order $order ): array {
		return OrderRules::evaluate( self::facts( $order ) );
	}

	/**
	 * What OrderRules reads.
	 *
	 * @param WC_Order $order Order.
	 * @return array<string, mixed>
	 */
	private static function facts( WC_Order $order ): array {
		$lines = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$lines[] = array(
				'item_id' => $item->get_id(),
				'revenue' => (float) $item->get_total(),
				'cost'    => Cogs::order_line_cost( $item ),
			);
		}
		$facts = array(
			'lines'          => $lines,
			'order_currency' => $order->get_currency(),
			'store_currency' => get_option( 'woocommerce_currency' ),
			'min_margin'     => Settings::min_margin(),
			'decimals'       => wc_get_price_decimals(),
		);
		$rate  = self::rate( $facts['order_currency'], (string) $facts['store_currency'] );
		if ( null !== $rate ) {
			$facts['rate'] = $rate;
		}
		$facts['extra_revenue'] = self::extra_revenue( $order );
		$facts['extra_cost']    = self::extra_cost( $order, $facts, $rate );
		return $facts;
	}

	/**
	 * The rate to the store currency, only when the order's currency differs. Null means no rate.
	 *
	 * @param string $currency Order currency.
	 * @param string $store    Store currency.
	 */
	public static function rate( string $currency, string $store ): ?float {
		if ( $currency === $store ) {
			return null;
		}
		$rate = apply_filters( 'perfguard_currency_rate', Settings::rates()[ $currency ] ?? 0.0, $currency );
		return is_numeric( $rate ) && (float) $rate > 0 ? (float) $rate : null;
	}

	/**
	 * Shipping and fee amounts (excluding tax) the owner counts as revenue (F8).
	 *
	 * @param WC_Order $order Order.
	 * @return list<float>
	 */
	private static function extra_revenue( WC_Order $order ): array {
		$out = array();
		if ( Settings::ship_in() ) {
			foreach ( $order->get_items( 'shipping' ) as $item ) {
				$out[] = (float) $item->get_total(); // @phpstan-ignore method.notFound
			}
		}
		if ( Settings::fees_in() ) {
			foreach ( $order->get_items( 'fee' ) as $item ) {
				$out[] = (float) $item->get_total(); // @phpstan-ignore method.notFound
			}
		}
		return $out;
	}

	/**
	 * The extra cost X of F7: 0 when the order is not compared.
	 *
	 * @param WC_Order   $order Order.
	 * @param array      $facts Facts so far.
	 * @phpstan-param array<string, mixed> $facts
	 * @param float|null $rate  Rate, or null.
	 */
	private static function extra_cost( WC_Order $order, array $facts, ?float $rate ): float {
		$products = OrderRules::products_revenue( $facts );
		if ( null === $products ) {
			return 0.0;
		}
		$d        = (int) $facts['decimals'];
		$total    = (float) $order->get_total(); // @phpstan-ignore method.notFound
		$shipping = array();
		foreach ( $order->get_items( 'shipping' ) as $item ) {
			$shipping[] = (string) $item->get_method_id(); // @phpstan-ignore method.notFound
		}
		$sum = ExtraCosts::sum(
			Settings::extra_rules(),
			array(
				'gateway'  => (string) $order->get_payment_method(), // @phpstan-ignore method.notFound
				'shipping' => $shipping,
				'total'    => null === $rate ? $total : Money::convert( $total, $rate, $d ),
				'products' => $products,
			),
			$d
		);
		// The typed amount is already in the store currency, so it is added unconverted (SPEC F12).
		$typed = (float) $order->get_meta( self::EXTRA_ORDER, true, 'edit' );
		return Money::round( (float) apply_filters( 'perfguard_extra_cost', $sum + $typed, $order ), $d );
	}

	/**
	 * The strings to store, by key.
	 *
	 * @param array $result evaluate() result.
	 * @phpstan-param array<string, mixed> $result
	 * @return array<string, string>
	 */
	private static function values( array $result ): array {
		$values = array(
			self::STATUS         => (string) $result['status'],
			'_perfguard_checked' => (string) time(),
		);
		if ( null === $result['revenue'] ) {
			return $values;
		}
		$d = wc_get_price_decimals();
		return $values + array(
			'_perfguard_revenue'    => Money::format( (float) $result['revenue'], $d ),
			'_perfguard_cost'       => Money::format( (float) $result['cost'], $d ),
			'_perfguard_margin'     => Money::format( (float) $result['margin'], $d ),
			'_perfguard_margin_pct' => null === $result['margin_pct'] ? '' : Money::format( (float) $result['margin_pct'], 2 ),
		);
	}
}

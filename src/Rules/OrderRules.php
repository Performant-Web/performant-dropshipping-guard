<?php
/**
 * The F3 order sums and result table (SPEC §8 F3).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Rules;

use InvalidArgumentException;
use Performant\DropshippingGuard\Money;

/**
 * Pure: an order's product lines in, its result out. Never reads the database.
 */
final class OrderRules {

	/** Statuses that make an order flagged (SPEC §8 F3, "Words used"). */
	public const FLAGGED = array( 'below_cost', 'under_min' );

	private const KEYS = array( 'lines', 'order_currency', 'store_currency', 'min_margin', 'decimals' );

	/** The keys products_revenue() reads: the same facts as evaluate(), without the margin floor. */
	private const REVENUE_KEYS = array( 'lines', 'order_currency', 'store_currency', 'decimals' );

	/**
	 * Evaluate one order.
	 *
	 * @param array $in Facts: lines (item_id, revenue, cost), order_currency, store_currency, min_margin, decimals.
	 * @phpstan-param array<string, mixed> $in
	 * @return array<string, mixed>
	 * @throws InvalidArgumentException When a key is missing.
	 */
	public static function evaluate( array $in ): array {
		self::require_keys( $in, self::KEYS );
		$d    = (int) $in['decimals'];
		$rate = self::rate( $in );
		$out  = array(
			'status'     => 'other_currency',
			'revenue'    => null,
			'cost'       => null,
			'margin'     => null,
			'margin_pct' => null,
			'lines'      => array(),
			'extra_only' => false,
		);
		// Decided before any line is read: a foreign-currency order without a rate is not compared.
		if ( $in['order_currency'] !== $in['store_currency'] && null === $rate ) {
			return $out;
		}

		$sums = self::sum_lines( (array) $in['lines'], $d, $rate );

		$out['lines'] = $sums['lines'];
		if ( ! $sums['has_cost'] ) {
			$out['status'] = 'no_cost';
			return $out;
		}

		$revenue = Money::round( $sums['revenue'] + self::extra_revenue( $in, $rate, $d ), $d );
		$cost    = Money::round( $sums['cost'] + (float) ( $in['extra_cost'] ?? 0.0 ), $d );
		$m       = Money::margin( $revenue, $cost, $d );

		$out['revenue']    = $revenue;
		$out['cost']       = $cost;
		$out['margin']     = $m;
		$out['margin_pct'] = Money::margin_pct( $revenue, $m );
		$out['status']     = self::status( $sums['below'] || $m < 0, $out['margin_pct'], (float) $in['min_margin'] );
		$out['extra_only'] = 'below_cost' === $out['status'] && ! $sums['below'];
		return $out;
	}

	/**
	 * The revenue of the product lines with cost, converted and rounded (the F7 base).
	 *
	 * @param array $in Same facts as evaluate().
	 * @phpstan-param array<string, mixed> $in
	 * @return float|null Null when the order is in another currency without a rate, or no line has cost.
	 */
	public static function products_revenue( array $in ): ?float {
		self::require_keys( $in, self::REVENUE_KEYS );
		$rate = self::rate( $in );
		if ( $in['order_currency'] !== $in['store_currency'] && null === $rate ) {
			return null;
		}
		$sums = self::sum_lines( (array) $in['lines'], (int) $in['decimals'], $rate );
		return $sums['has_cost'] ? $sums['revenue'] : null;
	}

	/**
	 * Throws when a required key is missing, so a caller gets one message whichever entry point it uses.
	 *
	 * @param array         $in   Facts.
	 * @phpstan-param array<string, mixed> $in
	 * @param array<string> $keys Keys that must be present.
	 * @throws InvalidArgumentException When a key is missing.
	 */
	private static function require_keys( array $in, array $keys ): void {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $in ) ) {
				throw new InvalidArgumentException( esc_html( "Missing input key: $key" ) );
			}
		}
	}

	/**
	 * The rate that applies: only when the order's currency differs from the store's.
	 *
	 * @param array $in Facts.
	 * @phpstan-param array<string, mixed> $in
	 */
	private static function rate( array $in ): ?float {
		if ( $in['order_currency'] === $in['store_currency'] || ! isset( $in['rate'] ) ) {
			return null;
		}
		return (float) $in['rate'];
	}

	/**
	 * Each extra revenue line converted when a rate applies, rounded, then summed.
	 *
	 * @param array      $in    Facts.
	 * @phpstan-param array<string, mixed> $in
	 * @param float|null $rate  Rate, or null.
	 * @param int        $d     Decimals.
	 */
	private static function extra_revenue( array $in, ?float $rate, int $d ): float {
		$sum = 0.0;
		foreach ( (array) ( $in['extra_revenue'] ?? array() ) as $amount ) {
			$sum += null === $rate ? Money::round( (float) $amount, $d ) : Money::convert( (float) $amount, $rate, $d );
		}
		return $sum;
	}

	/**
	 * The label of a stored slug.
	 *
	 * @param string $status Slug.
	 */
	public static function label( string $status ): string {
		$labels = array(
			'other_currency' => __( 'Not checked: other currency', 'performant-dropshipping-guard' ),
			'no_cost'        => __( 'No cost recorded', 'performant-dropshipping-guard' ),
			'below_cost'     => __( 'Sold below cost', 'performant-dropshipping-guard' ),
			'under_min'      => __( 'Under your minimum', 'performant-dropshipping-guard' ),
			'ok'             => __( 'OK', 'performant-dropshipping-guard' ),
		);
		return $labels[ $status ] ?? $status;
	}

	/**
	 * The fix text for a result; '' when none applies.
	 *
	 * @param array  $result         evaluate() result.
	 * @phpstan-param array<string, mixed> $result
	 * @param float  $min_margin     Minimum margin %.
	 * @param string $order_currency Order currency.
	 * @param string $store_currency Store currency.
	 */
	public static function fix( array $result, float $min_margin, string $order_currency, string $store_currency ): string {
		switch ( $result['status'] ?? '' ) {
			case 'other_currency':
				/* translators: 1: store currency, 2: order currency. */
				$text = sprintf( __( 'Costs are in %1$s; this order is in %2$s.', 'performant-dropshipping-guard' ), $store_currency, $order_currency );
				/* translators: %s: order currency. */
				return $text . ' ' . sprintf( __( 'Add a rate for %s in Settings, then press Check again.', 'performant-dropshipping-guard' ), $order_currency );
			case 'no_cost':
				return __( 'WooCommerce records costs on orders placed while Cost of Goods Sold is on and the products have a cost.', 'performant-dropshipping-guard' );
			case 'below_cost':
				if ( ! empty( $result['extra_only'] ) ) {
					return __( 'Extra costs take this order below cost.', 'performant-dropshipping-guard' );
				}
				return __( "Check the supplier's price before you place this order. The lines below cost are marked.", 'performant-dropshipping-guard' );
			case 'under_min':
				/* translators: 1: margin %, 2: minimum margin %. */
				return sprintf( __( 'Margin %1$s%%, under your %2$s%% minimum.', 'performant-dropshipping-guard' ), Money::format( (float) $result['margin_pct'], 2 ), Money::format( $min_margin, 2 ) );
		}
		return '';
	}

	/**
	 * Whether a stored status makes the order flagged.
	 *
	 * @param string|null $status Slug, or null when the order has none.
	 */
	public static function is_flagged( ?string $status ): bool {
		return null !== $status && in_array( $status, self::FLAGGED, true );
	}

	/**
	 * Rounded line amounts, and the order's sums over the lines with cost.
	 *
	 * @param array      $lines Lines: item_id, revenue, cost.
	 * @phpstan-param array<int, array<string, mixed>> $lines
	 * @param int        $d     Decimals.
	 * @param float|null $rate  Rate to the store currency, or null.
	 * @return array<string, mixed>
	 */
	private static function sum_lines( array $lines, int $d, ?float $rate = null ): array {
		$sums = array(
			'lines'    => array(),
			'revenue'  => 0.0,
			'cost'     => 0.0,
			'below'    => false,
			'has_cost' => false,
		);
		foreach ( $lines as $line ) {
			$row = self::line( $line, $d, $rate );

			$sums['lines'][] = $row;
			if ( $row['without_cost'] ) {
				continue;
			}
			$sums['has_cost'] = true;
			$sums['revenue'] += $row['revenue'];
			$sums['cost']    += $row['cost'];
			$sums['below']    = $sums['below'] || $row['below'];
		}
		$sums['revenue'] = Money::round( $sums['revenue'], $d );
		$sums['cost']    = Money::round( $sums['cost'], $d );
		return $sums;
	}

	/**
	 * One line, rounded. A line whose rounded cost is 0 is without cost and is never below cost.
	 *
	 * @param array      $line Line: item_id, revenue, cost.
	 * @phpstan-param array<string, mixed> $line
	 * @param int        $d    Decimals.
	 * @param float|null $rate Rate to the store currency, or null. Costs are never converted.
	 * @return array<string, mixed>
	 */
	private static function line( array $line, int $d, ?float $rate = null ): array {
		$revenue = null === $rate ? Money::round( (float) $line['revenue'], $d ) : Money::convert( (float) $line['revenue'], $rate, $d );
		$cost    = Money::round( (float) $line['cost'], $d );
		$without = 0.0 === $cost;
		return array(
			'item_id'      => $line['item_id'],
			'revenue'      => $revenue,
			'cost'         => $cost,
			'without_cost' => $without,
			'below'        => ! $without && $revenue < $cost,
		);
	}

	/**
	 * The first matching status of the table (SPEC §8 F3), for an order that has cost.
	 *
	 * @param bool       $below      A line with cost is below cost.
	 * @param float|null $margin_pct Margin %, null when revenue is 0.
	 * @param float      $min        Minimum margin %.
	 */
	private static function status( bool $below, ?float $margin_pct, float $min ): string {
		if ( $below ) {
			return 'below_cost';
		}
		if ( $min > 0 && null !== $margin_pct && $margin_pct < $min ) {
			return 'under_min';
		}
		return 'ok';
	}
}

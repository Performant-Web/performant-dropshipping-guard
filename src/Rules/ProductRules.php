<?php
/**
 * The F1 result table (SPEC §8 F1).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Rules;

use InvalidArgumentException;
use Performant\DropshippingGuard\Money;

/**
 * Pure: facts in, a result out. Never reads the database.
 */
final class ProductRules {

	private const KEYS = array( 'published', 'price', 'sale_price', 'cost', 'min_margin', 'includes_tax', 'taxable', 'rates', 'decimals' );

	/**
	 * Evaluate one item.
	 *
	 * @param array $in Facts: published, price, sale_price, cost, min_margin, includes_tax, taxable, rates, decimals.
	 * @phpstan-param array<string, mixed> $in
	 * @return array<string, mixed>
	 * @throws InvalidArgumentException When a key is missing.
	 */
	public static function evaluate( array $in ): array {
		foreach ( self::KEYS as $key ) {
			if ( ! array_key_exists( $key, $in ) ) {
				throw new InvalidArgumentException( esc_html( "Missing input key: $key" ) );
			}
		}
		$out = array(
			'status'        => 'not_for_sale',
			'price_ex'      => null,
			'cost'          => (float) $in['cost'],
			'margin'        => null,
			'margin_pct'    => null,
			'sort'          => null,
			'sale_price_ex' => null,
			'break_even'    => null,
			'suggested'     => null,
		);
		if ( ! $in['published'] || '' === $in['price'] ) {
			return $out;
		}

		$d    = (int) $in['decimals'];
		$cost = (float) $in['cost'];
		$min  = (float) $in['min_margin'];

		$out['price_ex'] = self::ex( (float) $in['price'], $in, $d );
		if ( 0.0 === $cost ) {
			$out['status'] = 'no_cost';
			return $out;
		}

		$price_ex          = $out['price_ex'];
		$out['margin']     = Money::margin( $price_ex, $cost, $d );
		$out['margin_pct'] = Money::margin_pct( $price_ex, $out['margin'] );
		$out['sort']       = null === $out['margin_pct'] ? -999999.0 : max( -999998.0, min( 999999.0, $out['margin_pct'] ) );

		if ( '' !== $in['sale_price'] && (float) $in['sale_price'] !== (float) $in['price'] ) {
			$out['sale_price_ex'] = self::ex( (float) $in['sale_price'], $in, $d );
		}

		if ( $price_ex < $cost ) {
			$out['status']     = 'below_cost';
			$out['break_even'] = self::suggest( $cost, 0.0, $in, $d );
			$out['suggested']  = $min > 0 ? self::suggest( $cost, $min, $in, $d ) : $out['break_even'];
		} elseif ( null !== $out['sale_price_ex'] && $out['sale_price_ex'] < $cost ) {
			$out['status'] = 'sale_below_cost';
		} elseif ( $min > 0 && null !== $out['margin_pct'] && $out['margin_pct'] < $min ) {
			$out['status']    = 'under_min';
			$out['suggested'] = self::suggest( $cost, $min, $in, $d );
		} else {
			$out['status'] = 'ok';
		}
		return $out;
	}

	/**
	 * The label of a stored slug.
	 *
	 * @param string $status Slug.
	 */
	public static function label( string $status ): string {
		$labels = array(
			'not_for_sale'    => __( 'Not for sale', 'performant-dropshipping-guard' ),
			'no_cost'         => __( 'No cost', 'performant-dropshipping-guard' ),
			'below_cost'      => __( 'Below cost', 'performant-dropshipping-guard' ),
			'sale_below_cost' => __( 'Sale below cost', 'performant-dropshipping-guard' ),
			'under_min'       => __( 'Under your minimum', 'performant-dropshipping-guard' ),
			'ok'              => __( 'OK', 'performant-dropshipping-guard' ),
		);
		return $labels[ $status ] ?? $status;
	}

	/**
	 * The fix text for a result; '' when none applies.
	 *
	 * @param array $result     evaluate() result.
	 * @phpstan-param array<string, mixed> $result
	 * @param float $min_margin Minimum margin %.
	 */
	public static function fix( array $result, float $min_margin ): string {
		switch ( $result['status'] ?? '' ) {
			case 'no_cost':
				return __( 'Enter a Cost of goods for this product (General tab) or this variation.', 'performant-dropshipping-guard' );
			case 'below_cost':
				/* translators: 1: price excl. tax, 2: cost, 3: break-even price. */
				return sprintf( __( 'The price excl. tax is %1$s, below the cost of %2$s. Break-even price: %3$s.', 'performant-dropshipping-guard' ), self::money( $result['price_ex'] ), self::money( $result['cost'] ), self::money( $result['break_even'] ) );
			case 'sale_below_cost':
				/* translators: 1: sale price, 2: cost. */
				return sprintf( __( 'A scheduled sale price of %1$s is below the cost of %2$s.', 'performant-dropshipping-guard' ), self::money( $result['sale_price_ex'] ), self::money( $result['cost'] ) );
			case 'under_min':
				/* translators: 1: margin %, 2: minimum margin %, 3: suggested price. */
				return sprintf( __( 'Margin %1$s%%. Price for a %2$s%% margin: %3$s.', 'performant-dropshipping-guard' ), Money::format( (float) $result['margin_pct'], 2 ), Money::format( $min_margin, 2 ), self::money( $result['suggested'] ) );
		}
		return '';
	}

	/**
	 * Price excl. tax of an amount.
	 *
	 * @param float $amount Amount.
	 * @param array $in     Facts.
	 * @phpstan-param array<string, mixed> $in
	 * @param int   $d      Decimals.
	 */
	private static function ex( float $amount, array $in, int $d ): float {
		return Money::price_ex( $amount, (bool) $in['includes_tax'], (bool) $in['taxable'], (array) $in['rates'], $d );
	}

	/**
	 * Suggested price at a margin.
	 *
	 * @param float $cost Cost.
	 * @param float $m    Margin %.
	 * @param array $in   Facts.
	 * @phpstan-param array<string, mixed> $in
	 * @param int   $d    Decimals.
	 */
	private static function suggest( float $cost, float $m, array $in, int $d ): float {
		return Money::suggested( $cost, $m, (bool) $in['includes_tax'], (bool) $in['taxable'], (array) $in['rates'], $d );
	}

	/**
	 * An amount in the store's price format, as plain text.
	 *
	 * @param mixed $x Amount.
	 */
	private static function money( $x ): string {
		return html_entity_decode( wp_strip_all_tags( wc_price( (float) $x ) ) );
	}
}

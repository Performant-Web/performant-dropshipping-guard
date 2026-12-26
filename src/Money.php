<?php
/**
 * Price excl. tax, margin, rounding and the suggested price (SPEC §8 F1).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard;

use InvalidArgumentException;
use WC_Tax;

/**
 * Pure functions: numbers and a base-rates array in, numbers out. No reads of products, options or
 * a customer's address.
 */
final class Money {

	/**
	 * Round half up.
	 *
	 * @param float $x Amount.
	 * @param int   $d Decimals.
	 */
	public static function round( float $x, int $d ): float {
		return round( $x, $d, PHP_ROUND_HALF_UP );
	}

	/**
	 * Convert an amount at a rate, rounded half up (SPEC §8 F9).
	 *
	 * @param float $amount Amount in the order's currency.
	 * @param float $rate   Store currency per one unit of the order's currency.
	 * @param int   $d      Decimals.
	 */
	public static function convert( float $amount, float $rate, int $d ): float {
		return self::round( $amount * $rate, $d );
	}

	/**
	 * Round up. The inner round absorbs binary float noise (22.5 × 100 must not become 2250.0000001).
	 *
	 * @param float $x Amount.
	 * @param int   $d Decimals.
	 */
	public static function round_up( float $x, int $d ): float {
		$factor = 10 ** $d;
		return ceil( round( $x * $factor, 6 ) ) / $factor;
	}

	/**
	 * Price excluding tax.
	 *
	 * @param float $price         Active price.
	 * @param bool  $includes_tax  Prices are entered with tax.
	 * @param bool  $taxable       The item is taxable.
	 * @param array $rates         WC_Tax::get_base_tax_rates() result.
	 * @phpstan-param array<int, array<string, mixed>> $rates
	 * @param int   $d             Decimals.
	 */
	public static function price_ex( float $price, bool $includes_tax, bool $taxable, array $rates, int $d ): float {
		if ( $includes_tax && $taxable ) {
			return self::round( $price - array_sum( WC_Tax::calc_tax( $price, $rates, true ) ), $d );
		}
		return self::round( $price, $d );
	}

	/**
	 * Margin amount.
	 *
	 * @param float $price_ex Price excluding tax.
	 * @param float $cost     Cost.
	 * @param int   $d        Decimals.
	 */
	public static function margin( float $price_ex, float $cost, int $d ): float {
		return self::round( $price_ex - $cost, $d );
	}

	/**
	 * Margin as a percentage of the price excluding tax; null when that price is 0.
	 *
	 * @param float $price_ex Price excluding tax.
	 * @param float $margin   Margin amount.
	 */
	public static function margin_pct( float $price_ex, float $margin ): ?float {
		if ( 0.0 === $price_ex ) {
			return null;
		}
		return self::round( $margin / $price_ex * 100, 2 );
	}

	/**
	 * The lowest price (in the store's entry mode) that reaches the margin.
	 *
	 * @param float $cost          Cost.
	 * @param float $m             Minimum margin %, 0 to 95.
	 * @param bool  $includes_tax  Prices are entered with tax.
	 * @param bool  $taxable       The item is taxable.
	 * @param array $rates         WC_Tax::get_base_tax_rates() result.
	 * @phpstan-param array<int, array<string, mixed>> $rates
	 * @param int   $d             Decimals.
	 * @throws InvalidArgumentException When $m is outside 0 to 95.
	 */
	public static function suggested( float $cost, float $m, bool $includes_tax, bool $taxable, array $rates, int $d ): float {
		if ( $m < 0 || $m > 95 ) {
			throw new InvalidArgumentException( 'The minimum margin must be between 0 and 95.' );
		}
		$target = self::round_up( $cost / ( 1 - $m / 100 ), $d );
		if ( $includes_tax && $taxable ) {
			$target += self::round_up( array_sum( WC_Tax::calc_exclusive_tax( $target, $rates ) ), $d );
		}
		return self::round( $target, $d );
	}

	/**
	 * The stored string form; -0.00 is written 0.00.
	 *
	 * @param float $x Amount.
	 * @param int   $d Decimals.
	 */
	public static function format( float $x, int $d ): string {
		$s = number_format( $x, $d, '.', '' );
		return 0.0 === (float) $s ? number_format( 0, $d, '.', '' ) : $s;
	}
}

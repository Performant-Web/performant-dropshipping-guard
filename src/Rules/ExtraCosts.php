<?php
/**
 * The F7 extra cost of an order: the owner's rules applied to its figures (SPEC §8 F7).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Rules;

use Performant\DropshippingGuard\Money;

/**
 * Pure: rules and an order's figures in, the extra cost out. Never reads the database and never calls
 * WordPress; the perfguard_extra_cost filter is applied by OrderChecker between sum() and amount().
 */
final class ExtraCosts {

	/**
	 * The extra cost X, rounded half up.
	 *
	 * @param array $rules    Stored rules: scope, id, fixed, percent, of (numbers as strings).
	 * @phpstan-param list<array<string, string>> $rules
	 * @param array $order    Figures: gateway, shipping (method ids, may repeat), total, products.
	 * @phpstan-param array<string, mixed> $order
	 * @param int   $decimals Decimals.
	 */
	public static function amount( array $rules, array $order, int $decimals ): float {
		return Money::round( self::sum( $rules, $order, $decimals ), $decimals );
	}

	/**
	 * The sum of the rounded amounts of the rules that apply, not rounded again.
	 *
	 * @param array $rules    Stored rules (see amount()).
	 * @phpstan-param list<array<string, string>> $rules
	 * @param array $order    Figures (see amount()).
	 * @phpstan-param array<string, mixed> $order
	 * @param int   $decimals Decimals.
	 */
	public static function sum( array $rules, array $order, int $decimals ): float {
		$sum = 0.0;
		foreach ( $rules as $rule ) {
			if ( self::applies( $rule, $order ) ) {
				$sum += self::rule_amount( $rule, $order, $decimals );
			}
		}
		return $sum;
	}

	/**
	 * Whether a rule applies to the order. A shipping rule is one rule, so it counts once however many
	 * lines share its method; a method id WooCommerce no longer lists still matches an order that carries it.
	 *
	 * @param array $rule  One stored rule.
	 * @phpstan-param array<string, string> $rule
	 * @param array $order Figures.
	 * @phpstan-param array<string, mixed> $order
	 */
	private static function applies( array $rule, array $order ): bool {
		$id = (string) ( $rule['id'] ?? '' );
		switch ( $rule['scope'] ?? '' ) {
			case 'all':
				return true;
			case 'gateway':
				return $id === (string) $order['gateway'];
			case 'shipping':
				return in_array( $id, (array) $order['shipping'], true );
		}
		return false;
	}

	/**
	 * One rule's amount, rounded: fixed + percent ÷ 100 × base. A base of 0 leaves the fixed part only.
	 *
	 * @param array $rule     One stored rule.
	 * @phpstan-param array<string, string> $rule
	 * @param array $order    Figures.
	 * @phpstan-param array<string, mixed> $order
	 * @param int   $decimals Decimals.
	 */
	private static function rule_amount( array $rule, array $order, int $decimals ): float {
		$base    = 'products' === ( $rule['of'] ?? 'total' ) ? (float) $order['products'] : (float) $order['total'];
		$fixed   = (float) ( $rule['fixed'] ?? 0 );
		$percent = (float) ( $rule['percent'] ?? 0 );
		return Money::round( $fixed + $percent / 100 * $base, $decimals );
	}
}

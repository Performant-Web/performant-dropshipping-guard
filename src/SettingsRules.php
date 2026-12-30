<?php
/**
 * Validation of the v0.2 extra-cost rules and currency rates (SPEC F7, F9).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard;

use WP_Error;

/**
 * Checks and normalises the rules and rates; used by Settings.
 */
final class SettingsRules {

	private const MAX_ROWS = 20;

	/**
	 * Upper bound for a rate: keeps the float cast safe; no real currency pair comes near it.
	 */
	private const MAX_RATE = 1000000000;

	/**
	 * Whether the array has keys 0, 1, 2 and so on.
	 *
	 * @param array<mixed> $a Array.
	 */
	private static function is_list( array $a ): bool {
		return array_keys( $a ) === range( 0, count( $a ) - 1 ) || array() === $a;
	}

	/**
	 * A perfguard_invalid error naming the field path.
	 *
	 * @param string $path    Field path.
	 * @param string $message Plain message.
	 */
	private static function invalid( string $path, string $message ): WP_Error {
		return new WP_Error(
			'perfguard_invalid',
			$message,
			array(
				'status' => 400,
				'field'  => $path,
			)
		);
	}

	/**
	 * The extra cost rules, or the first error.
	 *
	 * @param mixed $rows Raw list.
	 * @return list<array<string, string>>|WP_Error
	 */
	public static function validate_rules( $rows ) {
		if ( ! is_array( $rows ) || ! self::is_list( $rows ) || count( $rows ) > self::MAX_ROWS ) {
			return self::invalid( 'extra_rules', 'Extra cost rules must be a list of at most 20 rows.' );
		}
		$out = array();
		foreach ( $rows as $i => $row ) {
			$rule = is_array( $row ) ? self::validate_rule( $row, "extra_rules.$i" ) : self::invalid( "extra_rules.$i", 'A rule must be an object.' );
			if ( is_wp_error( $rule ) ) {
				return $rule;
			}
			$out[] = $rule;
		}
		return $out;
	}

	/**
	 * One extra cost rule, or the first error.
	 *
	 * @param array<mixed> $row  Raw row.
	 * @param string       $path Path of the row.
	 * @return array<string, string>|WP_Error
	 */
	private static function validate_rule( array $row, string $path ) {
		$scope = $row['scope'] ?? null;
		if ( ! in_array( $scope, array( 'all', 'gateway', 'shipping' ), true ) ) {
			return self::invalid( "$path.scope", 'Scope must be all, gateway or shipping.' );
		}
		$id = $row['id'] ?? '';
		if ( ! is_string( $id ) || ( 'all' === $scope ? '' !== $id : ( '' === $id || sanitize_key( $id ) !== $id ) ) ) {
			return self::invalid( "$path.id", 'The id must be empty for all, and a lowercase id for a gateway or shipping method.' );
		}
		$fixed = self::normalise_number( $row['fixed'] ?? '0', 100000, wc_get_price_decimals() );
		if ( null === $fixed ) {
			return self::invalid( "$path.fixed", 'The fixed amount must be from 0 to 100000.' );
		}
		$percent = self::normalise_number( $row['percent'] ?? '0', 100, 2 );
		if ( null === $percent ) {
			return self::invalid( "$path.percent", 'The percent must be from 0 to 100, with up to 2 decimals.' );
		}
		$of = $row['of'] ?? 'total';
		if ( ! in_array( $of, array( 'total', 'products' ), true ) ) {
			return self::invalid( "$path.of", 'Of must be total or products.' );
		}
		if ( '0' === $fixed && '0' === $percent ) {
			return self::invalid( $path, 'A rule needs a fixed amount or a percent.' );
		}
		return compact( 'scope', 'id', 'fixed', 'percent', 'of' );
	}

	/**
	 * The extra cost typed on one order: a normalised amount ('0' for empty), or an error.
	 *
	 * @param mixed $value Raw input.
	 * @return string|WP_Error
	 */
	public static function validate_extra_order( $value ) {
		if ( null === $value || ( is_string( $value ) && '' === trim( $value ) ) ) {
			return '0';
		}
		$amount = self::normalise_number( $value, 100000, wc_get_price_decimals() );
		if ( null === $amount ) {
			return self::invalid( 'extra_order', 'The extra cost must be from 0 to 100000, with no more decimals than the store uses.' );
		}
		return $amount;
	}

	/**
	 * Currency code to normalised rate, or the first error.
	 *
	 * @param mixed $rates Raw object.
	 * @return array<string, string>|WP_Error
	 */
	public static function validate_rates( $rates ) {
		if ( ! is_array( $rates ) || ( $rates && self::is_list( $rates ) ) || count( $rates ) > self::MAX_ROWS ) {
			return self::invalid( 'rates', 'Rates must be an object of at most 20 currencies.' );
		}
		$known = get_woocommerce_currencies(); // @phpstan-ignore function.notFound
		$own   = (string) get_option( 'woocommerce_currency' );
		$out   = array();
		foreach ( $rates as $code => $rate ) {
			$code  = (string) $code;
			$value = isset( $known[ $code ] ) && $code !== $own ? self::normalise_number( $rate, self::MAX_RATE, 6 ) : null;
			if ( null === $value || 0.0 === (float) $value ) {
				return self::invalid( "rates.$code", 'Use a known currency other than the store\'s own, and a rate above 0 with up to 6 decimals.' );
			}
			$out[ $code ] = $value;
		}
		return $out;
	}

	/**
	 * A plain decimal from 0 to $max with at most $decimals, trailing zeros removed; null otherwise.
	 *
	 * @param mixed $value    Raw input.
	 * @param float $max      Largest allowed value.
	 * @param int   $decimals Most decimals allowed.
	 */
	private static function normalise_number( $value, float $max, int $decimals ): ?string {
		if ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
			return null;
		}
		$text = trim( (string) $value );
		if ( 1 !== preg_match( '/^\d+(\.\d+)?$/', $text ) || $max < (float) $text ) {
			return null;
		}
		$fraction = strpos( $text, '.' );
		if ( false !== $fraction && strlen( $text ) - $fraction - 1 > $decimals ) {
			return null;
		}
		$text = number_format( (float) $text, $decimals, '.', '' );
		if ( str_contains( $text, '.' ) ) {
			$text = rtrim( rtrim( $text, '0' ), '.' );
		}
		return '' === $text ? '0' : $text;
	}

	/**
	 * The v0.2 fields, added to the validated ones.
	 *
	 * @param array<string, mixed> $input Raw input.
	 * @param array<string, mixed> $out   Validated so far.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function validate_v2( array $input, array $out ) {
		foreach ( array( 'ship_in', 'fees_in', 'columns' ) as $field ) {
			if ( array_key_exists( $field, $input ) ) {
				$out[ $field ] = wp_validate_boolean( $input[ $field ] );
			}
		}
		if ( array_key_exists( 'extra_rules', $input ) ) {
			$rules = self::validate_rules( $input['extra_rules'] );
			if ( is_wp_error( $rules ) ) {
				return $rules;
			}
			$out['extra_rules'] = $rules;
		}
		if ( array_key_exists( 'rates', $input ) ) {
			$rates = self::validate_rates( $input['rates'] );
			if ( is_wp_error( $rates ) ) {
				return $rates;
			}
			$out['rates'] = $rates;
		}
		return $out;
	}

	/**
	 * Whether two code-to-rate maps differ, whatever their order.
	 *
	 * @param array<string, string> $a First.
	 * @param array<string, string> $b Second.
	 */
	public static function differ( array $a, array $b ): bool {
		ksort( $a );
		ksort( $b );
		return $a !== $b;
	}

	/**
	 * Rates with the time each last changed; unchanged rows keep their time.
	 *
	 * @param array<string, string>                          $rates Normalised code to rate.
	 * @param array<string, array{rate: string, saved: int}> $old   Stored rows.
	 * @return array<string, array{rate: string, saved: int}>
	 */
	public static function with_saved( array $rates, array $old ): array {
		$out = array();
		foreach ( $rates as $code => $rate ) {
			$same         = isset( $old[ $code ] ) && $old[ $code ]['rate'] === $rate;
			$out[ $code ] = array(
				'rate'  => $rate,
				'saved' => $same ? $old[ $code ]['saved'] : time(),
			);
		}
		return $out;
	}
}

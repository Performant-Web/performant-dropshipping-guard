<?php
/**
 * The plugin's three settings (SPEC §8 F5, §9).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard;

use WP_Error;

/**
 * Defaults, reading, validating and saving the settings, and reporting which changed.
 */
final class Settings {

	public const OPTION      = 'perfguard_settings';
	public const KEEP_OPTION = 'perfguard_keep_data';

	private const DEFAULTS = array(
		'min_margin' => '0',
		'daily'      => true,
	);

	private const MAX_ROWS = 20;

	private const V2_DEFAULTS = array(
		'ship_in'     => false,
		'fees_in'     => false,
		'columns'     => true,
		'extra_rules' => array(),
		'rates'       => array(),
	);

	/**
	 * Stored values over the defaults; unknown keys dropped.
	 *
	 * @return array{min_margin: string, daily: bool}
	 */
	public static function get(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? array_intersect_key( $stored, self::DEFAULTS ) : array();
		$all    = array_merge( self::DEFAULTS, $stored );
		return array(
			'min_margin' => (string) $all['min_margin'],
			'daily'      => (bool) $all['daily'],
		);
	}

	/**
	 * The v0.1 settings and the v0.2 keys, for the screen and POST /settings.
	 *
	 * @return array<string, mixed>
	 */
	public static function all(): array {
		return self::get() + array(
			'ship_in'     => self::ship_in(),
			'fees_in'     => self::fees_in(),
			'columns'     => self::columns(),
			'extra_rules' => self::extra_rules(),
			'rates'       => self::stored_rates(),
		);
	}

	/**
	 * One stored v0.2 value, or its default when absent or of the wrong type.
	 *
	 * @param string $key Key in V2_DEFAULTS.
	 * @return mixed
	 */
	private static function v2( string $key ) {
		$stored  = get_option( self::OPTION, array() );
		$default = self::V2_DEFAULTS[ $key ];
		if ( ! is_array( $stored ) || ! isset( $stored[ $key ] ) || gettype( $stored[ $key ] ) !== gettype( $default ) ) {
			return $default;
		}
		return $stored[ $key ];
	}

	/**
	 * Whether shipping is counted in the order check (F8).
	 */
	public static function ship_in(): bool {
		return (bool) self::v2( 'ship_in' );
	}

	/**
	 * Whether payment fees are counted in the order check (F8).
	 */
	public static function fees_in(): bool {
		return (bool) self::v2( 'fees_in' );
	}

	/**
	 * Whether the list columns are shown (F10).
	 */
	public static function columns(): bool {
		return (bool) self::v2( 'columns' );
	}

	/**
	 * The extra cost rules (F7).
	 *
	 * @return list<array{scope: string, id: string, fixed: string, percent: string, of: string}>
	 */
	public static function extra_rules(): array {
		return array_values( (array) self::v2( 'extra_rules' ) );
	}

	/**
	 * Currency code to rate (F9).
	 *
	 * @return array<string, float>
	 */
	public static function rates(): array {
		$out = array();
		foreach ( self::stored_rates() as $code => $row ) {
			$out[ $code ] = (float) $row['rate'];
		}
		return $out;
	}

	/**
	 * Currency code to {rate, saved}.
	 *
	 * @return array<string, array{rate: string, saved: int}>
	 */
	public static function stored_rates(): array {
		$out = array();
		foreach ( (array) self::v2( 'rates' ) as $code => $row ) {
			if ( is_array( $row ) && isset( $row['rate'] ) ) {
				$out[ (string) $code ] = array(
					'rate'  => (string) $row['rate'],
					'saved' => (int) ( $row['saved'] ?? 0 ),
				);
			}
		}
		return $out;
	}

	/**
	 * Minimum margin, in percent.
	 */
	public static function min_margin(): float {
		return (float) self::get()['min_margin'];
	}

	/**
	 * Whether every product is checked each day.
	 */
	public static function daily(): bool {
		return self::get()['daily'];
	}

	/**
	 * Whether data is kept when the plugin is deleted.
	 */
	public static function keep_data(): bool {
		return '1' === (string) get_option( self::KEEP_OPTION, '0' );
	}

	/**
	 * Write the defaults only when absent, so a reactivation keeps the owner's settings (SPEC §14).
	 */
	public static function add_defaults(): void {
		add_option( self::OPTION, self::DEFAULTS, '', false );
	}

	/**
	 * Check the given fields. Absent fields are left out of the result.
	 *
	 * @param array<string, mixed> $input Fields: min_margin, daily, keep_data.
	 * @return array<string, mixed>|WP_Error Normalised values, or perfguard_invalid naming the field.
	 */
	public static function validate( array $input ) {
		$out = array();
		if ( array_key_exists( 'min_margin', $input ) ) {
			$margin = self::normalise_margin( $input['min_margin'] );
			if ( null === $margin ) {
				return new WP_Error(
					'perfguard_invalid',
					'Minimum margin must be a number from 0 to 95, with up to 2 decimals.',
					array(
						'status' => 400,
						'field'  => 'min_margin',
					)
				);
			}
			$out['min_margin'] = $margin;
		}
		foreach ( array( 'daily', 'keep_data' ) as $field ) {
			if ( array_key_exists( $field, $input ) ) {
				$out[ $field ] = wp_validate_boolean( $input[ $field ] );
			}
		}
		return self::validate_v2( $input, $out );
	}

	/**
	 * The v0.2 fields, added to the validated ones.
	 *
	 * @param array<string, mixed> $input Raw input.
	 * @param array<string, mixed> $out   Validated so far.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function validate_v2( array $input, array $out ) {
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
	 * Validate and save. Nothing is saved when any field is invalid, or when nothing changed.
	 *
	 * @param array<string, mixed> $input Fields: min_margin, daily, keep_data.
	 * @return string[]|WP_Error Names of the changed fields: min_margin, daily, keep_data, then the v0.2 keys.
	 */
	public static function save( array $input ) {
		$new = self::validate( $input );
		if ( is_wp_error( $new ) ) {
			return $new;
		}
		$old     = self::all();
		$changed = array();
		if ( isset( $new['min_margin'] ) && (float) $new['min_margin'] !== (float) $old['min_margin'] ) {
			$changed[] = 'min_margin';
		}
		if ( isset( $new['daily'] ) && $new['daily'] !== $old['daily'] ) {
			$changed[] = 'daily';
		}
		if ( isset( $new['keep_data'] ) && self::keep_data() !== $new['keep_data'] ) {
			$changed[] = 'keep_data';
		}
		$old_rates = array_map( static fn( $row ) => $row['rate'], $old['rates'] );
		foreach ( array( 'ship_in', 'fees_in', 'columns', 'extra_rules' ) as $key ) {
			if ( isset( $new[ $key ] ) && $new[ $key ] !== $old[ $key ] ) {
				$changed[] = $key;
			}
		}
		if ( isset( $new['rates'] ) && self::differ( $new['rates'], $old_rates ) ) {
			$changed[] = 'rates';
		}

		$option_keys = array_diff( $changed, array( 'keep_data' ) );
		if ( $option_keys ) {
			$stored = get_option( self::OPTION, array() );
			$merged = ( is_array( $stored ) ? $stored : array() ) + self::DEFAULTS;
			foreach ( $option_keys as $key ) {
				$merged[ $key ] = 'rates' === $key ? self::with_saved( $new['rates'], $old['rates'] ) : $new[ $key ];
			}
			update_option( self::OPTION, $merged, false );
		}
		if ( in_array( 'keep_data', $changed, true ) ) {
			update_option( self::KEEP_OPTION, $new['keep_data'] ? '1' : '0', false );
		}
		return $changed;
	}

	/**
	 * Whether the array has keys 0, 1, 2 and so on.
	 *
	 * @param array<mixed> $a Array.
	 */
	private static function is_list( array $a ): bool {
		return array_keys( $a ) === range( 0, count( $a ) - 1 ) || array() === $a;
	}

	/**
	 * Whether two code-to-rate maps differ, whatever their order.
	 *
	 * @param array<string, string> $a First.
	 * @param array<string, string> $b Second.
	 */
	private static function differ( array $a, array $b ): bool {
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
	private static function with_saved( array $rates, array $old ): array {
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
	private static function validate_rules( $rows ) {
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
	 * Currency code to normalised rate, or the first error.
	 *
	 * @param mixed $rates Raw object.
	 * @return array<string, string>|WP_Error
	 */
	private static function validate_rates( $rates ) {
		if ( ! is_array( $rates ) || ( $rates && self::is_list( $rates ) ) || count( $rates ) > self::MAX_ROWS ) {
			return self::invalid( 'rates', 'Rates must be an object of at most 20 currencies.' );
		}
		$known = get_woocommerce_currencies(); // @phpstan-ignore function.notFound
		$own   = (string) get_option( 'woocommerce_currency' );
		$out   = array();
		foreach ( $rates as $code => $rate ) {
			$code  = (string) $code;
			$value = isset( $known[ $code ] ) && $code !== $own ? self::normalise_number( $rate, 1000000000, 6 ) : null;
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
	 * Two decimals with trailing zeros and point removed, or null when not a valid margin.
	 *
	 * @param mixed $value Raw input.
	 */
	private static function normalise_margin( $value ): ?string {
		if ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
			return null;
		}
		$text = trim( (string) $value );
		if ( 1 !== preg_match( '/^\d{1,2}(\.\d{1,2})?$/', $text ) || 95 < (float) $text ) {
			return null;
		}
		$text = number_format( (float) $text, 2, '.', '' );
		$text = rtrim( rtrim( $text, '0' ), '.' );
		return '' === $text ? '0' : $text;
	}
}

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
		return SettingsRules::validate_v2( $input, $out );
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
		$changed = array_merge( $changed, self::changed_v2( $new, $old ) );

		$option_keys = array_diff( $changed, array( 'keep_data' ) );
		if ( $option_keys ) {
			$stored = get_option( self::OPTION, array() );
			$merged = ( is_array( $stored ) ? $stored : array() ) + self::DEFAULTS;
			foreach ( $option_keys as $key ) {
				$merged[ $key ] = 'rates' === $key ? SettingsRules::with_saved( $new['rates'], $old['rates'] ) : $new[ $key ];
			}
			update_option( self::OPTION, $merged, false );
		}
		if ( in_array( 'keep_data', $changed, true ) ) {
			update_option( self::KEEP_OPTION, $new['keep_data'] ? '1' : '0', false );
		}
		return $changed;
	}

	/**
	 * Names of the v0.2 keys whose new value differs from the stored one.
	 *
	 * @param array<string, mixed> $input Validated input.
	 * @param array<string, mixed> $old   Settings as stored.
	 * @return string[]
	 */
	private static function changed_v2( array $input, array $old ): array {
		$changed = array();
		foreach ( array( 'ship_in', 'fees_in', 'columns', 'extra_rules' ) as $key ) {
			if ( isset( $input[ $key ] ) && $input[ $key ] !== $old[ $key ] ) {
				$changed[] = $key;
			}
		}
		$old_rates = array_map( static fn( $row ) => $row['rate'], $old['rates'] );
		if ( isset( $input['rates'] ) && SettingsRules::differ( $input['rates'], $old_rates ) ) {
			$changed[] = 'rates';
		}
		return $changed;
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
